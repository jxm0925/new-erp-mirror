<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\InventoryBalance;
use App\Models\Erp\ItemCategory;
use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\ShipmentPackingOperation;
use App\Models\Erp\TechnicalDrawingRevision;
use App\Models\Erp\TechnicalDrawingUsage;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\InventoryAvailabilityService;
use App\Services\Erp\ItemManagementScopeService;
use App\Services\Erp\Manufacturing\OrderBrief;
use App\Services\Erp\Manufacturing\WorkshopReferenceService;
use App\Services\Erp\PendingShipmentWorkerQuery;
use App\Services\Erp\SalesOrderVisibilityService;
use App\Services\Erp\ShipmentOperationCapabilities;
use App\Services\Erp\ShipmentOutboundApplicationService;
use App\Services\Erp\ShipmentPackingActualMaterialService;
use App\Services\Erp\ShipmentPackingApplicationService;
use App\Services\Erp\ShipmentPackingMaterialUsagePolicy;
use App\Services\Erp\ShipmentPackingReadContext;
use App\Services\Erp\ProductionMediaService;
use App\Services\Erp\OperationNoteService;
use App\Services\Erp\ShipmentPickTaskService;
use App\Services\Erp\ShipmentWorkstationService;
use App\Services\Erp\TechnicalDrawingApplicationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ShipmentPackingController extends Controller
{
    public function commandResult(Request $request)
    {
        $auth = app(AuthContextService::class); $actor = $auth->currentUser($request);
        abort_unless($actor, 401, '未登录或登录已过期。');
        $request->validate(['client_command_id' => 'required|string|max:100']);
        $row = DB::table('erp_shipment_packing_commands')->where('operator_legacy_id', $actor->legacy_id)
            ->where('client_command_id', $request->input('client_command_id'))->first();
        return response()->json(['data' => ['status' => $row ? 'SUCCEEDED' : 'NOT_FOUND', 'response' => $row ? json_decode($row->response, true) : null]]);
    }
    public function show(Request $request, int $id, ShipmentPackingApplicationService $service)
    {
        $actor = $this->authorize($request, 'sales_order.shipment.packing.view');
        $shipment = $this->visibleShipment($id, $actor, true);
        $laborFilters = $this->laborFilters($request);
        $operations = $shipment->packingOperations()->orderBy('package_id')->orderBy('sequence')->paginate($this->pageSize($request));
        $actorId = (int) $actor->legacy_id;
        $facts = new ShipmentPackingReadContext($operations->getCollection(), $actorId, true);
        $previews = app(ShipmentWorkstationService::class)->operationPreviews($operations->getCollection(), $facts, $actor);
        $operations->setCollection($operations->getCollection()->map(fn ($op) => ($request->integer('labor_operation_id') === (int) $op->id
            ? $service->projection($op, $actorId, $laborFilters) : $service->listProjection($op, $actorId, $facts))
            + ['station' => ShipmentWorkstationService::stationFor($op), 'next_step' => $previews[$op->id] ?? null]));
        $packagesQuery = $shipment->packages()->with(['packingContents' => fn ($q) => $q->current()])->orderBy('id');
        $packages = (clone $packagesQuery)->paginate($this->pageSize($request), ['*'], 'packages_page');
        $packages->setCollection($packages->getCollection()->map(fn ($row) => [
            'id' => (int) $row->id, 'package_no' => $row->package_no, 'package_status' => $row->package_status,
            'carrier_name' => $row->carrier_name, 'tracking_no' => $row->tracking_no,
            'weight' => $row->weight, 'volume' => $row->volume,
            'contents' => $row->packingContents->map(fn ($content) => ['shipment_line_id' => $content->shipment_line_id,
                'base_qty' => $content->base_qty, 'packaging_scheme_id' => $content->packaging_scheme_id,
                'inventory_serial_ids' => $content->serial_snapshot['inventory_serial_ids'] ?? []])->all(),
        ]));
        // 首道包装前的作业均已完成且后续尚未开工时可续包，旧接口继续返回 water_test_passed。
        $locked = $request->boolean('plan') ? $service->keptPackageIds($shipment) : [];
        $resumable = $request->boolean('plan') ? $service->completedWaterPackages($shipment) : collect();
        $prePackages = $resumable->pluck('id')->all();
        $inspected = $resumable->filter(fn ($pkg) => $pkg->packingOperations->contains(fn ($op) => $op->status === 'COMPLETED'
            && ShipmentOperationCapabilities::supportsInspectComplete($op) && $op->quality_result === 'passed'))->pluck('id')->all();
        $locked = array_diff($locked, $prePackages);
        $plan = $request->boolean('plan') ? $packagesQuery->where('package_status', '!=', 'cancelled')->get()->map(fn ($row) => [
            'id' => (int) $row->id, 'locked' => in_array((int) $row->id, $locked, true), 'package_status' => $row->package_status,
            'pre_packing_completed' => in_array((int) $row->id, $prePackages, true),
            'water_test_passed' => in_array((int) $row->id, $inspected, true),
            'package_no' => $row->package_no, 'carrier_name' => $row->carrier_name, 'tracking_no' => $row->tracking_no,
            'weight' => $row->weight, 'volume' => $row->volume,
            'contents' => $row->packingContents->map(fn ($content) => ['shipment_line_id' => (int) $content->shipment_line_id,
                'base_qty' => (float) $content->base_qty, 'packaging_scheme_id' => $content->packaging_scheme_id,
                'inventory_serial_ids' => $content->serial_snapshot['inventory_serial_ids'] ?? []])->all(),
        ])->all() : null;
        return response()->json(['data' => ['shipment_id' => (int) $shipment->id, 'shipment_no' => $shipment->shipment_no,
            'shipment_version' => (int) $shipment->business_version, 'staged_at' => $shipment->staged_at,
            'serial_results' => app(\App\Services\Erp\ShipmentSerialApplicationService::class)->projection($shipment, $actor),
            'dispatchable_packages' => $service->dispatchablePackages($shipment),
            'operation_notes' => app(OperationNoteService::class)->shipmentStageNotes($shipment),
            'packing_version' => (int) $shipment->packing_version, 'requirements' => $service->requirements($shipment),
            'operations' => $operations, 'packages' => $packages, 'plan_packages' => $plan,
            'packing_route_selections' => $request->boolean('plan') ? $service->savedRouteSelections($shipment) : null]]);
    }

    public function routings(Request $request, int $id, ShipmentPackingApplicationService $service)
    {
        $actor = $this->authorize($request, 'sales_order.shipment.packing.configure');
        $filters = $request->validate(['shipment_line_id' => 'required|integer|min:1', 'keyword' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|in:10']);
        return response()->json(['data' => $service->routingCandidates($this->visibleShipment($id, $actor),
            (int) $filters['shipment_line_id'], $filters)]);
    }

    public function configure(Request $request, int $id, ShipmentPackingApplicationService $service)
    {
        $actor = $this->authorize($request, 'sales_order.shipment.packing.configure');
        $this->visibleShipment($id, $actor);
        $data = $request->validate([
            'expected_version' => 'required|integer|min:1', 'client_command_id' => 'required|string|max:100',
            'packages' => 'required|array|min:1|max:100', 'packages.*.package_no' => 'nullable|string|max:80',
            'packages.*.carrier_name' => 'nullable|string|max:120', 'packages.*.tracking_no' => 'nullable|string|max:120',
            'packages.*.weight' => 'nullable|numeric|min:0', 'packages.*.volume' => 'nullable|numeric|min:0',
            'packages.*.freight_amount' => 'nullable|numeric|min:0', 'packages.*.remark' => 'nullable|string|max:500',
            'packages.*.contents' => 'required|array|min:1|max:200',
            'packages.*.contents.*.shipment_line_id' => 'required|integer',
            'packages.*.contents.*.base_qty' => 'required|numeric|min:0.00000001',
            'packages.*.contents.*.packaging_scheme_id' => 'nullable|integer',
            'packages.*.contents.*.inventory_serial_ids' => 'nullable|array',
            'packages.*.contents.*.inventory_serial_ids.*' => 'integer',
            'packing_route_selections' => 'nullable|array|max:200',
            'packing_route_selections.*' => 'array:shipment_line_id,production_routing_id,expected_routing_version,reason',
            'packing_route_selections.*.shipment_line_id' => 'required|integer|min:1|distinct',
            'packing_route_selections.*.production_routing_id' => 'required|integer|min:1',
            'packing_route_selections.*.expected_routing_version' => 'required|integer|min:1',
            'packing_route_selections.*.reason' => 'required|string|max:500',
        ]);
        return response()->json(['message' => '包装方案已保存，工序已生成', 'data' => $service->configure($id, $data, $actor)]);
    }

    public function pendingShipments(Request $request, PendingShipmentWorkerQuery $query)
    {
        $actor = $this->authorizeExecutionRead($request);
        $filters = $request->validate(['keyword' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|in:10']);
        return response()->json(['data' => $query->page((int) $actor->legacy_id, trim($filters['keyword'] ?? ''), (int) ($filters['page'] ?? 1))->withQueryString()]);
    }

    public function pendingShipment(Request $request, int $id, PendingShipmentWorkerQuery $query)
    {
        $actor = $this->authorizeExecutionRead($request);
        return response()->json(['data' => $query->detail($id, (int) $actor->legacy_id)]);
    }

    private const OPERATION_FILTERS = [
        'stage_id' => 'nullable|integer|min:1',
        'operation_id' => 'nullable|integer|min:1',
        'capability' => 'nullable|string|in:supports_inspect_complete,requires_packaging,is_dispatch_step,custom',
    ];

    public function workstations(Request $request, ShipmentWorkstationService $workstations)
    {
        $filters = $request->validate([
            'station' => 'nullable|required_without_all:stage_id,operation_id,capability|in:pick,water_test,pack,dispatch',
            'keyword' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
            'include_counts' => 'nullable|boolean',
            'include_quality_count' => 'nullable|boolean',
        ] + self::OPERATION_FILTERS);
        $station = $filters['station'] ?? '';
        $actor = $station === '' ? $this->authorizeAny($request, ['sales_order.shipment.packing.execute',
            'sales_order.shipment.packing.quality', 'sales_order.shipment.packing.view', 'sales_order.shipment.post',
            'sales_order.shipment.dispatch'], '没有发货工位查看权限。') : $this->authorizeStation($request, $station);
        // 质检按作业计数，与按单汇总的工位有重叠，不能并入 station_counts。
        $qualityCount = $request->boolean('include_quality_count') ? $this->qualityQuery($actor, $filters['keyword'] ?? '')->count() : null;
        $data = $workstations->workstations($station, $filters, $actor);
        if ($qualityCount !== null) $data['quality_count'] = $qualityCount;
        return response()->json(['data' => $data]);
    }

    public function workstationDetail(Request $request, string $station, int $id, ShipmentWorkstationService $workstations)
    {
        $actor = $this->authorizeStation($request, $station);
        $data = $request->validate(['operation_id' => 'nullable|integer|min:1', 'dispatch_id' => 'nullable|integer|min:1']);
        $projection = null;
        if (!empty($data['operation_id'])) {
            abort_unless(in_array($station, ['water_test', 'pack', 'dispatch'], true), 422, '该工位不支持指定发货作业。');
            $query = ShipmentPackingOperation::query();
            if ($station === 'water_test') $query->whereKey($id);
            else $query->where('shipment_id', $id);
            $operation = $query->findOrFail($data['operation_id']);
            abort_unless(ShipmentWorkstationService::stationFor($operation) === $station, 404);
            $projection = $this->operationData($request, (int) $operation->id,
                app(ShipmentPackingApplicationService::class), app(ShipmentOutboundApplicationService::class));
        }
        return response()->json(['data' => $workstations->workstationDetail($station, $id, $actor, $projection, $data['dispatch_id'] ?? null)]);
    }

    public function downloadConfirmedDrawing(Request $request, int $lineId, int $requestRevisionId, ShipmentWorkstationService $workstations)
    {
        $line = $this->referenceLine($request, $lineId, $workstations);
        $sale = $line->orderLine;
        $version = collect((array) data_get($sale->drawing_snapshot, 'confirmed_versions', []))
            ->first(fn ($row) => $requestRevisionId > 0 && (int) ($row['request_revision_id'] ?? 0) === $requestRevisionId
                && !empty($row['confirmed_at']) && (int) ($row['customer_id'] ?? 0) === (int) $sale->order->customer_id);
        abort_unless($version, 404, '该发货行未关联此客户确认版本。');
        $revision = TechnicalDrawingRevision::query()->findOrFail((int) ($version['revision_id'] ?? 0));
        return $this->drawingResponse($request, $revision, $version);
    }

    public function downloadWorkOrderDrawing(Request $request, int $lineId, int $usageId, ShipmentWorkstationService $workstations)
    {
        $line = $this->referenceLine($request, $lineId, $workstations);
        $usage = TechnicalDrawingUsage::query()->with('revision')->where('source_type', 'work_order')
            ->where('active', true)->findOrFail($usageId);
        abort_unless($usage->revision && app(WorkshopReferenceService::class)->hasShipmentWorkOrderDrawing($line, $usage),
            404, '该发货行未关联此工单图纸。');
        return $this->drawingResponse($request, $usage->revision);
    }

    private function referenceLine(Request $request, int $lineId, ShipmentWorkstationService $workstations): SalesShipmentLine
    {
        $actor = $request->attributes->get('erp_user') ?? app(AuthContextService::class)->currentUser($request);
        abort_unless($actor, 401, '未登录或登录已过期。');
        $line = $workstations->visibleReferenceLine($lineId, $actor);
        abort_unless($line->orderLine?->order && (int) $line->shipment->sales_order_id === (int) $line->orderLine->sales_order_id,
            404, '该发货行未关联有效的销售订单明细。');
        return $line;
    }

    private function drawingResponse(Request $request, TechnicalDrawingRevision $revision, ?array $version = null)
    {
        $params = $request->validate(['file_id' => 'nullable|integer|min:0']);
        $file = app(TechnicalDrawingApplicationService::class)->revisionFile(
            $revision, isset($params['file_id']) ? (int) $params['file_id'] : null, $version
        );
        abort_unless(filled($file['storage_path'] ?? null), 404, '该历史图纸原件已清理。');
        $disk = Storage::disk($file['storage_disk']);
        abort_unless($disk->exists($file['storage_path']), 404, '图纸文件不存在。');
        return $disk->response($file['storage_path'], $file['original_name'], [
            'Content-Type' => $file['mime_type'] ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ], 'attachment');
    }

    /** 旧通知只保存作业 ID，在服务端解析工位，避免客户端先读取整份作业再跳页。 */
    public function workstationOperationDetail(Request $request, int $id, ShipmentWorkstationService $workstations)
    {
        $this->authorizeAny($request, ['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality',
            'sales_order.shipment.packing.view', 'sales_order.shipment.view', 'sales_order.shipment.post'], '没有发货作业查看权限。');
        $operation = ShipmentPackingOperation::query()->findOrFail($id);
        $station = ShipmentWorkstationService::stationFor($operation);
        $actor = $this->authorizeStation($request, $station);
        $stationId = $station === 'water_test' ? $id : (int) $operation->shipment_id;
        $projection = $this->operationData($request, $id,
            app(ShipmentPackingApplicationService::class), app(ShipmentOutboundApplicationService::class));
        return response()->json(['data' => $workstations->workstationDetail($station, $stationId, $actor, $projection)]);
    }

    public function workstationPeople(Request $request, ShipmentWorkstationService $workstations)
    {
        $data = $request->validate([
            'station' => 'required|in:pick,pack,dispatch',
            'operation_id' => 'nullable|integer|min:1|exists:erp_production_operations,id',
            'shipment_id' => 'nullable|integer|min:1',
            'shipment_line_ids' => 'nullable|array|max:200', 'shipment_line_ids.*' => 'integer|min:1|distinct',
            'package_ids' => 'nullable|array|max:200', 'package_ids.*' => 'integer|min:1|distinct',
            'packaging_scheme_id' => 'nullable|integer|min:1',
            'keyword' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $actor = $this->authorizeAny($request, ShipmentWorkstationService::executionPermissions($data['station']), '没有选择本工位协同人员的权限。');
        return response()->json(['data' => $workstations->workstationPeople($data, $actor)]);
    }

    public function startPickTask(Request $request, int $id, ShipmentPickTaskService $tasks)
    {
        $actor = $this->authorizeAny($request, ShipmentWorkstationService::executionPermissions('pick'), '没有拣配计时权限。');
        $data = $request->validate([
            'client_command_id' => 'required|string|max:100',
            'companion_employee_ids' => 'nullable|array|max:50',
            'companion_employee_ids.*' => 'integer|min:1|distinct',
        ]);
        return response()->json(['message' => '已开始拣配计时。', 'data' => $tasks->start($id, $data, $actor)]);
    }

    public function pausePickTask(Request $request, int $id, ShipmentPickTaskService $tasks)
    {
        $actor = $this->authorizeAny($request, ShipmentWorkstationService::executionPermissions('pick'), '没有拣配计时权限。');
        $data = $request->validate(['client_command_id' => 'required|string|max:100']);
        return response()->json(['message' => '已暂停拣配计时。', 'data' => $tasks->pause($id, $data, $actor)]);
    }

    public function pickTaskCollaborators(Request $request, int $id, ShipmentPickTaskService $tasks)
    {
        $actor = $this->authorizeAny($request, ShipmentWorkstationService::executionPermissions('pick'), '没有维护拣配协同人员的权限。');
        $data = $request->validate([
            'client_command_id' => 'required|string|max:100',
            'employee_legacy_ids' => 'present|array|max:50',
            'employee_legacy_ids.*' => 'integer|min:1|distinct',
        ]);
        return response()->json(['message' => '协同人员已更新。', 'data' => $tasks->collaborators($id, $data, $actor)]);
    }

    public function startWorkstationLoading(Request $request, int $id, ShipmentWorkstationService $workstations)
    {
        $actor = $this->authorizeAny($request, ShipmentWorkstationService::executionPermissions('dispatch'), '没有发运计时权限。');
        $data = $request->validate([
            'client_command_id' => 'required|string|max:100', 'expected_version' => 'required|integer|min:1',
            'package_ids' => 'nullable|array|max:200', 'package_ids.*' => 'integer|min:1|distinct',
            'shipment_line_ids' => 'nullable|array|max:200', 'shipment_line_ids.*' => 'integer|min:1|distinct',
            'confirm_kitting' => 'nullable|boolean',
            'companion_employee_ids' => 'nullable|array|max:50', 'companion_employee_ids.*' => 'integer|min:1|distinct',
        ]);
        return response()->json(['message' => '已开始发运计时。', 'data' => $workstations->startLoading($id, $data, $actor)]);
    }

    public function pauseWorkstationLoading(Request $request, int $id, ShipmentWorkstationService $workstations)
    {
        $actor = $this->authorizeAny($request, ShipmentWorkstationService::executionPermissions('dispatch'), '没有发运计时权限。');
        $data = $request->validate(['client_command_id' => 'required|string|max:100']);
        return response()->json(['message' => '已暂停发运计时。', 'data' => $workstations->pauseLoading($id, $data, $actor)]);
    }

    public function loadingCollaborators(Request $request, int $id, ShipmentWorkstationService $workstations)
    {
        $actor = $this->authorizeAny($request, ShipmentWorkstationService::executionPermissions('dispatch'), '没有维护发运协同人员的权限。');
        $data = $request->validate([
            'client_command_id' => 'required|string|max:100',
            'expected_version' => 'required|integer|min:1',
            'package_ids' => 'required|array|min:1|max:200', 'package_ids.*' => 'integer|min:1|distinct',
            'employee_legacy_ids' => 'present|array|max:50', 'employee_legacy_ids.*' => 'integer|min:1|distinct',
        ]);
        return response()->json(['message' => '发运协同人员已更新。', 'data' => $workstations->loadingCollaborators($id, $data, $actor)]);
    }

    public function saveSupervisorNotes(Request $request, int $id, OperationNoteService $notes)
    {
        $actor = $this->authorizeAny($request, ['sales_order.shipment.post', 'sales_order.shipment.packing.configure', 'production.work_order.edit'], '没有维护发货主管备注的权限。');
        $shipment = $this->visibleShipment($id, $actor);
        $data = $request->validate([
            'packing_operation_id' => 'nullable|integer|min:1', 'pick_task_id' => 'nullable|integer|min:1',
            'stage_key' => 'nullable|string|max:64',
            'content' => 'present|nullable|string|max:1000',
        ]);
        $notes->saveShipmentSupervisorNote($shipment, $data, $actor);
        return response()->json(['message' => '主管备注已保存。', 'data' => $notes->shipmentStageNotes($shipment->fresh())]);
    }

    public function pickAndStage(Request $request, \App\Services\Erp\ShipmentWorkstationService $workstations)
    {
        $actor = $this->authorizeAny($request, ShipmentWorkstationService::executionPermissions('pick'), '没有拣配移至待发区的权限。');
        $data = $request->validate([
            'client_command_id' => 'required|string|max:100',
            'expected_version' => 'sometimes|integer|min:1',
            'staging_location_id' => 'required|integer|min:1',
            'sales_order_id' => 'nullable|integer|min:1',
            'shipment_id' => 'nullable|integer|min:1',
            'shipment_line_ids' => 'nullable|array|max:200',
            'shipment_line_ids.*' => 'integer|min:1|distinct',
            'lines' => 'nullable|array|max:200',
            'lines.*.sales_order_fulfillment_id' => 'required_with:lines|integer|min:1',
            'lines.*.base_qty' => 'required_with:lines|numeric|min:0.00000001',
            'lines.*.inventory_serial_ids' => 'nullable|array|max:200',
            'lines.*.inventory_serial_ids.*' => 'integer|min:1|distinct',
            'picked_serial_ids' => 'nullable|array|max:200',
            'picked_serial_ids.*' => 'integer|min:1|distinct',
            'picked_serial_nos' => 'nullable|array|max:200',
            'picked_serial_nos.*' => 'string|max:120|distinct',
            'line_serials' => 'nullable|array|max:200',
            'line_serials.*.shipment_line_id' => 'required|integer|min:1|distinct',
            'line_serials.*.picked_serial_ids' => 'nullable|array|max:200',
            'line_serials.*.picked_serial_ids.*' => 'integer|min:1|distinct',
            'line_serials.*.picked_serial_nos' => 'nullable|array|max:200',
            'line_serials.*.picked_serial_nos.*' => 'string|max:120|distinct',
            'companion_employee_ids' => 'nullable|array|max:50',
            'companion_employee_ids.*' => 'integer|min:1|distinct',
            'remark' => 'nullable|string|max:500',
        ]);
        return response()->json(['message' => '已拣配并移至待发区。', 'data' => $workstations->pickAndStage($data, $actor)]);
    }

    public function startWorkstationPacking(Request $request, int $id, \App\Services\Erp\ShipmentWorkstationService $workstations)
    {
        $actor = $this->authorize($request, 'sales_order.shipment.packing.execute');
        $data = $request->validate([
            'expected_version' => 'required|integer|min:1',
            'client_command_id' => 'required|string|max:100',
            'shipment_line_ids' => 'required|array|min:1|max:200',
            'shipment_line_ids.*' => 'required|integer|min:1|distinct',
            'packaging_scheme_id' => 'nullable|integer|min:1',
            'companion_employee_ids' => 'nullable|array|max:50',
            'companion_employee_ids.*' => 'integer|min:1|distinct',
            'remark' => 'nullable|string|max:500',
        ]);
        return response()->json(['message' => '已建包并开始包装计时。', 'data' => $workstations->startPacking($id, $data, $actor)]);
    }

    public function dispatchWorkstation(Request $request, int $id, \App\Services\Erp\ShipmentWorkstationService $workstations)
    {
        $actor = $this->authorizeAny($request, ['sales_order.shipment.dispatch', 'sales_order.shipment.packing.execute'], '没有确认发运的权限。');
        $data = $request->validate([
            'expected_version' => 'required|integer|min:1',
            'client_command_id' => 'required|string|max:100',
            'delivery_mode' => 'required|in:dispatch,pickup',
            'package_ids' => 'nullable|array|max:200',
            'package_ids.*' => 'integer|min:1|distinct',
            'shipment_line_ids' => 'nullable|array|max:200',
            'shipment_line_ids.*' => 'integer|min:1|distinct',
            'carrier_name' => 'nullable|string|max:120',
            'tracking_no' => 'nullable|string|max:120',
            'companion_employee_ids' => 'nullable|array|max:50',
            'companion_employee_ids.*' => 'integer|min:1|distinct',
        ] + ProductionMediaService::rules());
        return response()->json(['message' => '已确认发运并完成正式出库。', 'data' => $workstations->dispatchFromWorkstation($id, $data, $actor)]);
    }

    private function operationQuery(string $keyword, bool $history = false)
    {
        $statuses = ['draft', 'pending_outbound', 'prepared', 'partially_shipped', 'outbound_posted'];
        if ($history) $statuses = array_merge($statuses, ['shipped', 'completed']);
        return ShipmentPackingOperation::query()->whereHas('shipment', fn ($q) => $q->whereIn('shipment_status', $statuses))
            ->when(trim($keyword) !== '', function ($q) use ($keyword) {
                $like = '%'.trim($keyword).'%';
                $q->where(fn ($match) => $match->where('operation_name_snapshot', 'like', $like)
                    ->orWhereHas('shipment', fn ($shipment) => $shipment->where('shipment_no', 'like', $like)
                        ->orWhereHas('order', fn ($order) => $order->where('sales_order_no', 'like', $like)))
                    ->orWhereHas('package.packingContents', fn ($content) => $content
                        ->whereRaw('JSON_CONTAINS(erp_shipment_packing_operations.packing_content_ids, CAST(erp_shipment_packing_contents.id AS JSON))')
                        ->whereHas('shipmentLine.orderLine', fn ($line) => $line->where(fn ($names) => $names->where('item_name', 'like', $like)
                            ->orWhere('product_name', 'like', $like)->orWhere('sku_name', 'like', $like)))));
            });
    }

    private function qualityQuery(object $actor, string $keyword)
    {
        $auth = app(AuthContextService::class);
        abort_unless($auth->isSuperAdmin($actor) || in_array('sales_order.shipment.packing.quality', $auth->permissionCodes($actor), true),
            403, '没有发货质检权限。');
        // 和质检详情使用相同的人员范围，不引入跨工序出库摘要。按当前轮次逐台待检，不能只筛作业总状态。
        $query = $this->operationQuery($keyword)->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
            ->whereHas('package.packingContents', fn ($content) => $content->current()
                ->whereRaw('JSON_CONTAINS(erp_shipment_packing_operations.packing_content_ids, CAST(erp_shipment_packing_contents.id AS JSON))'))
            ->where(fn ($pending) => $this->includePendingQuality($pending));
        $this->applyExecutionScope($query, $actor);
        return ShipmentOperationCapabilities::whereCapability($query, 'is_dispatch_step', false);
    }

    public function operations(Request $request, ShipmentPackingApplicationService $service, ShipmentOutboundApplicationService $outbound)
    {
        $actor = $this->authorizeExecutionRead($request);
        $filters = $request->validate(['unfinished' => 'nullable|boolean', 'include_summary' => 'nullable|boolean',
            'scope' => 'nullable|in:mine,available,done,all,quality', 'include_counts' => 'nullable|boolean'] + self::OPERATION_FILTERS);
        $me = (int) $actor->legacy_id;
        $auth = app(AuthContextService::class);
        $super = $auth->isSuperAdmin($actor);
        $permissions = $super ? [] : $auth->permissionCodes($actor);
        $quality = $super || in_array('sales_order.shipment.packing.quality', $permissions, true);
        // 和生产任务一样分「我的」（我接的或协同、没做完；有质检权限的含待质检）「可接」（轮到了还没人接）「做完的」
        $execute = $super || in_array('sales_order.shipment.packing.execute', $permissions, true);
        $scoped = function ($q, ?string $scope) use ($me, $quality, $execute, $outbound) {
            // 变更撤行后，同包其他商品仍可能有效，待办和计数只认本作业关联的有效内容。
            if (in_array($scope, ['mine', 'available'], true)) {
                $q->whereHas('package.packingContents', fn ($content) => $content->current()
                    ->whereRaw('JSON_CONTAINS(erp_shipment_packing_operations.packing_content_ids, CAST(erp_shipment_packing_contents.id AS JSON))'));
            }
            $mine = fn ($w) => $w->where(fn ($x) => $x->whereHas('participants', fn ($p) => $p->where('employee_legacy_id', $me)->where('is_active', true))
                ->when($quality, fn ($y) => $this->includePendingQuality($y)));
            return match ($scope) {
                'mine' => $q->where(function ($work) use ($mine, $execute, $outbound, $me) {
                    $work->where(fn ($active) => $mine($active)->whereNotIn('status', ['COMPLETED', 'CANCELLED']));
                    if ($execute) $work->orWhere(fn ($pending) => $outbound->includeOutboundWork($pending, $me));
                }),
                'available' => ShipmentPackingApplicationService::forConfiguredWorker(
                    app(\App\Services\Erp\ShipmentPackingKittingService::class)->preparationCandidates($q)->whereNull('owner_legacy_id'), $me),
                'done' => $q->where('status', 'COMPLETED')->where(fn ($work) => $work
                    ->whereHas('participants', fn ($p) => $p->where('employee_legacy_id', $me))
                    ->when($execute, fn ($team) => $team->orWhere(fn ($op) => $outbound->includeOutboundWork($op, $me, true)))),
                default => $q,
            };
        };
        $qualityOnly = $request->input('scope') === 'quality';
        $keyword = (string) $request->input('keyword');
        $query = $qualityOnly ? $this->qualityQuery($actor, $keyword)
            : $this->operationQuery($keyword, in_array($request->input('scope'), ['done', 'all'], true));
        $query
            ->when($request->filled('shipment_id'), fn ($q) => $q->where('shipment_id', $request->integer('shipment_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->boolean('unfinished'), fn ($q) => $q->where(function ($work) use ($execute, $outbound, $me) {
                $work->whereNotIn('status', ['COMPLETED', 'CANCELLED']);
                if ($execute) $work->orWhere(fn ($pending) => $outbound->includeOutboundWork($pending, $me));
            }));
        ShipmentWorkstationService::filterOperations($query, $filters);
        if (!$qualityOnly) $this->applyOperationReadScope($query, $actor);
        $counts = !$qualityOnly && $request->boolean('include_counts') ? ['mine' => $scoped(clone $query, 'mine')->count(), 'available' => $scoped(clone $query, 'available')->count()] : null;
        $scoped($query, $request->input('scope'));
        $stations = app(ShipmentWorkstationService::class);
        $summary = [];
        if ($qualityOnly && $request->boolean('include_summary')) {
            $summary = $stations->stationOverview($actor);
        } elseif ($request->boolean('include_summary')) {
            // 旧客户端仍读取三个汇总键；分组与工位派发共用互斥规则，避免组合能力重复计数。
            $countsByStation = [];
            foreach (['water_test' => 'water_test', 'packing' => 'pack', 'loading' => 'dispatch'] as $key => $station) {
                $countsByStation[$key] = ShipmentWorkstationService::stationQuery(clone $query, $station)->count();
            }
            $summary = ['summary' => ['total' => array_sum($countsByStation)] + $countsByStation] + $stations->stationOverview($actor);
        }
        $page = $query->orderBy('shipment_id')->orderBy('package_id')->orderBy('sequence')->orderBy('id')->paginate($this->pageSize($request));
        if ($qualityOnly && $request->boolean('include_counts')) $counts = ['quality' => $page->total()];
        $fullAccess = $this->executionIds($page->getCollection()->modelKeys(), $actor);
        $listOperations = $page->getCollection()->filter(fn ($op) => isset($fullAccess[$op->id]));
        $facts = new ShipmentPackingReadContext($listOperations, $me, true);
        app(OperationNoteService::class)->preloadShipments($listOperations->pluck('shipment')->filter()->unique('id'));
        $page->getCollection()->loadMissing('shipment');
        app(OrderBrief::class)->preload($page->getCollection()->pluck('shipment.sales_order_id')->filter()->unique()->all());
        $previews = $stations->operationPreviews($listOperations, $facts, $actor);
        $page->setCollection($page->getCollection()->map(function ($op) use ($fullAccess, $service, $me, $facts, $stations, $qualityOnly, $previews) {
            if (!isset($fullAccess[$op->id])) return $this->dispatchSummary($op) + ['next_step' => null];
            $row = $service->listProjection($op, $me, $facts);
            if ($qualityOnly) $row = $stations->withContentDetails($row, $facts->contents);
            return $row + ['station' => ShipmentWorkstationService::stationFor($op), 'next_step' => $previews[$op->id] ?? null];
        }));
        return response()->json(['data' => $page] + ($counts === null ? [] : ['counts' => $counts]) + $summary);
    }

    public function operation(Request $request, int $id, ShipmentPackingApplicationService $service, ShipmentOutboundApplicationService $outbound)
    {
        return response()->json(['data' => $this->operationData($request, $id, $service, $outbound)]);
    }

    /** 单条与工位深链共用人员可见范围、只读动作屏蔽及跨工序摘要，合并请求不能扩大权限。 */
    private function operationData(Request $request, int $id, ShipmentPackingApplicationService $service, ShipmentOutboundApplicationService $outbound): array
    {
        $actor = $this->authorizeAny($request, ['sales_order.shipment.packing.view', 'sales_order.shipment.view',
            'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality', 'sales_order.shipment.post'], '没有包装作业查看权限。');
        $auth = app(AuthContextService::class);
        $codes = $auth->permissionCodes($actor);
        $executionRead = ShipmentPackingOperation::query()->whereKey($id);
        $this->applyOperationReadScope($executionRead, $actor);
        if (! $auth->isSuperAdmin($actor)
            && (! array_intersect(['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality'], $codes) || ! $executionRead->exists())) {
            $managed = in_array('sales_order.shipment.post', $codes, true)
                ? app(ShipmentWorkstationService::class)->managedPackingOperation($id, $actor) : null;
            if ($managed) {
                $operation = $managed;
            } else {
                abort_unless(array_intersect(['sales_order.shipment.packing.view', 'sales_order.shipment.view'], $codes), 403, '没有该作业的查看权限。');
                $operation = ShipmentPackingOperation::query()->findOrFail($id);
                $this->visibleShipment((int) $operation->shipment_id, $actor, true);
            }
            $data = $service->projection($operation, (int) $actor->legacy_id, $this->laborFilters($request));
            $actualReport = $data['actual_material_report'];
            // 只读角色保留完整详情，所有嵌套动作一并禁用，不能通过逐台/齐套投影重新露出写入口。
            array_walk_recursive($data, function (&$value, $key): void { if (is_bool($value) && (str_starts_with((string) $key, 'can_'))) $value = false; });
            // 跨人员的发货管理权限只恢复实耗动作，不授予接单、工时、齐套或质检权限。
            if ($managed) $data['actual_material_report'] = $actualReport;
            $data['allowed_actions'] = array_fill_keys(array_keys($data['allowed_actions'] ?? []), false);
            foreach ($data['serial_results'] as &$serial) $serial['allowed_actions'] = array_fill_keys(array_keys($serial['allowed_actions']), false);
            unset($serial);
            return $data + ['shipment_progress_status' => SalesShipment::query()->whereKey($operation->shipment_id)->withProgress()->firstOrFail()->shipment_progress_status];
        }
        $operation = $this->visibleOperation($id, $actor, true);
        $me = (int) $actor->legacy_id;
        $status = $outbound->operationStatus($operation, $me);
        $progress = SalesShipment::query()->whereKey($operation->shipment_id)->withProgress()->firstOrFail()->shipment_progress_status;
        if (! $this->executionIds([$id], $actor)) {
            return $this->dispatchSummary($operation)
                + ['shipment_progress_status' => $progress, 'outbound' => collect($status)->only(['actual_dispatch', 'can_add_tracking', 'can_dispatch', 'dispatch_block_reason', 'dispatch_package_nos'])->all()];
        }
        return $service->projection($operation, $me, $this->laborFilters($request)) + ['shipment_progress_status' => $progress, 'outbound' => $status];
    }

    private function executionIds(array $ids, object $actor): array
    {
        $query = ShipmentPackingOperation::query()->whereKey($ids);
        $this->applyExecutionScope($query, $actor);
        return $query->pluck('id')->flip()->all();
    }

    /** 跨工序仅展示包裹、产品和发运放行结果，工时、分摊和现场资料仍按原工序权限读取。 */
    private function dispatchSummary(ShipmentPackingOperation $op): array
    {
        return $op->only(['id', 'shipment_id', 'package_id', 'status', 'sequence', 'business_version', 'planned_base_qty', 'completed_base_qty'])
            + ['dispatch_only' => true, 'operation_name' => $op->operation_name_snapshot, 'shipment_no' => $op->shipment->shipment_no,
                'order_info' => OrderBrief::shipmentFunding(app(OrderBrief::class)->forSalesOrder((int) $op->shipment->sales_order_id)),
                'sales_order_no' => $op->shipment->order->sales_order_no, 'package_no' => $op->package->package_no,
                'contents' => $op->contents()->current()->with('shipmentLine.orderLine')->get()->map(fn ($content) => [
                    'product_name' => $content->shipmentLine->orderLine?->product_name, 'item_name' => $content->shipmentLine->orderLine?->item_name,
                    'base_qty' => $content->base_qty])->all()];
    }

    public function dispatchChoices(Request $request, int $id, ShipmentOutboundApplicationService $outbound)
    {
        $actor = $this->authorize($request, 'sales_order.shipment.packing.execute');
        $request->validate(['page' => 'nullable|integer|min:1']);
        return response()->json($outbound->dispatchChoices($this->visibleOperation($id, $actor, true), $actor, $request->integer('page', 1)));
    }

    public function action(Request $request, int $id, ShipmentPackingApplicationService $service)
    {
        $actor = $this->authorize($request, $request->input('action') === 'inspect'
            ? 'sales_order.shipment.packing.quality' : 'sales_order.shipment.packing.execute');
        abort_if($request->input('action') === 'request_dispatch', 422,
            'request_dispatch 已废弃：发货前不再提交仓库审核，请更新页面，在包装前完成齐套核对，货物交付后直接确认发货。');
        $this->visibleOperation($id, $actor, in_array($request->input('action'), ['dispatch_now', 'add_tracking'], true));
        $data = $request->validate(['action' => 'required|in:claim,collaborators,start,pause,materials,complete,inspect,confirm_dispatch,dispatch_now,confirm_kitting,request_products,withdraw_outbound,add_tracking',
            'expected_version' => 'required|integer|min:1', 'client_command_id' => 'required|string|max:100',
            'application_id' => 'required_if:action,confirm_dispatch,withdraw_outbound|integer|min:1',
            'delivery_mode' => 'required_if:action,dispatch_now|in:dispatch,pickup',
            'package_ids' => 'sometimes|array|min:1|max:1000', 'package_ids.*' => 'required|integer|min:1|distinct',
            'expected_shipment_version' => 'required_with:package_ids|integer|min:1',
            'kitting_fingerprint' => 'required_if:action,confirm_kitting|string|size:64',
            'products' => 'required_if:action,request_products|array|min:1|max:1000',
            'products.*.content_id' => 'required|integer|min:1|distinct',
            'products.*.base_qty' => 'required|numeric|min:0.00000001',
            'carrier_name' => 'nullable|string|max:120', 'tracking_no' => 'required_if:action,add_tracking|nullable|string|max:120',
            'dispatch_id' => 'required_if:action,add_tracking|integer|min:1',
            'employee_legacy_ids' => 'nullable|array|max:100', 'employee_legacy_ids.*' => 'integer|distinct',
            'completed_base_qty' => 'required_if:action,complete|numeric|min:0.00000001',
            'inventory_serial_ids' => 'nullable|array|max:1000', 'inventory_serial_ids.*' => 'integer|min:1|distinct',
            'repair_location_id' => 'nullable|integer|min:1', 'return_operation_id' => 'nullable|integer|min:1',
            'materials' => 'required_if:action,materials|array|min:1|max:100',
            'materials.*.inventory_balance_id' => 'required|integer', 'materials.*.base_qty' => 'required|numeric|min:0.00000001',
            'materials.*.inventory_serial_ids' => 'nullable|array', 'materials.*.inventory_serial_ids.*' => 'integer|distinct',
            'materials.*.usage_dimensions' => 'nullable|array:length_mm,width_mm,thickness_mm',
            'materials.*.usage_dimensions.length_mm' => 'nullable|numeric|min:0.01|max:9999999999.99',
            'materials.*.usage_dimensions.width_mm' => 'nullable|numeric|min:0.01|max:9999999999.99',
            'materials.*.usage_dimensions.thickness_mm' => 'nullable|numeric|min:0.001|max:9999999999.999',
            'materials.*.usage_remark' => 'nullable|string|max:500',
            'materials.*.area_usage' => 'nullable|array:board_length_mm,board_width_mm,pieces,remnant',
            'materials.*.area_usage.board_length_mm' => 'required_with:materials.*.area_usage|numeric|min:1|max:999999',
            'materials.*.area_usage.board_width_mm' => 'required_with:materials.*.area_usage|numeric|min:1|max:999999',
            'materials.*.area_usage.remnant' => 'required_with:materials.*.area_usage|in:return,loss',
            'materials.*.area_usage.pieces' => 'required_with:materials.*.area_usage|array|min:1|max:50',
            'materials.*.area_usage.pieces.*.length_mm' => 'required|numeric|min:1|max:999999',
            'materials.*.area_usage.pieces.*.width_mm' => 'required|numeric|min:1|max:999999',
            'materials.*.area_usage.pieces.*.qty' => 'required|integer|min:1|max:10000',
            'materials.*.physical_material_ids' => 'nullable|array', 'materials.*.physical_material_ids.*' => 'integer|distinct'] + ProductionMediaService::rules());
        if ($data['action'] === 'inspect') $data += $request->validate(['result' => 'required|in:passed,failed', 'reason' => 'nullable|string|max:500',
            'complete_before_inspect' => 'sometimes|boolean']);
        return response()->json(['message' => '发货作业已更新', 'data' => $service->action($id, $data['action'], $data, $actor)]);
    }

    public function people(Request $request, int $id)
    {
        $actor = $this->authorize($request, 'sales_order.shipment.packing.execute');
        $op = $this->visibleOperation($id, $actor);
        abort_unless((int) $op->owner_legacy_id === (int) $actor->legacy_id, 403, '只有接单人可以选择协同人。');
        $query = DB::table('erp_legacy_admin_users')->whereNull('deleted_at')
            ->whereIn(DB::raw('LOWER(TRIM(status))'), ['normal', 'active'])
            ->where('legacy_id', '!=', $actor->legacy_id)
            ->when($request->filled('department_id'), fn ($q) => $q->whereIn('legacy_id', DB::table('erp_department_users')->where('department_legacy_id', $request->integer('department_id'))->select('user_legacy_id')))
            ->when($request->filled('keyword'), fn ($q) => $q->where(fn ($w) => $w->where('username', 'like', '%'.$request->input('keyword').'%')->orWhere('nickname', 'like', '%'.$request->input('keyword').'%')))
            ->orderBy('legacy_id');
        // Pagination stays server-side; candidates lacking execution permission remain excluded
        // by the same authoritative permission query used when the owner saves the selection.
        $ids = DB::table('erp_rbac_user_roles as ur')->join('erp_rbac_role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
            ->join('erp_rbac_permissions as p', 'p.id', '=', 'rp.permission_id')->join('erp_rbac_roles as r', 'r.id', '=', 'ur.role_id')
            ->where('r.enabled', true)->where('p.enabled', true)->where('p.code', 'sales_order.shipment.packing.execute')->select('ur.user_legacy_id');
        $query->where(fn ($q) => $q->whereIn('legacy_id', $ids)->orWhereIn('legacy_id', AuthContextService::superAdminIdsQuery()));
        $workers = \App\Models\Erp\ProductionOperationWorker::query()->where('operation_id', $op->operation_id)->pluck('employee_legacy_id');
        if ($op->operation_id && $workers->isNotEmpty()) $query->whereIn('legacy_id', $workers);
        // 协同人须同时是业务员档案中有效的生产工人。
        $staff = app(\App\Services\Erp\BusinessStaffService::class);
        $staff->ensureBackfilled();
        $staff->applyActive($query, 'production_worker');
        return response()->json(['data' => $query->paginate($this->pageSize($request), ['legacy_id', 'username', 'nickname']),
            'departments' => $request->boolean('include_departments') ? DB::table('erp_departments')->whereNull('deleted_at')->orderBy('sort')->get(['legacy_id as id', 'parent_legacy_id as parent_id', 'name']) : null]);
    }

    private function actualMaterialActor(Request $request, int $id): object
    {
        $actor = $this->authorizeAny($request, ['sales_order.shipment.packing.execute', 'sales_order.shipment.post'], '没有办理发货实耗的权限。');
        $auth = app(AuthContextService::class);
        if ($auth->isSuperAdmin($actor)) return $actor;
        $codes = $auth->permissionCodes($actor);
        if (in_array('sales_order.shipment.post', $codes, true)
            && app(ShipmentWorkstationService::class)->managedPackingOperation($id, $actor, materialsOnly: true)) return $actor;
        abort_unless(in_array('sales_order.shipment.packing.execute', $codes, true), 403, '没有该作业的现场实耗权限。');
        $this->visibleOperation($id, $actor);
        return $actor;
    }

    public function actualMaterialCandidates(Request $request, int $id, ShipmentPackingActualMaterialService $reports)
    {
        $actor = $this->actualMaterialActor($request, $id);
        $filters = $request->validate(['category_id' => 'nullable|integer|min:1', 'keyword' => 'nullable|string|max:120',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:50']);
        return response()->json(['data' => $reports->candidates($id, $filters, $actor)]);
    }

    public function recordActualMaterial(Request $request, int $id, ShipmentPackingActualMaterialService $reports)
    {
        $actor = $this->actualMaterialActor($request, $id);
        $result = $reports->record($id, $request->only(['item_id', 'qty', 'remark', 'area_usage', 'client_command_id']), $actor);
        return response()->json(['message' => '实耗材料已登记并扣减库存。', 'data' => $result], 201);
    }

    public function revokeActualMaterial(Request $request, int $id, int $materialId, ShipmentPackingActualMaterialService $reports)
    {
        $actor = $this->actualMaterialActor($request, $id);
        return response()->json(['message' => '已撤销现场实耗并退回原库存。', 'data' => $reports->revoke($id, $materialId, $actor)]);
    }

    public function materialSources(Request $request, int $id)
    {
        $actor = $this->authorize($request, 'sales_order.shipment.packing.execute');
        $op = $this->visibleOperation($id, $actor);
        abort_unless((int) $op->owner_legacy_id === (int) $actor->legacy_id, 403, '只有接单人可以登记实际用料。');
        $itemIds = collect($op->packaging_materials_snapshot ?? [])->pluck('component_item_id');
        $query = InventoryBalance::query()->with(['item', 'warehouse', 'location', 'unit.standardUnit'])
            ->whereIn('item_id', $itemIds)->where('quantity_available', '>', 0)
            ->whereHas('item', fn ($q) => app(ItemManagementScopeService::class)->applyScope($q, 'factory')->where('status', 'enabled'))
            ->whereHas('warehouse', fn ($q) => $q->whereIn('status', ['enabled', 'active']))
            ->whereHas('location', fn ($q) => $q->whereIn('status', ['enabled', 'active']))
            ->when($request->filled('category_id'), fn ($q) => $q->whereHas('item', fn ($w) => $w->where('category_id', $request->integer('category_id'))))
            ->when($request->filled('keyword'), fn ($q) => $q->whereHas('item', fn ($w) => $w->where(fn ($n) => $n->where('item_code', 'like', '%'.$request->input('keyword').'%')->orWhere('item_name', 'like', '%'.$request->input('keyword').'%')->orWhere('spec', 'like', '%'.$request->input('keyword').'%'))));
        $page = $query->orderBy('id')->paginate($this->pageSize($request));
        $page->setCollection($page->getCollection()->map(function ($balance): array {
            $unit = app(\App\Services\Erp\UnitConversionDomainService::class)->canonicalUnit($balance->unit);
            return ['id' => (int) $balance->id,
            'item_id' => (int) $balance->item_id, 'item_code' => $balance->item?->item_code, 'item_name' => $balance->item?->item_name,
            'spec' => $balance->item?->spec, 'unit_name' => $unit?->unit_name,
            'unit_decimal_places' => ShipmentPackingMaterialUsagePolicy::stockPlaces($unit), 'unit_allow_decimal' => $unit ? (bool) $unit->allow_decimal : null,
            'warehouse_name' => $balance->warehouse?->warehouse_name, 'location_name' => $balance->location?->location_name,
            'batch_no' => $balance->batch_no, 'quantity_available' => $balance->quantity_available,
            'physical' => $balance->item?->materialManagementMode() === 'physical',
            'serial_tracking_mode' => $balance->item?->serialTrackingMode() ?? 'none'] + ($balance->item?->cuttingSpec($unit) ?? []);
        }));
        return response()->json(['data' => $page,
            'categories' => $request->boolean('include_categories') ? ItemCategory::where('management_scope', 'factory')
                ->orderBy('sort_order')->get(ItemCategory::TREE_COLUMNS) : null]);
    }

    public function materialIdentities(Request $request, int $id)
    {
        $actor = $this->authorize($request, 'sales_order.shipment.packing.execute');
        $op = $this->visibleOperation($id, $actor);
        abort_unless((int) $op->owner_legacy_id === (int) $actor->legacy_id, 403);
        $balance = InventoryBalance::query()->whereIn('item_id', collect($op->packaging_materials_snapshot ?? [])->pluck('component_item_id'))
            ->whereHas('item', fn ($q) => app(ItemManagementScopeService::class)->applyScope($q, 'factory'))
            ->findOrFail($request->integer('inventory_balance_id'));
        $physical = $balance->item?->materialManagementMode() === 'physical';
        if ($physical) {
            // Physical stock belongs to its current warehouse holding; dimensions
            // live in JSON. Querying nonexistent balance/size columns hid real plate identities.
            $query = DB::table('erp_material_physicals as physical')->join('erp_material_holdings as holding', 'holding.id', '=', 'physical.current_holding_id')
                ->where('physical.item_id', $balance->item_id)->where('holding.inventory_balance_id', $balance->id)
                ->where('holding.position_type', 'WAREHOUSE')->where('holding.status', 'ACTIVE')->where('physical.status', 'AVAILABLE');
            if ($request->filled('keyword')) $query->where('physical.physical_no', 'like', '%'.trim((string) $request->input('keyword')).'%');
            $page = $query->orderBy('physical.id')->paginate($this->pageSize($request), [
                'physical.id', 'physical.physical_no', 'physical.shape', 'physical.root_physical_id', 'physical.parent_physical_id', 'physical.dimensions',
            ]);
            $physicals = app(\App\Services\Erp\MaterialPhysicalService::class);
            $item = $balance->item->loadMissing('unit.standardUnit');
            $unitName = $item->cuttingSpec()['unit_name'];
            $page->through(function ($row) use ($physicals, $item, $unitName) {
                $row->dimensions = json_decode($row->dimensions ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                $row->inventory_qty = $physicals->inventoryQuantity($item, $row);
                $row->unit_name = $unitName;
                foreach (['length_mm', 'width_mm', 'thickness_mm', 'area_m2'] as $field) $row->{$field} = $row->dimensions[$field] ?? null;
                unset($row->dimensions);
                return $row;
            });
            return response()->json(['data' => $page]);
        }
        $query = DB::table('erp_inventory_serials')->where('inventory_balance_id', $balance->id)->where('item_id', $balance->item_id)->where('serial_status', 'available');
        if ($request->filled('keyword')) $query->where('serial_no', 'like', '%'.trim((string) $request->input('keyword')).'%');
        return response()->json(['data' => $query->orderBy('id')->paginate($this->pageSize($request), ['id', 'serial_no'])]);
    }

    private function visibleShipment(int $id, object $actor, bool $includeShared = false): SalesShipment
    {
        return SalesShipment::query()->whereHas('order', fn ($q) => app(SalesOrderVisibilityService::class)->apply($q, $actor, $includeShared))->findOrFail($id);
    }

    public function visibleRepairShipment(int $id, int $lineId, object $actor): SalesShipment
    {
        $operations = ShipmentPackingOperation::query()->where('shipment_id', $id)->whereExists(fn ($q) => $q
            ->selectRaw('1')->from('erp_shipment_packing_contents as content')->where('content.shipment_line_id', $lineId)
            ->whereColumn('content.package_id', 'erp_shipment_packing_operations.package_id')
            ->whereRaw('JSON_CONTAINS(erp_shipment_packing_operations.packing_content_ids, CAST(content.id AS JSON))'));
        $this->applyExecutionScope($operations, $actor);
        abort_unless($operations->exists(), 403, '无权办理该设备的返修返回。');
        return SalesShipment::query()->findOrFail($id);
    }

    private function visibleOperation(int $id, object $actor, bool $includeDispatch = false): ShipmentPackingOperation
    {
        $query = ShipmentPackingOperation::query();
        if ($includeDispatch) $this->applyOperationReadScope($query, $actor);
        else $this->applyExecutionScope($query, $actor);
        return $query->findOrFail($id);
    }

    private function applyOperationReadScope($query, object $actor): void
    {
        $auth = app(AuthContextService::class);
        if ($auth->isSuperAdmin($actor)) return;
        $query->where(fn ($visible) => $visible->where(fn ($own) => $this->applyExecutionScope($own, $actor))
            ->when(in_array('sales_order.shipment.packing.execute', $auth->permissionCodes($actor), true),
                fn ($work) => $work->orWhere(fn ($last) => app(ShipmentOutboundApplicationService::class)
                    ->includeOutboundWork($last, (int) $actor->legacy_id, true))));
    }

    private function applyExecutionScope($query, object $actor): void
    {
        $auth = app(AuthContextService::class);
        if ($auth->isSuperAdmin($actor)) return;
        // 数据范围为 all 也不能让普通员工绕过工序人员配置；参与过的作业仍可回看。
        $query->where(fn ($visible) => $visible
            ->where(fn ($eligible) => ShipmentPackingApplicationService::forConfiguredWorker($eligible, (int) $actor->legacy_id))
            ->orWhereHas('participants', fn ($p) => $p->where('employee_legacy_id', $actor->legacy_id))
            ->orWhere('inspected_by_legacy_id', $actor->legacy_id)
            ->orWhereExists(fn ($inspected) => $inspected->selectRaw('1')->from('erp_shipment_serial_results as historical_result')
                ->whereColumn('historical_result.operation_id', 'erp_shipment_packing_operations.id')
                ->where('historical_result.inspected_by_legacy_id', $actor->legacy_id)));
        if ($auth->dataScope($actor) === 'all') return;
        // Public ready work is claimable by an authorized worker. Claimed work and its
        // collaboration details are visible only to selected participants in self scope.
        $query->where(fn ($q) => $q->where(fn ($ready) => app(\App\Services\Erp\ShipmentPackingKittingService::class)->preparationCandidates($ready)->whereNull('owner_legacy_id'))
            ->orWhereHas('participants', fn ($p) => $p->where('employee_legacy_id', $actor->legacy_id))
            ->orWhere('inspected_by_legacy_id', $actor->legacy_id)
            // 逐台检验的判定人记在逐台结果上；工序完成后质检员仍可回看自己判定过的工序。
            ->orWhereExists(fn ($inspected) => $inspected->selectRaw('1')->from('erp_shipment_serial_results as inspected')
                ->whereColumn('inspected.operation_id', 'erp_shipment_packing_operations.id')->where('inspected.inspected_by_legacy_id', $actor->legacy_id))
            ->when(in_array('sales_order.shipment.packing.quality', $auth->permissionCodes($actor), true), fn ($quality) => $this->includePendingQuality($quality)));
    }

    private function includePendingQuality($query): void
    {
        // 同包裹部分设备待检时，总状态仍可为进行中；权限范围和“我的”必须使用同一逐台口径。
        $query->orWhere('status', 'WAIT_QUALITY')
            ->orWhereExists(fn ($pending) => $pending->selectRaw('1')->from('erp_shipment_serial_results as result')
                ->join('erp_sales_shipment_lines as line', 'line.id', '=', 'result.shipment_line_id')
                ->whereColumn('result.operation_id', 'erp_shipment_packing_operations.id')->whereColumn('result.round', 'line.quality_round')
                ->where('line.line_status', 'prepared')->where('result.status', 'wait_quality'));
    }

    private function authorizeExecutionRead(Request $request): object
    {
        $auth = app(AuthContextService::class); $actor = $auth->currentUser($request);
        abort_unless($actor, 401, '未登录或登录已过期。');
        abort_unless($auth->isSuperAdmin($actor) || array_intersect(['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality'], $auth->permissionCodes($actor)), 403, '没有包装作业查看权限。');
        return $actor;
    }

    private function authorizeStation(Request $request, string $station): object
    {
        return $this->authorizeAny($request, match ($station) {
            'pick' => ['sales_order.shipment.post', 'sales_order.shipment.view', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.view', 'inventory.outbound.execute'],
            'dispatch' => ['sales_order.shipment.dispatch', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.view'],
            'water_test' => ['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality', 'sales_order.shipment.packing.view'],
            'pack' => ['sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality', 'sales_order.shipment.packing.view', 'sales_order.shipment.post'],
            default => abort(404),
        }, '没有该发货工位的查看权限。');
    }

    private function authorizeAny(Request $request, array $codes, string $message): object
    {
        $auth = app(AuthContextService::class); $actor = $auth->currentUser($request);
        abort_unless($actor, 401, '未登录或登录已过期。');
        abort_unless($auth->isSuperAdmin($actor) || array_intersect($codes, $auth->permissionCodes($actor)), 403, $message);
        return $actor;
    }

    private function authorize(Request $request, string $code): object
    {
        $auth = app(AuthContextService::class); $actor = $auth->currentUser($request);
        abort_unless($actor, 401, '未登录或登录已过期。');
        abort_unless($auth->isSuperAdmin($actor) || in_array($code, $auth->permissionCodes($actor), true), 403, '无按钮权限：'.$code);
        return $actor;
    }
    private function pageSize(Request $request): int { return min(max($request->integer('per_page', 10), 1), 100); }
    private function laborFilters(Request $request): array
    {
        return $request->validate(['labor_page' => 'nullable|integer|min:1', 'labor_per_page' => 'nullable|integer|in:10',
            'labor_operation_id' => 'nullable|integer|min:1']);
    }
}
