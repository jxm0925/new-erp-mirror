import { createErpApi } from './http'

const api = createErpApi({ fallbackMessage: '考勤请求失败，请稍后重试' })
const base = '/v1/erp/attendance'
const unwrap = response => response.data.data

export const getAttendanceMeta = params => api.get(base + '/meta', { params }).then(unwrap)
export const getAttendanceHolidays = params => api.get(base + '/holidays', { params }).then(unwrap)
export const listDailyAttendance = params => api.get(base + '/daily', { params }).then(unwrap)
export const listDailyAttendanceMatrix = params => api.get(base + '/daily/matrix', { params }).then(unwrap)
export const getDailyAttendanceDetail = id => api.get(base + '/daily/' + id).then(unwrap)
export const verifyDailyAttendance = (id, data) => api.post(base + '/daily/' + id + '/verify', data).then(unwrap)
export const listMonthlyAttendance = params => api.get(base + '/monthly', { params }).then(unwrap)
export const syncDingTalkAttendance = data => api.post(base + '/sync', data, { timeout: 600000 }).then(unwrap)
export const previewDingTalkAttendanceRules = () => api.get(base + '/dingtalk-rules/preview', { timeout: 60000 }).then(unwrap)
export const applyDingTalkAttendanceRules = data => api.post(base + '/dingtalk-rules/apply', data, { timeout: 300000 }).then(unwrap)

export const listDepartmentDutyRules = params => api.get(base + '/rules', { params }).then(unwrap)
export const simulateDutyRule = data => api.post(base + '/rules/simulate', data).then(unwrap)
export const saveDutyRuleVersion = data => api.post(base + '/rules', data).then(unwrap)
export const applyDepartmentDayOverrides = data => api.post(base + '/rules/day-overrides', data, { timeout: 120000 }).then(unwrap)
export const applyDepartmentDayHeadcounts = data => api.post(base + '/rules/day-headcounts', data).then(unwrap)
export const getCompanyAttendanceCalendar = params => api.get(base + '/company/calendar', { params }).then(unwrap)
export const applyCompanyDayOverrides = data => api.post(base + '/company/day-overrides', data, { timeout: 120000 }).then(unwrap)
export const chatAttendanceAi = (data, images) => sendConversation('/ai/chat', data, images)
export const guideDutyRuleWithAi = (data, images) => sendConversation('/ai/guide-rule', data, images)
export const listAttendanceAiMemories = params => api.get(base + '/ai/memories', { params }).then(unwrap)
export const addAttendanceAiMemory = data => api.post(base + '/ai/memories', data).then(unwrap)
export const deleteAttendanceAiMemory = (id, params) => api.delete(base + '/ai/memories/' + encodeURIComponent(id), { params }).then(unwrap)
export const getMonthlyDutySchedules = params => api.get(base + '/schedules', { params }).then(unwrap)
export const reviewDutySchedule = data => api.post(base + '/schedules/review', data).then(unwrap)
export const saveDayDutySchedule = data => api.put(base + '/schedules/day', data).then(unwrap)
export const saveMonthlyDutySchedules = data => api.post(base + '/schedules/batch', data).then(unwrap)
export const suggestMonthlyDutyScheduleWithAi = (data, images) => sendConversation('/ai/suggest-schedule', data, images)
export const listAttendanceStaffCandidates = params => api.get(base + '/staff-candidates', { params }).then(unwrap)

export const listCompLeaveSummary = params => api.get(base + '/comp-leave/summary', { params }).then(unwrap)
export const listCompLeaveLogs = params => api.get(base + '/comp-leave/logs', { params }).then(unwrap)
export const adjustCompLeave = data => api.post(base + '/comp-leave/adjust', data).then(unwrap)

function syncDisconnected() {
  // 后端可能仍在核算或已提交，未收到终帧时不能自动重发。
  const message = '同步连接已中断，请先核对最近同步时间和考勤明细，再决定是否重新同步。'
  return Object.assign(new Error(message), { userMessage: message, disconnected: true })
}

