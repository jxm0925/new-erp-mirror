<template>
  <section class="staff-page-container system-frame">
    <header class="page-head">
      <div class="head-left">
        <span class="head-icon"><i class="el-icon-s-custom" /></span>
        <div class="title-row">
          <h1 class="page-title">业务员档案</h1>
          <el-tag size="small" type="success" effect="plain">共 {{ total }} 条档案</el-tag>
        </div>
      </div>
      <div class="head-actions">
        <el-button size="small" icon="el-icon-refresh" :loading="loading" @click="refresh">刷新</el-button>
        <el-button v-if="$can('system.business_staff.save')" size="small" icon="el-icon-setting" @click="typesVisible = true">管理岗位类型</el-button>
        <el-button v-if="$can('system.business_staff.save')" size="small" type="success" icon="el-icon-plus" @click="openForm()">登记业务员</el-button>
      </div>
    </header>

    <div class="erp-page-tip">
      <i class="el-icon-info" />
      <span>有效档案用于业务选人。调岗或离职时可停用档案或设置失效日期，保留历史记录。操作权限仍由角色授权决定。</span>
    </div>

    <section class="metric-overview-grid">
      <button
        v-for="item in summary"
        :key="item.staff_type"
        type="button"
        class="metric-card"
        :class="{ active: filters.staff_type === item.staff_type }"
        :aria-pressed="filters.staff_type === item.staff_type"
        :title="item.description || item.label"
        @click="filterType(item.staff_type)"
      >
        <div class="metric-icon-box"><i :class="item.icon" /></div>
        <div class="metric-info">
          <span class="metric-label">{{ item.label }}</span>
          <div><strong class="metric-val">{{ item.enabled }}</strong> <span class="metric-sub">启用</span></div>
          <span v-if="item.disabled" class="metric-sub">已停用 {{ item.disabled }}</span>
        </div>
      </button>
    </section>

    <section class="table-container-card">
      <div class="filter-toolbar">
        <div class="filter-fields">
          <div class="filter-item">
            <span class="filter-label">关键字</span>
            <el-input v-model.trim="filters.keyword" size="small" clearable placeholder="姓名 / 账号 / 手机" class="filter-input" @keyup.enter.native="query" />
          </div>
          <div class="filter-item">
            <span class="filter-label">类型</span>
            <el-select v-model="filters.staff_type" size="small" clearable placeholder="全部类型" class="filter-select">
              <el-option v-for="item in options.types" :key="item.value" :label="item.label" :value="item.value" />
            </el-select>
          </div>
          <div class="filter-item">
            <span class="filter-label">所属部门</span>
            <el-select v-model="filters.department_id" size="small" clearable filterable placeholder="全部部门" class="filter-select">
              <el-option v-for="item in options.departments" :key="item.id" :label="item.name" :value="item.id" />
            </el-select>
          </div>
          <div class="filter-item">
            <span class="filter-label">状态</span>
            <el-select v-model="filters.status" size="small" clearable placeholder="全部状态" class="filter-select">
              <el-option label="启用" value="enabled" />
              <el-option label="停用" value="disabled" />
            </el-select>
          </div>
        </div>
        <div class="filter-actions">
          <el-button size="small" type="success" icon="el-icon-search" @click="query">查询</el-button>
          <el-button size="small" icon="el-icon-refresh-left" @click="reset">重置</el-button>
        </div>
      </div>

      <div class="table-wrap">
        <el-table v-loading="loading" :data="rows" border size="small" empty-text="暂无业务员档案">
          <el-table-column label="员工" min-width="130">
            <template slot-scope="{ row }">
              <div class="user-cell">
                <strong>{{ row.nickname || row.username || `账号 ${row.user_legacy_id}` }}</strong>
                <span>{{ row.username }}<template v-if="row.mobile"> · {{ row.mobile }}</template></span>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="岗位 / 部门" min-width="105">
            <template slot-scope="{ row }">
              <el-tag size="mini" :type="row.staff_type_enabled ? 'success' : 'info'" effect="plain">{{ row.staff_type_label }}</el-tag>
              <div class="secondary">{{ row.department_name || '—' }}</div>
            </template>
          </el-table-column>
          <el-table-column label="生效期间" min-width="96">
            <template slot-scope="{ row }">
              <span v-if="!row.effective_from && !row.effective_to">长期有效</span>
              <template v-else>
                <div>{{ row.effective_from || '不限' }}</div>
                <div>{{ row.effective_to || '长期' }}</div>
              </template>
            </template>
          </el-table-column>
          <el-table-column label="状态" min-width="108">
            <template slot-scope="{ row }">
              <el-tag v-if="row.is_effective" size="mini" type="success">有效</el-tag>
              <el-tooltip v-else :content="row.inactive_reason || '无效'" placement="top">
                <el-tag size="mini" type="info">{{ row.inactive_reason || '无效' }}</el-tag>
              </el-tooltip>
            </template>
          </el-table-column>
          <el-table-column label="来源 / 备注" min-width="100">
            <template slot-scope="{ row }">
              {{ sourceLabel(row.source) }}
              <div class="secondary">{{ row.remark || '—' }}</div>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="132" align="center">
            <template slot-scope="{ row }">
              <el-button v-if="$can('system.business_staff.save')" type="text" size="mini" @click="openForm(row)">编辑</el-button>
              <el-button v-if="$can('system.business_staff.save')" type="text" size="mini" :disabled="!row.staff_type_enabled && row.status !== 'enabled'" @click="toggleStatus(row)">{{ row.status === 'enabled' ? '停用' : '启用' }}</el-button>
              <el-button v-if="$can('system.business_staff.delete')" type="text" size="mini" class="danger-link" @click="remove(row)">删除</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <footer class="table-pagination-footer">
        <el-pagination
          background
          layout="total, sizes, prev, pager, next, jumper"
          :current-page="page"
          :page-size="pageSize"
          :page-sizes="[10, 20, 50, 100]"
          :total="total"
          @size-change="size => { pageSize = size; page = 1; load() }"
          @current-change="current => { page = current; load() }"
        />
      </footer>
    </section>

    <el-dialog
      :title="form.id ? '编辑业务员档案' : '登记业务员'"
      :visible.sync="formVisible"
      append-to-body
      width="640px"
      custom-class="system-management-dialog"
      :close-on-click-modal="false"
    >
      <el-form ref="form" :model="form" :rules="rules" label-position="top" size="small" class="form-grid">
        <el-form-item label="员工账号" prop="user_legacy_id">
          <el-input
            :value="selectedUser ? userLabel(selectedUser) : ''"
            readonly
            :disabled="!!form.id"
            placeholder="选择员工账号"
            suffix-icon="el-icon-search"
            @click.native="!form.id && (pickerVisible = true)"
            @keyup.enter.native="!form.id && (pickerVisible = true)"
          />
        </el-form-item>
        <el-form-item label="业务员类型" prop="staff_type">
          <el-input v-if="form.id" :value="form.staff_type_label" disabled />
          <el-select v-else v-model="form.staff_type" placeholder="请选择类型">
            <el-option v-for="item in options.types" :key="item.value" :label="item.label" :value="item.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="所属部门 / 业务组">
          <el-select v-model="form.department_legacy_id" clearable filterable placeholder="可不选">
            <el-option v-for="item in options.departments" :key="item.id" :label="item.name" :value="item.id" />
          </el-select>
        </el-form-item>
        <el-form-item label="状态" prop="status">
          <el-radio-group v-model="form.status">
            <el-radio label="enabled" :disabled="form.staff_type_enabled === false">启用</el-radio>
            <el-radio label="disabled">停用</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="生效日期">
          <el-date-picker v-model="form.effective_from" type="date" value-format="yyyy-MM-dd" placeholder="不限" />
        </el-form-item>
        <el-form-item label="失效日期">
          <el-date-picker v-model="form.effective_to" type="date" value-format="yyyy-MM-dd" placeholder="长期有效" />
        </el-form-item>
        <el-form-item label="备注" class="full-width">
          <el-input v-model="form.remark" type="textarea" :rows="2" maxlength="500" show-word-limit />
        </el-form-item>
      </el-form>
      <div slot="footer">
        <el-button size="small" @click="formVisible = false">取消</el-button>
        <el-button size="small" type="success" :loading="saving" @click="submit">保存</el-button>
      </div>
    </el-dialog>
    <system-record-picker
      :visible.sync="pickerVisible"
      :request="searchUsers"
      :config="{ title: '选择员工账号' }"
      :categories="departmentCategories"
      :columns="userColumns"
      :multiple="false"
      :value="selectedUser ? [selectedUser] : []"
      placeholder="姓名 / 登录账号 / 手机号"
      @confirm="selectUser"
    />
    <business-staff-types-dialog v-if="typesVisible" @close="typesVisible = false" @changed="refresh" />
  </section>
