<?php

namespace App\Services\Erp\Inventory;

use App\Models\Erp\InventoryBalance;
use App\Models\Erp\InventoryPostingLog;
use App\Models\Erp\InventorySerial;
use App\Models\Erp\InventorySerialEvent;
use App\Models\Erp\InventoryTransaction;
use App\Models\Erp\InventoryTransactionItem;
use App\Models\Erp\PurchaseReceipt;
use App\Models\Erp\PurchaseReceiptItemAllocation;
use App\Models\Erp\PurchaseReturn;
use App\Services\Erp\CuttingDecimal;
use App\Services\Erp\InventoryAvailabilityService;
use App\Services\Erp\InventorySerialApplicationService;
use App\Services\Erp\MaterialPhysicalService;
use App\Services\Erp\PurchaseCurrencyService;
use App\Services\Erp\PurchaseReceiptAllocationService;
use App\Services\Erp\PurchaseReceiptManagementScopeService;
use App\Services\Erp\PurchaseReceiptPostingEligibilityService;
use App\Services\Erp\PurchaseReceiptSettlementService;
use App\Services\Erp\PurchaseFinancialFactService;
use App\Services\Erp\PurchaseReceiptSalesReservationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 采购库存过账：到货入库、不合格转合格补入库、采购退货出库。业务只组装过账行，数量/成本/余额一律经 InventoryPostingKernel。 */
class PurchaseInventoryPosting
{
    public function __construct(
        private readonly InventorySerialApplicationService $serials,
        private readonly InventoryAvailabilityService $availability,
        private readonly MaterialPhysicalService $physicalMaterials,
        private readonly InventoryPostingKernel $kernel,
    )
    {
    }

