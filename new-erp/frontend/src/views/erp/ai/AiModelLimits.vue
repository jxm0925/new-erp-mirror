<template>
  <div class="model-limits">
    <div class="inline limit-help">
      <span>{{ personal && !value.clear_total_limits ? '总上限留空时跟随角色' : '留空表示不限' }} · Token 上限最低 1,000，100,000 = 10 万</span>
      <label v-if="personal" class="inline">
        <input type="checkbox" :checked="value.clear_total_limits" @change="setUnlimited($event.target.checked)">
        {{ mixedLimits ? '未指定项不设总上限' : '该员工不设总上限' }}
      </label>
    </div>
    <div class="total-grid">
      <label v-for="field in limitFields" :key="field.key">
        {{ field.label }}
        <input class="input" inputmode="numeric" :value="value[field.key]"
          :disabled="value.clear_total_limits && !mixedLimits" :placeholder="personal && !value.clear_total_limits ? '跟随角色' : '不限'"
          :title="range(field)" @input="update(field.key, $event.target.value)">
      </label>
    </div>

    <div class="inline add-row">
      <strong>分模型单独限额</strong>
      <el-select :value="''" size="small" :placeholder="available.length ? '选择模型添加限额' : '暂无可添加模型'"
        filterable :disabled="!available.length" @change="add">
        <el-option v-for="model in available" :key="modelKey(model)" :label="model.label" :value="modelKey(model)" />
      </el-select>
    </div>
    <p v-if="personal" class="limit-help">每个型号按整行覆盖。行内留空表示该项不限，删除整行可恢复该型号的角色限额。</p>
    <div v-if="rows.length" class="model-table">
      <div class="row header">
        <span>模型</span>
        <span v-for="field in limitFields" :key="field.key">{{ field.short }}</span>
        <span>操作</span>
      </div>
      <div v-for="row in rows" :key="row.key" class="row">
        <div class="row-title">{{ row.name }}<span class="sub-text">{{ row.code }}</span></div>
        <label v-for="field in limitFields" :key="field.key">
          <span>{{ field.short }}</span>
          <input class="input" inputmode="numeric" :value="row.limits[field.key]" :aria-label="row.name + field.short"
            :title="range(field)" placeholder="不限" @input="edit(row.key, field.key, $event.target.value)">
        </label>
        <button type="button" class="link-btn danger" @click="remove(row.key)">删除</button>
      </div>
    </div>
    <p v-else class="limit-help">{{ personal ? '各模型沿用角色限额' : '尚未单独限制模型用量' }}</p>
  </div>
</template>

<script>
import { modelKey, limitFields } from './aiModelPolicy'

export default {
  name: 'AiModelLimits',
  props: {
    value: { type: Object, required: true },
    models: { type: Array, required: true },
    personal: Boolean
  },
  data() {
    return { limitFields }
  },
  computed: {
    mixedLimits() {
      // 已有特批可以同时清除继承值并保留个别明确上限。编辑其他字段时不能顺带删除这些上限。
      return this.value.clear_total_limits && limitFields.some(field => !!this.value[field.key])
    },
    available() {
      return this.models.filter(model => !this.value.model_limits[modelKey(model)])
    },
    rows() {
      return Object.entries(this.value.model_limits).map(([key, limits]) => {
        const [code, name] = key.split('::')
        const active = this.models.some(model => modelKey(model) === key)
        return { key, name, limits, code: active ? code : code + ' · 已停用' }
      })
    }
  },
  methods: {
    modelKey,
    range(field) { return field.min + ' 至 ' + field.max + ' 的整数' },
    update(key, item) {
      this.$emit('input', { ...this.value, [key]: item })
    },
    setUnlimited(checked) {
      const next = { ...this.value, clear_total_limits: checked }
      if (checked) limitFields.forEach(({ key }) => { next[key] = null })
      this.$emit('input', next)
    },
    add(key) {
      if (!key || this.value.model_limits[key]) return
      this.update('model_limits', { ...this.value.model_limits, [key]: {} })
    },
    edit(key, field, value) {
      const map = this.value.model_limits
      this.update('model_limits', { ...map, [key]: { ...map[key], [field]: value } })
    },
    remove(key) {
      const next = { ...this.value.model_limits }
      delete next[key]
      this.update('model_limits', next)
    }
  }
}
</script>

<style scoped src="./aiMcpDialog.css"></style>
<style scoped>
.model-limits {
  container-type: inline-size;
  font-size: 13px;
}

.limit-help {
  margin: 0;
  color: var(--text-sub);
  font-size: 12px;
  justify-content: space-between;
}

.limit-help label {
  cursor: pointer;
  color: var(--text);
}

.total-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
  margin: 10px 0 20px;
}

.total-grid label {
  display: grid;
  gap: 5px;
  font-size: 12px;
  color: #475569;
}

.input {
  width: 100%;
  height: 32px;
  padding: 0 8px;
  font-variant-numeric: tabular-nums;
  font-size: 13px;
}

.input::placeholder {
  color: var(--text-muted);
}

.add-row {
  justify-content: space-between;
  margin-bottom: 8px;
}

.add-row .el-select {
  width: min(226px, 100%);
}

.model-table {
  margin-top: 8px;
  border: 1px solid #e6ece9;
  border-radius: 8px;
  font-size: 12px;
}

.row {
  display: grid;
  grid-template-columns: minmax(0, 1.45fr) repeat(4, minmax(0, 1fr)) 38px;
  gap: 8px;
  padding: 9px 12px;
  align-items: center;
}

.row + .row {
  border-top: 1px solid #edf1f5;
}

.header {
  background: #f8fafc;
  color: #475569;
  font-weight: 600;
  border-radius: 8px 8px 0 0;
}

.row label span {
  display: none;
}

@container (max-width: 640px) {
  .total-grid,
  .row {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .header {
    display: none;
  }

  .row-title {
    grid-column: 1 / -1;
    grid-row: 1;
    padding-right: 50px;
  }

  .row label span {
    display: block;
    margin-bottom: 4px;
    color: var(--text-sub);
  }

  .row .link-btn {
    justify-self: end;
    grid-area: 1 / 1 / 2 / -1;
  }

}

@media (max-width: 780px) {
  .total-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
