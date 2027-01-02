// 接口金额为十进制字符串，整数部分可能超过 JS 安全整数范围。分为单位计算，避免差额提示和原单相差一分。
function cents(value) {
  const parts = /^(-?)(\d+)(?:\.(\d{0,2}))?$/.exec(String(value ?? 0))
  if (!parts) return BigInt(0)
  return BigInt(parts[1] + parts[2] + (parts[3] || '').padEnd(2, '0'))
}

export function subtractMoney(a, b) {
  const delta = cents(a) - cents(b)
  const digits = delta.toString().replace('-', '').padStart(3, '0')
  return (delta < 0 ? '-' : '') + digits.slice(0, -2) + '.' + digits.slice(-2)
}

export function money(value, currency) {
  return (currency ? currency + ' ' : '') + subtractMoney(value, 0).replace(/\B(?=(\d{3})+\.)/g, ',')
}

const statuses = {
  pending_approval: '待审批', pending_pay: '待付款', need_fix: '待更新码/链', paid: '已付款',
  partial_refund: '部分退款', full_refund: '全额退款', rejected: '已驳回', withdrawn: '已撤回'
}

export const statusLabel = status => statuses[status] || status
export const tones = Object.freeze({
  pending_approval: 'amber', pending_pay: 'amber', need_fix: 'red', rejected: 'red', paid: 'green', partial_refund: 'purple', full_refund: 'purple',
  reimburse: 'amber', token: 'teal', platform: 'teal', link: 'green', dingtalk: 'green', qrcode: 'purple'
})

export const validAmount = value => /^\d{1,16}(\.\d{1,2})?$/.test(value) && /[1-9]/.test(value)

// 列表、详情和嵌套弹窗共用同一权限交集。提交前仍由后端核对本人身份、状态和版本。
export function availableActions(row, permissions, legacyId) {
  if (!row) return []
  if (!permissions.view) return permissions.approval_view ? ['detail'] : []
  const pending = row.status === 'pending_pay'
  const fixing = row.status === 'need_fix'
  const applicant = permissions.create && legacyId && String(legacyId) === String(row.applicant_id)
  const replaceable = ['link', 'token', 'qrcode', 'platform'].includes(row.channel)
  const paid = ['paid', 'partial_refund'].includes(row.status)
  const actions = []
  if (pending && permissions.pay) actions.push('pay')
  if (fixing && applicant && replaceable) actions.push('fix')
  actions.push('detail')
  if (permissions.invoice && (pending || fixing || paid || row.status === 'full_refund')) actions.push('invoice')
  if (paid && permissions.refund && cents(row.paid_amount) > cents(row.refunded_amount)) actions.push('refund')
  if ((pending || fixing) && permissions.pay) actions.push('reject')
  if ((pending || fixing || row.status === 'pending_approval') && applicant && row.source_type !== 'dingtalk') actions.push('withdraw')
  if (pending && replaceable && permissions.pay) actions.push('returnFix')
  return actions
}
