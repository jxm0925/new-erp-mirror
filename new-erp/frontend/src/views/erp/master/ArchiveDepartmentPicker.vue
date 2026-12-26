<template>
  <div class="archive-department-picker">
    <el-radio-group v-if="companyAdmin" :value="level" :disabled="disabled" @input="changeLevel">
      <el-radio label="company">公司级（全公司通用）</el-radio>
      <el-radio label="department">部门级（指定单个部门）</el-radio>
    </el-radio-group>
    <template v-if="level === 'department'">
      <span v-if="!companyAdmin && departments.length === 1" class="department-name">{{ departments[0].name }}</span>
      <el-select v-else :value="selectedId" size="small" filterable placeholder="请选择所属部门"
        :disabled="disabled" @input="$emit('input', [$event])">
        <el-option v-for="item in departments" :key="item.id" :value="item.id" :label="item.pathLabel">
          <span :style="{ paddingLeft: item.depth * 12 + 'px' }">{{ item.branchPrefix }}{{ item.name }}</span>
        </el-option>
      </el-select>
    </template>
    <div v-if="!level" class="scope-help">历史配置绑定了多个部门，请改为公司级或指定一个部门。</div>
    <div v-else-if="level === 'department'" class="scope-help">下级部门自动继承此配置。</div>
  </div>
</template>

<script>
export default {
  name: 'ArchiveDepartmentPicker',
  props: {
    companyAdmin: Boolean,
    departments: { type: Array, required: true },
    value: { type: Array, required: true },
    disabled: Boolean
  },
  data () {
    const level = this.companyAdmin && !this.value.length ? 'company' : 'department'
    return { level: this.value.length > 1 ? '' : level }
  },
  computed: {
    selectedId () {
      return this.departments.some(item => item.id === this.value[0]) ? this.value[0] : null
    }
  },
  methods: {
    changeLevel (level) {
      this.level = level
      this.$emit('input', [])
    },
    validate () {
      // 部门级尚未选择时同样是空数组，必须阻止保存，避免误建为公司级。
      if (this.level === 'company' && this.companyAdmin && !this.value.length) return true
      if (this.level === 'department' && this.value.length === 1 && this.selectedId) return true
      this.$message.warning(this.level ? '请选择所属部门' : '请选择公司级或指定单个部门')
      return false
    }
  }
}
</script>

<style scoped>
.archive-department-picker,
.archive-department-picker .el-radio-group {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  min-width: 0;
  gap: 8px 16px;
  box-sizing: border-box;
}
.archive-department-picker .el-radio-group {
  width: 100%;
  min-height: 32px;
}
.archive-department-picker .el-radio {
  margin-right: 0;
}
.archive-department-picker ::v-deep .el-radio:focus:not(.is-focus):not(:active):not(.is-disabled) .el-radio__inner {
  box-shadow: 0 0 0 2px #008b4b;
}
.archive-department-picker .el-select {
  width: 100%;
  max-width: 360px;
  min-width: 0;
}
.department-name {
  color: #334155;
  font-weight: 600;
  overflow-wrap: anywhere;
}
.scope-help {
  font-size: 12px;
  line-height: 1.5;
  color: #64748b;
}
</style>
