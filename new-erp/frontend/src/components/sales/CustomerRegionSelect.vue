<template>
  <div class="customer-region-select">
    <div class="region-select-grid" :class="{ 'is-two-col': Number(columns) === 2 }" :aria-busy="String(loading)">
      <div v-for="(label, level) in labels" :key="level" class="region-select-cell">
        <el-select
          popper-class="crm-select-popper"
          :value="selected[level] || null"
          :placeholder="label"
          :aria-label="label"
          :disabled="disabled || loading || (level > 0 && !selected[level - 1]) || (level > 0 && !options[level].length)"
          :loading="loading"
          size="small"
          filterable
          clearable
          @change="selectRegion(level, $event)"
        >
          <el-option v-for="region in options[level]" :key="region.id" :value="Number(region.id)" :label="region.name" :disabled="region.disabled" />
        </el-select>
      </div>
      <span v-if="loading" class="region-loading" role="status"><i class="el-icon-loading" /> 正在加载地区…</span>
    </div>
    <div v-if="!value && legacyLabel" class="legacy-region">{{ legacyLabel }}</div>
    <el-button v-if="failed" type="text" size="small" @click="initialize(value)">地区加载失败，点击重试</el-button>
  </div>
</template>

<script>
import { getCustomerRegionPath, listCustomerRegions } from '@/api/erp/sales'

export default {
  name: 'CustomerRegionSelect',
  props: {
    value: { type: [Number, String], default: null },
    defaultCountryId: { type: [Number, String], default: null },
    useDefaultCountry: { type: Boolean, default: false },
    legacyLabel: { type: String, default: '' },
    disabled: { type: Boolean, default: false },
    columns: { type: [Number, String], default: 4 }
  },
  data: () => ({
    labels: ['国家/地区', '省/州', '城市', '区/县'],
    selected: [],
    options: [[], [], [], []],
    loading: false,
    failed: false,
    sequence: 0,
    currentId: null,
    countryFromRegions: null
  }),
  computed: {
    // 贸易类型切换会同时更新两个属性。合并监听，加载中也由新请求序号使旧响应失效。
    countryPreference() { return [this.useDefaultCountry, this.defaultCountryId] }
  },
  watch: {
    value: {
      immediate: true,
      handler(value) {
        if (Number(value) !== Number(this.currentId) || !this.options[0].length) this.initialize(value)
      }
    },
    countryPreference() {
      if (!this.value) this.initialize(null)
    }
  },
  beforeDestroy() { this.sequence += 1 },
  methods: {
    emitPath() {
      const path = this.selected.map((id, level) => {
        const row = this.options[level].find(option => Number(option.id) === id)
        return { id, name: row.name, level, require_leaf_address: Boolean(Number(row.require_leaf_address)) }
      })
      // 下级还在加载或加载失败时不能把父级误判为叶节点。
      const children = this.options[path.length] || []
      this.$emit('path-change', path, this.loading || this.failed || (path[0]?.require_leaf_address && children.some(row => !row.disabled)))
    },
    async initialize(value) {
      const sequence = ++this.sequence
      this.currentId = value ? Number(value) : null
      this.loading = true
      this.failed = false
      // 切换客户时先使旧路径失效。新路径与各级候选一次换入，避免空白闪烁或旧地址参与保存。
      this.$emit('path-change', [], true)
      try {
        const path = value ? (await getCustomerRegionPath(value)).data : []
        if (sequence !== this.sequence) return
        const parentIds = [0, ...path.slice(0, 3).map(row => Number(row.id))]
        const children = async (id, level) => {
          const existing = this.options[level]
          // 仅复用本组件同一父级的现行候选。退役地区用于历史回显，不能混入下一次选择。
          if ((level === 0 || this.selected[level - 1] === id) && existing.length) {
            return existing.filter(row => !row.disabled)
          }
          const { data } = await listCustomerRegions(id)
          if (level === 0 && sequence === this.sequence) this.countryFromRegions = data.default_country_id
          return data.data
        }
        const lists = await Promise.all(parentIds.map(children))
        if (sequence !== this.sequence) return
        // 内贸默认国家仅用于展开省份，不修改父表单的空值或触发脏改。
        const defaultId = this.defaultCountryId || (this.useDefaultCountry && this.countryFromRegions)
        if (!value && defaultId) {
          const country = lists[0].find(row => Number(row.id) === Number(defaultId) && !row.disabled)
          if (country) {
            path.push(country)
            lists.push(await children(Number(country.id), 1))
            if (sequence !== this.sequence) return
          }
        }
        this.selected = path.map(row => Number(row.id))
        this.options = [[], [], [], []].map((_, index) => lists[index] || [])
        path.forEach((row, index) => {
          if (!this.options[index].some(option => Number(option.id) === Number(row.id))) {
            this.options[index].push({ ...row, disabled: true })
          }
        })
      } catch {
        if (sequence !== this.sequence) return
        this.options = [[], [], [], []]
        this.selected = []
        this.failed = true
      } finally {
        if (sequence === this.sequence) {
          this.loading = false
          this.emitPath()
        }
      }
    },
    async selectRegion(level, value) {
      const sequence = ++this.sequence
      this.selected = this.selected.slice(0, level)
      if (value) this.selected.push(Number(value))
      for (let index = level + 1; index < 4; index += 1) this.$set(this.options, index, [])
      this.currentId = this.selected.length ? this.selected[this.selected.length - 1] : null
      this.$emit('input', this.currentId)
      this.failed = false
      if (!value || level === 3) {
        this.emitPath()
        return
      }
      this.loading = true
      this.emitPath()
      try {
        const { data } = await listCustomerRegions(value)
        if (sequence === this.sequence) this.$set(this.options, level + 1, data.data)
      } catch {
        if (sequence === this.sequence) this.failed = true
      } finally {
        if (sequence === this.sequence) {
          this.loading = false
          this.emitPath()
        }
      }
    }
  }
}
</script>

<style scoped>
.customer-region-select {
  min-width: 0;
  container-type: inline-size;
}
.region-select-grid {
  display: grid;
  position: relative;
  min-width: 0;
  box-sizing: border-box;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 6px;
}
.region-loading {
  position: absolute;
  inset: 0;
  z-index: 2;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  min-width: 0;
  border-radius: 5px;
  background: #f8fafc;
  color: #00763f;
  font-size: 12px;
}
.region-select-grid.is-two-col {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}
.region-select-cell {
  min-width: 0;
}
.el-select {
  width: 100%;
}
.region-select-grid:not(.is-two-col) ::v-deep .el-input__inner {
  padding: 0 22px 0 7px;
}
.region-select-grid:not(.is-two-col) ::v-deep .el-input__suffix {
  right: 2px;
}
.region-select-grid:not(.is-two-col) ::v-deep .el-input__icon {
  width: 18px;
}
@media (max-width: 640px) {
  .region-select-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@container (max-width: 330px) {
  .region-select-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
.legacy-region {
  overflow-wrap: anywhere;
  color: #64748b;
  font-size: 12px;
  margin-top: 6px;
}
</style>
