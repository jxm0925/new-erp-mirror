<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\InventorySerial;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\ShipmentPackingContent;
use App\Models\Erp\ShipmentPackingOperation;
use App\Models\Erp\ShipmentPackingParticipant;
use App\Services\Erp\SalesOrderPriorityService;
use App\Services\Erp\ShipmentOperationCapabilities;
use App\Services\Erp\ShipmentPackingReadContext;
use App\Services\Erp\ShipmentPackingStateService;
use Illuminate\Support\Facades\DB;

final class ShipmentBoardQuery
{
    public function forBoard(array $filters): array
    {
        $openLine = fn ($q) => $q->current()->where('line_status', '!=', 'shipped');
        $openContent = fn ($q) => $q->whereHas('shipmentLine', $openLine)
            ->whereRaw('JSON_CONTAINS(erp_shipment_packing_operations.packing_content_ids, CAST(erp_shipment_packing_contents.id AS JSON))');
        $query = ShipmentPackingOperation::query()
            ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
            ->whereHas('shipment', fn ($q) => $q->whereNotIn('shipment_status', ['shipped', 'cancelled', 'completed']))
            ->whereHas('package', fn ($q) => $q->whereNotIn('package_status', ['shipped', 'cancelled'])->whereHas('packingContents', $openContent));
        $owners = ShipmentPackingParticipant::query()->whereIn('operation_id', (clone $query)->select('id'))
            ->where('role', 'OWNER')->where('is_active', true)->distinct()->get(['employee_legacy_id', 'employee_name_snapshot'])
            ->map(fn ($owner) => ['id' => (int) $owner->employee_legacy_id, 'name' => $owner->employee_name_snapshot]);

        if ($owner = (int) ($filters['owner_legacy_id'] ?? 0)) $query->where('owner_legacy_id', $owner);
        if (! empty($filters['urgent_only'])) $query->whereHas('shipment.order', fn ($q) => $q->where('priority', '<=', SalesOrderPriorityService::URGENT));
        if (! empty($filters['custom_only'])) $query->where(fn ($q) => $q->whereHas('shipment.order', fn ($order) => $order->where('is_customized', true)->orWhere('is_special_customized', true))
            ->orWhereHas('package.packingContents', fn ($content) => $openContent($content)
                ->whereHas('shipmentLine.orderLine', fn ($line) => $line->where('is_customized', true)->orWhere('is_special_customized', true))));
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $like = '%'.$keyword.'%';
            $matchSerial = fn ($serial) => $serial->selectRaw('1')->from('erp_inventory_serials as sn')
                ->whereRaw("JSON_CONTAINS(erp_shipment_packing_contents.serial_snapshot, CAST(sn.id AS JSON), '$.inventory_serial_ids')")
                ->where(fn ($match) => $match->where('sn.serial_no', 'like', $like)->orWhereExists(fn ($work) => $work->selectRaw('1')
                    ->from('erp_mfg_work_order_units as unit')->join('erp_mfg_work_orders as work_order', 'work_order.id', '=', 'unit.work_order_id')
                    ->whereColumn('unit.inventory_serial_id', 'sn.id')->where('work_order.work_order_no', 'like', $like)));
            $query->where(fn ($q) => $q->where('operation_name_snapshot', 'like', $like)
                ->orWhere('stage_name_snapshot', 'like', $like)
                ->orWhereHas('shipment', fn ($shipment) => $shipment->where('shipment_no', 'like', $like))
                ->orWhereHas('shipment.order', fn ($order) => $order->where('sales_order_no', 'like', $like))
                ->orWhereHas('package', fn ($package) => $package->where('package_no', 'like', $like))
                ->orWhereHas('package.packingContents', fn ($content) => $openContent($content)->where(fn ($match) => $match
                    ->whereHas('shipmentLine.orderLine', fn ($line) => $line->where('product_name', 'like', $like)->orWhere('item_name', 'like', $like)
                        ->orWhere('sku_name', 'like', $like)->orWhere('sku_snapshot->sku_code', 'like', $like)
                        ->orWhereHas('sku', fn ($sku) => $sku->where('sku_code', 'like', $like)))
                    ->orWhereExists($matchSerial))));
        }

