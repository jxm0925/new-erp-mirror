<?php

namespace App\Services\Erp;

use App\Models\Erp\InventoryBalance;
use App\Models\Erp\InventoryReservation;
use App\Models\Erp\InventorySerial;
use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\ShipmentPickTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 待拣配只锁数量；现场选定真实设备后才冻结来源。调用写方法须持有订单、发货单锁。 */
final class ShipmentPickSerialService
{
    public function __construct(private readonly InventoryAvailabilityService $availability, private readonly InventoryReservationService $reservations) {}

    public function projection(SalesShipmentLine $line): array
    {
        $mode = $line->item?->serialTrackingMode() ?? 'none';
        $candidates = [];
        if ($mode !== 'none' && empty($line->serial_snapshot['inventory_serial_ids'])) {
            $candidates = $this->candidateQuery($line)->orderBy('id')
                ->get(['id', 'serial_no', 'batch_no', 'warehouse_id', 'location_id'])->toArray();
        }
        return ['serial_tracking_mode' => $mode, 'requires_serial_scan' => $mode === 'required', 'candidate_serials' => $candidates];
    }

    public function needsSelection(SalesShipmentLine $line): bool
    {
        return $line->line_status === 'pending_outbound' && empty($line->serial_snapshot['inventory_serial_ids'])
            && ($line->item?->serialTrackingMode() === 'required'
                || ($line->item?->serialTrackingMode() === 'optional' && ! empty($line->serial_snapshot['deferred_serial_selection'])));
    }

