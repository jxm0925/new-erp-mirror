import api from './master'

const base = '/v1/erp/finance/payment-requests'
const phones = base + '/phone-book'
const payee = base + '/my-payee'
const config = '/v1/erp/payment-requests/dingtalk/config'
const financeSettings = '/v1/erp/system/settings/finance'

export const getPaymentRequestMeta = params => api.get(base + '/meta', { params })
export const getPaymentBaseSettings = () => api.get(financeSettings)
export const savePaymentBaseSettings = data => api.put(financeSettings, data)
export const listPaymentRequests = params => api.get(base, { params })
export const createPaymentRequest = data => api.post(base, data)
export const getPaymentRequest = id => api.get(`${base}/${id}`)
export const payPaymentRequest = (id, data) => api.post(`${base}/${id}/pay`, data)
export const returnFixPaymentRequest = (id, data) => api.post(`${base}/${id}/return-fix`, data)
export const resubmitFixPaymentRequest = (id, data) => api.post(`${base}/${id}/resubmit-fix`, data)
export const rejectPaymentRequest = (id, data) => api.post(`${base}/${id}/reject`, data)
export const withdrawPaymentRequest = (id, data) => api.post(`${base}/${id}/withdraw`, data)
export const updatePaymentRequestInvoice = (id, data) => api.put(`${base}/${id}/invoice`, data)
export const createPaymentRequestRefund = (id, data) => api.post(`${base}/${id}/refunds`, data)

export function uploadPaymentRequestAttachment(file, attachmentType, onUploadProgress) {
  const form = new FormData()
  form.append('file', file)
  form.append('attachment_type', attachmentType)
  return api.post(base + '/attachments', form, {
    headers: { 'Content-Type': 'multipart/form-data' }, onUploadProgress, timeout: 120000
  })
}

export const fetchPaymentRequestAttachmentBlob = (attachmentId, download = false) =>
  api.get(`${base}/attachments/${attachmentId}/file`, {
    params: download ? { download: 1 } : {}, responseType: 'blob', timeout: 120000
  })

export const listPaymentPhoneBook = params => api.get(phones, { params })
export const createPaymentPhoneBook = data => api.post(phones, data)
export const updatePaymentPhoneBook = (id, data) => api.put(`${phones}/${id}`, data)
export const deletePaymentPhoneBook = id => api.delete(`${phones}/${id}`)
export const getMyPaymentPayee = () => api.get(payee)
export const saveMyPaymentPayee = data => api.put(payee, data)
export const getPaymentDingTalkConfig = () => api.get(config)
export const listPaymentDingTalkTemplates = params => api.get(base + '/dingtalk/templates', { params })
export const updatePaymentDingTalkConfig = data => api.put(config, data)
export const syncPaymentDingTalk = data => api.post(base + '/dingtalk/sync', data, { timeout: 120000 })
