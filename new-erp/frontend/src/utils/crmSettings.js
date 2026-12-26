import { crmDepartmentTree } from './crmDepartmentTree'

const modules = {
  'crm-stage-templates': 'stage',
  'crm-source-channels': 'channel',
  'customer-pools': 'pool',
  'business-lines': 'business_line'
}
const legacyPermissions = ['master.base_archive', 'master.base_archive.view', 'master.base_archive.create', 'master.base_archive.delete']

// 菜单父节点可能由角色树自动勾选。路由、页签和计数预取只认具体动作及旧档案权限。
export function crmSettingsReadPermissions (kind) {
  const names = kind ? [modules[kind]] : Object.values(modules)
  return legacyPermissions.concat(names.flatMap(name => ['view', 'create', 'edit', 'delete'].map(action => `crm.settings.${name}.${action}`)))
}

export function canCreateInScope (scope) {
  return !!scope?.permissions?.create && (scope.is_company_admin || scope.managed_department_ids.length > 0)
}

// departments 包括展示继承项所需的上级名称，只有 manageable_departments 可用于筛选和赋值。
export const crmSettingsScope = {
  data () {
    return { scopeContext: null, departmentNames: new Map() }
  },
  computed: {
    companyAdmin () { return !!this.scopeContext?.is_company_admin },
    departmentOptions () {
      const rows = (this.scopeContext?.manageable_departments || []).map(item => ({
        ...item,
        id: item.legacy_id ?? item.id,
        parent_id: item.parent_legacy_id ?? item.parent_id
      }))
      return crmDepartmentTree(rows).filter(item => item.selectable !== false)
    }
  },
  methods: {
    updateScope (data) {
      this.scopeContext = data?.scope_context || null
      this.departmentNames = new Map((data?.departments || []).map(item => [Number(item.legacy_id ?? item.id), item.name]))
      this.$emit('scope-loaded', this.scopeContext)
    },
    departmentName (id) {
      return this.departmentNames.get(Number(id)) || `部门 ${id}`
    },
    initialDepartmentIds () {
      if (this.companyAdmin) return []
      const id = this.scopeContext?.default_department_id || this.departmentOptions[0]?.id
      return id ? [Number(id)] : []
    },
    canEditScoped (row) {
      return !!this.scopeContext?.permissions?.edit && row.can_edit === true
    },
    canDeleteScoped (row) {
      return !!this.scopeContext?.permissions?.delete && row.can_delete === true && !row.is_default && !row.is_legacy_multi_department
    },
    readOnlyReason (row) {
      if (!this.companyAdmin && row.scope_level === 'company') return '仅管理员可维护'
      if (row.is_legacy_multi_department) return '历史多部门配置'
      if (!this.companyAdmin && !this.scopeContext?.managed_department_ids.includes(Number(row.department_legacy_ids?.[0]))) return '上级部门配置'
      return '只读'
    }
  }
}
