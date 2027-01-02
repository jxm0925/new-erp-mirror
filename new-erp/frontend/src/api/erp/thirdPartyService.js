import api from './master'

const BASE = '/v1/erp/system/third-party-services'

export const getServiceCatalog = () => api.get(`${BASE}/catalog`)
export const getCrmRuleSettings = () => api.get('/v1/erp/system/settings/crm_rules')
export const saveCrmRuleSettings = payload => api.put('/v1/erp/system/settings/crm_rules', payload)
export const getSalesRuleSettings = () => api.get('/v1/erp/system/settings/sales_rules')
export const saveSalesRuleSettings = payload => api.put('/v1/erp/system/settings/sales_rules', payload)
export const getAftersalesRuleSettings = () => api.get('/v1/erp/system/settings/aftersales_rules')
export const saveAftersalesRuleSettings = payload => api.put('/v1/erp/system/settings/aftersales_rules', payload)
export const readSsoMapping = () => api.get('/v1/erp/system/settings/auth')
export const saveSsoMapping = payload => api.put('/v1/erp/system/settings/auth', payload)

export const getAliyunOssConfig = () => api.get(`${BASE}/aliyun-oss`)

export const saveAliyunOssConfig = data => api.put(`${BASE}/aliyun-oss`, data)

export const rotateAliyunOssSecret = data => api.post(`${BASE}/aliyun-oss/rotate-secret`, data)

export const checkAliyunOssConnection = data => api.post(`${BASE}/aliyun-oss/check-connection`, data)

export const decryptAliyunOssSecret = data => api.post(`${BASE}/aliyun-oss/decrypt-secret`, data)

export const getCrmAiConfig = () => api.get(`${BASE}/crm-ai`)

// 查询厂商目录和 JSON 对话分别最长 20 秒和 65 秒，预留并行识图检测的 12 秒及网络耗时。
export const saveCrmAiConfig = data => api.put(`${BASE}/crm-ai`, data, { timeout: 90000 })

export const listCrmAiModels = data => api.post(`${BASE}/crm-ai/models`, data, { timeout: 45000 })

export const checkCrmAiModel = data => api.post(`${BASE}/crm-ai/check`, data, { timeout: 90000 })

export const decryptCrmAiSecret = data => api.post(`${BASE}/crm-ai/decrypt-secret`, data)

export const setDefaultCrmAi = (serviceCode, data = {}) => api.post(`${BASE}/crm-ai/${serviceCode}/default`, data)

export const deleteCrmAi = serviceCode => api.delete(`${BASE}/crm-ai/${serviceCode}`)

const DINGTALK = `${BASE}/dingtalk`
// 检测允许单次超时 30 秒。涉及通讯录的写操作还会重新分页拉取成员，不能沿用默认 20 秒超时。
const DIRECTORY_TIMEOUT = 120000

export const getDingTalkConfig = () => api.get(DINGTALK)
export const saveDingTalkConnection = payload => api.put(`${DINGTALK}/connection`, payload,
  payload.verify_before_save ? { timeout: 45000 } : {})
export const listDingTalkTemplates = params => api.get(`${DINGTALK}/templates`, { params, timeout: DIRECTORY_TIMEOUT })
export const saveDingTalkAttendance = payload => api.put(`${DINGTALK}/attendance-sync`, payload)
export const saveDingTalkOrgSync = payload => api.put(`${DINGTALK}/org-sync`, payload)
export const getDingTalkCalendar = () => api.get(`${DINGTALK}/calendar`)
export const saveDingTalkCalendar = payload => api.put(`${DINGTALK}/calendar`, payload)
export const getDingTalkHolidays = params => api.get(`${DINGTALK}/holidays`, { params })
export const saveDingTalkConfig = payload => api.put(DINGTALK, payload)
export const rotateDingTalkSecret = payload => api.post(`${DINGTALK}/rotate-secret`, payload, { timeout: 45000 })
export const checkDingTalkConnection = payload => api.post(`${DINGTALK}/check-connection`, payload, { timeout: 45000 })
export const decryptDingTalkSecret = payload => api.post(`${DINGTALK}/decrypt-secret`, payload)
export const listDingTalkDirectory = params => api.get(`${DINGTALK}/directory`, { params, timeout: DIRECTORY_TIMEOUT })
export const listDingTalkBindings = params => api.get(`${DINGTALK}/bindings`, { params })
export const autoMatchDingTalkBindings = payload => api.post(`${DINGTALK}/bindings/auto-match`, payload, { timeout: DIRECTORY_TIMEOUT })
export const syncDingTalkMobiles = payload => api.post(`${DINGTALK}/bindings/sync-mobiles`, payload, { timeout: DIRECTORY_TIMEOUT })
export const bindDingTalkUser = (userLegacyId, payload) => api.put(`${DINGTALK}/bindings/${userLegacyId}`, payload, { timeout: DIRECTORY_TIMEOUT })
export const unbindDingTalkUser = userLegacyId => api.delete(`${DINGTALK}/bindings/${userLegacyId}`)