function readSyncFrame(frame) {
  let event = ''
  const lines = []
  for (const line of frame.split('\n')) {
    if (line.startsWith('event:')) event = line.slice(6).trim()
    if (line.startsWith('data:')) lines.push(line.slice(5).replace(/^ /, ''))
  }
  if (!['progress', 'done', 'error'].includes(event) || !lines.length) return
  let payload
  try { payload = JSON.parse(lines.join('\n')) } catch { throw syncDisconnected() }
  if (!payload || typeof payload !== 'object' || Array.isArray(payload)) throw syncDisconnected()
  // 缺少可展示的阶段或核算结果时，按未收到有效终帧处理，避免误报成功。
  if (event === 'progress' && !Number.isFinite(payload.percent)) throw syncDisconnected()
  if (event === 'done' && !payload.summary?.sources) throw syncDisconnected()
  if (event !== 'error' && (!Array.isArray(payload.stages) || payload.stages.some(stage =>
    !stage?.key || !['waiting', 'running', 'completed', 'skipped'].includes(stage.status)
  ))) throw syncDisconnected()
  return { event, payload }
}

export const streamDingTalkAttendanceSync = async (data, { onEvent = () => {}, signal } = {}) => {
  const token = localStorage.getItem('erp_token')
  const response = await fetch(`${process.env.VUE_APP_BASE_API}${base}/sync/stream`, {
    method: 'POST',
    // Laravel 按首选 Accept 类型渲染开流前的权限和参数错误。
    headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: `Bearer ${token || ''}` },
    body: JSON.stringify(data),
    signal
  }).catch(() => { throw syncDisconnected() })
  if (response.status === 401 && token === localStorage.getItem('erp_token')) {
    // fetch 不走 http.js 的响应拦截器。切号后旧请求的 401 不得清理新会话。
    ;['erp_token', 'erp_user', 'erp_me', 'erp_permissions', 'erp_menus'].forEach(key => localStorage.removeItem(key))
    window.dispatchEvent(new Event('erp:session-cleared'))
    try { sessionStorage.removeItem('erp_visited_views') } catch { /* 存储不可用时忽略 */ }
    const currentPath = window.location.hash.slice(1).split('?')[0]
    if (currentPath !== '/login' && currentPath !== '/display/assembly') window.location.hash = '#/login'
  }
  if (!response.ok) {
    const body = await response.json().catch(() => null)
    const message = Object.values(body?.errors || {}).flat().find(Boolean) || body?.message || '考勤同步失败，请稍后重试。'
    throw Object.assign(new Error(message), { userMessage: message, status: response.status })
  }
  if (!response.body || !/text\/event-stream/i.test(response.headers.get('Content-Type') || '')) throw syncDisconnected()

  const reader = response.body.getReader()
  const decoder = new TextDecoder('utf-8')
  let buffer = ''
  try {
    while (true) {
      const { value, done } = await reader.read().catch(() => { throw syncDisconnected() })
      // 中文字符和 CRLF 都可能拆在两个网络包中，保留未完整的帧直到收到空行。
      buffer = (buffer + decoder.decode(value, { stream: !done })).replace(/\r\n/g, '\n')
      const frames = buffer.split('\n\n')
      buffer = frames.pop()
      for (const frame of frames) {
        const parsed = readSyncFrame(frame)
        if (!parsed) continue
        onEvent(parsed.event, parsed.payload)
        if (parsed.event === 'done' || parsed.event === 'error') return
      }
      if (done) throw syncDisconnected()
    }
  } finally {
    reader.releaseLock()
  }
}

function sendConversation(path, data, images = []) {
  // 统一对话和排班可连续调用多个工具。只上传本轮图片，不自动重试消耗模型额度的请求。
  const timeout = path === '/ai/guide-rule' ? 330000 : 780000
  if (!images.length) return api.post(base + path, data, { timeout }).then(unwrap)
  const form = new FormData()
  form.append('payload', JSON.stringify(data))
  for (const image of images) form.append('images[]', image)
  return api.post(base + path, form, { timeout }).then(unwrap)
}