        // 同一包裹可连续走多道同能力的工序，按类型过滤或在分组前截断都会丢掉实际作业。
        $operations = $query->select(['id', 'shipment_id', 'package_id', 'chain_key', 'sequence', 'packing_content_ids',
            'operation_id', 'operation_code_snapshot', 'operation_name_snapshot', 'shipment_operation_type_snapshot',
            'production_stage_id', 'stage_code_snapshot', 'stage_name_snapshot', 'capabilities_snapshot',
            'status', 'quality_result', 'quality_mode_snapshot', 'owner_legacy_id'])
            ->with(['shipment:id,shipment_no,sales_order_id', 'shipment.order:id,sales_order_no,priority,is_customized,is_special_customized',
                'package:id,package_no', 'participants' => fn ($q) => $q->where('is_active', true)
                    ->select('operation_id', 'employee_legacy_id', 'employee_name_snapshot', 'role', 'is_active'),
                'laborSessions' => fn ($q) => $q->where('status', 'ACTIVE')->select('operation_id', 'employee_legacy_id')])
            ->orderByRaw("CASE WHEN status = 'WAITING' THEN 1 ELSE 0 END")->orderBy('package_id')->orderBy('sequence')->orderBy('id')->get();

        $contents = ShipmentPackingContent::query()->whereIn('id', $operations->flatMap(fn ($op) => $op->packing_content_ids ?? [])->unique())
            ->with(['shipmentLine' => fn ($q) => $openLine($q)->select('id', 'sales_order_line_id', 'line_status', 'serial_snapshot', 'base_qty', 'quality_round'),
                'shipmentLine.orderLine:id,product_name,item_name,sku_name,is_customized,is_special_customized'])
            ->get(['id', 'shipment_line_id', 'base_qty', 'serial_snapshot'])->filter(fn ($row) => $row->shipmentLine !== null)->keyBy('id');
        $serialNos = InventorySerial::query()->whereIn('id', $contents->flatMap(fn ($content) => $content->serial_snapshot['inventory_serial_ids'] ?? [])->unique())
            ->pluck('serial_no', 'id');
        // 合箱、返修后仅凭 chain_key 无法判断前序。只为涉及逐台的作业批量读取当前轮次，复用发货执行规则。
        $serialContents = $contents->filter(fn ($row) => ! empty($row->serial_snapshot['inventory_serial_ids'])
            && count($row->shipmentLine->serial_snapshot['inventory_serial_ids'] ?? []) === 1
            && bccomp((string) $row->shipmentLine->base_qty, '1', 8) === 0)->keys()->flip();
        $serialOps = $operations->filter(fn ($op) => collect($op->packing_content_ids)->contains(fn ($id) => $serialContents->has($id)));
        $facts = $serialOps->isEmpty() ? null : new ShipmentPackingReadContext($serialOps, 0);

