<?php

namespace App\Services\Erp;

use App\Services\Erp\Inventory\SalesInventoryPosting;
use App\Models\Erp\InventoryReservation;
use App\Models\Erp\InventorySerial;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderFulfillment;
use App\Models\Erp\SalesOrderLine;
use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\SalesShipmentLog;
use App\Models\Erp\SalesShipmentPackage;
use App\Models\Erp\ShipmentDispatch;
use App\Models\Erp\ShipmentOutboundApplication;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Sales shipment is an independent business fact; it never stores logistics on the order header. */
class SalesShipmentApplicationService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly SalesOrderFundingGateService $fundingGates,
        private readonly InventoryReservationService $reservations,
        private readonly SalesInventoryPosting $inventory,
        private readonly SalesOrderStateCoordinator $orderStates,
        private readonly ShipmentPackingApplicationService $packing,
        private readonly ShipmentCommandService $commands,
    ) {}

    public function create(int $orderId, array $payload, string $operator, object $actor): SalesShipment
    {
        $response = $this->commands->run('create_shipment', $orderId, $payload, $actor, function () use ($orderId, $payload, $operator): array {
            $shipment = $this->createDraft($orderId, $payload, $operator);
            return ['shipment_id' => $shipment->id, 'appended' => (bool) $shipment->getAttribute('appended')];
        });
        $shipment = SalesShipment::with(['lines', 'packages', 'order'])->findOrFail($response['shipment_id']);
        $shipment->setAttribute('appended', (bool) ($response['appended'] ?? false));
        return $shipment;
    }

    /**
     * 一个订单一张发货单：订单已有未发完的发货单就往上追加，没有才新建。
     * 已整单发出（不是取消剩余收口的）也重新打开继续追加；已取消、已完成、旧版已出库的不再追加。
     */
    private function openShipment(SalesOrder $order): ?SalesShipment
    {
        return SalesShipment::query()->where('sales_order_id', $order->id)->appendable()
            ->orderByDesc('id')->lockForUpdate()->first();
    }

    public function plan(int $orderId, array $payload, string $operator, object $actor): SalesShipment
    {
        $result = $this->commands->run('plan_shipment', $orderId, $payload, $actor, function () use ($orderId, $payload, $operator): array {
            $order = SalesOrder::findOrFail($orderId);
            $order->assertCurrentBusiness();
            $shipment = $this->issueForOrder($order, $operator, $payload);
            if (! $shipment) throw ValidationException::withMessages(['order' => '只有已确认且还有实物待发的销售订单可以建待发单。']);
            return ['shipment_id' => $shipment->id];
        });
        return SalesShipment::findOrFail($result['shipment_id']);
    }

    /** 自动下达和手动建单都在持有销售订单行锁时复用原单。 */
    public function issueForOrder(SalesOrder $order, string $operator, array $payload = []): ?SalesShipment
    {
        if (app(PendingShipmentLines::class)->forOrder($order) === []) return null;
        $shipment = $this->openShipment($order);
        if ($shipment) return $shipment;

        $shipment = $this->newDraft($order, $payload, $operator);
        $this->log($shipment, 'create', null, 'draft', $operator, '按销售订单建立待发单。');
        return $shipment;
    }

    /** 自动备货先占数量，设备身份由仓库现场扫码确定。 */
    public function issueForOrderWithReservedItems(SalesOrder $order, string $operator): ?SalesShipment
    {
        return DB::transaction(function () use ($order, $operator): ?SalesShipment {
            $order = SalesOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $order->assertCurrentBusiness();
            $order->setRelation('lines', $order->lines()->orderBy('id')->lockForUpdate()->get());
            $shipment = $this->issueForOrder($order, $operator);
            if (! $shipment) return null;

            $fulfillments = $order->fulfillments()->where('demand_status', 'confirmed')
                ->whereIn('fulfillment_type', ['inventory', 'production', 'purchase'])->orderBy('id')->lockForUpdate()->get();
            $parents = InventoryReservation::query()->with('item')
                ->where('source_type', InventoryReservation::SOURCE_SALES_ORDER)->where('source_order_id', $order->id)
                ->where('reservation_status', 'active')->where('reserved_qty', '>', 0)
                ->orderBy('reserved_at')->orderBy('id')->lockForUpdate()->get();
            $legacyByLine = app(PendingShipmentLines::class)->legacyShippedQuantities($order->lines->modelKeys(), true);
            // 必须读当前明细而非 shipped_qty 缓存；同一订单行已经安排的部分不能再自动加入。
            $allocated = SalesShipmentLine::query()->current()->whereIn('sales_order_line_id', $order->lines->modelKeys())
                ->whereHas('shipment', fn ($q) => $q->whereIn('shipment_status', ['draft', 'pending_outbound', 'prepared', 'partially_shipped', 'outbound_posted', 'shipped', 'completed']))
                ->orderBy('id')->lockForUpdate()->get();
            $allocatedByLine = $allocated->groupBy('sales_order_line_id');
            $allocatedReservationIds = $allocated->pluck('inventory_reservation_id')->map(fn ($id) => (int) $id)->all();
            $lines = $order->lines->keyBy('id');
            $parentsByFulfillment = [];
            foreach ($parents as $parent) {
                if (in_array((int) $parent->id, $allocatedReservationIds, true)) continue;
                $line = $lines->get($parent->source_order_line_id);
                if (! $line || in_array($line->line_status, ['removed', 'replaced', 'cancelled'], true)
                    || (int) $parent->item_id !== (int) $line->item_id || ! SalesOrderFulfillmentPolicy::isPhysical((string) $line->line_type)) continue;
                $matches = $fulfillments->filter(fn ($row) => (int) $row->sales_order_line_id === (int) $line->id
                    && (int) $row->item_id === (int) $line->item_id
                    && ($parent->sales_order_fulfillment_id
                        ? (int) $row->id === (int) $parent->sales_order_fulfillment_id
                        : (int) $row->inventory_balance_id === (int) $parent->inventory_balance_id));
                // 旧预留没有履约 ID 时只能接受唯一对应，不能把同一份库存随意归给某个批次。
                if ($matches->count() !== 1) continue;
                $parentsByFulfillment[$matches->first()->id][] = $parent;
            }
            $rows = []; $remainingByLine = [];
            foreach ($parentsByFulfillment as $fulfillmentId => $sources) {
                $fulfillment = $fulfillments->firstWhere('id', $fulfillmentId);
                $line = $lines->get($fulfillment->sales_order_line_id);
                $factor = (string) ($line->fulfillment_factor_snapshot ?? '0');
                if (bccomp($factor, '0', 8) <= 0) throw ValidationException::withMessages(['lines' => '订单行缺少有效单位换算快照，不能自动加入发货明细。']);
                $lineAllocations = $allocatedByLine->get($line->id, collect());
                if (! isset($remainingByLine[$line->id])) {
                    $effective = bcsub((string) $line->order_qty, (string) ($line->cancelled_qty ?? '0'), 8);
                    $usedBase = $lineAllocations->reduce(fn ($sum, $row) => bcadd($sum, (string) $row->base_qty, 8), '0');
                    $legacyShippedQty = $this->legacyShippedQuantity($line, $lineAllocations, $legacyByLine);
                    $usedBase = bcadd($usedBase, bcmul($legacyShippedQty, $factor, 8), 8);
                    $remainingByLine[$line->id] = bcsub(bcmul($effective, $factor, 8), $usedBase, 8);
                }
                $usedBase = $lineAllocations->where('sales_order_fulfillment_id', $fulfillment->id)
                    ->reduce(fn ($sum, $row) => bcadd($sum, (string) $row->base_qty, 8), '0');
                $fulfillmentRemaining = bcsub((string) ($fulfillment->item_base_qty ?? $fulfillment->fulfillment_qty), $usedBase, 8);
                $baseQty = collect($sources)->reduce(fn ($sum, $parent) => bcadd($sum, (string) $parent->reserved_qty, 8), '0');
                foreach ([$remainingByLine[$line->id], $fulfillmentRemaining] as $cap) if (bccomp($baseQty, $cap, 8) > 0) $baseQty = $cap;
                if (bccomp($baseQty, '0', 8) <= 0) continue;
                $rows[] = ['sales_order_fulfillment_id' => $fulfillment->id,
                    'inventory_reservation_ids' => array_map(fn ($parent) => (int) $parent->id, $sources), 'base_qty' => $baseQty];
                $remainingByLine[$line->id] = bcsub($remainingByLine[$line->id], $baseQty, 8);
            }
            // 统一走人工追加入口的快照、预留切分、状态、包装冻结、版本和日志规则。
            // 整段持有订单及预留锁；重试只会看到剩余 active 数量，不会重复生成明细。
            return $rows === [] ? $shipment : $this->createDraft((int) $order->id, ['shipment_id' => $shipment->id, 'lines' => $rows, 'allow_deferred_serials' => true], $operator);
        }, 5);
    }

    /**
     * 生产入库确认或采购序列号到货后，在既有事务内自动把已预留的 SN 明细加入订单发货单（直接 pending_outbound，免人工确认发货安排）。
     * 调用方必须已在事务内完成入库与库存预留；若订单已取消或无有效行则安全跳过。
     * @param list<array{sales_order_fulfillment_id:int, inventory_reservation_id?:int, inventory_reservation_ids?:list<int>, base_qty:float|string, inventory_serial_ids?:list<int>, remark?:?string}> $rows
     */
    public function attachAutoLines(int $orderId, array $rows, string $operator, string $remark = '系统自动加入待发'): ?SalesShipment
    {
        if ($rows === []) return null;
        return DB::transaction(function () use ($orderId, $rows, $operator, $remark): ?SalesShipment {
            $order = SalesOrder::query()->whereKey($orderId)->lockForUpdate()->first();
            if (! $order || $order->order_status !== 'confirmed' || $order->cancelled_at || $order->short_closed_at) return null;
            $order->assertCurrentBusiness();
            $order->setRelation('lines', $order->lines()->orderBy('id')->lockForUpdate()->get());
            $shipment = $this->issueForOrder($order, $operator);
            if (! $shipment) return null;
            return $this->createDraft((int) $order->id, ['shipment_id' => $shipment->id, 'lines' => $rows, 'remark' => $remark], $operator);
        }, 5);
    }

    /** 旧行已发基线独立于后续发货明细；预留切分、取消或重新安排都不能再次占用这部分需求。 */
    private function legacyShippedQuantity(SalesOrderLine $line, \Illuminate\Support\Collection $allocatedLines, array $legacyByLine): string
    {
        $quantity = (string) ($legacyByLine[$line->id] ?? '0');
        if ($allocatedLines->isEmpty() && bccomp((string) ($line->shipped_qty ?? '0'), $quantity, 8) > 0) $quantity = (string) $line->shipped_qty;
        return bccomp($quantity, '0', 8) > 0 ? bcadd($quantity, '0', 8) : '0.00000000';
    }

    public function cancelEmptyDraftsForOrder(SalesOrder $order, string $operator, string $reason): void
    {
        $drafts = $order->shipments()->where('shipment_status', 'draft')->doesntHave('lines')->doesntHave('packages')
            ->doesntHave('packingOperations')->doesntHave('dispatches')->orderBy('id')->lockForUpdate()->get();
        foreach ($drafts as $shipment) {
            $shipment->update(['shipment_status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason,
                'business_version' => $shipment->business_version + 1]);
            $this->log($shipment, 'cancel', 'draft', 'cancelled', $operator, $reason);
        }
    }

    private function newDraft(SalesOrder $order, array $payload, string $operator): SalesShipment
    {
        return SalesShipment::create([
            'shipment_no' => $this->numbers->next('sales_shipment', 'SHP'),
            'sales_order_id' => $order->id,
            'shipment_status' => 'draft',
            'carrier_name_snapshot' => $payload['carrier_name'] ?? $order->default_carrier_name_snapshot,
            'tracking_no' => $payload['tracking_no'] ?? null,
            'receiver_snapshot' => $order->shipping_address_snapshot,
            'actual_freight_amount' => $payload['actual_freight_amount'] ?? 0,
            'remark' => $payload['remark'] ?? null,
            'created_by' => $operator,
        ]);
    }

    private function createDraft(int $orderId, array $payload, string $operator): SalesShipment
    {
        return DB::transaction(function () use ($orderId, $payload, $operator): SalesShipment {
            $order = SalesOrder::query()->with('lines')->lockForUpdate()->findOrFail($orderId);
            $order->assertCurrentBusiness();
            if (!in_array($order->order_status, ['confirmed'], true)) {
                throw ValidationException::withMessages(['order' => '只有已确认的销售订单才可以创建发货单。']);
            }
            $shipment = $this->openShipment($order);
            if (isset($payload['shipment_id']) && (int) $payload['shipment_id'] !== (int) $shipment?->id) {
                throw ValidationException::withMessages(['shipment_id' => '本单没有可追加的待发安排，请刷新后核对订单下达状态。']);
            }
            $appended = $shipment !== null;
            $beforeStatus = $shipment?->shipment_status;
            // 2026-12-01 重设计：无论系统自动带入还是电脑补救加入，明细直接进入 pending_outbound（等待移至待发区），
            // 不再停在 draft 等「确认发货安排」；空待发单仍保持 draft 直到有实际明细加入。
            $lineStatus = 'pending_outbound';
            $existingLineIds = $appended ? $shipment->lines()->pluck('id')->all() : [];
            $shipment ??= $this->newDraft($order, $payload, $operator);

            $legacyByLine = app(PendingShipmentLines::class)->legacyShippedQuantities($order->lines->modelKeys(), true);
            $usedSerialIds = [];
            foreach ($payload['lines'] ?? [] as $index => $row) {
                $fulfillment = SalesOrderFulfillment::query()
                    ->where('sales_order_id', $order->id)
                    ->where('id', $row['sales_order_fulfillment_id'] ?? 0)
                    ->whereIn('fulfillment_type', ['inventory', 'production', 'purchase'])
                    ->where('demand_status', 'confirmed')
                    ->lockForUpdate()->firstOrFail();
                $parents = InventoryReservation::query()
                    ->where('source_type', InventoryReservation::SOURCE_SALES_ORDER)
                    ->where('source_order_id', $order->id)
                    ->where('source_order_line_id', $fulfillment->sales_order_line_id)
                    ->where(function ($query) use ($fulfillment): void {
                        $query->where('sales_order_fulfillment_id', $fulfillment->id)
                            ->orWhere(function ($legacy) use ($fulfillment): void {
                                $legacy->whereNull('sales_order_fulfillment_id')
                                    ->where('inventory_balance_id', $fulfillment->inventory_balance_id);
                            });
                    })
                    ->where('reservation_status', 'active')
                    // 完工直交只接本批入库预留；普通发货未指定时仍按原预留顺序分配。
                    ->when(isset($row['inventory_reservation_id']), fn ($query) => $query->whereKey((int) $row['inventory_reservation_id']))
                    ->when(isset($row['inventory_reservation_ids']), fn ($query) => $query->whereIn('id', $row['inventory_reservation_ids']))
                    ->orderBy('reserved_at')->orderBy('id')->lockForUpdate()->get();
                if ($parents->isEmpty()) {
                    throw ValidationException::withMessages(['lines.'.$index => '当前订单行没有可用于发货的有效库存预留。']);
                }
                $availableQty = round((float) $parents->sum('reserved_qty'), 8);
                $baseQty = round((float) ($row['base_qty'] ?? $availableQty), 8);
                if ($baseQty <= 0 || $baseQty > $availableQty + 0.00000001) {
                    throw ValidationException::withMessages(['lines.'.$index.'.base_qty' => '本次发货数量超过该订单行的有效库存预留。']);
                }
                $line = SalesOrderLine::query()->findOrFail($fulfillment->sales_order_line_id);
                $baseUnit = app(UnitConversionDomainService::class)->canonicalUnit(\App\Models\Erp\Unit::find($line->item_base_unit_id ?: $line->unit_id));
                if (! $baseUnit) throw ValidationException::withMessages(['lines.'.$index => '发货明细缺少有效基础单位。']);
                app(UnitConversionDomainService::class)->assertUnitPrecision($baseQty, $baseUnit, 'lines.'.$index.'.base_qty');
                if (in_array($line->line_status, ['removed', 'replaced', 'cancelled'], true) || ! SalesOrderFulfillmentPolicy::isPhysical((string) $line->line_type)) {
                    throw ValidationException::withMessages(['lines.'.$index => '服务或无需发货的订单行不能创建实物发货。']);
                }
                $factor = (float) $line->fulfillment_factor_snapshot;
                if ($factor <= 0 || (int) $fulfillment->item_id !== (int) $line->item_id
                    || $parents->contains(fn ($parent) => (int) $parent->item_id !== (int) $line->item_id)
                    || ($fulfillment->base_unit_id !== null && (int) $fulfillment->base_unit_id !== (int) ($line->item_base_unit_id ?: $line->unit_id))
                    || ($fulfillment->fulfillment_factor_snapshot !== null && abs((float) $fulfillment->fulfillment_factor_snapshot - $factor) > 0.00000001)) {
                    throw ValidationException::withMessages(['lines.'.$index => '订单行与库存备货的物料或单位快照不一致，请先核对。']);
                }
                // 直接汇总有效发货明细，避免旧 shipped_qty 缓存含待发货数量时被重复扣除。
                $allocatedLines = SalesShipmentLine::query()->where('sales_order_line_id', $line->id)
                    ->current()
                    ->whereHas('shipment', fn ($q) => $q->whereIn('shipment_status', ['draft', 'pending_outbound', 'prepared', 'partially_shipped', 'outbound_posted', 'shipped', 'completed']))
                    ->orderBy('id')->lockForUpdate()->get(['id', 'sales_qty', 'base_qty', 'sales_order_fulfillment_id']);
                $legacyShippedQty = $this->legacyShippedQuantity($line, $allocatedLines, $legacyByLine);
                $legacyByLine[$line->id] = $legacyShippedQty;
                $allocatedSalesQty = (float) bcadd($legacyShippedQty,
                    $allocatedLines->reduce(fn ($sum, $allocated) => bcadd($sum, (string) $allocated->sales_qty, 8), '0'), 8);
                $remainingSalesQty = max(0, SalesOrderFulfillmentPolicy::effectiveQuantity((float) $line->order_qty, (float) $line->cancelled_qty)
                    - $allocatedSalesQty);
                $fulfillmentLines = $allocatedLines->where('sales_order_fulfillment_id', $fulfillment->id);
                $usedBaseQty = $fulfillmentLines->reduce(fn ($sum, $allocated) => bcadd($sum, (string) $allocated->base_qty, 8), '0');
                $usedSalesQty = $fulfillmentLines->reduce(fn ($sum, $allocated) => bcadd($sum, (string) $allocated->sales_qty, 8), '0');
                $frozenBaseQty = (string) ($fulfillment->item_base_qty ?? $fulfillment->fulfillment_qty);
                $frozenSalesQty = (string) ($fulfillment->sales_qty ?? round((float) $frozenBaseQty / $factor, 8));
                $fulfillmentRemaining = bcsub($frozenBaseQty, $usedBaseQty, 8);
                if (bccomp($frozenBaseQty, '0', 8) <= 0 || bccomp($frozenSalesQty, '0', 8) <= 0
                    || bccomp(number_format($baseQty, 8, '.', ''), $fulfillmentRemaining, 8) > 0) {
                    throw ValidationException::withMessages(['lines.'.$index.'.base_qty' => '本次发货数量超过该备货批次尚未安排的基础数量。']);
                }
                // 销售数量按冻结履约分摊；最后一份基础数量承接尾差，分库位或分次追加都不丢数量。
                $rowSalesQty = app(ShipmentDirectSourcePolicy::class)->salesQuantitySlice($frozenSalesQty, $frozenBaseQty,
                    number_format($baseQty, 8, '.', ''), $usedSalesQty,
                    bccomp(number_format($baseQty, 8, '.', ''), $fulfillmentRemaining, 8) === 0);
                if (bccomp($rowSalesQty, '0', 8) <= 0 || (float) $rowSalesQty > $remainingSalesQty + 0.00000001) {
                    throw ValidationException::withMessages(['lines.'.$index.'.base_qty' => '本次发货数量超过扣除取消量及其他发货单后的订单有效待发数量。']);
                }
                $serialIds = array_values(array_unique(array_map('intval', (array) ($row['inventory_serial_ids'] ?? []))));
                if (array_intersect($usedSerialIds, $serialIds) !== []) {
                    throw ValidationException::withMessages(['lines.'.$index.'.inventory_serial_ids' => '同一设备编号/序列号不能分配到多个发货行。']);
                }
                $usedSerialIds = array_merge($usedSerialIds, $serialIds);
                $trackingMode = $parents->first()->item?->serialTrackingMode() ?? 'none';
                $deferred = ! empty($payload['allow_deferred_serials']) && $trackingMode !== 'none' && $serialIds === [];
                if ($trackingMode === 'required'
                    && (abs($baseQty - round($baseQty)) > 0.00000001 || (! $deferred && count($serialIds) !== (int) round($baseQty)))) {
                    throw ValidationException::withMessages([
                        'lines.'.$index.'.inventory_serial_ids' => '该物料必须逐件选择设备编号/序列号，且数量必须与本次发货基础数量一致。',
                    ]);
                }
                if ($trackingMode === 'none' && $serialIds !== []) {
                    throw ValidationException::withMessages([
                        'lines.'.$index.'.inventory_serial_ids' => '当前物料未启用序列号管理，不允许填写设备编号/序列号。',
                    ]);
                }
                $serialsByBalance = $serialIds === [] ? collect() : InventorySerial::query()->whereIn('id', $serialIds)
                    ->whereIn('inventory_balance_id', $parents->pluck('inventory_balance_id'))->where('serial_status', 'available')
                    ->where('item_id', $line->item_id)->lockForUpdate()->get()->groupBy('inventory_balance_id');
                if ($serialIds !== [] && $serialsByBalance->flatten(1)->count() !== count($serialIds)) {
                    throw ValidationException::withMessages(['lines.'.$index.'.inventory_serial_ids' => '所选序列号不属于该订单行预留的真实库存来源，或已被其他业务使用。']);
                }
                $remainingQty = $baseQty;
                $allocatedSalesQty = '0.00000000';
                if ($trackingMode === 'optional' && $serialIds !== []) {
                    $parents = $parents->sortByDesc(fn ($parent) => ($serialsByBalance->get($parent->inventory_balance_id) ?? collect())->isNotEmpty())->values();
                }
                foreach ($parents as $parent) {
                    if ($remainingQty <= 0.00000001) break;
                    $sliceQty = min($remainingQty, (float) $parent->reserved_qty);
                    if ($trackingMode === 'required' && abs($sliceQty - round($sliceQty)) > 0.00000001)
                        throw ValidationException::withMessages(['lines' => '强制序列号库存必须按整台预留，请先核对来源数量。']);
                    $parentSerialIds = ($serialsByBalance->get($parent->inventory_balance_id) ?? collect())->pluck('id')->map(fn ($id) => (int) $id)->all();
                    if ($trackingMode === 'optional' && $serialIds !== []) {
                        $otherIdentities = $serialsByBalance->flatten(1)->count() - count($parentSerialIds);
                        $sliceQty = min($sliceQty, max(0, $remainingQty - $otherIdentities));
                        if ($sliceQty <= 0) continue;
                    }
                    if ($trackingMode === 'required' && ! $deferred) {
                        $sliceQty = min($sliceQty, (float) count($parentSerialIds));
                        if ($sliceQty <= 0) continue;
                    }
                    // Serial identities are grouped by their factual balance. Sequentially slicing
                    // a request across unrelated parents can place another batch's device into this line.
                    $sliceSerialIds = array_slice($parentSerialIds, 0, (int) floor($sliceQty + 0.00000001));
                    $serialsByBalance->put($parent->inventory_balance_id,
                        ($serialsByBalance->get($parent->inventory_balance_id) ?? collect())->slice(count($sliceSerialIds))->values());
                    // 新设备一台一行，分批发货和换机只处理该台；数量库存保留独立的无 SN 行。
                    $identityGroups = collect($sliceSerialIds)->map(fn ($id) => ['base_qty' => 1.0, 'serial_ids' => [(int) $id]]);
                    $quantityWithoutIdentity = round($sliceQty - count($sliceSerialIds), 8);
                    if ($trackingMode === 'optional' && ! $deferred && $quantityWithoutIdentity > 0.00000001) {
                        $sourceBalance = \App\Models\Erp\InventoryBalance::query()->whereKey($parent->inventory_balance_id)->lockForUpdate()->firstOrFail();
                        $identified = InventorySerial::query()->where('inventory_balance_id', $sourceBalance->id)
                            ->whereNotIn('serial_status', ['shipped', 'returned', 'production_consumed', 'packing_consumed', 'adjusted_out', 'sales_return_scrapped', 'sales_return_rejected'])
                            ->lockForUpdate()->get()->count();
                        $anonymousAllocated = SalesShipmentLine::query()->whereHas('reservation', fn ($q) => $q->where('inventory_balance_id', $sourceBalance->id)->where('reservation_status', 'converted_to_shipment'))
                            ->current()->lockForUpdate()->get()->sum(fn ($allocated) => max(0, (float) $allocated->base_qty - count($allocated->serial_snapshot['inventory_serial_ids'] ?? [])));
                        if ($quantityWithoutIdentity > max(0, (float) $sourceBalance->quantity_on_hand - $identified - $anonymousAllocated) + 0.00000001)
                            throw ValidationException::withMessages(['serial_ids' => '该来源已有真实设备编号，请选择对应设备；不能把有编号的设备作为无编号数量发货。']);
                    }
                    // 强制 SN 待扫码也按单台占用；可选 SN 在实际扫码时再拆台，避免数量件膨胀成大量明细。
                    while ($deferred && $trackingMode === 'required' && $quantityWithoutIdentity >= 1) {
                        $identityGroups->push(['base_qty' => 1.0, 'serial_ids' => []]);
                        $quantityWithoutIdentity = round($quantityWithoutIdentity - 1, 8);
                    }
                    if ($quantityWithoutIdentity > 0.00000001) $identityGroups->push(['base_qty' => $quantityWithoutIdentity, 'serial_ids' => []]);
                    if (bccomp($legacyShippedQty, '0', 8) > 0) {
                        // 先记在父预留，切分子预留会继承；取消后即使临时子预留被删除也不丢历史基线。
                        $snapshot = (array) $parent->reservation_snapshot;
                        $snapshot['sales_order_legacy_shipped_qty'] = $legacyShippedQty;
                        $parent->update(['reservation_snapshot' => $snapshot]);
                    }
                    foreach ($identityGroups as $groupIndex => $group) {
                        $lastGroup = $groupIndex === $identityGroups->count() - 1 && abs($remainingQty - $sliceQty) <= 0.00000001;
                        $salesQty = app(ShipmentDirectSourcePolicy::class)->salesQuantitySlice($rowSalesQty, number_format($baseQty, 8, '.', ''),
                            number_format($group['base_qty'], 8, '.', ''), $allocatedSalesQty, $lastGroup);
                        $allocatedSalesQty = bcadd($allocatedSalesQty, $salesQty, 8);
                        $reserved = $this->reservations->allocateToShipment($parent->id, $group['base_qty'], $shipment->shipment_no, $index.'-'.$parent->id.'-'.$groupIndex);
                        SalesShipmentLine::create([
                        'shipment_id' => $shipment->id,
                        'sales_order_line_id' => $line->id,
                        'sales_order_fulfillment_id' => $fulfillment->id,
                        'inventory_reservation_id' => $reserved->id,
                        'item_id' => $reserved->item_id,
                        'warehouse_id' => $reserved->warehouse_id,
                        'location_id' => $reserved->location_id,
                        'batch_no' => $reserved->batch_no,
                        'unit_id' => $line->item_base_unit_id ?: $line->unit_id,
                        'sales_qty' => $salesQty,
                        'base_qty' => $group['base_qty'],
                        'serial_snapshot' => ['inventory_serial_ids' => $group['serial_ids']] + ($deferred ? ['deferred_serial_selection' => true] : []),
                        'line_status' => $lineStatus,
                        'remark' => $row['remark'] ?? null,
                    ]);
                    }
                    $remainingQty = round($remainingQty - $sliceQty, 8);
                }
                if ($remainingQty > 0.00000001 || $serialsByBalance->flatten(1)->isNotEmpty()) {
                    throw ValidationException::withMessages(['serial_ids' => '发货数量或序列号未能完整匹配订单行的实际库存预留。']);
                }
            }
            InventorySerial::query()->whereIn('id', $usedSerialIds)->update(['serial_status' => 'shipment_reserved', 'reserved_at' => now()]);
            if (!$shipment->lines()->whereNotIn('id', $existingLineIds)->exists()) throw ValidationException::withMessages(['lines' => '发货单至少需要一行有库存预留的订单明细。']);
            $this->syncPackages($shipment, (array) ($payload['packages'] ?? []));
            $this->packing->freezeRequirements($shipment);
            $this->reservations->refreshSalesOrderExecution((int) $shipment->sales_order_id);
            if ($appended) {
                if ($beforeStatus === 'draft') {
                    $shipment->update(['shipment_status' => 'pending_outbound', 'confirmed_at' => $shipment->confirmed_at ?: now(), 'confirmed_by' => $shipment->confirmed_by ?: $operator]);
                } elseif ($beforeStatus === 'shipped') {
                    // 整单已发出的重新打开：还有新明细没发
                    $shipment->update(['shipment_status' => 'partially_shipped']);
                }
                $shipment->increment('business_version');
                $added = $shipment->lines()->whereNotIn('id', $existingLineIds)->count();
                $this->log($shipment, 'append', $beforeStatus, $shipment->fresh()->shipment_status, $operator,
                    "订单已有发货单，追加 {$added} 行明细，等待移至待发区。");
            } else {
                $shipment->update(['shipment_status' => 'pending_outbound', 'confirmed_at' => now(), 'confirmed_by' => $operator]);
                $this->log($shipment, 'create', null, 'pending_outbound', $operator, '创建销售发货单并自动生效，等待移至待发区。');
            }
            $fresh = $shipment->fresh(['lines', 'packages', 'order']);
            $fresh->setAttribute('appended', $appended);
            return $fresh;
        });
    }

    public function confirm(SalesShipment $shipment, string $operator, array $payload, object $actor): SalesShipment
    {
        return $this->mutate('confirm_shipment', $shipment, $payload, $actor, function ($shipment) use ($operator): void {
            abort_if($shipment->order->order_status === 'cancelled', 422, '销售订单已取消，不能确认发货安排。');
            if ($shipment->shipment_status !== 'draft') throw ValidationException::withMessages(['shipment' => '只有草稿发货单可以确认。']);
            if (! $shipment->lines()->where('line_status', 'draft')->exists()) {
                throw ValidationException::withMessages(['shipment' => '尚无已备货的发货明细，请先加入实际库存或完成工单交接。']);
            }
            $shipment->update(['shipment_status' => 'pending_outbound', 'confirmed_at' => now(), 'confirmed_by' => $operator]);
            $shipment->lines()->where('line_status', 'draft')->update(['line_status' => 'pending_outbound']);
            $this->log($shipment, 'confirm', 'draft', 'pending_outbound', $operator, '发货安排已确认，等待移至待发区，尚未正式发货。');
        });
    }

    public function postOutbound(SalesShipment $shipment, string $operator, array $payload, object $actor): SalesShipment
    {
        return $this->mutate('prepare_shipment', $shipment, $payload, $actor, function ($shipment) use ($payload, $actor, $operator): void {
            // 追加到已在待发/部分发出的单上的新明细，也走这一步移至待发区
            // 车间直交只移交接过来的那几行（line_ids），仓库自己加的明细仍由仓库移位
            $onlyLines = array_values(array_filter(array_map('intval', (array) ($payload['line_ids'] ?? []))));
            $pending = $shipment->lines()->where('line_status', 'pending_outbound')->when($onlyLines, fn ($q) => $q->whereIn('id', $onlyLines))
                ->orderBy('id')->lockForUpdate()->get();
            if ($onlyLines && $pending->count() !== count(array_unique($onlyLines))) throw ValidationException::withMessages(['shipment' => '要移至待发区的明细已变化，请刷新后重试。']);
            $before = $shipment->shipment_status;
            if ($before !== 'pending_outbound' && ! (in_array($before, ['prepared', 'partially_shipped'], true) && $pending->isNotEmpty()))
                throw ValidationException::withMessages(['shipment' => '当前发货单没有待移至待发区的明细。']);
            abort_if($shipment->order->order_status === 'cancelled', 422, '销售订单已取消，不能移至待发区。');
            $target = $this->location((int) ($payload['staging_location_id'] ?? 0), 'shipping_staging');
            foreach ($pending as $line) {
                if (! $line->reservation()->where('reservation_status', 'converted_to_shipment')->lockForUpdate()->exists())
                    throw ValidationException::withMessages(['stock' => '本次发货预留已失效，请重新安排后再移至待发区。']);
                if ($line->item?->serialTrackingMode() === 'required' && empty($line->serial_snapshot['inventory_serial_ids']))
                    throw ValidationException::withMessages(['serial_ids' => '请先选择或扫描本次发出的设备序列号后再移至待发区。']);
                app(ShipmentPickSerialService::class)->assertAnonymousCapacity($line);
            }
            $this->packing->freezeRequirements($shipment);
            $picks = app(ShipmentPickTaskService::class);
            $picks->ensureForLines($pending);
            foreach ($pending as $line) {
                $this->inventory->moveSalesShipmentLine($line, (int) $target->id, 'stage', $actor);
                $line->update(['line_status' => 'prepared', 'prepared_at' => now()]);
                $this->packing->resetSerialRound($line);
            }
            $after = $shipment->lines()->where('line_status', 'shipped')->exists() ? 'partially_shipped' : 'prepared';
            $shipment->update(['shipment_status' => $after, 'staged_at' => $shipment->staged_at ?: now()]);
            $picks->completeForStagedLines($shipment, $pending->modelKeys(), (int) $target->id,
                (array) ($payload['companion_employee_ids'] ?? []), $actor);
            $this->packing->appendLinePackages($shipment, $pending->modelKeys(), $actor);
            $this->log($shipment, 'prepare', $before, $after, $operator, ($before === 'pending_outbound' ? '' : "追加的 {$pending->count()} 行明细").'移至待发区并保持库存占用，公司总库存及成本不变。');
        });
    }

    public function dispatch(SalesShipment $shipment, string $operator, array $payload, object $actor): SalesShipment
    {
        return $this->mutate('dispatch_shipment', $shipment, $payload, $actor, function ($shipment) use ($payload, $actor, $operator): void {
            $this->postDispatch($shipment, $operator, $payload, $actor);
        });
    }

    /** 调用方已在工序命令中锁定订单、发货单和当前已审批的申请。 */
    public function dispatchApproved(SalesShipment $shipment, ShipmentOutboundApplication $application, object $actor): ShipmentDispatch
    {
        if ($application->kind !== 'dispatch' || $application->status !== 'approved' || (int) $application->shipment_id !== (int) $shipment->id
            || (int) $application->applicant_legacy_id !== (int) $actor->legacy_id) {
            throw ValidationException::withMessages(['shipment' => '只有申请人可以确认本单已经审核通过的发货申请。']);
        }
        $dispatch = $this->postDispatch($shipment, $application->applicant_name,
            $application->only(['package_ids', 'delivery_mode', 'carrier_name', 'tracking_no']), $actor, $application);
        $this->reservations->refreshSalesOrderExecution((int) $shipment->sales_order_id);
        $shipment->increment('business_version');

        return $dispatch;
    }

    /** 调用方已锁定发货单并验证作业参与人。 */
    public function dispatchFromPacking(SalesShipment $shipment, array $payload, object $actor): ShipmentDispatch
    {
        $dispatch = $this->postDispatch($shipment, $actor->nickname ?: $actor->username, $payload, $actor);
        $this->reservations->refreshSalesOrderExecution((int) $shipment->sales_order_id);
        $shipment->increment('business_version');

        return $dispatch;
    }

    /** 在已锁定发货单的命令事务中补录实际批次的运单。 */
    public function recordTracking(SalesShipment $shipment, ShipmentDispatch $batch, string $tracking, string $operator): void
    {
        $tracking = trim($tracking);
        if ($batch->delivery_mode !== 'dispatch' || $tracking === '') throw ValidationException::withMessages(['tracking_no' => '请选择物流发货批次并填写运单号。']);
        if ($batch->tracking_no === $tracking) return;
        if ($batch->tracking_no !== null && $batch->tracking_no !== '') throw ValidationException::withMessages(['tracking_no' => '该批次已登记运单号，请刷新核对。']);
        $batch->update(['tracking_no' => $tracking]);
        $shipment->packages()->whereIn('id', $batch->package_ids)->update(['tracking_no' => $tracking]);
        $shipment->increment('business_version');
        $this->log($shipment, 'add_tracking', $shipment->shipment_status, $shipment->shipment_status, $operator, "批次 {$batch->dispatch_no} 补录运单号 {$tracking}");
    }

    public function dispatchSelection(SalesShipment $shipment, array $packageIds, bool $lock = true): array
    {
        if (! in_array($shipment->shipment_status, ['prepared', 'partially_shipped', 'outbound_posted'], true)) throw ValidationException::withMessages(['shipment' => '只有待发货的包裹可以申请或确认发货。']);
        $packages = $shipment->packages()->whereIn('id', $packageIds)->whereNotIn('package_status', ['shipped', 'cancelled'])
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        if ($packageIds === [] || $packages->count() !== count($packageIds)) throw ValidationException::withMessages(['package_ids' => '请选择本单尚未发货的真实包裹。']);
        $this->packing->assertReady($shipment, $packageIds);
        app(ShipmentPackingKittingService::class)->assertDispatchReady($shipment, $packageIds);
        $contents = $shipment->packingContents()->current()->whereIn('package_id', $packageIds)->get()->groupBy('shipment_line_id');
        $lines = $shipment->lines()->whereIn('id', $contents->keys())->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        if ($lines->isEmpty()) throw ValidationException::withMessages(['package_ids' => '包裹没有可发货的产品明细。']);
        foreach ($lines as $line) {
            $quantity = $contents[$line->id]->reduce(fn (string $sum, $content) => bcadd($sum, (string) $content->base_qty, 8), '0');
            if (in_array($line->line_status, ['shipped', 'replaced', 'repair', 'cancelled'], true)
                || bccomp($quantity, (string) $line->base_qty, 8) !== 0) {
                throw ValidationException::withMessages(['package_ids' => '所选包裹必须完整覆盖对应发货明细，返修、换出或已发设备不能发货。']);
            }
        }

        return [$packages, $lines];
    }

    private function postDispatch(SalesShipment $shipment, string $operator, array $payload, object $actor, ?ShipmentOutboundApplication $application = null): ShipmentDispatch
    {
        $this->fundingGates->assertCanShip($shipment->sales_order_id);
        $packageIds = array_values(array_unique(array_map('intval', $payload['package_ids'] ?? [])));
        $mode = $payload['delivery_mode'] ?? '';
        if (! in_array($mode, ['dispatch', 'pickup'], true)) throw ValidationException::withMessages(['delivery_mode' => '请选择发货或客户提货。']);
        $outbound = app(ShipmentOutboundApplicationService::class);
        [$packages, $lines] = $this->dispatchSelection($shipment, $packageIds);
        if (! $application) $outbound->withdrawLegacyDispatch($shipment, $packageIds, $actor);
        if (array_intersect($packageIds, $outbound->openDispatchPackageIds((int) $shipment->id, $application?->id)) !== []) {
            throw ValidationException::withMessages(['package_ids' => '所选包裹已有出库申请，请由车间申请人按审核结果确认发货。']);
        }
        if ($application) $outbound->assertDispatchSnapshot($application, $lines);
        $lineIds = $lines->pluck('id')->map('intval')->all();
        // 旧单已经扣库的事实只认真实过账，状态本身不是免扣库凭证。
        $legacy = DB::table('erp_inventory_transactions')->where('source_type', 'sales_shipment')->where('source_id', $shipment->id)
            ->where('transaction_type', 'sales_shipment_outbound')->where('posting_status', 'posted')->first();
        if ($shipment->shipment_status === 'outbound_posted' && ! $legacy) throw ValidationException::withMessages(['shipment' => '历史发货单缺少真实销售出库事实，不能跳过库存记账。']);
        if ($legacy) foreach ($lines as $line) {
            $proof = DB::table('erp_inventory_transaction_items')->where('transaction_id', $legacy->id)->where('source_type', 'sales_shipment')
                ->where('source_id', $shipment->id)->where('source_item_id', $line->id)->where('item_id', $line->item_id)
                ->where('warehouse_id', $line->warehouse_id)->where('location_id', $line->location_id)->where('batch_no', $line->batch_no)
                ->where('change_qty', bcsub('0', (string) $line->base_qty, 8))->exists();
            if (! $proof) throw ValidationException::withMessages(['shipment' => '历史销售出库与本次所选明细不符，不能免记库存。']);
        }
        // 这次选中的包裹共用一个快递公司和运单号（海运填柜号），填一次即可
        $carrier = trim((string) ($payload['carrier_name'] ?? '')) ?: null;
        $tracking = trim((string) ($payload['tracking_no'] ?? '')) ?: null;
        $dispatch = ShipmentDispatch::create(['dispatch_no' => $this->numbers->next('shipment_dispatch', 'DSP'), 'shipment_id' => $shipment->id,
            'delivery_mode' => $mode, 'carrier_name' => $carrier, 'tracking_no' => $tracking, 'package_ids' => $packageIds, 'shipment_line_ids' => $lineIds,
            'operator_legacy_id' => (int) $actor->legacy_id, 'operator_name' => $operator, 'dispatched_at' => now()]);
        $transaction = $legacy ?: $this->inventory->postSalesShipmentDispatch($dispatch, $shipment, $lineIds, $actor);
        $dispatch->update(['inventory_transaction_id' => $transaction->id]);
        // 半成品单独销售：发货冻结其当前默认 BOM 的节点提成（步骤 1 解析）与下位置整套提成；整机行留空（走产出工单的计划）。
        $semiService = app(\App\Services\Erp\BomPositionPerformanceService::class);
        $matcher = app(\App\Services\Erp\BomMatcher::class);
        foreach ($lines as $line) {
            $update = ['line_status' => 'shipped', 'dispatched_at' => now()];
            $itemType = \Illuminate\Support\Facades\DB::table('erp_items')->where('id', $line->item_id)->value('item_type');
            if ($itemType === 'semi_finished') {
                $match = $matcher->match(null, null, (int) $line->item_id, null);
                $bom = ($match['status'] ?? null) === 'matched' ? \App\Models\Erp\Bom::query()->find($match['bom_id']) : null;
                // 无默认 BOM 也明确冻结为单独销售缺配置，统计不能回退生产时的旧比例。
                $update['performance_plan'] = $bom ? $semiService->freezeAloneSale($bom)
                    : ['source' => 'alone_sale', 'bom_id' => null, 'bom_no' => null, 'own_nodes' => [], 'positions' => [], 'frozen_at' => now()->toDateTimeString()];
            }
            $line->update($update);
        }
        // 本次填的快递公司、运单号同时记到这次发出的每个包裹上
        $shipment->packages()->whereIn('id', $packageIds)->update(array_merge(['package_status' => 'shipped'], array_filter(['carrier_name' => $carrier, 'tracking_no' => $tracking])));
        $remaining = $shipment->lines()->whereNotIn('line_status', ['shipped', 'replaced', 'cancelled'])->exists();
        $before = $shipment->shipment_status;
        $shipment->update(['shipment_status' => $remaining ? 'partially_shipped' : 'shipped', 'delivery_mode' => $mode,
            'shipped_at' => now(), 'outbound_posted_at' => $shipment->outbound_posted_at ?: now(), 'outbound_posted_by' => $operator]);
        $this->orderStates->handle(SalesOrderStateCoordinator::SHIPMENT_CHANGED, (int) $shipment->sales_order_id);
        $this->log($shipment, 'dispatch', $before, $shipment->shipment_status, $operator, ($mode === 'pickup' ? '客户已提货' : '物流已发货').'，批次 '.$dispatch->dispatch_no
            .'，'.$packages->count().' 个包裹'.($carrier || $tracking ? '，'.trim(($carrier ?? '').' '.($tracking ?? '')) : '').'；正式出库 '.$transaction->transaction_no);
        return $dispatch;
    }

    /** 只同步未发货单的收货信息；调用方已锁订单并校验没有实发事实。 */
    public function syncReceiverForOrderChange(SalesOrder $order, string $operator): void
    {
        foreach ($order->shipments()->whereIn('shipment_status', ['draft', 'pending_outbound', 'prepared'])->orderBy('id')->lockForUpdate()->get() as $shipment) {
            $shipment->receiver_snapshot = $order->shipping_address_snapshot;
            if (! $shipment->isDirty('receiver_snapshot')) continue;
            $shipment->business_version = (int) $shipment->business_version + 1;
            $shipment->save();
            $this->log($shipment, 'order_receiver_changed', $shipment->shipment_status, $shipment->shipment_status, $operator, '订单收货信息变更，同步未发货单收货信息。');
        }
    }

    /** 订单变更生效前撤销旧待发安排；调用方已锁订单，并与订单变更处于同一事务。 */
    public function cancelForOrderChange(SalesOrder $order, string $operator, ?object $actor, ?array $lineIds = null, ?array $inventorySerialIds = null, ?array $shipmentLineIds = null): void
    {
        $selectedLines = $shipmentLineIds ?? ($inventorySerialIds === null ? null : SalesShipmentLine::query()->whereHas('shipment', fn ($q) => $q->where('sales_order_id', $order->id))
            ->where(function ($q) use ($inventorySerialIds) {
                foreach ($inventorySerialIds as $serialId) $q->orWhereJsonContains('serial_snapshot->inventory_serial_ids', (int) $serialId);
                if (!$inventorySerialIds) $q->whereRaw('1=0');
            })->pluck('id')->all());
        $shipments = $order->shipments()->whereIn('shipment_status', ['draft', 'pending_outbound', 'prepared', 'partially_shipped'])
            ->whereHas('lines', fn ($lines) => $lines->current()->where('line_status', '!=', 'shipped')->when($lineIds !== null, fn ($query) => $query->whereIn('sales_order_line_id', $lineIds))
                ->when($selectedLines !== null, fn ($q) => $q->whereIn('id', $selectedLines)))
            ->orderBy('id')->lockForUpdate()->get();
        if ($shipments->isEmpty()) return;
        if (! $actor || ! ($actor->legacy_id ?? null)) throw ValidationException::withMessages(['operator' => '撤销旧发货安排需要有效的变更操作者。']);
        foreach ($shipments as $shipment) {
            $reason = '订单商品变更生效，撤销对应商品待发安排，需按新订单重新安排。';
            $this->mutate('cancel_order_shipment_lines', $shipment, [
                'expected_version' => (int) $shipment->business_version,
                'client_command_id' => 'order-change-'.$order->id.'-'.$order->business_version.'-'.$shipment->id.'-'.$shipment->business_version,
                'sales_order_line_ids' => $lineIds,
                'inventory_serial_ids' => $inventorySerialIds,
                'shipment_line_ids' => $shipmentLineIds,
            ], $actor, function ($locked) use ($lineIds, $selectedLines, $inventorySerialIds, $reason, $operator, $actor): void {
                $lines = $locked->lines()->current()->where('line_status', '!=', 'shipped')->when($lineIds !== null, fn ($query) => $query->whereIn('sales_order_line_id', $lineIds))
                    ->when($selectedLines !== null, fn ($q) => $q->whereIn('id', $selectedLines))
                    ->orderBy('id')->lockForUpdate()->get();
                if ($lines->isEmpty()) return;
                if (SalesOrderFulfillmentPolicy::shippedLines()->whereIn('id', $lines->pluck('id'))->exists())
                    throw ValidationException::withMessages(['shipment' => '本次待发范围已经正式销售出库，请刷新订单后重新选择剩余未发部分。']);
                app(ShipmentPickTaskService::class)->cancelForLines($lines->modelKeys());
                foreach ($lines as $line) {
                    if ($inventorySerialIds !== null && array_diff((array) ($line->serial_snapshot['inventory_serial_ids'] ?? []), $inventorySerialIds))
                        throw ValidationException::withMessages(['production_unit_selections' => '所选编号与其他设备合在一笔旧待发明细中，请先拆开或撤回该笔安排，不能一起撤销其他设备。']);
                    if ($line->line_status === 'repair') {
                        $this->reservations->releaseShipmentReservation((int) $line->inventory_reservation_id, '订单商品变更，失败设备保留返修：'.$reason);
                    } else {
                        if ($line->prepared_at) $this->inventory->moveSalesShipmentLine($line, (int) data_get($line->preparation_snapshot, 'location_id'), 'return', $actor);
                        $this->reservations->restoreShipmentReservationToOrder([(int) $line->inventory_reservation_id], $reason);
                        InventorySerial::query()->whereIn('id', $line->serial_snapshot['inventory_serial_ids'] ?? [])->where('serial_status', '!=', 'repair')
                            ->update(['serial_status' => 'available', 'reserved_at' => null]);
                    }
                    $line->update(['line_status' => 'cancelled']);
                }
                // 同一事务内只撤销涉及的作业；共享作业的冻结成员和已发生工时、耗料仍保留。
                $this->packing->cancelOrderLines($locked, $lines->pluck('id')->map('intval')->all(), $actor);
                $before = $locked->shipment_status;
                if (! $locked->lines()->current()->exists()) {
                    $locked->update(['shipment_status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason]);
                    $locked->packages()->where('package_status', '!=', 'shipped')->update(['package_status' => 'cancelled']);
                } elseif (!$locked->lines()->current()->where('line_status', '!=', 'shipped')->exists()) {
                    $locked->update(['shipment_status' => 'shipped']);
                }
                $this->log($locked, 'cancel_order_lines', $before, $locked->shipment_status, $operator,
                    $reason.'销售商品行：'.$lines->pluck('sales_order_line_id')->unique()->implode('、').'；发货明细：'.$lines->pluck('id')->implode('、'));
            });
        }
    }

    public function cancel(SalesShipment $shipment, string $reason, string $operator, array $payload, object $actor): SalesShipment
    {
        return $this->mutate('cancel_shipment', $shipment, $payload, $actor, function ($shipment) use ($reason, $operator, $actor): void {
            if (! in_array($shipment->shipment_status, ['draft', 'pending_outbound', 'prepared'], true)) {
                throw ValidationException::withMessages(['shipment' => '已经正式出库或部分发货的单据不能整单取消。']);
            }
            if ($shipment->packingOperations()->whereHas('laborSessions', fn ($q) => $q->where('status', 'ACTIVE'))->exists()) throw ValidationException::withMessages(['shipment' => '请参与人员先暂停本人工时，再取消待发准备。']);
            $pickLineIds = $shipment->lines()->current()->pluck('id')->all();
            app(ShipmentPickTaskService::class)->assertCanCancel($pickLineIds);
            app(ShipmentPickTaskService::class)->cancelForLines($pickLineIds);
            foreach ($shipment->lines()->current()->orderBy('id')->lockForUpdate()->get() as $line) {
                if ($line->line_status === 'repair') {
                    $this->reservations->releaseShipmentReservation((int) $line->inventory_reservation_id, '取消发货，失败设备保留返修：'.$reason);
                    continue;
                }
                if ($line->prepared_at) $this->inventory->moveSalesShipmentLine($line, (int) data_get($line->preparation_snapshot, 'location_id'), 'return', $actor);
                $this->reservations->restoreShipmentReservationToOrder([(int) $line->inventory_reservation_id], '发货单取消，恢复原订单库存锁定：'.$reason);
                InventorySerial::query()->whereIn('id', $line->serial_snapshot['inventory_serial_ids'] ?? [])->where('serial_status', '!=', 'repair')->update(['serial_status' => 'available', 'reserved_at' => null]);
            }
            $before = $shipment->shipment_status;
            $shipment->update(['shipment_status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason]);
            $shipment->lines()->current()->where('line_status', '!=', 'repair')->update(['line_status' => 'cancelled']);
            $shipment->packages()->where('package_status', '!=', 'shipped')->update(['package_status' => 'cancelled']);
            $shipment->packingOperations()->where('status', '!=', 'COMPLETED')->update(['status' => 'CANCELLED']);
            app(ShipmentOutboundApplicationService::class)->withdrawForShipmentChange($shipment, $actor, $reason);
            $this->log($shipment, 'cancel', $before, 'cancelled', $operator, $reason);
        });
    }

    /**
     * 部分发货后取消剩余未发：未发明细按整单取消的方式退位、恢复订单占用并释放序列号，
     * 已发部分保持不变；发货单收口为已发货，订单交付状态由协调器按实发重算。
     */
    public function cancelRemaining(SalesShipment $shipment, string $reason, string $operator, array $payload, object $actor): SalesShipment
    {
        return $this->mutate('cancel_shipment_remaining', $shipment, $payload, $actor, function ($shipment) use ($reason, $operator, $actor): void {
            if ($shipment->shipment_status !== 'partially_shipped') {
                throw ValidationException::withMessages(['shipment' => '只有部分发货的发货单可以取消剩余未发；未发货的单据请直接取消。']);
            }
            if ($shipment->packingOperations()->whereHas('laborSessions', fn ($q) => $q->where('status', 'ACTIVE'))->exists()) throw ValidationException::withMessages(['shipment' => '请参与人员先暂停本人工时，再取消剩余未发。']);
            $lines = $shipment->lines()->whereNotIn('line_status', ['shipped', 'replaced', 'cancelled'])->orderBy('id')->lockForUpdate()->get();
            if ($lines->isEmpty()) throw ValidationException::withMessages(['shipment' => '发货单没有剩余未发明细。']);
            app(ShipmentPickTaskService::class)->assertCanCancel($lines->modelKeys());
            app(ShipmentPickTaskService::class)->cancelForLines($lines->modelKeys());
            $cancelled = 0;
            foreach ($lines as $line) {
                if ($line->line_status === 'repair') {
                    $this->reservations->releaseShipmentReservation((int) $line->inventory_reservation_id, '取消剩余未发，失败设备保留返修：'.$reason);
                    continue;
                }
                if ($line->prepared_at) $this->inventory->moveSalesShipmentLine($line, (int) data_get($line->preparation_snapshot, 'location_id'), 'return', $actor);
                $this->reservations->restoreShipmentReservationToOrder([(int) $line->inventory_reservation_id], '取消剩余未发，恢复原订单库存锁定：'.$reason);
                InventorySerial::query()->whereIn('id', $line->serial_snapshot['inventory_serial_ids'] ?? [])->where('serial_status', '!=', 'repair')->update(['serial_status' => 'available', 'reserved_at' => null]);
                $line->update(['line_status' => 'cancelled']);
                $cancelled++;
            }
            $shipment->packages()->where('package_status', '!=', 'shipped')->update(['package_status' => 'cancelled']);
            $shipment->packingOperations()->where('status', '!=', 'COMPLETED')->update(['status' => 'CANCELLED']);
            app(ShipmentOutboundApplicationService::class)->withdrawForShipmentChange($shipment, $actor, $reason);
            $shipment->update(['shipment_status' => 'shipped', 'cancel_reason' => $reason]);
            $this->orderStates->handle(SalesOrderStateCoordinator::SHIPMENT_CHANGED, (int) $shipment->sales_order_id);
            $this->log($shipment, 'cancel_remaining', 'partially_shipped', 'shipped', $operator, "取消剩余未发 {$cancelled} 行：{$reason}");
        });
    }

    private function mutate(string $action, SalesShipment $shipment, array $payload, object $actor, \Closure $mutation): SalesShipment
    {
        $response = $this->commands->run($action, (int) $shipment->id, $payload, $actor, function ($locked) use ($payload, $mutation): array {
            if ((int) ($payload['expected_version'] ?? 0) !== (int) $locked->business_version) throw ValidationException::withMessages(['expected_version' => '发货单已变化，请刷新后重试。']);
            $mutation($locked);
            $this->reservations->refreshSalesOrderExecution((int) $locked->sales_order_id);
            $locked->increment('business_version');
            return ['shipment_id' => (int) $locked->id, 'business_version' => (int) $locked->business_version];
        });
        return SalesShipment::with(['lines', 'packages', 'dispatches'])->findOrFail($response['shipment_id']);
    }

    private function location(int $id, string $purpose): \App\Models\Erp\Location
    {
        $location = \App\Models\Erp\Location::query()->whereKey($id)->where('location_purpose', $purpose)
            ->whereIn('status', ['enabled', 'active'])->whereHas('warehouse', fn ($q) => $q->whereIn('status', ['enabled', 'active']))->first();
        if (! $location) {
            $label = ['repair' => '返修区', 'finished' => '成品', 'shipping_staging' => '发货待发区'][$purpose] ?? $purpose;
            throw ValidationException::withMessages(['location_id' => "所选库位不是已启用的{$label}库位，请重新选择{$label}用途的库位。"]);
        }
        return $location;
    }

    public function deleteDraft(SalesShipment $shipment): void
    {
        DB::transaction(function () use ($shipment): void {
            SalesOrder::query()->whereKey($shipment->sales_order_id)->lockForUpdate()->firstOrFail();
            $shipment = SalesShipment::query()->with('lines')->lockForUpdate()->findOrFail($shipment->id);
            if ($shipment->shipment_status !== 'draft' || $shipment->confirmed_at !== null) {
                throw ValidationException::withMessages(['shipment' => '只有从未确认、未出库的销售发货草稿可以删除。']);
            }
            if ($shipment->lines()->where('line_status', 'cancelled')->exists()) {
                throw ValidationException::withMessages(['shipment' => '该草稿已有订单变更撤销记录，请取消发货单并保留追溯。']);
            }
            $this->packing->assertCanCancel($shipment);
            if (DB::table('erp_inventory_transactions')
                ->where('source_type', 'sales_shipment')->where('source_id', $shipment->id)->exists()) {
                throw ValidationException::withMessages(['shipment' => '该发货单已产生库存流水，不能删除；请走取消、退货或红冲流程。']);
            }
            if (DB::table('erp_sales_return_cost_allocations')->where('sales_shipment_id', $shipment->id)->exists()) {
                throw ValidationException::withMessages(['shipment' => '该发货单已被销售退货成本追溯引用，不能删除。']);
            }

            $reservationIds = $shipment->lines->pluck('inventory_reservation_id')->filter()->map(fn ($id) => (int) $id)->all();
            $this->reservations->restoreShipmentReservationToOrder($reservationIds, '删除未确认的发货草稿，恢复原销售订单库存锁定');
            $serialIds = $shipment->lines->flatMap(fn ($line) => $line->serial_snapshot['inventory_serial_ids'] ?? [])->all();
            InventorySerial::query()->whereIn('id', $serialIds)->where('serial_status', 'shipment_reserved')->update(['serial_status' => 'available', 'reserved_at' => null]);
            \App\Models\Erp\ShipmentSerialResult::query()->where('shipment_id', $shipment->id)->delete();
            $shipment->delete();

            // 分拆出的发货预留已把数量归还父预留，可清理该临时行；若原预留
            // 是就地恢复为 active，则必须保留，继续作为销售订单库存锁定事实。
            InventoryReservation::query()->whereIn('id', $reservationIds)
                ->where('reservation_status', 'returned_to_order')->delete();
            $this->reservations->refreshSalesOrderExecution((int) $shipment->sales_order_id);
        }, 5);
    }

    private function syncPackages(SalesShipment $shipment, array $packages): void
    {
        $offset = $packages ? $shipment->packages()->count() : 0;
        foreach (array_values($packages) as $index => $package) {
            SalesShipmentPackage::create([
                'shipment_id' => $shipment->id,
                'package_no' => $package['package_no'] ?? ($shipment->shipment_no.'-'.str_pad((string) ($offset + $index + 1), 2, '0', STR_PAD_LEFT)),
                'weight' => $package['weight'] ?? null,
                'volume' => $package['volume'] ?? null,
                'carrier_name' => $package['carrier_name'] ?? $shipment->carrier_name_snapshot,
                'tracking_no' => $package['tracking_no'] ?? $shipment->tracking_no,
                'freight_amount' => $package['freight_amount'] ?? 0,
                'remark' => $package['remark'] ?? null,
            ]);
        }
    }

    private function log(SalesShipment $shipment, string $action, ?string $before, ?string $after, string $operator, string $content): void
    {
        SalesShipmentLog::create(['shipment_id' => $shipment->id, 'action' => $action, 'before_status' => $before, 'after_status' => $after, 'operator' => $operator, 'content' => $content]);
    }
}
