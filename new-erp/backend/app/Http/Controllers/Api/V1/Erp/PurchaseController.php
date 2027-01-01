<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Domain\Finance\Money;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesErpPermissions;
use App\Models\Erp\{ApprovalTask, Item, PurchaseAttachment, PurchaseDefectHandling, PurchaseExchangeOrder, PurchaseLog, PurchaseOrder, PurchaseOrderItem, PurchasePlan, PurchasePlanItem, PurchasePlanSupplierSplit, PurchasePriceHistory, PurchaseReceipt, PurchaseReceiptItem, PurchaseRequest, PurchaseRequestItem, Supplier, SupplierItemStat};
use App\Services\Erp\ApprovalTaskSummary;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\DocumentNumberService;
use App\Services\Erp\FinanceExchangeRateService;
use App\Services\Erp\PurchaseCurrencyService;
use App\Services\Erp\PurchaseReceiptApplicationService;
use App\Services\Erp\PurchaseReceiptConfirmationApplicationService;
use App\Services\Erp\PurchaseWorkflowApplicationService;
use App\Services\Erp\PurchaseManagementScopeService;
use App\Services\Erp\InventorySerialApplicationService;
use App\Services\Erp\PurchaseAttachmentApplicationService;
use App\Services\Erp\PurchaseDefectApplicationService;
use App\Services\Erp\PurchaseDraftDeletionApplicationService;
use App\Services\Erp\PurchaseRequestLifecycleApplicationService;
use App\Services\Erp\PurchaseOrderDraftApplicationService;
use App\Services\Erp\PurchaseOrderFinanceSummaryService;
use App\Services\Erp\PurchasePriceCheckService;
use App\Services\Erp\SystemSettingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class PurchaseController extends Controller
{
    use AuthorizesErpPermissions;

    private const DATA_SOURCES = ['manual', 'import', 'legacy_sync', 'api', 'system'];
    private const REQUEST_DATE_MESSAGES = [
        'required_date.required' => '请填写采购交期',
        'required_date.date' => '采购交期格式不正确',
    ];
    private const INLINE_PREVIEW_MIME_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'text/plain',
        'text/csv',
        'application/csv',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    public function requests(Request $request)
    {
        $this->authorizePermission($request, 'purchase.request.view');
        $request->validate(['deleted' => 'nullable|in:only']);
        $lifecycle = app(PurchaseRequestLifecycleApplicationService::class);
        $query = $lifecycle->query()->with(['items.item.unit.standardUnit', 'items.unit.standardUnit', 'items.warehouse']);
        if ($request->input('deleted') === 'only') $query->onlyTrashed()->latest('deleted_at');
        else $query->latest('updated_at');
        $this->keyword($query, $request, ['request_no', 'remark'], ['items.item' => ['item_code', 'item_name']]);
        if ($request->filled('status')) $query->where('request_status', $request->input('status'));
        $this->filterManagementScope($query, $request);
        return response()->json($query->paginate($this->perPage($request))->through(fn ($record) => $lifecycle->present($record)));
    }

    public function deleteRequest(Request $request, int $id, PurchaseDraftDeletionApplicationService $service)
    {
        $operator = $this->authorizePermission($request, 'purchase.request.delete');
        $service->deleteRequest($id, $this->operatorName($request), $operator->legacy_id);
        return response()->json(['message' => '采购需求已软删除，可在已删除列表查看']);
    }

    public function deletePlan(Request $request, int $id, PurchaseDraftDeletionApplicationService $service)
    {
        $this->authorizePermission($request, 'purchase.plan.delete');
        $service->deletePlan($id, $this->operatorName($request));
        return response()->json(['message' => '采购计划草稿已删除，关联需求占用已释放']);
    }

    public function deleteOrder(Request $request, int $id, PurchaseDraftDeletionApplicationService $service)
    {
        $this->authorizePermission($request, 'purchase.order.delete');
        $service->deleteOrder($id, $this->operatorName($request));
        return response()->json(['message' => '采购订单草稿已删除，计划占用已释放']);
    }

    public function deleteReceipt(Request $request, int $id, PurchaseDraftDeletionApplicationService $service)
    {
        $this->authorizePermission($request, 'purchase.receipt.delete');
        $service->deleteReceipt($id, $this->operatorName($request));
        return response()->json(['message' => '采购到货草稿已删除']);
    }

    public function storeRequest(Request $request, DocumentNumberService $numbers)
    {
        $actor = $this->erpAuthorize($request, 'purchase.request.create');
        $data = $request->validate([
            'request_no' => 'nullable|string|max:80',
            'management_scope' => 'sometimes|required|string|in:factory,office',
            'reservation_token' => 'nullable|uuid',
            'creation_session_id' => 'nullable|uuid',
            'request_date' => 'nullable|date',
            'required_date' => 'required|date',
            'source_type' => 'nullable|in:manual,sales,production',
            'source_id' => 'nullable|integer|min:1',
            'source_no' => 'nullable|string|max:80',
            'requester' => 'nullable|string|max:80',
            'remark' => 'nullable|string',
            'data_source' => ['nullable', Rule::in(self::DATA_SOURCES)],
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'required|exists:erp_items,id',
            'items.*.purchase_unit_id' => 'nullable|exists:erp_units,id',
            'items.*.expected_conversion_fingerprint' => 'nullable|string|size:64',
            'items.*.id' => 'nullable|integer|distinct',
            'items.*.request_qty' => 'required_without:items.*.purchase_quantity|numeric|min:0.0001|decimal:0,4',
            'items.*.purchase_quantity' => 'nullable|numeric|gt:0|decimal:0,4',
            'items.*.purchase_unit_price' => 'nullable|numeric|min:0|decimal:0,8',
            'items.*.amount' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'items.*.expected_date' => 'nullable|date',
            'items.*.warehouse_id' => 'nullable|exists:erp_warehouses,id',
            'items.*.priority' => 'nullable|in:low,normal,high,urgent',
            'items.*.spec_model' => 'nullable|string|max:255',
            'items.*.remark' => 'nullable|string',
        ], self::REQUEST_DATE_MESSAGES);
        $data['request_no'] = !empty($data['reservation_token'])
            ? $this->reservedDocumentNo($data, 'purchase_request', app(AuthContextService::class)->currentUser($request)?->legacy_id)
            : ($request->input('request_no') ?: $this->nextNo('PRQ'));
        $data['request_date'] = $data['request_date'] ?? now()->toDateString();
        $data['source_type'] = $data['source_type'] ?? 'manual';
        abort_if(!in_array($data['source_type'], ['sales', 'production'], true) && !empty($data['source_id']), 422, '请通过正式来源选择关联单据。');
        $data['source_id'] = in_array($data['source_type'], ['sales', 'production'], true) && isset($data['source_id']) ? (string) $data['source_id'] : null;
        if (in_array($data['source_type'], ['sales', 'production'], true)) $data['source_no'] = null;
        $data['request_status'] = 'draft';
        $data['status'] = 'draft';
        $data['data_source'] = $data['data_source'] ?? 'manual';
        $data['item_id'] = $data['items'][0]['item_id'];
        $data['request_qty'] = 0; // Replaced by authoritative base quantities when the lines are saved.
        $data['planned_qty'] = 0;
        // 记录制单人；未填需求人时默认为制单人（此前两项均为空，列表和控制台无法显示经办人）。
        $data['created_by'] = $this->operatorName($request);
        $data['requester'] = ($data['requester'] ?? null) ?: $data['created_by'];
        $operatorId = app(AuthContextService::class)->currentUser($request)?->legacy_id;
        return DB::transaction(function () use ($data, $numbers, $operatorId, $actor) {
            $items = $data['items'];
            $reservationToken = $data['reservation_token'] ?? null;
            unset($data['items'], $data['reservation_token'], $data['creation_session_id']);
            $record = app(\App\Services\Erp\PurchaseRequestCreationApplicationService::class)->create($data, $items, $actor);
            if ($reservationToken) {
                $numbers->consume($reservationToken, 'purchase_request', $record->request_no, $operatorId, 'purchase_request', $record->id);
            }
            $this->log('purchase_request', $record->id, 'create', json_encode([
                'message' => '新增采购需求', 'source' => $record->only(['source_type', 'source_id', 'source_no']),
            ], JSON_UNESCAPED_UNICODE));
            return response()->json(['message' => '采购需求已保存', 'data' => app(PurchaseRequestLifecycleApplicationService::class)->present(
                $record->fresh(['items.item.unit.standardUnit', 'items.unit.standardUnit', 'items.warehouse']))], 201);
        });
    }

    public function showRequest(Request $request, int $id)
    {
        $actor = $this->authorizePermission($request, 'purchase.request.view');
        $request->validate(['deleted' => 'nullable|in:only']);
        $lifecycle = app(PurchaseRequestLifecycleApplicationService::class);
        $query = $lifecycle->query()->with(['items.item.unit.standardUnit', 'items.unit.standardUnit', 'items.warehouse']);
        if ($request->input('deleted') === 'only') $query->onlyTrashed();
        $record = $lifecycle->present($query->findOrFail($id));
        $record->setAttribute('sales_custom_context', app(\App\Services\Erp\PurchaseSalesDemandQueryService::class)->forDocument($record, $actor));
        return response()->json($record);
    }

    public function updateRequest(Request $request, int $id)
    {
        $actor = $this->authorizePermission($request, 'purchase.request.edit');
        $data = $request->validate([
            'request_date' => 'nullable|date',
            'required_date' => 'required|date',
            'management_scope' => 'sometimes|required|string|in:factory,office',
            'source_type' => 'nullable|string|max:30',
            'source_id' => 'nullable|integer|min:1',
            'requester' => 'nullable|string|max:80',
            'remark' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'required|exists:erp_items,id',
            'items.*.purchase_unit_id' => 'nullable|exists:erp_units,id',
            'items.*.expected_conversion_fingerprint' => 'nullable|string|size:64',
            'items.*.id' => 'nullable|integer|distinct',
            'items.*.request_qty' => 'required_without:items.*.purchase_quantity|numeric|min:0.0001|decimal:0,4',
            'items.*.purchase_quantity' => 'nullable|numeric|gt:0|decimal:0,4',
            'items.*.purchase_unit_price' => 'nullable|numeric|min:0|decimal:0,8',
            'items.*.amount' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'items.*.expected_date' => 'nullable|date',
            'items.*.warehouse_id' => 'nullable|exists:erp_warehouses,id',
            'items.*.priority' => 'nullable|in:low,normal,high,urgent',
            'items.*.spec_model' => 'nullable|string|max:255',
            'items.*.remark' => 'nullable|string',
        ], self::REQUEST_DATE_MESSAGES);
        $record = app(\App\Services\Erp\PurchaseRequestApplicationService::class)->update($id, $data, fn () => $this->operatorName($request), $actor);
        return response()->json(['message' => '采购需求已更新', 'data' => $record]);
    }

    public function submitRequest(Request $request, int $id, PurchaseWorkflowApplicationService $workflow)
    {
        $actor = $this->erpAuthorize($request, 'purchase.request.submit');
        return response()->json(['message' => '采购需求已确认，可进入采购计划', 'data' => $workflow->confirmRequest($id, $this->operatorName($request), $actor)]);
    }

    public function closeRequest(Request $request, int $id, PurchaseWorkflowApplicationService $workflow)
    {
        $this->erpAuthorize($request, 'purchase.request.edit');
        return response()->json(['message' => '采购需求已关闭', 'data' => $workflow->closeRequest($id, $this->operatorName($request))]);
    }

    public function cancelRequest(Request $request, int $id, PurchaseWorkflowApplicationService $workflow)
    {
        $this->erpAuthorize($request, 'purchase.request.edit');
        return response()->json(['message' => '采购需求已取消', 'data' => $workflow->cancelRequest($id, $this->operatorName($request))]);
    }

    public function requestToPlan(Request $request, int $id)
    {
        $actor = $this->erpAuthorize($request, 'purchase.plan.create');
        $operator = $this->operatorName($request);
        return DB::transaction(function () use ($id, $operator, $actor) {
            $request = PurchaseRequest::with(['items' => fn ($query) => $query->with('item')->orderBy('id')->lockForUpdate()])
                ->lockForUpdate()->findOrFail($id);
            abort_if(!in_array($request->request_status, ['confirmed', 'partially_planned'], true), 422, '只有已确认的采购需求可以转采购计划');
            app(\App\Services\Erp\PurchaseRequestSalesAllocationService::class)->assertCanAdvance($request, $actor);
            app(\App\Services\Erp\PurchaseRequestProductionSourceService::class)->assertCanAdvance($request, $actor);
            $requestItems = $request->items->filter(fn ($line) => bccomp((string) $line->request_qty, (string) $line->converted_qty, 4) > 0);
            abort_if($requestItems->isEmpty(), 422, '采购需求明细已全部转计划，不能重复转换');
            $scope = app(PurchaseManagementScopeService::class)->assertDocumentScope($request);
            $plan = PurchasePlan::create([
                'management_scope' => $scope,
                'plan_no' => $this->nextNo('PPL'),
                'plan_date' => now()->toDateString(),
                'plan_status' => 'draft',
                'audit_status' => 'pending',
                'order_status' => 'not_ordered',
                'data_source' => 'manual',
                'remark' => "由采购需求 {$request->request_no} 生成",
                'created_by' => $operator,
            ]);
            $createdItems = [];
            foreach ($requestItems as $requestItem) {
                $remaining = bcsub((string) $requestItem->request_qty, (string) $requestItem->converted_qty, 4);
                $snapshot = $requestItem->purchase_conversion_snapshot && bccomp((string) $requestItem->converted_qty, '0', 4) === 0
                    ? $requestItem->purchase_conversion_snapshot : app(\App\Services\Erp\PurchasePlanningConversionService::class)->calculate([
                        'item_id' => $requestItem->item_id, 'required_qty' => $remaining,
                    ], $requestItem->purchase_conversion_snapshot);
                $createdItems[] = PurchasePlanItem::create([
                    'plan_id' => $plan->id,
                    'request_id' => $request->id,
                    'request_item_id' => $requestItem->id,
                    'item_id' => $requestItem->item_id,
                    'spec_model' => $requestItem->spec_model ?? $requestItem->item?->spec ?? $requestItem->item?->model ?? null,
                    'unit_id' => $requestItem->unit_id,
                    'purchase_conversion_snapshot' => $snapshot,
                    'unit_price' => $snapshot['base_unit_price'] ?? '0',
                    'plan_qty' => $remaining,
                    'required_qty' => $remaining,
                    'allocated_qty' => 0,
                    'remaining_qty' => $remaining,
                    'warehouse_id' => $requestItem->warehouse_id,
                    'expected_arrival_date' => $requestItem->expected_date,
                    'expected_date' => $requestItem->expected_date,
                    'status' => 'unallocated',
                    'line_status' => 'open',
                    'data_source' => 'manual',
                    ...$this->materialPolicySnapshot(
                        $requestItem->item,
                        $requestItem->material_policy_snapshot,
                        $requestItem->material_policy_id_snapshot,
                        $requestItem->material_policy_version_snapshot,
                    ),
                ]);
            }
            app(\App\Services\Erp\PurchasePlanApplicationService::class)->refreshPlanTotal($plan->id);
            app(\App\Services\Erp\PurchasePlanSourceAllocationService::class)->reconcile([$request], [], $createdItems);
            $this->log('purchase_request', $request->id, 'to_plan', "转采购计划 {$plan->plan_no}");
            $this->log('purchase_plan', $plan->id, 'create_from_request', "由采购需求 {$request->request_no} 生成");
            return response()->json(['message' => '已生成采购计划', 'data' => $plan->fresh(['items.item', 'items.requestItem', 'items.splits.supplier'])]);
        }, 5);
    }

    public function plans(Request $request)
    {
        $this->erpAuthorize($request, 'purchase.plan.view');
        $query = PurchasePlan::with(['items.item.unit', 'items.request', 'items.requestItem', 'items.splits.supplier', 'items.splits.item', 'items.splits.order'])->latest('updated_at');
        $this->keyword($query, $request, ['plan_no']);
        if ($request->filled('status')) $query->where('plan_status', $request->input('status'));
        $this->filterManagementScope($query, $request);
        $page = $query->paginate($this->perPage($request));
        $tasks = ApprovalTask::query()->select(['id', 'business_id', 'task_status'])->where('business_type', 'PURCHASE_PLAN')
            ->where('task_status', 'PENDING')->whereIn('business_id', $page->getCollection()->pluck('id'))
            ->latest('id')->get()->unique('business_id')->keyBy('business_id');
        $page->getCollection()->each(function (PurchasePlan $plan) use ($tasks): void {
            $task = $tasks->get($plan->id);
            $plan->setAttribute('approval_task_id', $task?->id);
            $plan->setAttribute('approval_task_status', $task?->task_status);
        });
        return response()->json($page);
    }

    public function storePlan(Request $request, DocumentNumberService $numbers)
    {
        $actor = $this->erpAuthorize($request, 'purchase.plan.create');
        $payload = $this->validatePlan($request);
        $operatorId = app(AuthContextService::class)->currentUser($request)?->legacy_id;
        $operator = $this->operatorName($request);
        $plan = app(\App\Services\Erp\PurchasePlanApplicationService::class)->create($payload, $numbers, $operatorId, $operator, $actor);
        return response()->json(['message' => '采购计划已保存', 'data' => $plan], 201);
    }

    public function showPlan(Request $request, int $id)
    {
        $actor = $this->erpAuthorize($request, 'purchase.plan.view');
        $plan = PurchasePlan::with(['items.item.unit', 'items.request', 'items.requestItem', 'items.splits.supplier', 'items.splits.item', 'items.splits.order', 'items.splits.orderItem', 'orders.supplier', 'orders.items'])->findOrFail($id);
        $task = ApprovalTask::query()->select(['id', 'business_id', 'task_status'])->where('business_type', 'PURCHASE_PLAN')->where('business_id', $id)->latest('id')->first();
        $plan->setAttribute('approval_task', $task);
        $plan->setAttribute('approval_task_id', $task?->id);
        $plan->setAttribute('approval_task_status', $task?->task_status);
        $plan->setAttribute('sales_custom_context', app(\App\Services\Erp\PurchaseSalesDemandQueryService::class)->forDocument($plan, $actor));
        return response()->json($plan);
    }

    public function updatePlan(Request $request, int $id)
    {
        $actor = $this->erpAuthorize($request, 'purchase.plan.edit');
        $payload = $this->validatePlan($request);
        $plan = app(\App\Services\Erp\PurchasePlanApplicationService::class)->update($id, $payload, $actor);
        return response()->json(['message' => '采购计划已更新', 'data' => $plan]);
    }

    public function submitPlan(Request $request, int $id, PurchaseWorkflowApplicationService $workflow)
    {
        $actor = $this->erpAuthorize($request, 'purchase.plan.edit');
        $plan = $workflow->submitPlan($id, $this->operatorName($request), $actor);
        return response()->json(['message' => $plan->audit_status === 'approved' ? '采购计划已通过，可生成采购订单' : ($plan->getAttribute('approval_task') ? '采购计划已提交审核中心' : '采购计划已提交'), 'data' => $plan]);
    }

    public function approvePlan(Request $request, int $id, PurchaseWorkflowApplicationService $workflow)
    {
        $this->authorizePermission($request, 'purchase.plan.approve');
        return response()->json(['message' => '采购计划已审核', 'data' => $workflow->approvePlan($id, $this->operatorName($request))]);
    }

    public function rejectPlan(Request $request, int $id, PurchaseWorkflowApplicationService $workflow)
    {
        $this->authorizePermission($request, 'purchase.plan.approve');
        $payload = $request->validate(['reason' => 'required|string|max:500']);
        return response()->json(['message' => '采购计划已驳回，可修改后重新提交', 'data' => $workflow->rejectPlan($id, $payload['reason'], $this->operatorName($request))]);
    }

    public function previewPlanOrders(Request $request, int $id)
    {
        $this->erpAuthorize($request, ['purchase.plan.generate_order', 'purchase.order.generate']);
        return DB::transaction(function () use ($id) {
            $plan = PurchasePlan::with(['items.item', 'items.splits.supplier'])->lockForUpdate()->findOrFail($id);
            app(PurchaseManagementScopeService::class)->assertDocumentScope($plan);
            return response()->json(['data' => $this->groupPlanItemsForOrders($plan)]);
        });
    }

    public function generateOrdersFromPlan(Request $request, int $id)
    {
        $actor = $this->erpAuthorize($request, ['purchase.plan.generate_order', 'purchase.order.generate']);
        return DB::transaction(function () use ($id, $actor) {
            $plan = PurchasePlan::with(['items.item', 'items.splits.supplier'])->lockForUpdate()->findOrFail($id);
            abort_if($plan->audit_status !== 'approved', 422, '采购计划审核后才能生成采购订单');
            $scope = app(PurchaseManagementScopeService::class)->assertDocumentScope($plan);
            app(\App\Services\Erp\PurchaseRequestSalesAllocationService::class)->assertDocumentSources($plan->items, $actor);
            $groups = $this->groupPlanItemsForOrders($plan);
            abort_if(empty($groups), 422, '没有可生成订单的供应商明细');
            $orders = [];
            foreach ($groups as $group) {
                $preparedItems = collect($group['items']);
                $lineAmount = $preparedItems->sum(fn (array $line) => (float) $line['conversion_snapshot']['amount']);
                $taxAmount = $preparedItems->sum(function (array $line) {
                    $amount = (float) $line['conversion_snapshot']['amount'];
                    $taxRate = (float) ($line['tax_rate'] ?? 0);

                    return $taxRate > 0 ? $amount * $taxRate / (100 + $taxRate) : 0;
                });
                $order = PurchaseOrder::create([
                    'management_scope' => $scope,
                    'purchase_order_no' => $this->nextNo('POD'),
                    'plan_id' => $plan->id,
                    'source_type' => 'purchase_plan',
                    'source_no' => $plan->plan_no,
                    'supplier_id' => $group['supplier_id'],
                    'order_date' => now()->toDateString(),
                    'currency' => app(FinanceExchangeRateService::class)->baseCurrency()->currency_code,
                    'purchase_status' => 'draft',
                    'audit_status' => 'pending',
                    'receipt_status' => 'not_received',
                    'total_qty' => $preparedItems->sum(fn (array $line) => (float) $line['conversion_snapshot']['purchase_qty']),
                    'tax_mode' => 'tax_included',
                    'tax_amount' => $taxAmount,
                    'total_amount' => $lineAmount,
                    'data_source' => 'manual',
                    'remark' => "由采购计划 {$plan->plan_no} 生成",
                ]);
                foreach ($preparedItems as $line) {
                    $conversion = $line['conversion_snapshot'];
                    $commercial = app(\App\Services\Erp\PurchaseFinancialFactService::class)->commercialLine(
                        (string) $conversion['purchase_qty'], (string) $conversion['amount'], (string) $conversion['purchase_unit_price'],
                    );
                    $conversion['amount'] = $commercial['amount'];
                    $conversion['purchase_unit_price'] = $commercial['unit_price'];
                    $conversion['base_unit_price'] = app(\App\Services\Erp\UnitConversionDomainService::class)->calculateBaseUnitPrice($commercial['unit_price'], $conversion['conversion_factor_snapshot']);
                    app(\App\Services\Erp\PurchaseFinancialFactService::class)->assertUnitPrice($conversion['base_unit_price']);
                    $conversion['purchase_conversion_snapshot'] = array_replace($conversion['purchase_conversion_snapshot'], [
                        'amount' => $commercial['amount'], 'purchase_unit_price' => $conversion['purchase_unit_price'],
                        'base_unit_price' => $conversion['base_unit_price'],
                    ]);
                    $orderItem = PurchaseOrderItem::create([
                        'order_id' => $order->id,
                        'plan_id' => $plan->id,
                        'plan_item_id' => $line['plan_item_id'],
                        'plan_split_id' => $line['plan_split_id'],
                        'supplier_split_id' => $line['plan_split_id'],
                        'request_id' => $line['request_id'] ?? null,
                        'request_item_id' => $line['request_item_id'] ?? null,
                        'item_id' => $line['item_id'],
                        'spec_model' => $line['spec_model'] ?? null,
                        'supplier_id' => $group['supplier_id'],
                        'order_qty' => $conversion['purchase_qty'],
                        'remaining_qty' => $conversion['purchase_qty'],
                        'unit_price' => $conversion['purchase_unit_price'],
                        ...$conversion,
                        'tax_rate' => $line['tax_rate'],
                        'amount' => $conversion['amount'],
                        'expected_arrival_date' => $line['expected_arrival_date'],
                        'recommended_supplier_id_snapshot' => $line['recommended_supplier_id_snapshot'],
                        'recommended_price_snapshot' => $line['recommended_price_snapshot'],
                        'recommendation_basis_snapshot' => $line['recommendation_basis_snapshot'],
                        'recommendation_time' => $line['recommendation_time'],
                        'actual_supplier_id' => $group['supplier_id'],
                        'supplier_override_reason' => $line['supplier_override_reason'],
                        'supplier_override_remark' => $line['supplier_override_remark'],
                        'supplier_override_by' => $line['supplier_override_by'],
                        'supplier_override_at' => $line['supplier_override_at'],
                        'data_source' => 'manual',
                        'material_policy_id_snapshot' => $line['material_policy_id_snapshot'] ?? null,
                        'material_policy_version_snapshot' => $line['material_policy_version_snapshot'] ?? null,
                        'material_policy_snapshot' => $line['material_policy_snapshot'] ?? null,
                    ]);
                    PurchasePlanSupplierSplit::whereKey($line['plan_split_id'])->increment('ordered_qty', $line['purchase_qty']);
                    PurchasePlanSupplierSplit::whereKey($line['plan_split_id'])->update([
                        'order_id' => $order->id,
                        'order_item_id' => $orderItem->id,
                        'split_status' => 'ordered',
                    ]);
                    PurchasePlanItem::whereKey($line['plan_item_id'])->increment('ordered_qty', $line['purchase_qty']);
                }
                app(\App\Services\Erp\PurchaseFinancialFactService::class)->refreshOrder($order);
                $orders[] = $order->fresh(['items.item', 'supplier']);
                $this->log('purchase_order', $order->id, 'create_from_plan', "由采购计划 {$plan->plan_no} 生成");
            }
            $remaining = PurchasePlanSupplierSplit::where('plan_id', $plan->id)->where(function ($q) {
                $q->whereNull('order_id')->orWhere('split_status', '!=', 'ordered');
            })->count();
            $plan->update(['order_status' => $remaining > 0 ? 'partially_ordered' : 'order_generated']);
            $this->log('purchase_plan', $plan->id, 'generate_orders', '生成采购订单：' . count($orders) . ' 张');
            return response()->json(['message' => '采购订单已生成', 'data' => $orders]);
        });
    }

    public function currencies(Request $request, PurchaseCurrencyService $currencies)
    {
        $this->erpAuthorize($request, [
            'purchase.order.view', 'purchase.order.create', 'purchase.order.edit',
            'purchase.receipt.view', 'purchase.receipt.create', 'purchase.receipt.edit',
            'finance.invoice.view', 'finance.invoice.create', 'finance.invoice.edit_draft',
        ]);
        $input = $request->validate(['date' => 'nullable|date_format:Y-m-d']);
        return response()->json(['data' => $currencies->options($input['date'] ?? now()->toDateString())]);
    }

    public function orders(Request $request, PurchaseReceiptApplicationService $receipts)
    {
        $this->erpAuthorize($request, 'purchase.order.view');
        $query = PurchaseOrder::with(['supplier', 'plan', 'items.item.unit'])->latest('updated_at');
        $this->keyword($query, $request, ['purchase_order_no'], ['supplier' => ['supplier_code', 'supplier_name']]);
        // “逾期未到货”：已审核、未全部到货、未关闭取消，且预计到货日期早于今天。
        if ($request->input('status') === 'overdue') $query->where('audit_status', 'approved')->whereNotIn('purchase_status', ['draft', 'closed', 'cancelled', 'received'])
            ->whereIn('receipt_status', ['not_received', 'partial'])->whereNotNull('expected_arrival_date')->whereDate('expected_arrival_date', '<', now()->toDateString());
        elseif ($request->filled('status')) $query->where('purchase_status', $request->input('status'));
        $this->filterManagementScope($query, $request);
        $page = $query->paginate($this->perPage($request));
        $orders = $receipts->decorateOrders($page->getCollection());
        $taskMap = ApprovalTask::query()
            ->where('business_type', 'PURCHASE_ORDER')
            ->whereIn('business_id', $orders->pluck('id'))
            ->latest('id')
            ->get()
            ->unique('business_id')
            ->keyBy('business_id');
        $orders->each(function (PurchaseOrder $order) use ($taskMap) {
            if ($order->purchase_status === 'draft') {
                $order->setAttribute('expected_version', PurchaseOrderDraftApplicationService::version($order));
            }
            $task = $taskMap->get($order->id);
            $order->setAttribute('approval_task_id', $task?->id);
            $order->setAttribute('approval_task_status', $task?->task_status);
        });
        $page->setCollection($orders);
        return response()->json($page);
    }

    public function storeOrder(Request $request, DocumentNumberService $numbers)
    {
        $actor = $this->erpAuthorize($request, 'purchase.order.create');
        $payload = $this->validateOrder($request);
        $this->assertSupplierValid((int) $payload['supplier_id']);
        $order = app(PurchaseOrderDraftApplicationService::class)->create($payload, $numbers, $actor->legacy_id);
        $order->setAttribute('expected_version', PurchaseOrderDraftApplicationService::version($order));
        return response()->json(['message' => '采购订单已保存', 'data' => $order], 201);
    }

    public function showOrder(
        Request $request,
        int $id,
        PurchaseReceiptApplicationService $receipts,
        PurchaseOrderFinanceSummaryService $financeSummary,
    )
    {
        $actor = $this->erpAuthorize($request, 'purchase.order.view');
        $order = PurchaseOrder::with([
            'supplier',
            'plan',
            'items.item.unit.standardUnit', 'items.purchaseUnit.standardUnit', 'items.baseUnit.standardUnit',
            'items.request',
            'items.requestItem.request',
            'items.plan',
            'items.planItem.plan',
            'items.planSplit.supplier',
            'items.supplierSplit.supplier',
            'items.supplierSplit.plan',
            'items.supplierSplit.planItem',
            'receipts.items.orderItem',
            'receipts.items.receipt:id,settlement_mode',
            'attachments' => fn ($query) => $query->where('status', 'active')->latest('id'),
            'logs',
        ])->findOrFail($id);
        $order = $receipts->decorateOrder($order);
        if ($order->purchase_status === 'draft') {
            $order->setAttribute('expected_version', PurchaseOrderDraftApplicationService::version($order));
        }
        $order->setAttribute('finance_summary', $financeSummary->forOrder($order));
        $approvalTask = ApprovalTask::query()
            ->with(['nodes.decisions'])
            ->where('business_type', 'PURCHASE_ORDER')
            ->where('business_id', $order->id)
            ->latest('id')
            ->first();
        $order->setAttribute('approval_task', $approvalTask);
        $order->setAttribute('sales_custom_context', app(\App\Services\Erp\PurchaseSalesDemandQueryService::class)->forDocument($order, $actor));

        return response()->json($order);
    }

    public function updateOrder(Request $request, int $id)
    {
        $actor = $this->erpAuthorize($request, 'purchase.order.edit');
        $payload = $this->validateOrder($request, true);
        $this->assertSupplierValid((int) $payload['supplier_id']);
        $order = app(PurchaseOrderDraftApplicationService::class)->update($id, $payload, $actor->legacy_id);
        $order->setAttribute('expected_version', PurchaseOrderDraftApplicationService::version($order));
        return response()->json(['message' => '采购订单已更新', 'data' => $order]);
    }

    public function submitOrder(Request $request, int $id, PurchaseWorkflowApplicationService $workflow)
    {
        $user = $this->erpAuthorize($request, 'purchase.order.edit');
        $payload = $request->validate(['expected_version' => 'required|string|size:64']);
        $order = $workflow->submitOrder($id, $this->operatorName($request), $user, $payload['expected_version']);
        $task = $order->getAttribute('approval_task');
        return response()->json(['message' => $order->purchase_status === 'processing' ? '采购订单已确认，待到货' : ($task ? '采购订单已提交审核中心' : '采购订单已提交'), 'data' => $order]);
    }
    public function approveOrder(Request $request, int $id, PurchaseWorkflowApplicationService $workflow)
    {
        $this->authorizePermission($request, 'purchase.order.approve');
        $this->assertNoPendingApprovalTask($id);
        return response()->json(['message' => '采购订单已审核', 'data' => $workflow->approveOrder($id, $this->operatorName($request))]);
    }
    public function rejectOrder(Request $request, int $id, PurchaseWorkflowApplicationService $workflow)
    {
        $this->authorizePermission($request, 'purchase.order.approve');
        $this->assertNoPendingApprovalTask($id);
        return response()->json(['message' => '采购订单已驳回', 'data' => $workflow->rejectOrder($id, $this->operatorName($request))]);
    }
    public function cancelOrder(Request $request, int $id, PurchaseWorkflowApplicationService $workflow)
    {
        $this->erpAuthorize($request, 'purchase.order.cancel');
        return response()->json(['message' => '采购订单已取消', 'data' => $workflow->cancelOrder($id, $this->operatorName($request))]);
    }

    public function closeOrder(Request $request, int $id, PurchaseWorkflowApplicationService $workflow)
    {
        $this->erpAuthorize($request, 'purchase.order.cancel');
        return response()->json(['message' => '采购订单已关闭', 'data' => $workflow->closeOrder($id, $this->operatorName($request))]);
    }

    public function orderToReceipt(Request $request, int $id, PurchaseReceiptApplicationService $receipts)
    {
        $this->erpAuthorize($request, 'purchase.receipt.create');
        $receipt = $receipts->generateFromOrder($id, $this->operatorName($request));
        return response()->json(['message' => '到货单已生成；该草稿确认前不能重复生成', 'data' => $receipt]);
    }

    public function receipts(Request $request)
    {
        $this->erpAuthorize($request, 'purchase.receipt.view');
        $query = PurchaseReceipt::with(['supplier', 'order', 'items.item.unit', 'items.orderItem', 'items.receipt:id,settlement_mode,stock_post_status,confirm_status', 'items.warehouse', 'items.location', 'items.defectHandlings'])->latest('updated_at');
        $this->keyword($query, $request, ['receipt_no'], ['supplier' => ['supplier_code', 'supplier_name']]);
        if ($request->filled('status')) $query->where('confirm_status', $request->input('status'));
        $this->filterManagementScope($query, $request);
        $page = $query->paginate($this->perPage($request));
        $page->getCollection()->each(fn (PurchaseReceipt $receipt) => $this->includePendingDefectQuantities($receipt));
        return response()->json($page);
    }

    private function includePendingDefectQuantities(PurchaseReceipt $receipt): void
    {
        foreach ($receipt->items as $line) {
            $line->setAttribute('pending_defect_base_qty', PurchaseDefectApplicationService::quantityFacts($line)['remaining_qty']);
        }
    }

    public function storeReceipt(Request $request)
    {
        $actor = $this->erpAuthorize($request, 'purchase.receipt.create');
        $payload = $this->validateReceipt($request);
        $payload['_operator_id'] = $actor->legacy_id;
        $receipt = app(\App\Services\Erp\PurchaseReceiptDraftApplicationService::class)->save($payload, null);
        return response()->json(['message' => '到货单已保存', 'data' => $receipt], 201);
    }

    public function showReceipt(Request $request, int $id)
    {
        $actor = $this->erpAuthorize($request, 'purchase.receipt.view');
        $context = app(\App\Services\Erp\PurchaseSalesDemandQueryService::class);
        if ($request->boolean('order_item_candidates')) {
            $this->erpAuthorize($request, 'purchase.receipt.edit');
            $filters = $request->validate([
                'keyword' => 'nullable|string|max:255',
                'category_id' => 'nullable|integer|min:1',
            ]);
            $receipt = PurchaseReceipt::findOrFail($id);
            $page = app(PurchaseReceiptApplicationService::class)->orderItemCandidates($receipt, $filters, $this->perPage($request));
            // 草稿中新增或换行时只投影当前页允许选择的订单明细，不携带整张订单的图纸。
            $ids = array_column($page['data'], 'id');
            $page['sales_custom_context'] = $ids ? $context->forDocument(
                $receipt->order()->with(['items' => fn ($query) => $query->whereKey($ids)])->firstOrFail(), $actor
            ) : [];
            return response()->json($page);
        }
        $receipt = PurchaseReceipt::with([
            'supplier', 'order', 'items.item.unit.standardUnit', 'items.purchaseUnit.standardUnit', 'items.baseUnit.standardUnit',
            'items.orderItem', 'items.receipt:id,settlement_mode,stock_post_status,confirm_status', 'items.warehouse', 'items.location', 'items.allocations.warehouse', 'items.allocations.location', 'items.allocations.physicalEntries', 'items.defectHandlings',
            'attachments' => fn ($query) => $query->where('status', 'active')->latest('id'),
            'logs' => fn ($query) => $query->withoutCostDetails(),
        ])->findOrFail($id);
        $this->includePendingDefectQuantities($receipt);
        $receipt->setAttribute('sales_custom_context', $context->forDocument($receipt, $actor));
        return response()->json($receipt);
    }

    public function uploadAttachment(Request $request, PurchaseAttachmentApplicationService $attachments)
    {
        $payload = $request->validate([
            'file' => 'required|file|max:51200|mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt,zip,rar',
            'document_type' => ['required', Rule::in(['order', 'receipt', 'exchange'])],
            'document_id' => 'nullable|integer',
            'draft_token' => 'nullable|string|max:120',
            'attachment_type' => ['nullable', Rule::in(['contract', 'quotation', 'delivery_note', 'inspection_report', 'invoice', 'technical', 'other'])],
        ]);
        abort_if(empty($payload['document_id']) && empty($payload['draft_token']), 422, '采购附件必须关联单据或当前新增草稿');
        $actor = $this->erpAuthorize($request, match ($payload['document_type']) {
            'order' => ['purchase.order.create', 'purchase.order.edit'],
            'receipt' => ['purchase.receipt.create', 'purchase.receipt.edit'],
            'exchange' => ['purchase.exchange.manage'],
        });

        if (!empty($payload['document_id'])) {
            $document = match ($payload['document_type']) {
                'order' => PurchaseOrder::findOrFail($payload['document_id']),
                'receipt' => PurchaseReceipt::findOrFail($payload['document_id']),
                'exchange' => PurchaseExchangeOrder::findOrFail($payload['document_id']),
            };
            $editable = $payload['document_type'] === 'order'
                ? $document->purchase_status === 'draft'
                : ($payload['document_type'] === 'receipt' ? $document->confirm_status === 'draft' : $document->exchange_status === 'processing');
            abort_unless($editable, 422, '只有可编辑状态的采购单据允许新增附件');
        }

        $file = $payload['file'];
        unset($payload['file']);
        $attachment = $attachments->upload($file, $payload + ['attachment_type' => 'other'], $actor);
        if (!empty($payload['document_id'])) {
            $this->log('purchase_'.$payload['document_type'], (int) $payload['document_id'], 'upload_attachment', '上传采购附件：'.$attachment->original_name);
        }

        return response()->json(['message' => '采购附件已上传', 'data' => $this->attachmentPayload($attachment)], 201);
    }

    public function previewAttachment(Request $request, int $id)
    {
        $attachment = $this->visibleAttachment($request, $id);
        abort_unless($this->isInlinePreviewable($attachment), 422, '该文件类型不支持在线预览');
        return Storage::disk($attachment->storage_disk)->response($attachment->storage_path, $attachment->original_name, [
            'Content-Type' => $attachment->mime_type,
            'Content-Disposition' => 'inline; filename="'.$attachment->original_name.'"',
        ]);
    }

    public function downloadAttachment(Request $request, int $id)
    {
        $attachment = $this->visibleAttachment($request, $id);
        return Storage::disk($attachment->storage_disk)->download($attachment->storage_path, $attachment->original_name);
    }

    public function deleteAttachment(Request $request, int $id, PurchaseAttachmentApplicationService $attachments)
    {
        $attachment = $this->visibleAttachment($request, $id);
        // 仅草稿的附件允许编辑岗维护，整单删除仍由各自的 delete 权限控制。
        $actor = $this->erpAuthorize($request, match ($attachment->document_type) {
            'order' => ['purchase.order.edit', 'purchase.order.delete'],
            'receipt' => ['purchase.receipt.edit', 'purchase.receipt.delete'],
            'exchange' => 'purchase.exchange.manage',
            default => abort(403, '不支持该采购附件类型'),
        });
        $attachments->softDelete($attachment, $actor);

        return response()->json(['message' => '采购附件已删除', 'data' => ['id' => $attachment->id]]);
    }

    public function generateReceiptSerials(Request $request, InventorySerialApplicationService $serials)
    {
        $this->erpAuthorize($request, ['purchase.receipt.create', 'purchase.receipt.edit']);
        $data = $request->validate([
            'item_id' => 'required|exists:erp_items,id',
            'quantity' => 'required|integer|min:1|max:500',
        ]);

        $item = Item::findOrFail($data['item_id']);

        return response()->json([
            'data' => $serials->generateForItem($item, (int) $data['quantity']),
        ]);
    }

    public function updateReceipt(Request $request, int $id)
    {
        $this->erpAuthorize($request, 'purchase.receipt.edit');
        $receipt = PurchaseReceipt::findOrFail($id);
        abort_if($receipt->confirm_status !== 'draft', 422, '只有草稿到货单可以编辑');
        $payload = $this->validateReceipt($request);
        $receipt = app(\App\Services\Erp\PurchaseReceiptDraftApplicationService::class)->save($payload, $receipt);
        return response()->json(['message' => '到货单已保存', 'data' => $receipt]);
    }

    public function confirmReceipt(int $id, Request $request, PurchaseReceiptConfirmationApplicationService $service)
    {
        $this->authorizePermission($request, 'purchase.receipt.confirm');
        $user = app(AuthContextService::class)->currentUser($request);
        $receipt = $service->confirm($id, $user?->legacy_id, $user?->username ?: '系统', $user);

        return response()->json([
            'message' => $receipt->stock_post_status === 'posted'
                ? '到货已确认并自动完成库存过账'
                : ($receipt->stock_post_status === 'not_required'
                    ? '到货已确认，非库存物料已完成采购履约'
                    : '到货已确认，库存物料等待库存过账'),
            'data' => $receipt,
        ]);
    }

    public function defectRows(Request $request)
    {
        $this->authorizePermission($request, 'purchase.quality.view');
        $request->validate([
            'handling_id' => 'nullable|integer|min:1',
            'handling_no' => 'nullable|string|max:80',
            'responsible_party' => 'nullable|string|max:80',
            'handling_status' => 'nullable|in:pending,processing,completed,cancelled,pending_approval',
            'handling_method' => 'nullable|in:return_supplier,exchange,concession,repair,scrap,pending',
        ]);
        $query = PurchaseReceiptItem::with(['receipt.supplier', 'receipt.order', 'item.unit', 'defectHandlings.logs', 'defectHandlings.replacementReceipt', 'defectHandlings.exchangeOrder'])
            ->whereHas('receipt', fn ($q) => $q->where('confirm_status', 'confirmed'))
            ->where(function ($q) {
                $q->where('unqualified_base_qty', '>', 0)
                    ->orWhereRaw('actual_base_qty > qualified_base_qty + unqualified_base_qty')
                    ->orWhereHas('defectHandlings');
            })
            ->latest('updated_at')->latest('id');

        $scope = app(PurchaseManagementScopeService::class)->requestScope($request);
        if ($scope !== null) $query->whereHas('receipt', fn ($q) => $q->where('management_scope', $scope));

        if ($request->filled('receipt_no')) {
            $query->whereHas('receipt', fn ($q) => $q->where('receipt_no', 'like', '%' . $request->input('receipt_no') . '%'));
        }
        if ($request->filled('purchase_order_no')) {
            $query->whereHas('receipt.order', fn ($q) => $q->where('purchase_order_no', 'like', '%' . $request->input('purchase_order_no') . '%'));
        }
        if ($request->filled('supplier_id')) {
            $query->whereHas('receipt', fn ($q) => $q->where('supplier_id', $request->input('supplier_id')));
        }
        if ($request->filled('keyword')) {
            $keyword = $request->input('keyword');
            $query->whereHas('item', fn ($q) => $q->where('item_code', 'like', "%{$keyword}%")->orWhere('item_name', 'like', "%{$keyword}%"));
        }
        // 同一到货行可能有多次处置。单号、状态、处理方式要命中同一张处置单，避免无关历史覆盖待审批单。
        $settings = app(SystemSettingService::class);
        $matching = null;
        if ($request->anyFilled(['handling_id', 'handling_no', 'handling_status', 'handling_method', 'responsible_party'])) {
            $parties = [];
            if ($request->filled('responsible_party')) {
                $party = $request->input('responsible_party');
                $parties = array_unique([
                    $settings->qualityResponsiblePartyCode($party) ?? $party,
                    $settings->qualityResponsiblePartyLabel($party) ?? $party,
                ]);
            }
            $matching = function ($q) use ($request, $parties) {
                if ($parties) $q->whereIn('responsible_party', $parties);
                if ($request->filled('handling_id')) $q->whereKey($request->integer('handling_id'));
                if ($request->filled('handling_no')) {
                    $number = trim($request->input('handling_no'));
                    $q->where(fn ($doc) => $doc->where('handling_no', $number)->orWhere('business_doc_no', $number));
                }
                if ($request->filled('handling_method')) $q->where('handling_method', $request->input('handling_method'));
                if ($request->input('handling_status') === 'pending_approval') $q->pendingApproval();
                elseif ($request->filled('handling_status')) $q->where('handling_status', $request->input('handling_status'));
            };
            $query->whereHas('defectHandlings', $matching);
        }
        if ($request->filled('date_from')) {
            $query->whereHas('receipt', fn ($q) => $q->whereDate('receipt_date', '>=', $request->input('date_from')));
        }
        if ($request->filled('date_to')) {
            $query->whereHas('receipt', fn ($q) => $q->whereDate('receipt_date', '<=', $request->input('date_to')));
        }

        $paginator = $query->paginate($this->perPage($request));
        // 仅筛选当页显示的处置单。数量计算仍使用完整历史，不能把其他单据已占用的数量释放出来。
        $matchedIds = $matching ? PurchaseDefectHandling::query()
            ->whereIn('receipt_item_id', $paginator->getCollection()->modelKeys())
            ->where($matching)->pluck('id')->flip() : null;
        $handlingIds = $matchedIds?->keys() ?? $paginator->getCollection()->flatMap(fn ($line) => $line->defectHandlings->modelKeys());
        $tasks = ApprovalTaskSummary::forBusinessIds('PURCHASE_DEFECT_HANDLING', $handlingIds);
        $paginator->setCollection($paginator->getCollection()->map(function (PurchaseReceiptItem $line) use ($matchedIds, $tasks, $settings) {
            $receipt = $line->receipt;
            $handlings = $line->defectHandlings
                ->filter(fn ($row) => $matchedIds === null || $matchedIds->has($row->id))
                ->sortByDesc('id')->values();
            foreach ($handlings as $handling) {
                $handling->fill($tasks[$handling->id]);
                $party = $handling->responsible_party;
                $handling->setAttribute('responsible_party_code', $settings->qualityResponsiblePartyCode($party));
                $handling->setAttribute('responsible_party_label', $settings->qualityResponsiblePartyLabel($party) ?? $party);
            }
            $pending = $handlings->where('handling_status', 'processing')->whereIn('current_step', PurchaseDefectHandling::APPROVAL_STEPS);
            // 列表优先展示待审批单。每笔历史仍保留自己的任务，避免同一到货明细下串单。
            $display = $pending->first() ?? $handlings->first();

            return [
                'id' => "{$receipt->id}-{$line->id}",
                'receipt_id' => $receipt->id,
                'receipt_item_id' => $line->id,
                'receipt_no' => $receipt->receipt_no,
                'management_scope' => $receipt->management_scope,
                'management_scope_snapshot' => $line->management_scope_snapshot,
                'purchase_order_no' => $receipt->order?->purchase_order_no ?: '--',
                'supplier_id' => $receipt->supplier_id,
                'supplier_name' => $receipt->supplier?->supplier_name ?: '--',
                'item_id' => $line->item_id,
                'item_code' => $line->item?->item_code ?: '',
                'item_name' => $line->item?->item_name ?: '',
                'unit_name' => $line->base_unit_name_snapshot ?: $line->item?->unit?->unit_name ?: '',
                ...PurchaseDefectApplicationService::quantityFacts($line),
                'approval_task_id' => $display?->approval_task_id,
                'approval_task_status' => $display?->approval_task_status,
                'approval_task' => $display?->approval_task,
                'handlings' => $handlings,
                'latest_handling' => $handlings->first(),
                'pending_approval_count' => $pending->count(),
                'pending_approval' => $pending->first(),
            ];
        }));

        return response()->json($paginator);
    }

    public function storeDefectHandling(Request $request, PurchaseDefectApplicationService $service)
    {
        $operator = $this->authorizePermission($request, 'purchase.quality.handle');
        $data = $request->validate([
            'client_command_id' => 'required|string|max:120',
            'receipt_item_id' => 'required|integer|exists:erp_purchase_receipt_items,id',
            'handling_method' => 'required|in:return_supplier,exchange,concession,repair,scrap,pending',
            'handling_qty' => 'required|numeric|min:0.0001|max:9999999999.9999|multiple_of:0.0001',
            'defect_reason' => 'required|string|max:120',
            'defect_description' => 'nullable|string',
            'responsible_party' => 'required|string|max:80',
            'remark' => 'nullable|string',
        ], [
            'client_command_id.required' => '缺少本次处置的请求标识，请重新打开处理单。',
            'handling_qty.multiple_of' => '处理数量最多支持 4 位小数。',
        ]);

        $handling = $service->create(
            $data,
            $operator->legacy_id,
            $operator->nickname ?: $operator->username,
            $operator,
        );
        return response()->json(['message' => '不合格品处理单已创建，请按状态继续执行后续动作', 'data' => $handling], 201);
    }

    public function actionDefectHandling(Request $request, int $id, PurchaseDefectApplicationService $service)
    {
        $approval = in_array($request->input('action'), ['approve_concession', 'approve_scrap'], true);
        $operator = $this->erpAuthorize($request, $approval ? PurchaseDefectApplicationService::APPROVAL_PERMISSIONS : 'purchase.quality.handle');
        if ($approval) $this->authorizePermission($request, 'purchase.quality.view');
        $data = $request->validate([
            'action' => 'required|in:approve_concession,start_repair,complete_repair,approve_scrap,confirm_scrap',
            'result_description' => 'nullable|string|max:1000',
        ]);
        $handling = $service->action($id, $data['action'], $data, $operator->nickname ?: $operator->username, $operator->legacy_id);
        return response()->json(['message' => '不合格品后续动作已完成', 'data' => $handling]);
    }

    /** 采购价格预警：表单提交前按当前明细比较历史价（尚未保存的数据）。 */
    public function priceCheck(Request $request, PurchasePriceCheckService $service)
    {
        $this->erpAuthorize($request, ['purchase.order.view', 'purchase.order.create', 'purchase.order.edit', 'purchase.plan.view']);
        $data = $request->validate([
            'supplier_id' => 'nullable|integer',
            'exclude_order_id' => 'nullable|integer',
            'currency' => $this->currencyRules(),
            'lines' => 'required|array|max:200',
            'lines.*.item_id' => 'required|integer',
            'lines.*.base_unit_price' => 'required|numeric|min:0',
            'lines.*.line_key' => 'nullable',
        ]);
        return response()->json(['data' => $service->check($data['supplier_id'] ?? null, $data['lines'], $data['exclude_order_id'] ?? null, $data['currency'] ?? null)]);
    }

    /** 采购价格预警：订单详情、审核任务里查看本订单与历史价的对比。 */
    public function orderPriceCheck(Request $request, int $id, PurchasePriceCheckService $service)
    {
        $this->erpAuthorize($request, ['purchase.order.view', 'approval.task.view']);
        return response()->json(['data' => $service->checkOrder(PurchaseOrder::with('items')->findOrFail($id))]);
    }

    public function priceHistories(Request $request)
    {
        $this->erpAuthorize($request, ['purchase.order.view', 'purchase.plan.view', 'master.supplier.view']);
        $query = PurchasePriceHistory::query();
        $scope = app(PurchaseManagementScopeService::class)->requestScope($request);
        if ($scope !== null) $query->whereHas('item', fn ($q) => $q->where('management_scope', $scope));
        if ($request->has('latest_item_ids')) {
            $data = $request->validate([
                'supplier_id' => 'required|integer|min:1',
                'management_scope' => 'required|in:factory,office',
                'latest_item_ids' => 'required|array|max:100', 'latest_item_ids.*' => 'required|integer|min:1',
                'currency' => $this->currencyRules(),
            ]);
            // 基本单位价仍是原币，只能按本单币种取同一供应商的最近成交价。
            $fields = ['item_id', 'unit_id', 'price', 'conversion_factor_snapshot', 'base_unit_id', 'base_unit_price'];
            $ranked = $query->where('supplier_id', $data['supplier_id'])->whereIn('item_id', $data['latest_item_ids'])
                ->where('currency', $data['currency'] ?? app(FinanceExchangeRateService::class)->baseCurrency()->currency_code)->where('tax_mode', 'tax_included')
                ->where(fn ($q) => $q->where('base_unit_price', '>', 0)->orWhere('price', '>', 0))
                ->select($fields)
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY item_id ORDER BY effective_date DESC, created_at DESC, id DESC) AS price_rank');
            // 沿用模型的基本单位高精度价格回显；同包装报价不经基本单价除乘两次舍入。
            $prices = PurchasePriceHistory::query()->fromSub($ranked, 'ranked')->where('price_rank', 1)->get($fields);
            return response()->json(['data' => $prices]);
        }
        $query->with(['supplier', 'item.unit'])->latest('effective_date')->latest();
        if ($request->filled('currency')) {
            $data = $request->validate(['currency' => 'string|max:10']);
            $query->where('currency', $data['currency']);
        }
        if ($request->filled('supplier_id')) $query->where('supplier_id', $request->input('supplier_id'));
        if ($request->filled('item_id')) $query->where('item_id', $request->input('item_id'));
        return response()->json($query->paginate($this->perPage($request)));
    }

    public function supplierItemStats(Request $request)
    {
        $this->erpAuthorize($request, ['purchase.order.view', 'purchase.plan.view', 'master.supplier.view']);
        $query = SupplierItemStat::with(['supplier', 'item.unit'])->latest('updated_at');
        $scope = app(PurchaseManagementScopeService::class)->requestScope($request);
        if ($scope !== null) $query->whereHas('item', fn ($q) => $q->where('management_scope', $scope));
        if ($request->filled('supplier_id')) $query->where('supplier_id', $request->input('supplier_id'));
        if ($request->filled('item_id')) $query->where('item_id', $request->input('item_id'));
        return response()->json($query->paginate($this->perPage($request)));
    }

    public function conversionPreview(Request $request, \App\Services\Erp\PurchasePlanningConversionService $service)
    {
        $this->authorizeConversionPreview($request);
        $line = $request->validate($this->conversionPreviewRules());
        return response()->json(['data' => $this->previewConversionLine($line, $service)]);
    }

    public function batchConversionPreview(Request $request, \App\Services\Erp\PurchasePlanningConversionService $service,
        \App\Services\Erp\UnitConversionDomainService $domain)
    {
        app(\App\Services\Erp\MasterDataAccessService::class)->authorizeRead($request, 'items');
        $data = $request->validate([
            'item_ids' => 'sometimes|array', 'item_ids.*' => 'required|integer|min:1',
            'selections' => 'sometimes|array', 'selections.*.item_id' => 'required|integer|min:1',
            'selections.*.unit_id' => 'nullable|integer|min:1',
            'lines' => 'sometimes|array', 'lines.*' => 'required|array',
        ]);
        if (!empty($data['lines'])) $this->authorizeConversionPreview($request);
        $itemIds = array_values(array_unique(array_map('intval', $data['item_ids'] ?? [])));
        $selections = collect($data['selections'] ?? [])->groupBy('item_id');
        $options = [];
        if ($itemIds) {
            abort_if(Item::whereIn('id', $itemIds)->count() !== count($itemIds), 422, '采购物料不存在');
            $conversions = $domain->activePurchaseConversions($itemIds)
                ->with(['purchaseUnit.standardUnit', 'baseUnit.standardUnit'])
                ->orderByDesc('is_default')->orderBy('id')->get()->groupBy('item_id');
            foreach ($itemIds as $itemId) {
                $rows = $conversions->get($itemId, collect());
                $unitIds = $selections->get($itemId, collect())->pluck('unit_id')->filter()->map('intval')->all();
                // 默认选项仍为 10 条；已选单位单独带回，不能截断完整单据的历史选择。
                $options[$itemId] = $rows->take(10)->merge($rows->whereIn('purchase_unit_id', $unitIds))->unique('id')->values();
            }
        }
        $previews = [];
        foreach ($data['lines'] ?? [] as $line) {
            try {
                $validated = \Illuminate\Support\Facades\Validator::make($line, $this->conversionPreviewRules())->validate();
                $previews[] = ['data' => $this->previewConversionLine($validated, $service)];
            } catch (\Illuminate\Validation\ValidationException $error) {
                $previews[] = ['error' => collect($error->errors())->flatten()->first() ?: $error->getMessage()];
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                if ($error->getStatusCode() !== 422) throw $error;
                $previews[] = ['error' => $error->getMessage()];
            }
        }
        return response()->json(['data' => ['options' => (object) $options, 'previews' => $previews]]);
    }

    private function authorizeConversionPreview(Request $request): void
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        abort_unless($user && array_intersect($auth->permissionCodes($user), [
            'purchase.request.create', 'purchase.request.edit', 'purchase.plan.create', 'purchase.plan.edit',
        ]), 403, '没有采购需求或计划编辑权限');
    }

    private function conversionPreviewRules(): array
    {
        return [
            'item_id' => 'required|integer|exists:erp_items,id',
            'management_scope' => 'sometimes|required|string|in:factory,office',
            'required_qty' => 'required_without:purchase_quantity|numeric|gt:0',
            'purchase_unit_id' => 'nullable|integer|exists:erp_units,id',
            'purchase_quantity' => 'nullable|numeric|gt:0',
            'purchase_unit_price' => 'nullable|numeric|min:0|decimal:0,8',
            'amount' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'document_type' => 'required|in:request,plan',
            'document_id' => 'nullable|integer|min:1', 'line_id' => 'nullable|integer|min:1',
            'split_id' => 'nullable|integer|min:1',
            'is_split' => 'nullable|boolean',
            'request_item_id' => 'nullable|integer|min:1',
        ];
    }

    private function previewConversionLine(array $line, \App\Services\Erp\PurchasePlanningConversionService $service): array
    {
        $prior = null;
        // 草稿更新会重建明细和拆分。旧 ID 必须提示重新载入，不能按物料猜测归属或静默改用最新换算。
        if (!empty($line['line_id'])) {
            abort_if(empty($line['document_id']), 422, '采购明细缺少所属单据，请重新载入');
            $prior = $line['document_type'] === 'request'
                ? PurchaseRequestItem::where('request_id', $line['document_id'])->find($line['line_id'])
                : PurchasePlanItem::where('plan_id', $line['document_id'])->find($line['line_id']);
            abort_if(!$prior || (int) $prior->item_id !== (int) $line['item_id'], 422, '采购明细已变化或不属于当前单据，请重新载入');
        }
        if (!empty($line['request_item_id'])) {
            if ($prior instanceof PurchasePlanItem) {
                abort_if((int) $prior->request_item_id !== (int) $line['request_item_id'], 422, '采购需求来源已变化，请重新载入');
            } elseif (!$prior && $line['document_type'] === 'plan') {
                $prior = PurchaseRequestItem::where('item_id', $line['item_id'])->find($line['request_item_id']);
                abort_unless($prior, 422, '采购需求来源已变化，请重新载入');
            }
        }
        if (!empty($line['split_id'])) {
            abort_unless($prior instanceof PurchasePlanItem, 422, '供应商拆分缺少所属计划明细，请重新载入');
            $prior = $prior->splits()->find($line['split_id']);
            abort_unless($prior, 422, '供应商拆分已变化或不属于当前计划明细，请重新载入');
        }
        $sourceRequired = null;
        if ($prior instanceof PurchasePlanItem && $prior->request_item_id && empty($line['split_id']) && empty($line['is_split'])) {
            $source = $prior->requestItem()->first();
            abort_unless($source, 422, '采购需求来源已变化，请重新载入');
            $sourceRequired = app(\App\Services\Erp\PurchasePlanSourceAllocationService::class)
                ->availableBase($source, $prior);
        }
        return isset($line['purchase_quantity'])
            ? $service->fromPurchaseQuantity($line, $prior?->purchase_conversion_snapshot, $sourceRequired)
            : $service->calculate($line, $prior?->purchase_conversion_snapshot);
    }

    private function validatePlan(Request $request): array
    {
        return $request->validate([
            'plan_no' => 'nullable|string|max:80',
            'management_scope' => 'sometimes|required|string|in:factory,office',
            'reservation_token' => 'nullable|uuid',
            'creation_session_id' => 'nullable|uuid',
            'attachment_draft_token' => 'nullable|string|max:120',
            'plan_date' => 'nullable|date',
            'remark' => 'nullable|string',
            'data_source' => ['nullable', Rule::in(self::DATA_SOURCES)],
            'items' => 'required|array|min:1',
            'items.*.request_id' => ['nullable', Rule::exists('erp_purchase_requests', 'id')->whereNull('deleted_at')],
            'items.*.request_item_id' => 'nullable|exists:erp_purchase_request_items,id',
            'items.*.item_id' => 'required|exists:erp_items,id',
            'items.*.spec_model' => 'nullable|string|max:255',
            'items.*.unit_id' => 'nullable|exists:erp_units,id',
            'items.*.id' => 'nullable|integer|distinct',
            'items.*.purchase_unit_id' => 'nullable|exists:erp_units,id',
            'items.*.expected_conversion_fingerprint' => 'nullable|string|size:64',
            'items.*.required_qty' => 'required_without:items.*.purchase_quantity|numeric|min:0.0001|decimal:0,4',
            'items.*.purchase_quantity' => 'nullable|numeric|gt:0|decimal:0,4',
            'items.*.purchase_unit_price' => 'nullable|numeric|min:0|decimal:0,8',
            'items.*.amount' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'items.*.warehouse_id' => 'nullable|exists:erp_warehouses,id',
            'items.*.expected_date' => 'nullable|date',
            'items.*.splits' => 'nullable|array',
            'items.*.splits.*.supplier_id' => 'required_with:items.*.splits|exists:erp_suppliers,id',
            'items.*.splits.*.id' => 'nullable|integer',
            'items.*.splits.*.purchase_unit_id' => 'nullable|exists:erp_units,id',
            'items.*.splits.*.expected_conversion_fingerprint' => 'nullable|string|size:64',
            'items.*.splits.*.purchase_quantity' => 'nullable|numeric|gt:0|decimal:0,4',
            'items.*.splits.*.purchase_unit_price' => 'nullable|numeric|min:0|decimal:0,8',
            'items.*.splits.*.purchase_qty' => 'required_without:items.*.splits.*.purchase_quantity|numeric|min:0|decimal:0,4',
            'items.*.splits.*.unit_price' => 'nullable|numeric|min:0|decimal:0,8',
            'items.*.splits.*.amount' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'items.*.splits.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.splits.*.delivery_days' => 'nullable|integer|min:0|max:999',
            'items.*.splits.*.moq_qty' => 'nullable|numeric|min:0',
            'items.*.splits.*.expected_date' => 'nullable|date',
            'items.*.splits.*.recommended_supplier_id_snapshot' => 'nullable|exists:erp_suppliers,id',
            'items.*.splits.*.recommended_price_snapshot' => 'nullable|numeric|min:0',
            'items.*.splits.*.recommendation_basis_snapshot' => 'nullable|string|max:60',
            'items.*.splits.*.recommendation_time' => 'nullable|date',
            'items.*.splits.*.supplier_override_reason' => 'nullable|string|max:60',
            'items.*.splits.*.supplier_override_remark' => 'nullable|string|max:1000',
            'items.*.splits.*.remark' => 'nullable|string',
            'items.*.remark' => 'nullable|string',
        ]);
    }

    private function currencyRules(): array
    {
        return ['nullable', 'string', 'max:10', Rule::exists('erp_finance_currencies', 'currency_code')->where('status', 'enabled')];
    }

    private function validateOrder(Request $request, bool $editing = false): array
    {
        return $request->validate([
            'expected_version' => $editing ? 'required|string|size:64' : 'exclude',
            'purchase_order_no' => 'nullable|string|max:80',
            'management_scope' => 'sometimes|required|string|in:factory,office',
            'reservation_token' => 'nullable|uuid',
            'creation_session_id' => 'nullable|uuid',
            'attachment_draft_token' => 'nullable|string|max:120',
            'supplier_id' => 'required|exists:erp_suppliers,id',
            'order_date' => 'nullable|date',
            'expected_arrival_date' => 'nullable|date',
            'currency' => $this->currencyRules(),
            'tax_mode' => 'nullable|string|max:30',
            'settlement_method' => 'nullable|string|max:80',
            'delivery_method' => 'nullable|string|max:80',
            'freight_amount' => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'remark' => 'nullable|string',
            'data_source' => ['nullable', Rule::in(self::DATA_SOURCES)],
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'required|exists:erp_items,id',
            'items.*.spec_model' => 'nullable|string|max:255',
            'items.*.purchase_unit_id' => 'nullable|exists:erp_units,id',
            'items.*.expected_conversion_fingerprint' => 'nullable|string|size:64',
            'items.*.id' => 'nullable|integer|distinct',
            'items.*.expected_conversion_factor' => 'nullable|numeric|gt:0',
            'items.*.order_qty' => 'required|numeric|min:0.0001|decimal:0,4',
            'items.*.unit_price' => 'nullable|numeric|min:0|decimal:0,8',
            'items.*.amount' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.expected_arrival_date' => 'nullable|date',
            'items.*.target_warehouse_id' => 'nullable|exists:erp_warehouses,id',
            'items.*.recommended_supplier_id_snapshot' => 'nullable|exists:erp_suppliers,id',
            'items.*.recommended_price_snapshot' => 'nullable|numeric|min:0',
            'items.*.recommendation_basis_snapshot' => 'nullable|string|max:60',
            'items.*.recommendation_time' => 'nullable|date',
            'items.*.supplier_override_reason' => 'nullable|string|max:60',
            'items.*.supplier_override_remark' => 'nullable|string|max:1000',
            'items.*.remark' => 'nullable|string',
        ]);
    }

    private function validateReceipt(Request $request): array
    {
        return $request->validate([
            'receipt_no' => 'nullable|string|max:80',
            'attachment_draft_token' => $request->isMethod('post') ? 'nullable|string|max:120' : 'prohibited',
            'management_scope' => 'sometimes|required|string|in:factory,office',
            'reservation_token' => 'nullable|uuid',
            'creation_session_id' => 'nullable|uuid',
            'order_id' => 'nullable|exists:erp_purchase_orders,id',
            'supplier_id' => 'required|exists:erp_suppliers,id',
            'receipt_date' => 'nullable|date',
            'currency' => $this->currencyRules(),
            'remark' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|integer|exists:erp_purchase_receipt_items,id',
            'items.*.order_item_id' => 'nullable|exists:erp_purchase_order_items,id',
            'items.*.item_id' => 'required|exists:erp_items,id',
            'items.*.purchase_unit_id' => 'nullable|exists:erp_units,id',
            'items.*.expected_conversion_fingerprint' => 'nullable|string|size:64',
            'items.*.warehouse_id' => 'nullable|exists:erp_warehouses,id',
            'items.*.location_id' => 'nullable|exists:erp_locations,id',
            'items.*.receipt_qty' => 'required|numeric|min:0.0001',
            'items.*.receipt_cost' => 'nullable|numeric|min:0|max:9999999999.9999|decimal:0,4',
            'items.*.actual_base_qty' => 'nullable|numeric|min:0',
            'items.*.difference_reason' => 'nullable|string|max:255',
            'items.*.qualified_qty' => 'nullable|numeric|min:0',
            'items.*.unqualified_qty' => 'nullable|numeric|min:0',
            'items.*.unit_price' => 'nullable|numeric|min:0|decimal:0,8',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.batch_no' => 'nullable|string|max:80',
            'items.*.stock_length_mm' => 'nullable|numeric|min:1|max:100000',
            'items.*.expected_arrival_date' => 'nullable|date',
            'items.*.serial_text' => 'nullable|string',
            'items.*.serial_entries' => 'nullable|array',
            'items.*.serial_entries.*.serial_no' => 'required_with:items.*.serial_entries|string|max:120',
            'items.*.serial_entries.*.source' => 'required_with:items.*.serial_entries|in:supplier,system_generated',
            'items.*.serial_number_source' => 'nullable|in:supplier,system_generated',
            'items.*.allocations' => 'nullable|array',
            'items.*.allocations.*.warehouse_id' => 'required_with:items.*.allocations|exists:erp_warehouses,id',
            'items.*.allocations.*.location_id' => 'required_with:items.*.allocations|exists:erp_locations,id',
            'items.*.allocations.*.base_qty' => 'required_with:items.*.allocations|numeric|min:0.00000001',
            'items.*.allocations.*.serial_nos' => 'nullable|array',
            'items.*.allocations.*.serial_nos.*' => 'string|max:120',
            'items.*.allocations.*.physical_entries' => 'nullable|array|max:500',
            'items.*.allocations.*.physical_entries.*.dimensions' => 'required_with:items.*.allocations.*.physical_entries|array',
            'items.*.allocations.*.physical_entries.*.dimensions.length_mm' => ['required_with:items.*.allocations.*.physical_entries', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/'],
            'items.*.allocations.*.physical_entries.*.dimensions.width_mm' => ['nullable', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/'],
            'items.*.allocations.*.physical_entries.*.dimensions.thickness_mm' => ['nullable', 'regex:/^\d{1,10}(?:\.\d{1,3})?$/'],
            'items.*.allocations.*.physical_entries.*.dimensions.nominal_thickness_mm' => ['nullable', 'regex:/^\d{1,10}(?:\.\d{1,3})?$/'],
            'items.*.remark' => 'nullable|string',
        ]);
    }

    private function visibleAttachment(Request $request, int $id): PurchaseAttachment
    {
        $attachment = PurchaseAttachment::where('status', 'active')->findOrFail($id);
        $this->erpAuthorize($request, match ($attachment->document_type) {
            'receipt' => 'purchase.receipt.view',
            'exchange' => 'purchase.exchange.view',
            default => 'purchase.order.view',
        });
        if (!$attachment->document_id) {
            $user = app(AuthContextService::class)->currentUser($request);
            abort_unless($user && ((int) $attachment->uploaded_by_legacy_id === (int) $user->legacy_id || app(AuthContextService::class)->isSuperAdmin($user)), 403, '无权访问该临时采购附件');
        }
        return $attachment;
    }

    private function attachmentPayload(PurchaseAttachment $attachment): array
    {
        return [
            ...$attachment->toArray(),
            'previewable' => $this->isInlinePreviewable($attachment),
            'preview_url' => '/api/v1/erp/purchase/attachments/'.$attachment->id.'/preview',
            'download_url' => '/api/v1/erp/purchase/attachments/'.$attachment->id.'/download',
        ];
    }

    private function isInlinePreviewable(PurchaseAttachment $attachment): bool
    {
        $extension = strtolower((string) pathinfo((string) $attachment->original_name, PATHINFO_EXTENSION));

        return in_array(strtolower((string) $attachment->mime_type), self::INLINE_PREVIEW_MIME_TYPES, true)
            || in_array($extension, ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'txt', 'csv', 'doc', 'docx', 'xls', 'xlsx'], true);
    }

    private function groupPlanItemsForOrders(PurchasePlan $plan): array
    {
        $splits = $plan->items->flatMap->splits
            ->filter(fn ($split) => $split->supplier_id && !$split->order_id && $split->split_status !== 'ordered');
        return $splits->groupBy('supplier_id')->map(function ($lines, $supplierId) {
                $supplier = $lines->first()->supplier;
                abort_if(!$supplier || $this->isBadSupplierName($supplier), 422, '供应商为空或名称异常，不能生成采购订单');
                $items = $lines->map(function ($split) {
                    $qty = (float) $split->purchase_qty - (float) $split->ordered_qty;
                    $price = $split->unit_price;
                    abort_if((float) $split->ordered_qty > 0, 422, '该拆分已部分生成，请核对原订单后处理');
                    $conversion = app(\App\Services\Erp\PurchasePlanningConversionService::class)->orderSnapshot($split);
                    return [
                        'plan_item_id' => $split->plan_item_id,
                        'plan_split_id' => $split->id,
                        'request_id' => $split->request_id,
                        'request_item_id' => $split->request_item_id,
                        'item_id' => $split->item_id,
                        'spec_model' => $split->planItem?->spec_model ?? $split->item?->spec ?? $split->item?->model ?? null,
                        'item_name' => $split->item->item_name ?? '',
                        'purchase_qty' => $qty,
                        'unit_price' => $price,
                        'tax_rate' => (float) $split->tax_rate,
                        'amount' => $conversion['amount'],
                        'conversion_snapshot' => $conversion,
                        'expected_arrival_date' => $split->expected_date,
                        'recommended_supplier_id_snapshot' => $split->recommended_supplier_id_snapshot,
                        'recommended_price_snapshot' => $split->recommended_price_snapshot,
                        'recommendation_basis_snapshot' => $split->recommendation_basis_snapshot,
                        'recommendation_time' => $split->recommendation_time,
                        'supplier_override_reason' => $split->supplier_override_reason,
                        'supplier_override_remark' => $split->supplier_override_remark,
                        'supplier_override_by' => $split->supplier_override_by,
                        'supplier_override_at' => $split->supplier_override_at,
                        'material_policy_id_snapshot' => $split->planItem?->material_policy_id_snapshot,
                        'material_policy_version_snapshot' => $split->planItem?->material_policy_version_snapshot,
                        'material_policy_snapshot' => $split->planItem?->material_policy_snapshot,
                    ];
                })->values()->all();
                return [
                    'supplier_id' => (int) $supplierId,
                    'supplier_name' => $supplier->supplier_name,
                    'line_count' => count($items),
                    'total_qty' => array_sum(array_column($items, 'purchase_qty')),
                    'total_amount' => Money::settle(array_reduce($items, fn (string $total, array $line) => Money::add($total, (string) $line['amount']), '0')),
                    'items' => $items,
                ];
            })->values()->all();
    }

    private function materialPolicySnapshot(
        Item $item,
        ?array $snapshot,
        ?int $policyId,
        ?int $versionNo,
    ): array
    {
        return app(\App\Services\Erp\PurchaseDocumentApplicationService::class)->materialPolicySnapshot($item, $snapshot, $policyId, $versionNo);
    }

    private function isBadSupplierName(Supplier $supplier): bool
    {
        return app(\App\Services\Erp\PurchaseDocumentApplicationService::class)->isBadSupplierName($supplier);
    }

    private function assertOrderCanReceive(PurchaseOrder $order): void
    {
        abort_if($order->audit_status !== 'approved', 422, '未审核采购订单不能生成到货单');
        abort_if(in_array($order->purchase_status, ['closed', 'cancelled'], true), 422, '已关闭或已取消订单不能生成到货单');
        abort_if($order->receipt_status === 'received', 422, '已全部到货订单不能再次生成到货单');
    }

    private function assertSupplierValid(int $supplierId): void
    {
        app(\App\Services\Erp\PurchaseDocumentApplicationService::class)->assertSupplierValid($supplierId);
    }

    private function refreshOrderReceiptStatus(int $orderId): void
    {
        $items = PurchaseOrderItem::where('order_id', $orderId)->get();
        $total = (float) $items->sum('order_qty');
        $received = (float) $items->sum('received_qty');
        $receiptStatus = $received <= 0 ? 'not_received' : ($received >= $total ? 'received' : 'partial');
        $purchaseStatus = $receiptStatus === 'received' ? 'received' : 'partially_received';
        PurchaseOrder::whereKey($orderId)->update(['receipt_status' => $receiptStatus, 'purchase_status' => $purchaseStatus]);
    }

    private function keyword(Builder $query, Request $request, array $columns, array $relations = []): void
    {
        $keyword = trim((string) $request->input('keyword'));
        if ($keyword === '') return;
        $query->where(function (Builder $q) use ($keyword, $columns, $relations) {
            foreach ($columns as $column) $q->orWhere($column, 'like', "%{$keyword}%");
            foreach ($relations as $relation => $fields) {
                $q->orWhereHas($relation, fn (Builder $r) => $r->where(function (Builder $matches) use ($fields, $keyword) {
                    foreach ($fields as $field) $matches->orWhere($field, 'like', "%{$keyword}%");
                }));
            }
        });
    }

    private function perPage(Request $request): int
    {
        return min(100, max(5, (int) $request->input('per_page', 10)));
    }

    private function filterManagementScope(Builder $query, Request $request): void
    {
        $scopes = app(PurchaseManagementScopeService::class);
        $scopes->applyFilter($query, $scopes->requestScope($request));
    }

    /** 带预占令牌新建时以预占号为准，不再另取新号（另取会与预占号不一致导致创建失败并跳号）。 */
    private function reservedDocumentNo(array $payload, string $documentType, ?int $operatorId): string
    {
        return app(\App\Services\Erp\PurchaseDocumentApplicationService::class)->reservedDocumentNo($payload, $documentType, $operatorId);
    }

    private function nextNo(string $prefix): string
    {
        return app(\App\Services\Erp\PurchaseDocumentApplicationService::class)->nextNo($prefix);
    }

    private function log(string $targetType, int $targetId, string $action, string $content): void
    {
        app(\App\Services\Erp\PurchaseDocumentApplicationService::class)->log($targetType, $targetId, $action, $content);
    }

    private function operatorName(Request $request): ?string
    {
        $operator = app(AuthContextService::class)->currentUser($request);

        return $operator?->nickname ?: $operator?->username;
    }

    private function assertNoPendingApprovalTask(int $orderId): void
    {
        $pending = DB::table('erp_approval_tasks')
            ->where('business_id', $orderId)
            ->where('task_status', 'PENDING')
            ->where('metadata->business_object_code', 'PURCHASE_ORDER')
            ->exists();
        abort_if($pending, 422, '该采购订单已进入审核中心，请在审核工作台处理，不能从采购订单页面绕过流程直接审核。');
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
