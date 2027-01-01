<?php

namespace App\Services\Erp;

use App\Models\Erp\{InventorySerial, Item, MfgWorkOrder, MfgWorkOrderOperation, MfgWorkOrderUnit, ShipmentOutboundApplication, ShipmentPackingContent, ShipmentPackingLaborSession, ShipmentPackingOperation, ShipmentRework, ShipmentSerialResult};
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** 单次列表/详情的只读事实；不能缓存到写命令或跨请求复用。 */
final class ShipmentPackingReadContext
{
    public Collection $operations;
    public Collection $contents;
    public Collection $currentContents;
    public Collection $serials;
    public Collection $units;
    public Collection $reworks;
    public Collection $repairUnits;
    public Collection $workOrders;
    public Collection $batchWorkOrderIds;
    public Collection $repairOperationNames;
    public Collection $items;
    public readonly Collection $factoryCategories;
    public readonly Collection $packingRoutingOperations;
    public readonly ?object $actor;
    public readonly bool $isSuperAdmin;
    public readonly bool $canExecutePacking;
    public readonly bool $canPostShipment;
    public Collection $unitNames;
    public Collection $results;
    public Collection $logs;
    public Collection $applications;
    public Collection $dispatches;
    public Collection $openApplicationIds;
    public Collection $legacyShipmentIds;
    public Collection $preparableIds;
    public Collection $configuredIds;
    public Collection $laborTotals;
    public Collection $activeSessions;
    public Collection $laborPages;
    public Collection $employeeNames;
    public bool $quality;
    public bool $canReturn;
    public array $salesReferences = [];
    public array $workOrderReferences = [];

