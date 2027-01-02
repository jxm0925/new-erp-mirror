<template>
  <div class="template-picker">
    <div class="template-filters">
      <el-input v-model="keyword" size="small" prefix-icon="el-icon-search" clearable
        placeholder="搜索模板名称或 PROC- 编码" aria-label="搜索审批模板" @input="page = 1" />
      <slot />
    </div>
    <div v-if="filtered.length" class="template-grid">
      <button v-for="item in visible" :key="item.process_code" type="button" class="template-option"
        :aria-pressed="String(selectedCodes.includes(item.process_code))"
        :disabled="disabled || !!unavailable[item.process_code] ||
          (limit && selectedCodes.length >= limit && !selectedCodes.includes(item.process_code))"
        @click="$emit('pick', item.process_code)">
        <i class="check el-icon-check" aria-hidden="true"></i>
        <span class="template-info">
          <strong>{{ item.name && item.name !== item.process_code ? item.name : '未命名模板' }}</strong>
          <small v-if="unavailable[item.process_code]" class="occupied">{{ unavailable[item.process_code] }}</small>
          <code>{{ item.process_code }}</code>
          <small>修改于 {{ item.updated_at || '暂无记录' }}</small>
        </span>
      </button>
    </div>
    <p v-else class="empty">{{ keyword.trim() ? '没有符合条件的模板' : emptyText }}</p>
    <el-pagination v-if="filtered.length > pageSize" class="template-pager" background
      layout="total, prev, pager, next" :pager-count="5" :total="filtered.length"
      :page-size="pageSize" :current-page.sync="page" />
  </div>
</template>

<script>
export default {
  name: 'DingTalkTemplatePicker',
  props: {
    templates: { type: Array, required: true },
    selectedCodes: { type: Array, required: true },
    unavailable: { type: Object, default: () => Object.create(null) },
    disabled: Boolean,
    limit: Number,
    emptyText: { type: String, default: '未找到可见的企业审批模板' }
  },
  data() {
    return { keyword: '', page: 1, pageSize: 10 }
  },
  computed: {
    filtered() {
      const query = this.keyword.trim().toLowerCase()
      if (!query) return this.templates
      return this.templates.filter(item => item.process_code.toLowerCase().includes(query) ||
        (item.name || '').toLowerCase().includes(query))
    },
    visible() {
      const start = (this.page - 1) * this.pageSize
      return this.filtered.slice(start, start + this.pageSize)
    }
  },
  watch: {
    templates() { this.page = 1 }
  }
}
</script>

<style scoped>
.template-picker,
.template-picker * {
  min-width: 0;
  box-sizing: border-box;
}
.template-picker {
  container: ding-picker / inline-size;
  padding: 12px;
  border: 1px solid #e2e8f0;
  border-radius: 9px;
  background: #f8fafc;
}
.template-filters,
.template-pager {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}
.template-filters > .el-input {
  flex: 1 1 240px;
}
.template-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
  margin-top: 10px;
}
.template-option {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 10px 12px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #fff;
  color: #1e293b;
  text-align: left;
  font: inherit;
  cursor: pointer;
}
.template-option:hover:enabled,
.template-option[aria-pressed="true"] {
  border-color: #008b4b;
  color: #00763f;
}
.template-option:focus-visible {
  outline: 2px solid #008b4b;
}
.template-option:disabled {
  cursor: not-allowed;
}
.template-option:disabled[aria-pressed="false"] {
  background: #f1f5f9;
  color: #64748b;
}
.template-option[aria-pressed="true"] {
  background: #f0fdf4;
}
.check {
  flex: none;
  margin-top: 2px;
  padding: 1px;
  border: 1px solid #cbd5e1;
  border-radius: 4px;
  color: transparent;
  font-size: 12px;
  font-weight: 700;
}
[aria-pressed="true"] .check {
  background: #008b4b;
  border-color: #008b4b;
  color: #fff;
}
.template-info {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 2px 8px;
  overflow-wrap: anywhere;
}
.template-info code,
.template-info small {
  flex-basis: 100%;
  font-size: 12px;
  line-height: 1.5;
  color: #64748b;
}
.template-info .occupied {
  flex-basis: auto;
  border-radius: 5px;
  padding: 0 6px;
  background: #e2e8f0;
  color: #475569;
}
.empty {
  text-align: center;
  margin: 20px 0 10px;
  color: #64748b;
}
.template-pager {
  justify-content: flex-end;
  padding: 0;
  gap: 6px 0;
  margin-top: 12px;
}
@container ding-picker (max-width: 754px) {
  .template-picker .template-filters + .template-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>

<style>
@container ding-picker (max-width: 480px) {
  .template-picker .template-pager.el-pagination.is-background .el-pager li,
  .template-picker .template-pager.el-pagination.is-background button {
    min-width: 22px;
    margin: 0 2px;
    padding: 0;
  }
}
</style>