function csvName(disposition = '', month) {
  const encoded = disposition.match(/filename\*\s*=\s*UTF-8''([^;]+)/i)
  const plain = disposition.match(/filename\s*=\s*"?([^";]+)/i)
  let name = plain?.[1] || 'attendance-' + month + '.csv'
  if (encoded) {
    try { name = decodeURIComponent(encoded[1]) } catch { /* 沿用兼容文件名 */ }
  }
  return name.trim().replace(/[\\/:*?"<>|]/g, '_')
}

export const exportMonthlyAttendanceCsv = async params => {
  let response
  try {
    response = await api.get(base + '/monthly/export', { params, responseType: 'blob' })
  } catch (error) {
    // blob 模式下校验失败的 JSON 也被包装为文件，须保留原始权限或参数错误。
    if (error.response?.data instanceof Blob) {
      try {
        const body = JSON.parse(await error.response.data.text())
        error.userMessage = Object.values(body.errors || {}).flat()[0] || body.message || error.userMessage
      } catch { /* 非 JSON 错误沿用统一提示 */ }
    }
    throw error
  }
  const url = URL.createObjectURL(response.data)
  const link = document.createElement('a')
  try {
    link.href = url
    link.download = csvName(response.headers['content-disposition'], params.month)
    document.body.appendChild(link)
    link.click()
  } finally {
    link.remove()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  }
}

const annual = base + '/annual-leave'
const profileUrl = id => annual + '/profiles/' + encodeURIComponent(id)
const planUrl = id => annual + '/plans/' + encodeURIComponent(id)

export const getAnnualLeaveRules = () => api.get(annual + '/rules').then(unwrap)
export const saveAnnualLeaveRules = data => api.put(annual + '/rules', data).then(unwrap)
export const listAnnualLeaveLedger = params => api.get(annual + '/ledger', { params }).then(unwrap)
export const listAnnualLeaveLogs = params => api.get(annual + '/logs', { params }).then(unwrap)
export const adjustAnnualLeave = data => api.post(annual + '/adjust', data).then(unwrap)
export const getEmployeeHrProfile = userLegacyId => api.get(profileUrl(userLegacyId)).then(unwrap)
export const saveEmployeeHrProfile = (userLegacyId, data) => api.put(profileUrl(userLegacyId), data).then(unwrap)
export const uploadEmployeeHrProof = (userLegacyId, file) => {
  const form = new FormData()
  form.append('file', file)
  return api.post(profileUrl(userLegacyId) + '/proof', form, { timeout: 120000 }).then(unwrap)
}

export async function fetchEmployeeHrProofBlob(userLegacyId, download = false) {
  try {
    const response = await api.get(profileUrl(userLegacyId) + '/proof', {
      params: { download: download ? 1 : 0 }, responseType: 'blob', timeout: 60000
    })
    const blob = response.data
    // 仅允许受支持的图片生成预览，下载接口按附件返回二进制流。
    if (blob.size && (/^image\/(jpeg|png|webp)$/i.test(blob.type) ||
      (download && blob.type === 'application/octet-stream'))) return blob
    throw Object.assign(new Error('截图格式无效'), { response, userMessage: '社保截图为空或格式不受支持' })
  } catch (error) {
    if (error.response?.data instanceof Blob) {
      try {
        const body = JSON.parse(await error.response.data.text())
        error.userMessage = Object.values(body.errors || {}).flat().find(Boolean) || body.message || error.userMessage
      } catch { /* 非 JSON 错误保留原提示 */ }
    }
    throw error
  }
}

export const previewAnnualLeaveResign = (userLegacyId, params) =>
  api.get(annual + '/resign-preview/' + encodeURIComponent(userLegacyId), { params }).then(unwrap)
export const commitAnnualLeaveResign = (userLegacyId, data) =>
  api.post(annual + '/resign-settle/' + encodeURIComponent(userLegacyId), data).then(unwrap)
export const previewAnnualLeaveYearEnd = params => api.get(annual + '/year-end-preview', { params, timeout: 60000 }).then(unwrap)
export const executeAnnualLeaveYearEnd = data => api.post(annual + '/year-end-close', data, { timeout: 120000 }).then(unwrap)
export const listAnnualLeavePlans = params => api.get(annual + '/plans', { params }).then(unwrap)
export const createAnnualLeavePlan = data => api.post(annual + '/plans', data).then(unwrap)
export const getAnnualLeavePlan = (planId, params) => api.get(planUrl(planId), { params, timeout: 60000 }).then(unwrap)
export const updateAnnualLeavePlan = (planId, data) => api.put(planUrl(planId), data).then(unwrap)
export const deleteAnnualLeavePlan = planId => api.delete(planUrl(planId)).then(unwrap)
export const saveAnnualLeavePlanItemOverride = (planId, userLegacyId, data) =>
  api.put(planUrl(planId) + '/items/' + encodeURIComponent(userLegacyId), data).then(unwrap)
export const commitAnnualLeavePlan = (planId, data) => api.post(planUrl(planId) + '/commit', data, { timeout: 300000 }).then(unwrap)
export const revertAnnualLeavePlan = (planId, data) => api.post(planUrl(planId) + '/revert', data, { timeout: 300000 }).then(unwrap)