</template>

<script>
import { createTabRefreshMixin } from '@/mixins/tabRefresh'
import { listBusinessStaff, getBusinessStaffOptions, saveBusinessStaff, deleteBusinessStaff } from '@/api/erp/rbac'
import { parseSystemArray } from '@/utils/systemManagement'
import SystemRecordPicker from '@/components/system/SystemRecordPicker.vue'
import BusinessStaffTypesDialog from './BusinessStaffTypesDialog.vue'
import '@/styles/system-management.css'

const emptyFilters = () => ({ keyword: '', staff_type: '', department_id: '', status: '' })
const emptyForm = (staffType = '') => ({ id: null, user_legacy_id: null, staff_type: staffType, department_legacy_id: null, status: 'enabled', effective_from: null, effective_to: null, remark: '', expected_version: null })

export default {
  mixins: [createTabRefreshMixin(function () {
    if (!this.loading && !this.saving) this.refresh()
  })],
  name: 'SystemBusinessStaff',
  components: { BusinessStaffTypesDialog, SystemRecordPicker },
  data: () => ({
    loading: false,
    saving: false,
    typesVisible: false,
    pickerVisible: false,
    rows: [],
    total: 0,
    page: 1,
    pageSize: 10,
    summary: [],
    filters: emptyFilters(),
    options: { types: [], departments: [] },
    selectedUser: null,
    userColumns: [
      { prop: 'username', label: '登录账号' },
      { prop: 'nickname', label: '姓名' },
      { prop: 'department_names', label: '部门', format: row => parseSystemArray(row.department_names).join('、') || '—' }
    ],
    formVisible: false,
    form: emptyForm(),
    rules: {
      user_legacy_id: [{ required: true, message: '请选择员工账号', trigger: 'change' }],
      staff_type: [{ required: true, message: '请选择业务员类型', trigger: 'change' }],
      status: [{ required: true, message: '请选择状态', trigger: 'change' }]
    }
  }),
  computed: {
    departmentCategories() {
      return this.options.departments.map(item => ({ id: item.id, category_name: item.name }))
    }
  },
  created() {
    this.refresh()
  },
  methods: {
    async refresh() {
      try {
        const { data } = await getBusinessStaffOptions()
        this.options = { types: data.types || [], departments: data.departments || [] }
        if (this.filters.staff_type && !this.options.types.some(type => type.value === this.filters.staff_type)) {
          this.filters.staff_type = ''
          this.page = 1
        }
        await this.load()
      } catch (error) {
        this.$message.error(error.userMessage || '业务员档案加载失败')
      }
    },
    async load() {
      this.loading = true
      try {
        const { data } = await listBusinessStaff({ ...this.filters, page: this.page, per_page: this.pageSize })
        this.rows = data.data || []
        this.total = (data.meta && data.meta.total) || 0
        this.summary = data.summary || []
      } catch (error) {
        this.$message.error(error.userMessage || '业务员档案加载失败')
      } finally {
        this.loading = false
      }
    },
    query() { this.page = 1; this.load() },
    reset() { this.filters = emptyFilters(); this.query() },
    filterType(type) {
      this.filters.staff_type = this.filters.staff_type === type ? '' : type
      this.query()
    },
    sourceLabel(source) {
      return { manual: '手工登记', sso: '统一身份同步', legacy_flag: '旧标记迁移' }[source] || source || '—'
    },
    userLabel(user) {
      const departments = parseSystemArray(user.department_names)
      return `${user.nickname || user.username}（${user.username}）${departments.length ? ' · ' + departments.join('、') : ''}`
    },
    async searchUsers({ category_id, ...params }) {
      const { data } = await getBusinessStaffOptions({ ...params, department_id: category_id })
      return { data: { data: data.users, meta: data.meta } }
    },
    selectUser([user]) {
      this.selectedUser = user
      this.form.user_legacy_id = user.id
      this.$refs.form.clearValidate('user_legacy_id')
      if (this.form.department_legacy_id) return
      const name = parseSystemArray(user.department_names)[0]
      const department = name && this.options.departments.find(item => item.name === name)
      if (department) this.form.department_legacy_id = department.id
    },
    openForm(row) {
      this.form = row
        ? { ...emptyForm(), ...row, expected_version: row.business_version }
        : emptyForm(this.filters.staff_type || this.options.types[0]?.value)
      this.selectedUser = row ? { id: row.user_legacy_id, username: row.username, nickname: row.nickname } : null
      this.formVisible = true
      this.$nextTick(() => this.$refs.form && this.$refs.form.clearValidate())
    },
    payload(form) {
      const data = {
        department_legacy_id: form.department_legacy_id || null,
        status: form.status,
        effective_from: form.effective_from || null,
        effective_to: form.effective_to || null,
        remark: form.remark || null
      }
      return form.id
        ? { ...data, id: form.id, expected_version: form.expected_version }
        : { ...data, user_legacy_id: form.user_legacy_id, staff_type: form.staff_type }
    },
    submit() {
      this.$refs.form.validate(async valid => {
        if (!valid) return
        this.saving = true
        try {
          await saveBusinessStaff(this.payload(this.form))
          this.$message.success('业务员档案已保存')
          this.formVisible = false
          this.load()
        } catch (error) {
          this.$message.error(error.userMessage || '业务员档案保存失败')
        } finally {
          this.saving = false
        }
      })
    },
    async toggleStatus(row) {
      const next = row.status === 'enabled' ? 'disabled' : 'enabled'
      if (next === 'disabled') {
        if (!await this.$confirm(`停用后 ${row.nickname || row.username} 不能再被选为${row.staff_type_label}，历史单据不受影响。确定停用？`, '停用业务员', { type: 'warning' }).catch(() => false)) return
      }
      try {
        await saveBusinessStaff(this.payload({ ...row, status: next, expected_version: row.business_version }))
        this.$message.success(next === 'enabled' ? '已启用' : '已停用')
        this.load()
      } catch (error) {
        this.$message.error(error.userMessage || '档案状态修改失败')
      }
    },
    async remove(row) {
      if (!await this.$confirm(`确定删除 ${row.nickname || row.username} 的${row.staff_type_label}档案？已有单据的档案只能停用。`, '删除档案', { type: 'warning' }).catch(() => false)) return
      try {
        await deleteBusinessStaff(row.id, { expected_version: row.business_version })
        this.$message.success('已删除')
        if (this.rows.length === 1 && this.page > 1) this.page--
        this.load()
      } catch (error) {
        this.$message.error(error.userMessage || '删除业务员档案失败')
      }
    }
  }
}
</script>

