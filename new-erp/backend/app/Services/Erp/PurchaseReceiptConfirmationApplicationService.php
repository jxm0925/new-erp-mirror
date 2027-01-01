<?php

namespace App\Services\Erp;

use App\Models\Erp\Item;
use App\Models\Erp\PurchaseLog;
use App\Models\Erp\PurchaseOrder;
use App\Models\Erp\PurchaseOrderItem;
use App\Models\Erp\PurchasePriceHistory;
use App\Models\Erp\PurchaseReceipt;
use App\Models\Erp\PurchaseReceiptItem;
use App\Services\Erp\Inventory\PurchaseInventoryPosting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseReceiptConfirmationApplicationService
{
    public function __construct(
        private readonly UnitConversionDomainService $units,
        private readonly PurchaseFinancialFactService $finance,
        private readonly PurchaseCurrencyService $currencies,
        private readonly PurchaseReceiptAllocationService $allocations,
        private readonly InventorySerialApplicationService $serials,
        private readonly PurchaseReceiptSettlementService $settlements,
        private readonly PurchaseSettlementSourceApplicationService $settlementSources,
        private readonly PurchaseExchangeApplicationService $exchanges,
        private readonly SupplierPerformanceService $performance,
        private readonly SupplierCapabilityService $capabilities,
        private readonly PurchaseReceiptPostingEligibilityService $postingEligibility,
        private readonly PurchaseInventoryPosting $posting,
    ) {
    }

    public function confirm(int $receiptId, ?int $operatorId, ?string $operatorName, ?object $actor = null): PurchaseReceipt
    {
        return DB::transaction(function () use ($receiptId, $operatorId, $operatorName, $actor): PurchaseReceipt {
            $orderId = PurchaseReceipt::query()->whereKey($receiptId)->value('order_id');
            $sourceOrder = $orderId ? PurchaseOrder::query()->lockForUpdate()->findOrFail($orderId) : null;
            $receipt = PurchaseReceipt::query()
                ->with(['items.baseUnit', 'items.item', 'order.items'])
                ->lockForUpdate()
                ->findOrFail($receiptId);
            abort_if((int) $receipt->order_id !== (int) $orderId, 422, '到货来源已变化，请刷新后重新确认');
            if ($sourceOrder) $receipt->setRelation('order', $sourceOrder->load('items'));
            if ($receipt->confirm_status !== 'draft') {
                throw ValidationException::withMessages(['receipt' => '只有草稿到货单可以确认。']);
            }
            $pendingDraftScopeLineIds = app(PurchaseReceiptManagementScopeService::class)->prepareDraftConfirmation($receipt);

            $isReplacement = $receipt->settlement_mode === 'replacement_no_charge';
            if (!$isReplacement && !$receipt->order_id && blank($receipt->remark)) {
                throw ValidationException::withMessages(['remark' => '无采购订单的手工到货必须填写原因备注。']);
            }
            if (!$isReplacement && !$receipt->order_id && $receipt->items->contains(
                fn (PurchaseReceiptItem $line) => bccomp((string) $line->receipt_cost, '0', 4) <= 0
            )) {
                throw ValidationException::withMessages(['items' => '无采购订单的到货必须填写正数成交金额。']);
            }
            if (!$isReplacement && $receipt->order) $this->assertOrderCanReceive($receipt->order);
            // 历史替换草稿可能误带原单外币，冻结明细与过账前统一回到原本位币。
            $receipt->update($isReplacement
                ? PurchaseCurrencyService::replacementFields($receipt->base_currency)
                : $this->currencies->receiptFields(
                    $sourceOrder, $receipt->currency_snapshot, $receipt->receipt_date?->toDateString() ?: now()->toDateString()
                ));

            $hasStockItems = false;
            $physicalTotal = 0.0;
            $contractTotal = 0.0;
            $replacementTotal = 0.0;

            foreach ($receipt->items as $line) {
                $this->confirmLine($receipt, $line, $isReplacement, $operatorId, $pendingDraftScopeLineIds);
                $line->refresh();
                $hasStockItems = $hasStockItems || (bool) $line->is_stock_item_snapshot;
                $physicalTotal += (float) $line->physical_received_base_qty;
                $contractTotal += (float) $line->contract_fulfilled_base_qty;
                $replacementTotal += (float) $line->replacement_received_base_qty;
            }

            $receipt->refresh()->load(['items.item', 'items.allocations', 'order']);
            $this->allocations->ensureForConfirmation($receipt, $pendingDraftScopeLineIds);
            $this->serials->registerAcceptedReceipt($receipt);
            app(PurchaseReceiptManagementScopeService::class)->completeDraftScopeSnapshots($receipt, $pendingDraftScopeLineIds);

            $requiresPosting = $receipt->items->contains(
                fn (PurchaseReceiptItem $line) => $line->is_stock_item_snapshot && (float) $line->final_stockable_base_qty > 0
            );
            $receipt->update([
                'receipt_status' => 'confirmed',
                'confirm_status' => 'confirmed',
                'has_stock_items' => $hasStockItems,
                'stock_post_status' => $hasStockItems ? 'pending' : 'not_required',
                'fulfillment_status' => ! $hasStockItems
                    ? 'fulfilled'
                    : ($requiresPosting ? 'pending_inventory_posting' : 'pending_quality'),
                'physical_received_base_qty' => round($physicalTotal, 8),
                'contract_fulfilled_base_qty' => round($contractTotal, 8),
                'replacement_received_base_qty' => round($replacementTotal, 8),
                'tax_mode_snapshot' => $receipt->order?->tax_mode ?: $receipt->tax_mode_snapshot ?: 'tax_included',
                'finance_fact_status' => 'frozen',
            ]);

            $receipt = $this->settlements->refresh($receipt);
            $auth = app(AuthContextService::class);
            $autoPosted = false;
            // 自动入库只处理库存行全部合格且拥有过账权限的到货；部分合格等情形仍走原人工过账入口。
            if ($requiresPosting && $receipt->stock_post_status === 'pending'
                && $actor && (int) ($actor->legacy_id ?? 0) > 0
                && ($auth->isSuperAdmin($actor) || in_array('inventory.post.execute', $auth->permissionCodes($actor), true))
                && !$receipt->items->contains(fn (PurchaseReceiptItem $line) => $line->is_stock_item_snapshot
                    && ((float) $line->unqualified_base_qty > 0 || $line->settlement_status === 'quality_hold'))
                && $this->postingEligibility->evaluate($receipt)['can_post']) {
                // 与确认共用外层事务，过账失败必须一起回滚，不能留下“确认成功、库存失败”的半完成状态。
                $this->posting->postPurchaseReceipt($receipt->id, (int) $actor->legacy_id);
                $receipt->refresh();
                $autoPosted = true;
            }
            $this->settlementSources->syncReceipt($receipt->id, $operatorId, $operatorName);
            $this->exchanges->syncReplacementReceiptConfirmed($receipt->fresh(), $operatorName ?: '系统');
            if ($receipt->order_id && !$isReplacement) $this->refreshOrderReceiptStatus((int) $receipt->order_id);
            // 整单确认后再按物料刷新，避免尚为草稿的本单漏统计，同物料多行也只刷新一次。
            foreach ($receipt->items->pluck('item_id')->unique() as $itemId) {
                $this->performance->refresh((int) $receipt->supplier_id, (int) $itemId);
            }
            PurchaseLog::create([
                'target_type' => 'purchase_receipt',
                'target_id' => $receipt->id,
                'action' => 'confirm',
                'content' => $autoPosted
                    ? '确认到货并自动完成库存入库过账'
                    : ($hasStockItems
                        ? '确认到货；库存物料进入待库存过账。'
                        : '确认到货；非库存物料验收后直接履约完成，不进入库存。'),
                'operator' => $operatorName ?: '系统',
            ]);

            return $receipt->fresh(['items.item', 'items.orderItem', 'items.receipt:id,settlement_mode', 'items.allocations', 'order', 'supplier']);
        }, 5);
    }

    private function confirmLine(PurchaseReceipt $receipt, PurchaseReceiptItem $line, bool $isReplacement, ?int $operatorId, array $pendingDraftScopeLineIds): void
    {
        if ((float) $line->receipt_qty <= 0) {
            throw ValidationException::withMessages(['items' => '到货数量必须大于 0。']);
        }
        if (abs(((float) $line->qualified_qty + (float) $line->unqualified_qty) - (float) $line->receipt_qty) > 0.00000001) {
            throw ValidationException::withMessages(['items' => '合格采购数量与不合格采购数量之和必须等于本次到货采购数量。']);
        }
        $orderItem = null;
        if (!$isReplacement && $receipt->order_id) {
            $orderItem = PurchaseOrderItem::query()->lockForUpdate()->find($line->order_item_id);
            if (!$orderItem || (int) $orderItem->order_id !== (int) $receipt->order_id || (int) $orderItem->item_id !== (int) $line->item_id) {
                throw ValidationException::withMessages(['items' => '到货明细必须关联当前采购订单的同一物料明细。']);
            }
            $line->setRelation('orderItem', $orderItem);
        }
        $line->setRelation('receipt', $receipt);

        $base = $this->units->calculateReceiptBaseQuantity(
            $line->receipt_qty,
            $line->conversion_factor_snapshot,
            $line->actual_base_qty === null ? null : (float) $line->actual_base_qty,
            (bool) $line->allow_actual_conversion,
            $line->difference_reason,
            $line->baseUnit,
        );
        $quality = $this->units->calculateReceiptQualityBaseQuantities(
            $line->receipt_qty,
            $line->qualified_qty,
            $line->unqualified_qty,
            $base['actual_base_qty'],
            $line->baseUnit,
        );
        app(PurchaseReceiptManagementScopeService::class)->assertLine($line, $receipt->management_scope, $pendingDraftScopeLineIds);
        $stockManaged = (bool) $line->is_stock_item_snapshot;
        $physicalBase = (float) $base['actual_base_qty'];
        $qualifiedBase = (float) $quality['qualified_base_qty'];

        $line->update([
            ...$base,
            ...$quality,
            ...$this->finance->freezeReceiptLine($receipt, $line, $orderItem),
            'quality_fact_origin' => 'original_inspection',
            'original_received_qty' => $line->receipt_qty,
            'original_qualified_qty' => $line->qualified_qty,
            'original_unqualified_qty' => $line->unqualified_qty,
            'original_received_base_qty' => $physicalBase,
            'original_qualified_base_qty' => $qualifiedBase,
            'original_unqualified_base_qty' => (float) $quality['unqualified_base_qty'],
            'final_stockable_base_qty' => $stockManaged ? $qualifiedBase : 0,
            'physical_received_base_qty' => $physicalBase,
            'contract_fulfilled_base_qty' => $isReplacement ? 0 : $physicalBase,
            'replacement_received_base_qty' => $isReplacement ? $physicalBase : 0,
            'inventory_posting_status' => $stockManaged && $qualifiedBase > 0 ? 'pending' : 'not_required',
        ]);
        if ($stockManaged && $physicalBase > 0) {
            $cost = $isReplacement ? $line->effectiveAmount() : $this->currencies->toBase($receipt, $line->effectiveAmount());
            $this->finance->assertUnitPrice(bcdiv($cost, number_format($physicalBase, 8, '.', ''), 8));
        }

        if (!$stockManaged) {
            $line->allocations()->delete();
            $line->update([
                'warehouse_id' => null,
                'location_id' => null,
                'batch_no' => null,
                'serial_text' => null,
                'serial_entries' => null,
                'serial_number_source' => null,
            ]);
        }

        if ($orderItem) {
            if ((float) $line->receipt_qty > (float) $orderItem->remaining_qty + 0.00000001) {
                throw ValidationException::withMessages(['items' => '到货数量不能超过订单剩余数量。']);
            }
            $received = (float) $orderItem->received_qty + (float) $line->receipt_qty;
            $remaining = max(0, (float) $orderItem->order_qty - $received);
            $orderItem->update([
                'received_qty' => $received,
                'remaining_qty' => $remaining,
                'receipt_cost' => bcadd((string) $orderItem->receipt_cost, (string) $line->receipt_cost, 4),
                'line_status' => $remaining > 0 ? 'partial' : 'received',
            ]);
        }

        if ($isReplacement) return;

        $price = $this->units->calculateBaseUnitPrice($line->unit_price, $line->conversion_factor_snapshot);
        $lastPrice = $this->currencies->toBase($receipt, $price);
        $this->finance->assertUnitPrice($lastPrice);
        PurchasePriceHistory::create([
            'supplier_id' => $receipt->supplier_id,
            'item_id' => $line->item_id,
            'unit_id' => $line->purchase_unit_id,
            'base_unit_id' => $line->base_unit_id,
            'conversion_factor_snapshot' => $line->conversion_factor_snapshot,
            'order_id' => $receipt->order_id,
            'receipt_id' => $receipt->id,
            'price' => $line->unit_price,
            'base_unit_price' => $price,
            'currency' => $receipt->currency_snapshot,
            'tax_mode' => $receipt->order?->tax_mode ?: 'tax_included',
            'tax_rate' => $orderItem?->tax_rate ?: $line->tax_rate,
            'receipt_cost' => $line->receipt_cost,
            'effective_date' => $receipt->receipt_date ?: now()->toDateString(),
            'data_source' => 'manual',
        ]);
        Item::whereKey($line->item_id)->update([
            'last_purchase_price' => $lastPrice,
        ]);
        $this->capabilities->saveItemRelation((int) $receipt->supplier_id, [
            'item_id' => $line->item_id,
            'capability_source' => 'purchase_history',
            'relation_status' => 'active',
            'effective_at' => $receipt->receipt_date ?: now(),
            'change_reason' => '实际采购到货形成历史供货能力',
            'remark' => '来源到货单 '.$receipt->receipt_no,
        ], $operatorId);
    }

    private function assertOrderCanReceive(PurchaseOrder $order): void
    {
        if ($order->audit_status !== 'approved') {
            throw ValidationException::withMessages(['audit_status' => '未审核采购订单不能确认到货。']);
        }
        if (in_array($order->purchase_status, ['closed', 'cancelled'], true) || $order->receipt_status === 'received') {
            throw ValidationException::withMessages(['receipt_status' => '已关闭、已取消或已全部到货的订单不能再次确认正常到货。']);
        }
    }

    private function refreshOrderReceiptStatus(int $orderId): void
    {
        $items = PurchaseOrderItem::query()->where('order_id', $orderId)->get();
        $total = (float) $items->sum('order_qty');
        $received = (float) $items->sum('received_qty');
        $receiptStatus = $received <= 0 ? 'not_received' : ($received + 0.00000001 >= $total ? 'received' : 'partial');
        PurchaseOrder::query()->whereKey($orderId)->update([
            'receipt_status' => $receiptStatus,
            'purchase_status' => $receiptStatus === 'received' ? 'received' : 'partially_received',
        ]);
    }
}
