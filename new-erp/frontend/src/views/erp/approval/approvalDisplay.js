const businessNames = {
  SALES_ORDER_CHANGE: '销售订单变更',
  PURCHASE_ORDER: '采购订单',
  PURCHASE_PLAN: '采购计划',
  PURCHASE_RETURN: '采购退货',
  PURCHASE_DEFECT_HANDLING: '采购不合格品处置',
  PAYMENT_REQUEST: '付款申请',
  INVENTORY_ADJUSTMENT: '库存调整',
  BOM: '物料清单',
  CUSTOM_FORM_SUBMISSION: '自定义表单申请',
  CUSTOM_FORM: '自定义表单申请'
}

export function approvalBusinessName (code, dbName) {
  const key = String(code || '').trim()
  const name = String(dbName || '').trim()
  if (name && !/^[a-z0-9_.\s-]+$/i.test(name)) return name
  return businessNames[key.toUpperCase()] || (/[\u4e00-\u9fff]/.test(key) ? key : '其他业务')
}

const statusNames = {
  PENDING: '待审核',
  PENDING_APPROVAL: '待审批',
  PENDING_PAY: '待付款',
  PAID: '已付款',
  WITHDRAWN: '已撤回',
  APPROVED: '已通过',
  REJECTED: '已驳回',
  CONFLICTED: '版本冲突',
  CANCELLED: '已取消',
  BYPASS: '直接放行（不建审单）',
  SKIPPED: '已跳过',
  WAITING: '等待中',
  FAILED: '执行失败'
}

export function approvalStatusText (value) {
  if (!value) return '-'
  return statusNames[String(value).toUpperCase()] || (/[\u4e00-\u9fff]/.test(value) ? value : '未知状态')
}

const recordStatuses = {
  draft: '草稿',
  active: '已生效',
  enabled: '已启用',
  disabled: '已停用',
  submitted: '已提交',
  pending: '待审核',
  need_fix: '待更新码/链',
  partial_refund: '部分退款',
  full_refund: '全额退款',
  concession_pending_approval: '让步接收待审批',
  concession_completed: '让步接收完成',
  concession_rejected: '让步已驳回',
  scrap_pending_approval: '报废待审批',
  scrap_pending_confirmation: '待确认实物报废',
  scrap_completed: '报废完成',
  scrap_rejected: '报废已驳回',
  pending_outbound: '待出库',
  pending_receipt: '待收货',
  partial_received: '部分收货',
  archived: '已归档',
  inactive: '已停用',
  published: '已发布',
  frozen: '已冻结',
  legacy_unknown: '历史状态不详',
  posted: '已过账',
  processing: '处理中',
  completed: '已完成',
  closed: '已关闭',
  confirmed: '已确认',
  partial: '部分完成',
  partially_received: '部分到货',
  received: '已到货',
  not_received: '未到货',
  not_ordered: '未生成订单',
  partially_ordered: '部分生成订单',
  order_generated: '已生成订单'
}

export function recordStatusText (value) {
  const key = String(value || '').toLowerCase()
  return recordStatuses[key] || approvalStatusText(value)
}

const fieldOptions = {
  handling_method: { pending: '待决定', return_supplier: '退供应商', exchange: '换货', repair: '返修', concession: '让步接收', scrap: '报废' },
  handling_status: { pending: '待决定' },
  source_type: { erp: 'ERP', dingtalk: '钉钉' },
  channel: {
    link: '代付链接', token: '电商口令', qrcode: '扫码付款', reimburse: '员工垫付',
    phone: '话费充值', platform: '平台充值', bank: '银行转账', petty: '备用金'
  },
  is_urgent: { 0: '否', 1: '是', true: '是', false: '否' },
  need_receipt: { 0: '否', 1: '是', true: '是', false: '否' },
  management_scope: { office: '办公用品', factory: '工厂物料' },
  tax_mode: { tax_included: '含税', tax_excluded: '未税' },
  bom_type: { standard: '标准', custom: '定制', trial: '试制', temporary: '临时' },
  is_default: { 0: '否', 1: '是', true: '是', false: '否' },
  return_scope: { posted_inventory: '已入库退货', rejected_before_posting: '未入库拒收' },
  finance_fact_status: { pending: '待冻结' },
  receipt_status: { partial: '部分到货', received: '已到货' }
}

export function recordFieldText (key, value) {
  const label = fieldOptions[key]?.[value]
  if (label) return label
  if (key === 'current_step') return recordStatuses[value] || value
  return /(^|_)status$/.test(key) ? recordStatusText(value) : value
}
