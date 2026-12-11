import { createErpApi } from './http'

const fallbackMessage = 'AI 服务请求失败，请稍后重试'
const api = createErpApi({ timeout: 30000, fallbackMessage })
const base = '/v1/erp/ai'

export const getAiBootstrap = () => api.get(`${base}/bootstrap`)
export const listAiSessions = (params = {}) => api.get(`${base}/sessions`, { params: { per_page: 10, ...params } })
export const createAiSession = payload => api.post(`${base}/sessions`, payload)
export const getAiSession = (id, params = {}) => api.get(`${base}/sessions/${id}`, { params: { per_page: 50, ...params } })
export const renameAiSession = (id, title) => api.patch(`${base}/sessions/${id}`, { title })
export const deleteAiSession = id => api.delete(`${base}/sessions/${id}`)
export const extractAiAttachment = file => {
  const body = new FormData()
  body.append('file', file)
  // 由浏览器生成 multipart boundary，不能手写不带 boundary 的 Content-Type。
  return api.post(`${base}/attachments/extract`, body)
}
export const listAiAgents = (params = {}) => api.get(`${base}/agents`, { params: { per_page: 10, ...params } })
export const publishAiAgentDraft = draft => api.post(`${base}/agents/publish-from-draft`, { draft })
export const updateAiAgent = (id, payload) => api.patch(`${base}/agents/${id}`, payload)
export const deleteAiAgent = (id, businessVersion) => api.delete(`${base}/agents/${id}`, { data: { business_version: businessVersion } })
export const listAiAuditLogs = (params = {}) => api.get(`${base}/audit-logs`, { params: { per_page: 10, ...params } })

function requestError(body, status) {
  const message = Object.values(body?.errors || {}).flat().find(Boolean) || body?.message || fallbackMessage
  return Object.assign(new Error(message), { userMessage: message, status, errorCode: body?.error_code })
}

export const streamAiMessage = async (sessionId, payload, { onEvent = () => {}, signal } = {}) => {
  const token = localStorage.getItem('erp_token')
  const response = await fetch(`${process.env.VUE_APP_BASE_API}${base}/sessions/${sessionId}/messages/stream`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'text/event-stream', Authorization: `Bearer ${token || ''}` },
    body: JSON.stringify(payload),
    signal
  })
  if (response.status === 401) {
    // fetch 不经过 Axios，保持与 http.js 完全相同的会话清理和跳转边界。
    ;['erp_token', 'erp_user', 'erp_me', 'erp_permissions', 'erp_menus'].forEach(key => localStorage.removeItem(key))
    try { sessionStorage.removeItem('erp_visited_views') } catch (e) { /* 存储不可用时忽略 */ }
    const currentPath = window.location.hash.slice(1).split('?')[0]
    if (currentPath !== '/login' && currentPath !== '/display/assembly') window.location.hash = '#/login'
  }
  if (!response.ok) {
    let body = {}
    try { body = await response.json() } catch (e) { /* 非 JSON 错误使用统一文案 */ }
    throw requestError(body, response.status)
  }
  if (!response.body || !/text\/event-stream/i.test(response.headers.get('Content-Type') || '')) {
    throw requestError({ message: 'AI 流式连接未建立，请稍后重试。' })
  }
  const reader = response.body.getReader()
  const decoder = new TextDecoder('utf-8')
  let buffer = ''
  let completed = false
  let serverError = false
  const dispatch = frame => {
    let event = 'message'
    const data = []
    frame.split('\n').forEach(line => {
      if (line.startsWith(':')) return
      const colon = line.indexOf(':')
      const field = colon < 0 ? line : line.slice(0, colon)
      const value = colon < 0 ? '' : line.slice(colon + 1).replace(/^ /, '')
      if (field === 'event') event = value
      if (field === 'data') data.push(value)
    })
    if (!data.length) return
    let parsed
    try { parsed = JSON.parse(data.join('\n')) } catch (e) {
      throw requestError({ message: 'AI 返回的数据格式异常，请刷新对话确认已保存内容。' })
    }
    if (event === 'done') completed = true
    if (event === 'error') serverError = true
    onEvent(event, parsed)
  }
  const consume = () => {
    // CRLF 可跨网络 chunk；先累计再归一化，末尾半行保留到下一次读取。
    buffer = buffer.replace(/\r\n/g, '\n')
    let boundary = buffer.indexOf('\n\n')
    while (boundary >= 0) {
      dispatch(buffer.slice(0, boundary))
      buffer = buffer.slice(boundary + 2)
      boundary = buffer.indexOf('\n\n')
    }
  }
  try {
    while (true) {
      const { value, done } = await reader.read()
      if (done) break
      buffer += decoder.decode(value, { stream: true })
      consume()
    }
    buffer += decoder.decode()
    consume()
    if (!completed && !serverError) throw requestError({ message: '连接已中断，已生成内容已保留，请刷新确认后重试。' })
  } finally {
    if (!completed) await reader.cancel().catch(() => {})
    reader.releaseLock()
  }
}
