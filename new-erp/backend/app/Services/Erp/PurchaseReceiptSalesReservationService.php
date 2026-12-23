<?php

namespace App\Services\Erp;

use App\Models\Erp\{InventoryBalance, InventorySerial, InventoryTransaction, PurchaseReceipt, PurchaseReceiptItem, PurchaseRequestItem, PurchaseRequestSalesLink, SalesOrder, SalesOrderFulfillment, SalesOrderLine, SalesOrderPurchaseLink};
use Illuminate\Support\Facades\DB;

/** 采购正式入库的增量预算：先匹配显式归属，再用剩余同物料数量回补已确认采购尾差。 */
class PurchaseReceiptSalesReservationService
{
    public function __construct(private readonly SalesOrderInventoryLockService $locks) {}

    public function reservePostedReceipt(PurchaseReceipt $receipt, InventoryTransaction $transaction, ?int $actorId): void
    {
        // 入库与预留保持强事务；自动加入发货的预期业务冲突只回滚下面的保存点。
        if (DB::transactionLevel() < 1) throw new \LogicException('采购入库自动占用必须与库存过账在同一事务内执行。');
        $scopes = [];
        // 上游申请归档后，已经下单的定制到货仍有归属，不能退化成公共到货。
        $withArchived = fn ($query) => $query->withTrashed();
        $lines = $receipt->items()->with([
            'orderItem.request' => $withArchived, 'orderItem.requestItem.request' => $withArchived,
            'orderItem.planItem.request' => $withArchived, 'orderItem.planItem.requestItem.request' => $withArchived,
        ])->orderBy('id')->get()->keyBy('id');
        foreach ($transaction->items()->where('source_type', 'purchase_receipt')->where('source_id', $receipt->id)
            ->where('change_qty', '>', 0)->orderBy('id')->get() as $movement) {
            $line = $lines->get($movement->source_item_id);
            if (!$line || (int) $line->item_id !== (int) $movement->item_id) continue;
            $balance = InventoryBalance::query()->where('item_id', $movement->item_id)->where('warehouse_id', $movement->warehouse_id)
                ->where('location_id', $movement->location_id)->where('batch_no', $movement->batch_no)->where('unit_id', $movement->unit_id)->lockForUpdate()->first();
            if (!$balance) continue;
            $scopes[$line->id] ??= ['item_id' => (int) $movement->item_id, 'unit_id' => (int) $movement->unit_id,
                'limits' => [], 'targets' => $this->priorityTargets($line)];
            $scopes[$line->id]['limits'][$balance->id] = bcadd($scopes[$line->id]['limits'][$balance->id] ?? '0', (string) $movement->change_qty, 8);
        }
        if (!$scopes) return;
        $actor = $actorId ? DB::table('erp_legacy_admin_users')->where('legacy_id', $actorId)->first() : null;
        $operator = (string) (($actor->nickname ?? null) ?: ($actor->username ?? '系统'));
        $candidates = SalesOrderFulfillment::query()->select('erp_sales_order_fulfillments.*')
            ->join('erp_sales_orders as arrival_order', 'arrival_order.id', '=', 'erp_sales_order_fulfillments.sales_order_id')
            ->where(function ($query) use ($scopes): void {
                foreach ($scopes as $scope) $query->orWhere(fn ($pair) => $pair->where('erp_sales_order_fulfillments.item_id', $scope['item_id'])
                    ->where('erp_sales_order_fulfillments.base_unit_id', $scope['unit_id']));
            })
            ->where('erp_sales_order_fulfillments.fulfillment_type', 'purchase')->where('erp_sales_order_fulfillments.demand_status', 'confirmed')
            ->where('erp_sales_order_fulfillments.reservation_status', 'awaiting_purchase')
            ->where('arrival_order.order_status', 'confirmed')->whereNull('arrival_order.cancelled_at')->whereNull('arrival_order.short_closed_at')
            ->orderByRaw('COALESCE(arrival_order.priority, 3) ASC')->orderBy('arrival_order.created_at')->orderBy('arrival_order.id')
            ->orderBy('erp_sales_order_fulfillments.sales_order_line_id')->orderBy('erp_sales_order_fulfillments.id')
            // 到货确认可能已建立 RR 读快照；当前读必须看见等待期间刚提交的采购尾差，不能错过唯一一批到货。
            ->lockForUpdate()->get();
        if ($candidates->isEmpty()) return;
        $candidates->loadMissing(['line' => fn ($query) => $query->lockForUpdate()]);
        $customScopes = $this->customizedScopes($scopes);
        $changedOrders = [];
        $serialLinesByOrder = [];
        $claimedSerialIds = [];
        $plannedAnonymousByBalance = [];
        // 必须先完成全单显式归属，才能兜底，避免前一到货行抢走后一行的销售专用份额。
        foreach ([true, false] as $explicit) {
            foreach ($candidates as $candidate) {
                if (!$candidate->line) continue;
                $isCustomized = $candidate->line->isCustomized();
                if (!$explicit && $isCustomized) continue;
                $limits = []; $protectedLimits = []; $scopeIds = []; $supplementScopeIds = [];
                foreach ($scopes as $lineId => $scope) {
                    if ($scope['item_id'] !== (int) $candidate->item_id || $scope['unit_id'] !== (int) $candidate->base_unit_id) continue;
                    // 只有普通商品能借本到货单无归属的余量凑足一个销售单位。
                    $unassignedSupplement = $explicit && !$isCustomized && !$scope['targets'];
                    foreach ($scope['limits'] as $balanceId => $qty) $protectedLimits[$balanceId] = bcadd($protectedLimits[$balanceId] ?? '0', $unassignedSupplement ? '0' : $qty, 8);
                    // 必须先保护再跳过，否则同批标准品可把定制余量当作旧库存补差。
                    if (!$explicit && isset($customScopes[$lineId])) continue;
                    if ($unassignedSupplement) $supplementScopeIds[] = $lineId;
                    if ($explicit && !collect($scope['targets'])->contains(fn ($target) => $target['order_id'] === (int) $candidate->sales_order_id
                        && (!$target['line_id'] || $target['line_id'] === (int) $candidate->sales_order_line_id))) continue;
                    foreach ($scope['limits'] as $balanceId => $qty) $limits[$balanceId] = bcadd($limits[$balanceId] ?? '0', $qty, 8);
                    $scopeIds[] = $lineId;
                }
                if (!$limits || !array_filter($limits, fn ($qty) => bccomp($qty, '0', 8) > 0)) continue;
                // 同物料多个明细/库位先汇总，再由权威锁库算法按销售单位精度截取完整可履约数量。
                $chargeScopeIds = array_merge($scopeIds, $supplementScopeIds);
                $reservations = $this->locks->lockPurchaseTail((int) $candidate->id, $limits, $protectedLimits, $transaction, $chargeScopeIds, $actorId, $operator);
                foreach ($reservations as $reservation) {
                    $remaining = (string) $reservation->reserved_qty;
                    // 旧余额补足销售单位的部分不属于本次到货预算，只扣除本候选实际使用的到货份额。
                    foreach ($chargeScopeIds as $scopeId) {
                        $balanceId = (int) $reservation->inventory_balance_id;
                        $available = $scopes[$scopeId]['limits'][$balanceId] ?? '0';
                        $take = bccomp($available, $remaining, 8) < 0 ? $available : $remaining;
                        $scopes[$scopeId]['limits'][$balanceId] = bcsub($available, $take, 8);
                        $remaining = bcsub($remaining, $take, 8);
                        if (bccomp($remaining, '0', 8) <= 0) break;
                    }
                    $changedOrders[(int) $reservation->source_order_id] = true;
                    // 2026-12-01 重设计：采购到货序列号设备同样按本次入库 SN 自动加入订单发货单（直接待移待发区）。
                    // 同一库存余额可包含多张到货明细的设备。定制只取本次归属的 SN，标准品补差也要排除受保护的定制 SN。
                    $trackingMode = $reservation->item?->serialTrackingMode() ?? 'none';
                    $needSerialCount = (int) round((float) $reservation->reserved_qty);
                    if ($trackingMode !== 'none' && (float) $reservation->reserved_qty > 0) {
                        $pickedSerials = [];
                        if ($needSerialCount > 0 && abs((float) $reservation->reserved_qty - $needSerialCount) <= 0.00000001) {
                            $scopeList = implode(',', array_map('intval', $chargeScopeIds ?: [0]));
                            $excludedSources = array_diff(array_keys($customScopes), $chargeScopeIds);
                            $pickedSerials = InventorySerial::query()
                                ->where('inventory_balance_id', $reservation->inventory_balance_id)
                                ->where('item_id', $reservation->item_id)
                                ->where('serial_status', 'available')
                                ->when($isCustomized, fn ($q) => $q->whereIn('source_receipt_item_id', $chargeScopeIds))
                                ->when(!$isCustomized && $excludedSources, fn ($q) => $q->where(fn ($source) =>
                                    $source->whereNull('source_receipt_item_id')->orWhereNotIn('source_receipt_item_id', $excludedSources)))
                                ->when($claimedSerialIds !== [], fn ($q) => $q->whereNotIn('id', $claimedSerialIds))
                                ->orderByRaw("CASE WHEN source_receipt_item_id IN ({$scopeList}) THEN 0 ELSE 1 END ASC")
                                ->orderBy('id')->limit($needSerialCount)->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
                        }
                        if ($trackingMode === 'required' && count($pickedSerials) === $needSerialCount && $needSerialCount > 0) {
                            $claimedSerialIds = array_merge($claimedSerialIds, $pickedSerials);
                            $serialLinesByOrder[(int) $reservation->source_order_id][] = [
                                'sales_order_fulfillment_id' => (int) $reservation->sales_order_fulfillment_id,
                                'inventory_reservation_id' => (int) $reservation->id,
                                'base_qty' => (float) $reservation->reserved_qty,
                                'inventory_serial_ids' => $pickedSerials,
                                'remark' => '采购入库自动加入待发（'.$receipt->receipt_no.'）',
                            ];
                        } elseif ($trackingMode === 'optional') {
                            $sourceBalance = InventoryBalance::query()->whereKey($reservation->inventory_balance_id)->lockForUpdate()->first();
                            $identified = $sourceBalance ? InventorySerial::query()->where('inventory_balance_id', $sourceBalance->id)
                                ->whereNotIn('serial_status', ['shipped', 'returned', 'production_consumed', 'packing_consumed', 'adjusted_out', 'sales_return_scrapped', 'sales_return_rejected'])
                                ->count() : 0;
                            $anonymousAllocated = $sourceBalance ? \App\Models\Erp\SalesShipmentLine::query()
                                ->whereHas('reservation', fn ($q) => $q->where('inventory_balance_id', $sourceBalance->id)->where('reservation_status', 'converted_to_shipment'))
                                ->current()->get()->sum(fn ($allocated) => max(0, (float) $allocated->base_qty - count($allocated->serial_snapshot['inventory_serial_ids'] ?? []))) : 0;
                            $anonymousCap = $sourceBalance ? max(0.0, (float) $sourceBalance->quantity_on_hand - $identified - $anonymousAllocated
                                - ($plannedAnonymousByBalance[$sourceBalance->id] ?? 0)) : 0.0;
                            $autoBaseQty = round(min((float) $reservation->reserved_qty, count($pickedSerials) + $anonymousCap), 8);
                            if ($autoBaseQty > 0.00000001) {
                                $usedSn = array_slice($pickedSerials, 0, (int) floor($autoBaseQty + 0.00000001));
                                $plannedAnonymousByBalance[$sourceBalance->id] = ($plannedAnonymousByBalance[$sourceBalance->id] ?? 0) + $autoBaseQty - count($usedSn);
                                $claimedSerialIds = array_merge($claimedSerialIds, $usedSn);
                                $serialLinesByOrder[(int) $reservation->source_order_id][] = [
                                    'sales_order_fulfillment_id' => (int) $reservation->sales_order_fulfillment_id,
                                    'inventory_reservation_id' => (int) $reservation->id,
                                    'base_qty' => $autoBaseQty,
                                    'inventory_serial_ids' => $usedSn,
                                    'remark' => '采购入库自动加入待发（'.$receipt->receipt_no.'）',
                                ];
                            }
                        }
                    }
                }
            }
        }
        $shipments = app(SalesShipmentApplicationService::class);
        foreach (array_keys($changedOrders) as $orderId) {
            // 嵌套事务（Savepoint）隔离：采购过账与销售库存占用绝不因下游发货单状态/换算偶发异常而整笔回滚；失败时保留预留并记日志供人工补救。
            try {
                DB::transaction(function () use ($shipments, $orderId, $serialLinesByOrder, $operator, $receipt): void {
                    if (! empty($serialLinesByOrder[$orderId])) {
                        $shipments->attachAutoLines($orderId, $serialLinesByOrder[$orderId], $operator, '采购入库自动加入待发（'.$receipt->receipt_no.'）');
                    }
                    $shipments->issueForOrderWithReservedItems(SalesOrder::findOrFail($orderId), $operator);
                }, 1);
            } catch (\Illuminate\Validation\ValidationException|\DomainException|\App\Exceptions\Erp\WorkOrderDomainException $e) {
                \Illuminate\Support\Facades\Log::warning('采购入库过账自动加入发货单降级跳过，保留订单预留供拣配/补救加入', [
                    'purchase_receipt_id' => (int) $receipt->id,
                    'sales_order_id' => (int) $orderId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /** 即使订单已取消、行被替换或尾差已清零，显式定制到货仍须保留，不能只看当前待采购的候选。 */
    private function customizedScopes(array $scopes): array
    {
        $targets = collect($scopes)->pluck('targets')->collapse();
        if ($targets->isEmpty()) return [];

        $lines = SalesOrderLine::query()->whereIn('sales_order_id', $targets->pluck('order_id')->unique())
            ->where(fn ($q) => $q->whereIn('item_id', array_unique(array_column($scopes, 'item_id')))
                ->orWhereIn('id', $targets->pluck('line_id')->filter()->unique()))
            ->lockForUpdate()->get(['id', 'sales_order_id', 'item_id', 'is_customized', 'is_special_customized']);
        $customLines = $customItems = $protected = [];
        foreach ($lines as $line) {
            if (!$line->isCustomized()) continue;
            $customLines[$line->id] = true;
            $customItems[$line->sales_order_id][$line->item_id] = true;
        }
        foreach ($scopes as $id => $scope) {
            foreach ($scope['targets'] as $target) {
                if (isset($customLines[$target['line_id']]) || isset($customItems[$target['order_id']][$scope['item_id']])) {
                    $protected[$id] = true;
                    break;
                }
            }
        }
        return $protected;
    }

    private function priorityTargets(PurchaseReceiptItem $line): array
    {
        $targets = [];
        $source = $line->orderItem;
        if (!$source || (int) $source->item_id !== (int) $line->item_id) return [];
        foreach (SalesOrderPurchaseLink::where('purchase_order_item_id', $source->id)->where('status', 'active')->orderBy('id')->lockForUpdate()->get() as $link) {
            $targets[] = ['order_id' => (int) $link->sales_order_id, 'line_id' => null];
        }
        $requestItem = $source->requestItem ?: $source->planItem?->requestItem;
        $request = $requestItem?->request ?: ($source->request ?: $source->planItem?->request);
        if (!$request) return $targets;
        if ($request->source_type === 'sales' && ctype_digit((string) $request->source_id) && (int) $request->source_id > 0) {
            $targets[] = ['order_id' => (int) $request->source_id, 'line_id' => null];
        }
        if (!$requestItem) {
            $matches = PurchaseRequestItem::where('request_id', $request->id)->where('item_id', $line->item_id)->get();
            if ($matches->count() === 1) $requestItem = $matches->first();
        }
        if ($requestItem && (int) $requestItem->item_id === (int) $line->item_id && app(PurchaseRequestSalesAllocationService::class)->available()) {
            foreach (PurchaseRequestSalesLink::where('purchase_request_item_id', $requestItem->id)->where('status', 'active')->orderBy('id')->lockForUpdate()->get() as $link) {
                $targets[] = ['order_id' => (int) $link->sales_order_id, 'line_id' => (int) $link->sales_order_item_id];
            }
        }
        return $targets;
    }
}