        $columns = [];
        // 启用阶段即使空闲也展示。已停用阶段保留真实在制作业，缺档的旧快照独立排在末尾。
        $stages = DB::table('erp_production_stages')
            ->where(fn ($q) => $q->where('execution_context', 'shipment')->where('status', 'enabled'))
            ->orWhereIn('id', $operations->pluck('production_stage_id')->filter()->unique())
            ->orderBy('sort')->orderBy('id')->get(['id', 'code', 'name'])->keyBy(fn ($stage) => 'stage-'.$stage->id);
        $lanes = $operations->groupBy(fn ($op) => $op->production_stage_id
            ? 'stage-'.$op->production_stage_id : 'operation-'.($op->operation_id ?: $op->operation_code_snapshot ?: $op->id));
        foreach ($stages->keys()->merge($lanes->keys())->unique() as $key) {
            $stage = $stages->get($key);
            $lane = $lanes->get($key, collect());
            $first = $lane->first();
            $cards = $lane->map(function ($op) use ($stage, $contents, $serialNos, $serialContents, $facts) {
                $rows = collect($op->packing_content_ids)->map(fn ($id) => $contents->get($id))->filter();
                if ($rows->isEmpty()) return null;
                $order = $op->shipment?->order;
                $waitingStaging = $rows->every(fn ($row) => in_array($row->shipmentLine->line_status, ['draft', 'pending_outbound'], true));
                $units = $rows->flatMap(function ($row) use ($op, $serialNos, $serialContents, $facts) {
                    $line = $row->shipmentLine;
                    $perSerial = $serialContents->has($row->id) && $line->line_status !== 'outbound_posted'
                        && ! $facts?->legacyShipmentIds->has($op->shipment_id);
                    return collect($row->serial_snapshot['inventory_serial_ids'] ?? [])->filter(fn ($id) => isset($serialNos[$id]))
                        ->map(fn ($id) => ['id' => (int) $id, 'serial_no' => $serialNos[$id], 'short' => substr($serialNos[$id], -4),
                            'state' => $this->serialState($op, $line, $perSerial ? $facts : null)]);
                })->unique('id')->values();
                $state = match (true) {
                    $waitingStaging => 'waiting_staging',
                    $op->status === 'WAIT_QUALITY' => 'wait_quality',
                    $op->status === 'IN_PROGRESS' => 'working',
                    $op->status === 'READY' && $op->quality_result === 'failed' => 'rework',
                    $op->status === 'READY' => $op->owner_legacy_id ? 'claimed' : 'ready',
                    $units->contains('state', 'rework') => 'rework',
                    default => 'waiting_previous',
                };
                $names = $rows->map(function ($row) {
                    $line = $row->shipmentLine->orderLine;
                    return implode(' · ', array_filter(array_unique([$line?->product_name ?: $line?->item_name, $line?->sku_name])));
                })->filter()->unique();
                $capabilities = ShipmentOperationCapabilities::fromPackingOperation($op);
                return ['id' => (int) $op->id, 'operation_id' => $op->operation_id, 'operation_name' => $op->operation_name_snapshot, 'state' => $state,
                    'stage_id' => $op->production_stage_id, 'stage_code' => $op->stage_code_snapshot ?: $stage?->code,
                    'stage_name' => $op->stage_name_snapshot ?: $stage?->name, 'sequence' => $op->sequence,
                    'capabilities' => $capabilities, 'capability_labels' => ShipmentOperationCapabilities::summaryLabels($capabilities),
                    'shipment_id' => (int) $op->shipment_id, 'shipment_no' => $op->shipment?->shipment_no, 'package_no' => $op->package?->package_no,
                    'sales_order_no' => $order?->sales_order_no,
                    'product_name' => $names->implode('、'), 'planned_qty' => $rows->sum('base_qty'), 'units' => $units->all(),
                    'priority' => SalesOrderPriorityService::normalize($order?->priority),
                    'is_custom' => $order?->is_customized || $order?->is_special_customized
                        || $rows->contains(fn ($row) => $row->shipmentLine->orderLine?->is_customized || $row->shipmentLine->orderLine?->is_special_customized),
                    'owner_name' => $op->participants->firstWhere('employee_legacy_id', $op->owner_legacy_id)?->employee_name_snapshot,
                    'collaborator_names' => $op->participants->where('is_active', true)->where('role', 'COLLABORATOR')->pluck('employee_name_snapshot')->values()->all(),
                    'timing_count' => $op->laborSessions->count()];
            })->filter()->sortBy('priority')->values();
            $columns[] = ['key' => 'shipment-'.$key, 'stage_id' => $stage?->id ?? $first?->production_stage_id,
                'stage_code' => $stage?->code ?? $first?->stage_code_snapshot,
                'title' => $stage?->name ?: $first?->stage_name_snapshot ?: $first?->operation_name_snapshot ?: '未归类',
                'operations' => $cards->map(fn ($card) => array_intersect_key($card, array_flip(['id', 'operation_id', 'operation_name', 'sequence', 'capabilities'])))->all(),
                'cards' => $cards->all(),
                'people_count' => $lane->whereIn('id', $cards->pluck('id'))->flatMap(fn ($op) => [
                    $op->owner_legacy_id, ...$op->participants->pluck('employee_legacy_id')->all(),
                    ...$op->laborSessions->pluck('employee_legacy_id')->all(),
                ])->filter()->unique()->count()];
        }
        return ['columns' => $columns, 'lanes' => $columns, 'owners' => $owners];
    }

    private function serialState(ShipmentPackingOperation $op, SalesShipmentLine $line, ?ShipmentPackingReadContext $facts): string
    {
        $result = $facts?->result((int) $op->id, (int) $line->id, (int) $line->quality_round)?->status;
        return match (true) {
            $result === 'failed' => 'rework',
            $result === 'completed' => 'completed',
            $result === 'wait_quality' => 'wait_quality',
            $line->line_status === 'repair' => 'rework',
            in_array($line->line_status, ['draft', 'pending_outbound'], true) => 'waiting_staging',
            ! $facts => match ($op->status) {
                'READY' => 'ready', 'IN_PROGRESS' => 'working', 'WAIT_QUALITY' => 'wait_quality', default => 'waiting_previous',
            },
            $line->line_status !== 'prepared' || $result !== 'waiting'
                || ! app(ShipmentPackingStateService::class)->precedingCompleted($op, $line, $facts) => 'waiting_previous',
            $op->status === 'IN_PROGRESS' => 'working',
            default => 'ready',
        };
    }
}