    public function postPurchaseReceipt(int $receiptId, ?int $operatorId = null): InventoryTransaction
    {
        return DB::transaction(function () use ($receiptId, $operatorId) {
            $receipt = PurchaseReceipt::with(['items.item', 'items.allocations', 'supplier', 'order'])->lockForUpdate()->findOrFail($receiptId);

            if ($receipt->stock_post_status === 'posted') {
                throw ValidationException::withMessages(['receipt' => '该到货单已过账，不能重复过账。']);
            }
            if ($receipt->stock_post_status === 'not_required') {
                throw ValidationException::withMessages(['receipt' => '该到货单不包含需要库存管理的合格物料，无须库存过账。']);
            }
            if ($receipt->stock_post_status !== 'pending') {
                throw ValidationException::withMessages(['receipt' => '只有待库存过账的到货单可以过账。']);
            }
            if ($receipt->receipt_status !== 'confirmed' || $receipt->confirm_status !== 'confirmed') {
                throw ValidationException::withMessages(['receipt' => '采购到货单确认到货后，才允许库存过账。']);
            }
            app(PurchaseReceiptSettlementService::class)->refresh($receipt);
            $receipt->load(['items.item', 'supplier', 'order']);
            if (InventoryTransaction::where('source_type', 'purchase_receipt')->where('source_id', $receipt->id)->where('transaction_type', 'purchase_receipt_posting')->exists()) {
                throw ValidationException::withMessages(['receipt' => '该到货单已过账，不能重复过账。']);
            }
            app(PurchaseReceiptManagementScopeService::class)->assertReceipt($receipt);

            $receipt->load(['items.item', 'items.allocations', 'supplier', 'order']);
            app(PurchaseReceiptAllocationService::class)->ensureForConfirmation($receipt);
            $receipt->load(['items.item', 'items.allocations', 'supplier', 'order']);

            $qualifiedTotal = 0;
            foreach ($receipt->items as $line) {
                if (!(bool) $line->is_stock_item_snapshot) continue;
                if (!$line->batch_no) {
                    throw ValidationException::withMessages(['receipt' => '请先补充批次号，或按批次规则自动生成后再执行库存过账。']);
                }
                $qualifiedTotal += $this->qualifiedBaseQuantity($line);
            }
            if ($qualifiedTotal <= 0) {
                throw ValidationException::withMessages(['receipt' => '合格数量必须大于 0 才能产生正常入库流水。']);
            }

            $transaction = $this->kernel->begin([
                
                'transaction_type' => 'purchase_receipt_posting',
                'source_type' => 'purchase_receipt',
                'source_id' => $receipt->id,
                'source_no' => $receipt->receipt_no,
                'posting_status' => 'posted',
                'warehouse_id' => $receipt->items->first()?->allocations->first()?->warehouse_id,
                'location_id' => $receipt->items->first()?->allocations->first()?->location_id,
                'transaction_date' => now()->toDateString(),
                'posted_by' => $operatorId,
                'posted_at' => now(),
                'created_by' => $operatorId,
                'remark' => '采购到货入库过账',
            ]);

            $charges = app(PurchaseFinancialFactService::class)->landedCharges($receipt);
            foreach ($receipt->items as $line) {
                if (!(bool) $line->is_stock_item_snapshot) continue;
                $qty = $this->qualifiedBaseQuantity($line);
                if ($qty <= 0) continue;
                app(PurchaseFinancialFactService::class)->assertUnitPrice(bcdiv((string) $line->inventory_cost_amount, number_format($qty, 8, '.', ''), 8));
                $pipeLotId = $this->pipeLotId($line);
                $remainingCost = (string) $line->inventory_cost_amount;
                $remainingQty = number_format($qty, 8, '.', '');
                $originalQty = (string) ($line->original_received_base_qty ?: $line->actual_base_qty ?: $line->standard_base_qty ?: $line->receipt_qty);
                $remainingFreight = CuttingDecimal::share($charges[$line->id]['freight'], $originalQty, $remainingQty);
                $remainingOther = CuttingDecimal::share($charges[$line->id]['other'], $originalQty, $remainingQty);
                foreach ($line->allocations as $allocation) {
                    $allocationQty = (float) $allocation->base_qty;
                    if ($allocationQty <= 0) continue;
                    $allocationQtyDecimal = (string) $allocation->base_qty;
                    $allocationCost = CuttingDecimal::share($remainingCost, $remainingQty, $allocationQtyDecimal);
                    app(PurchaseFinancialFactService::class)->assertUnitPrice(bcdiv($allocationCost, $allocationQtyDecimal, 8));
                    $allocationFreight = CuttingDecimal::share($remainingFreight, $remainingQty, $allocationQtyDecimal);
                    $allocationOther = CuttingDecimal::share($remainingOther, $remainingQty, $allocationQtyDecimal);
                    $transactionItem = $this->kernel->apply($transaction, [
                        'item_id' => $line->item_id,
                        'warehouse_id' => $allocation->warehouse_id,
                        'location_id' => $allocation->location_id,
                        'batch_no' => $line->batch_no,
                        'unit_id' => $line->base_unit_id ?: $line->item?->unit_id,
                        'change_qty' => $allocationQty,
                        'unit_cost' => bcdiv($allocationCost, $allocationQtyDecimal, 8),
                        'cost_amount' => $allocationCost,
                        ...PurchaseFinancialFactService::costBreakdown($allocationCost, $allocationFreight, $allocationOther),
                        'cost_source_type' => $receipt->settlement_mode === 'replacement_no_charge'
                            ? 'purchase_exchange_replacement'
                            : 'purchase_receipt_frozen_fact',
                        'source_type' => 'purchase_receipt',
                        'source_id' => $receipt->id,
                        'source_item_id' => $line->id,
                        'physical_operation' => $line->item?->materialManagementMode() === 'physical' ? 'purchase_receipt' : null,
                        'physical_entry_count' => $allocation->physicalEntries()->count(),
                        'physical_allocation_id' => $allocation->id,
                        'remark' => '采购到货合格数量按库位分配入库',
                    ] + ($pipeLotId ? ['material_lot_id' => $pipeLotId] : []));
                    if ($line->item?->materialManagementMode() === 'physical') {
                        $this->physicalMaterials->createPurchaseReceiptPhysicals($line, $allocation, $transactionItem);
                    }
                    $this->registerReceiptSerials($receipt, $line, $allocation, $transactionItem);
                    $remainingCost = bcsub($remainingCost, $allocationCost, 4);
                    $remainingFreight = bcsub($remainingFreight, $allocationFreight, 4);
                    $remainingOther = bcsub($remainingOther, $allocationOther, 4);
                    $remainingQty = bcsub($remainingQty, $allocationQtyDecimal, 8);
                }
            }

            $qualityPending = $receipt->items->contains(fn ($line) => $line->settlement_status === 'quality_hold');
            $receipt->update(['stock_post_status' => 'posted', 'fulfillment_status' => $qualityPending ? 'pending_quality' : 'fulfilled']);
            $postingLog = InventoryPostingLog::create([
                'source_type' => 'purchase_receipt',
                'source_id' => $receipt->id,
                'source_no' => $receipt->receipt_no,
                'transaction_type' => 'purchase_receipt_posting',
                'transaction_id' => $transaction->id,
                'posting_status' => 'posted',
                'message' => '采购到货库存过账成功',
                'posted_at' => now(),
            ]);
            foreach ($receipt->items as $line) {
                $line->update($line->is_stock_item_snapshot
                    ? ['inventory_posting_status' => 'posted', 'inventory_posting_log_id' => $postingLog->id]
                    : ['inventory_posting_status' => 'not_required']);
            }

            app(PurchaseReceiptSalesReservationService::class)->reservePostedReceipt($receipt, $transaction, $operatorId);
            return $transaction->fresh(['items.item', 'items.warehouse', 'items.location']);
        }, 5);
    }

