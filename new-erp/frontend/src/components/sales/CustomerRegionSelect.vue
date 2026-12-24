<template>
  <div class="customer-region-select">
    <div class="region-select-grid" :class="{ 'is-two-col': Number(columns) === 2 }">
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
    currentId: null
  }),
  watch: {
    value: {
      immediate: true,
      handler(value) {
        if (Number(value) !== Number(this.currentId) || !this.options[0].length) this.initialize(value)
      }
    },
    defaultCountryId() {
      if (!this.value) this.initialize(null)
    }
  },
  beforeDestroy() { this.sequence += 1 },
  methods: {
    emitPath() {
      const path = this.selected.map((id, level) => {
        const row = this.options[level].find(option => Number(option.id) === id)
        return { id, name: row.name, level }
      })
      // 下级还在加载或加载失败时不能把父级误判为叶节点。
      const children = this.options[path.length] || []
      this.$emit('path-change', path, this.loading || this.failed || children.some(row => !row.disabled))
    },
    async initialize(value) {
      const sequence = ++this.sequence
      this.currentId = value ? Number(value) : null
      this.selected = []
      this.loading = true
      this.failed = false
      this.emitPath()
      try {
        const path = value ? (await getCustomerRegionPath(value)).data : []
        if (sequence !== this.sequence) return
        const parentIds = [0, ...path.slice(0, 3).map(row => Number(row.id))]
        const lists = await Promise.all(parentIds.map(id => listCustomerRegions(id)))
        if (sequence !== this.sequence) return
        // 内贸默认国家仅用于展开省份，不修改父表单的空值或触发脏改。
        if (!value && this.defaultCountryId) {
          const country = lists[0].data.find(row => Number(row.id) === Number(this.defaultCountryId) && !row.disabled)
          if (country) {
            path.push(country)
            lists.push(await listCustomerRegions(country.id))
            if (sequence !== this.sequence) return
          }
        }
        this.selected = path.map(row => Number(row.id))
        this.options = [[], [], [], []].map((_, index) => lists[index] ? lists[index].data : [])
        path.forEach((row, index) => {
          if (!this.options[index].some(option => Number(option.id) === Number(row.id))) {
            this.options[index].push({ ...row, disabled: true })
          }
        })
      } catch (error) {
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
        if (sequence === this.sequence) this.$set(this.options, level + 1, data)
      } catch (error) {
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
  min-width: 0;
  box-sizing: border-box;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 6px;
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
