import { getSalesOrder } from '@/api/erp/sales'

// 列表行没有资金详情。仅在录单人直接确认线上草稿时补读，其他角色沿用原确认流程。
export const checkPlatformPaymentBeforeConfirm = async (vm, order, openRoute) => {
  if (order.order_status !== 'draft' || !order.allowed_actions?.platform_payment_confirm) return true
  let detail = order
  if (!detail.funding_status) {
    try {
      detail = (await getSalesOrder(order.id)).data
    } catch (error) {
      vm.$message.error(error.userMessage || '平台付款状态读取失败，请刷新后重试')
      return false
    }
    if (vm._isDestroyed || detail.order_status !== 'draft' || !detail.allowed_actions?.submit_confirmation) {
      if (!vm._isDestroyed) vm.$message.warning('订单状态或确认权限已变化，请刷新列表')
      return false
    }
  }
  const funding = detail.funding_status
  if (!detail.allowed_actions?.platform_payment_confirm || !funding?.platform_payment_eligible || funding.platform_payment) return true

  try {
    await vm.$confirm('请先核对买家已在平台付清并保存核对结果，再确认订单。', '待核对平台付款', {
      type: 'warning', confirmButtonText: '前往核对', cancelButtonText: '取消'
    })
  } catch {
    return false
  }
  if (!vm._isDestroyed) openRoute({ path: `/sales/orders/${order.id}/edit`, query: { platform_payment: '1' } })
  return false
}
