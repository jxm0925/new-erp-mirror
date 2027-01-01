<template>
  <div v-if="options.length" class="inherited-options">
    <strong>通用下单选配属性</strong>
    <span>继承自商品，SKU 有 BOM 选配时以 BOM 为准。</span>
    <div v-for="item in options" :key="item.option_code" class="inherited-option">
      <b>{{ item.option_name }}</b>
      <el-tag size="mini" :type="item.is_required ? 'warning' : 'info'">{{ item.is_required ? '必填' : '可选' }}</el-tag>
      <span>{{ item.option_values.join(' / ') }}{{ item.allow_custom ? '（可自定义）' : '' }}</span>
      <span v-if="item.default_value">默认值 {{ item.default_value }}</span>
    </div>
  </div>
</template>

<script>
export default {
  name: 'ProductOptionSummary',
  props: { options: { type: Array, default: () => [] } }
}
</script>

<style scoped>
.inherited-options {
  margin-top: 12px;
  color: #64748b;
  font-size: 13px;
  line-height: 1.6;
  overflow-wrap: anywhere;
}
.inherited-options strong {
  color: #334155;
  margin-right: 8px;
}
.inherited-option {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 10px;
  align-items: center;
  margin-top: 8px;
}
.inherited-option b {
  color: #00763f;
}
</style>
