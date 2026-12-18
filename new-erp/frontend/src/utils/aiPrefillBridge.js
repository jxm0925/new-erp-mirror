const storageKey = 'erp:ai:sales-order-prefill:v1'
const ttlMs = 15 * 60 * 1000
let expiryTimer

function currentAccount() {
  const user = JSON.parse(localStorage.getItem('erp_user') || '{}')
  const id = Number(user.legacy_id || user.id)
  return localStorage.getItem('erp_token') && Number.isSafeInteger(id) && id > 0 ? id : null
}

function usable(card) {
  return card?.type === 'sales_order_prefill' && card.valid === true && card.can_apply === true &&
    Array.isArray(card.lines) && card.lines.every(line => line?.sku_id && line.product_id && line.sku_code && line.unit_id)
}

export function clearOrderPrefill() {
  clearTimeout(expiryTimer)
  try {
    sessionStorage.removeItem(storageKey)
    return true
  } catch {
    return false
  }
}

export function writeOrderPrefill(card) {
  if (!clearOrderPrefill()) return false
  try {
    const account = currentAccount()
    if (!account || !usable(card)) return false
    // 仅传建单需要的建议，避免把附属查询表格、原始会话或登录凭证存入草稿。
    const { type, valid, can_apply, customer, opportunity, remark, lines } = card
    const draft = { type, valid, can_apply, customer, opportunity, remark, lines }
    sessionStorage.setItem(storageKey, JSON.stringify({ account, createdAt: Date.now(), draft }))
    expiryTimer = setTimeout(clearOrderPrefill, ttlMs)
    return true
  } catch {
    return false
  }
}

export function consumeOrderPrefill() {
  try {
    const raw = sessionStorage.getItem(storageKey)
    // 解析前焚毁，账号切换、数据损坏或过期均不留给下一次打开。刷新后定时器失效，仍须检查时间戳。
    if (!raw || !clearOrderPrefill()) return null
    const { account, createdAt, draft } = JSON.parse(raw)
    const age = Date.now() - createdAt
    if (!account || account !== currentAccount() || !Number.isFinite(createdAt) || age < 0 || age >= ttlMs) return null
    return usable(draft) ? draft : null
  } catch {
    return null
  }
}
