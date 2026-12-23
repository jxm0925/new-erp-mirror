import QRCode from 'qrcode'

export function isPaymentUrl(text) {
  if (!/^https?:\/\/[^\s\\]+$/i.test(text) || text.length > 4096) return false
  try {
    return !!new URL(text).hostname
  } catch {
    return false
  }
}

export function makeQr(text) {
  if (!isPaymentUrl(text)) return Promise.reject(new Error('请填写有效的 HTTP 或 HTTPS 代付链接'))
  // 使用原始 URL 编码，保留签名参数及参数顺序。二维码只在本地生成，避免向外部服务泄露口令。
  return QRCode.toDataURL(text, { margin: 4, width: 840, errorCorrectionLevel: 'M' })
}

const platforms = [
  [/拼多多|pinduoduo|yangkeduo|pdd\.com/i, '拼多多'],
  [/京东|jd\.com|3\.cn\b/i, '京东'],
  [/阿里巴巴|\b1688\b(?!\s*元)/i, '1688'],
  [/淘宝|天猫|taobao|tmall|tb\.cn/i, '淘宝'],
  [/支付宝|alipay|xichen22/i, '支付宝'],
  [/£|🔐|🗝|💲/, '淘宝']
]

// 订单号、口令和 URL 查询参数都可能含数字。优先采纳明确的付款金额，其次才是带货币单位的数字。
function parseAmount(text) {
  const plain = text.replace(/(\d),(?=\d{3}(?:,|\.|\D|$))/g, '$1')
  const match = plain.match(/(?:付[款]?|金额|合计|共计?)\s*[：:]?\s*[￥¥$]?\s*(\d{1,16}(?:\.\d{1,2})?)(?![\d.a-z,])/i) ||
    plain.match(/(?:^|[^\d.,])(\d{1,16}(?:\.\d{1,2})?)\s*元/) ||
    plain.match(/[￥¥$]\s*(\d{1,16}(?:\.\d{1,2})?)(?![\d.a-z,])/i)
  return match ? match[1] : ''
}

export function parseShare(text) {
  const links = text.match(/https?:\/\/[^\s\u3400-\u9fff【】「」《》、，。！？；：‘’“”（）<>"'\u{1f000}-\u{1ffff}]+/giu) || []
  const url = (links[0] || '').replace(/[.,;!)\]]+$/, '')
  const host = isPaymentUrl(url) ? new URL(url).hostname : ''
  const plain = links.reduce((value, link) => value.replace(link, ' '), text)
  const platform = platforms.find(([pattern]) => pattern.test(host)) ||
    platforms.find(([pattern]) => pattern.test(plain))
  return { url, platform: platform ? platform[1] : '', amount: parseAmount(plain) }
}
