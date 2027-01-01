<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\Manufacturing\MaterialIssueService;
use App\Services\Erp\Manufacturing\UnitComponentService;
use App\Services\Erp\Manufacturing\WorkOrderDrawingService;
use App\Services\Erp\Manufacturing\WorkOrderPlanBuilder;
use App\Services\Erp\Manufacturing\WorkOrderQueryService;
use App\Services\Erp\Manufacturing\WorkOrderReadAccessService;
use App\Services\Erp\Manufacturing\WorkOrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/** 新生产工单接口：列表、详情、备货新建、下达、调整、暂停/恢复、取消、序列号查询。 */
class MfgWorkOrderController extends Controller
{
    use CreatesSemiWorkOrders;

    public function index(Request $request, WorkOrderQueryService $query)
    {
        [, $amounts] = $this->user($request, 'production.work_order.view');
        $filters = $request->validate(['keyword' => 'nullable|string|max:120', 'status' => 'nullable|in:planned,released,in_progress,paused,completed,closed,cancelled',
            'source_type' => 'nullable|in:sales_order,stock,work_order', 'flat' => 'nullable|boolean', 'owner_legacy_id' => 'nullable|integer|min:1', 'due_from' => 'nullable|date', 'due_to' => 'nullable|date',
            'stock_reason' => ['nullable', 'string', Rule::in(array_keys(WorkOrderQueryService::STOCK_REASONS))],
            'stuck_only' => 'nullable|boolean', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
        return response()->json($query->paginate($filters, $amounts));
    }

    public function show(Request $request, int $id, WorkOrderQueryService $query)
    {
        // 车间工人（只有报工权限）在小程序里只读查看工单进度
        [, $amounts] = $this->user($request, ['production.work_order.view', 'production.task.execute']);
        return response()->json(['data' => $query->detail($id, $amounts)]);
    }

    public function updateSupervisorNote(Request $request, int $id, int $operationId, \App\Services\Erp\OperationNoteService $notes)
    {
        [$user] = $this->user($request, 'production.work_order.edit');
        $data = $request->validate(['content' => 'present|nullable|string|max:1000']);
        return response()->json(['message' => '主管备注已保存。',
            'data' => $notes->saveWorkOrderSupervisorNote($id, $operationId, (string) ($data['content'] ?? ''), $user)]);
    }

    public function preview(Request $request, WorkOrderQueryService $query)
    {
        [, $amounts] = $this->user($request, 'production.work_order.create');
        $data = $request->validate(['item_id' => 'required|integer|exists:erp_items,id', 'product_id' => 'nullable|integer', 'sku_id' => 'nullable|integer',
            'planned_qty' => 'nullable|numeric|min:0.0001|max:100000', 'bom_id' => 'nullable|integer', 'routing_id' => 'nullable|integer']);
        return response()->json(['data' => $query->preview($data, $amounts)]);
    }

    public function options(Request $request, int $id, WorkOrderQueryService $query)
    {
        $this->user($request, 'production.work_order.view');
        $wo = \App\Models\Erp\MfgWorkOrder::with('item')->findOrFail($id);
        $allowAny = $wo->source_type === 'work_order' || ($wo->source_type === 'stock' && $wo->item
            && app(WorkOrderPlanBuilder::class)->allowStockRouting($wo->item, $wo->product_id, $wo->sku_id));
        return response()->json(['data' => ['bom_options' => $query->bomOptions($wo->item_id),
            'routing_options' => $query->routingOptions($wo->item_id, $allowAny),
            ...WorkOrderQueryService::stockReasonMeta()]]);
    }

    public function store(Request $request, WorkOrderService $service, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, 'production.work_order.create');
        $data = $request->validate(['client_command_id' => 'required|string|max:120',
            'item_id' => 'required|integer|exists:erp_items,id', 'product_id' => 'nullable|integer', 'sku_id' => 'nullable|integer',
            'product_name' => 'nullable|string|max:200', 'sku_name' => 'nullable|string|max:200',
            'planned_qty' => 'required|numeric|min:0.0001|max:100000',
            'stock_reason' => ['required', 'string', Rule::in(WorkOrderQueryService::CREATABLE_STOCK_REASONS)],
            'planned_start_date' => 'required|date', 'planned_finish_date' => 'required|date|after_or_equal:planned_start_date',
            'owner_legacy_id' => 'nullable|integer|min:1', 'owner_name' => 'nullable|string|max:120', 'warehouse_id' => 'nullable|integer|exists:erp_warehouses,id',
            'bom_id' => 'nullable|integer', 'routing_id' => 'nullable|integer', 'is_urgent' => 'nullable|boolean', 'priority' => 'nullable|integer|in:1,2,3,4', 'remark' => 'nullable|string|max:500',
            'release' => 'nullable|boolean']);
        if (! empty($data['release'])) $this->user($request, 'production.work_order.publish');
        $wo = $service->createStock($data, $user, $this->orderDrawings($request));
        $message = match ($wo->status) {
            'released' => '备货工单已下达，已按设备生成序列号。',
            'planned' => '备货工单已保存为计划。',
            default => '已找回首次创建的备货工单。',
        };
        return response()->json(['message' => $message, 'data' => $query->detail($wo->id, $amounts)]);
    }

    public function release(Request $request, int $id, WorkOrderService $service, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, 'production.work_order.publish');
        $wo = $service->release($id, $this->version($request), $user);
        return response()->json(['message' => '工单已下达，已按设备生成序列号。', 'data' => $query->detail($wo->id, $amounts)]);
    }

