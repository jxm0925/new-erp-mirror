import { formatMoney } from './money.js'
import { updateSalesOrderAgreedDeposit } from '@/api/erp/sales'

export const supportsAgreedDeposit = policy => ['deposit_production', 'installment_contract', 'custom_threshold'].includes(policy?.policy_type)
export const isCreditShipment = policy => supportsAgreedDeposit(policy) && policy.shipment_requires_full_payment === false

export function salesCurrencyMark(currency) {
  const code = String(currency || 'CNY').trim().toUpperCase()
  return code === 'CNY' ? '¥' : code
}

export function salesMoney(value, currency) {
  const amount = formatMoney(value)
  if (amount === '—') return amount
  const mark = salesCurrencyMark(currency)
  const prefix = mark === '¥' ? mark : mark + ' '
  return amount.startsWith('-') ? '-' + prefix + amount.slice(1) : prefix + amount
}

// 约定定金会覆盖条款默认值。账期订单将它同时用作发货门槛，留空与主动填 0 的结果不同。
export const promptAgreedDeposit = async (vm, orderId, funding, currency) => {
  if (!supportsAgreedDeposit(funding)) return vm.$message.warning('当前付款条件不支持约定定金')
  const current = funding.agreed_deposit_amount ?? funding.production_required_amount
  const policyDefault = funding.policy_deposit_amount != null
    ? `付款条件默认 ${salesMoney(funding.policy_deposit_amount, currency)}。` : ''
  const shipment = isCreditShipment(funding) ? '填 0 允许未收款即账期发货。' : '发货前仍须收齐全款。'
  const { value } = await vm.$prompt(`填写与客户约定的定金（${currency || 'CNY'}）。${policyDefault}留空恢复默认。${shipment}`, '修改约定定金', {
    inputValue: current == null ? '' : String(Number(current)),
    confirmButtonText: '保存',
    cancelButtonText: '取消',
    inputValidator: input => {
      const text = String(input === undefined || input === null ? '' : input).trim()
      if (text === '') return true
      return (/^\d+(\.\d{1,2})?$/.test(text)) || '请输入不小于 0 的金额，最多两位小数'
    }
  })
  const text = String(value === undefined || value === null ? '' : value).trim()
  const { data } = await updateSalesOrderAgreedDeposit(orderId, { agreed_deposit_amount: text === '' ? null : Number(text) })
  vm.$message.success(data.message || '约定定金已更新')
  return data.data
}
