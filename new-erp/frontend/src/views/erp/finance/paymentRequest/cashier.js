import { copyPlainText } from '@/utils/clipboard'
import { Message } from 'element-ui'
import './cashier.css'

export const requestProps = {
  row: { type: Object, required: true },
  meta: { type: Object, required: true },
  actions: { type: Array, required: true }
}

export const copyField = async (value, label) => {
  if (await copyPlainText(value)) Message.success('已复制' + label)
  else Message.warning('复制失败，请手动复制' + label)
}

export const accountFields = (prefix, account) => account.id
  ? { [prefix + '_account_id']: account.id }
  : { [prefix + '_account_name']: account.name.trim() }

// 只提交正在查看的版本。冲突或响应丢失时不自动重试，更不能换用新版本重放付款、退款。
export const saveRequest = async (dialog, submit, data, message) => {
  if (dialog.saving || dialog.uploading) return
  dialog.saving = true
  try {
    const response = await submit(dialog.row.id, { ...data, lock_version: dialog.row.lock_version })
    if (dialog._isDestroyed) return
    Message.success(message)
    return response.data.data
  } catch (error) {
    if (dialog._isDestroyed) return
    Message.error(error.response && error.response.status < 500
      ? error.userMessage
      : '未能确认操作结果，请刷新单据核实后再操作')
    if (error.response && [403, 409].includes(error.response.status)) dialog.$emit('conflict')
    dialog.saving = false
  }
}
