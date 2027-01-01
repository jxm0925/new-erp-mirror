import { getCrmProgressCatalog, getCrmRules } from '@/api/erp/crm'

export function customerProfileOptions(rules = {}) {
  return {
    customer_grade: rules.customer_grades || [],
    industry: rules.customer_industries || [],
    purchasing_power: rules.purchasing_powers || []
  }
}

// 业务线与客户池共用有部门范围的目录，客户画像只读取当前用户可用的 CRM 规则。
export function loadCustomerCatalog({ optionalRules = false } = {}) {
  const token = localStorage.getItem('erp_token')
  // 列表的画像筛选可以独立降级，编辑窗口仍需提示规则加载失败。
  const rulesRequest = getCrmRules().catch(error => {
    if (!optionalRules) throw error
    return { data: {} }
  })
  return Promise.all([getCrmProgressCatalog(), rulesRequest]).then(([catalog, rules]) => {
    if (token !== localStorage.getItem('erp_token')) throw new Error('登录会话已变化')
    return {
      ...(catalog.data.data || catalog.data),
      customer_profile_options: customerProfileOptions(rules.data.data || rules.data)
    }
  })
}
