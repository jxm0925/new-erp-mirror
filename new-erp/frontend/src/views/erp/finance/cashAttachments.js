import { Message } from 'element-ui'

// 收付款和转账接口均为 max:20480（KiB），发票附件另按自己的 10MB 上限校验。
export function beforeCashAttachmentUpload(file) {
  if (file.size <= 20 * 1024 * 1024) return true
  Message.warning('单个附件不能超过 20MB，请重新选择文件。')
  return false
}

export function canPreviewAttachment(attachment) {
  const mime = attachment.mime_type || ''
  return mime.startsWith('image/') || mime === 'application/pdf'
}
