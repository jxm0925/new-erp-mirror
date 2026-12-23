import { sumInvoiceAmounts } from '@/utils/financeInvoiceAmount'
import { validAmount } from './payment'
import { isPaymentUrl } from './share'

export const channelDescriptions = {
  link: '拼多多/京东/快递链接，自动生成二维码',
  token: '淘宝/1688/支付宝口令，一键复制+短链生码',
  qrcode: '商家收款码/公众号认证码，放大核对金额',
  reimburse: '运费/货拉拉/加油/零采，支持多笔合并',
  phone: '工作手机/宽带，勾选号码簿批量充值',
  platform: '1688推广/店铺续费/巨量引擎充值',
  bank: '供应商货款/大额对公，逐项一键复制',
  petty: '部门零用金/快递运费预充'
}

export const emptyLine = () => ({ desc: '', related: '', amount: '' })

export function channelDraft(channel) {
  const fields = {
    link: { token: '', url: '' },
    token: { token: '', url: '' },
    qrcode: { payee_hint: '' },
    reimburse: { items: [emptyLine()] },
    phone: { phones: [] },
    platform: { account_name: '', pay_way: '' },
    bank: { payee_name: '', bank_name: '', bank_account: '', cnaps: '' },
    petty: { payee_name: '' }
  }
  return { channel, amount: '', platform_name: '', payload_json: fields[channel], pay_qrcode_ids: [] }
}

export function draftTotal(draft) {
  const lines = draft.payload_json.items || draft.payload_json.phones
  return lines ? sumInvoiceAmounts(lines.map(line => line.amount)) : draft.amount
}

export function validateDraft(draft, form) {
  const { channel, payload_json: payload } = draft
  if (channel === 'link' && !payload.url) return '请粘贴或填写代付链接'
  if (channel === 'token' && !payload.token.trim()) return '请粘贴完整电商口令'
  if (payload.url && !isPaymentUrl(payload.url)) return '请填写有效的 HTTP 或 HTTPS 代付链接'
  if (channel === 'qrcode' && !draft.pay_qrcode_ids.length) return '请上传商家收款码原图'
  if (channel === 'reimburse') {
    const index = payload.items.findIndex(item => !item.desc || !validAmount(item.amount))
    if (index >= 0) return `请核对第 ${index + 1} 笔垫付的事项说明与金额`
  }
  if (channel === 'phone') {
    if (!payload.phones.length) return '请勾选需要充值的号码'
    const invalid = payload.phones.find(item => !validAmount(item.amount))
    if (invalid) return `请核对 ${invalid.phone_number} 的充值金额`
  }
  if (channel === 'platform' && (!draft.platform_name || !payload.account_name)) return '请填写平台名称和充值账号'
  if (channel === 'bank' && (!payload.payee_name || !payload.bank_name || !payload.bank_account)) {
    return '请填写收款户名、开户银行和银行账号'
  }
  if (channel === 'petty' && !payload.payee_name) return '请填写领用人或微信账号'
  if (!validAmount(draftTotal(draft))) return '请输入大于零的付款金额，整数最多 16 位，小数最多 2 位'
  if (!form.payment_entity.trim() || !form.expense_category.trim()) return '请选择或填写付款主体和费用类别'
  if (!form.title) return '请填写付款事项说明'
  if (form.is_urgent && !form.urgent_deadline) return '加急时请填写链接失效或最晚付款时间'
}

export function createPayload(draft, form) {
  const payload = { ...draft.payload_json }
  // 只提交号码和逐笔金额。归属、用途及个人收款资料由服务器在创建事务内冻结。
  if (payload.phones) payload.phones = payload.phones.map(({ phone_number, amount }) => ({ phone_number, amount }))
  if (payload.token != null) payload.token = payload.token.trim()
  const data = { ...form, ...draft, payload_json: payload, amount: draftTotal(draft) }
  if (!data.platform_name) delete data.platform_name
  if (!data.is_urgent) {
    delete data.urgent_deadline
    delete data.urgent_reason
  }
  return data
}
