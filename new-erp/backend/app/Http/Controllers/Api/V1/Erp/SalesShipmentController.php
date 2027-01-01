<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderFulfillment;
use App\Models\Erp\SalesShipment;
use App\Models\Erp\SalesShipmentLine;
use App\Services\Erp\SalesShipmentApplicationService;
use App\Services\Erp\SalesOrderFulfillmentPolicy;
use App\Services\Erp\SalesOrderVisibilityService;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\PendingShipmentLines;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesShipmentController extends Controller
{
    public function orderSources(Request $request)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.create');
        $filter = $request->validate([
            'sales_order_id' => 'nullable|integer|min:1', 'keyword' => 'nullable|string|max:160',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $orders = SalesOrder::query()->where('order_status', 'confirmed')->whereNull('short_closed_at')
            ->where(fn ($q) => $q->whereNull('order_source')->orWhere('order_source', '!=', 'legacy')
                ->orWhereNull('legacy_order_id')->orWhere('legacy_order_id', '<=', 0));
        app(SalesOrderVisibilityService::class)->apply($orders, $actor);
        if (isset($filter['sales_order_id'])) $orders->whereKey($filter['sales_order_id']);
        $keyword = trim($filter['keyword'] ?? '');
        if ($keyword !== '') {
            $orders->where(fn ($q) => $q->where('sales_order_no', 'like', "%{$keyword}%")
                ->orWhere('customer_name', 'like', "%{$keyword}%"));
        }

        // 与 PendingShipmentLines 一致，待备货也能先建单。仅在没有执行行时采信旧的已发缓存。
        $sent = SalesOrderFulfillmentPolicy::shippedLines()->current()->selectRaw('SUM(sales_qty)')
            ->whereColumn('sales_order_line_id', 'erp_sales_order_lines.id');
        $allocated = SalesShipmentLine::query()->current()->selectRaw('1')
            ->whereColumn('sales_order_line_id', 'erp_sales_order_lines.id')
            ->whereHas('shipment', fn ($q) => $q->where('shipment_status', '!=', 'cancelled'));
        $legacy = DB::table('erp_inventory_reservations')->where('source_type', 'sales_order')
            ->whereColumn('source_order_line_id', 'erp_sales_order_lines.id')
            ->selectRaw("MAX(CAST(JSON_UNQUOTE(JSON_EXTRACT(reservation_snapshot, '$.sales_order_legacy_shipped_qty')) AS DECIMAL(24,8)))");
        $orders->whereHas('lines', fn ($q) => $q->whereNotIn('line_status', ['cancelled', 'replaced'])
            ->where(fn ($type) => $type->whereNull('line_type')->orWhereNotIn('line_type', SalesOrderFulfillmentPolicy::NON_PHYSICAL_LINE_TYPES))
            ->whereRaw('order_qty - COALESCE(cancelled_qty, 0) > GREATEST(COALESCE(('.$sent->toSql().'), 0) + COALESCE(('.$legacy->toSql().'), 0), '
                .'CASE WHEN EXISTS ('.$allocated->toSql().') THEN 0 ELSE COALESCE(shipped_qty, 0) END)',
                [...$sent->getBindings(), ...$legacy->getBindings(), ...$allocated->getBindings()]));

        // 明细、批次和序列号由原 sources 接口分页提供，不序列化整张订单及其财务快照。
        return response()->json($orders->orderByDesc('id')->toBase()->paginate($filter['per_page'] ?? 10,
            ['id', 'sales_order_no', 'customer_name', 'order_date', 'default_carrier_name_snapshot']));
    }

    public function sources(Request $request)
    {
        $this->authorizePermission($request, 'sales_order.shipment.create');
        $request->validate(['sales_order_id' => 'required|integer']);
        $orderId = $request->integer('sales_order_id');
        $this->assertSalesOrderVisible($request, $orderId);
        $page = $this->availableSources(SalesOrderFulfillment::query()->with(['line', 'item'])->where('sales_order_id', $orderId))
            ->orderBy('sales_order_line_id')->orderBy('id')->paginate(min(max($request->integer('per_page', 10), 1), 100));
        $page->setCollection($page->getCollection()->map(function ($row): array {
            $parents = $this->sourceReservations($row);
            return ['id' => (int) $row->id, 'sales_order_line_id' => (int) $row->sales_order_line_id,
                'line_no' => $row->line?->line_no, 'base_unit_name' => $row->line?->item_base_unit_name_snapshot,
                'item_id' => (int) $row->item_id, 'item_name' => $row->line?->item_name,
                'product_name' => $row->line?->product_name, 'available_base_qty' => (string) $parents->sum('reserved_qty'),
                'serial_tracking_mode' => $row->item?->serialTrackingMode() ?? 'none',
                'batch_nos' => $parents->pluck('batch_no')->unique()->values()->all()];
        }));
        return response()->json(['data' => $page]);
    }

    private function availableSources(Builder $query): Builder
    {
        return $query->whereIn('fulfillment_type', ['inventory', 'production', 'purchase'])->where('demand_status', 'confirmed')
            ->whereExists(function ($q): void {
                $q->selectRaw('1')->from('erp_inventory_reservations as r')->whereColumn('r.source_order_id', 'erp_sales_order_fulfillments.sales_order_id')
                    ->whereColumn('r.source_order_line_id', 'erp_sales_order_fulfillments.sales_order_line_id')
                    ->where('r.source_type', 'sales_order')->where('r.reservation_status', 'active')->where('r.reserved_qty', '>', 0)
                    ->where(fn ($w) => $w->whereColumn('r.sales_order_fulfillment_id', 'erp_sales_order_fulfillments.id')
                        ->orWhere(fn ($legacy) => $legacy->whereNull('r.sales_order_fulfillment_id')->whereColumn('r.inventory_balance_id', 'erp_sales_order_fulfillments.inventory_balance_id')));
            });
    }

    public function sourceSerials(Request $request, int $fulfillmentId)
    {
        $this->authorizePermission($request, 'sales_order.shipment.create');
        $fulfillment = \App\Models\Erp\SalesOrderFulfillment::query()->findOrFail($fulfillmentId);
        $this->assertSalesOrderVisible($request, (int) $fulfillment->sales_order_id);
        $parents = $this->sourceReservations($fulfillment);
        return response()->json(['data' => \App\Models\Erp\InventorySerial::query()->whereIn('inventory_balance_id', $parents->pluck('inventory_balance_id'))
            ->where('item_id', $fulfillment->item_id)->where('serial_status', 'available')
            ->when($request->filled('keyword'), fn ($q) => $q->where('serial_no', 'like', '%'.trim((string) $request->input('keyword')).'%'))
            ->orderBy('id')->paginate(min(max($request->integer('per_page', 10), 1), 100), ['id', 'serial_no', 'batch_no', 'inventory_balance_id'])]);
    }

    private function sourceReservations(object $fulfillment)
    {
        return \App\Models\Erp\InventoryReservation::query()->where('source_type', 'sales_order')
            ->where('source_order_id', $fulfillment->sales_order_id)->where('source_order_line_id', $fulfillment->sales_order_line_id)
            ->where('reservation_status', 'active')->where(fn ($q) => $q->where('sales_order_fulfillment_id', $fulfillment->id)
                ->orWhere(fn ($legacy) => $legacy->whereNull('sales_order_fulfillment_id')->where('inventory_balance_id', $fulfillment->inventory_balance_id)))->get();
    }

    public function index(Request $request)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.view');
        $query = SalesShipment::query()->withProgress($request->filled('shipment_status') ? (string) $request->input('shipment_status') : null)
            ->with(['order:id,sales_order_no,customer_name', 'lines.orderLine:id,sales_order_id,line_no,product_name,sku_name,item_name', 'packages', 'dispatches'])
            ->when($request->filled('sales_order_id'), fn ($q) => $q->where('sales_order_id', $request->integer('sales_order_id')))
            ->when($request->filled('keyword'), function ($q) use ($request) {
                $keyword = trim((string) $request->input('keyword'));
                $q->where(fn ($where) => $where->where('shipment_no', 'like', "%{$keyword}%")
                    ->orWhere('tracking_no', 'like', "%{$keyword}%")
                    // 分几次发的，每次的运单号都能搜到
                    ->orWhereHas('dispatches', fn ($d) => $d->where('tracking_no', 'like', "%{$keyword}%"))
                    ->orWhereHas('packages', fn ($p) => $p->where('tracking_no', 'like', "%{$keyword}%")));
            })
            ->orderByDesc('id');
        $this->applySalesOrderVisibility($query, $request, true);

        $page = $query->paginate(min(max($request->integer('per_page', 10), 1), 100));
        $this->setCapabilities($page->getCollection(), $actor);
        return $this->costSafeJson(['data' => $page]);
    }

    public function show(Request $request, int $id)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.view');
        $query = SalesShipment::query()->withProgress()->with([
            'order.lines', 'lines.orderLine.item', 'lines.item', 'lines.reservation', 'packages', 'logs', 'dispatches',
        ])->whereKey($id);
        $this->applySalesOrderVisibility($query, $request, true);
        $shipment = $query->firstOrFail();
        $this->setCapabilities(collect([$shipment]), $actor);
        // 移位后明细的 warehouse_id 会变为待发仓，只有待拣配行可据此划分来源仓。
        $pendingWarehouses = $shipment->lines->where('line_status', 'pending_outbound')->pluck('warehouse_id')->unique();
        $warehouses = $pendingWarehouses->isEmpty() ? collect() : DB::table('erp_warehouses')->whereIn('id', $pendingWarehouses)
            ->get(['id', 'warehouse_name', 'warehouse_code'])->keyBy('id');
        foreach ($shipment->lines as $line) {
            $line->setAttribute('serial_tracking_mode', $line->item?->serialTrackingMode() ?? 'none');
            if ($line->line_status === 'pending_outbound') {
                $warehouse = $warehouses->get($line->warehouse_id);
                $line->setAttribute('warehouse_name', $warehouse?->warehouse_name);
                $line->setAttribute('warehouse_code', $warehouse?->warehouse_code);
            }
        }
        $shipment->setAttribute('funding_gate', app(SalesShipmentApplicationService::class)->fundingGate($shipment));
        $shipment->setAttribute('pending_lines', app(PendingShipmentLines::class)->forShipment($shipment));
        $shipment->setAttribute('serial_results', app(\App\Services\Erp\ShipmentSerialApplicationService::class)->projection($shipment, $actor));
        $shipment->setAttribute('dispatchable_packages', app(\App\Services\Erp\ShipmentPackingApplicationService::class)->dispatchablePackages($shipment));
        // 包裹就绪判断加载的作业明细由打包面板单独读取，详情只返回投影。
        $shipment->unsetRelation('packingContents');
        $shipment->unsetRelation('packingOperations');
        return $this->costSafeJson(['data' => $shipment]);
    }

    private function setCapabilities(\Illuminate\Support\Collection $shipments, object $actor): void
    {
        if ($shipments->isEmpty()) return;
        // 与 visibleShipment 共用非共享订单范围，一次查出整页可写订单，不能从已加载的共享关系推断。
        $orders = SalesOrder::query()->whereKey($shipments->pluck('sales_order_id')->unique()->all());
        app(SalesOrderVisibilityService::class)->apply($orders, $actor);
        $writable = $orders->pluck('id')->flip();
        $auth = app(AuthContextService::class);
        $admin = $auth->isSuperAdmin($actor);
        $codes = $admin ? [] : $auth->permissionCodes($actor);
        foreach ($shipments as $shipment) {
            $can = fn (string $action) => $writable->has($shipment->sales_order_id)
                && ($admin || in_array('sales_order.shipment.'.$action, $codes, true));
            $status = $shipment->shipment_status;
            $shipment->setAttribute('can_append', $can('create'));
            $shipment->setAttribute('can_post', $can('post'));
            $shipment->setAttribute('can_add_tracking', $can('dispatch'));
            // 原命令可能已执行但响应丢失。仅重试时不再用执行后的单据状态挡住幂等结果。
            $shipment->setAttribute('can_retry_dispatch', $can('dispatch'));
            $shipment->setAttribute('can_retry_cancel', $can('cancel'));
            $shipment->setAttribute('can_dispatch', $can('dispatch') && in_array($status, ['prepared', 'partially_shipped', 'outbound_posted'], true));
            $shipment->setAttribute('can_cancel', $can('cancel') && in_array($status, ['draft', 'pending_outbound', 'prepared'], true));
            $shipment->setAttribute('can_cancel_remaining', $can('cancel') && $status === 'partially_shipped'
                && $shipment->lines->contains(fn ($line) => !in_array($line->line_status, ['shipped', 'replaced', 'cancelled'], true)));
        }
    }

    public function pickSerials(Request $request, int $id, int $lineId, \App\Services\Erp\ShipmentPickSerialService $picking)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.post');
        $filters = $request->validate(['keyword' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100']);
        $line = $this->visibleShipment($request, $id)->lines()->with(['item', 'shipment'])->findOrFail($lineId);
        return response()->json(['data' => $picking->candidates($line, $filters, $actor)]);
    }

    public function store(Request $request, SalesShipmentApplicationService $service)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.create');
        $payload = $this->validateShipment($request) + $request->validate(['shipment_id' => 'sometimes|integer|min:1']);
        $this->assertSalesOrderVisible($request, (int) $payload['sales_order_id']);
        $shipment = $service->create((int) $payload['sales_order_id'], $payload, $this->operator($request), $actor);
        return $this->costSafeJson(['message' => ($shipment->appended ? '已备库存已加入发货单 ' : '已建立发货单 ').$shipment->shipment_no, 'data' => $shipment], 201);
    }

    public function plan(Request $request, SalesShipmentApplicationService $service)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.create');
        $payload = $request->validate([
            'sales_order_id' => 'required|integer|exists:erp_sales_orders,id', 'client_command_id' => 'required|string|max:100',
            'carrier_name' => 'nullable|string|max:120', 'tracking_no' => 'nullable|string|max:120', 'remark' => 'nullable|string|max:2000',
        ]);
        $this->assertSalesOrderVisible($request, (int) $payload['sales_order_id']);
        $shipment = $service->plan((int) $payload['sales_order_id'], $payload, $this->operator($request), $actor);
        return $this->costSafeJson(['message' => '待发单 '.$shipment->shipment_no, 'data' => $shipment]);
    }

    public function confirm(Request $request, int $id, SalesShipmentApplicationService $service)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.confirm');
        $shipment = $service->confirm($this->visibleShipment($request, $id), $this->operator($request), $this->command($request), $actor);
        return $this->costSafeJson(['message' => '发货安排已确认，等待移至待发区，尚未正式发货', 'data' => $shipment]);
    }

    public function postOutbound(Request $request, int $id, SalesShipmentApplicationService $service)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.post');
        $data = $this->command($request) + $request->validate([
            'staging_location_id' => 'required|integer|min:1',
            'line_ids' => 'sometimes|array|min:1|max:200', 'line_ids.*' => 'required|integer|min:1|distinct',
        ]);
        $shipment = $service->postOutbound($this->visibleShipment($request, $id), $this->operator($request), $data, $actor);
        return $this->costSafeJson(['message' => '已移至待发区并锁定库存', 'data' => $shipment]);
    }

    public function dispatch(Request $request, int $id, SalesShipmentApplicationService $service)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.dispatch');
        $data = $this->command($request) + $request->validate(['package_ids' => 'required|array|min:1|max:100',
            'package_ids.*' => 'required|integer|min:1|distinct', 'delivery_mode' => 'required|in:dispatch,pickup',
            'carrier_name' => 'nullable|string|max:120', 'tracking_no' => 'nullable|string|max:120',
            'clear_tracking_no' => 'sometimes|boolean']);
        $shipment = $service->dispatch($this->visibleShipment($request, $id), $this->operator($request), $data, $actor);
        return $this->costSafeJson(['message' => '本次包裹已正式发出', 'data' => $shipment]);
    }

    public function addTracking(Request $request, int $id, int $batchId, SalesShipmentApplicationService $service)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.dispatch');
        $shipment = $this->visibleShipment($request, $id);
        $payload = $this->command($request) + $request->validate(['tracking_no' => 'required|string|max:120']) + ['dispatch_id' => $batchId];
        $result = app(\App\Services\Erp\ShipmentCommandService::class)->run('add_dispatch_tracking', (int) $shipment->id, $payload, $actor, function ($locked) use ($batchId, $payload, $service, $request) {
            $batch = $locked->dispatches()->lockForUpdate()->findOrFail($batchId);
            $service->recordTracking($locked, $batch, $payload['tracking_no'], $this->operator($request));
            return ['shipment_id' => (int) $locked->id, 'dispatch_id' => $batchId];
        });
        return response()->json(['data' => $result]);
    }

    public function cancel(Request $request, int $id, SalesShipmentApplicationService $service)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.cancel');
        $data = $this->command($request) + $request->validate(['reason' => 'required|string|max:500']);
        $shipment = $service->cancel($this->visibleShipment($request, $id), $data['reason'], $this->operator($request), $data, $actor);
        return $this->costSafeJson(['message' => '发货准备已取消，完好设备已退位并恢复订单占用', 'data' => $shipment]);
    }

    public function cancelRemaining(Request $request, int $id, SalesShipmentApplicationService $service)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.cancel');
        $data = $this->command($request) + $request->validate(['reason' => 'required|string|max:500']);
        $shipment = $service->cancelRemaining($this->visibleShipment($request, $id), $data['reason'], $this->operator($request), $data, $actor);
        return $this->costSafeJson(['message' => '剩余未发已取消，未发设备已退位并恢复订单占用', 'data' => $shipment]);
    }

    public function destroyDraft(Request $request, int $id, SalesShipmentApplicationService $service)
    {
        $this->authorizePermission($request, 'sales_order.shipment.delete_draft');
        $service->deleteDraft($this->visibleShipment($request, $id));
        return $this->costSafeJson(['message' => '销售发货草稿已删除，订单库存锁定已恢复。']);
    }

    /** Shipment reads and action results share the sales cost boundary. */
    private function costSafeJson(mixed $payload, int $status = 200): \Illuminate\Http\JsonResponse
    {
        return response()->json(app(\App\Services\Erp\InventoryAmountVisibilityService::class)->forResponse($payload), $status);
    }

    private function validateShipment(Request $request): array
    {
        return $request->validate([
            'sales_order_id' => 'required|integer|exists:erp_sales_orders,id',
            'client_command_id' => 'required|string|max:100',
            'carrier_name' => 'nullable|string|max:120',
            'tracking_no' => 'nullable|string|max:120',
            'actual_freight_amount' => 'nullable|numeric|min:0',
            'remark' => 'nullable|string|max:2000',
            'lines' => 'required|array|min:1',
            'lines.*.sales_order_fulfillment_id' => 'required|integer|exists:erp_sales_order_fulfillments,id',
            'lines.*.base_qty' => 'required|numeric|min:0.00000001',
            'lines.*.inventory_serial_ids' => 'nullable|array',
            'lines.*.inventory_serial_ids.*' => 'integer|distinct|exists:erp_inventory_serials,id',
            'lines.*.remark' => 'nullable|string|max:500',
            'packages' => 'nullable|array',
            'packages.*.package_no' => 'nullable|string|max:80',
            'packages.*.weight' => 'nullable|numeric|min:0',
            'packages.*.volume' => 'nullable|numeric|min:0',
            'packages.*.carrier_name' => 'nullable|string|max:120',
            'packages.*.tracking_no' => 'nullable|string|max:120',
            'packages.*.freight_amount' => 'nullable|numeric|min:0',
            'packages.*.remark' => 'nullable|string|max:500',
        ]);
    }

    private function command(Request $request): array
    {
        return $request->validate(['expected_version' => 'required|integer|min:1', 'client_command_id' => 'required|string|max:100']);
    }

    public function reworkOperations(Request $request, int $id, int $lineId, \App\Services\Erp\ShipmentSerialApplicationService $service)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.packing.quality');
        // 质检执行端沿作业范围看本台返工选项，不要求同时成为该订单的销售负责人。
        $shipment = SalesShipment::query()->whereKey($id)->whereHas('lines', fn ($line) => $line->whereKey($lineId))->firstOrFail();
        $pending = DB::table('erp_shipment_serial_results as result')->join('erp_sales_shipment_lines as line', 'line.id', '=', 'result.shipment_line_id')
            ->where('line.shipment_id', $id)->where('line.id', $lineId)->where('line.line_status', 'prepared')
            ->whereColumn('result.round', 'line.quality_round')
            ->where(fn ($state) => $state->where('result.status', 'wait_quality')
                ->orWhere(fn ($waiting) => $waiting->where('result.status', 'waiting')
                    ->whereExists(fn ($op) => $op->selectRaw('1')->from('erp_shipment_packing_operations as operation')
                        ->whereColumn('operation.id', 'result.operation_id')->where('operation.status', 'IN_PROGRESS')
                        ->where(fn ($query) => \App\Services\Erp\ShipmentOperationCapabilities::whereCapability(
                            $query, 'supports_inspect_complete', true, 'operation'))
                        ->where('operation.owner_legacy_id', $actor->legacy_id))))->exists();
        abort_unless($pending, 403, '当前设备不在可办理的发货质检作业中。');
        return response()->json(['data' => $service->reworkOperations($shipment, $lineId, $request->all())]);
    }

    public function replacementSerials(Request $request, int $id, int $lineId, \App\Services\Erp\ShipmentSerialApplicationService $service)
    {
        $this->authorizePermission($request, 'sales_order.shipment.post');
        return response()->json(['data' => $service->replacementSerials($this->visibleShipment($request, $id), $lineId, $request->all())]);
    }

    public function repairReturn(Request $request, int $id, int $lineId, \App\Services\Erp\ShipmentSerialApplicationService $service)
    {
        $auth = app(AuthContextService::class);
        $actor = $auth->currentUser($request);
        abort_unless($actor, 401, '未登录或登录已过期。');
        abort_unless($service::canReturnAs($actor), 403, '没有办理返修合格返回的权限。');
        $shipment = $auth->isSuperAdmin($actor) || in_array('sales_order.shipment.post', $auth->permissionCodes($actor), true)
            ? $this->visibleShipment($request, $id) : app(ShipmentPackingController::class)->visibleRepairShipment($id, $lineId, $actor);
        $data = $this->command($request) + $request->validate(['finished_location_id' => 'required|integer|min:1', 'reason' => 'required|string|max:500']);
        return response()->json(['message' => '原设备返修合格已返回', 'data' => $service->repairReturn($shipment, $lineId, $data, $actor)]);
    }

    public function replaceSerial(Request $request, int $id, int $lineId, \App\Services\Erp\ShipmentSerialApplicationService $service)
    {
        $actor = $this->authorizePermission($request, 'sales_order.shipment.post');
        $data = $this->command($request) + $request->validate(['replacement_inventory_serial_id' => 'required|integer|min:1', 'reason' => 'required|string|max:500']);
        return response()->json(['message' => '替换设备已移至待发区', 'data' => $service->replace($this->visibleShipment($request, $id), $lineId, $data, $actor)]);
    }

    private function operator(Request $request): string
    {
        $user = app(AuthContextService::class)->currentUser($request);
        return (string) ($user?->nickname ?: $user?->username ?: $request->header('X-Operator') ?: '系统');
    }

    private function visibleShipment(Request $request, int $id): SalesShipment
    {
        $query = SalesShipment::query()->whereKey($id);
        $this->applySalesOrderVisibility($query, $request);
        return $query->firstOrFail();
    }

    private function assertSalesOrderVisible(Request $request, int $orderId): void
    {
        $query = SalesOrder::query()->whereKey($orderId);
        $user = app(AuthContextService::class)->currentUser($request);
        abort_unless($user, 401, '未登录或登录已过期。');
        app(SalesOrderVisibilityService::class)->apply($query, $user);
        abort_unless($query->exists(), 403, '无权操作该销售订单的发货单。');
    }

    /**
     * Shipment is a child business document of SalesOrder, so it must use the
     * same all/department/self data scope as order list, order details and
     * sales returns. Button permission alone must never expose other salespeople's
     * shipment or inventory-outbound facts.
     */
    private function applySalesOrderVisibility(Builder $query, Request $request, bool $includeShared = false): void
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        abort_unless($user, 401, '未登录或登录已过期。');
        $query->whereHas('order', fn (Builder $orders) => app(SalesOrderVisibilityService::class)->apply($orders, $user, $includeShared));
    }

    private function authorizePermission(Request $request, string $permission): object
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        abort_unless($user, 401, '未登录或登录已过期。');
        abort_unless(
            $auth->isSuperAdmin($user) || in_array($permission, $auth->permissionCodes($user), true),
            403,
            '无按钮权限：'.$permission,
        );
        return $user;
    }
}
