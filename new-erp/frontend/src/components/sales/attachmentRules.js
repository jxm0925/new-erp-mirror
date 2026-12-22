// 与 uploadDraftAttachment 的 max:51200 (KB) 同步。合同卡片只提供常用格式，
// 后端保留旧客户端原有的 Excel、PPT 上传能力。
const maxFileMB = 50
const pictures = ['jpg', 'jpeg', 'png', 'webp']
const office = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx']
const agreements = ['pdf', ...office, ...pictures]
const drawings = ['dwg', 'dxf', 'pdf', ...pictures, ...office]
const attachments = [...pictures, 'pdf', ...office, 'txt', 'zip', 'rar']

function rule(type, label, extensions, hint, display) {
  const formats = extensions.join('、').toUpperCase()
  return {
    type, label, extensions, hint, ...display,
    accept: extensions.map(extension => '.' + extension).join(','),
    formats,
    title: `支持 ${formats} 格式，单个文件不超过 ${maxFileMB} MB`
  }
}

export const contractAttachmentRules = Object.freeze([
  rule('contract', '合同图片 / PDF', ['pdf', ...pictures, 'doc', 'docx'], '支持 PDF / JPG / PNG / Word', { icon: 'el-icon-document' }),
  rule('customer_agreement', '客户技术协议', agreements, '支持 PDF / Word / Excel / 图片', { icon: 'el-icon-tickets' }),
  rule('public_attachment', '订单附件', attachments, '支持 图片 / PDF / Office / ZIP', { icon: 'el-icon-paperclip' })
])

export const lineAttachmentRules = Object.freeze([
  rule('design_drawing', '设计图纸', drawings, '支持 DWG / DXF / PDF / 图片 / Office', { button: '上传图纸' }),
  rule('customer_drawing', '客户图纸', drawings, '支持 DWG / DXF / PDF / 图片 / Office', { button: '上传图纸' }),
  rule('technical_agreement', '技术协议', agreements, '支持 PDF / Office / 图片', { button: '上传协议' }),
  rule('configuration_note', '配置说明', attachments, '支持 图片 / PDF / Office / TXT / ZIP / RAR', { button: '上传说明' }),
  rule('other', '其他技术附件', attachments, '支持 图片 / PDF / Office / TXT / ZIP / RAR', { button: '上传附件' })
])

export function attachmentError(file, rule) {
  const extension = file?.name?.match(/\.([^.]+)$/)?.[1].toLowerCase()
  if (!rule.extensions.includes(extension)) return `${rule.label}仅支持 ${rule.formats} 格式`
  if (!file.size) return `${rule.label}不能上传空文件`
  if (file.size > maxFileMB * 1024 * 1024) return `${rule.label}单个文件不能超过 ${maxFileMB} MB`
  return ''
}
