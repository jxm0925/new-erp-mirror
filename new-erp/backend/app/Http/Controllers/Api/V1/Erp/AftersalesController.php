<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\AftersalesAction;
use App\Models\Erp\AftersalesAttachment;
use App\Models\Erp\AftersalesCase;
use App\Models\Erp\AftersalesClaim;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\Supplier;
use App\Services\Erp\AftersalesActionApplicationService;
use App\Services\Erp\AftersalesAttachmentService;
use App\Services\Erp\AftersalesCaseApplicationService;
use App\Services\Erp\AftersalesClaimApplicationService;
use App\Services\Erp\AftersalesReshipApplicationService;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\InventoryAvailabilityService;
use App\Services\Erp\MasterDataAccessService;
use App\Services\Erp\SystemSettingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AftersalesController extends Controller
{
    public function __construct(
        private readonly AftersalesCaseApplicationService $cases,
        private readonly AftersalesActionApplicationService $actions,
        private readonly AftersalesClaimApplicationService $claims,
        private readonly SystemSettingService $settings,
    ) {}

    public function index(Request $request)
    {
        $user = $this->authorizePermission($request, 'aftersales.view');
        $query = $this->visibleCases($request)->with(['order:id,sales_order_no,customer_name,customer_phone', 'items',
            'actions.salesReturn:id,return_no,return_status', 'reships:id,case_id,status,inventory_transaction_id,package_method']);
        if ($request->filled('keyword')) {
            $keyword = trim((string) $request->input('keyword'));
            $query->where(fn ($q) => $q->where('case_no', 'like', "%{$keyword}%")
                ->orWhereHas('order', fn ($o) => $o->where('sales_order_no', 'like', "%{$keyword}%")->orWhere('origin_order_no', 'like', "%{$keyword}%")));
        }
        if ($request->filled('customer_keyword')) {
            $kw = trim((string) $request->input('customer_keyword'));
            $query->whereHas('order', fn ($o) => $o->where(fn ($b) => $b->where('customer_name', 'like', "%{$kw}%")->orWhere('customer_phone', 'like', "%{$kw}%")));
        }
        if ($request->filled('serial_no')) {
            $serial = trim((string) $request->input('serial_no'));
            $query->whereHas('items', fn ($i) => $i->where('serial_no', 'like', "%{$serial}%"));
        }
        // 筛选与展示共用全量映射，停用不影响历史查询。多个处理条件应匹配同一条动作。
        $labels = $this->optionLabels();
        $filters = ['action_type' => ['nullable', 'string', Rule::in(AftersalesAction::TYPES)]];
        foreach ($labels as $field => $map) {
            $filters[$field] = ['nullable', 'string', Rule::in(array_keys($map))];
        }
        $criteria = array_filter($request->validate($filters), static fn ($value) => $value !== null && $value !== '');
        $query->where(array_intersect_key($criteria, array_flip(['issue_type', 'warranty_status', 'responsibility'])));
        $actions = array_intersect_key($criteria, array_flip(['action_type', 'return_method', 'freight_payer', 'compensation_method']));
        if ($actions) $query->whereHas('actions', fn ($a) => $a->where($actions)->where('status', '!=', 'cancelled'));
        if (isset($criteria['package_method'])) {
            $query->whereHas('reships', fn ($r) => $r->where('package_method', $criteria['package_method']));
        }
        if ($request->filled('owner')) $query->where(fn ($q) => $q->where('owner_name', 'like', '%'.trim((string) $request->input('owner')).'%')->orWhere('owner_legacy_id', (int) $request->input('owner')));
        if ($request->filled('date_from')) $query->whereDate('created_at', '>=', $request->input('date_from'));
        if ($request->filled('date_to')) $query->whereDate('created_at', '<=', $request->input('date_to'));
        // 页签共享当前用户的可见范围和检索条件，避免选中一个状态后其他页签被清零。
        $counts = (clone $query)->groupBy('status')->pluck(DB::raw('COUNT(*)'), 'status');
        if ($request->filled('status') && $request->input('status') !== 'all') $query->where('status', $request->input('status'));

        $paginator = $query->latest('updated_at')->paginate($this->perPage($request));
        $data = $this->presentCases($request, $user, $paginator->getCollection(), labels: $labels);
        return response()->json([
            'data' => $data,
            'meta' => ['total' => $paginator->total(), 'current_page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(),
                'last_page' => $paginator->lastPage(), 'status_counts' => $counts->all() + ['all' => $counts->sum()]],
        ]);
    }

    public function orderCases(Request $request, int $orderId)
    {
        $user = $this->authorizePermission($request, 'aftersales.view');
        $orderQuery = SalesOrder::query()->whereKey($orderId);
        $this->applySalesOrderVisibility($orderQuery, $request, true);
        abort_unless($orderQuery->exists(), 403, '无权查看该订单的售后记录。');
        $cases = AftersalesCase::query()->with(['order:id,sales_order_no,customer_name,customer_phone', 'items',
            'actions.salesReturn:id,return_no,return_status', 'reships:id,case_id,status,inventory_transaction_id,package_method'])
            ->where('sales_order_id', $orderId)->latest('id')->get();
        return response()->json(['data' => $this->presentCases($request, $user, $cases)]);
    }

    public function show(Request $request, int $id)
    {
        $user = $this->authorizePermission($request, 'aftersales.view');
        $case = $this->visibleCases($request)->with([
            'order:id,sales_order_no,origin_order_no,customer_name,customer_phone',
            'items.orderLine:id,product_name,sku_name,item_name', 'actions.items.caseItem', 'actions.salesReturn:id,return_no,return_status,return_date', 'actions.salesReturn.items:id,sales_return_id,requested_base_qty,received_base_qty',
            'actions.reships.items', 'reships.items', 'claims', 'logs',
            'attachments' => fn ($q) => $q->whereNull('claim_id')->whereNull('draft_token')
                ->where(fn ($a) => $a->whereNull('attachment_scope')->orWhere('attachment_scope', 'case')),
        ])->findOrFail($id);
        // 历史凭证可能只存 claim_id。按已校验售后单的索赔 ID 归集，未归并草稿不进入正式详情。
        $proofs = AftersalesAttachment::query()->where('status', 'active')->whereIn('claim_id', $case->claims->modelKeys())
            ->where(fn ($a) => $a->whereNull('case_id')->orWhere('case_id', $id))->orderBy('id')->get()->groupBy('claim_id');
        foreach ($case->claims as $claim) {
            $claim->setRelation('attachments', $proofs->get($claim->id, collect()));
        }
        $data = $this->presentCases($request, $user, collect([$case]), true)[0];
        // 旧待出库单可能把客户名当成收件人。仅向有办理权限的用户提供原单默认值，不回写已登记单据。
        if ($data['can_handle'] && $case->reships->contains('status', 'pending')) {
            $data['reship_receiver'] = $this->cases->orderReceiver($case->order()->firstOrFail());
        }
        return response()->json(['data' => $data]);
    }

    public function orderSources(Request $request)
    {
        $this->authorizePermission($request, 'aftersales.create');
        // 与保存同用非共享范围，排除只读历史单和没有实际售后商品的订单。
        $query = SalesOrder::query()->where('order_status', '!=', 'cancelled')
            ->where(fn ($q) => $q->whereNull('order_source')->orWhere('order_source', '!=', 'legacy')
                ->orWhereNull('legacy_order_id')->orWhere('legacy_order_id', '<=', 0))
            ->whereHas('lines', fn ($q) => $q->where('shipped_qty', '>', 0)->where('item_id', '>', 0)
                ->where(fn ($line) => $line->whereNull('line_type')->orWhereNotIn('line_type', AftersalesCaseApplicationService::SKIP_LINE_TYPES)));
        $this->applySalesOrderVisibility($query, $request);
        return $this->selectorPage($request, $query->latest('updated_at')->latest('id'),
            ['id', 'sales_order_no', 'customer_name'], ['sales_order_no', 'origin_order_no', 'customer_name']);
    }

    public function claimSuppliers(Request $request, MasterDataAccessService $access)
    {
        $access->authorizeRead($request, 'aftersales-claim-suppliers');
        return $this->selectorPage($request, Supplier::query()->where('status', 'enabled')->orderBy('supplier_code')->orderBy('id'),
            ['id', 'supplier_code', 'supplier_name'], ['supplier_code', 'supplier_name']);
    }

    private function selectorPage(Request $request, Builder $query, array $columns, array $searchable)
    {
        $params = $request->validate([
            'keyword' => 'nullable|string|max:160', 'page' => 'nullable|integer|min:1',
            'ids' => 'nullable|array|max:1000', 'ids.*' => 'required|integer|min:1|distinct',
        ]);
        if (isset($params['ids'])) $query->whereKey($params['ids']);
        $keyword = trim((string) ($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($searchable, $keyword) {
                foreach ($searchable as $field) $q->orWhere($field, 'like', "%{$keyword}%");
            });
        }
        // 仅回传选择器白名单列，避免序列化模型追加属性或财务字段。
        $limit = isset($params['ids']) ? max(1, count($params['ids'])) : $this->perPage($request);
        $page = $query->toBase()->paginate($limit, $columns);
        return response()->json(['data' => $page->items(), 'meta' => [
            'total' => $page->total(), 'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'last_page' => $page->lastPage(),
        ]]);
    }

    /** 可售后商品行：原发/补发数量、退货/活跃/已完成占用，以及仍在客户处的序列号候选。 */
    public function eligible(Request $request, int $orderId)
    {
        $user = $this->authorizePermission($request, ['aftersales.view', 'aftersales.create']);
        $params = $request->validate(['exclude_case_id' => 'nullable|integer|min:1']);
        $excludeCaseId = null;
        if (isset($params['exclude_case_id'])) {
            // 编辑候选只允许扣除这张订单下本人有权编辑的售后单，共享只读范围不能借此释放占用。
            $this->authorizePermission($request, 'aftersales.create');
            $this->assertOrderVisible($request, $orderId);
            $case = AftersalesCase::query()->where('sales_order_id', $orderId)->findOrFail($params['exclude_case_id']);
            $this->cases->assertEditable($case);
            $excludeCaseId = (int) $case->id;
        }
        $orderQuery = SalesOrder::query()->whereKey($orderId);
        $this->applySalesOrderVisibility($orderQuery, $request, $this->hasPermission($user, 'aftersales.view'));
        $order = $orderQuery->with(['lines' => fn ($q) => $q->orderBy('id')])->firstOrFail();
        $rows = [];
        foreach ($order->lines as $line) {
            if (! AftersalesCaseApplicationService::isEligibleLine($line)) continue;
            $quantities = AftersalesCaseApplicationService::quantitiesForCase($line, $excludeCaseId);
            $serials = [];
            $serialIds = $this->cases->shippedSerialIds($line);
            if ($serialIds) {
                $serials = DB::table('erp_inventory_serials')->whereIn('id', $serialIds)->orderBy('serial_no')
                    ->get(['id', 'serial_no', 'batch_no'])->map(fn ($s) => [
                        'inventory_serial_id' => (int) $s->id, 'serial_no' => $s->serial_no, 'batch_no' => $s->batch_no,
                        'in_case' => $quantities['serial_occupations'][(int) $s->id]['in_case'] ?? false,
                        'completed_case' => $quantities['serial_occupations'][(int) $s->id]['completed_case'] ?? false,
                    ])->all();
            }
            $rows[] = [
                'sales_order_line_id' => (int) $line->id, 'line_no' => (int) ($line->line_no ?? 0),
                'item_id' => (int) $line->item_id, 'product_name' => $line->product_name, 'sku_name' => $line->sku_name,
                'item_name' => $line->item_name, 'order_qty' => (float) $line->order_qty,
                'shipped_qty' => (float) $line->shipped_qty, 'reshipped_qty' => $quantities['reshipped_qty'],
                'returned_qty' => $quantities['returned_qty'], 'in_aftersales_qty' => $quantities['in_aftersales_qty'],
                'completed_aftersales_qty' => $quantities['completed_aftersales_qty'], 'available_qty' => $quantities['available_qty'],
                'serial_tracked' => $serialIds !== [], 'serials' => $serials,
            ];
        }
        return response()->json(['data' => $rows, 'meta' => ['sales_order_no' => $order->sales_order_no, 'has_shipped' => $order->lines->contains(fn ($l) => (float) $l->shipped_qty > 0)]]);
    }

    public function store(Request $request)
    {
        $user = $this->authorizePermission($request, 'aftersales.create');
        if ($request->boolean('accept')) $this->authorizePermission($request, 'aftersales.handle');
        $payload = $request->validate([
            'reservation_token' => 'nullable|uuid', 'creation_session_id' => 'nullable|uuid',
            'sales_order_id' => 'required|integer|exists:erp_sales_orders,id',
            'owner_legacy_id' => 'nullable|integer|exists:erp_legacy_admin_users,legacy_id',
            'issue_type' => 'required|string|max:30', 'warranty_status' => 'nullable|string|max:20',
            'responsibility' => 'nullable|string|max:30', 'reported_at' => 'required|date',
            'description' => 'required|string|max:2000', 'attachment_draft_token' => 'nullable|string|max:120',
            'accept' => 'nullable|boolean',
            'items' => 'required|array|min:1', 'items.*.sales_order_line_id' => 'required|integer',
            'items.*.qty' => 'nullable|numeric|min:0', 'items.*.inventory_serial_id' => 'nullable|integer',
            'items.*.serial_no' => 'nullable|string|max:120', 'items.*.remark' => 'nullable|string|max:200',
        ]);
        $this->assertOrderVisible($request, (int) $payload['sales_order_id']);
        $payload = $this->withOwnerName($payload);
        return $this->amountSafeJson($request, $this->cases->create($payload, $this->actor($user)), 201);
    }

    public function update(Request $request, int $id)
    {
        $user = $this->authorizePermission($request, 'aftersales.create');
        $payload = $request->validate([
            'owner_legacy_id' => 'nullable|integer|exists:erp_legacy_admin_users,legacy_id',
            'issue_type' => 'sometimes|required|string|max:30', 'warranty_status' => 'sometimes|required|string|max:20',
            'responsibility' => 'nullable|string|max:30', 'reported_at' => 'sometimes|required|date',
            'description' => 'sometimes|required|string|max:2000',
            'items' => 'nullable|array|min:1', 'items.*.sales_order_line_id' => 'required|integer',
            'items.*.qty' => 'nullable|numeric|min:0', 'items.*.inventory_serial_id' => 'nullable|integer',
            'items.*.serial_no' => 'nullable|string|max:120', 'items.*.remark' => 'nullable|string|max:200',
        ]);
        $this->assertOrderVisible($request, $this->caseOrderId($id));
        $payload = $this->withOwnerName($payload);
        return $this->amountSafeJson($request, $this->cases->update($id, $payload, $this->actor($user)));
    }

    public function accept(Request $request, int $id)
    {
        $user = $this->authorizePermission($request, 'aftersales.handle');
        $this->assertOrderVisible($request, $this->caseOrderId($id));
        return $this->amountSafeJson($request, $this->cases->accept($id, $this->actor($user)));
    }

    public function cancel(Request $request, int $id)
    {
        $user = $this->authorizePermission($request, 'aftersales.handle');
        $payload = $request->validate([
            'cancel_reason' => 'required|string|max:255',
        ], ['required' => ':attribute不能为空。'], ['cancel_reason' => '取消原因']);
        $this->assertOrderVisible($request, $this->caseOrderId($id));
        return $this->amountSafeJson($request, $this->cases->cancel($id, $payload, $this->actor($user)));
    }

    public function close(Request $request, int $id)
    {
        $user = $this->authorizePermission($request, 'aftersales.close');
        $payload = $request->validate([
            'result' => 'required|string|max:60', 'responsibility' => 'required|string|max:30',
            'close_remark' => 'required|string|max:2000', 'customer_confirmed' => 'nullable|integer|in:0,1',
        ], ['required' => ':attribute不能为空。'], [
            'result' => '处理结果', 'responsibility' => '责任方',
            'close_remark' => '关闭说明', 'customer_confirmed' => '客户确认',
        ]);
        $this->assertOrderVisible($request, $this->caseOrderId($id));
        return $this->amountSafeJson($request, $this->cases->close($id, $payload, $this->actor($user)));
    }

    public function storeAction(Request $request, int $id)
    {
        $user = $this->authorizePermission($request, 'aftersales.handle');
        $type = $request->input('action_type');
        $rules = [
            'action_type' => ['required', 'string', Rule::in(AftersalesAction::TYPES)],
            'remark' => 'nullable|string|max:2000',
        ];
        // 旧客户端切换类型后仍可能携带隐藏字段，只有当前类型的规则参与校验并进入应用服务。
        if (in_array($type, ['refund', 'exchange'], true)) {
            $rules += [
                'return_method' => 'nullable|string|max:20', 'freight_payer' => 'nullable|string|max:20',
                'freight_amount' => 'nullable|numeric|min:0', 'planned_disposition' => 'nullable|string|in:defective,restock,scrap',
                'items' => 'nullable|array', 'items.*.case_item_id' => 'required|integer',
                'items.*.return_qty' => 'required|numeric|min:0',
            ];
            if ($type === 'exchange') {
                $rules['reship_timing'] = 'nullable|string|in:return_first,ship_first';
                if ($request->input('reship_timing') === 'ship_first') {
                    $rules['ship_first_reason'] = 'nullable|string|max:255';
                }
            }
        } elseif ($type === 'reship') {
            $rules += [
                'reship_items' => 'nullable|array', 'reship_items.*.item_id' => 'required|integer',
                'reship_items.*.qty' => 'required|numeric|min:0', 'reship_items.*.case_item_id' => 'nullable|integer',
            ];
        } elseif (in_array($type, ['record', 'compensation'], true)) {
            $rules['record_content'] = 'nullable|string|max:2000';
            if ($type === 'compensation') {
                $rules += [
                    'compensation_amount' => 'nullable|numeric', 'compensation_method' => 'required|string|max:60',
                    'compensated_at' => 'nullable|date', 'compensation_payee' => 'nullable|string|max:60',
                ];
            }
        }
        $payload = $request->validate($rules);
        $this->assertOrderVisible($request, $this->caseOrderId($id));
        return $this->amountSafeJson($request, $this->actions->add($id, $payload, $this->actor($user)), 201);
    }

    /** 补发出库库存选项：该物料的可出库余额分页；balance_id 给出时返回其余额下可用序列号（分页）。 */
    public function reshipStockOptions(Request $request, int $reshipId)
    {
        $user = $this->authorizePermission($request, 'aftersales.handle');
        $reship = \App\Models\Erp\AftersalesReship::query()->findOrFail($reshipId);
        $this->assertOrderVisible($request, (int) $reship->sales_order_id);
        $payload = $request->validate([
            'item_id' => 'required|integer', 'balance_id' => 'nullable|integer',
            'keyword' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1', 'serial_page' => 'nullable|integer|min:1',
            'ids' => 'nullable|array|max:1000', 'ids.*' => 'integer|min:1',
        ]);
        abort_unless($reship->items()->where('item_id', $payload['item_id'])->exists(), 422, '该物料不属于本补发单。');
        $availability = app(InventoryAvailabilityService::class);
        $balancesQuery = $availability->outboundBalanceQuery([(int) $payload['item_id']]);
        $keyword = trim((string) ($payload['keyword'] ?? ''));
        $data = [];
        if (! empty($payload['balance_id'])) {
            $balance = (clone $balancesQuery)->where('erp_inventory_balances.id', $payload['balance_id'])->firstOrFail();
            abort_unless($availability->availableForOutbound($balance) > 0, 422, '该库存来源当前不可出库。');
            $serialsQuery = \App\Models\Erp\InventorySerial::query()
                ->where('inventory_balance_id', (int) $payload['balance_id'])->where('serial_status', 'available')
                ->where('item_id', (int) $payload['item_id'])
                ->when($keyword !== '', fn ($q) => $q->where(fn ($s) => $s->where('serial_no', 'like', "%{$keyword}%")->orWhere('batch_no', 'like', "%{$keyword}%")))
                ->orderBy('serial_no');
            $data['serials'] = ! empty($payload['ids'])
                ? ['data' => $serialsQuery->whereIn('id', $payload['ids'])->get(['id', 'serial_no', 'batch_no'])]
                : $serialsQuery->paginate($this->perPage($request), ['id', 'serial_no', 'batch_no'], 'serial_page');
            $data['serial_mode'] = $balance->item?->serialTrackingMode() ?? 'none';
        } else {
            $balancesQuery->with(['warehouse:id,warehouse_name', 'location:id,location_name'])
                ->when($keyword !== '', fn ($q) => $q->where(fn ($b) => $b->where('erp_inventory_balances.batch_no', 'like', "%{$keyword}%")
                    ->orWhere('erp_warehouses.warehouse_name', 'like', "%{$keyword}%")->orWhere('erp_locations.location_name', 'like', "%{$keyword}%")))
                ->orderBy('erp_inventory_balances.id');
            $selected = ! empty($payload['ids']);
            $balances = $selected ? $balancesQuery->whereIn('erp_inventory_balances.id', $payload['ids'])->get() : $balancesQuery->paginate($this->perPage($request));
            $rows = $selected ? $balances : $balances->getCollection();
            $rows->transform(function ($b) use ($availability) {
                return ['id' => (int) $b->id, 'warehouse_name' => $b->warehouse?->warehouse_name, 'location_name' => $b->location?->location_name,
                    'batch_no' => $b->batch_no, 'available' => $availability->availableForOutbound($b),
                    'serial_mode' => $b->item?->serialTrackingMode() ?? 'none'];
            });
            $data['balances'] = $selected ? ['data' => $rows] : $balances;
        }
        return response()->json(['data' => $data]);
    }

    /** 补发出库：承运/运单/收货信息 + 逐行库存来源与序列号；过账后不可取消。 */
    public function shipReship(Request $request, int $reshipId)
    {
        $user = $this->authorizePermission($request, 'aftersales.handle');
        $reship = \App\Models\Erp\AftersalesReship::query()->findOrFail($reshipId);
        $this->assertOrderVisible($request, (int) $reship->sales_order_id);
        $payload = $request->validate([
            'carrier_id' => 'nullable|integer', 'carrier_name' => 'nullable|string|max:120',
            'tracking_no' => 'nullable|string|max:80', 'shipped_at' => 'nullable|date',
            'receiver_name' => 'nullable|string|max:80', 'receiver_phone' => 'nullable|string|max:40',
            'receiver_address' => 'nullable|string|max:300',
            'package_count' => 'nullable|integer|min:0', 'package_method' => 'nullable|string|max:40',
            'remark' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1', 'items.*.reship_item_id' => 'required|integer',
            'items.*.inventory_balance_id' => 'required|integer', 'items.*.serial_ids' => 'nullable|array',
        ]);
        $reship = app(AftersalesReshipApplicationService::class)->ship($reshipId, $payload, $this->actor($user));
        return $this->amountSafeJson($request, $reship->fresh('items'));
    }

    /** 所有详情及写入响应共用裁剪，销售金额和库存金额各按自己的权限判断。 */
    private function amountSafeJson(Request $request, \Illuminate\Contracts\Support\Arrayable $record, int $status = 200): \Illuminate\Http\JsonResponse
    {
        $data = $record->toArray();
        $this->stripAmounts($data, $request);
        return response()->json(['data' => $data], $status);
    }

    public function cancelAction(Request $request, int $id, int $actionId)
    {
        $user = $this->authorizePermission($request, 'aftersales.handle');
        $payload = $request->validate(['cancel_reason' => 'required|string|max:255']);
        $action = AftersalesAction::query()->where('case_id', $id)->findOrFail($actionId);
        $this->assertOrderVisible($request, $this->caseOrderId($id));
        return $this->amountSafeJson($request, $this->actions->cancel((int) $action->id, $payload, $this->actor($user)));
    }

    public function storeClaim(Request $request, int $id)
    {
        $user = $this->authorizePermission($request, 'aftersales.handle');
        $payload = $request->validate([
            'target_type' => 'required|string|in:carrier,supplier,other',
            'carrier_id' => 'nullable|integer', 'supplier_id' => 'nullable|integer', 'target_name' => 'nullable|string|max:120',
            'related_doc_type' => 'nullable|string|max:40', 'related_doc_id' => 'nullable|integer', 'related_doc_no' => 'nullable|string|max:60',
            'claim_amount' => 'required|numeric|min:0', 'claimed_on' => 'required|date', 'reason' => 'required|string|max:2000',
            'attachment_draft_token' => 'nullable|string|max:120', 'status' => 'nullable|string|max:20',
            'paid_amount' => 'nullable|numeric|min:0', 'paid_on' => 'nullable|date',
        ]);
        $this->assertOrderVisible($request, $this->caseOrderId($id));
        return $this->amountSafeJson($request, $this->claims->create($id, $payload, $this->actor($user)), 201);
    }

    public function updateClaim(Request $request, int $id, int $claimId)
    {
        $user = $this->authorizePermission($request, 'aftersales.handle');
        $payload = $request->validate([
            'target_type' => 'nullable|string|in:carrier,supplier,other',
            'carrier_id' => 'nullable|integer', 'supplier_id' => 'nullable|integer', 'target_name' => 'nullable|string|max:120',
            'claim_amount' => 'nullable|numeric|min:0', 'reason' => 'nullable|string|max:2000',
            'status' => 'nullable|string|in:submitted,paid,partially_paid,rejected,abandoned',
            'paid_amount' => 'nullable|numeric|min:0', 'paid_on' => 'nullable|date',
        ]);
        AftersalesClaim::query()->where('case_id', $id)->findOrFail($claimId);
        $this->assertOrderVisible($request, $this->caseOrderId($id));
        return $this->amountSafeJson($request, $this->claims->update($claimId, $payload, $this->actor($user)));
    }

    public function uploadAttachment(Request $request)
    {
        // 旧客户端新建索赔时只传售后单和草稿令牌，不能把凭证误判为主单问题附件。
        $isClaim = $request->filled('claim_id') || $request->input('attachment_scope') === 'claim'
            || (! $request->filled('attachment_scope') && $request->filled('case_id') && $request->filled('draft_token'));
        $user = $this->authorizePermission($request, $isClaim ? 'aftersales.handle' : 'aftersales.create');
        $payload = $request->validate([
            'file' => 'required|file',
            'case_id' => 'nullable|integer|min:1',
            'claim_id' => 'nullable|integer|min:1',
            'attachment_scope' => 'nullable|in:case,claim',
            'draft_token' => 'nullable|string|max:120',
        ]);
        $claim = ! empty($payload['claim_id']) ? AftersalesClaim::query()->with('case')->findOrFail($payload['claim_id']) : null;
        if ($claim) {
            abort_if(! empty($payload['case_id']) && (int) $payload['case_id'] !== (int) $claim->case_id, 422, '索赔与售后单不一致。');
            $payload['case_id'] = (int) $claim->case_id;
        }
        if ($isClaim && ! $claim) {
            abort_if(empty($payload['case_id']) || empty($payload['draft_token']), 422, '索赔草稿凭证必须关联售后单和草稿会话。');
        }
        if (! empty($payload['case_id'])) {
            $case = $claim?->case ?? AftersalesCase::query()->findOrFail($payload['case_id']);
            $this->assertOrderVisible($request, (int) $case->sales_order_id);
        } else {
            abort_if(empty($payload['draft_token']), 422, '附件必须关联售后单、索赔或草稿会话。');
        }
        $attachment = app(AftersalesAttachmentService::class)->upload(
            $request->file('file'),
            ['case_id' => $payload['case_id'] ?? null, 'claim_id' => $payload['claim_id'] ?? null,
                'draft_token' => $claim || (! $isClaim && ! empty($payload['case_id'])) ? null : ($payload['draft_token'] ?? null),
                'attachment_scope' => $isClaim ? 'claim' : 'case'],
            $this->actor($user)
        );
        return response()->json(['data' => $attachment], 201);
    }

    public function previewAttachment(Request $request, int $id)
    {
        return $this->serveAttachment($request, $id, true);
    }

    public function downloadAttachment(Request $request, int $id)
    {
        return $this->serveAttachment($request, $id, false);
    }

    private function serveAttachment(Request $request, int $id, bool $preview)
    {
        $user = $this->authorizePermission($request, $preview
            ? ['aftersales.view', 'aftersales.create', 'aftersales.handle'] : 'aftersales.view');
        $attachment = AftersalesAttachment::query()->where('status', 'active')->findOrFail($id);
        $service = app(AftersalesAttachmentService::class);
        // 文档即便从预览地址访问也要按下载权限和订单范围检查，不能借共享预览绕过下载鉴权。
        $inline = $preview && $service->canPreview($attachment);
        // 新建岗位可预览本人未归并草稿；已归并历史附件仍须售后查看权。
        $canView = $this->hasPermission($user, 'aftersales.view');
        if (! $canView) {
            abort_unless($inline && ! $attachment->claim_id && $attachment->draft_token
                && $this->hasPermission($user, $this->attachmentPermission($attachment)), 403, '无权预览此售后附件。');
        }
        $this->assertAttachmentVisible($request, $attachment, $user, $inline && $canView);
        return $service->response($attachment, $inline);
    }

    public function deleteAttachment(Request $request, int $id)
    {
        $user = $this->authorizePermission($request, ['aftersales.create', 'aftersales.handle']);
        $attachment = AftersalesAttachment::query()->where('status', 'active')->findOrFail($id);
        abort_unless($this->hasPermission($user, $this->attachmentPermission($attachment)), 403, '无权删除此售后附件。');
        $this->assertAttachmentVisible($request, $attachment, $user);
        app(AftersalesAttachmentService::class)->softDelete($attachment);
        return response()->json(['message' => '附件已删除']);
    }

    private function attachmentPermission(AftersalesAttachment $attachment): string
    {
        return $attachment->claim_id || $attachment->attachment_scope === 'claim' ? 'aftersales.handle' : 'aftersales.create';
    }

    /** 老附件可能只有 claim_id；先解析真实所属单，再判断订单范围或本人未归并草稿。 */
    private function assertAttachmentVisible(Request $request, AftersalesAttachment $attachment, object $user, bool $includeShared = false): void
    {
        $case = null;
        if ($attachment->claim_id) {
            $claim = $attachment->claim()->with('case')->firstOrFail();
            abort_if($attachment->case_id && (int) $attachment->case_id !== (int) $claim->case_id, 422, '附件索赔与售后单不一致。');
            $case = $claim->case ?? abort(404);
        } elseif ($attachment->case_id) {
            $case = $attachment->case()->firstOrFail();
        }
        if (! $case || (! $attachment->claim_id && $attachment->draft_token)) {
            abort_unless($attachment->draft_token && (int) $attachment->uploaded_by_legacy_id === (int) $user->legacy_id, 403, '无权操作他人的草稿附件。');
        }
        if ($case) $this->assertOrderVisible($request, (int) $case->sales_order_id, $includeShared);
    }

    private function optionLabels(): array
    {
        $rules = $this->settings->aftersalesRules();
        $labels = [];
        foreach (SystemSettingService::aftersalesOptionKeys() as $field => $key) {
            $labels[$field] = array_column($rules[$key], 'label', 'code');
        }
        $labels['compensation_method'] = $this->settings->aftersalesCompensationMethods()['compensation_method_labels'];
        return $labels;
    }

    /** 只投影售后字段，不改订单、退货、日志等关联快照。历史自由录入值未收录时保留原文。 */
    private function appendOptionLabels(array &$row, array $labels): void
    {
        foreach ($labels as $field => $map) {
            if (isset($row[$field])) $row[$field.'_label'] = $map[$row[$field]] ?? $row[$field];
        }
        foreach (['actions', 'actions_progress', 'reships'] as $relation) {
            if (! isset($row[$relation])) continue;
            foreach ($row[$relation] as &$child) $this->appendOptionLabels($child, $labels);
            unset($child);
        }
    }

    /** 列表、订单关联列表和详情共用一套能力。一次批量复核可写订单，不能把共享可见当成可办理。 */
    private function presentCases(Request $request, object $user, Collection $cases, bool $detail = false, ?array $labels = null): array
    {
        if ($cases->isEmpty()) return [];
        $labels ??= $this->optionLabels();
        $orders = SalesOrder::query()->whereKey($cases->pluck('sales_order_id')->unique()->all());
        $this->applySalesOrderVisibility($orders, $request);
        $writable = $orders->pluck('id')->flip();
        $auth = app(AuthContextService::class);
        $admin = $auth->isSuperAdmin($user);
        $codes = $admin ? [] : $auth->permissionCodes($user);
        $can = fn (string $code) => $admin || in_array($code, $codes, true);
        $rows = [];
        foreach ($cases as $case) {
            $inScope = $writable->has($case->sales_order_id);
            $handle = $inScope && $can('aftersales.handle');
            // 添加处理沿用待受理时自动受理的规则；售后关闭后仍可登记和跟进索赔。
            $active = in_array($case->status, ['pending', 'processing', 'ready_to_close'], true);
            $row = $detail ? $case->toArray() : $this->listRow($case);
            $this->appendOptionLabels($row, $labels);
            if ($detail) {
                // 共享订单可看详情和预览，但原件下载按非共享订单范围复核。
                $download = $inScope && $can('aftersales.view');
                foreach ($row['attachments'] as &$file) $file['can_download'] = $download;
                unset($file);
                foreach ($row['claims'] as &$claim) {
                    foreach ($claim['attachments'] as &$file) $file['can_download'] = $download;
                    unset($file);
                }
                unset($claim);
            }
            $rows[] = $row + [
                'can_edit' => $inScope && $can('aftersales.create') && in_array($case->status, ['pending', 'processing'], true),
                'can_accept' => $handle && $case->status === 'pending',
                'can_handle' => $handle && $active,
                'can_claim' => $handle && $case->status !== 'cancelled',
                'can_cancel' => $handle && $active
                    && ! $case->actions->contains(fn ($a) => $a->salesReturn && $a->salesReturn->return_status !== 'cancelled')
                    && ! $case->reships->contains(fn ($s) => $s->status === 'shipped' || $s->inventory_transaction_id),
                'can_close' => $inScope && $can('aftersales.close') && in_array($case->status, ['processing', 'ready_to_close'], true)
                    && ! $case->actions->contains('status', 'processing'),
            ];
        }
        $this->stripAmounts($rows, $request);
        return $rows;
    }

    private function listRow(AftersalesCase $case): array
    {
        return [
            'id' => (int) $case->id, 'case_no' => $case->case_no, 'sales_order_id' => (int) $case->sales_order_id,
            'sales_order_no' => $case->order?->sales_order_no, 'customer_name' => $case->customer_snapshot['name'] ?? $case->order?->customer_name,
            'customer_phone' => $case->customer_snapshot['phone'] ?? $case->order?->customer_phone,
            'issue_type' => $case->issue_type, 'description' => $case->description, 'warranty_status' => $case->warranty_status,
            'responsibility' => $case->responsibility,
            'status' => $case->status, 'result' => $case->result, 'owner_name' => $case->owner_name,
            'created_at' => $case->created_at, 'item_count' => $case->items->count(),
            'items_summary' => $case->items->map(fn ($i) => ($i->product_name ?: $i->item_name).($i->sku_name ? ' / '.$i->sku_name : '').' × '.(float) $i->qty)->unique()->implode('，'),
            'action_types' => $case->actions->where('status', '!=', 'cancelled')->pluck('action_type')->unique()->values()->all(),
            'actions_progress' => $case->actions->where('status', '!=', 'cancelled')->map(fn ($a) => [
                'type' => $a->action_type, 'status' => $a->status, 'return_status' => $a->salesReturn?->return_status,
                'return_method' => $a->return_method, 'freight_payer' => $a->freight_payer, 'compensation_method' => $a->compensation_method,
            ])->values()->all(),
            'reships' => $case->reships->map(fn ($r) => $r->only(['id', 'status', 'package_method']))->values()->all(),
        ];
    }

    /** 无销售金额权限只看数量、单号与进度。 */
    private function stripAmounts(array &$data, Request $request): void
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        if (! $auth->isSuperAdmin($user) && array_intersect(['sales_order.amount.view', 'finance.view'], $auth->permissionCodes($user)) === []) {
            $this->stripSalesAmounts($data);
        }
        $data = app(\App\Services\Erp\InventoryAmountVisibilityService::class)->forResponse($data, $request);
    }

    private function stripSalesAmounts(array &$data): void
    {
        unset($data['freight_amount'], $data['compensation_amount'], $data['claim_amount'], $data['paid_amount']);
        // 仅改返回副本，原始审计日志继续保留完整金额。
        if (($data['event'] ?? null) === 'claim_add') $data['content'] = '登记索赔';
        if (($data['event'] ?? null) === 'action_add' && str_starts_with((string) ($data['content'] ?? ''), '赔付记录：')) {
            $data['content'] = preg_replace('/^赔付记录：¥[^（]+/u', '赔付记录：', $data['content']);
        }
        foreach ($data as &$value) {
            if (is_array($value)) $this->stripSalesAmounts($value);
        }
        unset($value);
    }

    private function visibleCases(Request $request): Builder
    {
        $query = AftersalesCase::query();
        $query->whereHas('order', fn (Builder $orders) => $this->applySalesOrderVisibility($orders, $request, true));
        return $query;
    }

    /** 负责人姓名以账号档案为准，不信任前端传入的显示名。 */
    private function withOwnerName(array $payload): array
    {
        unset($payload['owner_name']);
        if (array_key_exists('owner_legacy_id', $payload) && $payload['owner_legacy_id'] === null) {
            $payload['owner_name'] = null;
        } elseif (! empty($payload['owner_legacy_id'])) {
            $owner = DB::table('erp_legacy_admin_users')->where('legacy_id', (int) $payload['owner_legacy_id'])->first(['nickname', 'username']);
            $payload['owner_name'] = (string) ($owner->nickname ?: $owner->username);
        }
        return $payload;
    }

    private function caseOrderId(int $caseId): int
    {
        return (int) AftersalesCase::query()->whereKey($caseId)->value('sales_order_id');
    }

    private function assertOrderVisible(Request $request, int $orderId, bool $includeShared = false): void
    {
        $orderQuery = SalesOrder::query()->whereKey($orderId);
        $this->applySalesOrderVisibility($orderQuery, $request, $includeShared);
        abort_unless($orderQuery->exists(), 403, '无权操作该订单的售后单。');
    }

    private function applySalesOrderVisibility(Builder $query, Request $request, bool $includeShared = false): void
    {
        $user = app(AuthContextService::class)->currentUser($request);
        abort_unless($user, 401, '未登录或登录已过期。');
        app(\App\Services\Erp\SalesOrderVisibilityService::class)->apply($query, $user, $includeShared);
    }

    private function hasPermission(object $user, string|array $permission): bool
    {
        $auth = app(AuthContextService::class);
        return $auth->isSuperAdmin($user) || array_intersect((array) $permission, $auth->permissionCodes($user)) !== [];
    }

    private function authorizePermission(Request $request, string|array $permission): object
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        abort_unless($user, 401, '未登录或登录已过期。');
        abort_unless($this->hasPermission($user, $permission), 403, '无按钮权限：'.implode(' 或 ', (array) $permission));
        return $user;
    }

    private function actor(object $user): object
    {
        return (object) ['legacy_id' => (int) ($user->legacy_id ?? 0), 'name' => (string) ($user->nickname ?: ($user->username ?? '系统'))];
    }

    private function perPage(Request $request): int
    {
        return min(100, max(10, (int) $request->input('per_page', 10)));
    }
}
