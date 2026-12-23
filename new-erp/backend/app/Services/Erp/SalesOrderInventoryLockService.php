<?php

namespace App\Services\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderCommand;
use App\Models\Erp\SalesOrderFulfillment;
use App\Models\Erp\SalesOrderLine;
use App\Models\Erp\InventoryReservation;
use App\Models\Erp\InventoryTransaction;
use App\Models\Erp\Unit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class SalesOrderInventoryLockService
{
    public function __construct(
        private readonly InventoryAvailabilityService $availability,
        private readonly InventoryReservationService $reservations,
    ) {}

    public function lock(int $orderId, array $payload, object $user, array $permissions): array
    {
        $this->permission($permissions, 'sales_order.inventory_lock');
        return $this->command($orderId, $payload, $user, function () use ($orderId, $payload, $user): array {
            $order = SalesOrder::query()->with(['lines' => fn ($query) => $query->lockForUpdate(), 'lines.item'])->lockForUpdate()->find($orderId);
            if (! $order) $this->fail('sales_order_not_found', '销售订单不存在。', 404);
            $order->assertCurrentBusiness();
            if ((int) $order->business_version !== (int) $payload['expected_version']) {
                $this->fail('version_conflict', '销售订单版本已变化，请刷新后重试。', 409, [
                    'current_version' => (int) $order->business_version,
                ]);
            }
            if ($order->order_status !== 'confirmed') {
                $this->fail('sales_order_not_confirmed', '销售订单正式确认后才能锁库存。');
            }
            if ($order->order_status === 'cancelled') {
                $this->fail('sales_order_cancelled', '已取消销售订单不能锁库存。');
            }

            $created = 0;
            $plannedByBalance = [];
            $skippedCustomizedIds = [];
            $stockLineIds = [];
            $fullyShipped = $order->lines->every(fn ($line) => ! $this->isPhysical($line)
                || (float) $line->shipped_qty + 0.00000001 >= SalesOrderFulfillmentPolicy::effectiveQuantity((float) $line->order_qty, (float) $line->cancelled_qty));
            foreach ($fullyShipped ? collect() : $order->lines->sortBy('line_no') as $line) {
                if (! $this->isPhysical($line)) continue;
                if ($line->isCustomized()) {
                    $skippedCustomizedIds[] = (int) $line->id;
                    continue;
                }
                $stockLineIds[] = (int) $line->id;
                $alreadyAllocated = $this->allocatedSalesQty($line);
                $unallocated = max(0, SalesOrderFulfillmentPolicy::effectiveQuantity((float) $line->order_qty, (float) $line->cancelled_qty) - $alreadyAllocated);
                $pendingPurchases = SalesOrderFulfillment::where('sales_order_line_id', $line->id)
                    ->where('fulfillment_type', 'purchase')->where('demand_status', 'confirmed')
                    ->where('reservation_status', 'awaiting_purchase')->orderBy('id')->lockForUpdate()->get();
                // Existing confirmed purchasing quantities are already allocated business
                // demand, but still need stock. Consume them first and retain the unmet tail.
                foreach ($pendingPurchases as $purchase) {
                    $created += count($this->lockAvailableSlice($order, $line, $this->salesQty($purchase, $line), $payload, $plannedByBalance, $purchase));
                }
                if ($unallocated > 0.00000001) {
                    $created += count($this->lockAvailableSlice($order, $line, $unallocated, $payload, $plannedByBalance));
                }
                $this->refreshLineAllocation($line);
            }

            // 逐行跳过还不够，整单预留会顺带执行定制行上已有的 pending 库存切片。
            if ($stockLineIds) {
                $pendingIds = $order->fulfillments()->whereIn('sales_order_line_id', $stockLineIds)
                    ->where('fulfillment_type', 'inventory')->where('reservation_status', 'pending')
                    ->lockForUpdate()->pluck('id')->all();
                if ($pendingIds) $this->reservations->reserveForSalesOrder($order, $pendingIds);
            }
            $this->reservations->refreshSalesOrderExecution((int) $order->id);
            $status = $this->lockStatus($order->fresh(['lines', 'fulfillments']));
            $changed = $created > 0 || ($stockLineIds && ! $order->inventory_locked_at) || $order->inventory_lock_status !== $status;
            if ($changed) {
                $order->forceFill([
                    'inventory_lock_status' => $status,
                    'inventory_locked_at' => $stockLineIds ? now() : $order->inventory_locked_at,
                    'inventory_locked_by_legacy_id' => $stockLineIds ? $this->userId($user) : $order->inventory_locked_by_legacy_id,
                    'business_version' => (int) $order->business_version + 1,
                ])->save();
            }

            $result = $this->projection($order->fresh(['lines', 'fulfillments']));
            $content = $created > 0 ? '销售订单已按当前可用库存完成正式锁定。' : '当前没有新增可锁定库存，未重复占用。';
            if ($skippedCustomizedIds) $content .= '定制行已跳过公共库存自动锁定。';
            DB::table('erp_sales_order_logs')->insert([
                'sales_order_id' => $order->id,
                'action' => 'inventory_lock',
                'before_status' => null,
                'after_status' => $status,
                'payload' => json_encode([
                    'client_command_id' => $payload['client_command_id'],
                    'created_fulfillment_count' => $created,
                    'skipped_customized_line_ids' => $skippedCustomizedIds,
                    'totals' => $result['totals'],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'operator' => $user->nickname ?? $user->username ?? 'system',
                'content' => $content,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $result['created_fulfillment_count'] = $created;
            $result['skipped_customized_line_ids'] = $skippedCustomizedIds;
            return $result;
        });
    }

    /** 采购过账自动补锁只核销已确认采购尾差；调用方的入库事务承担重试和回滚边界。 */
    public function lockPurchaseTail(int $fulfillmentId, array $baseQuantityLimits, array $protectedArrivalLimits, InventoryTransaction $transaction, array $receiptItemIds, ?int $actorId, string $operator): array
    {
        return DB::transaction(function () use ($fulfillmentId, $baseQuantityLimits, $protectedArrivalLimits, $transaction, $receiptItemIds, $actorId, $operator): array {
            $source = SalesOrderFulfillment::query()->whereKey($fulfillmentId)->lockForUpdate()->first();
            if (!$source) return [];
            $order = SalesOrder::query()->whereKey($source->sales_order_id)->lockForUpdate()->first();
            if (!$order || $order->isLegacyHistory() || $order->order_status !== 'confirmed' || $order->cancelled_at || $order->short_closed_at) return [];
            $line = $order->lines()->with('item')->whereKey($source->sales_order_line_id)->lockForUpdate()->first();
            $purchase = $order->fulfillments()->whereKey($fulfillmentId)->where('fulfillment_type', 'purchase')
                ->where('demand_status', 'confirmed')->where('reservation_status', 'awaiting_purchase')->lockForUpdate()->first();
            if (!$line || !$purchase || !$this->isPhysical($line) || in_array($line->line_status, ['cancelled', 'replaced', 'void', 'voided'], true)
                || (float) $line->shipped_qty + 0.00000001 >= SalesOrderFulfillmentPolicy::effectiveQuantity((float) $line->order_qty, (float) $line->cancelled_qty)) return [];
            $factor = (float) $line->fulfillment_factor_snapshot;
            if ($factor <= 0 || (int) $purchase->item_id !== (int) $line->item_id
                || (int) $purchase->base_unit_id !== (int) $line->item_base_unit_id
                || (int) $purchase->sales_unit_id !== (int) $line->unit_id
                || abs((float) $purchase->fulfillment_factor_snapshot - $factor) > 0.00000001
                || ($purchase->item_base_qty !== null && abs((float) $purchase->item_base_qty - round($this->salesQty($purchase, $line) * $factor, 8)) > 0.00000001)) return [];

            $payload = ['client_command_id' => 'purchase_posting:'.$transaction->id.':'.$purchase->id,
                'inventory_transaction_id' => (int) $transaction->id, 'purchase_receipt_item_ids' => $receiptItemIds];
            $planned = [];
            $baseQuantityLimits = $this->availability->purchaseReceiptQuantityLimits($line, $this->salesQty($purchase, $line), $baseQuantityLimits, $protectedArrivalLimits);
            if (!$baseQuantityLimits) return [];
            $ids = $this->lockAvailableSlice($order, $line, $this->salesQty($purchase, $line), $payload, $planned, $purchase, $baseQuantityLimits);
            if (!$ids) return [];
            // 仅预留本次新建的切片，不能顺带占用订单上早先待锁定的其他库存。
            $reserved = $this->reservations->reserveForSalesOrder($order, $ids);
            $this->refreshLineAllocation($line);
            $this->reservations->refreshSalesOrderExecution((int) $order->id);
            $before = $order->inventory_lock_status;
            $order->setRelation('lines', $order->lines()->lockForUpdate()->get());
            $order->setRelation('fulfillments', $order->fulfillments()->lockForUpdate()->get());
            $status = $this->lockStatus($order);
            $order->update(['inventory_lock_status' => $status, 'inventory_locked_at' => now(),
                'inventory_locked_by_legacy_id' => $actorId, 'business_version' => (int) $order->business_version + 1]);
            DB::table('erp_sales_order_logs')->insert([
                'sales_order_id' => $order->id, 'action' => 'purchase_receipt_inventory_lock', 'operator' => $operator,
                'before_status' => $before, 'after_status' => $status,
                'content' => '采购到货入库自动占用库存',
                'payload' => json_encode($payload + ['source_purchase_fulfillment_id' => $purchase->id,
                    'inventory_fulfillment_ids' => $ids, 'reservation_ids' => collect($reserved)->pluck('id')->all()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return $reserved;
        });
    }

    private function lockAvailableSlice(SalesOrder $order, SalesOrderLine $line, float $requiredSalesQty, array $payload, array &$plannedByBalance, ?SalesOrderFulfillment $purchase = null, ?array $baseQuantityLimits = null): array
    {
        if ($requiredSalesQty <= 0.00000001) return [];
        $factor = $this->factor($line);
        if ($purchase && ((int) $purchase->item_id !== (int) $line->item_id || (int) $purchase->base_unit_id !== (int) $line->item_base_unit_id
            || abs((float) $purchase->fulfillment_factor_snapshot - $factor) > 0.00000001)) {
            $this->fail('purchase_identity_changed', '外购待到货记录的物料或单位快照与订单不一致，请先核对，不能重新解释缺口。', 409);
        }
        $analysis = $this->availability->analyzeSalesOrderLine($line, $requiredSalesQty, true, $plannedByBalance, $baseQuantityLimits);
        $inventorySalesQty = (float) $analysis['suggested_inventory_qty'];
        if ($inventorySalesQty <= 0.00000001) return [];
        $allocations = $this->availability->allocateBaseQuantity($analysis, round($inventorySalesQty * $factor, 8));
        $remainingSales = $inventorySalesQty;
        $conversion = [];
        $createdIds = [];
        foreach ($allocations as $index => $allocation) {
            $salesQty = $index === array_key_last($allocations) ? $remainingSales : round((float) $allocation['base_qty'] / $factor, 8);
            $remainingSales = max(0, $remainingSales - $salesQty);
            $fulfillment = SalesOrderFulfillment::create([
                'sales_order_id' => $order->id, 'sales_order_line_id' => $line->id,
                'fulfillment_type' => 'inventory', 'fulfillment_qty' => $allocation['base_qty'], 'sales_qty' => $salesQty,
                'sales_unit_id' => $line->unit_id, 'sales_unit_code_snapshot' => $line->unit_code_snapshot,
                'sales_unit_name_snapshot' => $line->unit_name_snapshot, 'fulfillment_factor_snapshot' => $factor,
                'item_base_qty' => $allocation['base_qty'], 'item_id' => $line->item_id,
                'base_unit_id' => $line->item_base_unit_id, 'base_unit_name_snapshot' => $line->item_base_unit_name_snapshot,
                'inventory_balance_id' => $allocation['inventory_balance_id'], 'warehouse_id' => $allocation['warehouse_id'],
                'location_id' => $allocation['location_id'], 'batch_no' => $allocation['batch_no'],
                'reservation_status' => 'pending', 'production_requirement_status' => 'not_required', 'demand_status' => 'confirmed',
                'match_snapshot' => [
                    'source' => 'sales_order_inventory_lock', 'snapshot_locked' => true,
                    'client_command_id' => $payload['client_command_id'],
                    'inventory_transaction_id' => $payload['inventory_transaction_id'] ?? null,
                    'purchase_receipt_item_ids' => $payload['purchase_receipt_item_ids'] ?? null,
                    'fulfillment_strategy' => $purchase || SalesOrderFulfillmentPolicy::isPurchaseLine($line) ? 'purchase' : 'production',
                    'source_purchase_fulfillment_id' => $purchase?->id,
                    'purchase_confirmation_command_id' => data_get($purchase?->match_snapshot, 'confirmation_command_id'),
                    'inventory_allocation' => $allocation,
                    'planning' => ['calculated_at' => $analysis['calculated_at'], 'available_base_qty' => $analysis['available_base_qty'],
                        'available_sales_qty' => $analysis['available_sales_qty'], 'locked_sales_qty' => $salesQty],
                ],
            ]);
            $createdIds[] = (int) $fulfillment->id;
            $conversion[] = ['inventory_fulfillment_id' => (int) $fulfillment->id, 'sales_qty' => $salesQty,
                'item_base_qty' => (float) $allocation['base_qty'], 'client_command_id' => $payload['client_command_id']];
            $balanceId = (int) $allocation['inventory_balance_id'];
            $plannedByBalance[$balanceId] = round(($plannedByBalance[$balanceId] ?? 0) + (float) $allocation['base_qty'], 8);
        }
        if ($purchase) {
            $purchase->update(SalesOrderFulfillmentPolicy::purchaseTail($requiredSalesQty, $inventorySalesQty, $factor,
                $purchase->item_base_qty === null ? null : (float) $purchase->item_base_qty, (array) $purchase->match_snapshot, $conversion));
        }
        return $createdIds;
    }

    private function refreshLineAllocation(SalesOrderLine $line): void
    {
        $rows = SalesOrderFulfillment::where('sales_order_line_id', $line->id)->where('demand_status', 'confirmed')->lockForUpdate()->get();
        $types = $rows->filter(fn ($row) => $this->salesQty($row, $line) > 0.00000001)->pluck('fulfillment_type')->unique()->values();
        $unallocated = max(0, SalesOrderFulfillmentPolicy::effectiveQuantity((float) $line->order_qty, (float) $line->cancelled_qty)
            - (float) $rows->sum(fn ($row) => $this->salesQty($row, $line)));
        $line->update([
            'fulfillment_type' => $types->count() > 1 ? 'mixed' : ($types->first() ?: 'undetermined'),
            'inventory_fulfilled_qty' => $rows->where('fulfillment_type', 'inventory')->sum(fn ($row) => $this->salesQty($row, $line)),
            'undetermined_qty' => $unallocated,
        ]);
    }

    /** 锁库结果：locked 全部锁定 / partial 部分待生产或采购 / unavailable 没锁到库存 / not_required 无待交付。生产确认也按此回写。 */
    public function lockStatus(SalesOrder $order): string
    {
        $totals = $this->projection($order)['totals'];
        if ($totals['pending_fulfillment_qty'] <= 0.00000001) return 'not_required';
        if ($totals['locked_inventory_qty'] <= 0.00000001) return 'unavailable';
        return $totals['pending_production_qty'] + $totals['pending_purchase_qty'] > 0.00000001 ? 'partial' : 'locked';
    }

    public function projection(SalesOrder $order, bool $enrich = false): array
    {
        if ($order->isLegacyHistory()) return ['history_only' => true, 'sales_order_id' => (int) $order->id, 'totals' => [], 'lines' => []];
        $order->loadMissing(['lines.item', 'fulfillments']);
        $execution = $this->reservations->salesOrderExecutionProjection($order, DB::transactionLevel() > 0);
        foreach ($order->fulfillments->where('demand_status', 'confirmed') as $fulfillment) $fulfillment->fill($execution['fulfillments'][$fulfillment->id]);
        foreach ($order->lines as $line) {
            if (array_key_exists($line->id, $execution['production_replenished_qty_by_line'])) $line->setAttribute('production_replenished_qty', $execution['production_replenished_qty_by_line'][$line->id]);
        }
        $order->setAttribute('fulfillment_status', $execution['fulfillment_status']);
        $fulfillmentsByLine = $order->fulfillments->where('demand_status', 'confirmed')->groupBy('sales_order_line_id');
        $stockLines = $enrich ? $order->lines->filter(fn ($line) => $this->isPhysical($line)
            && !in_array($line->fulfillment_type, ['service', 'no_delivery'], true)) : collect();
        $inventoryPools = $enrich ? $this->availability->inventoryBaseQuantities($stockLines->pluck('item_id')->all()) : [];
        $units = $enrich ? Unit::query()->whereIn('id', $order->lines->pluck('unit_id')->merge($order->lines->pluck('item_base_unit_id'))->filter()->unique())->get()->keyBy('id') : collect();
        $reservationsByLine = $enrich ? InventoryReservation::query()->where('source_type', InventoryReservation::SOURCE_SALES_ORDER)
            ->where('source_order_id', $order->id)->whereIn('reservation_status', ['active', 'partially_released', 'converted_to_shipment'])
            ->get()->groupBy('source_order_line_id') : collect();
        $poolLineCounts = $stockLines->countBy(fn ($line) => $line->item_id.':'.$line->item_base_unit_id);
        $rows = $order->lines->map(function (SalesOrderLine $line) use ($fulfillmentsByLine, $enrich, $inventoryPools, $units, $reservationsByLine, $poolLineCounts): array {
            $physical = $this->isPhysical($line) && (!$enrich || !in_array($line->fulfillment_type, ['service', 'no_delivery'], true));
            $effective = SalesOrderFulfillmentPolicy::effectiveQuantity((float) $line->order_qty, (float) $line->cancelled_qty);
            $factor = $enrich ? (float) $line->fulfillment_factor_snapshot : max(0.00000001, (float) $line->fulfillment_factor_snapshot);
            $bound = $line->item && $line->item_base_unit_id;
            $conversionReady = $bound && (float) $line->fulfillment_factor_snapshot > 0;
            $activeReservations = $enrich ? $reservationsByLine->get($line->id, collect())->where('item_id', $line->item_id) : InventoryReservation::query()
                ->where('source_type', InventoryReservation::SOURCE_SALES_ORDER)->where('source_order_id', $line->sales_order_id)
                ->where('source_order_line_id', $line->id)->whereIn('reservation_status', ['active', 'partially_released', 'converted_to_shipment'])->get();
            $inventory = $enrich && !$conversionReady ? 0.0 : $activeReservations->sum(fn ($row) => (float) $row->reserved_qty / $factor);
            $replenished = (float) $line->production_replenished_qty;
            $shipped = (float) $line->shipped_qty;
            $allocations = $fulfillmentsByLine->get($line->id, collect());
            if ($enrich) $allocations = $allocations->where('item_id', $line->item_id)->where('base_unit_id', $line->item_base_unit_id);
            $unallocated = $enrich && (!$physical || !$conversionReady) ? 0.0
                : max(0, $effective - (float) $allocations->sum(fn ($row) => $this->salesQty($row, $line)));
            $purchase = $physical && (!$enrich || $conversionReady) ? (float) $allocations->where('fulfillment_type', 'purchase')->where('reservation_status', 'awaiting_purchase')
                ->sum(fn ($row) => $this->salesQty($row, $line)) : 0.0;
            $pendingProduction = $physical && (!$enrich || $conversionReady) ? max(0, (float) $allocations->where('fulfillment_type', 'production')->sum(fn ($row) => $this->salesQty($row, $line)) - $replenished) : 0.0;
            if ($physical && SalesOrderFulfillmentPolicy::isPurchaseLine($line)) $purchase += $unallocated;
            elseif ($physical) $pendingProduction += $unallocated;
            $pendingProduction = min($pendingProduction, max(0, $effective - $shipped));
            $purchase = min($purchase, max(0, $effective - $shipped));
            $result = [
                'sales_order_line_id' => (int) $line->id, 'line_no' => (int) $line->line_no, 'order_qty' => $effective,
                'locked_inventory_qty' => round($inventory, 8), 'pending_production_qty' => round($pendingProduction, 8),
                'pending_purchase_qty' => round($purchase, 8), 'production_replenished_qty' => $replenished,
                'shipped_qty' => round($shipped, 8), 'pending_fulfillment_qty' => $physical ? round(max(0, $effective - $shipped), 8) : 0.0,
            ];
            if ($enrich) {
                $poolKey = $line->item_id.':'.$line->item_base_unit_id;
                $pool = $inventoryPools[$poolKey] ?? ['on_hand_qty' => 0.0, 'available_qty' => 0.0];
                $strategy = !$physical ? 'none' : (SalesOrderFulfillmentPolicy::isPurchaseLine($line) ? 'purchase' : 'production');
                $salesPrecision = 10 ** max(0, (int) ($units->get($line->unit_id)?->decimal_places ?? 0));
                $result += [
                    'product_name' => $line->product_name, 'sku_name' => $line->sku_name,
                    'spec_text' => data_get($line->sku_snapshot, 'spec_text') ?: data_get($line->item_snapshot, 'spec')
                        ?: data_get($line->item_snapshot, 'model') ?: $line->item?->spec ?: $line->item?->model,
                    'item_name' => $line->item_name ?: $line->item?->item_name,
                    'sales_unit_name' => $line->unit_name_snapshot ?: $units->get($line->unit_id)?->unit_name,
                    'base_unit_name' => $line->item_base_unit_name_snapshot ?: $units->get($line->item_base_unit_id)?->unit_name,
                    'requires_delivery' => $physical, 'is_physical' => $physical, 'fulfillment_strategy' => $strategy,
                    'fulfillment_label' => match ($strategy) {'none' => '无需发货', 'purchase' => '外购发货', default => '工厂产品'},
                    'required_base_qty' => $physical && $conversionReady ? round($effective * $factor, 8) : null,
                    'inventory_on_hand_base_qty' => $physical && $bound ? $pool['on_hand_qty'] : null,
                    'inventory_available_base_qty' => $physical && $bound ? $pool['available_qty'] : null,
                    'inventory_on_hand_qty' => $physical && $conversionReady ? round($pool['on_hand_qty'] / $factor, 8) : null,
                    'inventory_available_qty' => $physical && $conversionReady ? floor(($pool['available_qty'] / $factor + 0.0000000001) * $salesPrecision) / $salesPrecision : null,
                    'inventory_pool_key' => $physical && $bound ? $poolKey : null,
                    'inventory_pool_shared' => $physical && ($poolLineCounts[$poolKey] ?? 0) > 1,
                    'quantity_notice' => !$physical ? null : (!$line->item ? '未绑定库存物料，无法计算库存数量。'
                        : (!$line->item_base_unit_id ? '缺少库存基本单位，无法计算库存数量。'
                            : (!$conversionReady ? '缺少有效的销售与库存单位换算比例，库存基本数量尚不能折算销售数量。' : null))),
                ];
                if (!$physical || !$conversionReady) {
                    $result['locked_inventory_qty'] = $physical ? null : 0.0;
                    $result['pending_production_qty'] = $physical ? null : 0.0;
                    $result['pending_purchase_qty'] = $physical ? null : 0.0;
                }
            }
            return $result;
        })->values();
        $totals = [];
        foreach (['order_qty', 'locked_inventory_qty', 'pending_production_qty', 'pending_purchase_qty', 'production_replenished_qty', 'shipped_qty', 'pending_fulfillment_qty'] as $key) {
            $totals[$key] = round((float) $rows->sum($key), 8);
        }
        return ['sales_order_id' => (int) $order->id, 'sales_order_no' => $order->sales_order_no,
            'inventory_lock_status' => $order->inventory_lock_status ?: 'pending', 'inventory_locked_at' => optional($order->inventory_locked_at)->toISOString(),
            'business_version' => (int) $order->business_version, 'totals' => $totals, 'lines' => $rows->all()];
    }

    private function command(int $orderId, array $payload, object $user, callable $action): array
    {
        $commandId = trim((string) ($payload['client_command_id'] ?? ''));
        if ($commandId === '' || strlen($commandId) > 120) $this->fail('client_command_id_required', '锁库存必须提供有效操作命令号，且不能超过 120 个字符。');
        if (filter_var($payload['expected_version'] ?? null, FILTER_VALIDATE_INT) === false || (int) ($payload['expected_version'] ?? 0) < 1) {
            $this->fail('expected_version_required', '锁库存必须提供当前订单版本。');
        }
        if ($this->userId($user) < 1) $this->fail('actor_required', '锁库存需要真实操作账号。', 403);
        $hashPayload = $payload;
        ksort($hashPayload);
        $hash = hash('sha256', json_encode($hashPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        try {
            return DB::transaction(function () use ($orderId, $commandId, $hash, $user, $action): array {
                $existing = SalesOrderCommand::query()->where('client_command_id', $commandId)->lockForUpdate()->first();
                if ($existing) return $this->replay($existing, $orderId, $hash);
                $ledger = SalesOrderCommand::create([
                    'client_command_id' => $commandId,
                    'command_type' => 'lock_inventory',
                    'sales_order_id' => $orderId,
                    'request_hash' => $hash,
                    'status' => 'processing',
                    'initiated_by_legacy_id' => $this->userId($user),
                    'processing_started_at' => now(),
                ]);
                $result = $action();
                $ledger->update(['response_snapshot' => $result, 'status' => 'succeeded', 'processing_finished_at' => now()]);
                return $result;
            }, 5);
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            $existing = SalesOrderCommand::query()->where('client_command_id', $commandId)->first();
            if ($existing) return $this->replay($existing, $orderId, $hash);
            throw $e;
        }
    }

    private function replay(SalesOrderCommand $command, int $orderId, string $hash): array
    {
        if ($command->command_type !== 'lock_inventory' || (int) $command->sales_order_id !== $orderId || $command->request_hash !== $hash) {
            $this->fail('command_conflict', '该 client_command_id 已用于不同的销售订单请求。', 409);
        }
        if ($command->status !== 'succeeded' || ! is_array($command->response_snapshot)) {
            $this->fail('command_processing', '相同锁库存命令正在处理中，请稍后重试。', 409);
        }
        return $command->response_snapshot;
    }

    private function allocatedSalesQty(SalesOrderLine $line): float
    {
        return (float) SalesOrderFulfillment::query()->where('sales_order_line_id', $line->id)
            ->where('demand_status', 'confirmed')->lockForUpdate()->get()->sum(fn ($row) => $this->salesQty($row, $line));
    }

    private function salesQty(SalesOrderFulfillment $fulfillment, SalesOrderLine $line): float
    {
        if ($fulfillment->sales_qty !== null) return (float) $fulfillment->sales_qty;
        return (float) $fulfillment->fulfillment_qty / $this->factor($line);
    }

    private function factor(SalesOrderLine $line): float
    {
        $factor = (float) $line->fulfillment_factor_snapshot;
        if ($factor <= 0) $this->fail('fulfillment_factor_missing', "第 {$line->line_no} 行缺少有效单位换算比例。");
        return $factor;
    }

    private function isPhysical(SalesOrderLine $line): bool
    {
        return SalesOrderFulfillmentPolicy::isPhysical((string) $line->line_type);
    }

    private function permission(array $permissions, string $code): void
    {
        if (! in_array($code, $permissions, true)) $this->fail('permission_denied', '当前用户没有锁库存按钮权限。', 403, ['permission' => $code]);
    }

    private function userId(object $user): int { return (int) ($user->legacy_id ?? $user->id ?? 0); }
    private function fail(string $code, string $message, int $status = 422, array $details = []): never
    {
        throw new WorkOrderDomainException($code, $message, $status, $details);
    }
}
