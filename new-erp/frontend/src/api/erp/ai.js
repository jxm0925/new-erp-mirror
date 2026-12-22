import { createErpApi } from './http'

const fallbackMessage = 'AI 服务请求失败，请稍后重试'
const api = createErpApi({ timeout: 30000, fallbackMessage })
const base = '/v1/erp/ai'
// 模型调用、远端检索与 MCP 握手较慢，给服务端脱敏、审计和网络往返留出余量。
const remoteTimeout = 75000

export const getAiBootstrap = () => api.get(`${base}/bootstrap`)
export const listAiSessions = (params = {}) => api.get(`${base}/sessions`, { params: { per_page: 10, ...params } })
export const createAiSession = payload => api.post(`${base}/sessions`, payload)
export const getAiSession = (id, params = {}) => api.get(`${base}/sessions/${id}`, { params: { per_page: 10, ...params } })
export const compactAiSession = (id, payload = {}) => api.post(`${base}/sessions/${id}/compact`, payload, { timeout: remoteTimeout })
export const renameAiSession = (id, title) => api.patch(`${base}/sessions/${id}`, { title })
export const deleteAiSession = id => api.delete(`${base}/sessions/${id}`)
export const deleteAiAttachment = id => api.delete(`${base}/attachments/${encodeURIComponent(id)}`)
export const extractAiAttachment = (file, extra = {}) => {
  const body = new FormData()
  body.append('file', file)
  if (extra.service_code) body.append('service_code', extra.service_code)
  if (extra.model_name) body.append('model_name', extra.model_name)
  // PDF 可能还要识别扫描页，压缩包需逐文件提取。multipart boundary 由浏览器生成。
  return api.post(`${base}/attachments/extract`, body, { timeout: 90000 })
}
export const listAiAgents = (params = {}) => api.get(`${base}/agents`, { params: { per_page: 10, ...params } })
export const publishAiAgentDraft = draft => api.post(`${base}/agents/publish-from-draft`, { draft })
export const updateAiAgent = (id, payload) => api.patch(`${base}/agents/${id}`, payload)
export const deleteAiAgent = (id, businessVersion) => api.delete(`${base}/agents/${id}`, { data: { business_version: businessVersion } })
export const listAiAuditLogs = (params = {}) => api.get(`${base}/audit-logs`, { params: { per_page: 10, ...params } })

function managementList(path, params = {}) {
  const query = { per_page: 10 }
  for (const [key, value] of Object.entries(params)) {
    const filter = typeof value === 'string' ? value.trim() : value
    if (filter === undefined || filter === null || filter === '') continue
    // 从密钥或接入配置误粘贴到搜索框时，GET 地址也只能携带后端公开的 16 位前缀。
    const prefix = key === 'keyword' && typeof filter === 'string' && filter.match(/jterp_pat_[0-9a-f]{6}(?=[0-9a-f])/i)
    query[key] = prefix ? prefix[0] : typeof filter === 'boolean' ? Number(filter) : filter
  }
  return api.get(`${base}/${path}`, { params: query })
}

export const listAiStorageUsers = params => managementList('storage/users', params)
export const updateAiUserStorageQuota = (id, quotaMb) => api.patch(`${base}/storage/users/${id}/quota`, { quota_mb: quotaMb })
export const listAiUserChatAttachments = (id, params) => managementList(`storage/users/${id}/chat-attachments`, params)
export const deleteAiChatAttachmentItem = (messageId, index) => api.delete(`${base}/storage/chat-attachments/items`, {
  data: { message_id: messageId, attachment_index: index }
})
export const purgeAiUserChatAttachments = (id, olderThanDays = null) => api.post(
  `${base}/storage/users/${id}/chat-attachments/purge`, { older_than_days: olderThanDays }, { timeout: 180000 }
)

const memories = `${base}/memories`
export const listPersonalMemories = params => managementList('memories', params)
export const createPersonalMemory = data => api.post(memories, data)
export const extractPersonalMemory = data => api.post(`${memories}/extract`, data, { timeout: remoteTimeout })
export const extractRecentPersonalMemories = (data = {}) => api.post(`${memories}/extract-recent`, data, { timeout: remoteTimeout })
export const updatePersonalMemory = (id, data) => api.put(`${memories}/${id}`, data)
export const togglePersonalMemoryStatus = (id, data) => api.patch(`${memories}/${id}/status`, data)
export const deletePersonalMemory = (id, businessVersion) => api.delete(`${memories}/${id}`, { data: { business_version: businessVersion } })

const personalKb = `${base}/personal-kb`

function postPersonalKbFile(action, file, config) {
  const body = new FormData()
  body.append('file', file)
  return api.post(`${personalKb}/${action}`, body, config)
}

export const listPersonalKb = params => managementList('personal-kb', params)
export const getPersonalKb = id => api.get(`${personalKb}/${id}`)
export const createPersonalKb = data => api.post(personalKb, data)
export const updatePersonalKb = (id, data) => api.put(`${personalKb}/${id}`, data)
export const togglePersonalKbStatus = (id, data) => api.patch(`${personalKb}/${id}/status`, data)
export const deletePersonalKb = (id, businessVersion) => api.delete(`${personalKb}/${id}`, { data: { business_version: businessVersion } })
export const extractPersonalKbDocument = file => postPersonalKbFile('extract-document', file, /\.pdf$/i.test(file.name) ? { timeout: 90000 } : undefined)
export const uploadPersonalKbMedia = (file, onUploadProgress) => postPersonalKbFile('upload-media', file, { timeout: 180000, onUploadProgress })
export const deletePersonalKbMedia = ossKey => api.delete(`${personalKb}/media`, { data: { oss_key: ossKey } })

