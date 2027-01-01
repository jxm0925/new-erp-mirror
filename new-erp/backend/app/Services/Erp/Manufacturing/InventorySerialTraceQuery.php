<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\InventoryAdjustment;
use App\Models\Erp\InventorySerial;
use App\Models\Erp\InventoryStocktake;
use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\ShipmentDispatch;
use App\Models\Erp\ShipmentPackingOperation;
use App\Models\Erp\ShipmentRework;
use App\Models\Erp\ShipmentSerialResult;
use App\Services\Erp\ShipmentOperationCapabilities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** 库存序列追溯及制造单台关联的发货履历。只读已落库的事实，不调用会补建或刷新发货作业的用例。 */
final class InventorySerialTraceQuery
{
    private const STATUS = [
        'pending_receipt' => '待收货', 'pending_posting' => '待过账', 'available' => '可用库存', 'reserved' => '已锁定',
        'shipment_reserved' => '发货已锁定', 'staged' => '待发区', 'shipped' => '已发货', 'repair' => '返修中',
        'adjusted_out' => '已调整出库', 'quality_hold' => '质量冻结', 'returned' => '已退回', 'scrapped' => '已报废',
        'production_consumed' => '生产已领用', 'packing_consumed' => '包装已耗用', 'in_transit' => '调拨在途',
        'sales_return_restock_pending' => '退货待入库', 'sales_return_pending' => '退货待处置',
        'sales_return_scrapped' => '退货报废', 'sales_return_rejected' => '退货拒收',
    ];

    private const EVENTS = [
        'manual_adjustment_in' => '调整入库', 'manual_adjustment_out' => '调整出库',
        'receipt_accepted' => '到货验收', 'inventory_posted' => '采购入库', 'purchase_return_outbound' => '采购退货',
        'inventory_transfer' => '库存调拨', 'inventory_transfer_dispatched' => '调拨发出', 'inventory_transfer_confirmed' => '调拨收货',
        'production_receipt_in' => '生产入库', 'production_material_issued' => '生产领料', 'production_material_returned' => '生产退料',
        'shipment_stage' => '移入待发区', 'shipment_return' => '撤回移位', 'shipment_repair' => '转返修',
        'shipment_repair_return' => '返修返回', 'shipment_serial_replaced' => '换机', 'sales_shipment_outbound' => '销售出库',
        'sales_return_received' => '退货签收', 'sales_return_disposed' => '退货处置', 'sales_return_inbound' => '退货入库',
        'aftersales_reship_outbound' => '售后补发', 'packing_material_consumed' => '包装耗用',
    ];

    /** 发货单行、序列和轮次共同确定判退作业，不能按发货单或工序类型取最后一条。 */
    public static function repairQuery(): Builder
    {
        return ShipmentRework::query()->from('erp_shipment_reworks as repair')
            ->leftJoin('erp_shipment_serial_results as failed', function ($join) {
                $join->on('failed.shipment_id', 'repair.shipment_id')->on('failed.shipment_line_id', 'repair.shipment_line_id')
                    ->on('failed.inventory_serial_id', 'repair.inventory_serial_id')->on('failed.round', 'repair.round')
                    ->where('failed.quality_result', 'failed');
            })
            ->leftJoin('erp_shipment_packing_operations as op', fn ($join) => $join
                ->on('op.id', 'failed.operation_id')->on('op.shipment_id', 'repair.shipment_id'))
            ->leftJoin('erp_mfg_work_order_operations as target', fn ($join) => $join
                ->on('target.id', 'repair.return_operation_id')->on('target.work_order_id', 'repair.work_order_id'))
            ->select(['repair.*', 'op.id as shipment_operation_id', 'op.operation_name_snapshot as operation_name',
                'op.stage_name_snapshot as stage_name', 'target.operation_name as return_to_operation_name']);
    }

