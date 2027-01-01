<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesErpPermissions;
use App\Models\Erp\InventoryBalance;
use App\Models\Erp\Item;
use App\Models\Erp\ItemCategory;
use App\Models\Erp\Location;
use App\Models\Erp\Unit;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\ItemDimensionRules;
use App\Services\Erp\ItemIntegratedFormApplicationService;
use App\Services\Erp\ItemManagementScopeService;
use App\Services\Erp\MasterDataApplicationService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ItemIntegratedFormController extends Controller
{
    use AuthorizesErpPermissions;

    public function storageLocationOptions(Request $request)
    {
        $this->erpAuthorize($request, ['master.item.view', 'master.item.create', 'master.item.edit']);
        $params = $request->validate([
            'warehouse_id' => 'nullable|integer|min:1', 'keyword' => 'nullable|string|max:120',
            'ids' => 'nullable|array', 'ids.*' => 'integer|min:1|distinct',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1',
        ]);
        $scope = app(ItemManagementScopeService::class)->requestScope($request);
        $query = Location::query()->from('erp_locations as l')->join('erp_warehouses as w', 'l.warehouse_id', '=', 'w.id')
            ->whereIn('l.status', ['enabled', 'active'])->whereIn('w.status', ['enabled', 'active'])
            ->when($scope, fn ($q) => $q->where('w.management_scope', $scope))
            ->when($params['warehouse_id'] ?? null, fn ($q, $id) => $q->where('l.warehouse_id', $id))
            ->when($params['ids'] ?? null, fn ($q, $ids) => $q->whereIn('l.id', $ids));
        $keyword = trim((string) ($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(fn ($q) => $q->where('l.location_name', 'like', "%{$keyword}%")->orWhere('l.location_code', 'like', "%{$keyword}%")
                ->orWhere('w.warehouse_name', 'like', "%{$keyword}%")->orWhere('w.warehouse_code', 'like', "%{$keyword}%"));
        }
        return response()->json($query->orderBy('w.warehouse_code')->orderBy('l.location_code')->orderBy('l.id')
            ->paginate(min(100, (int) ($params['per_page'] ?? 10)), ['l.id', 'l.location_code', 'l.location_name', 'l.warehouse_id', 'w.warehouse_code', 'w.warehouse_name']));
    }

    public function show(Request $request, int $id)
    {
        app(\App\Services\Erp\MasterDataAccessService::class)->authorize($request, 'items', 'view');
        $item = Item::query()->with(['category', 'unit.standardUnit', 'activeMaterialPolicy', 'storageLocations.warehouse:id,warehouse_code,warehouse_name'])->findOrFail($id);
        $scopes = app(ItemManagementScopeService::class);
        $scopes->assertContext($item, $scopes->requestScope($request));
        $scopes->exposeCategoryScope($item);
        $item->setAttribute('base_unit_locked', app(MasterDataApplicationService::class)->itemBaseUnitLocked((int) $item->id));

        return response()->json([
            'item' => $item,
            'policy' => [
                'active' => $item->activeMaterialPolicy,
                'draft' => $item->materialPolicies()->where('status', 'draft')->latest('id')->first(),
            ],
            'balance' => $this->balanceSummary($item->id),
            'history' => $item->materialPolicies()->whereIn('status', ['active', 'historical'])->paginate(10),
        ]);
    }

    public function store(Request $request, ItemIntegratedFormApplicationService $service, AuthContextService $auth)
    {
        app(\App\Services\Erp\MasterDataAccessService::class)->authorize($request, 'items', 'create');
        [$item, $policy, $activate] = $this->validated($request);
        $item = app(ItemManagementScopeService::class)->prepareItem($item, null, app(ItemManagementScopeService::class)->requestScope($request));
        $saved = $service->save(null, $item, $policy, $activate, $auth->currentLegacyId($request));
        return response()->json(['message' => $this->savedMessage($saved, $activate), 'data' => $saved], 201);
    }

    public function update(Request $request, int $id, ItemIntegratedFormApplicationService $service, AuthContextService $auth)
    {
        app(\App\Services\Erp\MasterDataAccessService::class)->authorize($request, 'items', 'edit');
        $existing = Item::query()->findOrFail($id);
        $managementContext = app(ItemManagementScopeService::class)->requestScope($request);
        app(ItemManagementScopeService::class)->assertContext($existing, $managementContext);
        [$item, $policy, $activate] = $this->validated($request, $id);
        $saved = $service->save($existing, $item, $policy, $activate, $auth->currentLegacyId($request), $managementContext);
        return response()->json(['message' => $this->savedMessage($saved, $activate), 'data' => $saved]);
    }

    private function savedMessage(Item $item, bool $activate): string
    {
        $status = $item->status === 'enabled' ? '启用' : '停用';
        $policy = $activate ? '策略已启用' : '策略草稿已暂存';
        return "物料主档已保存（{$status}），{$policy}。";
    }

    private function validated(Request $request, ?int $id = null): array
    {
        $activate = $request->boolean('activate');
        $itemRules = [
            'item' => 'required|array',
            'item.storage_location_ids' => 'sometimes|array',
            'item.storage_location_ids.*' => 'integer|min:1|distinct',
            'item.expected_storage_location_ids' => 'sometimes|array',
            'item.expected_storage_location_ids.*' => 'integer|min:1|distinct',
            'item.item_code' => ['required', 'string', 'max:120', Rule::unique('erp_items', 'item_code')->ignore($id)],
            'item.item_name' => 'required|string|max:160',
            'item.image_url' => 'nullable|url:http,https|max:1024',
            'item.item_type' => 'required|in:finished_product,semi_finished,raw_material,packaging,service,office_consumable',
            'item.management_scope' => 'sometimes|required|in:factory,office',
            'item.category_id' => 'required|integer|exists:erp_item_categories,id',
            'item.spec' => 'nullable|string|max:255',
            'item.brand' => 'nullable|string|max:100',
            'item.material_grade' => 'nullable|string|max:80',
            'item.cutting_mode' => 'required|in:none,sheet,length',
            'item.material_management_mode' => 'required|in:quantity,physical',
            'item.standard_stock_length_mm' => 'nullable|numeric|min:0.01|max:9999999999.99',
            ...ItemDimensionRules::inputFields('item.'),
            'item.is_length_cut_material' => 'required|boolean',
            'item.unit_id' => 'required|integer|exists:erp_units,id',
            'item.is_purchase_item' => 'boolean', 'item.is_stock_item' => 'boolean', 'item.is_production_item' => 'boolean',
            'item.manufacturing_strategy' => 'sometimes|required|in:unspecified,purchase,make,phantom',
            'item.serial_tracking_mode' => 'nullable|in:none,optional,required',
            'item.serial_number_prefix' => 'nullable|string|max:10|regex:/^[A-Za-z]+$/',
            'item.equipment_identity_requirement' => 'nullable|in:not_applicable,required',
            'item.cost_method' => 'required|in:weighted_average,standard,fifo',
            'item.status' => 'required|in:enabled,disabled', 'item.remark' => 'nullable|string|max:200',
            'item.reservation_token' => 'nullable|uuid', 'item.creation_session_id' => 'nullable|uuid',
        ];
        $policyRules = [
            'policy' => 'required|array',
            'policy.template_code' => 'nullable|string|max:60', 'policy.is_stock_managed' => 'required|boolean',
            'policy.inventory_management_mode' => 'required|in:standard,none', 'policy.requires_custodian' => 'required|boolean',
            'policy.is_returnable' => 'required|boolean', 'policy.requires_capitalization' => 'required|boolean',
            'policy.serial_tracking_mode' => 'required|in:none,optional,required',
            'policy.production_execution_mode' => 'sometimes|in:unit,quantity',
            'policy.serial_generation_stage' => 'sometimes|in:production_unit_created,routing_operation_completed,before_finished_goods_posting',
            'policy.serial_generation_routing_operation_id' => 'nullable|integer|exists:erp_production_routing_operations,id',
            'policy.post_purchase_action' => 'required|in:inventory_receipt,issue_confirmation,asset_acceptance,expense_confirmation,work_order_cost,sales_order_direct_cost',
            'policy.consumption_confirmation_mode' => 'required|in:none,issue,asset_acceptance,service_acceptance',
            'policy.future_route' => 'required|in:inventory,expense,asset,direct_expense,work_order_cost,sales_order_direct_cost',
            'policy.future_bearer_type' => 'required|in:company,department,employee,work_order,sales_order',
            'policy.change_reason' => 'nullable|string|max:200', 'policy.remark' => 'nullable|string|max:200',
        ];
        $validated = $request->validate($itemRules + $policyRules, [], ItemDimensionRules::labels('item.'));
        $item = $validated['item'];
        $policy = $validated['policy'];

        $mode = $item['cutting_mode'] ?? (($item['is_length_cut_material'] ?? false) ? 'length' : 'none');
        $item['cutting_mode'] = $mode;
        $item['is_length_cut_material'] = $mode === 'length';
        abort_if($item['material_management_mode'] === 'physical' && ! in_array($mode, ['sheet', 'length'], true), 422, '逐件实物编码管理只适用于板材或管材。');
        if ($mode === 'length') {
            abort_if(empty($item['standard_stock_length_mm']), 422, '长度下料类 Item 必须维护标准原料长度。');
        } else {
            $item['standard_stock_length_mm'] = null;
        }

        $category = ItemCategory::query()->whereKey($item['category_id'])->where('category_type', 'item')->where('status', 'enabled')->first();
        abort_unless($category && !$category->children()->where('category_type', 'item')->exists(), 422, '请选择启用的末级 Item 类目。');
        abort_unless(Unit::query()->whereKey($item['unit_id'])->where('status', 'enabled')->where('is_legacy', false)->exists(), 422, '请选择启用的标准库存基本单位。');
        abort_if(($policy['is_returnable'] ?? false) && !($policy['requires_custodian'] ?? false), 422, '可归还物资必须同时启用责任人管理。');

        return [$item, $policy, $activate];
    }

    private function balanceSummary(int $itemId): array
    {
        $summary = InventoryBalance::query()->where('item_id', $itemId)->selectRaw('COALESCE(SUM(quantity_on_hand), 0) quantity_on_hand, COALESCE(SUM(quantity_locked), 0) quantity_locked, COALESCE(SUM(quantity_defective), 0) quantity_defective, COALESCE(SUM(quantity_pending), 0) quantity_pending, COALESCE(SUM(quantity_available), 0) quantity_available, COUNT(DISTINCT warehouse_id) warehouse_count, MAX(last_transaction_at) last_transaction_at')->first();
        return [
            'quantity_on_hand' => (float) ($summary->quantity_on_hand ?? 0), 'quantity_locked' => (float) ($summary->quantity_locked ?? 0),
            'quantity_defective' => (float) ($summary->quantity_defective ?? 0), 'quantity_pending' => (float) ($summary->quantity_pending ?? 0),
            'quantity_available' => (float) ($summary->quantity_available ?? 0), 'warehouse_count' => (int) ($summary->warehouse_count ?? 0),
            'last_transaction_at' => $summary->last_transaction_at,
        ];
    }
}
