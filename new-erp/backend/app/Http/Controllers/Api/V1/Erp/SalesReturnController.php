<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesReturn;
use App\Models\Erp\SalesReturnItem;
use App\Models\Erp\SalesReturnReceipt;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\ErpUserProjectionService;
use App\Services\Erp\SalesReturnApplicationService;
use App\Services\Erp\SalesReturnSettlementService;
use App\Services\Erp\SalesReturnIdentityService;
use App\Services\Erp\SalesOrderVisibilityService;
use App\Services\Erp\SalesAmountVisibilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class SalesReturnController extends Controller
{
    public function index(Request $request)
    {
        $user = $this->authorizePermission($request, 'sales_return.view');
        $query = $this->returnsWithActionFacts($user)
            ->with(['order', 'customer', 'items.item', 'items.baseUnit',
                $this->canViewAmounts($request) ? 'terms' : 'terms:id,sales_return_id,return_type'])
            ->latest('updated_at');
        $this->applyOrderVisibility($query, $request, true);

        if ($request->filled('keyword')) {
            $keyword = trim((string) $request->input('keyword'));
            $query->where(function ($builder) use ($keyword): void {
                $builder->where('return_no', 'like', "%{$keyword}%")
                    ->orWhereHas('order', fn ($order) => $order
                        ->where('sales_order_no', 'like', "%{$keyword}%")
                        ->orWhere('origin_order_no', 'like', "%{$keyword}%"));
            });
        }
        if ($request->anyFilled(['order_no', 'customer_keyword', 'order_date_from', 'order_date_to', 'shipment_status'])) {
            $query->whereHas('order', fn (Builder $order) => $this->applyOrderFilters($order, $request));
        }
        if ($request->filled('return_type')) $query->whereHas('terms', fn ($terms) => $terms->where('return_type', $request->input('return_type')));
        if ($request->filled('return_status')) $query->where('return_status', $request->input('return_status'));
        if ($request->filled('customer_id')) $query->where('customer_id', $request->integer('customer_id'));
        if ($request->filled('sales_user_legacy_id')) {
            $salesUserId = $request->integer('sales_user_legacy_id');
            $query->whereHas('order', fn ($order) => $order->where('sales_user_legacy_id', $salesUserId));
        }
        if ($request->filled('date_from')) $query->whereDate('return_date', '>=', $request->input('date_from'));
        if ($request->filled('date_to')) $query->whereDate('return_date', '<=', $request->input('date_to'));

        $page = $query->paginate($this->perPage($request));
        $this->prepareReturns($page->getCollection(), $user);
        return $this->costSafeJson($request, $page);
    }

    public function sources(Request $request)
    {
        $this->authorizePermission($request, 'sales_return.view');
        $request->validate([
            'order_no' => 'nullable|string',
            'customer_keyword' => 'nullable|string',
            'order_date_from' => 'nullable|date_format:Y-m-d',
            'order_date_to' => 'nullable|date_format:Y-m-d',
            'shipment_status' => 'nullable|in:shipped,partially_shipped,not_shipped,not_required',
        ]);
        $query = SalesOrder::query()
            ->with(['lines' => fn ($lines) => $lines
                ->where('shipped_qty', '>', 0)
                ->with(['item.unit', 'sku', 'product'])])
            ->whereHas('lines', fn ($lines) => $lines->where('shipped_qty', '>', 0))
            ->latest('updated_at');
        $this->applySalesOrderVisibility($query, $request);
        $this->applyOrderFilters($query, $request);

        if ($request->filled('keyword')) {
            $keyword = trim((string) $request->input('keyword'));
            $query->where(function ($builder) use ($keyword): void {
                $builder->where('sales_order_no', 'like', "%{$keyword}%")
                    ->orWhere('origin_order_no', 'like', "%{$keyword}%")
                    ->orWhere('customer_name', 'like', "%{$keyword}%")
                    ->orWhere('customer_phone', 'like', "%{$keyword}%");
            });
        }

        $paginator = $query->paginate($this->perPage($request));
        $lineIds = $paginator->getCollection()->flatMap(fn ($order) => $order->lines->pluck('id'))->all();
        $reservedByLine = SalesReturnItem::reservationsForLines($lineIds)->groupBy('sales_order_line_id')
            ->map(fn ($rows) => $rows->sum('reserved_sales_qty'));
        $paginator->setCollection($paginator->getCollection()->map(function (SalesOrder $order) use ($reservedByLine): array {
            return [
                'id' => $order->id,
                'sales_order_no' => $order->sales_order_no,
                'origin_order_no' => $order->origin_order_no,
                'order_date' => $order->order_date?->toDateString(),
                'order_amount' => (float) $order->total_amount,
                'shipped_amount' => (float) $order->lines->sum(fn ($line) => (float) $line->shipped_qty * (float) $line->unit_price),
                'returned_amount' => (float) $order->lines->sum(fn ($line) => $reservedByLine->get($line->id, 0) * (float) $line->unit_price),
                'customer_id' => $order->customer_id,
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone,
                'shipment_status' => $order->shipment_status,
                'lines' => $order->lines->map(function ($line) use ($reservedByLine): array {
                    $reserved = (float) $reservedByLine->get($line->id, 0);

                    return [
                        'sales_order_line_id' => $line->id,
                        'product_name' => $line->product_name,
                        'sku_name' => $line->sku_name,
                        'item_id' => $line->item_id,
                        'item_code' => $line->item?->item_code,
                        'item_name' => $line->item_name ?: $line->item?->item_name,
                        'base_unit_id' => $line->item_base_unit_id ?: $line->item?->unit_id,
                        'base_unit_name' => $line->item?->unit?->unit_name,
                        'shipped_qty' => (float) $line->shipped_qty,
                        'reserved_return_qty' => $reserved,
                        'available_return_qty' => max(0, (float) $line->shipped_qty - $reserved),
                        'fulfillment_factor_snapshot' => (float) ($line->fulfillment_factor_snapshot ?: 1),
                        // 退货单价默认值：原订单行含税净单价（销售单位）。
                        'refund_unit_price' => (float) SalesReturnSettlementService::lineUnitPrice($line),
                    ];
                })->values(),
            ];
        }));

        return $this->costSafeJson($request, $paginator);
    }

    public function show(Request $request, int $id)
    {
        $user = $this->authorizePermission($request, 'sales_return.view');
        $query = $this->returnsWithActionFacts($user)->with([
            'order',
            'customer',
            'items.orderLine',
            'items.fulfillment',
            'items.item',
            'items.baseUnit',
            'items.costAllocations.shipment',
            'items.costAllocations.outboundTransactionItem.transaction',
            'receipts.items.item',
            'receipts.items.warehouse',
            'receipts.items.location',
            'terms',
            'items.credit',
            'dispositions',
            'logs',
        ])->whereKey($id);
        $this->applyOrderVisibility($query, $request, true);
        $return = $query->firstOrFail();
        $this->prepareReturns([$return], $user);
        $data = $return->toArray();
        // 售后关联：处置弹窗按售后处理里的计划处置预填，页头显示来源售后单号。
        if ($return->aftersales_case_id) {
            $data['aftersales'] = [
                'case_id' => (int) $return->aftersales_case_id,
                'case_no' => \App\Models\Erp\AftersalesCase::query()->whereKey($return->aftersales_case_id)->value('case_no'),
                'action_id' => (int) $return->aftersales_action_id,
                'planned_disposition' => \App\Models\Erp\AftersalesAction::query()->whereKey($return->aftersales_action_id)->value('planned_disposition'),
            ];
        }
        // 前端据此决定收货/处置时是否必须逐件选择序列号。
        $identities = app(SalesReturnIdentityService::class);
        foreach ($return->items as $index => $item) $data['items'][$index]['serial_required'] = $identities->requiresIdentities($item);
        // 金额口径只给有销售金额/财务权限的人；仓库收货人员只看数量与处置。
        if ($this->canViewAmounts($request)) {
            $data['settlement'] = app(SalesReturnSettlementService::class)->summary($return);
        } else {
            unset($data['terms']['credit_amount']);
            foreach ($data['items'] as &$item) unset($item['credit']);
            unset($item);
        }
        return $this->costSafeJson($request, $data);
    }

    public function orderReturns(Request $request, int $orderId)
    {
        $user = $this->authorizePermission($request, 'sales_return.view');
        $orderQuery = SalesOrder::query()->whereKey($orderId);
        $this->applySalesOrderVisibility($orderQuery, $request, true);
        $order = $orderQuery->first();
        abort_unless($order, 403, '无权查看该订单的退货记录。');

        $page = $this->returnsWithActionFacts($user)
            ->with(['items.item', 'receipts'])
            ->where('sales_order_id', $orderId)
            ->latest('updated_at')
            ->paginate($this->perPage($request));
        // 复用已校验范围的原单，只补姓名和关联标识，不向退货记录扩展订单金额等字段。
        $order->setVisible(['id', 'sales_user_name']);
        foreach ($page->getCollection() as $return) $return->setRelation('order', $order);
        $this->prepareReturns($page->getCollection(), $user);
        return $this->costSafeJson($request, $page);
    }

    public function store(Request $request, SalesReturnApplicationService $service)
    {
        $this->authorizePermission($request, 'sales_return.create');
        $payload = $request->validate([
            'reservation_token' => 'nullable|uuid',
            'creation_session_id' => 'nullable|uuid',
            'sales_order_id' => 'required|exists:erp_sales_orders,id',
            'return_date' => 'nullable|date',
            'return_reason' => 'required|string|max:160',
            'return_type' => 'nullable|in:refund,exchange',
            'remark' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.sales_order_line_id' => 'required|exists:erp_sales_order_lines,id',
            'items.*.fulfillment_id' => 'nullable|exists:erp_sales_order_fulfillments,id',
            'items.*.requested_sales_qty' => 'required|numeric|min:0.00000001',
            'items.*.refund_unit_price' => 'nullable|numeric|min:0',
            'items.*.remark' => 'nullable|string',
        ]);
        $orderQuery = SalesOrder::query()->whereKey($payload['sales_order_id']);
        $this->applySalesOrderVisibility($orderQuery, $request);
        abort_unless($orderQuery->exists(), 403, '无权为该销售订单创建退货单。');
        [$operatorId, $operatorName] = $this->operator($request);

        return $this->costSafeJson($request, [
            'message' => '销售退货单已保存',
            'data' => $service->create($payload, $operatorId, $operatorName),
        ], 201);
    }

    public function confirm(Request $request, int $id, SalesReturnApplicationService $service)
    {
        $this->authorizePermission($request, 'sales_return.confirm');
        $this->assertReturnVisible($request, $id);
        return $this->costSafeJson($request, [
            'message' => '销售退货单已确认，等待客户寄回',
            'data' => $service->confirm($id, ...$this->operator($request)),
        ]);
    }

    public function receive(Request $request, int $id, SalesReturnApplicationService $service)
    {
        $this->authorizePermission($request, 'sales_return.receive');
        $this->assertReturnVisible($request, $id);
        $payload = $request->validate([
            'reservation_token' => 'nullable|uuid',
            'creation_session_id' => 'nullable|uuid',
            'receipt_date' => 'nullable|date',
            'remark' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.sales_return_item_id' => 'required|integer|exists:erp_sales_return_items,id',
            'items.*.received_base_qty' => 'required|numeric|min:0.00000001',
            'items.*.restock_base_qty' => 'nullable|numeric|min:0',
            'items.*.pending_base_qty' => 'nullable|numeric|min:0',
            'items.*.scrap_base_qty' => 'nullable|numeric|min:0',
            'items.*.rejected_base_qty' => 'nullable|numeric|min:0',
            'items.*.warehouse_id' => 'nullable|integer|min:1',
            'items.*.location_id' => 'nullable|integer|min:1',
            'items.*.batch_no' => 'nullable|string|max:80',
            'items.*.inspection_remark' => 'nullable|string',
            'items.*.serial_dispositions' => 'nullable|array:restock,pending,scrap,rejected',
            'items.*.serial_dispositions.*' => 'array|max:1000',
            'items.*.serial_dispositions.*.*' => 'integer|min:1|distinct',
        ]);
        $payload['sales_return_id'] = $id;

        return $this->costSafeJson($request, [
            'message' => '销售退货到货已确认',
            'data' => $service->receive($payload, ...$this->operator($request)),
        ], 201);
    }

    public function postReceipt(Request $request, int $id, int $receiptId, SalesReturnApplicationService $service)
    {
        $this->authorizePermission($request, 'sales_return.post');
        $this->assertReturnVisible($request, $id);
        $receipt = SalesReturnReceipt::query()->where('sales_return_id', $id)->findOrFail($receiptId);
        return $this->costSafeJson($request, [
            'message' => '销售退货重新入库完成',
            'data' => $service->postReceipt($receipt->id, ...$this->operator($request)),
        ]);
    }

    /** 收货候选序列：只列该退货行原发货、当前仍在客户手里的序列。 */
    public function serialCandidates(Request $request, int $id, SalesReturnIdentityService $identities)
    {
        $this->authorizePermission($request, 'sales_return.receive');
        $this->assertReturnVisible($request, $id);
        $filters = $request->validate(['return_item_id' => 'required|integer|min:1', 'keyword' => 'nullable|string|max:120',
            'batch_no' => 'nullable|string|max:80', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
        return $this->costSafeJson($request, $identities->candidates($id, (int) $filters['return_item_id'], $filters));
    }

    /** 到货单逐件追溯：序列号、处理去向、原发货单与入库状态（不含成本）。 */
    public function receiptSerials(Request $request, int $id, int $receiptId, SalesReturnIdentityService $identities)
    {
        $this->authorizePermission($request, 'sales_return.view');
        $this->assertReturnVisible($request, $id, true);
        SalesReturnReceipt::query()->where('sales_return_id', $id)->findOrFail($receiptId);
        $filters = $request->validate(['line_id' => 'nullable|integer|min:1', 'disposition' => 'nullable|in:restock,defective,pending,scrap,rejected',
            'ids' => 'sometimes|required|array|min:1|max:1000', 'ids.*' => 'required|integer|min:1|distinct',
            'keyword' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:'.($request->has('ids') ? 1000 : 100)]);
        return $this->costSafeJson($request, $identities->receiptIdentities($receiptId, $filters));
    }

    public function dispose(Request $request, int $id, SalesReturnApplicationService $service)
    {
        $this->authorizePermission($request, 'sales_return.receive');
        $this->assertReturnVisible($request, $id);
        $payload = $request->validate([
            'receipt_item_id' => 'required|integer|exists:erp_sales_return_receipt_items,id',
            'disposition' => 'required|in:restock,defective,scrap,rejected',
            'base_qty' => 'required|numeric|min:0.00000001',
            'warehouse_id' => 'nullable|integer|min:1',
            'location_id' => 'nullable|integer|min:1',
            'batch_no' => 'nullable|string|max:80',
            'serial_ids' => 'nullable|array|max:1000',
            'serial_ids.*' => 'integer|min:1|distinct',
            'remark' => 'nullable|string|max:500',
        ]);
        return $this->costSafeJson($request, [
            'message' => '待处理数量已处置',
            'data' => $service->disposePending($id, $payload, ...$this->operator($request)),
        ]);
    }

    public function cancel(Request $request, int $id, SalesReturnApplicationService $service)
    {
        $this->authorizePermission($request, 'sales_return.cancel');
        $this->assertReturnVisible($request, $id);
        return $this->costSafeJson($request, [
            'message' => '销售退货单已取消',
            'data' => $service->cancel($id, ...$this->operator($request)),
        ]);
    }

    public function close(Request $request, int $id, SalesReturnApplicationService $service)
    {
        $this->authorizePermission($request, 'sales_return.close');
        $this->assertReturnVisible($request, $id);
        return $this->costSafeJson($request, [
            'message' => '销售退货单已关闭',
            'data' => $service->close($id, ...$this->operator($request)),
        ]);
    }

    public function destroy(Request $request, int $id, SalesReturnApplicationService $service)
    {
        $this->authorizePermission($request, 'sales_return.delete');
        $visible = SalesReturn::query()->whereKey($id);
        $this->applyOrderVisibility($visible, $request);
        abort_unless($visible->exists(), 403, '无权删除该销售退货草稿。');
        $service->deleteDraft($id);
        return $this->costSafeJson($request, ['message' => '销售退货草稿已删除。']);
    }

    /** 库存成本与客户交易金额分别授权，读取和操作结果使用同一投影。 */
    private function costSafeJson(Request $request, mixed $payload, int $status = 200): \Illuminate\Http\JsonResponse
    {
        $inventoryAmounts = app(\App\Services\Erp\InventoryAmountVisibilityService::class);
        $payload = $inventoryAmounts->forResponse($payload, $request);
        if (! $this->canViewAmounts($request)) {
            $payload = app(SalesAmountVisibilityService::class)->redact($payload, $inventoryAmounts->canView($request));
        }
        return response()->json($payload, $status);
    }

    /** 共享仅扩展查询范围。用关联 EXISTS 同批计算每张单的写范围和待过账事实，不逐行查权。 */
    private function returnsWithActionFacts(object $user): Builder
    {
        return SalesReturn::query()->withExists([
            'order as writable_order' => fn (Builder $orders) => app(SalesOrderVisibilityService::class)->apply($orders, $user, false),
            'receipts as pending_post' => fn (Builder $receipts) => $receipts->where('stock_post_status', 'pending'),
            'receipts as postable' => fn (Builder $receipts) => $receipts->where('stock_post_status', 'pending')
                ->where('receipt_status', 'confirmed')->whereHas('items', fn (Builder $items) => $items
                    ->whereRaw("CASE WHEN stock_quality = 'defective' THEN defective_base_qty ELSE restock_base_qty END > 0")),
        ]);
    }

    private function prepareReturns(iterable $returns, object $user): void
    {
        $salesUsers = app(ErpUserProjectionService::class)->many(collect($returns)->pluck('order.sales_user_legacy_id')->all());
        $auth = app(AuthContextService::class);
        $super = $auth->isSuperAdmin($user);
        $permissions = $super ? [] : $auth->permissionCodes($user);
        $can = fn (string $action) => $super || in_array('sales_return.'.$action, $permissions, true);
        foreach ($returns as $return) {
            $order = $return->order;
            $return->sales_user_name = $salesUsers[(int) $order?->sales_user_legacy_id]['display_name']
                ?? ($order?->sales_user_name_snapshot ?: $order?->salesperson_name);
            if ($order) $order->sales_user_name = $return->sales_user_name;
            $writable = (bool) $return->writable_order;
            $status = $return->return_status;
            $pending = $return->items->contains(fn (SalesReturnItem $item) => (float) $item->pending_base_qty > 0);
            $return->can_confirm = $writable && $can('confirm') && $status === 'draft';
            $return->can_receive = $writable && $can('receive') && in_array($status, ['pending_receipt', 'partial_received'], true)
                && $return->items->contains(fn (SalesReturnItem $item) => (float) $item->requested_base_qty > (float) $item->received_base_qty);
            $return->can_dispose = $writable && $can('receive') && in_array($status, ['partial_received', 'received'], true) && $pending;
            $return->can_post = $writable && $can('post') && $return->postable;
            $return->can_cancel = $writable && $can('cancel') && in_array($status, ['draft', 'pending_receipt'], true)
                && $return->items->sum('received_base_qty') <= 0;
            $return->can_close = $writable && $can('close') && in_array($status, ['pending_receipt', 'partial_received', 'received'], true)
                && !$pending && !$return->pending_post;
            $return->makeHidden(['writable_order', 'pending_post', 'postable']);
        }
    }

    private function assertReturnVisible(Request $request, int $id, bool $includeShared = false): void
    {
        $query = SalesReturn::query()->whereKey($id);
        $this->applyOrderVisibility($query, $request, $includeShared);
        abort_unless($query->exists(), 403, '当前退货单不在可操作的数据范围内。');
    }

    private function canViewAmounts(Request $request): bool
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        return $user && ($auth->isSuperAdmin($user) || array_intersect(['sales_order.amount.view', 'finance.view'], $auth->permissionCodes($user)) !== []);
    }

    private function operator(Request $request): array
    {
        $user = app(AuthContextService::class)->currentUser($request);
        return [$user?->legacy_id, $user?->nickname ?: $user?->username];
    }

    private function authorizePermission(Request $request, string $permission): object
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        abort_unless($user, 401, '未登录或登录已过期。');
        abort_unless(
            $auth->isSuperAdmin($user) || in_array($permission, $auth->permissionCodes($user), true),
            403,
            '无按钮权限：'.$permission
        );

        return $user;
    }

    /** 来源弹窗和退货列表使用同一套原单筛选。各 OR 分支单独分组，不能绕过订单可见范围。 */
    private function applyOrderFilters(Builder $query, Request $request): void
    {
        if ($request->filled('order_no')) {
            $number = trim((string) $request->input('order_no'));
            $query->where(fn (Builder $order) => $order->where('sales_order_no', 'like', "%{$number}%")
                ->orWhere('origin_order_no', 'like', "%{$number}%"));
        }
        if ($request->filled('customer_keyword')) {
            $customer = trim((string) $request->input('customer_keyword'));
            $query->where(fn (Builder $order) => $order->where('customer_name', 'like', "%{$customer}%")
                ->orWhere('customer_phone', 'like', "%{$customer}%"));
        }
        if ($request->filled('order_date_from')) $query->whereDate('order_date', '>=', $request->input('order_date_from'));
        if ($request->filled('order_date_to')) $query->whereDate('order_date', '<=', $request->input('order_date_to'));
        if ($request->filled('shipment_status')) $query->where('shipment_status', $request->input('shipment_status'));
    }

    private function applyOrderVisibility(Builder $query, Request $request, bool $includeShared = false): void
    {
        $query->whereHas('order', function (Builder $orders) use ($request, $includeShared): void {
            $this->applySalesOrderVisibility($orders, $request, $includeShared);
        });
    }

    private function applySalesOrderVisibility(Builder $query, Request $request, bool $includeShared = false): void
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        abort_unless($user, 401, '未登录或登录已过期。');
        app(SalesOrderVisibilityService::class)->apply($query, $user, $includeShared);
    }

    private function perPage(Request $request): int
    {
        return min(100, max(10, (int) $request->input('per_page', 10)));
    }
}