    public function find(string $serialNo, ?int $inventorySerialId = null): ?array
    {
        $query = InventorySerial::query();
        $serial = ($inventorySerialId ? $query->whereKey($inventorySerialId) : $query->where('serial_no', $serialNo))->with([
            'item:id,item_name,item_code,spec,model,material_grade', 'receipt:id,receipt_no',
            'warehouse:id,warehouse_name', 'location:id,location_name', 'events.warehouse:id,warehouse_name', 'events.location:id,location_name',
        ])->first();
        if (! $serial) return null;

        $source = $this->source($serial);
        $results = ShipmentSerialResult::query()->where('inventory_serial_id', $serial->id)->orderBy('id')
            ->get(['shipment_id', 'shipment_line_id', 'operation_id', 'round', 'status', 'completed_at', 'completed_by_legacy_id', 'inspected_at', 'inspected_by_legacy_id', 'quality_result', 'reason']);
        $repairs = self::repairQuery()->where('repair.inventory_serial_id', $serial->id)->orderBy('repair.id')->get();
        $shipmentEvents = $serial->events->where('document_type', 'sales_shipment');
        // 选码后尚未移位时还没有事件和作业。只匹配真实选中该 SN 的发货行，不按相同商品或订单猜测。
        $lines = SalesShipmentLine::query()->where('item_id', $serial->item_id)
            ->where(fn ($q) => $q->whereJsonContains('serial_snapshot->inventory_serial_ids', (int) $serial->id)
                ->orWhereJsonContains('serial_snapshot->inventory_serial_ids', (string) $serial->id))
            ->with('orderLine:id,product_name,sku_name,sku_snapshot')->orderByDesc('id')
            ->get(['id', 'shipment_id', 'sales_order_line_id', 'line_status', 'quality_round']);
        $shipmentIds = $lines->pluck('shipment_id')->concat($results->pluck('shipment_id'))->concat($shipmentEvents->pluck('document_id'))->unique();
        $shipments = SalesShipment::query()->whereIn('id', $shipmentIds)->with('order:id,sales_order_no,customer_name,customer_name_snapshot')
            ->get(['id', 'shipment_no', 'shipment_status', 'sales_order_id'])->keyBy('id');
        $current = $lines->first(fn ($line) => ! in_array($line->line_status, ['cancelled', 'replaced'], true)
            && $shipments->get($line->shipment_id)?->shipment_status !== 'cancelled');
        $shipment = $current ? $shipments->get($current->shipment_id) : null;
        // 历史出库单可能没有逐台选码快照。只有已发货且能以本机出库事件指向单据时才回退。
        if (!$shipment && $serial->serial_status === 'shipped') {
            $outbound = $shipmentEvents->firstWhere('event_type', 'sales_shipment_outbound');
            $shipment = $outbound ? $shipments->get($outbound->document_id) : null;
        }
        $order = $shipment?->order;
        // 盘点过账只在调整单记录过账人，不把缺少事件署名误报成系统自动操作。
        $posters = InventoryAdjustment::query()->whereIn('id', $serial->events->where('document_type', 'inventory_adjustment')->pluck('document_id'))
            ->pluck('posted_by', 'id');
        $names = DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $serial->events->pluck('operator_id')->concat($posters)
            ->concat($results->pluck('completed_by_legacy_id'))->concat($results->pluck('inspected_by_legacy_id'))->filter()->unique())
            ->get(['legacy_id', 'nickname', 'username'])->mapWithKeys(fn ($user) => [$user->legacy_id => $user->nickname ?: $user->username]);

        $events = $serial->events->reverse()->map(function ($event) use ($names, $source, $posters, $repairs) {
            $origin = $event->event_type === 'manual_adjustment_in' ? $source['stocktake_no'] : null;
            $poster = $event->document_type === 'inventory_adjustment' ? $posters->get($event->document_id) : null;
            $status = collect([$event->from_status, $event->to_status])->filter()->map(fn ($s) => self::STATUS[$s] ?? $s)->implode(' → ');
            $repairFields = [];
            if (in_array($event->event_type, ['shipment_repair', 'shipment_repair_return'], true)) {
                $lineId = $event->event_payload['shipment_line_id'] ?? null;
                $repairId = $event->event_payload['rework_id'] ?? null;
                $matches = $repairs->where('shipment_line_id', $lineId);
                // 旧库位移位事件不带返修单号。同一行多轮返修时只按确切时间关联，不串用其它轮次。
                if ($repairId) $matches = $matches->where('id', $repairId);
                elseif ($matches->count() > 1) {
                    $time = $event->event_type === 'shipment_repair' ? 'created_at' : 'returned_at';
                    $matches = $matches->filter(fn ($row) => $event->occurred_at && $row->$time?->equalTo($event->occurred_at));
                }
                if ($matches->count() === 1) {
                    $repair = $matches->first();
                    $repairFields = ['record_type' => 'shipment_repair', 'is_rework' => true, 'rework_round' => $repair->round,
                        'operation_name' => $repair->operation_name, 'stage_name' => $repair->stage_name,
                        'return_to_operation_name' => $event->event_type === 'shipment_repair' ? $repair->return_to_operation_name : null];
                }
            }
            return $repairFields + [
                'action' => $event->event_type, 'action_label' => self::EVENTS[$event->event_type] ?? '库存变动',
                'document_type' => $event->document_type, 'document_id' => $event->document_id, 'document_no' => $event->document_no,
                'from_status' => $event->from_status, 'to_status' => $event->to_status,
                'content' => implode(' · ', array_filter([$origin, $event->document_no, $status,
                    $event->warehouse?->warehouse_name, $event->location?->location_name, $event->batch_no])),
                'operator_name' => $event->operator_name ?: $names->get($event->operator_id ?: $poster),
                'created_at' => ($event->occurred_at ?? $event->created_at)?->toDateTimeString(),
            ];
        })->values();
        if ($events->isEmpty() && $serial->registered_at) {
            $events->push(['action' => 'registered', 'action_label' => '库存建档', 'created_at' => $serial->registered_at->toDateTimeString(),
                'content' => trim($source['origin_label'].' '.$source['source_document_no'])]);
        }
        $operations = $this->appendOperations($events, $results, $shipments, $names, $repairs);
        $currentSteps = $current ? collect($operations)->where('shipment_line_id', $current->id)->where('round', $current->quality_round)
            ->where('cancelled', false)->sortBy('sequence')->values()->all() : [];

