export function canApproveDefect(can) {
  return can('purchase.quality.view') && can(['purchase.quality.approve', 'purchase.quality.handle'])
}

// 列表投影与详情关联的任务字段不同。跳转仅使用本单有效的任务 ID，避免退回全部任务。
export function purchaseApproval(row, can) {
  const canView = can('approval.task.view')
  const id = [row?.approval_task_id, row?.approval_task?.id].find(value =>
    (typeof value === 'string' || typeof value === 'number') && /^[1-9]\d*$/.test(String(value)) && Number.isSafeInteger(Number(value))
  )
  const status = row?.approval_task_status || row?.approval_task?.task_status
  const pending = status === 'PENDING' || (!status && !!id)
  const submitted = row?.audit_status === 'pending' && (row.plan_status === 'submitted' || row.purchase_status === 'submitted')
  const path = id && canView ? '/approvals/tasks/' + id : ''
  const reason = path || !(id || status || submitted) ? '' : canView ? '暂无可见审核任务' : '无权查看审核进度'
  return { path, reason, pending }
}

// 到货详情借用列表弹窗，路由需要菜单权限，接口另需查看权。只有可编辑的草稿能直达表单。
export function purchaseReceiptRoute(receipt, can, allowEdit = false) {
  if (!receipt?.id || !can('purchase.receipt.view')) return null
  if (allowEdit && receipt.confirm_status === 'draft' && can('purchase.receipt.edit')) {
    return `/purchase/receipts/${receipt.id}/edit`
  }
  if (!can('purchase.receipt')) return null
  return { path: '/purchase/receipts', query: { receipt_id: receipt.id, keyword: receipt.receipt_no } }
}