    /**
     * 到货单已按合格部分过账后，不合格品经让步接收或返修合格转为可入库数量，
     * 按“应入库数量 - 已过账数量”补一笔采购入库流水，入到该行第一条库位分配上。
     */
    /**
     * 管材按根入库：这一行的管按到货时量的每根长度（没填按物料标准长度）记一个材料批次，
     * 之后余额、流水、开料都按这个长度算米数。同一行补入库沿用同一批次。
     */
    private function pipeLotId(\App\Models\Erp\PurchaseReceiptItem $line): ?int
    {
        $item = $line->item;
        if (! $item || $item->cuttingMode() !== 'length' || $item->materialManagementMode() === 'physical') return null;
        $profile = app(StockMeasureService::class)->profile($item->loadMissing('unit'));
        if (($profile['kind'] ?? null) !== 'root') return null;
        $existing = DB::table('erp_material_lots')->where('source_type', 'purchase_receipt_item')->where('source_id', $line->id)->value('id');
        if ($existing) return (int) $existing;
        $length = (float) $line->stock_length_mm > 0 ? (float) $line->stock_length_mm : (float) $item->standard_stock_length_mm;
        if ($length <= 0) throw ValidationException::withMessages(['stock_length_mm' => "管材 {$item->item_code} 没有填每根长度，物料档案也没有标准原料长度，请在到货单里填上每根长度再入库。"]);
        return (int) DB::table('erp_material_lots')->insertGetId([
            'lot_no' => app(\App\Services\Erp\DocumentNumberService::class)->next('material_lot', 'ML'),
            'item_id' => $item->id, 'material_form' => 'FULL_STOCK', 'cut_length_mm' => round($length, 2),
            'source_type' => 'purchase_receipt_item', 'source_id' => $line->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function postPurchaseReceiptQualityRelease(int $receiptItemId, ?int $operatorId = null, ?object $handling = null): ?InventoryTransaction
    {
        return DB::transaction(function () use ($receiptItemId, $operatorId, $handling): ?InventoryTransaction {
            $line = \App\Models\Erp\PurchaseReceiptItem::with(['receipt', 'item', 'allocations'])->lockForUpdate()->findOrFail($receiptItemId);
            $receipt = $line->receipt;
            if (!$receipt || $receipt->stock_post_status !== 'posted' || !(bool) $line->is_stock_item_snapshot) return null;
            if (PurchaseReceiptPostingEligibilityService::requiresQualityClosedBeforePosting($line->item)) {
                throw ValidationException::withMessages(['receipt' => '序列号或实物管理物料不能在到货单过账后补入库，请走库存质量处理。']);
            }

            $posted = DB::table('erp_inventory_transaction_items as movement')
                ->join('erp_inventory_transactions as posting', 'posting.id', '=', 'movement.transaction_id')
                ->where('movement.source_type', 'purchase_receipt')->where('movement.source_id', $receipt->id)
                ->whereIn('posting.transaction_type', ['purchase_receipt_posting', 'purchase_receipt_quality_release'])->where('posting.posting_status', 'posted')
                ->where('movement.source_item_id', $line->id)
                ->selectRaw('COALESCE(SUM(movement.change_qty), 0) as qty, COALESCE(SUM(movement.cost_amount), 0) as cost, COALESCE(SUM(movement.freight_amount_snapshot), 0) as freight')
                ->selectRaw('COALESCE(SUM(movement.other_purchase_cost_amount_snapshot), 0) as other_cost')
                ->first();
            $delta = bcsub(number_format($this->qualifiedBaseQuantity($line), 8, '.', ''), (string) $posted->qty, 8);
            if (bccomp($delta, '0', 8) <= 0) return null;
            $cost = bcsub((string) $line->inventory_cost_amount, (string) $posted->cost, 4);
            if (bccomp($cost, '0', 4) < 0) $cost = '0.0000';
            app(PurchaseFinancialFactService::class)->assertUnitPrice(bcdiv($cost, $delta, 8));
            $originalQty = (string) ($line->original_received_base_qty ?: $line->actual_base_qty ?: $line->standard_base_qty ?: $line->receipt_qty);
            $charges = app(PurchaseFinancialFactService::class)->landedCharges($receipt)[$line->id];
            $qualifiedQty = number_format($this->qualifiedBaseQuantity($line), 8, '.', '');
            $freight = bcsub(CuttingDecimal::share($charges['freight'], $originalQty, $qualifiedQty), (string) $posted->freight, 4);
            $other = bcsub(CuttingDecimal::share($charges['other'], $originalQty, $qualifiedQty), (string) $posted->other_cost, 4);

            $allocation = $line->allocations->sortBy('id')->first();
            if (!$allocation) {
                throw ValidationException::withMessages(['receipt' => '该到货明细没有入库库位分配，无法补入库，请联系仓库补充分配。']);
            }
            $allocation->update(['base_qty' => bcadd((string) $allocation->base_qty, $delta, 8)]);

            $transaction = $this->kernel->begin([
                
                // 一张到货单只允许一笔正式过账流水（来源唯一索引），补入库挂在不合格品处理单上，每张处理单一笔；
                // 明细行仍记到货单来源，便于按到货明细汇总已入库数量。
                'transaction_type' => 'purchase_receipt_quality_release',
                'source_type' => $handling ? 'purchase_defect_handling' : 'purchase_receipt',
                'source_id' => $handling ? $handling->id : $receipt->id,
                'source_no' => $handling ? $handling->handling_no : $receipt->receipt_no,
                'posting_status' => 'posted',
                'warehouse_id' => $allocation->warehouse_id,
                'location_id' => $allocation->location_id,
                'transaction_date' => now()->toDateString(),
                'posted_by' => $operatorId,
                'posted_at' => now(),
                'created_by' => $operatorId,
                'remark' => '不合格品让步接收/返修合格补入库（到货单 '.$receipt->receipt_no.'）',
            ]);
            $this->kernel->apply($transaction, [
                'item_id' => $line->item_id,
                'warehouse_id' => $allocation->warehouse_id,
                'location_id' => $allocation->location_id,
                'batch_no' => $line->batch_no,
                'unit_id' => $line->base_unit_id ?: $line->item?->unit_id,
                'change_qty' => (float) $delta,
                'unit_cost' => bcdiv($cost, $delta, 8),
                'cost_amount' => $cost,
                ...PurchaseFinancialFactService::costBreakdown($cost, $freight, $other),
                'cost_source_type' => 'purchase_receipt_frozen_fact',
                'source_type' => 'purchase_receipt',
                'source_id' => $receipt->id,
                'source_item_id' => $line->id,
                'physical_operation' => null,
                'physical_entry_count' => 0,
                'remark' => '不合格品让步接收/返修合格补入库',
            ] + (($pipeLotId = $this->pipeLotId($line)) ? ['material_lot_id' => $pipeLotId] : []));
            InventoryPostingLog::create([
                'source_type' => $transaction->source_type,
                'source_id' => $transaction->source_id,
                'source_no' => $transaction->source_no,
                'transaction_type' => 'purchase_receipt_quality_release',
                'transaction_id' => $transaction->id,
                'posting_status' => 'posted',
                'message' => '不合格品转合格补入库成功',
                'posted_at' => now(),
            ]);

            app(PurchaseReceiptSalesReservationService::class)->reservePostedReceipt($receipt, $transaction, $operatorId);
            return $transaction->fresh(['items.item', 'items.warehouse', 'items.location']);
        }, 5);
    }

    public function postPurchaseReturn(int $returnId, ?int $operatorId = null): InventoryTransaction
    {
        return DB::transaction(function () use ($returnId, $operatorId): InventoryTransaction {
            $purchaseReturn = PurchaseReturn::query()
                ->with(['items.item', 'items.sourceInventoryQualityEvent', 'items.serialLinks', 'items.physicalLinks'])
                ->lockForUpdate()
                ->findOrFail($returnId);

            if ($purchaseReturn->return_scope !== 'posted_inventory') {
                throw ValidationException::withMessages(['return_scope' => '未入库拒收不产生采购退货库存出库流水。']);
            }
            if ($purchaseReturn->return_status !== 'pending_outbound'
                || $purchaseReturn->audit_status !== 'approved'
                || $purchaseReturn->stock_post_status !== 'pending') {
                throw ValidationException::withMessages(['return_status' => '只有已审核且待仓库出库的采购退货单可以过账。']);
            }
            if (InventoryTransaction::query()
                ->where('source_type', 'purchase_return')
                ->where('source_id', $purchaseReturn->id)
                ->where('transaction_type', 'purchase_return_outbound')
                ->exists()) {
                throw ValidationException::withMessages(['return_status' => '该采购退货单已经出库，不能重复过账。']);
            }

            $lockedReturnSerials = [];
            foreach ($purchaseReturn->items as $line) {
                if (!$line->warehouse_id || !$line->location_id || !$line->batch_no) {
                    throw ValidationException::withMessages(['items' => '采购退货出库明细必须包含物料、仓库、库位和原采购批次。']);
                }
                $quantity = (float) $line->approved_base_qty;
                if ($quantity <= 0) {
                    throw ValidationException::withMessages(['items' => '采购退货审核数量必须大于 0。']);
                }
                $balance = InventoryBalance::query()
                    ->where('item_id', $line->item_id)
                    ->where('warehouse_id', $line->warehouse_id)
                    ->where('location_id', $line->location_id)
                    ->where('batch_no', $line->batch_no)
                    ->lockForUpdate()
                    ->first();
                $this->physicalMaterials->assertPurchaseReturnReady($line, (string) $quantity);
                $qualityEvent = $line->sourceInventoryQualityEvent;
                if (!$qualityEvent) {
                    $mode = $line->item?->serialTrackingMode() ?? 'none';
                    $serialIds = $line->serialLinks->pluck('inventory_serial_id')->map(fn ($id) => (int) $id)->all();
                    if ($mode === 'required' && (count($serialIds) !== (int) round($quantity) || abs($quantity - round($quantity)) > 0.00000001)) {
                        throw ValidationException::withMessages(['serial_ids' => "物料 {$line->item?->item_code} 退货 {$quantity} 件，必须逐件选择相同数量的设备编号。"]);
                    }
                    if ($mode === 'none' && count($serialIds) > 0) {
                        throw ValidationException::withMessages(['serial_ids' => "物料 {$line->item?->item_code} 未启用单件编号，不允许携带设备编号。"]);
                    }
                    if (count($serialIds) > 0) {
                        $serials = InventorySerial::query()
                            ->whereIn('id', $serialIds)
                            ->where('item_id', $line->item_id)
                            ->where('warehouse_id', $line->warehouse_id)
                            ->where('location_id', $line->location_id)
                            ->where('batch_no', $line->batch_no)
                            ->where('serial_status', 'available')
                            ->lockForUpdate()
                            ->get();
                        if ($serials->count() !== count($serialIds)) {
                            throw ValidationException::withMessages(['serial_ids' => '采购退货所选设备编号已不在当前批次可用库存中，请重新核对。']);
                        }
                        $lockedReturnSerials[$line->id] = $serials;
                    }
                }
                if ($qualityEvent) {
                    $held = $balance ? (float) $balance->quantity_pending : 0;
                    if (!$balance
                        || $qualityEvent->event_status !== 'pending_supplier_return'
                        || (float) $balance->quantity_on_hand + 0.00000001 < $quantity
                        || $held + 0.00000001 < $quantity) {
                        throw ValidationException::withMessages([
                            'stock' => '库存质量退货所冻结的原批次实物不足，不能执行退供应商出库。',
                        ]);
                    }
                } elseif ($line->item?->materialManagementMode() === 'physical') {
                    if (!$balance || $line->physicalLinks->isEmpty()
                        || (float) $balance->quantity_on_hand + 0.00000001 < $quantity) {
                        throw ValidationException::withMessages(['stock' => '采购退货所选具体实物与当前原采购批次库存不一致。']);
                    }
                } elseif (!$balance || $this->availability->availableForOutbound($balance) < $quantity) {
                    $available = $balance ? $this->availability->availableForOutbound($balance) : 0;
                    throw ValidationException::withMessages(['stock' => "原采购批次可用库存不足，当前可用 {$available}，不能退货 {$quantity}。"]);
                }
            }

            $first = $purchaseReturn->items->first();
            $receipt = PurchaseReceipt::query()->findOrFail($purchaseReturn->source_receipt_id);
            $transaction = $this->kernel->begin([
                
                'transaction_type' => 'purchase_return_outbound',
                'source_type' => 'purchase_return',
                'source_id' => $purchaseReturn->id,
                'source_no' => $purchaseReturn->return_no,
                'posting_status' => 'posted',
                'warehouse_id' => $first?->warehouse_id,
                'location_id' => $first?->location_id,
                'transaction_date' => now()->toDateString(),
                'posted_by' => $operatorId,
                'posted_at' => now(),
                'created_by' => $operatorId,
                'remark' => '采购退货出库',
            ]);

            foreach ($purchaseReturn->items as $line) {
                $quantity = (float) $line->approved_base_qty;
                $balance = InventoryBalance::query()
                    ->where('item_id', $line->item_id)
                    ->where('warehouse_id', $line->warehouse_id)
                    ->where('location_id', $line->location_id)
                    ->where('batch_no', $line->batch_no)
                    ->lockForUpdate()
                    ->firstOrFail();
                $unitCost = (float) ($balance->average_unit_cost ?: $line->unit_cost_snapshot);
                if ($line->item?->materialManagementMode() === 'physical') {
                    // 多行可能共用一条库存余额，每行过账前按最新余量复核，避免扣走锁定、待定或不良库存。
                    if ($this->physicalMaterials->purchaseReturnBalanceLimit($balance) + 0.00000001 < $quantity) {
                        throw ValidationException::withMessages(['stock' => '采购退货实物所在批次的可用库存不足。']);
                    }
                    $lineCost = '0';
                    foreach ($line->physicalLinks as $link) {
                        $physical = $this->physicalMaterials->assertWarehousePhysical(
                            (int) $link->physical_material_id,
                            (int) $line->item_id,
                            (int) $balance->id,
                        );
                        $physicalQuantity = $this->physicalMaterials->inventoryQuantity($line->item, $physical);
                        $transactionItem = $this->kernel->apply($transaction, [
                            'item_id' => $line->item_id,
                            'warehouse_id' => $line->warehouse_id,
                            'location_id' => $line->location_id,
                            'batch_no' => $line->batch_no,
                            'unit_id' => $line->base_unit_id ?: $line->item?->unit_id,
                            'change_qty' => bcsub('0', $physicalQuantity, 8),
                            'unit_cost' => bcdiv((string) $physical->total_cost, $physicalQuantity, 8),
                            'cost_amount' => bcsub('0', (string) $physical->total_cost, 4),
                            'purchase_amount_snapshot' => null,
                            'cost_source_type' => 'purchase_return_physical_fact',
                            'source_type' => 'purchase_return',
                            'source_id' => $purchaseReturn->id,
                            'source_item_id' => $line->id,
                            'physical_operation' => 'purchase_return',
                            'physical_link_id' => $link->id,
                            'physical_material_id' => $physical->id,
                            'remark' => '采购退货逐张实物出库',
                        ]);
                        $this->physicalMaterials->completePurchaseReturn($link, $line, $transactionItem, (int) ($operatorId ?? 0));
                        $lineCost = bcadd($lineCost, (string) $physical->total_cost, 4);
                    }
                } else {
                    $returnCost = CuttingDecimal::share((string) $balance->inventory_value, (string) $balance->quantity_on_hand, number_format($quantity, 8, '.', ''));
                    app(PurchaseFinancialFactService::class)->assertUnitPrice(bcdiv($returnCost, number_format($quantity, 8, '.', ''), 8));
                    $transactionItem = $this->kernel->apply($transaction, [
                        'item_id' => $line->item_id,
                        'warehouse_id' => $line->warehouse_id,
                        'location_id' => $line->location_id,
                        'batch_no' => $line->batch_no,
                        'unit_id' => $line->base_unit_id ?: $line->item?->unit_id,
                        'change_qty' => -$quantity,
                        'unit_cost' => $unitCost,
                        'cost_amount' => bcsub('0', $returnCost, 4),
                        'purchase_amount_snapshot' => bcsub('0', app(PurchaseCurrencyService::class)->toBase($receipt, (string) $line->settlement_amount), 4),
                        'cost_source_type' => 'purchase_return_frozen_fact',
                        'source_type' => 'purchase_return',
                        'source_id' => $purchaseReturn->id,
                        'source_item_id' => $line->id,
                        'outbound_serial_ids' => $line->sourceInventoryQualityEvent?->inventory_serial_id
                            ? [(int) $line->sourceInventoryQualityEvent->inventory_serial_id]
                            : ($lockedReturnSerials[$line->id] ?? collect())->pluck('id')->map(fn ($id) => (int) $id)->all(),
                        'remark' => '采购退货出库',
                    ]);
                    $lineCost = ltrim((string) $transactionItem->cost_amount, '-');
                }
                // 实物和设备编号可同时启用。实物独立核算成本，已锁定的设备编号仍随明细同步退回。
                foreach ($lockedReturnSerials[$line->id] ?? [] as $serial) {
                    $serial->update(['serial_status' => 'returned', 'outbound_at' => now()]);
                    InventorySerialEvent::create([
                        'inventory_serial_id' => $serial->id,
                        'event_type' => 'purchase_return_outbound',
                        'document_type' => 'purchase_return',
                        'document_id' => $purchaseReturn->id,
                        'document_no' => $purchaseReturn->return_no,
                        'from_status' => 'available',
                        'to_status' => 'returned',
                        'warehouse_id' => $serial->warehouse_id,
                        'location_id' => $serial->location_id,
                        'batch_no' => $serial->batch_no,
                        'operator_id' => $operatorId,
                        'event_payload' => ['purchase_return_item_id' => $line->id],
                        'occurred_at' => now(),
                    ]);
                }
                $line->update([
                    'posted_base_qty' => $quantity,
                    'inventory_cost_amount' => $lineCost,
                    'finance_fact_status' => 'frozen',
                ]);
            }

            $purchaseReturn->update([
                'return_status' => 'completed',
                'stock_post_status' => 'posted',
                'posted_by' => $operatorId,
                'posted_at' => now(),
                'cost_amount' => round((float) $purchaseReturn->items()->sum('inventory_cost_amount'), 4),
                'finance_fact_status' => 'frozen',
            ]);
            InventoryPostingLog::create([
                'source_type' => 'purchase_return',
                'source_id' => $purchaseReturn->id,
                'source_no' => $purchaseReturn->return_no,
                'transaction_type' => 'purchase_return_outbound',
                'transaction_id' => $transaction->id,
                'posting_status' => 'posted',
                'message' => '采购退货库存出库成功',
                'posted_by' => $operatorId,
                'posted_at' => now(),
            ]);

            return $transaction->fresh(['items.item', 'items.warehouse', 'items.location']);
        }, 5);
    }

    private function qualifiedBaseQuantity($line): float
    {
        if (!(bool) ($line->is_stock_item_snapshot ?? true)) return 0.0;
        if ($line->final_stockable_base_qty !== null) {
            return max(0, (float) $line->final_stockable_base_qty);
        }
        if ($line->qualified_base_qty !== null && (float) $line->qualified_base_qty >= 0) {
            return (float) $line->qualified_base_qty;
        }
        $receiptQty = (float) $line->receipt_qty;
        $qualifiedQty = (float) $line->qualified_qty;
        if ($receiptQty <= 0 || $qualifiedQty <= 0) return 0.0;
        $baseTotal = $line->actual_base_qty !== null ? (float) $line->actual_base_qty : (float) $line->standard_base_qty;
        return round($baseTotal * $qualifiedQty / $receiptQty, 8);
    }

    private function registerReceiptSerials(PurchaseReceipt $receipt, object $line, PurchaseReceiptItemAllocation $allocation, InventoryTransactionItem $fact): void
    {
        $balance = InventoryBalance::query()
            ->where('item_id', $line->item_id)
            ->where('warehouse_id', $allocation->warehouse_id)
            ->where('location_id', $allocation->location_id)
            ->where('batch_no', $line->batch_no)
            ->firstOrFail();
        $this->serials->attachPostedReceiptAllocation($receipt, $line, $allocation, $balance);
        $serials = InventorySerial::query()->where('source_receipt_item_id', $line->id)->whereIn('serial_no', $allocation->serial_nos ?: [])
            ->orderBy('id')->lockForUpdate()->get();
        $amount = (string) $fact->cost_amount; $quantity = (string) $fact->change_qty;
        foreach ($serials as $serial) {
            $cost = CuttingDecimal::share($amount, $quantity, '1');
            $event = InventorySerialEvent::query()->where('inventory_serial_id', $serial->id)->where('event_type', 'inventory_posted')
                ->where('document_type', 'purchase_receipt')->where('document_id', $receipt->id)
                ->where('warehouse_id', $allocation->warehouse_id)->where('location_id', $allocation->location_id)->where('batch_no', $line->batch_no)
                ->latest('id')->lockForUpdate()->first();
            if (! $event) throw ValidationException::withMessages(['serials' => '采购编号缺少本次正式入库事件，不能初始化逐件成本。']);
            $event->update(['event_payload' => array_replace($event->event_payload ?? [],
                ['actual_material_cost' => $cost, 'inventory_transaction_item_id' => (int) $fact->id])]);
            $amount = bcsub($amount, $cost, 4); $quantity = bcsub($quantity, '1', 8);
        }
    }
}