    public function candidates(SalesShipmentLine $line, array $filters, object $actor): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $warehouses = \App\Services\Erp\Inventory\InventoryTransferService::warehouseIds($actor);
        abort_unless($warehouses === null || in_array((int) $line->warehouse_id, $warehouses, true), 403, '发货明细不在当前账号的仓库范围内。');
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        return $this->candidateQuery($line)
            ->when($warehouses !== null, fn ($q) => $q->whereIn('warehouse_id', $warehouses))
            ->when($keyword !== '', fn ($q) => $q->where('serial_no', 'like', '%'.$keyword.'%'))
            ->orderBy('id')->paginate((int) ($filters['per_page'] ?? 10), ['id', 'serial_no', 'batch_no', 'warehouse_id', 'location_id']);
    }

    private function candidateQuery(SalesShipmentLine $line): \Illuminate\Database\Eloquent\Builder
    {
        $query = InventorySerial::query()->where('item_id', $line->item_id)->where('serial_status', 'available');
        if ($line->line_status !== 'pending_outbound' || ($line->item?->serialTrackingMode() ?? 'none') === 'none'
            || ! empty($line->serial_snapshot['inventory_serial_ids'])) return $query->whereRaw('1 = 0');
        $held = $this->orderReservations($line)->get()->groupBy('inventory_balance_id');
        $balances = $this->availability->outboundBalanceQuery([(int) $line->item_id])->get()
            ->filter(fn ($balance) => (int) $balance->unit_id === (int) $line->unit_id
                && $this->availability->availableForOutbound($balance, (float) $held->get($balance->id, collect())->sum('reserved_qty')) >= 1);
        return $query->whereIn('inventory_balance_id', $balances->modelKeys());
    }

    private function orderReservations(SalesShipmentLine $line)
    {
        return InventoryReservation::query()->where('source_type', InventoryReservation::SOURCE_SALES_ORDER)
            ->where('source_order_id', $line->shipment->sales_order_id)->where('source_order_line_id', $line->sales_order_line_id)
            ->where('item_id', $line->item_id)->where('reserved_qty', '>', 0)
            ->where(fn ($q) => $q->where('reservation_status', 'active')
                ->orWhere(fn ($own) => $own->whereKey($line->inventory_reservation_id)->where('reservation_status', 'converted_to_shipment')));
    }

    private function serialIds(array $input): array
    {
        $ids = array_map('intval', $input['picked_serial_ids'] ?? []);
        $nos = array_values(array_unique(array_map('trim', $input['picked_serial_nos'] ?? [])));
        if ($nos !== []) {
            $found = InventorySerial::query()->whereIn('serial_no', $nos)->pluck('id', 'serial_no');
            if ($found->count() !== count($nos)) $this->fail('扫描的设备序列号不存在，请核对后重试。');
            $ids = array_merge($ids, $found->map(fn ($id) => (int) $id)->values()->all());
        }
        return array_values(array_unique($ids));
    }

    /** 返回实际移库明细；旧可选 SN 数量行在选码时拆为逐台行，数量和销售尾差守恒。 */
    public function bind(SalesShipment $shipment, array $lineIds, array $payload, object $actor): array
    {
        if (DB::transactionLevel() < 1) throw new \LogicException('Serial picking requires the shipment command transaction.');
        $lines = $shipment->lines()->whereIn('id', $lineIds)->orderBy('id')->lockForUpdate()->get();
        if ($lines->count() !== count($lineIds) || $lines->contains(fn ($line) => $line->line_status !== 'pending_outbound'))
            $this->fail('待拣配明细已变化，请刷新后重试。');
        $mapped = [];
        foreach ($payload['line_serials'] ?? [] as $row) {
            $id = (int) $row['shipment_line_id'];
            if (! in_array($id, $lineIds, true) || isset($mapped[$id])) $this->fail('扫码明细必须属于本次拣配且不能重复。');
            $mapped[$id] = $this->serialIds($row);
        }
        $pool = $this->serialIds($payload);
        $allIds = array_merge($pool, ...array_values($mapped));
        if (count($allIds) !== count(array_unique($allIds))) $this->fail('同一设备不能重复分配给多个发货明细。');

        // 与库存移位保持预留→余额→设备锁序；先锁所有候选余额，避免跨批次反向换码。
        $reservations = InventoryReservation::query()->where('source_type', InventoryReservation::SOURCE_SALES_ORDER)
            ->where('source_order_id', $shipment->sales_order_id)->whereIn('source_order_line_id', $lines->pluck('sales_order_line_id'))
            ->whereIn('reservation_status', ['active', 'converted_to_shipment'])->orderBy('id')->lockForUpdate()->get();
        $balanceIds = $reservations->pluck('inventory_balance_id')->merge(InventorySerial::query()->whereIn('id', $allIds)->pluck('inventory_balance_id'))->unique()->all();
        InventoryBalance::query()->whereIn('id', $balanceIds)->orderBy('id')->lockForUpdate()->get();
        $serials = InventorySerial::query()->whereIn('id', $allIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($serials->count() !== count($allIds) || $serials->contains(fn ($sn) => ! in_array((int) $sn->inventory_balance_id, array_map('intval', $balanceIds), true)))
            $this->fail('设备库存位置已变化，请重新扫码。');

        $resultIds = [];
        foreach ($lines as $line) {
            $mode = $line->item?->serialTrackingMode() ?? 'none';
            $bound = array_map('intval', $line->serial_snapshot['inventory_serial_ids'] ?? []);
            $ids = $mapped[$line->id] ?? [];
            if (! isset($mapped[$line->id]) && $mode !== 'none') {
                $ids = array_values(array_filter($pool, fn ($id) => (int) $serials[$id]->item_id === (int) $line->item_id
                    && ($bound === [] || in_array($id, $bound, true))));
                $ids = array_slice($ids, 0, (int) floor((float) $line->base_qty));
                $pool = array_values(array_diff($pool, $ids));
            }
            if ($bound !== []) {
                if ($ids !== [] && (array_diff($ids, $bound) || array_diff($bound, $ids))) $this->fail('已绑定的设备与本次扫码不一致，请核对原发货明细。');
                $resultIds[] = (int) $line->id;
                continue;
            }
            if ($mode === 'none' && $ids !== []) $this->fail('当前物料未启用序列号管理。');
            if (count($ids) > (float) $line->base_qty || ($mode === 'required' && count($ids) !== (int) $line->base_qty))
                $this->fail('请先选择或扫描本次发出的设备序列号后再移至待发区。');
            if ($ids === []) { $resultIds[] = (int) $line->id; continue; }
            foreach ($ids as $id) {
                if ((int) $serials[$id]->item_id !== (int) $line->item_id || $serials[$id]->serial_status !== 'available')
                    $this->fail('所扫设备必须是同物料且当前可用的序列号。');
            }
            if ($shipment->packingContents()->current()->where('shipment_line_id', $line->id)->exists())
                $this->fail('该明细已配置包裹，请先撤回未开工的包裹配置再选设备。');
            $pieces = $this->splitForSerials($line, count($ids), (string) $payload['client_command_id']);
            foreach ($pieces as $index => $piece) {
                $resultIds[] = (int) $piece->id;
                if (! isset($ids[$index])) continue;
                $serial = $serials[$ids[$index]];
                $old = $piece->reservation()->lockForUpdate()->firstOrFail();
                if ($old->reservation_status !== 'converted_to_shipment' || bccomp((string) $old->reserved_qty, (string) $piece->base_qty, 8) !== 0)
                    $this->fail('本次发货预留已失效，请刷新后重新安排。');
                $balance = $this->availability->outboundBalanceQuery([(int) $piece->item_id])
                    ->where('erp_inventory_balances.id', $serial->inventory_balance_id)->lockForUpdate()->first();
                $held = $this->orderReservations($piece)->where('inventory_balance_id', $serial->inventory_balance_id)->orderBy('id')->lockForUpdate()->get()->sum('reserved_qty');
                if (! $balance || (int) $balance->unit_id !== (int) $piece->unit_id || $this->availability->availableForOutbound($balance, (float) $held) < 1)
                    $this->fail('所扫设备所在批次或库位不可出库，或可用库存不足一台。');
                if ((int) $serial->warehouse_id !== (int) $balance->warehouse_id || (int) $serial->location_id !== (int) $balance->location_id
                    || (string) $serial->batch_no !== (string) $balance->batch_no) $this->fail('所扫设备的序列号与库存余额批次、库位不一致，请先核对库存。');
                if ((int) $old->inventory_balance_id !== (int) $balance->id) {
                    $replacement = $this->reservations->reservePickedReplacement($piece, $balance, $payload['client_command_id'].':pick:'.$piece->id);
                    $piece->fill(['inventory_reservation_id' => $replacement->id, 'warehouse_id' => $balance->warehouse_id,
                        'location_id' => $balance->location_id, 'batch_no' => $balance->batch_no]);
                    DB::table('erp_sales_shipment_logs')->insert(['shipment_id' => $shipment->id, 'action' => 'pick_serial_source',
                        'operator' => $actor->nickname ?: $actor->username,
                        'content' => '发货明细 '.$piece->id.' 扫码选择 '.$serial->serial_no.'，预留 '.$old->id.' → '.$replacement->id,
                        'created_at' => now(), 'updated_at' => now()]);
                }
                $piece->fill(['serial_snapshot' => ['inventory_serial_ids' => [(int) $serial->id]],
                    'packing_source_snapshot' => null, 'packing_routing_snapshot' => null])->save();
                ShipmentPickTask::query()->where('shipment_line_id', $piece->id)->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
                    ->update(['warehouse_id' => $piece->warehouse_id, 'source_location_id' => $piece->location_id,
                        'planned_base_qty' => $piece->base_qty, 'business_version' => DB::raw('business_version + 1')]);
                $serial->update(['serial_status' => 'shipment_reserved', 'reserved_at' => now()]);
            }
        }
        if ($pool !== []) $this->fail('部分扫描设备未匹配到本次拣配明细，请核对物料与数量。');
        app(ShipmentPackingApplicationService::class)->freezeRequirements($shipment);
        return $resultIds;
    }

    private function splitForSerials(SalesShipmentLine $line, int $count, string $command): array
    {
        if (bccomp((string) $line->base_qty, '1', 8) === 0) return [$line];
        $reservation = $line->reservation()->lockForUpdate()->firstOrFail();
        if ($reservation->reservation_status !== 'converted_to_shipment' || bccomp((string) $reservation->reserved_qty, (string) $line->base_qty, 8) !== 0)
            $this->fail('发货占用数量已变化，请刷新后重试。');
        $quantities = array_fill(0, $count, '1');
        $remaining = bcsub((string) $line->base_qty, (string) $count, 8);
        if (bccomp($remaining, '0', 8) > 0) $quantities[] = $remaining;
        $salesTotal = (string) $line->sales_qty; $baseTotal = (string) $line->base_qty; $usedSales = '0'; $pieces = [];
        foreach ($quantities as $index => $qty) {
            $piece = $index === 0 ? $line : $line->replicate();
            $hold = $index === 0 ? $reservation : $reservation->replicate();
            if ($index > 0) $hold->idempotency_key = 'pick_split:'.$line->id.':'.$index.':'.hash('sha256', $command);
            $hold->fill(['reserved_qty' => $qty])->save();
            $sales = app(ShipmentDirectSourcePolicy::class)->salesQuantitySlice($salesTotal, $baseTotal, $qty, $usedSales, $index === count($quantities) - 1);
            $usedSales = bcadd($usedSales, $sales, 8);
            $piece->fill(['inventory_reservation_id' => $hold->id, 'base_qty' => $qty, 'sales_qty' => $sales,
                'packing_source_snapshot' => null, 'packing_routing_snapshot' => null])->save();
            $pieces[] = $piece;
        }
        return $pieces;
    }

    /** 可选 SN 不能把已有编号设备作为无码数量移走；待现场选择的其他行尚不抢占无码容量。 */
    public function assertAnonymousCapacity(SalesShipmentLine $line): void
    {
        if ($line->item?->serialTrackingMode() !== 'optional' || ! empty($line->serial_snapshot['inventory_serial_ids'])) return;
        $reservation = $line->reservation()->lockForUpdate()->firstOrFail();
        $balance = InventoryBalance::query()->whereKey($reservation->inventory_balance_id)->lockForUpdate()->firstOrFail();
        $identified = InventorySerial::query()->where('inventory_balance_id', $balance->id)
            ->whereNotIn('serial_status', ['shipped', 'returned', 'production_consumed', 'packing_consumed', 'adjusted_out', 'sales_return_scrapped', 'sales_return_rejected'])
            ->orderBy('id')->lockForUpdate()->get()->count();
        $anonymous = SalesShipmentLine::query()->current()->where('id', '!=', $line->id)
            ->whereHas('reservation', fn ($q) => $q->where('inventory_balance_id', $balance->id)->where('reservation_status', 'converted_to_shipment'))
            ->orderBy('id')->lockForUpdate()->get()->filter(fn ($other) => empty($other->serial_snapshot['deferred_serial_selection']))
            ->sum(fn ($other) => max(0, (float) $other->base_qty - count($other->serial_snapshot['inventory_serial_ids'] ?? [])));
        if ((float) $line->base_qty > max(0, (float) $balance->quantity_on_hand - $identified - $anonymous) + 0.00000001)
            $this->fail('该批次无码库存不足，请扫描本次发出的设备序列号。');
        if (! empty($line->serial_snapshot['deferred_serial_selection'])) $line->update(['serial_snapshot' => ['inventory_serial_ids' => []]]);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['picked_serial_ids' => $message]);
    }
}
