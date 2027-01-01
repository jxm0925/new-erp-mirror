// 首次请求完成前沿用现有默认值。服务端始终按分类、配置和实际内容复核。
const pictures = ['jpg', 'jpeg', 'png', 'webp']
const office = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx']
const cad = ['dwg', 'dxf', 'step', 'stp', 'igs', 'iges']
const contract = ['pdf', ...office, ...pictures]
const drawings = [...cad, ...contract]
const attachments = [...drawings, 'txt', 'zip', 'rar']

function rule(policy, type, label, supported, display) {
  const maxFileMB = policy?.max_size_mb || 50
  const allowed = policy?.allowed_extensions || attachments
  const extensions = supported.filter(ext => allowed.includes(ext))
  const formats = extensions.join('、').toUpperCase()
  const summary = [
    ...cad.filter(ext => extensions.includes(ext)).map(ext => '.' + ext),
    extensions.includes('pdf') && 'PDF',
    pictures.some(ext => extensions.includes(ext)) && '图片',
    office.some(ext => extensions.includes(ext)) && 'Office',
    ...['txt', 'zip', 'rar'].filter(ext => extensions.includes(ext)).map(ext => ext.toUpperCase())
  ].filter(Boolean)
  const disabled = !extensions.length
  return {
    type, label, extensions, maxFileMB, disabled, ...display,
    accept: extensions.map(extension => '.' + extension).join(','),
    formats,
    hint: disabled ? '该分类未开放上传格式' : `${summary.join(' / ')} · ≤ ${maxFileMB} MB`,
    title: disabled ? '该分类未开放上传格式' : `支持 ${formats} 格式，单个文件不超过 ${maxFileMB} MB`
  }
}

export function contractAttachmentRules(policy) {
  return [
    rule(policy, 'contract', '合同图片 / PDF', contract, { icon: 'el-icon-document' }),
    rule(policy, 'customer_agreement', '客户技术协议', drawings, { icon: 'el-icon-tickets' }),
    rule(policy, 'public_attachment', '订单附件', attachments, { icon: 'el-icon-paperclip' })
  ]
}

export function lineAttachmentRules(policy) {
  return [
    rule(policy, 'design_drawing', '设计图纸', drawings, { button: '上传图纸' }),
    rule(policy, 'customer_drawing', '客户图纸', drawings, { button: '上传图纸' }),
    rule(policy, 'technical_agreement', '技术协议', drawings, { button: '上传协议' }),
    rule(policy, 'configuration_note', '配置说明', attachments, { button: '上传说明' }),
    rule(policy, 'other', '其他技术附件', attachments, { button: '上传附件' })
  ]
}

export function attachmentError(file, rule) {
  if (rule.disabled) return rule.title
  const extension = file?.name?.match(/\.([^.]+)$/)?.[1].toLowerCase()
  if (!rule.extensions.includes(extension)) return `${rule.label}仅支持 ${rule.formats} 格式`
  if (!file.size) return `${rule.label}不能上传空文件`
  if (file.size > rule.maxFileMB * 1024 * 1024) return `${rule.label}单个文件不能超过 ${rule.maxFileMB} MB`
  return ''
}
