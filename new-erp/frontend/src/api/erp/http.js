import axios from 'axios'

// VUE_APP_BASE_API 是唯一配置来源，避免迁移目录后仍误连旧 Nginx 站点。
//
// 所有 ERP 接口客户端都必须由这里创建：此前各模块各自 axios.create，只有主数据客户端
// 处理 401，生产/下料页面在令牌过期后停在原页反复报错而不回登录页。
// 统一后各客户端只保留超时和兜底提示的差异，令牌、401 清理和错误文案提取只有一处实现。
const SESSION_KEYS = ['erp_token', 'erp_user', 'erp_me', 'erp_permissions', 'erp_menus']

function firstValidationMessage(errors) {
  if (!errors) return ''
  return Object.values(errors).flat().find(Boolean) || ''
}

export const timeoutMessage = '请求超时，请稍后重试或缩小筛选范围'

export function isRequestCanceled(error) {
  return axios.isCancel(error) || (axios.isAxiosError(error) && error.code === 'ERR_CANCELED')
}

export function isRequestTimeout(error) {
  return axios.isAxiosError(error) && ['ECONNABORTED', 'ETIMEDOUT'].includes(error.code)
}

export function createErpApi({ timeout = 20000, fallbackMessage = '请求失败，请稍后重试' } = {}) {
  const api = axios.create({ baseURL: process.env.VUE_APP_BASE_API, timeout })
  api.interceptors.request.use(config => {
    const token = localStorage.getItem('erp_token')
    if (token) config.headers.Authorization = `Bearer ${token}`
    return config
  })
  api.interceptors.response.use(response => response, error => {
    // 保留拒绝语义，尤其不能把写请求超时当作成功或自动重试。
    if (isRequestCanceled(error)) return Promise.reject(error)
    if (isRequestTimeout(error)) return Promise.reject(Object.assign(error, { userMessage: timeoutMessage }))
    const body = error.response?.data
    // 切号后旧通知、会话请求仍可能返回 401，只让原请求对应的会话失效。
    const token = localStorage.getItem('erp_token')
    const authorization = error.config?.headers?.Authorization
    if (error.response?.status === 401 && (token ? authorization === `Bearer ${token}` : !authorization)) {
      SESSION_KEYS.forEach(key => localStorage.removeItem(key))
      window.dispatchEvent(new Event('erp:session-cleared'))
      try { sessionStorage.removeItem('erp_visited_views') } catch { /* 存储不可用时忽略 */ }
      const currentPath = window.location.hash.slice(1).split('?')[0]
      if (currentPath !== '/login' && currentPath !== '/display/assembly') window.location.hash = '#/login'
    }
    // 生产/销售接口的校验失败统一返回“请求参数校验失败。”，具体字段原因在 errors 中，优先展示。
    const message = firstValidationMessage(body?.errors) || body?.message || fallbackMessage
    return Promise.reject(Object.assign(error, { userMessage: message, errorCode: body?.error_code }))
  })
  return api
}