        // 同一发货单可以分批发运。只按该序列出库事件的批次或实际发货行定位运单，不能沿用单头最后一次发运。
        $dispatchIds = $shipmentEvents->pluck('event_payload.dispatch_id')->filter();
        $dispatches = ShipmentDispatch::query()->whereIn('shipment_id', $shipmentIds)->orderBy('id')->get()
            ->filter(fn ($d) => $dispatchIds->contains($d->id) || array_intersect($d->shipment_line_ids ?? [], $lines->modelKeys()));
        foreach ($dispatches as $dispatch) {
            $dispatchOps = collect($operations)->where('shipment_id', $dispatch->shipment_id)
                ->whereIn('shipment_line_id', $dispatch->shipment_line_ids ?? [])->where('status', 'completed')
                ->where('cancelled', false)->where('capabilities.is_dispatch_step', true);
            $dispatchFields = $dispatchOps->count() === 1
                ? array_intersect_key($dispatchOps->first(), array_flip(['operation_id', 'operation_name', 'stage_name', 'production_stage_id', 'capabilities'])) : [];
            $events->push($dispatchFields + [
                'action' => 'dispatched', 'action_label' => $dispatch->delivery_mode === 'pickup' ? '确认提货' : '确认发运',
                'shipment_id' => $dispatch->shipment_id, 'dispatch_no' => $dispatch->dispatch_no, 'tracking_no' => $dispatch->tracking_no,
                'content' => implode(' · ', array_filter([$shipments->get($dispatch->shipment_id)?->shipment_no,
                    $dispatch->dispatch_no, $dispatch->carrier_name, $dispatch->tracking_no])),
                'operator_name' => $dispatch->operator_name, 'created_at' => $dispatch->dispatched_at?->toDateTimeString(),
            ]);
        }

