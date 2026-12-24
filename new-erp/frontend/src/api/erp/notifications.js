import axios from 'axios'
import { createErpApi } from './http'

const api = createErpApi()
const path = '/v1/erp/notifications'
const body = response => response.data.data

export const getNotificationSummary = params => api.get(path + '/summary', { params }).then(body)
export const getNotifications = params => api.get(path, { params }).then(body)
export const markNotificationRead = id => api.post(path + '/' + encodeURIComponent(id) + '/read').then(body)
export const markAllNotificationsRead = category => api.post(path + '/read-all', { category }).then(body)

// 公共屏与后台可能在同一浏览器中打开。访客请求不能带员工令牌，也不能触发后台的 401 清理。
const base = (process.env.VUE_APP_BASE_API || '/api').replace(/\/$/, '')
const screen = axios.create({
  baseURL: base.endsWith('/v1') ? base : base + '/v1',
  timeout: 20000,
  withCredentials: false
})
export const getScreenNotices = screenKey => screen.get('/erp/public/screen-notices/' + encodeURIComponent(screenKey)).then(body)
