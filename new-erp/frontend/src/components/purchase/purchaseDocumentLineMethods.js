import { formatPurchasePrice, purchaseLineAmount, purchaseUnitPrice, purchaseDecimal, purchasePriceText, purchasePriceRatio, purchasePriceProduct } from '@/utils/purchaseLineAmount'
import { formatMoney as displayMoney } from '@/utils/money.js'
import { listItemPurchaseConversionOptions } from '@/api/erp/master'
import { minimalValidPurchaseQuantity } from '@/utils/unitConversion'
import { roundInvoiceAmount, sumInvoiceAmounts } from '@/utils/financeInvoiceAmount'
import { previewPurchaseConversion } from '@/api/erp/purchase'
import { planAllocation, planAllocationLabel, planAllocationTag, planTargetBaseQty, planAllocatedBaseQty } from '@/utils/purchasePlanAllocation'

// 单据初始化和明细交互共用换算口径；调用方提供 type/form/items/suppliers/documentRevision。
export default {
  purchaseConversions(line, params) { return listItemPurchaseConversionOptions(line.item_id, params) },
  localConversionOptions(line) { return (line._conversionOptions || []).filter(row => row.identity_conversion || row.snapshot_option || Number(row.purchase_unit_id) === Number(line.purchase_unit_id)) },
  planningSnapshot(line) { return line._planningPreview || line.purchase_conversion_snapshot },
  planningUnitName(line) { return this.canonicalUnit(this.selectedConversion(line)?.purchase_unit)?.unit_name || this.planningSnapshot(line)?.purchase_unit_name_snapshot || '-' },
  purchaseStep(line) {
    const snapshot = this.planningSnapshot(line)
    const unit = this.canonicalUnit(this.selectedConversion(line)?.purchase_unit)
    return Math.pow(10, -Number(unit?.decimal_places ?? snapshot?.purchase_decimal_places ?? 4))
  },
  withSnapshotOption(options, snapshot) {
    const current = options.find(option => Number(option.purchase_unit_id) === Number(snapshot.purchase_unit_id))
    return [{
      snapshot_option: true, purchase_unit_id: snapshot.purchase_unit_id, base_unit_id: snapshot.base_unit_id,
      factor: snapshot.conversion_factor_snapshot, allow_actual_conversion: snapshot.allow_actual_conversion_snapshot,
      purchase_unit: { id: snapshot.purchase_unit_id, unit_name: snapshot.purchase_unit_name_snapshot, decimal_places: snapshot.purchase_decimal_places ?? this.canonicalUnit(current?.purchase_unit)?.decimal_places ?? 4 },
      base_unit: { id: snapshot.base_unit_id, unit_name: snapshot.base_unit_name_snapshot, decimal_places: snapshot.base_decimal_places ?? this.canonicalUnit(current?.base_unit)?.decimal_places ?? 4 },
    }, ...options.filter(option => Number(option.purchase_unit_id) !== Number(snapshot.purchase_unit_id))]
  },
  async initializeSplit(line, split, refresh = true) {
    const snapshot = split.purchase_conversion_snapshot
    this.$set(split, 'purchase_unit_id', split.purchase_unit_id || snapshot?.purchase_unit_id || line.purchase_unit_id)
    this.$set(split, '_conversionOptions', snapshot ? this.withSnapshotOption(line._conversionOptions || [], snapshot) : line._conversionOptions || [])
    this.$set(split, 'purchase_quantity', split.purchase_quantity ?? Number(snapshot?.purchase_qty ?? 1))
    this.$set(split, 'purchase_unit_price', split.purchase_unit_price ?? snapshot?.purchase_unit_price ?? purchasePriceProduct(split.unit_price, line._planningPreview?.conversion_factor_snapshot || 1))
    this.$set(split, 'amount', roundInvoiceAmount(split.amount ?? snapshot?.amount ?? this.dealAmount(split, true)))
    this.handleDialogSplitAmountChange(split)
    if (refresh) await this.refreshPlanning(line, split)
  },
  getLineConversionFactor(line, target = null) {
    const row = target || line
    if (row?._planningPreview?.conversion_factor_snapshot) {
      return Number(row._planningPreview.conversion_factor_snapshot)
    }
    const unitId = row?.purchase_unit_id || line?.purchase_unit_id
    const options = row?._conversionOptions || line?._conversionOptions || []
    const matched = options.find(c => Number(c.purchase_unit_id) === Number(unitId))
    if (matched && matched.factor) {
      return Number(matched.factor)
    }
    if (line?._planningPreview?.conversion_factor_snapshot) {
      return Number(line._planningPreview.conversion_factor_snapshot)
    }
    return 1
  },
  async changePlanUnit(line) { await this.refreshPlanning(line) },
  planningPreviewPayload(line, split = null, documentId = this.form.id) {
    const target = split || line
    // 新增行只用 _rowKey 跟踪界面；没有持久化的上级时不能提交下级身份。
    const lineId = documentId && Number(line.id) > 0 ? line.id : null
    return {
      item_id: line.item_id,
      purchase_unit_id: target.purchase_unit_id || line.purchase_unit_id,
      purchase_quantity: purchaseDecimal(Number(target.purchase_quantity)), is_split: Boolean(split),
      purchase_unit_price: split ? purchaseDecimal(split.purchase_unit_price) : 0,
      amount: split ? this.splitAmount(split) : undefined,
      document_type: this.type, document_id: documentId || null,
      line_id: lineId, split_id: lineId && Number(split?.id) > 0 ? split.id : null,
      request_item_id: this.type === 'plan' ? line.request_item_id || null : null
    }
  },
  applyPlanningPreview(line, target, snapshot) {
    this.$set(target, '_planningPreview', snapshot)
    this.$set(target, 'purchase_unit_id', snapshot.purchase_unit_id)
    this.$set(target, '_conversionOptions', this.withSnapshotOption(target._conversionOptions || line._conversionOptions || [], snapshot))
  },
  async refreshPlanning(line, split = null) {
    const documentRevision = this.documentRevision
    const target = split || line
    const revision = Number(target._planningRevision || 0) + 1
    this.$set(target, '_planningRevision', revision)
    this.$set(target, '_planningError', '')
    if (!line.item_id) return this.$set(target, '_planningPending', false)
    const quantity = Number(target.purchase_quantity)
    if (!(quantity > 0)) {
      this.$set(target, '_planningPending', false)
      this.$set(target, '_planningError', '采购数量必须大于0')
      return
    }

    const factor = this.getLineConversionFactor(line, target)
    const optimisticPlannedBase = Number((quantity * factor).toFixed(8))

    // 乐观即时更新快照中的折合库存与录入数量，保持进度条平稳过渡，绝不置空重统
    if (target._planningPreview) {
      this.$set(target._planningPreview, 'planned_base_qty', optimisticPlannedBase)
      this.$set(target._planningPreview, 'purchase_qty', quantity)
      if (split && split.purchase_unit_price != null) {
        this.$set(target._planningPreview, 'purchase_unit_price', purchasePriceText(split.purchase_unit_price || 0))
        this.$set(target._planningPreview, 'amount', this.splitAmount(split))
      }
    } else {
      this.$set(target, '_planningPreview', {
        item_id: line.item_id,
        purchase_unit_id: target.purchase_unit_id || line.purchase_unit_id,
        purchase_qty: quantity,
        planned_base_qty: optimisticPlannedBase,
        conversion_factor_snapshot: String(factor),
        base_unit_name_snapshot: this.plannedBaseUnit(line)
      })
    }

    // 乐观值仅供即时显示。服务端回执前不能把尚未校验的数量用于批量分配或保存。
    this.$set(target, '_planningPending', true)
    try {
      const { data } = await previewPurchaseConversion(this.planningPreviewPayload(line, split))
      if (this._isDestroyed || target._planningRevision !== revision || documentRevision !== this.documentRevision) return
      this.applyPlanningPreview(line, target, data.data)
    } catch (error) {
      if (!this._isDestroyed && documentRevision === this.documentRevision && target._planningRevision === revision) this.$set(target, '_planningError', error.userMessage || '采购换算计算失败')
    } finally {
      if (!this._isDestroyed && documentRevision === this.documentRevision && target._planningRevision === revision) this.$set(target, '_planningPending', false)
    }
  },
  plannedBaseQty(row) {
    const snap = row._planningPreview || row.purchase_conversion_snapshot
    if (snap) {
      return Number(snap.planned_base_qty || 0).toLocaleString('zh-CN', { maximumFractionDigits: 6 })
    }
    return Number(row.purchase_quantity || 1).toLocaleString('zh-CN', { maximumFractionDigits: 6 })
  },
  plannedBaseUnit(row) {
    const snap = row._planningPreview || row.purchase_conversion_snapshot
    if (snap && snap.base_unit_name_snapshot) return snap.base_unit_name_snapshot
    return this.itemUnitName(row.item_id)
  },
  isConvertedUnit(row) {
    const snap = row._planningPreview || row.purchase_conversion_snapshot
    if (!snap) return false
    const factor = Number(snap.conversion_factor_snapshot ?? snap.conversion_factor ?? 1)
    const purchaseId = Number(snap.purchase_unit_id ?? 0)
    const baseId = Number(snap.base_unit_id ?? 0)
    return factor !== 1 || (purchaseId && baseId && purchaseId !== baseId)
  },
  conversionFormulaTip(row) {
    const snap = row._planningPreview || row.purchase_conversion_snapshot
    const pUnit = snap?.purchase_unit_name_snapshot || this.planningUnitName(row)
    const bUnit = snap?.base_unit_name_snapshot || this.plannedBaseUnit(row)
    const factor = Number(snap?.conversion_factor_snapshot || 1).toLocaleString('zh-CN', { maximumFractionDigits: 6 })
    return `换算规则：1 ${pUnit} = ${factor} ${bUnit}`
  },
  getItem(id) {
    if (!id) return null
    let item = this.items.find(row => Number(row.id) === Number(id))
    if (!item) {
      const line = this.form.items.find(row => Number(row.item_id) === Number(id))
      if (line && line.item) {
        item = line.item
        this.rememberItem(item)
      }
    }
    return item || null
  },
  itemCode(id) {
    const item = this.getItem(id)
    return item ? item.item_code : '-'
  },
  itemNameOnly(id) {
    const item = this.getItem(id)
    return item ? item.item_name : '-'
  },
  itemSpec(id) {
    const item = this.getItem(id)
    return item ? (item.spec_model || item.spec || item.model || '') : ''
  },
  remainingPurchaseQuantity(line) {
    const remaining = this.remaining(line)
    if (remaining <= 0.00000001) return 0
    const factor = Number(line._planningPreview?.conversion_factor_snapshot || 1)
    const step = this.purchaseStep(line)
    return Number((Math.ceil(remaining / factor / step - 0.00000001) * step).toFixed(8))
  },
  splitStep(line) {
    // 保存接口和库存数量最多四位小数。采购单位的一小格不一定能折成合法库存量。
    const snap = this.planningSnapshot(line)
    const purchaseDecimals = Math.min(4, Number(snap.purchase_decimal_places ?? 4))
    const baseDecimals = Math.min(4, Number(snap.base_decimal_places ?? 4))
    const step = Number((10 ** -purchaseDecimals).toFixed(4))
    const amount = minimalValidPurchaseQuantity(snap.conversion_factor_snapshot, baseDecimals, purchaseDecimals, step) || step
    const base = amount * Number(snap.conversion_factor_snapshot)
    return base > 0 && Math.abs(base - Number(base.toFixed(baseDecimals))) <= 0.00000001 ? amount : 0
  },
  rememberItem(item) {
    if (!item || !item.id) return
    const index = this.items.findIndex(row => Number(row.id) === Number(item.id))
    if (index >= 0) this.$set(this.items, index, item)
    else this.items.push(item)
  },
  async loadLineConversions(line, chooseDefault = true) {
    if (!line.item_id) return this.$set(line, '_conversionOptions', [])
    const documentRevision = this.documentRevision
    const itemId = line.item_id
    const { data } = await listItemPurchaseConversionOptions(itemId, { page: 1, per_page: 10, ids: !chooseDefault && line.purchase_unit_id ? [line.purchase_unit_id] : undefined })
    if (this._isDestroyed || line.item_id !== itemId || documentRevision !== this.documentRevision || !this.form.items.includes(line)) return
    this.applyLineConversionOptions(line, data.data || [], chooseDefault)
    if (chooseDefault) this.adjustDefaultQuantity(line)
    if (['request', 'plan'].includes(this.type)) await this.refreshPlanning(line)
    else this.applyConversion(line, false)
  },
  applyLineConversionOptions(line, conversions, chooseDefault) {
    const item = this.items.find(row => Number(row.id) === Number(line.item_id))
    const itemUnit = item && (item.unit?.standard_unit || item.unit?.standardUnit || item.unit)
    let options = [...conversions]
    if (itemUnit && !options.some(row => Number(row.purchase_unit_id) === Number(itemUnit.id))) {
      options.unshift({ purchase_unit_id: itemUnit.id, base_unit_id: itemUnit.id, factor: 1, is_default: options.length === 0, allow_actual_conversion: false, purchase_unit: itemUnit, base_unit: itemUnit, identity_conversion: true })
    }
    const snapshot = line.purchase_conversion_snapshot || (line.conversion_factor_snapshot ? line : null)
    if (!chooseDefault && snapshot) options = this.withSnapshotOption(options, snapshot)
    this.$set(line, '_conversionOptions', options)
    if (chooseDefault || !line.purchase_unit_id) {
      const selected = options.find(row => row.is_default) || options[0]
      if (selected) this.$set(line, 'purchase_unit_id', selected.purchase_unit_id)
    }
  },
  adjustDefaultQuantity(line, silent = false) {
    const field = ['request', 'plan'].includes(this.type) ? 'purchase_quantity' : 'qty'
    const conversion = this.selectedConversion(line)
    if (!conversion || Number(line[field]) !== 1) return
    const purchase = this.canonicalUnit(conversion.purchase_unit) || {}
    const base = this.canonicalUnit(conversion.base_unit) || {}
    const minimum = minimalValidPurchaseQuantity(conversion.factor, base.decimal_places ?? 4, purchase.decimal_places ?? 4)
    if (minimum === null) return
    this.$set(line, field, minimum)
    const purchaseName = purchase.unit_name || purchase.symbol || ''
    const baseName = base.unit_name || base.symbol || ''
    if (!silent) this.$message.info(`${this.itemName(line.item_id)}：1 ${purchaseName} 折合 ${Number(conversion.factor)} ${baseName}，${baseName}须为整数，默认数量已调整为 ${minimum} ${purchaseName}`)
    return true
  },
  selectedConversion(line) { return (line._conversionOptions || []).find(row => Number(row.purchase_unit_id) === Number(line.purchase_unit_id)) },
  purchaseOptionLabel(conversion) {
    const purchaseUnit = conversion && (conversion.purchase_unit?.standard_unit || conversion.purchase_unit?.standardUnit || conversion.purchase_unit)
    const baseUnit = conversion && (conversion.base_unit?.standard_unit || conversion.base_unit?.standardUnit || conversion.base_unit)
    const purchaseName = purchaseUnit && (purchaseUnit.unit_name || purchaseUnit.symbol || purchaseUnit.unit_code) || '-'
    const baseName = baseUnit && (baseUnit.unit_name || baseUnit.symbol || baseUnit.unit_code) || '-'
    const factor = Number(conversion && conversion.factor || 1)
    const isBase = factor === 1 && (Number(conversion?.purchase_unit_id) === Number(conversion?.base_unit_id) || purchaseName === baseName)
    const factorText = isBase ? '基本库存单位' : `1 ${purchaseName} = ${factor.toLocaleString('zh-CN', { maximumFractionDigits: 6 })} ${baseName}`
    return `${purchaseName}（${factorText}）${conversion && conversion.is_default ? ' · 默认' : ''}`
  },
  canonicalUnit(unit) { return unit && (unit.standard_unit || unit.standardUnit || unit) },
  applyConversion(line, preserveBaseQuantity = false) {
    const c = this.selectedConversion(line)
    if (!c) return
    const previousFactor = Number(line._effectiveConversionFactor || line.conversion_factor_preview || line.conversion_factor_snapshot || 0)
    const previousBaseQuantity = Number(line.qty || 0) * previousFactor
    const previousBaseUnitPrice = purchasePriceRatio(line.unit_price || 0, previousFactor)
    const nextFactor = Number(c.factor)
    const purchaseUnit = this.canonicalUnit(c.purchase_unit)
    const baseUnit = this.canonicalUnit(c.base_unit)
    if (preserveBaseQuantity && previousFactor > 0 && nextFactor > 0) {
      const scale = Math.pow(10, Number(purchaseUnit?.decimal_places ?? 4))
      this.$set(line, 'qty', Math.ceil(previousBaseQuantity / nextFactor * scale - 0.00000001) / scale)
      this.$set(line, 'unit_price', purchasePriceProduct(previousBaseUnitPrice, nextFactor))
    }
    this.$set(line, 'conversion_factor_preview', nextFactor)
    this.$set(line, 'purchase_unit_name_preview', purchaseUnit && (purchaseUnit.unit_name || purchaseUnit.symbol || purchaseUnit.unit_code))
    this.$set(line, 'base_unit_name_preview', baseUnit && (baseUnit.unit_name || baseUnit.symbol || baseUnit.unit_code))
    this.$set(line, 'allow_actual_conversion_preview', Boolean(c.allow_actual_conversion))
    this.$set(line, '_effectiveConversionFactor', nextFactor)
    if (this.type === 'order' && preserveBaseQuantity && line.amount != null) this.handleOrderAmountChange(line)
  },
  changePurchaseUnit(line) { this.applyConversion(line, true) },
  effectiveConversionFactor(line) { return Number(this.type === 'order' ? (line.conversion_factor_preview || line.conversion_factor_snapshot || 0) : (line.conversion_factor_snapshot || line.conversion_factor_preview || 0)) },
  conversionFactor(line) { return this.effectiveConversionFactor(line).toLocaleString('zh-CN', { maximumFractionDigits: 6 }) },
  baseUnitName(line) { const c = this.selectedConversion(line); const selectedBase = this.canonicalUnit(c && c.base_unit); return (this.type === 'order' ? line.base_unit_name_preview : line.base_unit_name_snapshot) || line.base_unit_name_preview || (selectedBase && (selectedBase.unit_name || selectedBase.symbol || selectedBase.unit_code)) || '-' },
  standardBaseQtyNumber(line) {
    const quantity = Number(line.qty || 0)
    const factor = this.effectiveConversionFactor(line)
    return quantity > 0 && factor > 0 ? quantity * factor : Number(line.standard_base_qty || 0)
  },
  standardBaseQty(line) { return this.standardBaseQtyNumber(line).toLocaleString('zh-CN', { maximumFractionDigits: 6 }) },
  baseUnitPrice(line) { const factor = this.effectiveConversionFactor(line); return factor > 0 ? formatPurchasePrice(purchasePriceRatio(line.unit_price || 0, factor)) : '-' },
  allocated(line) {
    return planAllocatedBaseQty(line)
  },
  lineTargetBaseQty(line) {
    return planTargetBaseQty(line)
  },
  remaining(line) {
    if (!line) return 0
    return Math.max(0, planAllocation(line).delta)
  },
  itemName(id) { const item = this.items.find(i => Number(i.id) === Number(id)); return item ? `${item.item_code} / ${item.item_name}${item.spec_model ? ` / ${item.spec_model}` : ''}` : '请选择物料' },
  itemUnitName(id) {
    const item = this.items.find(row => Number(row.id) === Number(id))
    const unit = item && (item.unit || item.inventory_unit || item.base_unit)
    const canonical = unit && (unit.standard_unit || unit.standardUnit || unit)
    return canonical ? (canonical.unit_name || canonical.symbol || canonical.unit_code) : '-'
  },
  purchasePrice: formatPurchasePrice,
  dealAmount(line, split = false) {
    const amount = purchaseLineAmount(split ? line.purchase_quantity : line.qty, split ? line.purchase_unit_price : line.unit_price)
    if (!['order', 'plan'].includes(this.type)) return amount
    return line.amount == null || line.amount === '' ? amount : roundInvoiceAmount(purchaseDecimal(line.amount))
  },
  handleOrderPriceChange(line) {
    this.$set(line, '_priceHint', '')
    if (this.type === 'order') this.$set(line, 'amount', purchaseLineAmount(line.qty, line.unit_price))
  },
  handleOrderQuantityChange(line) {
    this.handleOrderPriceChange(line)
  },
  handleOrderAmountChange(line) {
    // 成交总额独立保存，反算单价的八位舍入不能再覆盖该金额。
    this.$set(line, 'amount', roundInvoiceAmount(purchaseDecimal(line.amount) || 0))
    if (Number(line.qty) > 0) this.$set(line, 'unit_price', purchaseUnitPrice(line.qty, line.amount, line.unit_price))
    this.$set(line, '_priceHint', '')
  },
  supplierName(id) {
    if (!id) return '-'
    const s = this.suppliers.find(row => Number(row.id) === Number(id))
    return s ? s.supplier_name : '--'
  },
  handleDialogSplitPriceChange(split) {
    this.$set(split, 'amount', purchaseLineAmount(split.purchase_quantity, split.purchase_unit_price))
    if (split && split._planningPreview) {
      this.$set(split._planningPreview, 'purchase_unit_price', purchasePriceText(split.purchase_unit_price || 0))
      this.$set(split._planningPreview, 'amount', this.splitAmount(split))
    }
  },
  handleDialogSplitQuantityChange(line, split) {
    this.handleDialogSplitPriceChange(split)
    this.refreshPlanning(line, split)
  },
  handleDialogSplitAmountChange(split) {
    this.$set(split, 'amount', roundInvoiceAmount(purchaseDecimal(split.amount) || 0))
    if (Number(split.purchase_quantity) > 0) this.$set(split, 'purchase_unit_price', purchaseUnitPrice(split.purchase_quantity, split.amount, split.purchase_unit_price))
    if (split._planningPreview) {
      this.$set(split._planningPreview, 'purchase_unit_price', split.purchase_unit_price)
      this.$set(split._planningPreview, 'amount', split.amount)
    }
  },
  hasAllocatedSupplier(row) {
    return (row?.splits || []).some(s => Boolean(s.supplier_id))
  },
  allocatedSuppliersCount(row) {
    const ids = new Set((row?.splits || []).filter(s => Boolean(s.supplier_id)).map(s => s.supplier_id))
    return ids.size
  },
  hasUnassignedSplit(row) {
    const splits = row?.splits || []
    return splits.length > 0 && splits.some(s => !s.supplier_id)
  },
  isPlanBalanced(row) {
    return planAllocation(row).balanced
  },
  allocationLabel(row) { return planAllocationLabel(planAllocation(row)) },
  allocationTag(row) { return planAllocationTag(planAllocation(row)) },
  splitAmount(split) {
    return this.dealAmount(split, true)
  },
  lineTotalAmount(line) {
    return sumInvoiceAmounts((line.splits || []).map(split => this.splitAmount(split)))
  },
  money(v) { return displayMoney(v || 0) }
}
