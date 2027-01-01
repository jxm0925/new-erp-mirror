<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\ProductionMasterDataService;
use Illuminate\Http\Request;

class ProductionMasterDataController extends Controller
{
    public function operations(Request $request, ProductionMasterDataService $service) { return $this->respond($request, $service->operations($this->filters($request), ...$this->context($request))); }
    public function operation(Request $request, int $id, ProductionMasterDataService $service)
    {
        [$permissions, $superAdmin] = $this->context($request);
        return $this->respond($request, ['data' => $service->operation($id, $permissions, $superAdmin, $this->filters($request))]);
    }
    public function storeOperation(Request $request, ProductionMasterDataService $service) { return $this->respond($request, ['message' => '工序已新增。', 'data' => $service->createOperation($this->operationData($request, false), $this->user($request), ...$this->context($request))], 201); }
    public function updateOperation(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['message' => '工序已保存。', 'data' => $service->updateOperation($id, $this->operationData($request, true), $this->user($request), ...$this->context($request))]); }
    public function enableOperation(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['message' => '工序已启用。', 'data' => $service->setOperationEnabled($id, true, $this->stateData($request), $this->user($request), ...$this->context($request))]); }
    public function disableOperation(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['message' => '工序已停用。', 'data' => $service->setOperationEnabled($id, false, $this->stateData($request), $this->user($request), ...$this->context($request))]); }
    public function operationReferences(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['data' => $service->operationReferences($id, ...$this->context($request))]); }
    public function operationWorkers(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['data' => $service->operationWorkers($id, ...$this->context($request))]); }
    public function updateOperationWorkers(Request $request, int $id, ProductionMasterDataService $service)
    {
        $data = $request->validate(['employee_legacy_ids' => 'present|array|max:200', 'employee_legacy_ids.*' => 'integer|min:1']);
        return $this->respond($request, ['message' => '能做的人已保存。', 'data' => $service->updateOperationWorkers($id, $data['employee_legacy_ids'], $this->user($request), ...$this->context($request))]);
    }
    public function destroyOperation(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['message' => '未被引用的停用工序已删除。', 'data' => $service->deleteOperation($id, $this->stateData($request), $this->user($request), ...$this->context($request))]); }
    public function routings(Request $request, ProductionMasterDataService $service) { return $this->respond($request, $service->routings($this->filters($request), ...$this->context($request))); }
    public function routing(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['data' => $service->routing($id, ...$this->context($request))]); }
    public function storeRouting(Request $request, ProductionMasterDataService $service)
    {
        $routing = $service->createRouting($this->routingData($request, false), $this->user($request), ...$this->context($request));
        return $this->respond($request, ['message' => $routing->status === 'active' ? '工艺路线已保存并生效。' : '工艺路线草稿已新增。', 'data' => $routing], 201);
    }
    public function updateRouting(Request $request, int $id, ProductionMasterDataService $service)
    {
        $routing = $service->updateRouting($id, $this->routingData($request, true), $this->user($request), ...$this->context($request));
        $message = $request->has('actual_material_reports') ? '现场实耗配置已生效。'
            : ($routing->status === 'active' ? '工艺路线已保存并生效。' : '工艺路线已保存。');
        return $this->respond($request, ['message' => $message, 'data' => $routing]);
    }
    public function activateRouting(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['message' => '工艺路线已生效。', 'data' => $service->activateRouting($id, $this->stateData($request), $this->user($request), ...$this->context($request))]); }
    public function setDefaultRouting(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['message' => '默认工艺路线已更新。', 'data' => $service->setDefaultRouting($id, $this->stateData($request), $this->user($request), ...$this->context($request))]); }
    public function copyRouting(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['message' => '已复制为新版本。', 'data' => $service->copyRouting($id, $request->validate(['client_command_id' => 'required|string|max:120']), $this->user($request), ...$this->context($request))], 201); }
    public function retireRouting(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['message' => '工艺路线已退役。', 'data' => $service->retireRouting($id, $this->stateData($request), $this->user($request), ...$this->context($request))]); }
    public function destroyRouting(Request $request, int $id, ProductionMasterDataService $service) { return $this->respond($request, ['message' => '未生效的工艺路线草稿已删除。', 'data' => $service->deleteRouting($id, $this->stateData($request), $this->user($request), ...$this->context($request))]); }
    public function selector(Request $request, string $type, ProductionMasterDataService $service)
    {
        $rules = [
            'keyword' => 'nullable|string|max:160', 'purpose' => 'nullable|in:routing', 'is_public' => 'nullable|boolean',
            'output_item_id' => 'nullable|integer|min:1', 'category_id' => 'nullable|integer|min:1',
            'item_type' => 'nullable|in:finished_product,semi_finished,raw_material,packaging,service',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:50',
        ];
        if ($type === 'items') {
            $rules['ids'] = 'sometimes|array';
            $rules['ids.*'] = 'required|integer|min:1';
            if (is_array($request->input('ids'))) $rules['per_page'] = 'nullable|integer|min:1';
        }
        $filters = $request->validate($rules);
        return $this->respond($request, $service->selector($type, $filters, ...$this->context($request)));
    }

    private function respond(Request $request, mixed $payload, int $status = 200)
    {
        [$permissions] = $this->context($request);
        if (! in_array('production.performance.manage', $permissions, true)) {
            $payload = app(\App\Services\Erp\ProductionFinancialProjectionService::class)->redact($payload);
        }
        return response()->json($payload, $status);
    }

    private function context(Request $request): array { $auth = app(AuthContextService::class); $user = $this->user($request); return [$auth->permissionCodes($user), $auth->isSuperAdmin($user)]; }
    private function user(Request $request): object { $user = app(AuthContextService::class)->currentUser($request); abort_unless($user, 401, '请先登录 ERP。'); return $user; }
    private function filters(Request $request): array { return $request->validate(['keyword' => 'nullable|string|max:160', 'status' => 'nullable|string|max:20', 'is_public' => 'nullable|boolean', 'is_default' => 'nullable|boolean', 'item_id' => 'nullable|integer|min:1', 'category_id' => 'nullable|integer|min:1', 'reference_status' => 'nullable|in:referenced,unreferenced', 'output_item_id' => 'nullable|integer|min:1', 'for_bom' => 'nullable|boolean', 'ids' => 'sometimes|array|min:1|max:1000', 'ids.*' => 'required|integer|min:1|distinct', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1']); }
    private function stateData(Request $request): array { return $request->validate(['client_command_id' => 'required|string|max:120', 'expected_version' => 'required|integer|min:1']); }
    private function operationData(Request $request, bool $editing): array { return $request->validate([
        'client_command_id' => 'required|string|max:120', 'creation_session_id' => $editing ? 'prohibited' : 'required|uuid', 'reservation_token' => $editing ? 'prohibited' : 'required|uuid',
        'operation_name' => ($editing ? 'sometimes' : 'required').'|string|max:160', 'status' => ($editing ? 'sometimes' : 'nullable').'|in:enabled,disabled',
        'sort' => 'nullable|integer|min:0|max:999999', 'description' => 'nullable|string|max:2000', 'is_public' => 'sometimes|boolean', 'auto_assignment_enabled' => 'nullable|boolean', 'expected_version' => $editing ? 'required|integer|min:1' : 'prohibited',
    ]); }
    private function routingData(Request $request, bool $editing): array
    {
        if ($request->has('actual_material_reports')) {
            abort_if(! $editing || array_diff(array_keys($request->all()), ['client_command_id', 'expected_version', 'actual_material_reports']),
                422, '现场实耗配置须单独保存，不能同时修改其他路线资料。');
            return $request->validate([
                'client_command_id' => 'required|string|max:120', 'expected_version' => 'required|integer|min:1',
                'actual_material_reports' => 'required|array|list|min:1',
                'actual_material_reports.*' => 'array:routing_operation_id,enabled,category_ids,required_before_complete',
                'actual_material_reports.*.routing_operation_id' => 'required|integer|min:1|distinct',
                'actual_material_reports.*.enabled' => 'required|boolean',
                'actual_material_reports.*.category_ids' => 'sometimes|array',
                'actual_material_reports.*.required_before_complete' => 'sometimes|boolean',
            ]);
        }
        // 保留完整 parameters，避免 Laravel 校验子键时丢失旧版 text、现场实耗及其他扩展参数。
        // 默认接料、默认启用与分类供料由保存、复制、生效共用的服务按工序场景校验并规范化。
        return $request->validate([
        'client_command_id' => 'required|string|max:120', 'creation_session_id' => $editing ? 'prohibited' : 'required|uuid', 'reservation_token' => $editing ? 'prohibited' : 'required|uuid',
        'routing_name' => ($editing ? 'sometimes' : 'required').'|string|max:160', 'output_item_id' => 'prohibited', 'activate_after_save' => 'sometimes|boolean',
        'product_id' => 'nullable|integer|exists:erp_products,id', 'sku_id' => 'nullable|integer|exists:erp_skus,id', 'version' => 'prohibited', 'remark' => 'nullable|string|max:2000',
        'applicable_item_ids' => 'sometimes|array|max:500', 'applicable_item_ids.*' => 'integer|distinct|exists:erp_items,id',
        'applicable_category_ids' => 'sometimes|array|max:100', 'applicable_category_ids.*' => 'integer|distinct|exists:erp_item_categories,id',
        'operations' => ($editing ? 'sometimes' : 'required').'|array|min:1', 'operations.*' => 'array',
        'operations.*.operation_id' => 'required|integer|exists:erp_production_operations,id',
        'operations.*.sequence' => 'required|integer|min:1|max:999999', 'operations.*.parameters' => 'nullable|array', 'operations.*.is_key_operation' => 'nullable|boolean', 'operations.*.remark' => 'nullable|string|max:500',
        'operations.*.id' => 'nullable|integer|min:1',
        'operations.*.production_stage_id' => 'nullable|integer|exists:erp_production_stages,id',
        'operations.*.execution_context' => 'nullable|in:production,shipment',
        'operations.*.shipment_operation_type' => 'nullable|in:water_test,packing,loading,custom',
        'operations.*.packaging_scheme_id' => 'nullable|integer|exists:erp_production_packaging_schemes,id',
        'operations.*.packaging_materials' => 'nullable|array',
        'operations.*.packaging_materials.*.component_item_id' => 'required|integer|exists:erp_items,id',
        'operations.*.packaging_materials.*.base_qty_per_output_unit' => \App\Services\Erp\ProductionProcessCatalogService::PACKAGING_QUANTITY_RULES,
        'operations.*.output_item_id' => 'prohibited',
        'operations.*.output_mode' => 'nullable|in:flow_only,warehouse_optional,warehouse_required', 'operations.*.quality_mode' => 'nullable|in:none,required',
        'operations.*.work_mode' => 'nullable|in:manual,automatic',
        'operations.*.allow_continue_without_warehouse' => 'nullable|boolean', 'operations.*.material_supply_rules' => 'nullable|array',
        'operations.*.material_supply_rules.*.component_item_id' => 'required|integer|exists:erp_items,id',
        'operations.*.material_supply_rules.*.target_sequence' => 'required|integer|min:1|max:999999',
        'operations.*.material_supply_rules.*.required_qty_ratio' => 'nullable|numeric|gt:0|max:1',
        'operations.*.material_supply_rules.*.supply_mode' => 'required|in:dedicated_delivery,workstation_stock,no_per_order_delivery',
        'operations.*.material_supply_rules.*.requires_delivery' => 'nullable|boolean', 'operations.*.material_supply_rules.*.participates_in_kitting' => 'nullable|boolean',
        'operations.*.material_supply_rules.*.allow_partial_delivery' => 'nullable|boolean', 'operations.*.material_supply_rules.*.delivery_location_type' => 'nullable|in:operation_station,production_line,workshop',
        'expected_version' => $editing ? 'required|integer|min:1' : 'prohibited',
    ]); }
}
