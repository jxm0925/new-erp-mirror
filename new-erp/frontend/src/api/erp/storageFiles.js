import { createErpApi } from './http'

const api = createErpApi({ fallbackMessage: '业务文件请求失败，请稍后重试' })
const BASE = '/v1/erp/system/storage-files'

export const listStorageFiles = (params = {}) => api.get(BASE, {
  params: { ...params, per_page: params.per_page || 10 }
})

export const getStorageFileDetail = fileKey => api.get(`${BASE}/detail`, {
  params: { file_key: fileKey }
})

export const fetchStorageFileBlob = (fileKey, mode = 'preview', signal) => {
  const action = mode === 'download' ? 'download' : 'preview'
  return api.get(`${BASE}/${action}`, {
    params: { file_key: fileKey },
    responseType: 'blob',
    timeout: 60000,
    signal
  }).then(response => response.data).catch(async error => {
    // 文件接口的鉴权、过期和格式校验错误也会被 Axios 包成 Blob。
    const body = error.response?.data
    if (body instanceof Blob && body.type.includes('json')) {
      try {
        const { message } = JSON.parse(await body.text())
        if (message) error.userMessage = message
      } catch (_) { /* 非 JSON 错误保留统一客户端提示 */ }
    }
    throw error
  })
}

export const scanOrphanStorageFiles = () => api.post(`${BASE}/scan-orphans`, {}, { timeout: 60000 })

export const cleanupStorageFiles = items => api.post(`${BASE}/cleanup`, {
  items: items.map(({ file_key }) => ({ file_key }))
}, { timeout: 60000 })