<style scoped>
.staff-page-container {
  padding: 16px 20px;
  background: #f8fafc;
  min-height: calc(100vh - 90px);
}
.page-head,
.table-container-card,
.metric-card {
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  min-width: 0;
}
.page-head,
.head-left,
.head-actions,
.title-row,
.filter-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  min-width: 0;
}
.page-head {
  justify-content: space-between;
  padding: 16px 20px;
  margin-bottom: 14px;
}
.head-icon,
.metric-icon-box {
  display: grid;
  place-items: center;
  width: 36px;
  height: 36px;
  border-radius: 8px;
  background: #eaf7ef;
  color: #008b4b;
  font-size: 20px;
  flex-shrink: 0;
}
.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: #0f172a;
}
.head-actions .el-button,
.filter-actions .el-button {
  margin: 0;
}
.metric-overview-grid {
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: 10px;
  margin-bottom: 16px;
}
.metric-card {
  padding: 12px;
  display: flex;
  align-items: center;
  gap: 10px;
  cursor: pointer;
  text-align: left;
  font-family: inherit;
}
.metric-card:hover {
  border-color: #cbd5e1;
}
.metric-card.active {
  border-color: #008b4b;
  box-shadow: 0 2px 8px rgba(0, 139, 75, 0.12);
}
.metric-info {
  display: flex;
  flex-direction: column;
  min-width: 0;
  overflow-wrap: anywhere;
}
.metric-label,
.metric-sub,
.user-cell span,
.secondary {
  font-size: 12px;
  color: #64748b;
}
.metric-val {
  display: inline-block;
  font-size: 22px;
  font-weight: 700;
  color: #0f172a;
  line-height: 1.2;
  margin-top: 3px;
}
.table-container-card {
  overflow: hidden;
}
.filter-toolbar {
  padding: 12px 16px;
  border-bottom: 1px solid #f1f5f9;
  justify-content: space-between;
}
.filter-fields {
  display: grid;
  grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr) minmax(0, 1.2fr) minmax(0, .9fr);
  gap: 10px;
  flex: 1;
  min-width: 0;
}
.filter-item,
.filter-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
}
.filter-label {
  font-size: 12px;
  color: #475569;
  font-weight: 500;
  white-space: nowrap;
}
.filter-input,
.filter-select {
  min-width: 0;
  width: 100%;
}
.table-wrap {
  padding: 12px 16px;
  min-width: 0;
}
.table-wrap ::v-deep .cell {
  overflow-wrap: anywhere;
}
.form-grid ::v-deep .el-date-editor {
  width: 100%;
}
.table-wrap ::v-deep .el-tag {
  white-space: normal;
  overflow-wrap: anywhere;
  height: auto;
  max-width: 100%;
}
.table-wrap ::v-deep .el-button.is-disabled {
  color: #94a3b8;
}
.user-cell {
  display: flex;
  flex-direction: column;
  line-height: 1.5;
}
.table-pagination-footer {
  display: flex;
  justify-content: flex-end;
  padding: 10px 16px 14px;
}
.table-pagination-footer .el-pagination {
  max-width: 100%;
  display: flex;
  flex-wrap: wrap;
  row-gap: 8px;
}
@media (max-width: 1320px) {
  .metric-card {
    gap: 7px;
    padding: 10px;
  }
  .metric-icon-box {
    width: 30px;
    height: 30px;
    font-size: 17px;
  }
}
@media (max-width: 1180px) {
  .metric-overview-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
  .filter-fields {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .filter-label {
    flex: 0 0 48px;
  }
  .table-wrap ::v-deep .cell {
    padding: 0 6px;
  }
}
@media (max-width: 900px) {
  .metric-overview-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .filter-fields {
    flex-basis: 100%;
  }
}
@media (max-width: 640px) {
  .staff-page-container {
    padding: 12px;
  }
  .metric-overview-grid,
  .filter-fields {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
