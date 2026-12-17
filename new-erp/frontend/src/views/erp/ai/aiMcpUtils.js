export function resolveAiApiBase() {
  // 以站点根地址解析 API 前缀，避免把后台部署目录或路由片段带进客户端配置。
  const api = new URL(process.env.VUE_APP_BASE_API || '/api', window.location.origin)
  const path = api.pathname.replace(/\/+$/, '') || '/api'
  return `${api.origin}${path}/v1/erp/ai`
}

export const resolveAiMcpEndpoint = () => resolveAiApiBase() + '/mcp'
export const resolveAiOpenApiUrl = () => resolveAiApiBase() + '/openapi.json'

export function isLocalOrigin(url) {
  try {
    const host = new URL(url).hostname.replace(/\.$/, '')
    if (['localhost', '127.0.0.1', '[::1]', '0.0.0.0'].includes(host)) return true
    return /^(?:10\.\d+|192\.168|172\.(?:1[6-9]|2\d|3[01]))\.\d+\.\d+$/.test(host)
  } catch {
    return false
  }
}

export function employeeId() {
  try {
    const uid = Number(JSON.parse(localStorage.getItem('erp_user') || '{}')?.legacy_id)
    return Number.isSafeInteger(uid) && uid > 0 ? uid : null
  } catch {
    return null
  }
}

export function errorText(error) {
  if (error?.code === 'ECONNABORTED') return '请求超时，请刷新列表核对最新状态后再操作。'
  return error?.userMessage || error?.response?.data?.message || '请求失败，请稍后重试。'
}

export function outboundError(config, secret, mask) {
  if (!Number.isInteger(config.timeout_sec) || config.timeout_sec < 1 || config.timeout_sec > 60) {
    return '超时时间须为 1 到 60 秒的整数。'
  }
  if (config.auth_type === 'none') return ''
  if (config.auth_type === 'header' && !config.auth_header_name?.trim()) return '请填写认证头名称。'
  if (!secret && !mask) return '请填写认证密钥。'
  if (secret && (secret === mask || /^\*+$/.test(secret))) return '不能用掩码作为新密钥，保留原值请留空。'
  if (secret && (secret.trim() !== secret || /[^\x20-\x7e]/.test(secret) || (config.auth_type === 'bearer' && secret.includes(' ')))) {
    return '凭证格式不正确，请检查空格和特殊字符。Bearer 只需填写令牌本身。'
  }
  return ''
}

export const copyText = async text => {
  if (!text) throw new Error('没有可复制的内容')
  if (navigator.clipboard?.writeText) return navigator.clipboard.writeText(text)
  // 局域网 HTTP 可能没有 Clipboard API。仅在用户主动复制时使用同步事件，不把凭证附加到其他 DOM 节点。
  let copied = false
  const copy = event => {
    if (!event.clipboardData) return
    event.preventDefault()
    event.clipboardData.setData('text/plain', text)
    copied = true
  }
  document.addEventListener('copy', copy)
  try {
    if (!document.execCommand('copy') || !copied) throw new Error('请手动选择复制')
  } finally {
    document.removeEventListener('copy', copy)
  }
}
