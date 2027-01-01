import { formatMoney as displayMoney } from '@/utils/money.js'
import { erpDateTime } from '@/utils/dateTime'

export default {
  applyPagination(target, payload) {
    target.page = Number(payload.current_page || 1)
    target.per_page = Number(payload.per_page || target.per_page || 10)
    target.total = Number(payload.total || 0)
  },
  mapBalance(row) {
    const rel = row.item?.sku_relations?.[0] || row.item?.skuRelations?.[0] || {}
    return {
      id: row.id,
      item_id: row.item_id,
      item_code: row.item?.item_code || '',
      item_name: row.item?.item_name || '',
      spec: [row.item?.spec, row.item?.model].filter(Boolean).join(' / '),
      management_scope: row.item?.management_scope || 'factory',
      serial_tracking_mode: row.item?.serial_tracking_mode || (row.item?.is_serial_managed ? 'required' : 'none'),
      is_serial_managed: Boolean(row.item?.is_serial_managed),
      unit_id: row.unit_id || row.item?.unit_id || null,
      unit: row.unit?.unit_name || row.item?.unit?.unit_name || '',
      category: row.item?.item_type || '',
      warehouse_id: row.warehouse_id || null,
      warehouse_name: row.warehouse?.warehouse_name || '',
      location_id: row.location_id || null,
      location_name: row.location?.location_name || '',
      batch_no: row.batch_no || '',
      quantity_on_hand: Number(row.quantity_on_hand || 0),
      quantity_available: Number(row.quantity_available || 0),
      quantity_locked: Number(row.quantity_locked || 0),
      quantity_defective: Number(row.quantity_defective || 0),
      quantity_pending: Number(row.quantity_pending || 0),
      inventory_value: row.inventory_value == null ? null : Number(row.inventory_value),
      average_unit_cost: row.average_unit_cost == null ? null : Number(row.average_unit_cost),
      last_transaction_at: row.last_transaction_at || '',
      batch_count: Number(row.batch_count || 0),
      balance_count: Number(row.balance_count || 0),
      measure: row.measure || null,
      product_code: rel.sku?.product?.product_code || '',
      sku_code: rel.sku?.sku_code || ''
    }
  },
  mapTransactionLine(line) {
    const row = line.transaction || {}
    return {
      id: line.id,
      tx_no: row.transaction_no,
      transaction_type: row.transaction_type,
      transaction_type_text: this.transactionTypeText(row.transaction_type),
      source_type_text: this.sourceTypeText(row.source_type),
      source_no: row.source_no,
      item_code: line.item_code,
      item_name: line.item_name,
      warehouse_name: line.warehouse?.warehouse_name || '',
      location_name: line.location?.location_name || '',
      batch_no: line.batch_no,
      change_qty: Number(line.change_qty || 0),
      balance_qty: Number(line.balance_after_qty || 0),
      change_length_m: line.change_length_m === undefined || line.change_length_m === null ? null : Number(line.change_length_m),
      balance_after_length_m: line.balance_after_length_m === undefined || line.balance_after_length_m === null ? null : Number(line.balance_after_length_m),
      unit: line.item?.unit?.unit_name || '',
      posting_status_text: this.postingStatusText(row.posting_status),
      posted_by: row.posted_by || '系统',
      posted_by_name: line.posted_by_name || '未记录',
      cost_amount: line.cost_amount == null ? null : Number(line.cost_amount),
      posted_at: this.dateTime(row.posted_at || row.created_at)
    }
  },
  quantityNumber(value) {
    return Number(value || 0).toLocaleString('zh-CN', { maximumFractionDigits: 8 })
  },
  money(value) {
    if (value === null || value === undefined || value === '') return '—'
    return displayMoney(value || 0)
  },
  dateTime(value) {
    return value ? erpDateTime(value, 19) : '--'
  },
  transactionTypeText(type) {
    return ({ opening_inbound: '期初入库', purchase_receipt_posting: '采购到货入库', purchase_receipt_quality_release: '不合格品转合格补入库', purchase_receipt_cost_adjustment: '采购成本补差', purchase_return_outbound: '采购退货出库', inventory_quality_outbound: '库存质量换货原品出库', manual_adjustment: '手工库存调整', inventory_transfer: '库存调拨' })[type] || '业务库存事务'
  },
  sourceTypeText(type) {
    return ({ opening_inventory: '期初库存', purchase_receipt: '采购到货单', purchase_finance_correction: '采购金额更正记录', purchase_defect_handling: '不合格品处理单', purchase_return: '采购退货单', inventory_quality_event: '库存质量事件', inventory_adjustment: '手工调整单' })[type] || '业务来源'
  },
  meters(value) {
    return `${Number(Number(value || 0).toFixed(3)).toLocaleString('zh-CN', { maximumFractionDigits: 3 })} 米`
  },
  signedMeters(value) {
    return `${Number(value) > 0 ? '+' : ''}${this.meters(value)}`
  },
  serialNumberList(value) { return String(value || '').split(/[\r\n,;，；]+/).map(v => v.trim()).filter(Boolean) },
  postingStatusText(status) {
    return ({ pending: '待库存过账', posted: '已库存过账', not_required: '无需库存过账', failed: '过账失败', cancelled: '已取消' })[status] || '未知'
  }
}