    public function update(Request $request, int $id, WorkOrderService $service, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, 'production.work_order.edit');
        $data = $request->validate(['expected_version' => 'required|integer|min:1', 'owner_legacy_id' => 'sometimes|nullable|integer|min:1',
            'owner_name' => 'sometimes|nullable|string|max:120', 'planned_start_date' => 'sometimes|nullable|date', 'planned_finish_date' => 'sometimes|nullable|date',
            'is_urgent' => 'sometimes|boolean', 'priority' => 'sometimes|nullable|integer|in:1,2,3,4', 'remark' => 'sometimes|nullable|string|max:500', 'warehouse_id' => 'sometimes|nullable|integer|exists:erp_warehouses,id',
            'bom_id' => 'sometimes|nullable|integer', 'routing_id' => 'sometimes|nullable|integer', 'planned_qty' => 'sometimes|numeric|min:0.0001|max:100000']);
        $wo = $service->adjust($id, $data, $user);
        return response()->json(['message' => '工单已调整。', 'data' => $query->detail($wo->id, $amounts)]);
    }

    public function pause(Request $request, int $id, WorkOrderService $service, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, 'production.work_order.edit');
        $reason = $request->validate(['reason' => 'required|string|max:500'])['reason'];
        $wo = $service->pause($id, $this->version($request), $reason, $user);
        return response()->json(['message' => '工单已暂停，车间暂时不能报工。', 'data' => $query->detail($wo->id, $amounts)]);
    }

    public function resume(Request $request, int $id, WorkOrderService $service, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, 'production.work_order.edit');
        $wo = $service->resume($id, $this->version($request), $user);
        return response()->json(['message' => '工单已恢复。', 'data' => $query->detail($wo->id, $amounts)]);
    }

    public function cancel(Request $request, int $id, WorkOrderService $service, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, 'production.work_order.cancel');
        $reason = $request->validate(['reason' => 'required|string|max:500'])['reason'];
        $wo = $service->cancel($id, $this->version($request), $reason, $user);
        return response()->json(['message' => '工单已取消。', 'data' => $query->detail($wo->id, $amounts)]);
    }

    public function semiOptions(Request $request, int $id, WorkOrderQueryService $query)
    {
        $this->user($request, WorkOrderReadAccessService::SEMI_ORDER_PERMISSIONS);
        $filters = $request->validate([
            'keyword' => 'nullable|string|max:120', 'category_id' => 'nullable|integer|min:1', 'component_item_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        return response()->json($query->semiOptions($id, $filters));
    }

    public function semiOrder(Request $request, int $id, WorkOrderQueryService $query)
    {
        [$user, $amounts, $canManage] = $this->user($request, WorkOrderReadAccessService::SEMI_ORDER_PERMISSIONS);
        $child = $this->createSemiOrderFromRequest($request, $id, $user, $canManage);
        $text = $child->status === 'released' ? '已下达车间' : '停在计划，'.$child->block_reason;
        // 从本次创建事实读取，避免返回同一主单随后另一笔增补的结果。
        $created = $child->logs()->where('action', 'created')->first(['payload']);
        return response()->json(['message' => "半成品工单 {$child->work_order_no} 已开，{$text}。", 'data' => $query->detail($id, $amounts),
            'child_id' => $child->id, 'child_work_order_no' => $child->work_order_no, 'temporary_bom' => $created?->payload['temporary_bom'] ?? null]);
    }

    public function uploadDrawings(Request $request, int $id, WorkOrderDrawingService $drawings, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, ['production.work_order.create', 'production.work_order.edit', 'production.tech.manage']);
        $data = $request->validate(['drawing_name' => 'nullable|string|max:200', 'replace_drawing_id' => 'nullable|integer|min:1']);
        $files = array_merge(Arr::wrap($request->file('files')), Arr::wrap($request->file('file')));
        $stored = $drawings->storeUploadedFiles($request, $files);
        $drawings->uploadForWorkOrder($id, $stored, $data['drawing_name'] ?? null, $data['replace_drawing_id'] ?? null, $user);
        $detail = $query->detail($id, $amounts);
        return response()->json(['message' => '加工/焊接图纸已保存。', 'data' => $detail, 'drawings' => $detail['work_order_drawings']]);
    }

    public function deleteDrawing(Request $request, int $id, int $drawingId, WorkOrderDrawingService $drawings, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, ['production.work_order.edit', 'production.tech.manage']);
        $drawings->deleteForWorkOrder($id, $drawingId, $user);
        return response()->json(['message' => '图纸已删除。', 'data' => $query->detail($id, $amounts)]);
    }

    /** 工序收料：按设备数收本道要用的料，收了才扣库存；不填设备数就收齐整张工单。 */
    public function receiveMaterials(Request $request, int $id, int $operationId, MaterialIssueService $issues, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, ['production.task.execute', 'production.work_order.edit']);
        $data = $request->validate(['units' => 'nullable|integer|min:1|max:100000', 'remark' => 'nullable|string|max:500',
            'unit_ids' => 'nullable|array|min:1|max:1000', 'unit_ids.*' => 'integer|min:1|distinct',
            'serial_selections' => 'nullable|array|max:50', 'serial_selections.*.material_id' => 'required|integer|min:1',
            'serial_selections.*.serial_ids' => 'required|array|min:1|max:1000', 'serial_selections.*.serial_ids.*' => 'integer|min:1']);
        $selections = [];
        foreach ($data['serial_selections'] ?? [] as $row) $selections[(int) $row['material_id']] = $row['serial_ids'];
        // 人工指定编号前期只开放给有“指定/调整部件编号”权限的账号（默认仅系统管理员）。
        if ($selections) $this->user($request, 'production.serial.assign');
        $issue = $issues->receive($id, $operationId, isset($data['units']) ? (int) $data['units'] : null, $data['remark'] ?? null, $user, $selections, $data['unit_ids'] ?? null);
        return response()->json(['message' => "已收料（{$issue->issue_no}），库存已扣减，可以开工了。", 'data' => $query->detail($id, $amounts)]);
    }

    /** 人工指定编号收料的候选编号。 */
    public function serialOptions(Request $request, int $id, int $operationId, MaterialIssueService $issues)
    {
        if ($request->input('scope') === 'units') {
            $this->user($request, ['production.task.execute', 'production.work_order.edit', 'production.material_delivery.manage']);
            return response()->json($issues->receivableUnits($id, $operationId, $request->validate([
                'keyword' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100'])));
        }
        $this->user($request, 'production.serial.assign');
        return response()->json(['data' => $issues->serialOptions($id, $operationId)]);
    }

    /** 互换同一工单两台的同种部件编号。 */
    public function swapComponents(Request $request, int $id, UnitComponentService $components, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, 'production.serial.assign');
        $data = $request->validate(['first_id' => 'required|integer|min:1', 'second_id' => 'required|integer|min:1']);
        $components->swap($id, (int) $data['first_id'], (int) $data['second_id'], $user);
        return response()->json(['message' => '部件编号已互换。', 'data' => $query->detail($id, $amounts)]);
    }

    /** 待登记编号（收料时没自动绑上设备的部件编号）手动装到指定的一台设备。 */
    public function assignComponent(Request $request, int $id, UnitComponentService $components, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, 'production.serial.assign');
        $data = $request->validate(['serial_id' => 'required|integer|min:1', 'unit_id' => 'required|integer|min:1']);
        $components->assign($id, (int) $data['serial_id'], (int) $data['unit_id'], $user);
        return response()->json(['message' => '部件编号已登记到该设备。', 'data' => $query->detail($id, $amounts)]);
    }

    /** 报废设备已处理（料已退回或确认无可回收），满足其他条件即结束工单。 */
    public function settleScrap(Request $request, int $id, WorkOrderService $service, WorkOrderQueryService $query)
    {
        [$user, $amounts] = $this->user($request, 'production.scrap.approve');
        $data = $request->validate(['remark' => 'nullable|string|max:500']);
        $wo = $service->settleScrap($id, $data['remark'] ?? null, $user);
        $text = $wo->status === 'completed' ? '报废设备已确认处理，工单已完工。' : '报废设备已确认处理，工单还有其他事项未完成。';
        return response()->json(['message' => $text, 'data' => $query->detail($id, $amounts)]);
    }

    public function serial(Request $request, WorkOrderQueryService $query)
    {
        $this->user($request, 'production.serial.view');
        $data = $request->validate(['serial_no' => 'required|string|max:120']);
        $result = $query->serial(trim($data['serial_no']));
        if (! $result) return response()->json(['data' => null, 'suggestions' => $query->serialSuggestions(trim($data['serial_no'])), 'message' => '没有找到这个序列号。']);
        return response()->json(['data' => $result]);
    }

    public function salesOrder(Request $request, int $orderId, WorkOrderQueryService $query)
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        if (! $user) throw new WorkOrderDomainException('unauthenticated', '请先登录 ERP。', 401);
        $codes = $auth->permissionCodes($user);
        $super = $auth->isSuperAdmin($user);
        if (! $super && ! in_array('sales_order.view', $codes, true))
            throw new WorkOrderDomainException('permission_denied', '没有查看订单生产进度的权限。', 403);
        $orders = \App\Models\Erp\SalesOrder::query();
        app(\App\Services\Erp\SalesOrderVisibilityService::class)->apply($orders, $user, true);
        $orders->findOrFail($orderId);
        $links = $super || in_array('production.work_order.view', $codes, true);
        $rows = $query->forSalesOrder($orderId, WorkOrderReadAccessService::canViewSalesAmounts($super, $codes));
        if (! $links) $rows = array_map(fn ($row) => array_diff_key($row, array_flip(['work_order_no', 'rework_of_work_order_no', 'parent_work_order_no'])), $rows);
        return response()->json(['data' => $rows, 'permissions' => ['work_order_links' => $links]]);
    }

    private function version(Request $request): int
    {
        return (int) $request->validate(['expected_version' => 'required|integer|min:1'])['expected_version'];
    }

    /** @return array{0: object, 1: bool, 2: bool} 当前用户、销售资金可见性、是否可免接单开半成品 */
    private function user(Request $request, string|array $permission): array
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        if (! $user) throw new WorkOrderDomainException('unauthenticated', '请先登录 ERP。', 401);
        $super = $auth->isSuperAdmin($user);
        $codes = $auth->permissionCodes($user);
        if ($permission === 'production.work_order.view' || $permission === ['production.work_order.view', 'production.task.execute']) {
            app(WorkOrderReadAccessService::class)->assertView($user, is_array($permission));
        } elseif (! $super && ! array_intersect((array) $permission, $codes)) {
            throw new WorkOrderDomainException('permission_denied', '当前账号没有这项工单权限。', 403);
        }
        return [$user, WorkOrderReadAccessService::canViewSalesAmounts($super, $codes), WorkOrderReadAccessService::canManageSemi($super, $codes)];
    }
}
