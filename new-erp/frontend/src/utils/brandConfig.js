import Vue from 'vue'
import { createErpApi } from '@/api/erp/http'

const api = createErpApi({ timeout: 6000 })
const defaults = { system_name: '智能ERP', short_name: 'ERP', company_name: '', media_domain: '', legacy_media_host: '' }
export const brandConfig = Vue.observable({ ...defaults })
let revision = 0

export function applyBrand(profile) {
  revision++
  Object.keys(defaults).forEach(key => { brandConfig[key] = profile[key] || defaults[key] })
}

export function loadBrand() {
  const request = ++revision
  return api.get('/v1/erp/system/brand-profile').then(({ data }) => {
    // 初次加载的慢响应不能覆盖刚保存的品牌。
    if (request === revision && data.data) applyBrand(data.data)
  }).catch(() => {
    // 品牌暂不可用时允许正常登录，保留当前已加载的展示名。
  })
}

export const readBrandSettings = () => api.get('/v1/erp/system/settings/brand')
export const saveBrandSettings = payload => api.put('/v1/erp/system/settings/brand', payload)