export const fetchAiSessionTablePage = (sessionId, payload) => api.post(`${base}/chat/sessions/${sessionId}/table-page`, payload, { timeout: remoteTimeout })
export const listAiTools = params => managementList('tools', params)
export const listAiToolPermissions = params => managementList('tools/permissions', params)
export const fetchDifyDatasets = payload => api.post(`${base}/tools/dify-datasets`, payload, { timeout: remoteTimeout })
export const getAiToolsMeta = () => api.get(`${base}/tools/meta`)
export const getAiRoleToolBindings = () => api.get(`${base}/tools/role-bindings`)
export const saveAiRoleToolBindings = payload => api.put(`${base}/tools/role-bindings`, payload)
export const createAiTool = payload => api.post(`${base}/tools`, payload)
export const updateBuiltinAiTool = (code, payload) => api.patch(`${base}/tools/builtin/${encodeURIComponent(code)}`, payload)
export const updateCustomAiTool = (id, payload) => api.patch(`${base}/tools/${id}`, payload)
export const deleteCustomAiTool = (id, businessVersion) => api.delete(`${base}/tools/${id}`, { data: { business_version: businessVersion } })
export const testAiTool = (code, argumentsObj = {}) => api.post(`${base}/tools/${encodeURIComponent(code)}/test`, { arguments: argumentsObj }, { timeout: remoteTimeout })

export const listAiTokens = params => managementList('tokens', params)
export const searchAiTokenEmployees = params => managementList('tokens/employees', params)
export const issueAiToken = payload => api.post(`${base}/tokens`, payload)
export const createAiToken = issueAiToken
export const updateAiToken = (id, payload) => api.patch(`${base}/tokens/${id}`, payload)
export const rotateAiToken = (id, businessVersion) => api.post(`${base}/tokens/${id}/rotate`, { business_version: businessVersion })
export const revokeAiToken = (id, businessVersion) => api.post(`${base}/tokens/${id}/revoke`, { business_version: businessVersion })

export const listMyAiTokens = (params = {}) => managementList('my-tokens', params)
export const issueMyAiToken = data => api.post(`${base}/my-tokens`, data)
// 本人领取与管理员轮换可能同时发生，必须携带列表中看到的版本，不能自动覆盖新密钥。
export const rotateMyAiToken = (id, businessVersion) => api.post(`${base}/my-tokens/${id}/rotate`, { business_version: businessVersion })
export const revokeMyAiToken = (id, businessVersion) => api.post(`${base}/my-tokens/${id}/revoke`, { business_version: businessVersion })

export const getAiModelPolicy = () => api.get(`${base}/model-policy`)
export const saveAiModelPolicy = data => api.put(`${base}/model-policy`, data)
export const listAiModelUsageUsers = (params = {}) => managementList('model-usage/users', params)
export const saveAiModelUserOverride = (userLegacyId, data) => api.put(`${base}/model-usage/users/${userLegacyId}/override`, data)

export const listAiConnectors = params => managementList('connectors', params)
export const createAiConnector = payload => api.post(`${base}/connectors`, payload)
export const updateAiConnector = (id, payload) => api.patch(`${base}/connectors/${id}`, payload)
export const deleteAiConnector = (id, businessVersion) => api.delete(`${base}/connectors/${id}`, { data: { business_version: businessVersion } })
export const syncAiConnector = id => api.post(`${base}/connectors/${id}/sync`, {}, { timeout: remoteTimeout })
export const enableAiConnectorTools = (id, remoteToolNames, businessVersion) => api.post(`${base}/connectors/${id}/enable-tools`, {
  remote_tool_names: remoteToolNames, business_version: businessVersion
})

export const listAiDataSources = params => managementList('data-sources', params)
export const listAiDataSourceTables = params => managementList('data-sources/tables', params)
export const inspectAiDataSourceColumns = table => api.get(`${base}/data-sources/tables/${encodeURIComponent(table)}/columns`)
export const listAiDataSourcePermissions = params => managementList('data-sources/permissions', params)
export const createAiDataSource = payload => api.post(`${base}/data-sources`, payload)
export const updateAiDataSource = (id, payload) => api.patch(`${base}/data-sources/${id}`, payload)
export const deleteAiDataSource = (id, businessVersion) => api.delete(`${base}/data-sources/${id}`, { data: { business_version: businessVersion } })

function requestError(body, status) {
  const denial = [403, 409, 429].includes(status) && body?.message
  const message = denial || Object.values(body?.errors || {}).flat().find(Boolean) || body?.message || fallbackMessage
  return Object.assign(new Error(message), { userMessage: message, status, errorCode: body?.error_code, runtime: body?.runtime })
}

export const streamAiMessage = async (sessionId, payload, { onEvent = () => {}, signal } = {}) => {
  const token = localStorage.getItem('erp_token')
  const response = await fetch(`${process.env.VUE_APP_BASE_API}${base}/sessions/${sessionId}/messages/stream`, {
    method: 'POST',
    // Laravel 根据首个 Accept 类型渲染开流前的异常，识图校验失败需要保留 422 的中文 JSON 提示。
    headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: `Bearer ${token || ''}` },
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
