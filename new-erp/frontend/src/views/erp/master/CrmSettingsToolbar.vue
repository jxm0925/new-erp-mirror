<template>
  <div class="settings-toolbar">
    <div class="settings-fields" :class="{ 'with-department': showDepartment }">
      <label>关键词
        <el-input :value="value.keyword" size="small" clearable prefix-icon="el-icon-search" :placeholder="placeholder"
          @input="keyword" @keyup.enter.native="$emit('search')" />
      </label>
      <label>状态
        <el-select :value="value.status" size="small" clearable placeholder="全部状态" @input="filter({ status: $event })">
          <el-option value="enabled" label="启用" />
          <el-option value="disabled" label="停用" />
        </el-select>
      </label>
      <label>归属范围
        <el-select :value="value.scope_level" size="small" placeholder="全部" @input="filter({ scope_level: $event, department_legacy_id: null })">
          <el-option label="全部" value="" />
          <el-option label="公司级" value="company" />
          <el-option :label="companyAdmin ? '部门级' : '仅本部门'" value="department" />
        </el-select>
      </label>
      <label v-if="showDepartment">所属部门
        <el-select :value="value.department_legacy_id" size="small" clearable filterable placeholder="全部部门"
          :disabled="value.scope_level === 'company'" @input="filter({ department_legacy_id: $event || null, scope_level: 'department' })">
          <el-option v-for="item in departments" :key="item.id" :label="item.name" :value="item.id">
            <span :style="{ paddingLeft: item.depth * 12 + 'px' }">{{ item.branchPrefix }}{{ item.name }}</span>
          </el-option>
        </el-select>
      </label>
    </div>
    <div class="settings-actions">
      <el-button size="small" type="success" icon="el-icon-search" @click="$emit('search')">查询</el-button>
      <el-button size="small" icon="el-icon-refresh-left" @click="$emit('reset')">重置</el-button>
    </div>
  </div>
</template>

<script>
export default {
  name: 'CrmSettingsToolbar',
  props: {
    value: { type: Object, required: true },
    placeholder: { type: String, default: '编码 / 名称' },
    companyAdmin: Boolean,
    departments: { type: Array, required: true }
  },
  computed: {
    showDepartment () { return this.companyAdmin || this.departments.length > 1 }
  },
  methods: {
    keyword (value) {
      this.$emit('input', { ...this.value, keyword: value.trim() })
    },
    filter (patch) {
      this.$emit('input', { ...this.value, ...patch })
      this.$emit('search')
    }
  }
}
</script>

<style scoped>
.settings-toolbar,
.settings-fields,
.settings-fields label,
.settings-actions {
  box-sizing: border-box;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 8px;
  white-space: nowrap;
}
.settings-toolbar {
  justify-content: space-between;
  padding: 16px 20px;
  gap: 16px;
  border-bottom: 1px solid #e2e8f0;
  background: #fff;
  color: #475569;
  font-size: 13px;
}
.settings-fields {
  flex: 1;
  display: grid;
  grid-template-columns: minmax(0, 260px) minmax(0, 148px) minmax(0, 176px);
  gap: 14px;
}
.settings-fields.with-department {
  grid-template-columns: minmax(0, 1.2fr) minmax(0, 0.8fr) minmax(0, 0.95fr) minmax(0, 1.35fr);
}
.settings-fields .el-input,
.settings-fields .el-select {
  flex: 1;
  min-width: 0;
}
.settings-actions .el-button + .el-button {
  margin-left: 0;
}
.settings-actions .el-button--success {
  background: #008b4b;
  border-color: #008b4b;
}
.settings-actions .el-button--success:hover,
.settings-actions .el-button--success:focus {
  background: #00763f;
  border-color: #00763f;
}
@media (max-width: 1260px) {
  .settings-toolbar {
    align-items: flex-end;
    padding: 14px;
    gap: 12px;
  }
  .settings-fields,
  .settings-fields.with-department {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
  }
  .settings-fields label {
    display: grid;
    grid-template-columns: 52px minmax(0, 1fr);
    text-align: right;
  }
}
@media (max-width: 910px) {
  .settings-toolbar {
    flex-direction: column;
  }
  .settings-fields {
    width: 100%;
  }
}
@media (max-width: 780px) {
  .settings-fields,
  .settings-fields.with-department {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