    public function __construct(Collection $pageOperations, int $actorId, bool $withLaborPages = false, ?Collection $shipments = null)
    {
        $pageOperations = new \Illuminate\Database\Eloquent\Collection($pageOperations->all());
        $pageOperations->loadMissing(['shipment', 'package', 'participants', 'materials.item.unit.standardUnit']);
        $shipments ??= collect();
        $packageIds = $pageOperations->pluck('package_id')->merge($shipments->flatMap(fn ($shipment) => $shipment->packages->pluck('id')))->unique();
        $this->operations = ShipmentPackingOperation::query()->whereIn('package_id', $packageIds)
            ->with(['package', 'materials.item.unit.standardUnit'])->orderBy('id')->get()->keyBy('id');
        foreach ($pageOperations as $op) $this->operations->put($op->id, $op);
        $contentIds = $this->operations->flatMap(fn ($op) => $op->packing_content_ids ?? [])->unique();
        $this->contents = ShipmentPackingContent::query()->where(fn ($q) => $q->whereIn('package_id', $packageIds)->orWhereIn('id', $contentIds))
            ->with(['shipmentLine.orderLine', 'shipmentLine.item', 'package'])->orderBy('id')->get()->keyBy('id');
        $this->currentContents = $this->contents->filter(fn ($c) => $c->shipmentLine && $c->shipmentLine->line_status !== null
            && ! in_array($c->shipmentLine->line_status, ['cancelled', 'replaced'], true)
            && $c->package && $c->package->package_status !== null && $c->package->package_status !== 'cancelled');
        $lines = $this->contents->pluck('shipmentLine')->merge($shipments->flatMap(fn ($shipment) => $shipment->lines))->filter()->unique('id');
        $serialIds = $this->contents->flatMap(fn ($c) => $c->serial_snapshot['inventory_serial_ids'] ?? [])
            ->merge($lines->flatMap(fn ($line) => $line->serial_snapshot['inventory_serial_ids'] ?? []))->unique();
        $this->serials = InventorySerial::query()->with(['warehouse', 'location'])->whereIn('id', $serialIds)->orderBy('id')->get()->keyBy('id');
        $this->units = MfgWorkOrderUnit::query()->whereIn('inventory_serial_id', $serialIds)->orderBy('id')->get();
        $this->reworks = ShipmentRework::query()->whereIn('shipment_line_id', $lines->where('line_status', 'repair')->pluck('id'))
            ->orderByDesc('id')->get()->groupBy('shipment_line_id')->map->first();
        $this->repairUnits = MfgWorkOrderUnit::query()->whereIn('id', $this->reworks->pluck('unit_id')->filter())->get()->keyBy('id');
        $this->repairOperationNames = MfgWorkOrderOperation::query()->whereIn('id', $this->repairUnits->pluck('current_operation_id')->filter())->pluck('operation_name', 'id');
        $this->batchWorkOrderIds = DB::table('erp_shipment_packing_contents as content')->join('erp_sales_shipment_lines as line', 'line.id', '=', 'content.shipment_line_id')
            ->join('erp_mfg_work_orders as wo', fn ($j) => $j->on('wo.work_order_no', '=', 'line.batch_no')->on('wo.item_id', '=', 'content.item_id'))
            ->whereIn('content.id', $this->contents->keys())->orderBy('wo.id')->get(['content.id as content_id', 'wo.id'])
            ->groupBy('content_id')->map(fn ($rows) => $rows->first()->id);
        $sourceWorkOrderIds = $this->contents->flatMap(fn ($content) => collect((array) data_get($content->source_snapshot, 'sources', []))
            ->map(fn ($source) => (int) ($source['work_order_id'] ?? data_get($source, 'source_evidence.work_order_id', 0))));
        $this->workOrders = MfgWorkOrder::query()->whereIn('id', $this->units->pluck('work_order_id')->merge($this->reworks->pluck('work_order_id'))
            ->merge($this->batchWorkOrderIds->values())->merge($sourceWorkOrderIds)->filter()->unique())->get()->keyBy('id');
        $itemIds = $this->operations->filter(ShipmentPackingPolicy::isPackagingNode(...))
            ->flatMap(fn ($op) => array_column($op->packaging_materials_snapshot ?? [], 'component_item_id'))->unique();
        $this->items = Item::query()->with('unit')->whereIn('id', $itemIds)->get()->keyBy('id');
        $this->factoryCategories = $this->operations->isEmpty() ? collect() : ShipmentPackingActualMaterialService::factoryCategories();
        $this->packingRoutingOperations = ShipmentPackingActualMaterialService::routingOperations($this->operations->pluck('routing_id')->filter()->unique()->all());
        // 旧领料无单位名称快照时，优先找当时过账行的单位，不能直接套用后来修改的物料单位。
        $unitIds = $lines->pluck('unit_id')->concat($this->operations->flatMap(fn ($op) => $op->materials->pluck('unit_id')));
        $this->unitNames = DB::table('erp_units')->whereIn('id', $unitIds->filter()->unique())->pluck('unit_name', 'id');
        $this->results = ShipmentSerialResult::query()->whereIn('operation_id', $this->operations->keys())
            ->whereIn('shipment_line_id', $lines->pluck('id'))->orderBy('id')->get()
            ->groupBy(fn ($row) => $row->operation_id.':'.$row->shipment_line_id.':'.$row->round)->map->first();
        $this->logs = DB::table('erp_shipment_packing_logs')->whereIn('operation_id', $this->operations->keys())
            ->whereIn('action', ['complete_non_serial_contents', 'packing_kitting'])->orderBy('id')->get()->groupBy('operation_id');
        $shipmentIds = $pageOperations->pluck('shipment_id')->merge($shipments->pluck('id'))->unique();
        $this->applications = ShipmentOutboundApplication::query()->whereIn('shipment_id', $shipmentIds)->orderBy('id')->get();
        $this->dispatches = \App\Models\Erp\ShipmentDispatch::query()->whereIn('shipment_id', $shipmentIds)->orderBy('id')->get();
        $this->openApplicationIds = ShipmentOutboundApplication::query()->whereIn('id', $this->applications->pluck('id'))->open()->pluck('id')->flip();
        $this->legacyShipmentIds = DB::table('erp_inventory_transactions')->whereIn('source_id', $shipmentIds)->where('source_type', 'sales_shipment')
            ->where('transaction_type', 'sales_shipment_outbound')->where('posting_status', 'posted')->pluck('source_id')->flip();
        $this->preparableIds = app(ShipmentPackingKittingService::class)->preparationCandidates(ShipmentPackingOperation::query()->whereIn('id', $this->operations->keys()))->pluck('id')->flip();
        $this->configuredIds = ShipmentPackingPolicy::forConfiguredWorker(ShipmentPackingOperation::query()->whereIn('id', $pageOperations->pluck('id')), $actorId)->pluck('id')->flip();
        $this->laborTotals = ShipmentPackingLaborSession::query()->whereIn('operation_id', $pageOperations->pluck('id'))
            ->selectRaw("operation_id, employee_legacy_id, COUNT(*) as session_count,
                SUM(CASE WHEN ended_at IS NOT NULL THEN actual_labor_minutes ELSE 0 END) as closed_minutes,
                SUM(CASE WHEN status='ACTIVE' THEN 1 ELSE 0 END) as active_count,
                MAX(CASE WHEN status='ACTIVE' THEN started_at ELSE NULL END) as active_started_at")
            ->groupBy('operation_id', 'employee_legacy_id')->get()->groupBy('operation_id')->map(fn ($rows) => $rows->keyBy('employee_legacy_id'));
        $this->activeSessions = ShipmentPackingLaborSession::query()->whereIn('operation_id', $pageOperations->pluck('id'))
            ->where('employee_legacy_id', $actorId)->where('status', 'ACTIVE')->orderByDesc('id')->get()->groupBy('operation_id')->map->first();
        $this->laborPages = collect();
        $this->employeeNames = collect();
        if ($withLaborPages && $pageOperations->isNotEmpty()) {
            // 列表兼容旧响应的前十段工时，用一次窗口查询替代每作业的 count + page + names。
            $ranked = DB::table('erp_shipment_packing_labor_sessions')->whereIn('operation_id', $pageOperations->pluck('id'))
                ->selectRaw('erp_shipment_packing_labor_sessions.*, ROW_NUMBER() OVER (PARTITION BY operation_id ORDER BY id DESC) AS row_num');
            $rows = DB::query()->fromSub($ranked, 'ranked')->where('row_num', '<=', 10)->orderByDesc('id')->get()
                ->map(fn ($row) => (array) $row)->all();
            $this->laborPages = ShipmentPackingLaborSession::hydrate($rows)->groupBy('operation_id');
            $this->employeeNames = DB::table('erp_legacy_admin_users')->whereIn('legacy_id', collect($rows)->pluck('employee_legacy_id')->unique())
                ->get(['legacy_id', 'nickname', 'username'])->keyBy('legacy_id');
        }
        $user = DB::table('erp_legacy_admin_users')->where('legacy_id', $actorId)->first();
        $auth = app(AuthContextService::class);
        $codes = $user ? $auth->permissionCodes($user) : [];
        $this->actor = $user;
        $this->isSuperAdmin = $user && $auth->isSuperAdmin($user);
        $this->canExecutePacking = $this->isSuperAdmin || in_array('sales_order.shipment.packing.execute', $codes, true);
        $this->canPostShipment = $this->isSuperAdmin || in_array('sales_order.shipment.post', $codes, true);
        $this->quality = $this->isSuperAdmin || in_array('sales_order.shipment.packing.quality', $codes, true);
        $this->canReturn = ShipmentPackingPolicy::canReturnAs($user);
        // 无关联工单的现货、外购包裹也要同批取变更，不能在组装每张卡片时逐单读。
        $orderIds = $pageOperations->pluck('shipment.sales_order_id')->merge($shipments->pluck('sales_order_id'));
        app(\App\Services\Erp\Manufacturing\OrderBrief::class)->preloadWorkOrders($this->workOrders, $orderIds->all());
    }

    public function operationContents(ShipmentPackingOperation $op, bool $current = true): Collection
    {
        return ($current ? $this->currentContents : $this->contents)->only($op->packing_content_ids ?? [])->sortBy('id')->values();
    }

    public function result(int $operationId, int $lineId, int $round): ?ShipmentSerialResult
    {
        return $this->results->get($operationId.':'.$lineId.':'.$round);
    }

    public function laborPage(ShipmentPackingOperation $op): LengthAwarePaginator
    {
        $total = (int) $this->laborTotals->get($op->id, collect())->sum('session_count');
        return new LengthAwarePaginator($this->laborPages->get($op->id, collect()), $total, 10, 1,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'labor_page']);
    }
}
