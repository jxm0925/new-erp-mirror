<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\Product;
use App\Models\Erp\SalesCustomer;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderChange;
use App\Models\Erp\SalesOrderChangeCandidate;
use App\Models\Erp\ApprovalTask;
use App\Models\Erp\SalesOrderFulfillment;
use App\Models\Erp\SalesOrderLine;
use App\Models\Erp\SalesOrderLog;
use App\Models\Erp\SalesOrderVersion;
use App\Models\Erp\SalesOrderAttachment;
use App\Models\Erp\ShipmentDispatch;
use App\Models\Erp\SalesChannel;
use App\Models\Erp\SalesFundingPolicy;
use App\Models\Erp\PaymentMethod;
use App\Models\Erp\Sku;
use App\Models\Erp\SkuItemRelation;
use App\Services\Erp\AftersalesCaseApplicationService;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\InventoryAvailabilityService;
use App\Services\Erp\ItemCategoryApplicationService;
use App\Services\Erp\Manufacturing\WorkshopReferenceService;
use App\Services\Erp\SalesCustomerOrderDetailsService;
use App\Services\Erp\SalesOrderConfirmedDrawingService;
use App\Services\Erp\SalesOrderDraftService;
use App\Services\Erp\SalesOrderOptionService;
use App\Services\Erp\SalesOrderAttachmentService;
use App\Services\Erp\SalesOrderOpportunityAttachmentService;
use App\Services\Erp\SalesOrderFundingGateService;
use App\Services\Erp\SalesOrderPlatformPaymentService;
use App\Services\Erp\SalesOrderPriorityService;
use App\Services\Erp\SalesOrderStateCoordinator;
use App\Services\Erp\SalesOrderEditImpactService;
use App\Services\Erp\SalesOrderInventoryLockService;
use App\Services\Erp\SalesOrderFulfillmentPolicy;
use App\Services\Erp\SalesOrderVisibilityService;
use App\Services\Erp\SalesTradePlatformService;
use App\Services\Erp\Sales\SalesOrderProgressQueryService;
use App\Services\Erp\ErpUserProjectionService;
use App\Services\Erp\SalesCostVisibilityService;
use App\Services\Erp\Crm\CrmOpportunityOrderService;
use App\Services\Erp\Crm\CrmSalesDelegationService;
use App\Services\Erp\UnitConversionDomainService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class SalesOrderController extends Controller
{
    private const PRODUCTION_CONFIRM_MENU = 'production.order_confirm';
    private const PRODUCTION_CONFIRM_ACTION = 'sales_order.production_confirm';
    private const PLATFORM_PAYMENT_PERMISSIONS = [
        'sales_order.create', 'sales_order.edit_draft', 'sales_order.change', 'sales_order.change.submit',
    ];
    private const ORDER_CONFIRMED_MESSAGE = '订单已确认，可直接进行生产确认，或等待生产端核对排产。';
    private const ORDER_STATUSES = ['draft', 'confirmed', 'closed', 'cancelled'];
    private const FULFILLMENT_TYPES = ['pending', 'inventory', 'production', 'purchase', 'mixed', 'service', 'no_delivery'];
    private const ATTACHMENT_LABELS = [
        'contract' => '合同图片 / PDF',
        'customer_agreement' => '客户技术协议',
        'public_attachment' => '订单附件',
        'design_drawing' => '设计图纸',
        'customer_drawing' => '客户图纸',
        'technical_agreement' => '技术协议',
        'configuration_note' => '配置说明',
        'other' => '其他技术附件',
    ];

    /** One HTTP output boundary also covers write acknowledgements and future auxiliary actions. */
    public function callAction($method, $parameters)
    {
        $response = $this->{$method}(...array_values($parameters));
        if ($response instanceof JsonResponse) {
            $response->setData(app(\App\Services\Erp\InventoryAmountVisibilityService::class)->forResponse($response->getData()));
        }
        return $response;
    }

    public function storeDraft(Request $request)
    {
        $this->abortUnlessPermission($request, 'sales_order.create');
        $payload = $this->attachCurrentOperator($this->validateOrder($request), $request, true);
        $this->assertTradePlatform($payload, null, false);
        $payload['agreed_deposit_amount'] = $this->validatedAgreedDeposit($request);
        $order = app(SalesOrderDraftService::class)->create($payload, $this->operatorName($request), app(AuthContextService::class)->currentUser($request));

        return response()->json(['message' => '销售订单草稿已保存', 'data' => $order], 201);
    }

    public function updateDraft(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.edit_draft');
        $order = SalesOrder::findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order);
        $payload = $this->attachCurrentOperator($this->validateOrder($request, true), $request);
        $this->assertTradePlatform($payload, $order, false);
        $payload['agreed_deposit_amount'] = $this->validatedAgreedDeposit($request);
        $order = app(SalesOrderDraftService::class)->update($order, $payload, $this->operatorName($request), app(AuthContextService::class)->currentUser($request));

        return response()->json(['message' => '销售订单草稿已更新', 'data' => $order]);
    }

    /** 销售负责人单独调整订单优先级，没做完的工单（含半成品、补做工单）跟着改。 */
    public function adjustPriority(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.priority');
        $data = $request->validate(['priority' => 'required|integer|in:1,2,3,4', 'reason' => 'nullable|string|max:500']);
        $order = SalesOrder::query()->findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order);
        $actor = app(AuthContextService::class)->currentUser($request) ?? (object) ['nickname' => $this->operatorName($request)];
        $reason = trim((string) ($data['reason'] ?? ''));
        $result = app(SalesOrderPriorityService::class)->adjust($id, (int) $data['priority'], $reason ?: null, $actor);
        $content = (($actor->nickname ?? null) ?: ($actor->username ?? '')).' 把优先级由“'.SalesOrderPriorityService::label($result['before']).'”改为“'
            .SalesOrderPriorityService::label($result['after']).'”'.($reason ? '（'.$reason.'）' : '')
            .($result['work_orders'] ? '；工单 '.implode('、', array_slice($result['work_orders'], 0, 20)).(count($result['work_orders']) > 20 ? ' 等' : '').' 已跟着调整' : '');
        $this->log($id, null, 'priority_changed', null, null, mb_substr($content, 0, 1000), $result);
        return response()->json(['message' => '优先级已调整'.($result['work_orders'] ? '，'.count($result['work_orders']).' 张工单已跟着调整' : ''), 'data' => $result]);
    }

    /** 约定定金是付款条款。生产确认后在订单编辑页提交审核。 */
    public function updateAgreedDeposit(Request $request, int $id)
    {
        $this->abortUnlessAnyPermission($request, ['sales_order.edit_draft', 'sales_order.change', 'sales_order.change.submit']);
        $request->validate(['reason' => 'nullable|string|max:500']);
        $amount = $this->validatedAgreedDeposit($request);
        $reason = trim((string) $request->input('reason', ''));

        app(\App\Services\Erp\SalesOrderDepositApplicationService::class)->update(
            $id, $amount, $reason, fn () => $this->operatorName($request),
            fn (SalesOrder $order) => $this->abortUnlessOrderVisible($request, $order),
        );

        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        $permissions = $user ? $auth->permissionCodes($user) : [];
        $superAdmin = $user ? $auth->isSuperAdmin($user) : false;
        $visible = app(SalesOrderFundingGateService::class)->statusForPermissions($id, $permissions, $superAdmin);

        return response()->json(['message' => '约定定金已更新', 'data' => $visible]);
    }

    public function updatePlatformPayment(Request $request, int $id, SalesOrderPlatformPaymentService $payments): JsonResponse
    {
        $this->abortUnlessAnyPermission($request, self::PLATFORM_PAYMENT_PERMISSIONS);
        $actor = $request->user();
        $data = $request->validate(['confirmed' => 'required|boolean', 'confirmation_token' => 'required|string|size:64']);
        $funding = DB::transaction(function () use ($request, $id, $data, $actor, $payments): array {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($id);
            $this->abortUnlessOrderVisible($request, $order, true);
            $payments->update($order, (bool) $data['confirmed'], $actor, $data['confirmation_token']);
            return app(SalesOrderStateCoordinator::class)->handle(SalesOrderStateCoordinator::PAYMENT_CHANGED, $order);
        }, 5);

        return response()->json(['message' => $data['confirmed'] ? '已确认平台全款' : '已撤销平台收款确认', 'funding_status' => $funding]);
    }

    private function validatedAgreedDeposit(Request $request): ?string
    {
        $request->validate(['agreed_deposit_amount' => 'nullable|numeric|min:0|max:999999999999']);
        return SalesOrderFundingGateService::normalizeAgreedDeposit($request->input('agreed_deposit_amount'));
    }

    private function confirmedEditPayload(Request $request, SalesOrder $order): array
    {
        // 勾选值沿用 validateOrder 的布尔校验。退款和单独撤销核对不会推进订单版本。
        $payload = $this->attachCurrentOperator($this->validateOrder($request, true), $request)
            + $request->validate([
                'expected_version' => 'required|integer|min:1',
                'platform_payment_token' => 'sometimes|string|size:64',
            ]);
        $this->assertTradePlatform($payload, $order, true);
        if ($request->has('agreed_deposit_amount')) {
            $payload['agreed_deposit_amount'] = $this->validatedAgreedDeposit($request);
            $payload += $request->validate(['expected_agreed_deposit_amount' => 'nullable|numeric|min:0']);
        }
        return $payload;
    }

    /** Real server-side Before/After analysis; it never writes a confirmed order. */
    public function previewEditImpact(Request $request, int $id, SalesOrderEditImpactService $service)
    {
        $order = SalesOrder::with(['lines', 'shipments', 'salesReturns'])->findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order);
        $this->authorizeConfirmedEdit($request, $order, $service);
        $payload = $this->confirmedEditPayload($request, $order);
        return response()->json(['data' => $service->preview($order, $payload, app(AuthContextService::class)->currentUser($request))]);
    }

    public function changeProductionUnits(Request $request, int $id, \App\Services\Erp\Manufacturing\OrderChangeUnitSelectionService $selections)
    {
        $order = SalesOrder::with('lines')->findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order);
        $this->authorizeConfirmedEdit($request, $order, app(SalesOrderEditImpactService::class));
        $filters = $request->validate(['line_id' => 'required|integer|min:1', 'work_order_id' => 'required|integer|min:1',
            'parent_unit_id' => 'nullable|integer|min:1', 'keyword' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100']);
        abort_unless($order->lines->contains('id', (int) $filters['line_id']), 404);
        return response()->json($selections->paginate($order, $filters));
    }

    /** Submit the exact payload that was previewed. The service recalculates it under a DB lock. */
    public function submitEditImpact(Request $request, int $id, SalesOrderEditImpactService $service)
    {
        $order = SalesOrder::findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order);
        $this->authorizeConfirmedEdit($request, $order, $service);
        $payload = $this->confirmedEditPayload($request, $order);
        $payload['change_reason'] = $request->validate(['change_reason' => 'nullable|string|max:500'])['change_reason'] ?? null;
        $actor = app(AuthContextService::class)->currentUser($request);
        abort_unless($actor, 401, '未登录或登录已过期');
        $result = $service->submit($id, $payload, $this->operatorName($request), $actor);
        return response()->json(['message' => $result['mode'] === 'candidate' ? '订单修改已提交审核，正式订单暂未变更。' : '订单修改已立即生效并完整留痕。', 'data' => $result]);
    }

    /** 首次生产确认后需要订单变更权限，并通过候选版本审核生效。 */
    private function authorizeConfirmedEdit(Request $request, SalesOrder $order, SalesOrderEditImpactService $service): void
    {
        $this->abortUnlessAnyPermission($request, $service->productionReleased($order)
            ? ['sales_order.change', 'sales_order.change.submit']
            : ['sales_order.edit_draft', 'sales_order.change', 'sales_order.change.submit']);
    }

    public function candidateHistory(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.view');
        $order = SalesOrder::findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order, true);
        $perPage = min(max((int) $request->input('per_page', 10), 1), 50);
        return response()->json(SalesOrderChangeCandidate::query()->with('approvals')
            ->where('sales_order_id', $order->id)->latest('id')->paginate($perPage));
    }

    public function decideCandidate(Request $request, int $id, int $candidateId, SalesOrderEditImpactService $service)
    {
        $candidate = SalesOrderChangeCandidate::findOrFail($candidateId);
        abort_if($candidate->sales_order_id !== $id, 404);
        abort_if(\App\Models\Erp\ApprovalTask::where('business_object_code', 'SALES_ORDER_CHANGE')->where('business_id', $candidateId)->exists(),
            409, '该订单修改已进入正式审批，请在审批任务中处理，必须完成当前节点要求的全部人员审核后才会生效。');
        $this->abortUnlessOrderVisible($request, SalesOrder::findOrFail($id));
        $payload = $request->validate([
            'approval_type' => ['required', Rule::in(['business', 'finance', 'fulfillment'])],
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'comment' => 'nullable|string|max:500',
        ]);
        $permission = 'sales_order.change.approve_'.$payload['approval_type'];
        // Approval authority is deliberately separated from the salesperson's
        // edit/submit permission.  A generic change permission must never
        // bypass business, finance or fulfillment approval.
        $this->abortUnlessPermission($request, $permission);
        $result = $service->decide($candidateId, $payload['approval_type'], $payload['decision'] === 'approve', $this->operatorName($request), $payload['comment'] ?? null, app(AuthContextService::class)->currentUser($request));
        return response()->json(['message' => '审核处理完成。', 'data' => $result]);
    }

    /** Paged direct SKU search for sales-order add/edit; never fetches all SKU to the browser. */
    public function searchOrderSkus(Request $request, InventoryAvailabilityService $availabilityService, UnitConversionDomainService $conversions)
    {
        app(\App\Services\Erp\MasterDataAccessService::class)->authorizeRead($request, 'skus');
        $filters = $request->validate([
            'keyword' => 'nullable|string|max:160',
            'product_id' => 'nullable|integer|min:1|exists:erp_products,id',
            'category_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $perPage = min(max((int) $request->input('per_page', 10), 1), 50);
        $query = Sku::query()->join('erp_products as p', 'p.id', '=', 'erp_skus.product_id')
            ->select('erp_skus.*')
            ->with([
                'product' => fn ($q) => $q->select('id', 'product_code', 'product_name', 'category_id', 'product_type', 'image', 'status')->with('category:id,category_name'),
                'salesUnit:id,unit_code,unit_name,symbol',
                // 销售行的默认物料、采购履约和库存预览只使用有效主关联，保留关联与物料的完整字段。
                'itemRelations' => fn ($q) => $q->where('status', 'active')->where('is_primary', true)->with('item.unit.standardUnit'),
            ])
            ->where('erp_skus.status', 'enabled')->where('erp_skus.is_sale_item', true)
            ->whereNotNull('erp_skus.sales_unit_id')->where('p.status', 'enabled');
        if (! empty($filters['product_id'])) $query->where('erp_skus.product_id', (int) $filters['product_id']);
        if (! empty($filters['category_id'])) {
            $categoryId = (int) $filters['category_id'];
            $query->whereIn('p.category_id', [$categoryId, ...app(ItemCategoryApplicationService::class)->descendantIds($categoryId, 'product')]);
        }
        foreach (preg_split('/\\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            $query->where(function (Builder $q) use ($token) {
                $like = '%'.$token.'%';
                $compact = '%'.preg_replace('/[\\s\\-_\/]+/u', '', mb_strtolower($token)).'%';
                $q->where('erp_skus.sku_code', 'like', $like)
                    ->orWhere('erp_skus.sku_name', 'like', $like)
                    ->orWhere('erp_skus.spec_text', 'like', $like)
                    ->orWhere('erp_skus.search_aliases', 'like', $like)
                    ->orWhere('erp_skus.search_keywords', 'like', $like)
                    ->orWhere('erp_skus.remark', 'like', $like)
                    ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(CONCAT_WS('', erp_skus.sku_code, erp_skus.sku_name, erp_skus.spec_text, erp_skus.search_aliases, erp_skus.search_keywords, erp_skus.remark)), ' ', ''), '-', ''), '_', ''), '/', '') LIKE ?", [$compact])
                    ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(CONCAT_WS('', p.product_code, p.product_name, p.model, p.search_aliases, p.search_keywords, erp_skus.sku_code, erp_skus.sku_name, erp_skus.spec_text, erp_skus.search_aliases, erp_skus.search_keywords)), ' ', ''), '-', ''), '_', ''), '/', '') LIKE ?", [$compact])
                    ->orWhere('p.product_code', 'like', $like)
                    ->orWhere('p.product_name', 'like', $like)
                    ->orWhere('p.model', 'like', $like)
                    ->orWhere('p.search_aliases', 'like', $like)
                    ->orWhere('p.search_keywords', 'like', $like)
                    ->orWhere('p.description', 'like', $like)
                    ->orWhere('p.remark', 'like', $like)
                    ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(LOWER(CONCAT_WS('', p.product_code, p.product_name, p.model, p.search_aliases, p.search_keywords, p.description, p.remark)), ' ', ''), '-', ''), '_', ''), '/', '') LIKE ?", [$compact]);
            });
        }
        $page = $query->orderBy('erp_skus.sku_code')->paginate($perPage);
        $itemIds = $page->getCollection()->flatMap(fn (Sku $sku) => $sku->itemRelations->pluck('item_id'))->filter()->unique();
        $availability = $availabilityService->availableBaseQuantities($itemIds->all());
        $page->getCollection()->transform(function (Sku $sku) use ($availability, $conversions) {
            $lineType = $this->normalizeLineType(null, null, $sku, $sku->product);
            $sku->itemRelations->each(function ($relation): void {
                $relation->item?->setAttribute('is_purchase_fulfilled', $relation->item->isPurchaseFulfilledItem());
            });
            $relations = $sku->itemRelations->filter(fn ($relation) => $relation->status === 'active'
                && $relation->is_primary && $relation->item?->status === 'enabled');
            $relation = $relations->count() === 1 ? $relations->first() : null;
            $factor = $relation && (float) $relation->qty > 0 ? (float) $relation->qty : null;
            $baseUnit = $conversions->canonicalUnit($relation?->item?->unit);
            $sku->setAttribute('available_stock', $this->availableSalesQuantity($availability, $relation?->item_id, $factor));
            $sku->setAttribute('fulfillment_factor_preview', $factor);
            $sku->setAttribute('item_base_unit_name_preview', $baseUnit?->unit_name);
            $sku->setAttribute('default_fulfillment_relation_id', $factor !== null ? (int) $relation->id : null);
            $sku->setAttribute('default_item_id', $factor !== null ? (int) $relation->item_id : null);
            $sku->setAttribute('default_item_name', $factor !== null ? $relation->item?->item_name : null);
            $sku->setAttribute('default_item_code', $factor !== null ? $relation->item?->item_code : null);
            $sku->setAttribute('is_purchase_fulfilled', $factor !== null && $relation->item->isPurchaseFulfilledItem());
            $sku->setAttribute('default_price', $sku->sale_price === null ? null : (float) $sku->sale_price);
            $sku->setAttribute('default_tax_rate', (float) ($sku->default_tax_rate ?? 0));
            $sku->setAttribute('default_price_tax_mode', $sku->default_price_tax_mode ?: 'tax_inclusive');
            $sku->setAttribute('default_fulfillment_method', $lineType === 'deduction' ? 'no_delivery' : (in_array($lineType, ['service', 'no_delivery'], true) ? $lineType : 'auto'));
            // 销售行继承服务商品类型；数组投影避免被 SKU 的全局 line_type accessor 改回旧值。
            return [...$sku->toArray(), 'line_type' => $lineType];
        });
        $options = app(SalesOrderOptionService::class)->forSkus($page->getCollection());
        $page->getCollection()->transform(fn (array $row) => [
            ...$row, ...$options[$row['id']],
            'electric_mode' => $options[$row['id']]['product_electric_mode'],
            'need_pump_mode' => $options[$row['id']]['product_need_pump_mode'],
        ]);
        return response()->json($page);
    }

    public function previewBomOptions(Request $request, SalesOrderOptionService $options): JsonResponse
    {
        app(\App\Services\Erp\MasterDataAccessService::class)->authorizeRead($request, 'skus');
        $input = $request->validate([
            'order_id' => 'nullable|integer|min:1|required_with:line_id',
            'line_id' => 'nullable|integer|min:1',
            'sku_id' => 'required|integer|min:1',
            'selected_options' => 'present|array',
            'selected_options.*' => 'required|string|max:100',
        ]);
        $line = null;
        if (!empty($input['order_id'])) {
            // 与编辑页共用权限、数据范围和代开判断。只读试算不持写锁，不接受外部指定的物料或 BOM。
            $query = SalesOrder::query()->whereKey($input['order_id']);
            $this->applySalesOrderVisibility($query, $request);
            $order = $query->firstOrFail();
            abort_unless($this->orderAllowedActions($request, $order)['edit'], 403, '当前订单不可编辑。');
            if (!empty($input['line_id'])) {
                $line = $order->lines->firstWhere('id', $input['line_id']);
                abort_unless($line && (int) $line->sku_id === (int) $input['sku_id'], 422, '商品行已变化，请刷新后重试。');
            }
        } else {
            $this->abortUnlessPermission($request, 'sales_order.create');
        }
        return response()->json(['diffs' => $options->previewMaterialChanges((int) $input['sku_id'], $input['selected_options'], $line)]);
    }

    private function availableSalesQuantity(array $availability, ?int $itemId, ?float $factor): ?float
    {
        if (!$itemId || $factor === null || $factor <= 0) return null;
        return floor(((float) ($availability[$itemId] ?? 0) / $factor) * 100000000) / 100000000;
    }

    public function destroyDraft(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.delete_draft');
        $order = SalesOrder::findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order);
        app(SalesOrderDraftService::class)->delete($order, $this->operatorName($request), app(AuthContextService::class)->currentUser($request));

        return response()->json(['message' => '销售订单草稿已删除']);
    }

    public function submitDraftConfirmation(Request $request, int $id)
    {
        // 一步确认：检查 + 正式确认合并为一个动作、一个权限；检查未通过时不改任何状态。
        $this->abortUnlessAnyPermission($request, ['sales_order.submit_confirmation', 'sales_order.formal_confirm']);
        $order = SalesOrder::findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order);
        $service = app(SalesOrderDraftService::class);
        $result = $service->precheckConfirmation($order);
        if (!$result['passed']) {
            $result['message'] = '确认前检查未通过，请按下列提示处理后重新确认。';
            // 列表打开后订单可能已变更，不能沿用旧行的编辑权限。
            $result['can_edit'] = $this->orderAllowedActions($request, $order)['edit_draft'];
            // 检查未通过属于业务校验失败，返回 422；data.checks 保留逐项结果供页面展示。
            return response()->json([
                'message' => collect($result['checks'])->firstWhere('status', 'blocked')['message'] ?? $result['message'],
                'data' => $result,
            ], 422);
        }

        // 正式确认会按锁定后的 SKU 主关联复核选配。若此时物料已换绑，连同待确认状态一起回滚，草稿可继续修改。
        $confirmed = DB::transaction(function () use ($order, $service, $request, $id) {
            if ($order->confirm_status !== 'pending_confirmation') {
                $service->submitForConfirmation($order, $this->operatorName($request), app(AuthContextService::class)->currentUser($request));
            }
            return $this->performFormalConfirm($request, $id);
        }, 5);
        $confirmed->setAttribute('allowed_actions', $this->orderAllowedActions($request, $confirmed));
        $result['order'] = $confirmed;
        $result['confirmed'] = true;
        $result['message'] = self::ORDER_CONFIRMED_MESSAGE;

        return response()->json([
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function opportunityAttachments(Request $request, SalesOrderOpportunityAttachmentService $service)
    {
        $actor = app(AuthContextService::class)->currentUser($request) ?? abort(401, '未登录或登录已过期');
        return response()->json($service->candidates($request->query(), $actor));
    }

    public function opportunityAttachmentFile(Request $request, int $crmAttachmentId, SalesOrderOpportunityAttachmentService $service)
    {
        $actor = app(AuthContextService::class)->currentUser($request) ?? abort(401, '未登录或登录已过期');
        return $service->streamCandidate($crmAttachmentId, $request->query(), $actor, $request->boolean('inline'));
    }

    public function importOpportunityAttachments(Request $request, SalesOrderOpportunityAttachmentService $service)
    {
        $actor = app(AuthContextService::class)->currentUser($request) ?? abort(401, '未登录或登录已过期');
        $attachments = $service->import($request->all(), $actor, $this->assertAttachmentFileAllowed(...),
            function (SalesOrder $order, SalesOrderAttachment $attachment) {
                $this->log($order->id, null, 'attachment_added', $order->order_status, $order->order_status,
                    '已确认订单从商机引用附件：'.$attachment->original_name.'（上传人：'.$attachment->uploaded_by.'）',
                    ['attachment_id' => $attachment->id, 'attachment_type' => $attachment->attachment_type,
                        'source_crm_attachment_id' => $attachment->metadata['crm_attachment_id']]);
            });
        return response()->json([
            'message' => '商机资料已加入合同附件',
            'data' => array_map(fn ($attachment) => $this->attachmentPayload($request, $attachment), $attachments),
        ], 201);
    }

    public function uploadDraftAttachment(Request $request)
    {
        $actor = $this->abortUnlessPermission($request, 'sales_order.upload_attachment');
        $maxMB = SalesOrderAttachmentService::policy()['max_size_mb'];
        $payload = $request->validate([
            'file' => 'required|file|max:'.($maxMB * 1024),
            'attachment_scope' => ['required', Rule::in(['order', 'line'])],
            'attachment_type' => ['required', Rule::in(array_keys(self::ATTACHMENT_LABELS))],
            'sales_order_id' => 'nullable|integer|exists:erp_sales_orders,id',
            'sales_order_line_id' => 'nullable|integer|exists:erp_sales_order_lines,id',
            'draft_token' => 'nullable|string|max:120',
            'line_uuid' => 'nullable|string|max:80',
            'replaced_attachment_id' => 'nullable|integer|exists:erp_sales_order_attachments,id',
        ], ['file.max' => "单个附件不能超过 {$maxMB} MB"]);
        abort_if(
            $payload['attachment_scope'] === 'line'
            && empty($payload['sales_order_line_id'])
            && (empty($payload['draft_token']) || empty($payload['line_uuid'])),
            422,
            '订单行附件必须关联订单行或草稿行'
        );

        abort_if($payload['attachment_scope'] === 'order' && (!empty($payload['sales_order_line_id']) || !empty($payload['line_uuid'])),
            422, '订单级附件不能关联订单行。');
        abort_if($payload['attachment_scope'] === 'line' && !empty($payload['sales_order_id']) && empty($payload['sales_order_line_id']),
            422, '请指定当前订单的明细行。');

        $file = $payload['file'];
        abort_if(!$file->getSize(), 422, '不能上传空文件。');
        $this->assertAttachmentFileAllowed($file->getRealPath(), $file->getClientOriginalName(), $payload['attachment_type']);
        unset($payload['file']);
        // 上传服务先写私有文件，随后在短事务中复核并登记，避免网络传输占用业务锁。
        $attachment = app(SalesOrderAttachmentService::class)->upload($file, $payload, $actor);

        return response()->json([
            'message' => '附件已上传',
            'data' => $this->attachmentPayload($request, $attachment),
        ], 201);
    }

    public function deleteDraftAttachment(Request $request, int $id)
    {
        $actor = $this->abortUnlessPermission($request, 'sales_order.delete_attachment');
        app(SalesOrderAttachmentService::class)->deleteDraft($id, $actor);

        return response()->json(['message' => '附件已移除', 'data' => ['id' => $id]]);
    }

    public function previewAttachment(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.view_attachment');
        $attachment = $this->visibleAttachment($request, $id);
        return SalesOrderAttachmentService::response($attachment, true, requirePreview: true);
    }

    public function downloadAttachment(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.view_attachment');
        return SalesOrderAttachmentService::response($this->visibleAttachment($request, $id), false);
    }

    public function downloadWorkshopAttachment(Request $request, int $id, WorkshopReferenceService $references)
    {
        abort_unless($request->integer('actor') > 0 && $request->integer('actor') === $request->attributes->get('erp_legacy_id'), 403);
        // 签名只证明签发时的单据范围。下载时仍须有能读取生产资料的权限，撤权不能等签名过期。
        $this->abortUnlessAnyPermission($request, [
            'production.work_order.view', 'production.work_order.edit', 'production.task.view', 'production.task.execute',
            'production.tech.manage', 'sales_order.shipment.packing.view', 'sales_order.shipment.packing.execute',
            'sales_order.shipment.packing.quality', 'sales_order.shipment.view', 'sales_order.shipment.post',
            'sales_order.shipment.dispatch', 'inventory.outbound.execute', self::PRODUCTION_CONFIRM_ACTION, 'sales_order.view_attachment',
        ]);
        $attachment = $references->salesAttachment($id, $request->integer('order'), $request->integer('line'));
        return SalesOrderAttachmentService::response($attachment, false);
    }

    public function previewConfirmedDrawing(Request $request, int $id, int $lineId, int $requestRevisionId)
    {
        return $this->confirmedDrawingFile($request, $id, $lineId, $requestRevisionId, true);
    }

    public function downloadConfirmedDrawing(Request $request, int $id, int $lineId, int $requestRevisionId)
    {
        return $this->confirmedDrawingFile($request, $id, $lineId, $requestRevisionId, false);
    }

    private function confirmedDrawingFile(Request $request, int $id, int $lineId, int $requestRevisionId, bool $preview)
    {
        $this->abortUnlessPermission($request, 'sales_order.view');
        $this->abortUnlessPermission($request, 'sales_order.view_attachment');
        $order = SalesOrder::query()->findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order, true);
        $line = SalesOrderLine::query()->where('sales_order_id', $id)->findOrFail($lineId);
        $frozen = collect((array) data_get($line->drawing_snapshot, 'confirmed_versions', []))
            ->first(fn ($version) => (int) ($version['request_revision_id'] ?? 0) === $requestRevisionId);
        abort_unless($frozen && !empty($frozen['confirmed_at']), 404, '该订单明细未关联此客户确认版本。');
        // 下载只认本行冻结的不可变版本，不追来源商机现在可见的文件或最新图纸。
        $revision = \App\Models\Erp\TechnicalDrawingRevision::query()->findOrFail((int) $frozen['revision_id']);
        $params = $request->validate(['file_id' => 'nullable|integer|min:0']);
        $file = app(\App\Services\Erp\TechnicalDrawingApplicationService::class)->revisionFile(
            $revision, isset($params['file_id']) ? (int) $params['file_id'] : null, $frozen
        );
        if ($preview) abort_unless(in_array($file['mime_type'], ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true), 422, '此图纸格式请下载后查看。');
        $disk = Storage::disk($file['storage_disk']);
        abort_unless($disk->exists($file['storage_path']), 404, '图纸文件不存在。');
        return $disk->response($file['storage_path'], $file['original_name'],
            ['Content-Type' => $file['mime_type'] ?: 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'], $preview ? 'inline' : 'attachment');
    }

    private function visibleAttachment(Request $request, int $id): SalesOrderAttachment
    {
        $attachment = SalesOrderAttachment::where('status', 'active')->findOrFail($id);
        $orderId = $attachment->sales_order_id ?: optional($attachment->line)->sales_order_id;
        if ($orderId) {
            $order = SalesOrder::findOrFail($orderId);
            $this->abortUnlessOrderVisible($request, $order, true);
        } else {
            $user = app(AuthContextService::class)->currentUser($request);
            abort_unless(
                $user && (
                    (int) $attachment->uploaded_by_legacy_id === (int) $user->legacy_id
                    || app(AuthContextService::class)->isSuperAdmin($user)
                ),
                403,
                '无权访问该临时附件'
            );
        }
        return $attachment;
    }

    public function orders(Request $request)
    {
        $user = $this->abortUnlessPermission($request, 'sales_order.view');
        $query = SalesOrder::query();
        $visibility = app(SalesOrderVisibilityService::class);
        $visibility->apply($query, $user, true);
        $counts = $this->orderStageCounts(clone $query);
        $query->with([
            'lines.product', 'lines.sku', 'lines.item',
            'fulfillments' => fn ($fulfillments) => $fulfillments
                ->where('demand_status', 'confirmed')
                ->whereIn('fulfillment_type', SalesOrderFulfillmentPolicy::TYPES),
        ])
            ->latest('created_at')->orderByDesc('id');
        $keyword = trim((string) $request->input('keyword'));
        if ($keyword !== '') {
            $query->where(function (Builder $q) use ($keyword) {
                $q->where('sales_order_no', 'like', "%{$keyword}%")
                    ->orWhere('origin_order_no', 'like', "%{$keyword}%")
                    ->orWhere('external_order_no', 'like', "%{$keyword}%")
                    ->orWhere('customer_name', 'like', "%{$keyword}%")
                    ->orWhere('customer_phone', 'like', "%{$keyword}%")
                    ->orWhereHas('lines', function (Builder $line) use ($keyword) {
                        $line->where('product_name', 'like', "%{$keyword}%")
                            ->orWhere('sku_name', 'like', "%{$keyword}%")
                            ->orWhere('item_name', 'like', "%{$keyword}%");
                    });
            });
        }
        if ($request->filled('order_status')) $query->where('order_status', $request->input('order_status'));
        if ($request->filled('fulfillment_status')) $query->where('fulfillment_status', $request->input('fulfillment_status'));
        if ($request->filled('production_confirm_status')) $query->where('production_confirm_status', $request->input('production_confirm_status'));
        // 阶段页签：草稿；待生产确认（已确认订单中尚未完成生产确认的，即销售核实期）。
        $stage = (string) $request->input('stage');
        if ($stage === 'draft') $query->where('order_status', 'draft');
        if ($stage === 'pending_production') $query->where('order_status', 'confirmed')->whereIn('production_confirm_status', ['pending', 'blocked']);
        // 已交付：含交付完成后自动完结（closed）的订单，与页签计数口径一致。
        if ($stage === 'fulfilled') $query->whereIn('order_status', ['confirmed', 'closed'])->where('fulfillment_status', 'fulfilled');

        // 页签数不含搜索条件。只有筛选与页签完全相同时才可复用，pending/partial 不是列表阶段。
        $total = null;
        if ($keyword === '' && !$request->anyFilled(['order_status', 'fulfillment_status', 'production_confirm_status'])) {
            $total = in_array($stage, ['draft', 'pending_production', 'fulfilled'], true) ? $counts[$stage] : $counts['all'];
        }
        $page = $query->paginate($this->perPage($request), total: $total);
        app(\App\Services\Erp\SalesTradePlatformService::class)->decorate($page->getCollection());
        $this->decorateOrderPeople($page->getCollection());
        // 共享记录只能查看；对当页非历史单一次性按不含共享的范围求交，代开事实仍独立复核。
        $ids = $page->getCollection()->reject(fn (SalesOrder $order) => $order->isLegacyHistory())->modelKeys();
        $writableIds = [];
        if ($ids) {
            $writable = SalesOrder::query()->whereKey($ids);
            $visibility->apply($writable, $user);
            $writableIds = array_flip($writable->pluck('id')->all());
        }
        $page->getCollection()->transform(function (SalesOrder $order) use ($request, $user, $writableIds) {
            $order->setAttribute('allowed_actions', $this->orderAllowedActions($request, $order, listUser: $user, writableIds: $writableIds));
            $order->setAttribute('priority_label', SalesOrderPriorityService::label((int) $order->priority));
            $this->decorateFulfillmentComposition($order);
            $this->decorateCancellation($request, $order);
            return $order;
        });
        $payload = $page->toArray();
        $payload['stage_counts'] = $counts;
        return response()->json($payload);
    }

    public function productionOrderConfirmations(Request $request): JsonResponse
    {
        $this->abortUnlessPermission($request, self::PRODUCTION_CONFIRM_MENU);
        $filters = $request->validate([
            'tab' => 'nullable|in:pending,blocked,confirmed,all',
            'keyword' => 'nullable|string|max:200',
            'priority' => ['nullable', 'integer', Rule::in(array_keys(SalesOrderPriorityService::LABELS))],
            'is_urgent' => 'nullable|boolean',
            'is_customized' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1',
        ]);

        // 生产岗位跨销售员接单，范围仅限当前业务中已生效的订单。历史口径与 isLegacyHistory 一致。
        $query = SalesOrder::query()->where('order_status', 'confirmed')
            ->where(fn (Builder $q) => $q->where('order_source', '!=', 'legacy')
                ->orWhereNull('order_source')->orWhereNull('legacy_order_id')->orWhere('legacy_order_id', '<=', 0));
        foreach (['priority', 'is_urgent'] as $field) {
            if (isset($filters[$field])) $query->where($field, $filters[$field]);
        }
        if (isset($filters['is_customized'])) {
            // 与销售表单的“包含定制”和 SalesOrderLine::isCustomized 保持一致，含历史特殊定制。
            if ($request->boolean('is_customized')) {
                $query->where(fn (Builder $q) => $q->where('is_customized', true)->orWhere('is_special_customized', true));
            } else {
                $query->where('is_customized', false)->where('is_special_customized', false);
            }
        }
        $keyword = trim($filters['keyword'] ?? '');
        if ($keyword !== '') {
            $like = "%{$keyword}%";
            $query->where(fn (Builder $q) => $q->where('sales_order_no', 'like', $like)
                ->orWhere('origin_order_no', 'like', $like)->orWhere('external_order_no', 'like', $like)
                ->orWhere('customer_name', 'like', $like)
                ->orWhereHas('lines', fn (Builder $line) => $line->where('product_name', 'like', $like)
                    ->orWhere('sku_name', 'like', $like)->orWhere('item_name', 'like', $like)));
        }

        // 先按共同筛选条件分组，页签和分页总数使用同一份统计。
        $counts = (clone $query)->selectRaw('production_confirm_status, COUNT(*) AS qty')
            ->groupBy('production_confirm_status')->pluck('qty', 'production_confirm_status');
        $tab = $filters['tab'] ?? 'pending';
        $totals = ['all' => $counts->sum()];
        foreach (['pending', 'blocked', 'confirmed'] as $status) {
            $totals[$status] = (int) $counts->get($status, 0);
        }
        if ($tab !== 'all') $query->where('production_confirm_status', $tab);
        if (in_array($tab, ['pending', 'blocked'], true)) {
            $query->orderByDesc('is_urgent')->orderBy('priority')
                ->orderByRaw('required_delivery_date IS NULL')->orderBy('required_delivery_date');
        }
        $page = $query->orderByDesc('confirmed_at')->orderByDesc('id')
            ->select(['id', 'sales_order_no', 'origin_order_no', 'external_order_no', 'channel_type_snapshot',
                'customer_name', 'sales_user_legacy_id', 'order_date', 'order_time', 'channel_ordered_at', 'created_at',
                'confirmed_at', 'required_delivery_date', 'total_amount', 'currency', 'priority', 'is_urgent', 'is_delay',
                'is_customized', 'is_special_customized', 'production_confirm_status',
                'fulfillment_status', 'remark'])
            ->addSelect(['work_orders_count' => MfgWorkOrder::query()->selectRaw('COUNT(*)')
                ->whereColumn('sales_order_id', 'erp_sales_orders.id')])
            ->with([
                'lines' => fn ($lines) => $lines->select(['sales_order_id', 'line_no', 'product_name', 'sku_name',
                    'order_qty', 'cancelled_qty', 'unit_name_snapshot', 'unit_price', 'amount_incl_tax', 'amount',
                    'line_type', 'is_customized', 'is_special_customized'])->orderBy('line_no'),
                'fulfillments' => fn ($rows) => $rows->where('demand_status', 'confirmed')
                    ->whereIn('fulfillment_type', SalesOrderFulfillmentPolicy::TYPES)
                    ->select(['sales_order_id', 'demand_status', 'fulfillment_type', 'sales_qty', 'fulfillment_qty']),
            ])->paginate(min(100, (int) ($filters['per_page'] ?? 10)), total: $totals[$tab]);
        $this->decorateOrderPeople($page->getCollection());
        foreach ($page as $order) {
            $this->decorateFulfillmentComposition($order);
            $order->priority_label = SalesOrderPriorityService::label($order->priority);
            $order->original_order_no = SalesTradePlatformService::originalOrderNumber($order);
            $order->is_customized = $order->is_customized || $order->is_special_customized;
            $order->makeHidden(['origin_order_no', 'external_order_no', 'channel_type_snapshot', 'sales_user_legacy_id', 'is_special_customized',
                'creator', 'is_legacy_history', 'fulfillments', 'fulfillment_composition', 'fulfillment_plan_status', 'fulfillment_plan_status_label']);
            foreach ($order->lines as $line) {
                $line->is_customized = $line->isCustomized();
                $line->amount_incl_tax ??= $line->amount;
                $line->makeHidden(['sales_order_id', 'cancelled_qty', 'amount', 'is_special_customized']);
            }
        }
        return response()->json($page->toArray() + ['counts' => $totals]);
    }

    /** 页签数量按当前用户可见订单全量统计，不受当前分页影响。 */
    private function orderStageCounts(Builder $visible): array
    {
        $counts = $visible->toBase()->selectRaw("COUNT(*) AS total,
            SUM(CASE WHEN order_status = 'draft' THEN 1 ELSE 0 END) AS draft,
            SUM(CASE WHEN order_status = 'confirmed' AND production_confirm_status IN ('pending', 'blocked') THEN 1 ELSE 0 END) AS pending_production,
            SUM(CASE WHEN order_status = 'confirmed' AND fulfillment_status = 'pending' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN order_status = 'confirmed' AND fulfillment_status = 'partial' THEN 1 ELSE 0 END) AS partial,
            SUM(CASE WHEN order_status IN ('confirmed', 'closed') AND fulfillment_status = 'fulfilled' THEN 1 ELSE 0 END) AS fulfilled")->first();
        return [
            'all' => (int) $counts->total, 'draft' => (int) $counts->draft,
            'pending_production' => (int) $counts->pending_production,
            'pending' => (int) $counts->pending, 'partial' => (int) $counts->partial, 'fulfilled' => (int) $counts->fulfilled,
        ];
    }

    public function options(Request $request)
    {
        $this->abortUnlessAnyPermission($request, ['sales_order.view', 'sales_order.create', 'sales_order.edit_draft']);
        $delegatedIds = app(CrmSalesDelegationService::class)->activeOwnerIds(app(AuthContextService::class)->currentUser($request));
        return response()->json([
            'delegated_sales_users' => $delegatedIds ? DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $delegatedIds)
                ->get(['legacy_id as id', 'nickname', 'username'])->map(fn ($user) => ['id' => (int) $user->id, 'nickname' => $user->nickname ?: $user->username]) : [],
            'pay_types' => PaymentMethod::query()
                ->where('status', 'enabled')
                ->where('available_for_sales', true)
                ->orderBy('sort')
                ->orderBy('id')
                ->get(['id', 'method_code as code', 'method_name as name']),
            'platforms' => app(\App\Services\Erp\SalesTradePlatformService::class)->options(),
            'carriers' => (! $request->has('include_carriers') || $request->boolean('include_carriers')) ? DB::table('erp_sales_order_deliveries')
                ->where('enabled', true)
                ->orderBy('sort')
                ->orderBy('legacy_id')
                ->get(['legacy_id as id', 'name', 'code', 'trade_type']) : [],
            'sales_channels' => SalesChannel::query()
                ->where('status', 'enabled')
                ->orderBy('sort')->orderBy('id')
                ->get(['id', 'channel_code', 'channel_name', 'channel_type', 'requires_external_order_no', 'default_funding_policy_code', 'is_default']),
            'funding_policies' => SalesFundingPolicy::query()
                ->where('status', 'enabled')
                ->orderByDesc('is_default')->orderBy('id')
                ->get(['id', 'policy_code', 'policy_name', 'policy_type', 'production_threshold_type', 'production_threshold_value', 'shipment_requires_full_payment', 'is_default']),
        ]);
    }

    public function progressTree(Request $request, int $id, SalesOrderProgressQueryService $progress)
    {
        [$order, $links] = $this->progressOrder($request, $id);
        return response()->json($progress->tree($order, $links));
    }

    public function progressUnits(Request $request, int $id, int $lineId, SalesOrderProgressQueryService $progress)
    {
        [$order, $links] = $this->progressOrder($request, $id);
        $filters = $request->validate(['keyword' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100', 'work_order_id' => 'nullable|integer|min:1', 'history' => 'nullable|boolean']);
        return response()->json($progress->units($order, $lineId, $filters, $links));
    }

    public function progressUnit(Request $request, int $id, int $lineId, string $unitId, SalesOrderProgressQueryService $progress)
    {
        [$order, $links, $attachments] = $this->progressOrder($request, $id);
        return response()->json(['data' => $progress->unit($order, $lineId, $unitId, $links, $attachments)]);
    }

    public function progressWorkOrder(Request $request, int $id, int $woId, SalesOrderProgressQueryService $progress)
    {
        [$order, $links, $attachments] = $this->progressOrder($request, $id);
        $data = $request->validate(['unit_id' => ['nullable', 'string', 'regex:/^(?:unit:)?[1-9][0-9]*$/'], 'history' => 'nullable|boolean']);
        return response()->json(['data' => $progress->workOrderView($order, $woId, $data['unit_id'] ?? null, $links, !empty($data['history']), $attachments)]);
    }

    private function progressOrder(Request $request, int $id): array
    {
        $this->abortUnlessPermission($request, 'sales_order.view');
        $query = SalesOrder::query();
        $this->applySalesOrderVisibility($query, $request, true);
        $order = $query->findOrFail($id);
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        $super = $auth->isSuperAdmin($user);
        $codes = $super ? [] : $auth->permissionCodes($user);
        return [$order, $super || in_array('production.work_order.view', $codes, true),
            $super || in_array('sales_order.view_attachment', $codes, true)];
    }

    public function show(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.view');
        $query = SalesOrder::with([
            'lines.product',
            'lines.sku',
            'lines.item',
            'lines.attachments' => fn ($query) => $query->where('status', 'active')->latest('id'),
            'attachments' => fn ($query) => $query->where('status', 'active')->where('attachment_scope', 'order')->latest('id'),
            'fulfillments.item',
            'fulfillments.warehouse',
            'fulfillments.location',
            'versions' => fn ($query) => $query->orderByDesc('version_no')->orderByDesc('id'),
            'logs' => fn ($query) => $query->orderByDesc('created_at')->orderByDesc('id'),
            'changeCandidates.approvals',
            'shipments.lines',
            'shipments.packages',
            'salesReturns',
            'crmOpportunityOrder',
        ]);
        $this->applySalesOrderVisibility($query, $request, true);
        $order = $query->findOrFail($id);
        $order->setAttribute('opportunity_id', $order->crmOpportunityOrder?->opportunity_id);
        if ($order->isLegacyHistory()) {
            $shipping = (array) data_get($order->legacy_payload, 'shipping', []);
            $order->setAttribute('legacy_shipping', [
                'carrier_name' => $shipping['carrier_name'] ?? null, 'tracking_no' => $shipping['tracking_no'] ?? null,
                'shipped_at' => $shipping['shipped_at'] ?? null,
                'images' => \App\Services\Erp\Sales\LegacyOrderHistoryQueryService::safeLinks((array) ($shipping['images'] ?? [])),
            ]);
            $order->makeHidden('legacy_payload');
            $order->lines->each(fn ($line) => $line->makeHidden(['commercial_snapshot', 'item_match_snapshot']));
        } else {
            $this->decorateOrderLineHints($order);
        }
        $this->decorateOrderPeople([$order]);
        $order->setAttribute('share_users', array_values(app(ErpUserProjectionService::class)->many(explode(',', (string) $order->share_user))));
        $paymentMethodName = data_get($order->payment_method_snapshot, 'method_name')
            ?: ($order->payment_method_id ? PaymentMethod::query()->whereKey($order->payment_method_id)->value('method_name') : null)
            ?: $order->pay_type;
        $order->setAttribute('payment_method_name', $paymentMethodName);
        app(\App\Services\Erp\SalesTradePlatformService::class)->decorate([$order]);
        $protectedLineQuantities = SalesOrderFulfillmentPolicy::protectedLineQuantities($order);
        $order->lines->each(function ($line) use ($protectedLineQuantities, $order): void {
            $line->setAttribute('system_item', $this->orderLineItemProjection($line, $order->isLegacyHistory()));
            $line->setAttribute('is_purchase_fulfilled', SalesOrderFulfillmentPolicy::isPurchaseLine($line));
            $line->setAttribute('edit_protected_qty', ($protectedLineQuantities[$line->id] ?? 0) + (float) $line->cancelled_qty);
        });
        $this->decorateFulfillmentComposition($order);
        $this->decorateCancellation($request, $order);
        $changeEligibility = app(SalesOrderEditImpactService::class)->eligibility($order);
        $allowedActions = $this->orderAllowedActions($request, $order, $changeEligibility);
        $order->setAttribute('allowed_actions', $allowedActions);
        $order->setAttribute('priority_label', SalesOrderPriorityService::label((int) $order->priority));
        $order->setAttribute('change_eligibility', $changeEligibility);
        $order->setAttribute('pending_change_candidate', $order->changeCandidates->firstWhere('candidate_status', 'PENDING_APPROVAL'));
        $candidateIds = $order->changeCandidates->pluck('id');
        $approvalTasks = $candidateIds->isEmpty() ? collect() : ApprovalTask::query()
            ->with('nodes')
            ->where('business_type', 'SALES_ORDER_CHANGE')
            ->whereIn('business_id', $candidateIds)
            ->latest('id')->get()->unique('business_id')->keyBy('business_id');
        $order->changeCandidates->each(function (SalesOrderChangeCandidate $candidate) use ($approvalTasks): void {
            $candidate->setAttribute('approval_task', $approvalTasks->get($candidate->id));
        });
        $approvalTask = $approvalTasks->first();
        $order->setAttribute('approval_task', $approvalTask);
        $order->attachments->each(fn (SalesOrderAttachment $attachment) => $this->decorateAttachment($attachment, $allowedActions));
        $order->lines->each(function ($line) use ($allowedActions): void {
            $line->attachments->each(fn (SalesOrderAttachment $attachment) => $this->decorateAttachment($attachment, $allowedActions));
        });
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        $permissions = $user ? $auth->permissionCodes($user) : [];
        $superAdmin = $user ? $auth->isSuperAdmin($user) : false;
        $order->setAttribute('funding_status', app(SalesOrderFundingGateService::class)
            ->statusForPermissions($order, $permissions, $superAdmin));
        $quantities = app(SalesOrderInventoryLockService::class)->projection($order, true);
        if ($order->isLegacyHistory()) {
            // 历史实发数来自旧订单行，不通过新库锁库、发货单或生产记录推算。
            $quantities['lines'] = $order->lines->map(fn ($line) => [
                'sales_order_line_id' => $line->id,
                'requires_delivery' => $line->line_type === 'physical',
                'shipped_qty' => $line->shipped_qty,
                'pending_fulfillment_qty' => 0,
            ])->values();
        }
        $order->setAttribute('fulfillment_quantities', $quantities);
        if ($superAdmin || in_array('aftersales.view', $permissions, true)) {
            $order->setAttribute('aftersales_open_count', (int) \App\Models\Erp\AftersalesCase::query()
                ->where('sales_order_id', $order->id)->whereIn('status', ['pending', 'processing', 'ready_to_close'])->count());
        }
        // 实际快递公司和运单号在每次发货时填写，一张订单可分多次、多个快递；订单上的“客户指定物流”只是预填值。
        $shipmentNos = $order->shipments->pluck('shipment_no', 'id');
        $order->setAttribute('dispatch_records', ShipmentDispatch::query()->whereIn('shipment_id', $shipmentNos->keys())
            ->orderByDesc('dispatched_at')->orderByDesc('id')->get()
            ->map(fn (ShipmentDispatch $dispatch) => [
                'id' => (int) $dispatch->id, 'dispatch_no' => $dispatch->dispatch_no, 'shipment_id' => (int) $dispatch->shipment_id,
                'shipment_no' => $shipmentNos->get($dispatch->shipment_id), 'delivery_mode' => $dispatch->delivery_mode,
                'carrier_name' => $dispatch->carrier_name, 'tracking_no' => $dispatch->tracking_no,
                'package_count' => count($dispatch->package_ids ?: []), 'operator_name' => $dispatch->operator_name,
                'dispatched_at' => $dispatch->dispatched_at?->toDateTimeString(),
            ])->values()->all());
        $payload = $order->toArray();
        // 订单共享权不会自动授予客户档案读取权，实时地址簿也不进入历史快照。
        if ($user && $order->customer_id && ($customer = SalesCustomer::find($order->customer_id))) {
            $payload += app(SalesCustomerOrderDetailsService::class)->addressOptions($customer, $user);
        }
        // 编辑和详情共用此响应。只在返回时补齐老单整版文件，避免打开旧订单再保存时遗漏文件。
        $versions = SalesOrderConfirmedDrawingService::frozenVersionsByLine($order->lines);
        foreach ($payload['lines'] as $index => $line) {
            if (!empty($versions[$line['id']])) {
                $payload['lines'][$index]['drawing_snapshot']['confirmed_versions'] = $versions[$line['id']];
            }
        }
        return response()->json($payload);
    }

    private function decorateOrderLineHints(SalesOrder $order): void
    {
        $lines = $order->lines;
        $itemIds = $lines->pluck('item_id')->filter()->unique()->all();
        $availability = app(InventoryAvailabilityService::class)->availableBaseQuantities($itemIds);
        app(SalesOrderOptionService::class)->decorateLines($lines);

        // 只有缺少有效快照的行才回查当前主关联。SKU 换绑后不能拿新物料的比例折算原行库存。
        $skuIds = $lines->filter(fn ($line) => (float) $line->fulfillment_factor_snapshot <= 0 && $line->item?->status === 'enabled')
            ->pluck('sku_id')->filter()->unique()->all();
        $relations = $skuIds ? SkuItemRelation::query()->whereIn('sku_id', $skuIds)
            ->where('status', 'active')->where('is_primary', true)
            ->get(['sku_id', 'item_id', 'qty'])->keyBy('sku_id') : collect();

        foreach ($lines as $line) {
            $factor = (float) $line->fulfillment_factor_snapshot;
            $relation = $relations->get($line->sku_id);
            if ($factor <= 0 && $relation && (int) $relation->item_id === (int) $line->item_id) {
                $factor = (float) $relation->qty;
            }
            $line->setAttribute('available_stock_hint', $this->availableSalesQuantity($availability, $line->item_id, $factor));
            $line->setAttribute('reference_price_hint', $line->sku?->sale_price !== null ? (float) $line->sku->sale_price : null);
        }
    }

    public function legacyHistory(Request $request, int $id, \App\Services\Erp\Sales\LegacyOrderHistoryQueryService $history)
    {
        $this->abortUnlessPermission($request, 'sales_order.view');
        $this->abortUnlessPermission($request, 'production.work_order.view');
        $order = SalesOrder::findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order, true);
        $filters = $request->validate([
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100',
            'legacy_work_order_id' => 'nullable|integer|min:1',
        ]);
        return response()->json($history->history($order, $filters));
    }

    /** 兼容旧入口：对已处于待确认状态的订单执行正式确认；新流程请用 orders/{id}/confirm 一步确认。 */
    public function confirm(Request $request, int $id)
    {
        $this->abortUnlessAnyPermission($request, ['sales_order.submit_confirmation', 'sales_order.formal_confirm']);
        $confirmed = $this->performFormalConfirm($request, $id);
        $confirmed->setAttribute('allowed_actions', $this->orderAllowedActions($request, $confirmed));
        return response()->json([
            'message' => self::ORDER_CONFIRMED_MESSAGE,
            'data' => $confirmed,
        ]);
    }

    private function performFormalConfirm(Request $request, int $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $order = SalesOrder::with(['lines.sku', 'lines.item'])->lockForUpdate()->findOrFail($id);
            // 代建者的确认权限随草稿状态结束；等待并发确认后必须按锁内状态重新裁定。
            $this->abortUnlessOrderVisible($request, $order);
            // 订单确认只锁定单位换算并进入“待生产确认”，由生产端核实后生成备货、生产需求和工单。
            $isReplay = $order->order_status === 'confirmed';
            if ($isReplay) return $order->fresh(['lines', 'fulfillments']);
            abort_if($order->confirm_status !== 'pending_confirmation', 422, '请先完成确认前检查');
            abort_if($order->order_status !== 'draft', 422, '只有草稿状态的销售订单可以提交确认');
            abort_if($order->lines->isEmpty(), 422, '销售订单至少需要一行明细');
            SalesOrderFulfillmentPolicy::assertConfirmationRequirements($order);
            abort_if(round((float) $order->lines->sum(fn ($l) => (float) ($l->amount_incl_tax ?? $l->amount)) + (float) $order->freight_amount, 2) < 0, 422, '扣减项（红包、优惠）合计不能超过商品金额，订单金额不能小于 0');
            foreach ($order->lines as $line) {
                $priceProblem = SalesOrderFulfillmentPolicy::priceMessage($line->line_type, $line->unit_price, $line->line_no);
                abort_if($priceProblem !== null, 422, '提交确认前，'.$priceProblem);
            }
            $operator = app(AuthContextService::class)->currentUser($request);
            abort_unless($operator, 401, '请先登录 ERP');
            return app(\App\Services\Erp\SalesOrderFulfillmentApplicationService::class)
                ->confirmOrder($order->id, $this->operatorName($request), $operator);
        }, 5);
    }

    private function hasGlobalProductionScope(SalesOrder $order, array $permissions): bool
    {
        // 超管的 permissionCodes 已包含全部启用权限。只有生产菜单能扩大范围，销售确认按钮不能。
        return $order->order_status === 'confirmed' && !$order->isLegacyHistory()
            && in_array(self::PRODUCTION_CONFIRM_MENU, $permissions, true);
    }

    private function assertProductionDraftVisible(SalesOrder $order, array $permissions, object $user): void
    {
        // 生产主管兼任部门负责人时会合并得到销售查看权和 all 范围，不能据此读取他人的草稿或工序备注。
        abort_if($order->order_status === 'draft' && in_array(self::PRODUCTION_CONFIRM_MENU, $permissions, true)
            && !app(AuthContextService::class)->isSuperAdmin($user) && (int) $order->sales_user_legacy_id !== (int) $user->legacy_id,
            403, '无权访问该销售草稿');
    }

    /** 预览只计算可写性，选料和提交必须强制校验。已成功命令的重试由服务按命令号裁定。 */
    private function canWriteProductionConfirmation(Request $request, SalesOrder $order, object $user, bool $enforce): bool
    {
        $permissions = app(AuthContextService::class)->permissionCodes($user);
        $order->assertCurrentBusiness();
        if (!in_array(self::PRODUCTION_CONFIRM_ACTION, $permissions, true)) {
            abort_if($enforce, 403, '无按钮权限：'.self::PRODUCTION_CONFIRM_ACTION);
            return false;
        }
        if ($order->order_status !== 'confirmed') {
            abort_if($enforce, 422, '订单确认后才能做生产确认');
            return false;
        }
        if ($this->hasGlobalProductionScope($order, $permissions)) return true;

        $visibility = app(SalesOrderVisibilityService::class);
        if ($enforce) {
            // 选料也是写入准备，GET 不能依赖普通订单守卫中仅对非安全方法执行的代班校验。
            $this->abortUnlessOrderVisible($request, $order, false);
            $visibility->assertWritable($order, $user);
            return true;
        }
        $writable = SalesOrder::query()->whereKey($order->id);
        $visibility->apply($writable, $user, false);
        return $writable->exists() && $visibility->delegationAccess($order, $user)['writable'];
    }

    public function productionConfirmationPreview(Request $request, int $id)
    {
        $permissions = $this->abortUnlessAnyPermission($request, [self::PRODUCTION_CONFIRM_MENU, self::PRODUCTION_CONFIRM_ACTION, 'sales_order.view']);
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        $order = SalesOrder::findOrFail($id);
        if (!$this->hasGlobalProductionScope($order, $permissions)) {
            if ($order->order_status !== 'confirmed') {
                abort_unless(in_array('sales_order.view', $permissions, true), 403, '无权访问该销售订单');
            }
            $this->abortUnlessOrderVisible($request, $order, true);
            $this->assertProductionDraftVisible($order, $permissions, $user);
        }
        $canConfirm = $this->canWriteProductionConfirmation($request, $order, $user, enforce: false);
        $preview = app(\App\Services\Erp\SalesOrderFulfillmentApplicationService::class)->preview($order);
        $preview['can_confirm'] = $canConfirm;
        // 仅对本人、本单、当前可办理范围核对原命令。分批确认后订单仍可能 pending，不能按订单版本猜测写入结果。
        $commandId = $request->input('client_command_id');
        if ($canConfirm && is_string($commandId) && $commandId !== '' && strlen($commandId) <= 120) {
            $preview['confirmed_command_id'] = \App\Models\Erp\SalesOrderCommand::query()
                ->where('sales_order_id', $order->id)->where('initiated_by_legacy_id', $user->legacy_id)
                ->where('command_type', 'confirm_production')->where('client_command_id', $commandId)
                ->where('status', 'succeeded')->value('client_command_id');
        }
        if ($canConfirm) {
            $preview['production_files'] = app(WorkshopReferenceService::class)
                ->salesFilesByLine($order->lines->filter(fn ($line) => $line->isCustomized()));
        }
        $this->decorateOrderPeople([$preview['order']]);
        // 确认页顶部显示“开工够不够 / 发货还差多少”。
        try {
            $preview['funding_status'] = $user ? app(SalesOrderFundingGateService::class)->statusForPermissions($order, $permissions, $auth->isSuperAdmin($user)) : null;
        } catch (\Throwable) {
            $preview['funding_status'] = null;
        }
        $preview['work_orders'] = app(\App\Services\Erp\Manufacturing\WorkOrderQueryService::class)->forSalesOrder($order->id, false, includeHierarchy: false);
        // 双端共用同一份排产投影，跨归属或共享预览均不随订单模型带出客户通讯录、地址和原始快照。
        $preview['order']->setVisible([
            'id', 'sales_order_no', 'customer_name', 'order_status', 'production_confirm_status', 'business_version',
            'order_date', 'order_time', 'channel_ordered_at', 'created_at', 'required_delivery_date', 'confirmed_at',
            'sales_user', 'sales_user_legacy_id', 'creator', 'created_by_legacy_id', 'is_urgent', 'priority',
            'total_amount', 'currency', 'fulfillment_status', 'fulfillment_plan_status', 'fulfillment_plan_status_label',
            'fulfillment_composition', 'fulfillment_composition_label',
        ]);
        return response()->json($preview);
    }

    public function productionBomMaterials(Request $request, int $id, \App\Services\Erp\SalesProductionBomService $service)
    {
        $user = $this->abortUnlessPermission($request, self::PRODUCTION_CONFIRM_ACTION);
        $order = SalesOrder::findOrFail($id);
        $this->canWriteProductionConfirmation($request, $order, $user, enforce: true);
        abort_unless(in_array($order->production_confirm_status, ['pending', 'blocked'], true),
            422, '当前订单不可调整本单生产 BOM。');
        $input = $request->validate([
            'sales_order_line_id' => 'required|integer|min:1',
            'mode' => 'nullable|in:replace,add',
            'bom_revision' => 'required_unless:mode,add|nullable|string|regex:/^[a-f0-9]{64}$/',
            'position_key' => 'required_unless:mode,add|nullable|string|max:512',
            'keyword' => 'nullable|string|max:160',
            'category_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $line = $order->lines()->with('item')->findOrFail($input['sales_order_line_id']);
        return response()->json($service->candidates($line, $input));
    }

    public function lockInventory(Request $request, int $id, SalesOrderInventoryLockService $service)
    {
        $this->abortUnlessPermission($request, 'sales_order.inventory_lock');
        $order = SalesOrder::findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order);
        $payload = $request->validate([
            'client_command_id' => 'required|string|max:120',
            'expected_version' => 'required|integer|min:1',
        ]);
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        $result = $service->lock($id, $payload, $user, $auth->permissionCodes($user));
        return response()->json([
            'message' => $result['created_fulfillment_count'] > 0
                ? '销售订单库存已正式锁定，待生产数量已重新计算。'
                : '当前没有新增可锁定库存，系统未重复占用。',
            'data' => $result,
        ]);
    }

    public function confirmProduction(Request $request, int $id, \App\Services\Erp\SalesOrderFulfillmentApplicationService $service)
    {
        $user = $this->abortUnlessPermission($request, self::PRODUCTION_CONFIRM_ACTION);
        $order = SalesOrder::findOrFail($id);
        $this->canWriteProductionConfirmation($request, $order, $user, enforce: true);
        // State/version are checked only for a new command in the service. An exact
        // successful command replay must remain usable after its response was lost.

        $payload = $request->validate([
            'client_command_id' => 'required|string|max:120',
            'expected_version' => 'required|integer|min:1',
            'lines' => 'required|array|min:1',
            'lines.*.sales_order_line_id' => 'required|exists:erp_sales_order_lines,id',
            'lines.*.confirm_qty' => 'required|numeric|min:0',
            'lines.*.inventory_qty' => 'required|numeric|min:0',
            'lines.*.production_qty' => 'required|numeric|min:0',
            'lines.*.purchase_qty' => 'sometimes|numeric|min:0',
            'lines.*.service_qty' => 'required|numeric|min:0',
            'lines.*.no_delivery_qty' => 'required|numeric|min:0',
            'lines.*.service_completed' => 'sometimes|boolean',
            'lines.*.undetermined_qty' => 'prohibited',
            'lines.*.bom_revision' => 'nullable|string|regex:/^[a-f0-9]{64}$/',
            'lines.*.bom_adjustment_reason' => 'nullable|string|max:500',
            'lines.*.bom_replacements' => 'sometimes|array|max:100',
            'lines.*.bom_replacements.*' => 'required|array:position_key,replacement_item_id',
            'lines.*.bom_replacements.*.position_key' => 'required|string|max:512',
            'lines.*.bom_replacements.*.replacement_item_id' => 'required|integer|min:1',
            'lines.*.bom_additions' => 'sometimes|array|max:100',
            'lines.*.bom_additions.*' => 'required|array:component_item_id,qty,operation_id',
            'lines.*.bom_additions.*.component_item_id' => 'required|integer|min:1',
            'lines.*.bom_additions.*.qty' => 'required|numeric|gt:0|max:9999999999.9999|decimal:0,4',
            'lines.*.bom_additions.*.operation_id' => 'nullable|integer|min:1',
            'lines.*.bom_removals' => 'sometimes|array|max:100',
            // 双通配符的 distinct 会跨销售行比较，共用同一 BOM 的不同订单行可各自移除同一位置。
            'lines.*' => Rule::forEach(fn () => ['bom_removals.*' => 'required|string|distinct:strict|max:512']),
            'lines.*.operation_notes' => 'sometimes|array|max:100',
            'lines.*.operation_notes.*' => 'required|array:operation_key,content',
            'lines.*.operation_notes.*.operation_key' => 'required|string|max:80',
            'lines.*.operation_notes.*.content' => 'nullable|string|max:1000',
            'lines.*.operation_note_reason' => 'nullable|string|max:500',
            'remark' => 'nullable|string',
            'adjustment_reason' => 'nullable|string|max:500',
        ]);

        $confirmed = $service->confirmProduction(
            $order->id,
            $payload['lines'],
            $payload['remark'] ?? null,
            $this->operatorName($request),
            $payload['adjustment_reason'] ?? null,
            false,
            $user,
            $payload['client_command_id'],
            (int) $payload['expected_version'],
            fn (SalesOrder $locked) => $this->canWriteProductionConfirmation($request, $locked, $user, enforce: true),
        );
        return response()->json([
            'message' => count((array) data_get($confirmed->confirmation_command_result, 'work_order_ids', [])) > 0
                ? '订单生产确认已提交：库存已锁定，生产行已生成工单并自动下达（资料不全的工单停在“计划”）。'
                : '订单生产确认已提交，库存已锁定。',
            'data' => $confirmed->setVisible([
                'id', 'sales_order_no', 'order_status', 'production_confirm_status', 'business_version',
                'total_amount', 'currency', 'fulfillment_status', 'inventory_lock_status', 'shipment_status',
                'confirmation_command_result',
            ]),
        ]);
    }

    public function operationNotes(Request $request, int $id, \App\Services\Erp\OperationNoteService $notes)
    {
        $permissions = $this->abortUnlessAnyPermission($request, ['sales_order.view', self::PRODUCTION_CONFIRM_ACTION, 'sales_order.edit']);
        $order = SalesOrder::findOrFail($id);
        if (!array_intersect(['sales_order.view', 'sales_order.edit'], $permissions)) {
            abort_unless($order->order_status === 'confirmed' && !$order->isLegacyHistory(), 403, '无权访问该销售订单');
        }
        if (!$this->hasGlobalProductionScope($order, $permissions)) {
            $this->abortUnlessOrderVisible($request, $order);
            $this->assertProductionDraftVisible($order, $permissions, app(AuthContextService::class)->currentUser($request));
        }
        return response()->json(['data' => $notes->orderOperationNotes($order)]);
    }

    public function updateLineOperationNotes(Request $request, int $id, int $lineId, \App\Services\Erp\OperationNoteService $notes)
    {
        $permissions = $this->abortUnlessAnyPermission($request, ['sales_order.edit', self::PRODUCTION_CONFIRM_ACTION]);
        $order = SalesOrder::findOrFail($id);
        abort_unless($order->order_status === 'confirmed' || in_array('sales_order.edit', $permissions, true), 403, '未生效订单不能通过生产确认权限修改工序备注');
        if (!$this->hasGlobalProductionScope($order, $permissions) || !in_array(self::PRODUCTION_CONFIRM_ACTION, $permissions, true)) {
            $this->abortUnlessOrderVisible($request, $order);
        }
        $data = $request->validate([
            'notes' => 'required|array|min:1|max:100',
            'notes.*' => 'required|array:operation_key,content',
            'notes.*.operation_key' => 'required|string|max:80|distinct',
            'notes.*.content' => 'nullable|string|max:1000',
            'reason' => 'required|string|max:500',
        ]);
        $actor = app(AuthContextService::class)->currentUser($request);
        $operations = $notes->updateOrderLineSalesNotes($order, $lineId, $data['notes'], $data['reason'], $actor);
        return response()->json(['message' => '工序备注已保存。', 'data' => $operations]);
    }

    public function cancelWithReason(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.cancel');
        $payload = $request->validate(['reason' => 'required|string|max:500', 'funds_method' => 'nullable|in:refund,partial',
            'retained_amount' => 'nullable|numeric|min:0|decimal:0,4', 'expected_version' => 'nullable|integer|min:1']);

        $order = app(\App\Services\Erp\SalesOrderCancellationApplicationService::class)->cancel(
            $id, $payload, fn () => $this->operatorName($request), fn () => app(AuthContextService::class)->currentUser($request),
            fn (SalesOrder $order) => $this->abortUnlessOrderVisible($request, $order),
        );
        return response()->json(['message' => '订单已取消', 'data' => $order]);
    }

    /** 短交关闭预览：只读，无金额权限时隐藏金额字段。 */
    private function decorateCancellation(Request $request, SalesOrder $order): void
    {
        if ($order->isLegacyHistory()) return;
        if ($order->order_status !== 'cancelled') return;
        $order->setAttribute('fulfillment_status', 'cancelled');
        $auth = app(AuthContextService::class); $user = $auth->currentUser($request);
        $amounts = $user && ($auth->isSuperAdmin($user) || in_array('sales_order.amount.view', $auth->permissionCodes($user), true));
        $order->setAttribute('cancellation', app(\App\Services\Erp\SalesCancellationService::class)->present($order, $amounts));
    }

    public function cancellationPreview(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.cancel');
        $order = SalesOrder::findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order);
        return response()->json(['data' => app(\App\Services\Erp\SalesCancellationService::class)->amounts($order), 'business_version' => $order->business_version]);
    }

    public function shortClosePreview(Request $request, int $id, \App\Services\Erp\SalesOrderShortCloseService $service)
    {
        $this->abortUnlessPermission($request, 'sales_order.short_close');
        $order = SalesOrder::with('lines')->findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order);
        $preview = $service->preview($order);
        return response()->json(['data' => $this->shortCloseView($request, $preview)]);
    }

    /** 短交关闭：取消剩余未发、应收改为实发金额 + 运费，交给状态协调器判断是否完成。 */
    public function shortClose(Request $request, int $id, \App\Services\Erp\SalesOrderShortCloseService $service)
    {
        $this->abortUnlessPermission($request, 'sales_order.short_close');
        $payload = $request->validate(['reason' => 'required|string|max:500']);
        $actor = app(AuthContextService::class)->currentUser($request);
        abort_unless($actor, 401, '请先登录 ERP');
        return DB::transaction(function () use ($request, $id, $payload, $service, $actor) {
            $order = SalesOrder::with(['lines', 'fulfillments'])->lockForUpdate()->findOrFail($id);
            $this->abortUnlessOrderVisible($request, $order);
            $order->setRelation('lines', $order->lines()->orderBy('id')->lockForUpdate()->get());
            $beforeStatus = $order->order_status;
            $result = $service->close($order, trim($payload['reason']), $this->operatorName($request), $actor);
            $closed = collect($result['lines'])->filter(fn ($line) => $line['close_qty'] > 0)
                ->map(fn ($line) => ($line['name'] ?: '第'.$line['line_no'].'行').' 关闭 '.rtrim(rtrim(number_format($line['close_qty'], 4, '.', ''), '0'), '.'))->implode('、');
            $order->refresh();
            $workOrders = $result['work_orders'];
            // 日志正文不写金额，金额放在 payload 中按字段脱敏。
            $this->log($order->id, null, 'short_close', $beforeStatus, $order->order_status, '订单短交关闭：'.$payload['reason'].'；'.$closed
                .($workOrders['cancelled'] ? '；已取消工单 '.implode('、', $workOrders['cancelled']) : '')
                .($workOrders['kept'] ? '；已开工工单 '.implode('、', $workOrders['kept']).' 已转为备货工单，做完的设备进公共库存' : ''), [
                'receivable_before' => $result['receivable_before'], 'receivable_after' => $result['receivable_after'],
                'short_closed_amount' => $result['short_closed_amount'], 'overpaid_amount' => $result['overpaid_amount'],
                'lines' => collect($result['lines'])->map(fn ($line) => ['id' => $line['id'], 'close_qty' => $line['close_qty']])->values()->all(),
            ]);
            $message = \App\Domain\Finance\Money::compare($result['overpaid_amount'], '0') > 0
                ? '订单已短交关闭，客户多付 '.$result['overpaid_amount'].'，需财务办理退款后订单才会完成'
                : '订单已短交关闭';
            // 只回状态字段，详情由前端重新加载。
            return response()->json(['message' => $message, 'data' => [
                'id' => $order->id, 'order_status' => $order->order_status, 'short_closed_at' => $order->short_closed_at,
            ]]);
        });
    }

    private function shortCloseView(Request $request, array $preview): array
    {
        $preview['can_close'] = $preview['blockers'] === [];
        return $preview;
    }

    public function logs(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.view');
        $order = SalesOrder::findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order, true);
        return response()->json(SalesOrderLog::where('sales_order_id', $id)->latest('created_at')->latest('id')->paginate($this->perPage($request)));
    }

    public function versions(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.view');
        $order = SalesOrder::findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order, true);
        return response()->json(SalesOrderVersion::where('sales_order_id', $id)->latest('version_no')->latest('id')->paginate($this->perPage($request)));
    }

    public function changes(Request $request, int $id)
    {
        $this->abortUnlessPermission($request, 'sales_order.view');
        $order = SalesOrder::findOrFail($id);
        $this->abortUnlessOrderVisible($request, $order, true);

        return response()->json(
            SalesOrderChange::query()
                ->where('sales_order_id', $id)
                ->latest('applied_at')
                ->latest('id')
                ->paginate($this->perPage($request))
        );
    }

    public function interfaceContract(Request $request)
    {
        $this->abortUnlessPermission($request, 'sales.order');
        return response()->json([
            'message' => '销售订单到生产工单的数据契约。通过工单开发前置门禁前，生产模块只能消费该契约，不能自行猜订单配置。',
            'work_order_gate' => [
                'order_id',
                'sales_order_line_id',
                'production_qty',
                'product_id',
                'sku_id',
                'item_id',
                'configuration_snapshot',
                'bom_snapshot',
                'routing_snapshot',
                'drawing_snapshot',
                'technical_attachment_snapshot',
                'inspection_snapshot',
                'required_delivery_date',
                'is_urgent',
                'is_delay',
                'delay_date',
            ],
            'shipment_contract' => [
                'sales_order_id', 'shipment_no', 'carrier_id', 'carrier_name_snapshot', 'tracking_no',
                'actual_freight', 'shipped_at', 'shipment_status', 'receiver_snapshot',
                'shipping_address_snapshot', 'created_by', 'confirmed_by', 'posted_at', 'remark',
                'lines.shipment_id', 'lines.sales_order_line_id', 'lines.product_id', 'lines.sku_id',
                'lines.item_id', 'lines.shipped_qty', 'lines.unit_id', 'lines.unit_name_snapshot',
                'lines.batch_no', 'lines.serial_no', 'lines.inventory_reservation_id', 'lines.inventory_transaction_id',
            ],
            'reservation_lifecycle' => [
                'active', 'partially_released', 'released', 'converted_to_shipment', 'consumed', 'cancelled',
            ],
            'forbidden_before_gate_passed' => [
                '全部库存备货订单生成工单',
                '服务类/无需发货订单行生成制造工单',
                '绕过库存备货数量直接生成工单',
                '绕过 BOM、路线、图纸、交付检验快照生成工单',
            ],
        ]);
    }

    /** 成交平台两级校验；部分字段未传时沿用订单原值。 */
    private function assertTradePlatform(array $payload, ?SalesOrder $current, bool $requireComplete): void
    {
        $value = fn (string $key) => array_key_exists($key, $payload) ? $payload[$key] : $current?->{$key};
        app(\App\Services\Erp\SalesTradePlatformService::class)->assert(
            $value('trade_type') ?: 'domestic', $value('platform'), $value('platform2'),
            $current ? ['platform' => $current->platform, 'platform2' => $current->platform2, 'trade_type' => $current->trade_type ?: 'domestic'] : null,
            $requireComplete,
        );
    }

    private function validateOrder(Request $request, bool $isUpdate = false): array
    {
        $validated = $request->validate([
            'sales_order_no' => 'nullable|string|max:80',
            'reservation_token' => 'nullable|uuid',
            'creation_session_id' => $isUpdate ? 'nullable|uuid' : 'required_without_all:reservation_token,draft_token|nullable|uuid',
            'origin_order_no' => 'nullable|string|max:120',
            'legacy_order_no' => 'nullable|string|max:120',
            'legacy_order_id' => 'nullable|integer|min:1',
            'trade_type' => 'nullable|string|max:40',
            'order_source' => 'nullable|string|max:60',
            'platform' => 'nullable|string|max:80',
            'platform2' => 'nullable|string|max:80',
            'sales_channel_id' => 'nullable|integer|exists:erp_sales_channels,id',
            'funding_policy_id' => 'nullable|integer|exists:erp_sales_funding_policies,id',
            'payment_method_id' => 'nullable|integer|exists:erp_payment_methods,id',
            'transaction_mode' => ['nullable', Rule::in(['cash_sale', 'contract', 'online_prepay'])],
            'external_order_no' => 'nullable|string|max:160',
            'platform_payment_confirmed' => 'sometimes|boolean',
            'channel_ordered_at' => 'nullable|date',
            'contract_no' => 'nullable|string|max:120',
            'payment_terms_snapshot' => 'nullable|array',
            'platform_buyer_id' => 'nullable|string|max:160',
            'pay_type' => 'nullable|string|max:80',
            'sales_user_legacy_id' => 'nullable|integer|min:1',
            'delegated_owner_legacy_id' => 'nullable|integer|min:1',
            'customer_id' => 'nullable|integer|exists:erp_sales_customers,id',
            'opportunity_id' => 'nullable|integer|min:1',
            'customer_contact_id' => 'nullable|integer|min:1',
            'customer_address_id' => 'nullable|integer|min:1',
            'shipping_region_id' => 'nullable|integer|min:1',
            'shipping_detail_address' => 'nullable|string|max:400',
            'customer_name' => 'required_without:customer_id|nullable|string|max:160',
            'customer_kind' => ['nullable', Rule::in(['enterprise', 'individual'])],
            'customer_phone' => 'nullable|string|max:80',
            'contact_name' => 'nullable|string|max:80',
            'contact_phone' => 'nullable|string|max:80',
            'country_id' => 'nullable|string|max:40',
            'province_id' => 'nullable|string|max:40',
            'city_id' => 'nullable|string|max:40',
            'area_id' => 'nullable|string|max:40',
            'address' => 'nullable|string|max:500',
            'full_address' => 'nullable|string',
            'order_time' => 'nullable|date',
            'order_date' => 'nullable|date',
            'required_delivery_date' => 'nullable|date',
            'is_urgent' => 'nullable|boolean',
            'quickly' => 'nullable|boolean',
            'is_customized' => 'nullable|boolean',
            'is_special_customized' => 'nullable|boolean',
            'is_delay' => 'nullable|boolean',
            'delay' => 'nullable|boolean',
            'delay_date' => 'nullable|date',
            'need_pump' => 'nullable|boolean',
            'electric' => 'nullable|string|max:80',
            'order_flags' => 'nullable|array',
            'freight_amount' => 'nullable|numeric|min:0',
            'currency' => 'nullable|string|max:20',
            'is_share' => 'nullable|boolean',
            'share_user' => 'nullable',
            'carrier_id' => 'nullable|string|max:80',
            'default_carrier_id' => 'nullable|string|max:80',
            'salesperson_id' => 'nullable|integer|min:1',
            'sales_department_id' => 'nullable|integer|min:1',
            'logistics_requirement' => 'nullable|string',
            'customer_remark' => 'nullable|string',
            'order_remark' => 'nullable|string',
            'legacy_clue_id' => 'nullable|integer|min:1',
            'legacy_clue_cop_id' => 'nullable|string|max:80',
            'legacy_clue_source' => 'nullable|string|max:120',
            'crm_snapshot' => 'nullable|array',
            'customer_snapshot' => 'nullable|array',
            'shipping_snapshot' => 'nullable|array',
            'logistics_snapshot' => 'nullable|array',
            'legacy_payload' => 'nullable|array',
            'contract_attachments' => 'nullable|string',
            'remark' => 'nullable|string',
            'draft_token' => 'nullable|string|max:120',
            'deleted_line_ids' => 'nullable|array',
            'deleted_line_ids.*' => 'integer|min:1',
            'production_unit_selections' => 'nullable|array|max:1000',
            'production_unit_selections.*.line_id' => 'required|integer|min:1',
            'production_unit_selections.*.work_order_id' => 'required|integer|min:1',
            'production_unit_selections.*.parent_unit_id' => 'nullable|integer|min:1',
            'production_unit_selections.*.unit_ids' => 'present|array|max:1000',
            'production_unit_selections.*.unit_ids.*' => 'integer|min:1|distinct',
            'production_unit_selections.*.expected_work_order_version' => 'required|integer|min:1',
            'production_unit_selections.*.selection_revision' => 'required|string|size:64',
            'lines' => 'required|array|min:1',
            'lines.*.id' => 'nullable|integer|min:1',
            'lines.*.line_uuid' => 'nullable|string|max:80',
            'lines.*.line_no' => 'nullable|integer|min:1',
            'lines.*.legacy_order_product_id' => 'nullable|integer|min:1',
            'lines.*.legacy_goods_id' => 'nullable|integer|min:1',
            'lines.*.legacy_sku_id' => 'nullable|integer|min:1',
            'lines.*.product_id' => 'required|exists:erp_products,id',
            'lines.*.sku_id' => 'required|exists:erp_skus,id',
            'lines.*.item_id' => 'nullable|exists:erp_items,id',
            'lines.*.product_name' => 'nullable|string|max:160',
            'lines.*.sku_name' => 'nullable|string|max:160',
            'lines.*.item_name' => 'nullable|string|max:160',
            'lines.*.legacy_goods_type' => 'nullable|string|max:30',
            'lines.*.line_type' => ['nullable', Rule::in(['physical', 'service', 'no_delivery', 'fee', 'auxiliary', 'deduction'])],
            'lines.*.commercial_role' => ['nullable', Rule::in(['sale', 'gift'])],
            'lines.*.order_qty' => 'required|numeric|min:0.0001',
            'lines.*.unit_id' => 'nullable|exists:erp_units,id',
            'lines.*.unit_price' => 'required|numeric',
            'lines.*.fulfillment_method' => ['nullable', Rule::in(['auto', 'inventory', 'production', 'service', 'no_delivery'])],
            'lines.*.price_tax_mode' => ['nullable', Rule::in(['tax_inclusive', 'tax_exclusive'])],
            'lines.*.discount_rate' => 'nullable|numeric|min:0|max:1',
            'lines.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'lines.*.need_pump' => 'nullable|boolean',
            'lines.*.electric' => 'nullable|string|max:80',
            'lines.*.is_customized' => 'nullable|boolean',
            'lines.*.is_special_customized' => 'nullable|boolean',
            'lines.*.sort_order' => 'nullable|integer|min:0',
            'lines.*.customization_description' => 'nullable|string|max:2000',
            'lines.*.configuration_snapshot' => 'nullable|array',
            'lines.*.use_current_bom_options' => 'sometimes|boolean:strict',
            'lines.*.configuration_snapshot.bom_options' => 'nullable|array',
            'lines.*.configuration_snapshot.need_pump' => 'nullable|boolean',
            'lines.*.configuration_snapshot.electric' => 'nullable|string|max:80',
            'lines.*.configuration_snapshot.is_customized' => 'nullable|boolean',
            'lines.*.configuration_snapshot.is_special_customized' => 'nullable|boolean',
            'lines.*.configuration_snapshot.special_custom_description' => 'nullable|string|max:2000',
            'lines.*.configuration_snapshot.valid_days' => 'nullable|string|max:120',
            'lines.*.configuration_snapshot.cut_requirements' => 'nullable|array',
            'lines.*.configuration_snapshot.cut_requirements.*.component_item_id' => 'required|integer|exists:erp_items,id',
            'lines.*.configuration_snapshot.cut_requirements.*.cut_length_mm' => 'required|numeric|min:0.01|max:9999999999.99',
            'lines.*.configuration_snapshot.cut_requirements.*.piece_qty' => 'required|integer|min:1',
            'lines.*.configuration_snapshot.cut_requirements.*.remark' => 'nullable|string|max:500',
            'lines.*.product_snapshot' => 'nullable|array',
            'lines.*.sku_snapshot' => 'nullable|array',
            'lines.*.item_snapshot' => 'nullable|array',
            'lines.*.bom_snapshot' => 'nullable|array',
            'lines.*.routing_snapshot' => 'nullable|array',
            'lines.*.drawing_snapshot' => 'nullable|array',
            ...SalesOrderConfirmedDrawingService::selectionRules('lines.*.'),
            'lines.*.technical_attachment_snapshot' => 'nullable|array',
            'lines.*.inspection_snapshot' => 'nullable|array',
            'lines.*.image' => 'nullable|string',
            'lines.*.design' => 'nullable|string',
            'lines.*.remark' => 'nullable|string',
        ], [], [
            'customer_id' => '客户', 'customer_name' => '客户名称', 'contact_name' => '收货联系人',
            'customer_phone' => '联系电话', 'contact_phone' => '联系电话', 'full_address' => '收货详细地址',
            'shipping_region_id' => '收货地区', 'shipping_detail_address' => '收货详细地址',
            'sales_user_legacy_id' => '销售人员', 'order_time' => '下单时间', 'platform' => '成交平台',
            'platform2' => '子渠道', 'platform_buyer_id' => '平台买家 ID', 'origin_order_no' => '原始单号',
            'payment_method_id' => '付款方式', 'funding_policy_id' => '付款条件',
            'required_delivery_date' => '要求交期', 'delay_date' => '延期发货日期',
            'lines.*.product_id' => '商品', 'lines.*.sku_id' => '商品规格',
            'lines.*.order_qty' => '销售数量', 'lines.*.unit_price' => '销售单价',
            'lines.*.electric' => '工作电压', 'lines.*.need_pump' => '原水泵控制',
            'lines.*.configuration_snapshot.electric' => '工作电压', 'lines.*.configuration_snapshot.need_pump' => '原水泵控制',
            'lines.*.configuration_snapshot.bom_options' => '产品选配', 'lines.*.configuration_snapshot.valid_days' => '报价有效期',
            'lines.*.customization_description' => '定制说明', 'lines.*.configuration_snapshot.special_custom_description' => '定制说明',
        ]);
        return app(SalesCostVisibilityService::class)->redact($validated);
    }

    private function applySalesOrderVisibility(Builder $query, Request $request, bool $includeShared = false): void
    {
        $legacyAdminId = $this->currentLegacyAdminId($request);
        if (!$legacyAdminId) {
            $query->whereRaw('1 = 0');
            return;
        }

        $user = DB::table('erp_legacy_admin_users')->where('legacy_id', $legacyAdminId)->first();
        if (!$user) {
            $query->whereRaw('1 = 0');
            return;
        }

        app(SalesOrderVisibilityService::class)->apply($query, $user, $includeShared);
    }

    private function currentLegacyAdminId(Request $request): ?int
    {
        return app(AuthContextService::class)->currentLegacyId($request);
    }

    /** 订单按钮由后端权限与状态共同裁定，前端不得自行猜测。 */
    private function orderAllowedActions(Request $request, SalesOrder $order, ?array $changeEligibility = null, ?object $listUser = null, ?array $writableIds = null): array
    {
        $user = $listUser ?? app(AuthContextService::class)->currentUser($request);
        $codes = $user ? app(AuthContextService::class)->permissionCodes($user) : [];
        $draft = $order->order_status === 'draft';
        // 检查+正式确认合并为一个“确认订单”动作；任一旧权限均视为拥有该权限。
        $canConfirm = in_array('sales_order.submit_confirmation', $codes, true)
            || in_array('sales_order.formal_confirm', $codes, true);
        $canChange = in_array('sales_order.change', $codes, true) || in_array('sales_order.change.submit', $codes, true);
        $released = $order->order_status === 'confirmed'
            && app(SalesOrderEditImpactService::class)->productionReleased($order);
        $hasShipped = $order->lines->contains(fn ($line) => (float) $line->shipped_qty > 0);
        $hasPhysical = $order->order_status === 'confirmed'
            && $order->lines->contains(fn ($line) => SalesOrderFulfillmentPolicy::isPhysical((string) $line->line_type));
        $canEditNotes = $hasPhysical && (bool) array_intersect(['sales_order.edit', self::PRODUCTION_CONFIRM_ACTION], $codes);
        $paymentAllowed = (bool) array_intersect(self::PLATFORM_PAYMENT_PERMISSIONS, $codes)
            || ($user && app(AuthContextService::class)->isSuperAdmin($user));
        $actions = [
            'edit_draft' => $draft && in_array('sales_order.edit_draft', $codes, true),
            'delete_draft' => $draft && in_array('sales_order.delete_draft', $codes, true),
            'submit_confirmation' => $draft && $canConfirm,
            'formal_confirm' => false,
            'production_confirmation' => $order->order_status === 'confirmed'
                && in_array($order->production_confirm_status, ['pending', 'blocked'], true)
                && in_array(self::PRODUCTION_CONFIRM_ACTION, $codes, true),
            'lock_inventory' => $order->order_status === 'confirmed'
                && in_array($order->shipment_status, ['not_shipped', 'partially_shipped'], true)
                && in_array('sales_order.inventory_lock', $codes, true),
            'cancel' => $order->order_status !== 'cancelled'
                && in_array($order->shipment_status, ['not_shipped', 'not_required'], true)
                && in_array('sales_order.cancel', $codes, true),
            // 生产确认前可用编辑权限；确认后需要变更权限并提交审核。
            'edit' => ($draft && in_array('sales_order.edit_draft', $codes, true))
                || (($changeEligibility['allowed'] ?? ($order->order_status === 'confirmed' && $order->confirm_status === 'confirmed' && !$order->short_closed_at))
                    && ($released ? $canChange : ($canChange || in_array('sales_order.edit_draft', $codes, true)))),
            'production_released' => $released,
            'platform_payment_recorder' => $paymentAllowed && SalesOrderPlatformPaymentService::isRecorder($order, (int) ($user->legacy_id ?? 0)),
            'platform_payment_confirm' => $paymentAllowed && SalesOrderPlatformPaymentService::canConfirm($order, (int) ($user->legacy_id ?? 0)),
            // 生产确认前可独立维护定金；确认后统一在订单编辑页提交审核。
            'edit_agreed_deposit' => in_array($order->order_status, ['draft', 'confirmed'], true)
                && !$released
                && SalesOrderFundingGateService::supportsAgreedDeposit(data_get($order->funding_policy_snapshot, 'policy_type'))
                && (in_array('sales_order.edit_draft', $codes, true) || $canChange),
            'change' => false,
            // 这些入口与写操作共用下方非共享范围。短交的实时阻塞原因仍由预览接口给出。
            'can_view_operation_notes' => $hasPhysical && ($canEditNotes || in_array('sales_order.view', $codes, true)),
            'can_edit_operation_notes' => $canEditNotes,
            'can_short_close' => $hasPhysical && $hasShipped && !$order->short_closed_at && in_array('sales_order.short_close', $codes, true),
            'can_create_shipment' => $hasPhysical && !$order->short_closed_at && in_array('sales_order.shipment.create', $codes, true),
            'can_create_aftersales' => $order->order_status !== 'cancelled' && in_array('aftersales.create', $codes, true)
                && $order->lines->contains(fn ($line) => AftersalesCaseApplicationService::isEligibleLine($line)),
            'view_attachment' => in_array('sales_order.view_attachment', $codes, true),
            'upload_attachment' => in_array($order->order_status, ['draft', 'confirmed'], true)
                && in_array('sales_order.upload_attachment', $codes, true),
            'delete_attachment' => $draft && in_array('sales_order.delete_attachment', $codes, true),
            'adjust_priority' => ! in_array($order->order_status, ['cancelled', 'closed'], true)
                && in_array('sales_order.priority', $codes, true),
        ];
        $actions['confirm_production'] = $actions['production_confirmation'];
        if ($order->isLegacyHistory()) {
            $order->setAttribute('read_only', true);
            $order->makeHidden('legacy_payload');
            $order->lines->each(fn ($line) => $line->makeHidden(['commercial_snapshot', 'item_match_snapshot']));
            return array_map(fn () => false, $actions);
        }
        if ($writableIds === null) {
            $writable = SalesOrder::query()->whereKey($order->id);
            $this->applySalesOrderVisibility($writable, $request);
            $canWrite = $writable->exists();
        } else {
            $canWrite = isset($writableIds[$order->id]);
        }
        $draftAccess = app(CrmOpportunityOrderService::class)->draftAccess($order, $user);
        $order->setAttribute('delegated_sales_user', $draftAccess['delegated_sales_user']);
        if (!$draftAccess['writable']) $actions['platform_payment_confirm'] = false;
        if (!$canWrite || !$draftAccess['writable']) {
            $visible = ['view_attachment', 'production_released', 'platform_payment_recorder', 'platform_payment_confirm'];
            foreach ($actions as $key => $value) {
                if (!in_array($key, $visible, true)) $actions[$key] = false;
            }
        }
        // 只读标记与实际可办动作一致，查看附件、备注及录单身份本身均不授予写权。
        $order->setAttribute('read_only', !$canWrite || !$draftAccess['writable'] || !array_filter(array_diff_key($actions, array_flip([
            'view_attachment', 'production_released', 'can_view_operation_notes', 'platform_payment_recorder',
        ]))));
        return $actions;
    }

    private function attachmentPayload(Request $request, SalesOrderAttachment $attachment): array
    {
        $user = app(AuthContextService::class)->currentUser($request);
        $codes = $user ? app(AuthContextService::class)->permissionCodes($user) : [];
        $temporary = !$attachment->sales_order_id && !optional($attachment->line)->sales_order_id;
        $owner = $user && (int) $attachment->uploaded_by_legacy_id === (int) $user->legacy_id;
        $superAdmin = $user && app(AuthContextService::class)->isSuperAdmin($user);
        $canView = in_array('sales_order.view_attachment', $codes, true) && (!$temporary || $owner || $superAdmin);
        $canDelete = in_array('sales_order.delete_attachment', $codes, true) && (!$temporary || $owner || $superAdmin);
        // 删除只允许草稿订单；已确认订单补传的附件也不能删，避免页面显示删除按钮却被拒绝。
        $orderId = $attachment->sales_order_id ?: optional($attachment->line)->sales_order_id;
        if ($canDelete && $orderId) $canDelete = SalesOrder::query()->whereKey($orderId)->value('order_status') === 'draft';

        return [
            'id' => $attachment->id,
            'attachment_id' => $attachment->id,
            'temporary' => $temporary,
            'original_name' => $attachment->original_name,
            'file_name' => $attachment->original_name,
            'attachment_scope' => $attachment->attachment_scope,
            'attachment_type' => $attachment->attachment_type,
            'source_crm_attachment_id' => isset($attachment->metadata['crm_attachment_id']) ? (int) $attachment->metadata['crm_attachment_id'] : null,
            'mime_type' => $attachment->mime_type,
            'file_size' => $attachment->file_size,
            'uploaded_by' => $attachment->uploaded_by,
            'uploaded_at' => $attachment->uploaded_at,
            'version_no' => (int) ($attachment->version_no ?: 1),
            'status' => $attachment->status,
            'can_preview' => $canView && $this->attachmentPreviewable($attachment),
            'can_download' => $canView,
            'can_delete' => $canDelete,
        ];
    }

    private function decorateAttachment(SalesOrderAttachment $attachment, array $allowedActions): void
    {
        $attachment->makeHidden([
            'stored_name', 'storage_disk', 'storage_path', 'url', 'file_hash', 'metadata',
            'deleted_by', 'deleted_at', 'uploaded_by_legacy_id', 'draft_token', 'line_uuid',
        ]);
        $attachment->setAttribute('source_crm_attachment_id', isset($attachment->metadata['crm_attachment_id']) ? (int) $attachment->metadata['crm_attachment_id'] : null);
        $attachment->setAttribute('temporary', false);
        $attachment->setAttribute('can_preview', $allowedActions['view_attachment'] && $this->attachmentPreviewable($attachment));
        $attachment->setAttribute('can_download', $allowedActions['view_attachment']);
        $attachment->setAttribute('can_delete', $allowedActions['delete_attachment']);
    }

    private function attachmentPreviewable(SalesOrderAttachment $attachment): bool
    {
        return SalesOrderAttachmentService::canPreview($attachment);
    }

    /** 订单详情只读展示下单时的 Item 快照，不允许借详情页改写历史关联。 */
    private function orderLineItemProjection($line, bool $history): array
    {
        $lineType = $line->line_type
            ?: data_get($line->sku_snapshot, 'order_line_type')
            ?: data_get($line->sku_snapshot, 'fulfillment_type')
            ?: 'physical';

        if ($history || in_array($lineType, ['service', 'no_delivery', 'fee', 'auxiliary', 'deduction'], true)) {
            return [
                'status' => 'not_required',
                'item_code' => null,
                'item_name' => null,
                'message' => '无需 Item',
            ];
        }

        $itemCode = data_get($line->item_snapshot, 'item_code') ?: optional($line->item)->item_code;
        $itemName = data_get($line->item_snapshot, 'item_name') ?: optional($line->item)->item_name;
        if ($itemCode && $itemName && $line->item_match_status === 'matched') {
            return [
                'status' => 'matched',
                'item_code' => $itemCode,
                'item_name' => $itemName,
                'message' => null,
            ];
        }

        return [
            'status' => 'abnormal',
            'item_code' => $itemCode,
            'item_name' => $itemName,
            'message' => $line->item_match_block_reason ?: '历史订单行缺少有效系统 Item 快照',
        ];
    }

    /** 按业务附件类型、扩展名和服务端识别 MIME 三重校验，禁止仅相信前端类型。 */
    private function assertAttachmentFileAllowed(string $path, string $originalName, string $attachmentType): string
    {
        abort_if(mb_strlen($originalName) > 255 || preg_match('/[\p{Cc}\p{Cf}\/\\\\]/u', $originalName) !== 0, 422, '附件名称过长或包含非法字符。');
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowed = SalesOrderAttachmentService::allowedExtensions($attachmentType);
        abort_if(!$allowed, 422, self::ATTACHMENT_LABELS[$attachmentType].'当前未开放上传格式。');
        $formats = self::ATTACHMENT_LABELS[$attachmentType].'仅支持 '.strtoupper(implode('、', $allowed)).' 格式';
        abort_unless(in_array($extension, $allowed, true), 422, $formats);

        $mimeRules = [
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
            'zip' => ['application/zip', 'application/x-zip-compressed'],
            'rar' => ['application/vnd.rar', 'application/x-rar', 'application/x-rar-compressed'],
            'dwg' => ['application/acad', 'application/x-acad', 'image/vnd.dwg', 'application/dwg'],
            'dxf' => ['application/dxf', 'image/vnd.dxf', 'application/x-autocad'],
        ];
        try {
            $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->file($path));
            $valid = match ($extension) {
                'docx', 'xlsx', 'pptx', 'doc', 'xls', 'ppt', 'pdf', 'txt' => SalesOrderAttachmentService::matchesDocument($path, $extension, $mime),
                'step', 'stp', 'igs', 'iges' => SalesOrderAttachmentService::matchesCadText($path, $extension, $mime),
                default => in_array($mime, $mimeRules[$extension] ?? [], true)
                    || $this->matchesGenericAttachmentMime($path, $extension, $mime),
            };
        } catch (\Throwable) {
            $valid = false;
        }
        abort_unless($valid, 422, '文件内容与扩展名不匹配，'.$formats);
        return $mime;
    }

    private function matchesGenericAttachmentMime(string $path, string $extension, string $mime): bool
    {
        // 文本 DXF 常被识别成普通文本，需要有 DXF 的段标记；二进制版本有固定文件头。
        if ($extension === 'dxf' && in_array($mime, ['text/plain', 'application/octet-stream'], true)) {
            $header = file_get_contents($path, false, null, 0, 4096);
            return str_starts_with($header, "AutoCAD Binary DXF\r\n\x1A\0")
                || preg_match('/\A(?:\xEF\xBB\xBF)?\s*(?:999\h*\R[^\r\n]*\R\s*)*0\s+SECTION\s+2\s+\w+/i', $header) === 1;
        }
        return false;
    }

    private function abortUnlessPermission(Request $request, string $permissionCode): object
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        if (!$user) {
            abort(401, '未登录或登录已过期');
        }

        abort_unless(in_array($permissionCode, $auth->permissionCodes($user), true), 403, '无按钮权限：'.$permissionCode);
        return $user;
    }

    private function abortUnlessAnyPermission(Request $request, array $permissionCodes): array
    {
        $auth = app(AuthContextService::class);
        $user = $auth->currentUser($request);
        if (!$user) abort(401, '未登录或登录已过期');
        $permissions = $auth->permissionCodes($user);
        abort_unless(array_intersect($permissionCodes, $permissions) || $auth->isSuperAdmin($user), 403, '无按钮权限：'.implode(' 或 ', $permissionCodes));
        return $permissions;
    }

    private function abortUnlessOrderVisible(Request $request, SalesOrder $order, bool $includeShared = false): void
    {
        if (!$this->currentLegacyAdminId($request)) {
            abort(401, '未登录或登录已过期');
        }

        $query = SalesOrder::query()->whereKey($order->id);
        $this->applySalesOrderVisibility($query, $request, $includeShared);
        abort_unless($query->exists(), 403, '无权访问该销售订单');
        if (!$request->isMethodSafe()) {
            $order->assertCurrentBusiness();
            app(CrmOpportunityOrderService::class)->assertDraftWrite($order, app(AuthContextService::class)->currentUser($request));
        }
    }

    private function decorateOrderPeople(iterable $orders): void
    {
        $orders = collect($orders);
        $users = app(ErpUserProjectionService::class)->many($orders->pluck('sales_user_legacy_id')
            ->merge($orders->pluck('created_by_legacy_id'))->all());
        foreach ($orders as $order) {
            $order->setAttribute('sales_user', $users[(int) $order->sales_user_legacy_id] ?? null);
            $order->setAttribute('creator', $users[(int) $order->created_by_legacy_id] ?? null);
        }
    }

    private function attachCurrentOperator(array $payload, Request $request, bool $creating = false): array
    {
        $user = app(AuthContextService::class)->currentUser($request);
        abort_unless($user && (int) $user->legacy_id > 0, 401, '未登录或登录已过期。');
        $legacyAdminId = (int) $user->legacy_id;
        if ($creating) {
            $payload['created_by_legacy_id'] = $legacyAdminId;
            $payload['created_by'] = $user->nickname ?: $user->username;
        } else {
            unset($payload['created_by_legacy_id'], $payload['created_by']);
        }
        if ($creating || array_key_exists('sales_user_legacy_id', $payload)) {
            if (empty($payload['sales_user_legacy_id'])) $payload['sales_user_legacy_id'] = $legacyAdminId;
            app(SalesOrderVisibilityService::class)->assertAssignableSalesUser($payload['sales_user_legacy_id'], $user);
        }

        return $payload;
    }

    private function normalizeLineType(?string $lineType, ?string $legacyGoodsType, ?Sku $sku, ?Product $product = null): string
    {
        if ($legacyGoodsType === '6') return 'no_delivery';
        if ($legacyGoodsType === '5') return 'auxiliary';
        $skuLineType = $sku ? ($sku->order_line_type ?: $sku->fulfillment_type) : null;
        if ($skuLineType === 'virtual') $skuLineType = 'no_delivery';
        if ($skuLineType === 'service') return 'service';
        if (in_array($skuLineType, ['no_delivery', 'fee', 'auxiliary', 'deduction'], true)) return $skuLineType;
        if ($product && $product->product_type === 'service') return 'service';
        return 'physical';
    }

    private function decorateFulfillmentComposition(SalesOrder $order): void
    {
        if ($order->isLegacyHistory()) {
            $order->setAttribute('fulfillment_composition_label', '旧系统记录');
            $order->setAttribute('fulfillment_plan_status_label', '历史记录');
            return;
        }
        $rows = $order->relationLoaded('fulfillments') ? $order->fulfillments->where('demand_status', 'confirmed') : collect();
        $types = $rows
            ->where('demand_status', 'confirmed')
            ->filter(fn (SalesOrderFulfillment $row) => in_array($row->fulfillment_type, SalesOrderFulfillmentPolicy::TYPES, true)
                && (float) ($row->sales_qty ?? $row->fulfillment_qty) > 0)
            ->pluck('fulfillment_type')->unique()->values();
        $quantities = $rows->groupBy('fulfillment_type')->map(fn ($group) => round($group->sum(fn ($row) => (float) ($row->sales_qty ?? $row->fulfillment_qty)), 8));
        foreach (SalesOrderFulfillmentPolicy::TYPES as $type) {
            $quantities->put($type, (float) $quantities->get($type, 0));
        }
        $effectiveQty = $order->lines->sum(fn (SalesOrderLine $line) => max(0, (float) $line->order_qty - (float) $line->cancelled_qty));
        $unallocatedQty = max(0, $effectiveQty - (float) $quantities->sum());
        $planStatus = $quantities->sum() <= 0.00000001
            ? 'unallocated'
            : ($unallocatedQty > 0.00000001 ? 'partially_allocated' : 'allocated');
        $quantities->put('undetermined', round($unallocatedQty, 8));

        if ($types->isEmpty()) {
            $label = '尚未安排备货';
        } elseif ($types->count() === 1 && $types->first() === 'inventory' && $planStatus === 'allocated') {
            $label = '全部库存';
        } elseif ($types->count() === 1 && $types->first() === 'production' && $planStatus === 'allocated') {
            $label = '全部生产';
        } elseif ($types->contains('inventory') && $types->contains('production')) {
            $label = '部分库存 + 部分生产';
        } else {
            $names = ['inventory' => '库存', 'production' => '生产', 'purchase' => '外购备货', 'service' => '服务', 'no_delivery' => '无需发货'];
            $label = $types->map(fn ($type) => $names[$type] ?? $type)->implode(' + ');
        }

        $order->setAttribute('fulfillment_composition_label', $label);
        $order->setAttribute('fulfillment_composition', $quantities);
        $order->setAttribute('fulfillment_plan_status', $planStatus);
        $order->setAttribute('fulfillment_plan_status_label', [
            'unallocated' => '未分配',
            'partially_allocated' => '部分分配',
            'allocated' => '已分配完成',
        ][$planStatus]);
    }

    private function log(int $orderId, ?int $lineId, string $action, ?string $before, ?string $after, string $content, array $payload = []): void
    {
        SalesOrderLog::create([
            'sales_order_id' => $orderId,
            'sales_order_line_id' => $lineId,
            'action' => $action,
            'before_status' => $before,
            'after_status' => $after,
            'payload' => $payload,
            'operator' => 'system',
            'content' => $content,
        ]);
    }

    private function perPage(Request $request): int
    {
        return min(100, max(5, (int) $request->input('per_page', 10)));
    }

    private function operatorName(Request $request): string
    {
        $user = app(AuthContextService::class)->currentUser($request);
        return $user ? ($user->nickname ?: $user->username ?: 'system') : 'system';
    }
}
