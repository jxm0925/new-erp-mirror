<template>
  <div v-if="meta.department_legacy_id == null && meta.departments.length" class="att-toolbar department-field">
    <strong>{{ label }}</strong>
    <el-select :value="value || ''" :aria-label="label" :disabled="disabled" size="small" filterable
      popper-class="att-popper" @change="$emit('change', $event || null)">
      <el-option v-if="allLabel" value="" :label="allLabel" />
      <el-option v-for="dept in meta.departments" :key="dept.legacy_id" :value="dept.legacy_id" :label="dept.name" />
    </el-select>
  </div>
</template>

<script>
export default {
  name: 'AttendanceDepartmentSelect',
  props: {
    meta: { type: Object, required: true },
    value: Number,
    allLabel: { type: String, default: '' },
    label: { type: String, default: '规则部门' },
    disabled: Boolean
  }
}
</script>

<style scoped>
.department-field {
  gap: 6px;
  font-size: 13px;
  color: #475569;
}

.department-field .el-select {
  width: 164px;
}
</style>
