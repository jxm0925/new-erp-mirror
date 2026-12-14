// 预警转需求与后续采购办理分别授权。没有采购读权时保留生成结果，不跳采购页。
export function canGenerateRequest(alert, can) {
  return Boolean(alert?.id && alert.is_active && !alert.purchase_request_id && can('inventory.alert.create_request'))
}

export function purchaseRequestPath(alert, can) {
  if (!alert?.purchase_request_id || !can('purchase.request.view')) return ''
  const status = alert.purchase_request?.request_status
  const edit = can('purchase.request.edit') && (!status || status === 'draft')
  return `/purchase/requests/${alert.purchase_request_id}/${edit ? 'edit' : 'detail'}`
}

export function generatedRequestMessage(requests) {
  const count = requests.length
  const number = requests[0]?.request_no
  if (count === 1) return number ? `已生成采购需求 ${number}` : '已生成采购需求'
  return `已生成 ${count} 张采购需求`
}