        return [
            'serial_no' => $serial->serial_no, 'status' => $serial->serial_status, 'status_label' => self::STATUS[$serial->serial_status] ?? $serial->serial_status,
            'is_shipped' => $serial->serial_status === 'shipped', 'work_order' => null, 'current_operation_id' => null, 'current_operation_name' => null,
            'inventory_serial' => $source + [
                'id' => $serial->id, 'serial_status' => $serial->serial_status, 'number_source' => $serial->number_source,
                'item_id' => $serial->item_id, 'item_name' => $serial->item?->item_name, 'item_code' => $serial->item?->item_code,
                'product_name' => $current?->orderLine?->product_name, 'sku_code' => data_get($current?->orderLine?->sku_snapshot, 'sku_code'),
                'sku_name' => $current?->orderLine?->sku_name, 'batch_no' => $serial->batch_no,
                'warehouse_name' => $serial->warehouse?->warehouse_name, 'location_name' => $serial->location?->location_name,
                'registered_at' => $serial->registered_at?->toDateTimeString(), 'posted_at' => $serial->posted_at?->toDateTimeString(),
                'outbound_at' => $serial->outbound_at?->toDateTimeString(),
            ] + WorkOrderQueryService::itemSpecInfo($serial->item),
            'sales_order' => $order ? ['id' => $order->id, 'sales_order_no' => $order->sales_order_no, 'customer_name' => $order->customer_name_snapshot ?: $order->customer_name] : null,
            'shipment' => $shipment?->only(['id', 'shipment_no', 'shipment_status']),
            'events' => $events->sortBy('created_at')->values(),
            'operations' => $operations, 'shipment_steps' => $currentSteps,
            'components' => [], 'removed_components' => [], 'matched_component_serial_no' => null, 'installed_in_serial_no' => null,
        ];
    }

    private function source(InventorySerial $serial): array
    {
        $type = $serial->source_document_type ?: ($serial->source_receipt_id ? 'purchase_receipt' : null);
        $stocktake = $type === 'inventory_adjustment' && $serial->source_document_id
            ? InventoryStocktake::query()->where('adjustment_id', $serial->source_document_id)->value('stocktake_no') : null;
        $label = match ($type ?: $serial->origin_type) {
            'inventory_adjustment', 'manual_adjustment' => $stocktake ? '盘点差异调整' : '手工库存调整',
            'purchase_receipt', 'purchase' => '采购到货', 'production', 'mfg_receipt' => '生产入库',
            'opening', 'opening_balance', 'initial' => '期初库存', 'manual' => '手工补录', default => '库存建档',
        };
        return [
            'origin_type' => $serial->origin_type, 'origin_label' => $label, 'stocktake_no' => $stocktake, 'source_document_type' => $type,
            'source_document_id' => $serial->source_document_id ?: $serial->source_receipt_id,
            'source_document_no' => $serial->source_document_no ?: $serial->receipt?->receipt_no,
        ];
    }

    private function appendOperations(Collection $events, Collection $results, Collection $shipments, Collection $names, Collection $repairs): array
    {
        $rows = [];
        $failedRounds = [];
        $operations = ShipmentPackingOperation::query()->whereIn('id', $results->pluck('operation_id'))->with('package:id,package_no')
            ->get(['id', 'shipment_id', 'operation_name_snapshot', 'shipment_operation_type_snapshot', 'package_id', 'production_stage_id',
                'stage_name_snapshot', 'stage_code_snapshot', 'capabilities_snapshot', 'quality_mode_snapshot', 'sequence', 'status'])->keyBy('id');
        foreach ($results as $result) {
            $op = $operations->get($result->operation_id);
            if (! $op || (int) $op->shipment_id !== (int) $result->shipment_id) continue;
            // 合包时同一作业对应多台设备。保留历轮逐台报工、质检时间，不能用整包完工覆盖不合格和返修历史。
            $content = implode(' · ', array_filter([$shipments->get($result->shipment_id)?->shipment_no, $op->package?->package_no,
                $op->operation_name_snapshot, '第'.$result->round.'轮']));
            $description = implode(' · ', array_filter([$shipments->get($result->shipment_id)?->shipment_no, $op->package?->package_no,
                '第'.$result->round.'轮']));
            $key = $result->shipment_line_id.':'.$op->id;
            $reworkRound = $failedRounds[$key] ?? null;
            $repair = null;
            if ($result->quality_result === 'failed') {
                $failedRounds[$key] = (int) $result->round;
                $repair = $repairs->first(fn ($row) => (int) $row->shipment_line_id === (int) $result->shipment_line_id
                    && $row->round === $result->round && (int) $row->shipment_operation_id === (int) $op->id);
            } elseif ($result->status === 'completed') unset($failedRounds[$key]);
            $fact = ['shipment_id' => $result->shipment_id, 'shipment_line_id' => $result->shipment_line_id,
                'operation_id' => $op->id, 'operation_name' => $op->operation_name_snapshot, 'sequence' => (int) $op->sequence,
                'production_stage_id' => $op->production_stage_id, 'stage_name' => $op->stage_name_snapshot, 'stage_code' => $op->stage_code_snapshot,
                'capabilities' => ShipmentOperationCapabilities::fromPackingOperation($op), 'cancelled' => $op->status === 'CANCELLED',
                'record_type' => 'serial_result', 'is_rework' => $reworkRound !== null, 'rework_round' => $reworkRound,
                'operation_type' => $op->shipment_operation_type_snapshot, 'round' => $result->round];
            $rows[] = $fact + ['id' => $op->id, 'execution_context' => 'shipment', 'package_no' => $op->package?->package_no,
                'status' => $result->status, 'quality_result' => $result->quality_result,
                'completed_at' => $result->completed_at?->toDateTimeString(), 'inspected_at' => $result->inspected_at?->toDateTimeString()];
            if ($result->completed_at) {
                $events->push($fact + ['action' => 'shipment_operation', 'action_label' => '作业报工', 'content' => $content, 'description' => $description,
                    'operator_name' => $names->get($result->completed_by_legacy_id), 'created_at' => $result->completed_at->toDateTimeString()]);
            }
            if ($result->inspected_at && in_array($result->quality_result, ['passed', 'failed'], true)) {
                $passed = $result->quality_result === 'passed';
                $events->push($fact + ['action' => $passed ? 'inspection_passed' : 'rejected', 'action_label' => $passed ? '质检合格' : '质检不合格',
                    'return_to_operation_name' => $repair?->return_to_operation_name,
                    'description' => $description.($result->reason ? ' · '.$result->reason : ''),
                    'quality_result' => $result->quality_result, 'content' => $content.($result->reason ? ' · '.$result->reason : ''),
                    'operator_name' => $names->get($result->inspected_by_legacy_id), 'created_at' => $result->inspected_at->toDateTimeString()]);
            }
        }
        return $rows;
    }
}
