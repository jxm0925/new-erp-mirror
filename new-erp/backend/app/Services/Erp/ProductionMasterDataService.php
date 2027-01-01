<?php

namespace App\Services\Erp;

use App\Models\Erp\BomConditionRule;
use App\Models\Erp\Item;
use App\Models\Erp\Product;
use App\Models\Erp\ProductionOperation;
use App\Models\Erp\ProductionOperationWorker;
use App\Models\Erp\ProductionStage;
use App\Models\Erp\ProductionPackagingScheme;
use App\Models\Erp\ProductionRouting;
use App\Models\Erp\ProductionRoutingApplicability;
use App\Models\Erp\ProductionRoutingOperation;
use App\Models\Erp\SalesShipmentLine;
use App\Models\Erp\Sku;
use App\Services\Erp\Manufacturing\MaterialDeliveryService;
use App\Services\Erp\Manufacturing\PerformancePlanRateService;
use App\Services\Erp\Manufacturing\WorkOrderService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductionMasterDataService
{
    private const ACTUAL_MATERIAL_OFF = [
        'enabled' => false, 'category_ids' => [], 'required_before_complete' => false,
    ];
    private const SUPPLY_DEFAULTS = [
        'is_default_material_operation' => false, 'default_enabled' => true, 'category_supply_rules' => [],
    ];

    public function __construct(
        private readonly DocumentNumberService $numbers,
    ) {}

    public function operations(array $filters, array $permissions, bool $superAdmin): LengthAwarePaginator
    {
        $this->authorize($permissions, $superAdmin, 'production.operation.view');
        $activeRoutingCount = DB::table('erp_production_routing_operations as operation_route')
            ->join('erp_production_routings as active_route', 'active_route.id', '=', 'operation_route.routing_id')
            ->whereColumn('operation_route.operation_id', 'erp_production_operations.id')
            ->where('active_route.status', 'active')
            ->selectRaw('COUNT(DISTINCT operation_route.routing_id)');

        $query = ProductionOperation::query()
            ->addSelect(['active_routing_count' => $activeRoutingCount])
            ->when($filters['keyword'] ?? null, fn ($q, $v) => $q->where(fn ($x) => $x->where('operation_no', 'like', "%{$v}%")->orWhere('operation_name', 'like', "%{$v}%")))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when(isset($filters['is_public']) && $filters['is_public'] !== '', fn ($q) => $q->where('is_public', (bool) $filters['is_public']))
            ->when(($filters['reference_status'] ?? null) === 'referenced', fn ($q) => $q->whereExists(
                DB::table('erp_production_routing_operations as reference_operation')
                    ->join('erp_production_routings as reference_route', 'reference_route.id', '=', 'reference_operation.routing_id')
                    ->whereColumn('reference_operation.operation_id', 'erp_production_operations.id')
                    ->where('reference_route.status', 'active')
                    ->selectRaw('1')
            ))
            ->when(($filters['reference_status'] ?? null) === 'unreferenced', fn ($q) => $q->whereNotExists(
                DB::table('erp_production_routing_operations as reference_operation')
                    ->join('erp_production_routings as reference_route', 'reference_route.id', '=', 'reference_operation.routing_id')
                    ->whereColumn('reference_operation.operation_id', 'erp_production_operations.id')
                    ->where('reference_route.status', 'active')
                    ->selectRaw('1')
            ))
            ->orderBy('sort')->orderBy('id');
        foreach ($this->operationDeletionReferences() as $key => $reference) {
            $query->addSelect(['delete_reference_'.$key => $reference->selectRaw('1')->limit(1)]);
        }
        return $query->paginate(min(20, max(1, (int) ($filters['per_page'] ?? 10))))
            ->through(fn ($operation) => $this->presentOperationDeletion($operation));
    }

    public function operation(int $id, array $permissions, bool $superAdmin, array $filters = []): ProductionOperation
    {
        $this->authorize($permissions, $superAdmin, 'production.operation.view');
        $operation = ProductionOperation::findOrFail($id);
        $activeRoutings = ProductionRouting::query()
            ->with('applicabilities.item:id,item_code,item_name', 'applicabilities.category:id,category_name')
            ->where('status', 'active')
            ->whereHas('operations', fn ($query) => $query->where('operation_id', $id))
            ->orderBy('routing_no')->orderByDesc('version')
            ->paginate(min(100, max(1, (int) ($filters['per_page'] ?? 10))), ['id', 'routing_no', 'routing_name', 'version', 'is_default'], 'page', (int) ($filters['page'] ?? 1));

        $referenceCount = $activeRoutings->total();
        $operation->setAttribute('active_routing_count', $referenceCount);
        $operation->setAttribute('active_routings', $activeRoutings->getCollection());
        $canToggle = $superAdmin || in_array('production.operation.toggle', $permissions, true);
        // 状态保护依据全部引用数，不受详情当前页（含空页）影响。
        $operation->setAttribute('status_editable', $canToggle && $referenceCount === 0);
        $operation->setAttribute('status_lock_reason', $referenceCount > 0
            ? "已被 {$referenceCount} 条生效路线引用，状态不可修改"
            : ($canToggle ? null : '无工序启停权限，状态不可修改'));
        foreach ($this->operationDeletionReferences($id) as $key => $reference) {
            $operation->setAttribute('delete_reference_'.$key, $reference->exists());
        }
        return $this->presentOperationDeletion($operation);
    }

    public function operationWorkers(int $id, array $permissions, bool $superAdmin): array
    {
        $this->authorize($permissions, $superAdmin, 'production.operation.view');
        return $this->workersForOperation($id);
    }

    public function updateOperationWorkers(int $id, array $employeeIds, object $actor, array $permissions, bool $superAdmin): array
    {
        $this->authorize($permissions, $superAdmin, 'production.operation.edit');
        return DB::transaction(function () use ($id, $employeeIds, $actor): array {
            ProductionOperation::query()->lockForUpdate()->findOrFail($id);
            $ids = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
            $users = $ids ? DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $ids)->whereNull('deleted_at')
                ->whereIn(DB::raw('LOWER(TRIM(status))'), ['normal', 'active'])->orderBy('legacy_id')->lockForUpdate()->get()->keyBy('legacy_id') : collect();
            if ($users->count() !== count($ids)) throw new \App\Exceptions\Erp\WorkOrderDomainException('user_invalid', '所选人员必须是未删除的在职账号，请刷新后重选。');
            $auth = app(AuthContextService::class);
            $current = ProductionOperationWorker::query()->where('operation_id', $id)->pluck('employee_legacy_id')->map(fn ($value) => (int) $value)->all();
            foreach ($users as $user) {
                $name = (string) (($user->nickname ?? null) ?: ($user->username ?? null) ?: ('#'.$user->legacy_id));
                if (! $auth->isSuperAdmin($user) && ! in_array('production.task.execute', $auth->permissionCodes($user), true)) {
                    throw new \App\Exceptions\Erp\WorkOrderDomainException('user_invalid', $name.' 没有生产报工权限，不能参与这道工序。');
                }
                // 已配置人员继续兼容；新增人员仍须具备启用的生产工人档案。
                if (! in_array((int) $user->legacy_id, $current, true) && ! app(BusinessStaffService::class)->isActive((int) $user->legacy_id, 'production_worker')) {
                    throw new \App\Exceptions\Erp\WorkOrderDomainException('user_invalid', $name.' 不是有效的生产工人，请先在“系统管理 / 业务员档案”登记并启用。');
                }
            }
            ProductionOperationWorker::query()->where('operation_id', $id)->whereNotIn('employee_legacy_id', $ids ?: [0])->delete();
            foreach ($ids as $employeeId) {
                $user = $users[$employeeId];
                ProductionOperationWorker::query()->lockForUpdate()->updateOrCreate(['operation_id' => $id, 'employee_legacy_id' => $employeeId], [
                    'employee_name' => (string) (($user->nickname ?? null) ?: ($user->username ?? null) ?: ('#'.$user->legacy_id)),
                    'created_by_legacy_id' => (int) ($actor->legacy_id ?? $actor->id ?? 0) ?: null,
                ]);
            }
            return $this->workersForOperation($id);
        }, 5);
    }

    private function workersForOperation(int $id): array
    {
        return ProductionOperationWorker::query()->where('operation_id', $id)->orderBy('id')->get()
            ->map(fn ($worker) => ['id' => (int) $worker->employee_legacy_id, 'name' => $worker->employee_name])->values()->all();
    }

    public function createOperation(array $data, object $user, array $permissions, bool $superAdmin): ProductionOperation
    {
        $this->authorize($permissions, $superAdmin, 'production.operation.create');
        return $this->command('create_operation', 'operation', $data, $user, function () use ($data, $user): ProductionOperation {
            $number = $this->numbers->reservedNumber($data['reservation_token'], 'operation', $this->userId($user), $data['creation_session_id']);
            $operation = ProductionOperation::create([
                'operation_no' => $number,
                'operation_name' => trim($data['operation_name']),
                'status' => $data['status'] ?? 'enabled',
                'sort' => $data['sort'] ?? 0,
                'description' => $data['description'] ?? null,
                'is_public' => (bool) ($data['is_public'] ?? false),
                'auto_assignment_enabled' => (bool) ($data['auto_assignment_enabled'] ?? false),
                'business_version' => 1,
                'created_by_legacy_id' => $this->userId($user),
                'updated_by_legacy_id' => $this->userId($user),
            ]);
            $this->numbers->consume($data['reservation_token'], 'operation', $number, $this->userId($user), 'production_operation', $operation->id);
            return $operation;
        });
    }

    public function updateOperation(int $id, array $data, object $user, array $permissions, bool $superAdmin): ProductionOperation
    {
        $this->authorize($permissions, $superAdmin, 'production.operation.edit');
        return $this->command('update_operation', 'operation', $data + ['id' => $id], $user, function () use ($id, $data, $user, $permissions, $superAdmin): ProductionOperation {
            $operation = ProductionOperation::lockForUpdate()->findOrFail($id);
            $this->version($operation, $data);
            if (array_key_exists('status', $data) && $data['status'] !== $operation->status) {
                $this->authorize($permissions, $superAdmin, 'production.operation.toggle');
                if ($this->hasActiveRoutingReference($id)) {
                    throw ValidationException::withMessages(['status' => '工序已被生效工艺路线使用，状态不可修改。']);
                }
                if ($data['status'] === 'disabled') $this->prepareOperationDisable($operation, $user);
                $operation->status = $data['status'];
            }
            $operation->fill(array_filter([
                'operation_name' => isset($data['operation_name']) ? trim($data['operation_name']) : null,
                'sort' => $data['sort'] ?? null,
                'description' => array_key_exists('description', $data) ? $data['description'] : null,
                'is_public' => array_key_exists('is_public', $data) ? (bool) $data['is_public'] : null,
                'auto_assignment_enabled' => array_key_exists('auto_assignment_enabled', $data) ? (bool) $data['auto_assignment_enabled'] : null,
            ], fn ($value, $key) => $value !== null || $key === 'description', ARRAY_FILTER_USE_BOTH));
            $operation->business_version++;
            $operation->updated_by_legacy_id = $this->userId($user);
            $operation->save();
            return $operation;
        });
    }

    public function setOperationEnabled(int $id, bool $enabled, array $data, object $user, array $permissions, bool $superAdmin): ProductionOperation
    {
        $this->authorize($permissions, $superAdmin, 'production.operation.toggle');
        return $this->command($enabled ? 'enable_operation' : 'disable_operation', 'operation', $data + ['id' => $id], $user, function () use ($id, $enabled, $data, $user): ProductionOperation {
            $operation = ProductionOperation::lockForUpdate()->findOrFail($id);
            $this->version($operation, $data);
            if (! $enabled && $operation->status === 'enabled') {
                if ($this->hasActiveRoutingReference($id)) {
                    throw ValidationException::withMessages(['status' => '工序已被生效工艺路线使用，不能停用。']);
                }
                $this->prepareOperationDisable($operation, $user);
            }
            $operation->status = $enabled ? 'enabled' : 'disabled';
            $operation->business_version++;
            $operation->updated_by_legacy_id = $this->userId($user);
            $operation->save();
            return $operation;
        });
    }

    public function deleteOperation(int $id, array $data, object $user, array $permissions, bool $superAdmin): array
    {
        $this->authorize($permissions, $superAdmin, 'production.operation.delete');
        return $this->deleteCommand('delete_operation', 'operation', $id, $data, $user, function () use ($id, $data): void {
            $operation = ProductionOperation::query()->lockForUpdate()->findOrFail($id);
            $this->version($operation, $data);
            if ($operation->status !== 'disabled') {
                throw ValidationException::withMessages(['status' => '工序必须先停用，且确认无业务引用后才能删除。']);
            }
            try {
                // 与列表可删标记共用同一引用口径，包含历史路线、BOM、模板及实际作业，避免触发外键错误或丢失追溯。
                foreach ($this->operationDeletionReferences($id) as $key => $reference) {
                    if ($reference->lock('FOR UPDATE NOWAIT')->first(['reference.id'])) {
                        if ($key === 'share_rule') {
                            throw ValidationException::withMessages(['operation' => '提成分摊覆盖规则正在使用该工序，请先在「工序提成模板 → 提成分摊规则」中移除对应覆盖规则。']);
                        }
                        throw ValidationException::withMessages(['operation' => '该工序仍被路线、BOM、绩效模板或生产发货作业引用，不能删除。']);
                    }
                }
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 3572) throw $exception;
                throw ValidationException::withMessages(['operation' => '关联 BOM 或路线正在变更，本次删除未生效，请稍后重试。']);
            }
            $operation->delete();
        });
    }

    public function routings(array $filters, array $permissions, bool $superAdmin): LengthAwarePaginator
    {
        $this->authorize($permissions, $superAdmin, 'production.routing.view');
        return ProductionRouting::with(['product', 'sku', 'applicabilities.item:id,item_code,item_name', 'applicabilities.category:id,category_name'])->withCount('operations')
            ->when($filters['ids'] ?? null, fn ($q, $v) => $q->whereIn('id', $v))
            ->when($filters['for_bom'] ?? false, fn ($q) => $q->whereIn('status', ['draft', 'active']))
            ->when($filters['keyword'] ?? null, fn ($q, $v) => $q->where(fn ($x) => $x->where('routing_no', 'like', "%{$v}%")->orWhere('routing_name', 'like', "%{$v}%")))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['output_item_id'] ?? null, fn ($q, $v) => $q->applicableToItem((int) $v))
            ->when(isset($filters['is_default']), fn ($q) => $q->where('is_default', (bool) $filters['is_default']))
            ->when($filters['item_id'] ?? null, fn ($q, $v) => $q->applicableToItem((int) $v))
            ->when($filters['category_id'] ?? null, fn ($q, $v) => $q->whereHas('applicabilities', fn ($scope) => $scope->where('item_category_id', (int) $v)))
            ->orderByDesc('is_default')->orderByDesc('id')->paginate(isset($filters['ids']) ? count($filters['ids']) : (int) ($filters['per_page'] ?? 10));
    }

    public function routing(int $id, array $permissions, bool $superAdmin): ProductionRouting
    {
        $this->authorize($permissions, $superAdmin, 'production.routing.view');
        $routing = ProductionRouting::with(['applicabilities.item:id,item_code,item_name,spec,item_type,management_scope', 'applicabilities.category:id,category_code,category_name', 'product', 'sku', 'operations.operation', 'operations.materialSupplyRules.componentItem', 'operations.stage', 'operations.packagingScheme'])->findOrFail($id);
        $itemIds = $routing->operations->flatMap(fn ($operation) => $operation->packaging_materials ?? [])
            ->pluck('component_item_id')->filter(fn ($itemId) => (int) $itemId > 0)->map(fn ($itemId) => (int) $itemId)->unique()->values();
        $routing->setRelation('packaging_material_items', $itemIds->isEmpty() ? collect()
            : Item::with('unit.standardUnit')->whereIn('id', $itemIds)->get(['id', 'item_code', 'item_name', 'unit_id', 'item_type', 'management_scope']));
        return $this->presentRouting($routing);
    }

    public function createRouting(array $data, object $user, array $permissions, bool $superAdmin): ProductionRouting
    {
        $this->authorize($permissions, $superAdmin, 'production.routing.create');
        if (! empty($data['activate_after_save'])) $this->authorize($permissions, $superAdmin, 'production.routing.activate');
        return $this->command('create_routing', 'routing', $data, $user, function () use ($data, $user): ProductionRouting {
            $this->assertObjectRelation($data['product_id'] ?? null, $data['sku_id'] ?? null);
            $number = $this->numbers->reservedNumber($data['reservation_token'], 'routing', $this->userId($user), $data['creation_session_id']);
            $routing = ProductionRouting::create([
                'routing_no' => $number,
                'routing_name' => trim($data['routing_name']),
                'product_id' => $data['product_id'] ?? null,
                'sku_id' => $data['sku_id'] ?? null,
                'version' => 1,
                'status' => 'draft',
                'is_default' => false,
                'remark' => $data['remark'] ?? null,
                'business_version' => 1,
                'created_by_legacy_id' => $this->userId($user),
                'updated_by_legacy_id' => $this->userId($user),
            ]);
            $this->syncApplicabilities($routing, $data, true);
            $this->syncOperations($routing, $data['operations'], $user);
            $this->assertRoutingManagementScope($routing);
            if (! empty($data['activate_after_save'])) $this->activateSavedRouting($routing, $user);
            $this->numbers->consume($data['reservation_token'], 'routing', $number, $this->userId($user), 'production_routing', $routing->id);
            return $routing->load(['product', 'sku', 'applicabilities.item:id,item_code,item_name,spec,item_type,management_scope', 'applicabilities.category:id,category_code,category_name', 'operations.operation']);
        });
    }

    public function updateRouting(int $id, array $data, object $user, array $permissions, bool $superAdmin): ProductionRouting
    {
        $this->authorize($permissions, $superAdmin, 'production.routing.edit');
        if (array_key_exists('actual_material_reports', $data)) {
            $this->authorize($permissions, $superAdmin, 'production.routing.activate');
            return $this->configureActiveReports($id, $data, $user);
        }
        if (! empty($data['activate_after_save'])) $this->authorize($permissions, $superAdmin, 'production.routing.activate');
        return $this->command('update_routing', 'routing', $data + ['id' => $id], $user, function () use ($id, $data, $user): ProductionRouting {
            $routing = ProductionRouting::lockForUpdate()->findOrFail($id);
            $this->version($routing, $data);
            if ($routing->status !== 'draft') throw ValidationException::withMessages(['status' => '只有草稿工艺路线可以编辑。']);
            $this->assertObjectRelation(
                array_key_exists('product_id', $data) ? $data['product_id'] : $routing->product_id,
                array_key_exists('sku_id', $data) ? $data['sku_id'] : $routing->sku_id,
            );
            $routing->fill(collect($data)->only(['routing_name', 'product_id', 'sku_id', 'remark'])->all());
            $routing->business_version++;
            $routing->updated_by_legacy_id = $this->userId($user);
            $routing->save();
            $this->syncApplicabilities($routing, $data);
            if (isset($data['operations'])) $this->syncOperations($routing, $data['operations'], $user);
            $this->assertRoutingManagementScope($routing);
            if (! empty($data['activate_after_save'])) $this->activateSavedRouting($routing, $user);
            return $routing->load(['product', 'sku', 'applicabilities.item:id,item_code,item_name,spec,item_type,management_scope', 'applicabilities.category:id,category_code,category_name', 'operations.operation']);
        });
    }

    // 已下达的旧工单引用原节点 ID，复制版本不能改变其配置。专用命令只改该版本的实耗键，
    // 不重建节点、不改工艺参数或供应规则，也不触发普通路线生效后的工单重试。
    private function configureActiveReports(int $id, array $data, object $user): ProductionRouting
    {
        $reports = $data['actual_material_reports'];
        if (array_diff(array_keys($data), ['client_command_id', 'expected_version', 'actual_material_reports'])
            || ! is_array($reports) || ! array_is_list($reports) || ! $reports) {
            throw ValidationException::withMessages(['actual_material_reports' => '请单独提交工序的现场实耗配置。']);
        }
        $command = $data + ['id' => $id, 'actor_id' => $this->userId($user)];
        return $this->command('configure_actual_materials', 'routing', $command, $user, function () use ($id, $data, $reports, $user) {
            $routing = ProductionRouting::lockForUpdate()->findOrFail($id);
            $this->version($routing, $data);
            if ($routing->status !== 'active') {
                throw ValidationException::withMessages(['status' => '只有已生效的路线可以单独配置现场实耗。']);
            }
            $nodes = $routing->operations()->whereIn('execution_context', ['production', 'shipment'])
                ->lockForUpdate()->get()->keyBy('id');
            $changed = [];
            foreach ($reports as $report) {
                $nodeId = (int) ($report['routing_operation_id'] ?? 0);
                $node = $nodes->get($nodeId);
                if (! $node || isset($changed[$nodeId]) || ! isset($report['enabled'])
                    || array_diff(array_keys($report), ['routing_operation_id', 'enabled', 'category_ids', 'required_before_complete'])) {
                    throw ValidationException::withMessages(['actual_material_reports' => '请核对所选工序，不能重复或跨路线配置。']);
                }
                $parameters = $node->parameters ?? [];
                $parameters['actual_material_report'] = $report;
                $node->parameters = $this->reportParameters($parameters, $node->execution_context);
                $changed[$nodeId] = $node;
            }
            $this->assertReportCategories(collect($changed));
            foreach ($changed as $node) $node->save();
            $routing->business_version++;
            $routing->updated_by_legacy_id = $this->userId($user);
            $routing->save();
            return $routing->load('operations.operation');
        });
    }

    public function activateRouting(int $id, array $data, object $user, array $permissions, bool $superAdmin): ProductionRouting
    {
        $this->authorize($permissions, $superAdmin, 'production.routing.activate');
        return $this->command('activate_routing', 'routing', $data + ['id' => $id], $user, function () use ($id, $data, $user): ProductionRouting {
            $routing = ProductionRouting::with('operations.operation')->lockForUpdate()->findOrFail($id);
            $this->version($routing, $data);
            $this->activateSavedRouting($routing, $user);
            return $routing->fresh(['product', 'sku', 'applicabilities.item:id,item_code,item_name,spec,item_type,management_scope', 'applicabilities.category:id,category_code,category_name', 'operations.operation']);
        });
    }

    private function activateSavedRouting(ProductionRouting $routing, object $user): void
    {
        if ($routing->status !== 'draft') throw ValidationException::withMessages(['status' => '只有草稿工艺路线可以生效。']);
        // 保存时可能增删或调整工序节点，必须清除旧关系并按与独立启用相同的完整规则重新检查。
        $routing->unsetRelation('operations')->load('operations.operation');
        if ($routing->operations->isEmpty()) throw ValidationException::withMessages(['operations' => '工艺路线至少需要一道工序。']);
        $operationIds = $routing->operations->pluck('operation_id')->unique();
        $operations = ProductionOperation::query()->whereIn('id', $operationIds)->orderBy('id')->lockForUpdate()->get();
        if ($operations->count() !== $operationIds->count() || $operations->contains(fn ($operation) => $operation->status !== 'enabled')) throw ValidationException::withMessages(['operations' => '工艺路线包含已停用工序，不能生效。']);
        $this->validateRoutingExecution($routing);
        $routing->status = 'active';
        $routing->business_version++;
        $routing->updated_by_legacy_id = $this->userId($user);
        $routing->save();
    }

    public function setDefaultRouting(int $id, array $data, object $user, array $permissions, bool $superAdmin): ProductionRouting
    {
        $this->authorize($permissions, $superAdmin, 'production.routing.default');
        return $this->command('default_routing', 'routing', $data + ['id' => $id], $user, function () use ($id, $data, $user): ProductionRouting {
            $candidate = ProductionRouting::findOrFail($id);
            // Lock the complete default scope before changing either side. Updating only
            // the new default leaves the old version stale even though its business fact
            // changed, allowing an old edit screen to overwrite newer routing state.
            // 默认只在同一路线编码的各版本之间唯一（default_scope_key 唯一索引保证）；同一层级适用范围
            // 重叠的其他默认路线一并取消，避免工单按“专用 > 指定物料 > 类目”选路线时出现并列默认。
            $family = ProductionRouting::where('routing_no', $candidate->routing_no)->orderBy('id')->lockForUpdate()->get();
            $routing = $family->firstWhere('id', $id);
            if (! $routing) throw ValidationException::withMessages(['id' => '工艺路线不存在。']);
            $this->version($routing, $data);
            if ($routing->status !== 'active') throw ValidationException::withMessages(['status' => '只有已生效工艺路线可以设为默认。']);
            $this->assertRoutingManagementScope($routing);
            $scope = $this->defaultScope($routing);
            $conflicts = ProductionRouting::with('applicabilities')->where('is_default', true)->where('routing_no', '<>', $routing->routing_no)
                ->where(fn ($q) => $routing->sku_id ? $q->where('sku_id', $routing->sku_id) : $q->whereNull('sku_id'))
                ->where(fn ($q) => $routing->product_id ? $q->where('product_id', $routing->product_id) : $q->whereNull('product_id'))
                ->orderBy('id')->lockForUpdate()->get()
                ->filter(function ($other) use ($scope) {
                    $o = $this->defaultScope($other);
                    return array_intersect($scope['items'], $o['items']) || array_intersect($scope['categories'], $o['categories']);
                })->values();
            foreach ($family->where('id', '<>', $routing->id)->where('is_default', true)->concat($conflicts) as $oldDefault) {
                $oldDefault->is_default = false;
                $oldDefault->default_scope_key = null;
                $oldDefault->business_version = (int) $oldDefault->business_version + 1;
                $oldDefault->updated_by_legacy_id = $this->userId($user);
                $oldDefault->save();
            }
            $routing->is_default = true;
            $routing->default_scope_key = 'routing:'.$routing->routing_no;
            $routing->business_version++;
            $routing->updated_by_legacy_id = $this->userId($user);
            $routing->save();
            $fresh = $routing->fresh(['product', 'sku', 'applicabilities.item:id,item_code,item_name,spec,item_type,management_scope', 'applicabilities.category:id,category_code,category_name', 'operations.operation']);
            // 告知调用方哪些适用范围重叠的路线被取消了默认。
            $fresh->setAttribute('replaced_defaults', $conflicts->map(fn ($r) => ['id' => (int) $r->id, 'routing_no' => $r->routing_no, 'routing_name' => $r->routing_name])->all());
            return $fresh;
        });
    }

    public function copyRouting(int $id, array $data, object $user, array $permissions, bool $superAdmin): ProductionRouting
    {
        $this->authorize($permissions, $superAdmin, 'production.routing.create');
        return $this->command('copy_routing', 'routing', $data + ['id' => $id], $user, function () use ($id, $user): ProductionRouting {
            $candidate = ProductionRouting::findOrFail($id);
            // Every version in one routing family locks the same oldest row before MAX+1.
            // Locking only the selected source is insufficient when concurrent requests
            // copy V1 and V2; they would hold different rows and race for the same version.
            ProductionRouting::where('routing_no', $candidate->routing_no)
                ->orderBy('id')->lockForUpdate()->firstOrFail();

            // Test-only overlap widens the critical section so the independent-process
            // regression proves that both callers really contend for this family mutex.
            // It is inert outside the testing environment and never changes production timing.
            $testDelayMs = app()->environment('testing') ? max(0, (int) env('PRODUCTION_ROUTING_COPY_TEST_DELAY_MS', 0)) : 0;
            if ($testDelayMs > 0) usleep($testDelayMs * 1000);

            // The identity lookup above may establish an old REPEATABLE READ snapshot.
            // After the family mutex is acquired, both the selected source and the latest
            // family member must therefore be locking/current reads. Replacing either with
            // a plain find()/max() can make a waiting transaction miss the version just
            // committed by the previous copier and race for the same unique version.
            $source = ProductionRouting::with(['operations' => fn ($query) => $query->lockForUpdate()])->lockForUpdate()->findOrFail($id);
            $this->assertRoutingManagementScope($source);
            $latest = ProductionRouting::where('routing_no', $source->routing_no)
                ->orderByDesc('version')->lockForUpdate()->firstOrFail();
            $nextVersion = (int) $latest->version + 1;
            $copy = ProductionRouting::create([
                'routing_no' => $source->routing_no, 'routing_name' => $source->routing_name,
                'product_id' => $source->product_id,
                'sku_id' => $source->sku_id, 'version' => $nextVersion, 'status' => 'draft',
                'is_default' => false, 'remark' => $source->remark, 'business_version' => 1,
                'created_by_legacy_id' => $this->userId($user), 'updated_by_legacy_id' => $this->userId($user),
            ]);
            $copiedBySequence = collect();
            $stages = $this->routingStages($source->operations->pluck('production_stage_id'));
            foreach ($source->operations as $row) {
                // 旧版退役以后阶段可能已改归属。保留原用料、包装和接料配置，复制到未分配区等待重新选择。
                $stage = $stages->get($row->production_stage_id);
                $context = $row->execution_context ?: 'production';
                $settings = $this->operationSettings($row->parameters, $context, $row->shipment_operation_type, $row->quality_mode);
                $newRow = $copy->operations()->create($row->only([
                    'operation_id', 'sequence', 'is_key_operation', 'remark',
                    'output_mode', 'quality_mode', 'work_mode', 'allow_continue_without_warehouse',
                    'packaging_scheme_id', 'packaging_materials',
                ]) + $settings + [
                    'production_stage_id' => $stage?->execution_context === $context ? $stage->id : null,
                    'execution_context' => $context,
                ]);
                $copiedBySequence->put((int) $row->sequence, $newRow);
            }
            foreach ($source->operations as $row) {
                $newRow = $copiedBySequence->get((int) $row->sequence);
                foreach ($row->materialSupplyRules as $rule) {
                    $targetSequence = optional($source->operations->firstWhere('id', $rule->target_routing_operation_id))->sequence;
                    $newTarget = $copiedBySequence->get((int) $targetSequence);
                    if ($newTarget) $newRow->materialSupplyRules()->create($rule->only([
                        'component_item_id', 'required_qty_ratio', 'supply_mode', 'requires_delivery',
                        'participates_in_kitting', 'allow_partial_delivery', 'delivery_location_type', 'business_version',
                    ]) + ['target_routing_operation_id' => $newTarget->id]);
                }
            }
            foreach ($source->applicabilities()->get() as $scope) {
                $copy->applicabilities()->create($scope->only(['scope_type', 'item_id', 'item_category_id', 'scope_key']));
            }
            return $copy->load(['product', 'sku', 'applicabilities.item:id,item_code,item_name,spec,item_type,management_scope', 'applicabilities.category:id,category_code,category_name', 'operations.operation']);
        });
    }

    public function retireRouting(int $id, array $data, object $user, array $permissions, bool $superAdmin): ProductionRouting
    {
        $this->authorize($permissions, $superAdmin, 'production.routing.activate');
        return $this->command('retire_routing', 'routing', $data + ['id' => $id], $user, function () use ($id, $data, $user): ProductionRouting {
            $routing = ProductionRouting::lockForUpdate()->findOrFail($id);
            $this->version($routing, $data);
            if ($routing->status !== 'active') throw ValidationException::withMessages(['status' => '只有已生效工艺路线可以退役。']);
            $routing->status = 'retired';
            $routing->is_default = false;
            $routing->default_scope_key = null;
            $routing->business_version++;
            $routing->updated_by_legacy_id = $this->userId($user);
            $routing->save();
            return $routing->fresh(['product', 'sku', 'applicabilities.item:id,item_code,item_name,spec,item_type,management_scope', 'applicabilities.category:id,category_code,category_name', 'operations.operation']);
        });
    }

    public function deleteRouting(int $id, array $data, object $user, array $permissions, bool $superAdmin): array
    {
        $this->authorize($permissions, $superAdmin, 'production.routing.delete');
        return $this->deleteCommand('delete_routing', 'routing', $id, $data, $user, function () use ($id, $data): void {
            $routing = ProductionRouting::query()->lockForUpdate()->findOrFail($id);
            $this->version($routing, $data);
            if ($routing->status !== 'draft' || $routing->is_default) {
                throw ValidationException::withMessages(['status' => '只有从未生效、未设为默认的工艺路线草稿可以删除。']);
            }

            $routingOperationIds = DB::table('erp_production_routing_operations')
                ->where('routing_id', $routing->id)->lockForUpdate()->pluck('id');
            $referenced = $routingOperationIds->isNotEmpty() && (
                    DB::table('erp_material_lots')->whereIn('stage_id', $routingOperationIds)->exists()
                    || DB::table('erp_routing_operation_material_supply_rules')
                        ->whereNotIn('routing_operation_id', $routingOperationIds)
                        ->whereIn('target_routing_operation_id', $routingOperationIds)->exists()
                );
            // 草稿也可能已在 BOM 配置或历史作业中留有真实关联，不能依靠无外键列或 SET NULL 删除来丢失追溯。
            foreach (['erp_boms', 'erp_mfg_work_orders', 'erp_shipment_packing_operations'] as $table) {
                $referenced = $referenced || DB::table($table)->where('routing_id', $id)->exists();
            }
            if ($routingOperationIds->isNotEmpty()) {
                foreach (['erp_bom_operation_standards', 'erp_mfg_work_order_operations', 'erp_shipment_packing_operations'] as $table) {
                    $referenced = $referenced || DB::table($table)->whereIn('routing_operation_id', $routingOperationIds)->exists();
                }
                foreach (['erp_items', 'erp_item_material_policies'] as $table) {
                    $referenced = $referenced || DB::table($table)->whereIn('serial_generation_routing_operation_id', $routingOperationIds)->exists();
                }
            }
            if ($referenced) {
                throw ValidationException::withMessages(['routing' => '该工艺路线或其节点已被生产配置、需求、工单或库存归属引用，不能删除。']);
            }

            // 供应规则的目标节点外键为 restrict，先清理本草稿内部规则，再由路线外键级联删除节点。
            if ($routingOperationIds->isNotEmpty()) {
                DB::table('erp_routing_operation_material_supply_rules')
                    ->whereIn('routing_operation_id', $routingOperationIds)->delete();
            }
            ProductionRoutingApplicability::query()->where('routing_id', $routing->id)->delete();
            $routing->delete();
        });
    }

    public function selector(string $type, array $filters, array $permissions, bool $superAdmin): LengthAwarePaginator
    {
        $this->authorize($permissions, $superAdmin, ['production.operation.view', 'production.routing.view', 'production.work_order.create', 'production.tech.manage']);
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $ids = $type === 'items' ? ($filters['ids'] ?? null) : null;
        $perPage = $ids !== null ? max(1, count($ids)) : min(50, max(1, (int) ($filters['per_page'] ?? 10)));
        $query = match ($type) {
            'items' => app(ItemManagementScopeService::class)->applyScope(Item::query()->with(['unit:id,unit_name,symbol', 'category:id,category_name']), 'factory')->where('status', 'enabled')
                ->where(function ($items) use ($filters): void {
                    $items->where('is_production_item', true);
                    if (($filters['purpose'] ?? null) === 'routing') {
                        $items->orWhere(fn ($direct) => $direct->where('is_stock_item', true)->where('item_type', '!=', 'service')
                            ->where(fn ($strategy) => $strategy->where('manufacturing_strategy', 'purchase')
                                ->orWhere(fn ($legacy) => $legacy->where(fn ($empty) => $empty->whereNull('manufacturing_strategy')->orWhereIn('manufacturing_strategy', ['', 'unspecified']))
                                    ->where('is_purchase_item', true)->where('is_production_item', false))));
                    }
                })
                ->when($filters['category_id'] ?? null, fn ($q, $categoryId) => $q->whereIn('category_id', [$categoryId, ...app(ItemCategoryApplicationService::class)->descendantIds((int) $categoryId)]))
                ->when($filters['item_type'] ?? null, fn ($q, $itemType) => $q->where('item_type', $itemType))
                ->when($keyword, fn ($q) => $q->where(fn ($x) => $x->where('item_code', 'like', "%{$keyword}%")->orWhere('item_name', 'like', "%{$keyword}%")->orWhere('spec', 'like', "%{$keyword}%")->orWhere('model', 'like', "%{$keyword}%")))->orderBy('item_name')->orderBy('id'),
            'operations' => ProductionOperation::query()->where('status', 'enabled')
                ->when(isset($filters['is_public']) && $filters['is_public'] !== '', fn ($q) => $q->where('is_public', (bool) $filters['is_public']))
                ->when($keyword, fn ($q) => $q->where(fn ($x) => $x->where('operation_no', 'like', "%{$keyword}%")->orWhere('operation_name', 'like', "%{$keyword}%")))->orderBy('sort')->orderBy('id'),
            'products' => Product::query()->where('status', 'enabled')
                ->when($keyword, fn ($q) => $q->where(fn ($x) => $x->where('product_code', 'like', "%{$keyword}%")->orWhere('product_name', 'like', "%{$keyword}%")))->orderBy('product_name'),
            'skus' => Sku::query()->where('status', 'enabled')
                ->when($keyword, fn ($q) => $q->where(fn ($x) => $x->where('sku_code', 'like', "%{$keyword}%")->orWhere('sku_name', 'like', "%{$keyword}%")))->orderBy('sku_name'),
            'routings' => ProductionRouting::with('applicabilities.item:id,item_code,item_name', 'applicabilities.category:id,category_name')->where('status', 'active')
                ->when($filters['output_item_id'] ?? null, fn ($q, $id) => $q->applicableToItem((int) $id))
                ->when($keyword, fn ($q) => $q->where(fn ($x) => $x->where('routing_no', 'like', "%{$keyword}%")->orWhere('routing_name', 'like', "%{$keyword}%")))->orderByDesc('is_default')->orderByDesc('version'),
            default => throw ValidationException::withMessages(['type' => '不支持的生产主数据选择器类型。']),
        };
        if ($ids !== null) $query->whereIn('id', $ids);
        return $query->paginate($perPage);
    }

    /**
     * 物料自动选用的路线：先按适用层级取最高一层（限定 SKU > 指定物料 > 最近的类目 > 上级类目），
     * 层内只有一条直接用；多条时取默认路线；仍不唯一由调用方阻断，要求明确指定。
     */
    public function defaultRoutingMatches(int $itemId, ?int $productId, ?int $skuId, bool $lock = true): \Illuminate\Support\Collection
    {
        $categories = ProductionRoutingApplicability::categoryChain($itemId);
        $item = Item::find($itemId);
        $allowShipmentOnly = $item && app(ShipmentDirectSourcePolicy::class)->allowsShipmentOnlyRouting($item);
        $candidates = ProductionRouting::with(['product', 'sku', 'operations.operation', 'applicabilities'])
            ->where('status', 'active')->applicableToItem($itemId)
            // 类目可同时包含外购和自制；纯发货路线不能挤掉自制品的生产路线。
            ->when(! $allowShipmentOnly, fn ($q) => $q->whereHas('operations', fn ($op) => $op
                ->where('execution_context', 'production')->orWhereNull('execution_context')))
            ->where(fn ($q) => $q->whereNull('sku_id')->when($skuId, fn ($x) => $x->orWhere('sku_id', $skuId)))
            ->where(fn ($q) => $q->whereNull('product_id')->when($productId, fn ($x) => $x->orWhere('product_id', $productId)))
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        if ($candidates->isEmpty()) return $candidates;
        return $this->rankDefaultRoutings($candidates, $itemId, $categories);
    }

    /** 发货查询按当前候选明细批量匹配，默认路线的排序仍与单物料入口共用。 */
    public function defaultRoutingMatchesForShipmentLines(\Illuminate\Support\Collection $lines): array
    {
        $lines = new \Illuminate\Database\Eloquent\Collection($lines->all());
        if ($lines->isEmpty()) return [];
        $lines->loadMissing(['item', 'orderLine']);
        return $this->batchDefaultRoutingMatches($lines, true);
    }

    /** 半成品选择器只查询当前页。与工单规划一致，BOM 上仍适用的生效生产路线优先。 */
    public function defaultRoutingMatchesForItems(\Illuminate\Support\Collection $items, array $bomRoutingIds = []): array
    {
        return $items->isEmpty() ? [] : $this->batchDefaultRoutingMatches($items, false, $bomRoutingIds);
    }

    private function batchDefaultRoutingMatches(\Illuminate\Support\Collection $lines, bool $shipment, array $bomRoutingIds = []): array
    {
        $parents = [];
        $pending = $lines->pluck($shipment ? 'item.category_id' : 'category_id')->filter()->unique()->all();
        for ($depth = 0; $pending !== [] && $depth < 20; $depth++) {
            $rows = DB::table('erp_item_categories')->whereIn('id', $pending)->pluck('parent_id', 'id');
            foreach ($pending as $id) $parents[(int) $id] = (int) ($rows[$id] ?? 0);
            $pending = array_values(array_diff($rows->filter()->unique()->all(), array_keys($parents)));
        }
        $chains = [];
        foreach ($lines as $line) {
            $chain = []; $id = (int) ($shipment ? $line->item?->category_id : $line->category_id);
            while ($id > 0 && ! in_array($id, $chain, true) && count($chain) < 20) {
                $chain[] = $id; $id = $parents[$id] ?? 0;
            }
            $chains[$line->id] = $chain;
        }
        $routes = ProductionRouting::query()->where('status', 'active')
            ->whereHas('applicabilities', fn ($q) => $q->whereIn('item_id', $lines->pluck($shipment ? 'item_id' : 'id'))
                ->orWhereIn('item_category_id', collect($chains)->flatten()->unique()->all() ?: [0]))
            ->with($shipment
                ? ['product', 'sku', 'applicabilities', 'operations.operation', 'operations.materialSupplyRules', 'operations.stage', 'operations.packagingScheme']
                : ['applicabilities', 'operations:id,routing_id,execution_context'])
            ->orderBy('id')->get();
        $matches = [];
        foreach ($lines as $line) {
            $itemId = (int) ($shipment ? $line->item_id : $line->id);
            $categories = $chains[$line->id];
            $orderLine = $shipment ? $line->orderLine : null;
            $allowShipmentOnly = $shipment && $line->item && app(ShipmentDirectSourcePolicy::class)->allowsShipmentOnlyRouting($line->item);
            $candidates = $routes->filter(fn ($route) => ($allowShipmentOnly || $route->operations->contains(fn ($op) => $op->execution_context === null || $op->execution_context === 'production'))
                && $route->applicabilities->contains(fn ($a) => (int) $a->item_id === $itemId
                    || ($a->item_category_id !== null && in_array((int) $a->item_category_id, $categories ?: [0], true))));
            if (! empty($bomRoutingIds[$itemId]) && $candidates->contains('id', $bomRoutingIds[$itemId])) {
                $matches[$line->id] = $candidates->where('id', $bomRoutingIds[$itemId])->values();
                continue;
            }
            $candidates = $candidates->filter(fn ($route) => ($route->sku_id === null || ($orderLine?->sku_id && (int) $route->sku_id === (int) $orderLine->sku_id))
                && ($route->product_id === null || ($orderLine?->product_id && (int) $route->product_id === (int) $orderLine->product_id)));
            $matches[$line->id] = $this->rankDefaultRoutings($candidates, $itemId, $categories);
        }
        return $matches;
    }

    private function rankDefaultRoutings(\Illuminate\Support\Collection $candidates, int $itemId, array $categories): \Illuminate\Support\Collection
    {
        if ($candidates->isEmpty()) return $candidates;
        $rank = function ($row) use ($itemId, $categories): int {
            $base = $row->sku_id ? 10000 : 0;
            if ($row->applicabilities->contains(fn ($a) => (int) $a->item_id === $itemId)) return $base + 1000;
            $depth = $row->applicabilities->map(fn ($a) => array_search((int) $a->item_category_id, $categories, true))->filter(fn ($i) => $i !== false)->min();
            return $base + 100 - (int) $depth;
        };
        $highest = $candidates->max($rank);
        $top = $candidates->filter(fn ($row) => $rank($row) === $highest)->values();
        if ($top->count() === 1) return $top;
        $defaults = $top->where('is_default', true)->values();
        return $defaults->isNotEmpty() ? $defaults : $top;
    }

    /** 路线适用范围（物料、类目），用于默认路线的重叠判断。 */
    private function defaultScope(ProductionRouting $routing): array
    {
        $scopes = $routing->relationLoaded('applicabilities') ? $routing->applicabilities : $routing->applicabilities()->get();
        return [
            'items' => $scopes->where('scope_type', 'item')->pluck('item_id')->map(fn ($id) => (int) $id)->values()->all(),
            'categories' => $scopes->where('scope_type', 'category')->pluck('item_category_id')->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }

    /** 详情、保存和命令重放都补齐老路线默认值，分类名仅挂在响应中。 */
    private function presentRouting(ProductionRouting $routing): ProductionRouting
    {
        $routing->loadMissing('operations.stage');
        $labels = $this->supplyCategoryLabels($routing);
        foreach ($routing->operations as $node) {
            $node->setAttribute('stage_sort', $node->stage?->sort);
            $node->setAttribute('stage_execution_context', $node->stage?->execution_context);
            $parameters = $this->supplySettings($node->parameters, $node->execution_context ?: 'production') + (array) $node->parameters;
            if ($node->execution_context === 'shipment') {
                $parameters['capabilities'] = ShipmentOperationCapabilities::fromRoutingNode($node);
            }
            $node->parameters = $parameters;
            $node->setAttribute('category_labels', $labels->only(array_column($node->parameters['category_supply_rules'], 'category_id')));
        }
        return $routing;
    }

    /**
     * 路线不带产出物料：产出取实际生产/发货的物料（$forItemId）。入库工序（只能是最后一道车间工序）
     * 产出的也是这个物料，中间半成品由多层 BOM 的独立工单负责。
     */
    public function snapshot(ProductionRouting $routing, ?int $forItemId = null, ?Item $loadedItem = null): array
    {
        $snapshot = $this->routingSnapshot($routing);
        $item = $loadedItem ?? ($forItemId ? Item::query()->find($forItemId, ['id', 'item_code', 'item_name']) : null);
        $snapshot = array_merge($snapshot, ['output_item_id' => $item ? (int) $item->id : null,
            'output_item_code' => $item?->item_code, 'output_item_name' => $item?->item_name]);
        $snapshot['operations'] = array_map(function (array $op) use ($item): array {
            $stocks = $item && $op['execution_context'] === 'production' && in_array($op['output_mode'], ['warehouse_optional', 'warehouse_required'], true);
            return array_merge($op, ['output_item_id' => $stocks ? (int) $item->id : null,
                'output_item_code' => $stocks ? $item->item_code : null, 'output_item_name' => $stocks ? $item->item_name : null]);
        }, $snapshot['operations']);
        return $snapshot;
    }

    /** 共用路线不自带某个商品的提成。现货初选和重选都在拿到具体销售行后冻结发货节点。 */
    public function shipmentSnapshot(ProductionRouting $routing, SalesShipmentLine $line): array
    {
        $snapshot = $this->snapshot($routing, (int) $line->item_id);
        $standards = app(PerformancePlanRateService::class)->shipmentStandards((int) $routing->id, (int) $line->item_id, $line->orderLine);
        foreach ($snapshot['operations'] as &$node) {
            if ($node['execution_context'] !== 'shipment') continue;
            $standard = $standards[$node['routing_operation_id']] ?? [];
            $node['performance_rate'] = $standard['performance_rate'] ?? null;
            $node['pricing_mode'] = $standard['pricing_mode'] ?? 'sales_ratio';
            $node['fixed_unit_price'] = $standard['fixed_unit_price'] ?? null;
            $node['performance_source'] = $standard['performance_source'] ?? 'missing';
            $node['performance_template'] = $standard['performance_template'] ?? null;
        }
        unset($node);
        return $snapshot;
    }

    private function routingSnapshot(ProductionRouting $routing): array
    {
        $routing->loadMissing(['product', 'sku', 'operations.operation', 'operations.materialSupplyRules', 'operations.stage', 'operations.packagingScheme']);
        $labels = $this->supplyCategoryLabels($routing);
        return [
            'routing_id' => (int) $routing->id, 'routing_no' => $routing->routing_no,
            'routing_name' => $routing->routing_name, 'version' => (int) $routing->version,
            // Execution may stop at a stock-prebuild target while this historical
            // route still contains later production. Consumers must compare the
            // counts before treating a copied/truncated list as a finished route.
            'snapshot_scope' => 'complete_route',
            'operation_count' => $routing->operations->count(),
            'production_operation_count' => $routing->operations->filter(fn ($row) => ($row->execution_context ?: 'production') === 'production')->count(),
            'operations' => $routing->operations->map(fn ($row) => [
                'routing_operation_id' => (int) $row->id, 'operation_id' => (int) $row->operation_id,
                'operation_no' => $row->operation?->operation_no, 'operation_name' => $row->operation?->operation_name,
                'is_public' => (bool) $row->operation?->is_public,
                'sequence' => (int) $row->sequence,
                'parameters' => $this->snapshotParameters($row),
                'category_labels' => $row->execution_context === 'shipment' ? []
                    : $labels->only(array_column($row->parameters['category_supply_rules'] ?? [], 'category_id'))->all(),
                'is_key_operation' => (bool) $row->is_key_operation, 'remark' => $row->remark,
                'production_stage_id' => $row->production_stage_id ? (int) $row->production_stage_id : null,
                'stage_code' => $row->stage?->code, 'stage_name' => $row->stage?->name,
                'stage_sort' => $row->stage?->sort, 'stage_execution_context' => $row->stage?->execution_context,
                'execution_context' => $row->execution_context ?: 'production',
                'shipment_operation_type' => $row->execution_context === 'shipment'
                    ? ShipmentOperationCapabilities::deriveLegacyType(ShipmentOperationCapabilities::fromRoutingNode($row), $row->shipment_operation_type) : null,
                'packaging_scheme_id' => $row->packaging_scheme_id ? (int) $row->packaging_scheme_id : null,
                'packaging_scheme_code' => $row->packagingScheme?->code, 'packaging_scheme_name' => $row->packagingScheme?->name,
                // 商品相关比例分别由工单规划或 shipmentSnapshot 按实际销售对象写入。
                'performance_rate' => null,
                'packaging_materials' => (array) ($row->packaging_materials ?? []),
                'auto_assignment_enabled' => (bool) $row->operation?->auto_assignment_enabled,
                'setup_standard_minutes' => null,
                'unit_standard_minutes' => null,
                'output_mode' => $row->output_mode ?: 'flow_only',
                'quality_mode' => $row->quality_mode ?: 'none',
                'work_mode' => $row->work_mode ?: 'manual',
                'allow_continue_without_warehouse' => (bool) $row->allow_continue_without_warehouse,
                'material_supply_rules' => $row->materialSupplyRules->map(fn ($rule) => [
                    'rule_id' => (int) $rule->id,
                    'component_item_id' => (int) $rule->component_item_id,
                    'target_routing_operation_id' => (int) $rule->target_routing_operation_id,
                    'required_qty_ratio' => (float) $rule->required_qty_ratio,
                    'supply_mode' => $rule->supply_mode,
                    'requires_delivery' => (bool) $rule->requires_delivery,
                    'participates_in_kitting' => (bool) $rule->participates_in_kitting,
                    'allow_partial_delivery' => (bool) $rule->allow_partial_delivery,
                    'delivery_location_type' => $rule->delivery_location_type,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** 分类名只用于展示与快照。读取草稿时保留已停用分类，保存与生效另做加锁复核。 */
    private function supplyCategoryLabels(ProductionRouting $routing): \Illuminate\Support\Collection
    {
        $ids = $routing->operations->flatMap(fn ($node) => $node->execution_context === 'shipment'
            ? [] : array_column($node->parameters['category_supply_rules'] ?? [], 'category_id'))->unique();
        if ($ids->isEmpty()) return collect();
        return DB::table('erp_item_categories')->where('category_type', 'item')->where('management_scope', 'factory')
            ->whereIn('id', $ids)->get(['id', 'category_name', 'status'])
            ->mapWithKeys(fn ($row) => [$row->id => $row->category_name.($row->status === 'enabled' ? '' : '（已停用）')]);
    }

    private function supplySettings(?array $parameters, string $context): array
    {
        if ($context !== 'production') return self::SUPPLY_DEFAULTS;
        $settings = array_intersect_key($parameters ?? [], self::SUPPLY_DEFAULTS) + self::SUPPLY_DEFAULTS;
        $booleans = [true, false, 0, 1, '0', '1'];
        foreach (['is_default_material_operation', 'default_enabled'] as $key) {
            if (! in_array($settings[$key], $booleans, true)) {
                throw ValidationException::withMessages(['operations' => '默认接料与默认跳过必须是有效的开关值。']);
            }
            $settings[$key] = (bool) $settings[$key];
        }
        $rules = $settings['category_supply_rules'];
        if (! is_array($rules) || ! array_is_list($rules)) {
            throw ValidationException::withMessages(['operations' => '分类供料规则必须是列表。']);
        }
        foreach ($rules as $index => $rule) {
            $id = $rule['category_id'] ?? null;
            if ((! is_int($id) && ! is_string($id)) || (int) $id < 1 || (string) (int) $id !== (string) $id) {
                throw ValidationException::withMessages(['operations' => '分类供料规则请选择有效的物料分类。']);
            }
            $mode = $rule['supply_mode'] ?? null;
            $delivery = $mode === 'dedicated_delivery';
            if (! $delivery && ! in_array($mode, MaterialDeliveryService::NOT_DELIVERED, true)) {
                throw ValidationException::withMessages(['operations' => '请选择有效的分类供料方式。']);
            }
            foreach (['requires_delivery', 'participates_in_kitting', 'allow_partial_delivery'] as $key) {
                if (array_key_exists($key, $rule) && ! in_array($rule[$key], $booleans, true)) {
                    throw ValidationException::withMessages(['operations' => '分类供料的配送和齐套开关值无效。']);
                }
            }
            if (isset($rule['requires_delivery']) && (bool) $rule['requires_delivery'] !== $delivery) {
                throw ValidationException::withMessages(['operations' => '是否配送必须与分类供应方式保持一致。']);
            }
            $settings['category_supply_rules'][$index] = [
                'category_id' => (int) $id, 'supply_mode' => $mode, 'requires_delivery' => $delivery,
                'participates_in_kitting' => $delivery && (bool) ($rule['participates_in_kitting'] ?? true),
                'allow_partial_delivery' => (bool) ($rule['allow_partial_delivery'] ?? false),
            ];
        }
        return $settings;
    }

    private function snapshotParameters(ProductionRoutingOperation $node): array
    {
        $context = $node->execution_context ?: 'production';
        $parameters = $this->supplySettings($node->parameters, $context) + (array) $node->parameters;
        // 生产工序默认冻结关闭。发货端保留缺键与显式关闭的区别，只有包装作业会应用默认分类。
        if ($context === 'production') {
            $parameters += ['actual_material_report' => self::ACTUAL_MATERIAL_OFF];
        } else {
            $parameters['capabilities'] = ShipmentOperationCapabilities::fromRoutingNode($node);
        }
        return $parameters;
    }

    private function operationSettings(?array $parameters, string $context, ?string $legacyType, ?string $qualityMode): array
    {
        $parameters = $this->supplySettings($parameters, $context) + (array) $parameters;
        unset($parameters['category_labels']);
        $type = null;
        if ($context === 'shipment') {
            $capabilities = $parameters['capabilities'] ?? null;
            if ($capabilities !== null) {
                // 单独校验能力，避免 Laravel 子键过滤丢失 parameters.text、实耗及旧版扩展字段。
                \Illuminate\Support\Facades\Validator::make(['capabilities' => $capabilities], [
                    'capabilities' => 'array:supports_inspect_complete,requires_packaging,is_dispatch_step',
                    'capabilities.*' => 'boolean',
                ], ['capabilities.array' => '发货作业能力配置无效。', 'capabilities.*.boolean' => '发货作业能力必须使用开关值。'])->validate();
            }
            $parameters['capabilities'] = ShipmentOperationCapabilities::normalize($capabilities, $legacyType, $qualityMode);
            // 包装在包裹作业中完成，交付在确认发运时完成。合并为同一节点会跳过包装执行。
            if ($parameters['capabilities']['requires_packaging'] && $parameters['capabilities']['is_dispatch_step']) {
                throw ValidationException::withMessages(['operations' => '包装作业与发运/装车交付环节不能同时勾在同一道工序，请拆分为先后两道工序。']);
            }
            $type = ShipmentOperationCapabilities::deriveLegacyType($parameters['capabilities'], $legacyType);
        } else {
            unset($parameters['capabilities']);
        }
        return ['parameters' => $this->reportParameters($parameters, $context), 'shipment_operation_type' => $type];
    }

    private function reportParameters(array $parameters, string $context): array
    {
        $report = $parameters['actual_material_report'] ?? [];
        if (! is_array($report) || ($report && array_is_list($report))
            || ! in_array($report['enabled'] ?? false, [false, true, 0, 1, '0', '1'], true)) {
            throw ValidationException::withMessages(['operations' => '现场按实申报材料配置格式无效。']);
        }
        if (empty($report['enabled'])) {
            if ($context === 'production' || array_key_exists('actual_material_report', $parameters)) {
                $parameters['actual_material_report'] = self::ACTUAL_MATERIAL_OFF;
            }
            return $parameters;
        }
        $ids = $report['category_ids'] ?? null;
        if (! is_array($ids) || ! array_is_list($ids) || ! $ids) {
            throw ValidationException::withMessages(['operations' => '开启现场按实登记用料后，请至少选择 1 个允许申报的物料分类。']);
        }
        foreach ($ids as $id) {
            if ((! is_int($id) && ! is_string($id)) || ! ctype_digit((string) $id)
                || (int) $id < 1 || (string) (int) $id !== (string) $id) {
                throw ValidationException::withMessages(['operations' => '现场按实申报材料的物料分类无效。']);
            }
        }
        $required = $report['required_before_complete'] ?? false;
        if (! in_array($required, [false, true, 0, 1, '0', '1'], true)) {
            throw ValidationException::withMessages(['operations' => '请选择完工前是否必须登记实耗材料。']);
        }
        $parameters['actual_material_report'] = [
            'enabled' => true, 'category_ids' => array_values(array_unique(array_map('intval', $ids))),
            'required_before_complete' => (bool) $required,
        ];
        return $parameters;
    }

    /** 阶段维护持有排他锁。保存、单独启用均按同一顺序锁定最新档案，避免用旧快照启用已变更的阶段。 */
    private function routingStages(\Illuminate\Support\Collection $ids): \Illuminate\Support\Collection
    {
        return ProductionStage::query()->whereIn('id', $ids->filter()->unique())->orderBy('id')
            ->sharedLock()->get()->keyBy('id');
    }

    private function enabledStage(\Illuminate\Support\Collection $stages, ?int $id, int $sequence): ProductionStage
    {
        if (! $id) {
            throw ValidationException::withMessages(['operations' => "顺序号 {$sequence} 的工序尚未选择所属阶段，请先选择启用的阶段。"]);
        }
        $stage = $stages->get($id);
        if (! $stage || $stage->status !== 'enabled') {
            throw ValidationException::withMessages(['operations' => "顺序号 {$sequence} 的工序所属阶段不存在或已停用，请重新选择。"]);
        }
        if (! in_array($stage->execution_context, ['production', 'shipment'], true)) {
            throw ValidationException::withMessages(['operations' => "阶段【{$stage->name}】的业务环节无效，请先维护阶段档案。"]);
        }
        return $stage;
    }

    private function lastProductionSequence(\Illuminate\Support\Collection $nodes): ?int
    {
        $last = $nodes->where('execution_context', 'production')->max('sequence');
        $firstShipment = $nodes->where('execution_context', 'shipment')->min('sequence');
        if ($last !== null && $firstShipment !== null && (int) $last >= (int) $firstShipment) {
            throw ValidationException::withMessages(['operations' => '发货执行工序必须排在所有车间工单工序之后。']);
        }
        return $last === null ? null : (int) $last;
    }

    private function syncOperations(ProductionRouting $routing, array $rows, object $user): void
    {
        $previous = $routing->operations()->lockForUpdate()->get()->keyBy('id');
        $stages = $this->routingStages(collect($rows)->pluck('production_stage_id')->concat($previous->pluck('production_stage_id')));
        $retainedIds = [];
        foreach ($rows as &$row) {
            if (isset($row['id'])) {
                $id = (int) $row['id'];
                if (! $previous->has($id)) throw ValidationException::withMessages(['operations' => '工序明细标识不属于当前草稿路线。']);
                if (isset($retainedIds[$id])) throw ValidationException::withMessages(['operations' => '同一工序明细不能重复提交。']);
                $retainedIds[$id] = true;
            }
            // 工时与提成在 BOM 里按节点维护，路线保存不再接受这些字段。
            unset($row['performance_rate'], $row['pricing_mode'], $row['fixed_unit_price'],
                $row['standard_minutes'], $row['setup_standard_minutes'], $row['unit_standard_minutes']);
            $existing = isset($row['id']) ? $previous->get((int) $row['id']) : null;
            if (! array_key_exists('production_stage_id', $row)) $row['production_stage_id'] = $existing?->production_stage_id;
            if (! $row['production_stage_id'] && $existing && ! $existing->production_stage_id) {
                // 存量未分阶段的草稿（含旧版复制）可以继续保存，不能借此绕过阶段切换业务环节。
                $row['execution_context'] = $existing->execution_context ?: 'production';
            } else {
                $stage = $this->enabledStage($stages, $row['production_stage_id'], (int) $row['sequence']);
                $row['execution_context'] = $stage->execution_context;
            }
            if ($row['execution_context'] === 'shipment') {
                $row['output_mode'] = 'flow_only';
                $row['allow_continue_without_warehouse'] = true;
            }
            if ($existing && $existing->execution_context !== $row['execution_context']) {
                $row['quality_mode'] ??= 'none';
            }
            $row['packaging_scheme_id'] = $row['packaging_scheme_id'] ?? null;
            // 旧客户端只提交 text，新客户端也可以单独更新实耗配置。仅同一节点合并未提交的参数。
            $parameters = $row['parameters'] ?? [];
            $legacyType = $row['shipment_operation_type'] ?? null;
            if ($existing && (int) $existing->operation_id === (int) $row['operation_id']
                && $existing->execution_context === $row['execution_context']) {
                $previousParameters = $existing->parameters ?? [];
                // 旧客户端可通过改类型切换语义，未传类型的局部编辑则保留原组合和显式实耗配置。
                if (! array_key_exists('shipment_operation_type', $row)) {
                    $legacyType = $existing->shipment_operation_type;
                } elseif ($existing->shipment_operation_type !== $legacyType) {
                    unset($previousParameters['capabilities']);
                }
                $parameters = array_replace($previousParameters, $parameters);
            }
            $row = array_replace($row, $this->operationSettings($parameters, $row['execution_context'], $legacyType,
                $row['quality_mode'] ?? $existing?->quality_mode ?? 'none'));
            unset($row['output_item_id']);
            $row['packaging_materials'] = $row['packaging_materials'] ?? [];
            \Illuminate\Support\Facades\Validator::make(['materials' => $row['packaging_materials']], [
                'materials' => 'array', 'materials.*.component_item_id' => 'required|integer|min:1|distinct',
                'materials.*.base_qty_per_output_unit' => ProductionProcessCatalogService::PACKAGING_QUANTITY_RULES,
            ])->validate();
            $row['packaging_materials'] = array_map(fn ($material) => [
                'component_item_id' => (int) $material['component_item_id'],
                'base_qty_per_output_unit' => (string) $material['base_qty_per_output_unit'],
            ], array_values($row['packaging_materials']));
            $this->validatePackaging($row);
            if ($row['execution_context'] === 'shipment' && ($row['material_supply_rules'] ?? []) !== []) throw ValidationException::withMessages(['operations' => '包装用料按基础单位数量配置，不能混用生产BOM用量占比。']);
        }
        unset($row);
        // 工序不指定产出物料：只有最后一道车间工序可以入库，入的是工单物料本身。
        $lastProduction = $this->lastProductionSequence(collect($rows));
        foreach ($rows as $row) {
            if ($row['execution_context'] === 'production' && (int) $row['sequence'] !== (int) $lastProduction
                && in_array($row['output_mode'] ?? 'flow_only', ['warehouse_optional', 'warehouse_required'], true)) {
                throw ValidationException::withMessages(['operations' => '只有最后一道车间工序可以入库（产出本物料）。中间半成品请建成独立物料，在 BOM 中作为子件单独开工单；不入库的设为虚拟件。']);
            }
        }
        $this->validatePackagingReferences(collect($rows));
        $sequences = collect($rows)->pluck('sequence');
        if ($sequences->duplicates()->isNotEmpty()) throw ValidationException::withMessages(['operations' => '同一路线的工序顺序号不能重复。']);
        $enabled = ProductionOperation::whereIn('id', collect($rows)->pluck('operation_id'))->where('status', 'enabled')->count();
        if ($enabled !== count(array_unique(collect($rows)->pluck('operation_id')->all()))) throw ValidationException::withMessages(['operations' => '存在无效或已停用的工序。']);
        $componentIds = collect($rows)->flatMap(fn ($row) => $row['material_supply_rules'] ?? [])->pluck('component_item_id')->unique();
        $this->assertProductionItems($componentIds->all(), 'operations');
        if (Item::whereIn('id', $componentIds)->where('status', 'enabled')->count() !== $componentIds->count()) {
            throw ValidationException::withMessages(['operations' => '工序用料包含不存在或已停用的物料。']);
        }
        $removedIds = $previous->keys()->diff(array_keys($retainedIds));
        $this->assertConditionBindings($routing, $previous, $rows, $removedIds->all());
        if ($removedIds->isNotEmpty()) {
            // 仅清理真正删除节点的关联；保留节点的 BOM 工时与提成仍引用原 ID。
            DB::table('erp_routing_operation_material_supply_rules')->whereIn('routing_operation_id', $previous->keys())
                ->where(fn ($query) => $query->whereIn('routing_operation_id', $removedIds)->orWhereIn('target_routing_operation_id', $removedIds))->delete();
            DB::table('erp_bom_operation_standards')->whereIn('routing_operation_id', $removedIds)->delete();
            $routing->operations()->whereIn('id', $removedIds)->delete();
        }
        // (routing_id, sequence) 唯一，且 sequence 是 unsigned int；先移到新旧顺序号之外，允许互换顺序。
        $temporarySequence = max((int) $previous->max('sequence'), (int) $sequences->max());
        if ($temporarySequence + count($retainedIds) > 4294967295) throw ValidationException::withMessages(['operations' => '工序顺序号超出可调整范围，请联系管理员。']);
        foreach (array_keys($retainedIds) as $id) {
            $previous->get($id)->update(['sequence' => ++$temporarySequence]);
        }
        $savedBySequence = collect();
        foreach (collect($rows)->sortBy('sequence')->values() as $row) {
            $existing = isset($row['id']) ? $previous->get((int) $row['id']) : null;
            $attributes = array_replace(collect($row)->only([
                'operation_id', 'sequence', 'parameters', 'is_key_operation', 'remark',
                'output_mode', 'quality_mode', 'work_mode', 'allow_continue_without_warehouse',
                'production_stage_id', 'execution_context', 'shipment_operation_type', 'packaging_scheme_id', 'packaging_materials',
            ])->all(), [
                'output_mode' => $row['output_mode'] ?? 'flow_only',
                'quality_mode' => $row['quality_mode'] ?? $existing?->quality_mode ?? 'none',
                'work_mode' => $row['work_mode'] ?? $existing?->work_mode ?? 'manual',
                'allow_continue_without_warehouse' => (bool) ($row['allow_continue_without_warehouse'] ?? true),
                'is_key_operation' => (bool) ($row['is_key_operation'] ?? false),
            ]);
            if ($existing && ((int) $existing->operation_id !== (int) $attributes['operation_id'] || $existing->execution_context !== $attributes['execution_context'])) {
                // 节点 ID 保留不代表工序身份不变，旧工时/提成不能随换工序迁移。
                DB::table('erp_bom_operation_standards')->where('routing_operation_id', $existing->id)->delete();
            }
            if ($existing) $existing->update($attributes);
            $savedBySequence->put((int) $row['sequence'], $existing ?? $routing->operations()->create($attributes));
        }
        foreach ($rows as $row) {
            $source = $savedBySequence->get((int) $row['sequence']);
            $savedRuleIds = [];
            foreach (($row['material_supply_rules'] ?? []) as $rule) {
                $target = $savedBySequence->get((int) $rule['target_sequence']);
                if (! $target || $target->execution_context !== 'production') {
                    throw ValidationException::withMessages(['operations' => '物料供应规则只能分配到本路线的车间生产工序。']);
                }
                $requiresDelivery = ($rule['supply_mode'] ?? null) === 'dedicated_delivery';
                if (array_key_exists('requires_delivery', $rule) && (bool) $rule['requires_delivery'] !== $requiresDelivery) {
                    throw ValidationException::withMessages(['operations' => '是否配送必须与物料供应方式保持一致。']);
                }
                $savedRule = $source->materialSupplyRules()->updateOrCreate([
                    'component_item_id' => $rule['component_item_id'],
                    'target_routing_operation_id' => $target->id,
                ], [
                    'required_qty_ratio' => $rule['required_qty_ratio'] ?? 1,
                    'supply_mode' => $rule['supply_mode'],
                    'requires_delivery' => $requiresDelivery,
                    'participates_in_kitting' => (bool) ($rule['participates_in_kitting'] ?? true),
                    'allow_partial_delivery' => (bool) ($rule['allow_partial_delivery'] ?? false),
                    'delivery_location_type' => $rule['delivery_location_type'] ?? 'operation_station',
                ]);
                if (in_array($savedRule->id, $savedRuleIds, true)) throw ValidationException::withMessages(['operations' => '同一来源工序的物料及目标工序不能重复。']);
                $savedRuleIds[] = $savedRule->id;
            }
            $source->materialSupplyRules()->whereNotIn('id', $savedRuleIds)->delete();
        }
        $routing->unsetRelation('operations');
    }

    /** 条件动作在 JSON 中引用节点，不能像工时基准一样随删除清理，也不能沿用到另一道工序。 */
    private function assertConditionBindings(ProductionRouting $routing, \Illuminate\Support\Collection $previous, array $rows, array $removedIds): void
    {
        $changed = array_fill_keys($removedIds, true);
        $stocking = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $old = $previous->get($id);
            if (! $old) continue;
            if ((int) $old->operation_id !== (int) $row['operation_id'] || $old->execution_context !== $row['execution_context']) {
                $changed[$id] = true;
            } elseif ($old->output_mode === 'flow_only' && ($row['output_mode'] ?? 'flow_only') !== 'flow_only') {
                $stocking[$id] = true;
            }
        }
        if (! $changed && ! $stocking) return;
        $rules = BomConditionRule::query()->join('erp_boms as bom', 'bom.id', '=', 'erp_bom_condition_rules.bom_id')
            ->where('bom.routing_id', $routing->id)->sharedLock()->get(['rule_name', 'actions_json']);
        foreach ($rules as $rule) {
            foreach ($rule->actions_json as $action) {
                $id = $action['routing_operation_id'] ?? 0;
                if (isset($changed[$id]) || (isset($stocking[$id]) && $action['type'] === 'exclude_operation')) {
                    throw ValidationException::withMessages(['operations' => "工序已被 BOM 条件规则【{$rule->rule_name}】引用，请先调整规则再删除、更换工序或改为入库。"]);
                }
            }
        }
    }

    private function validatePackaging(array|ProductionRoutingOperation $node): void
    {
        $scheme = data_get($node, 'packaging_scheme_id');
        if (data_get($node, 'execution_context') === 'shipment' && ShipmentOperationCapabilities::requiresPackaging($node)) {
            if (! $scheme) throw ValidationException::withMessages(['operations' => '包装作业必须选择包装方案。']);
        } elseif ($scheme || data_get($node, 'packaging_materials')) {
            throw ValidationException::withMessages(['operations' => '只有开启包装作业的发货工序可以配置包装方案和参考材料。']);
        }
    }

    private function validatePackagingReferences(\Illuminate\Support\Collection $rows): void
    {
        $schemeIds = $rows->pluck('packaging_scheme_id')->filter()->unique();
        if ($schemeIds->isEmpty()) return;
        if (ProductionPackagingScheme::whereIn('id', $schemeIds)->where('status', 'enabled')->orderBy('id')->sharedLock()->pluck('id')->count() !== $schemeIds->count()) {
            throw ValidationException::withMessages(['operations' => '存在无效或停用的包装方案。']);
        }
        $ids = $rows->flatMap(fn ($row) => $row['packaging_materials'] ?? [])->pluck('component_item_id')->unique();
        $this->assertProductionItems($ids->all(), 'operations');
        if (Item::whereIn('id', $ids)->where('status', 'enabled')->count() !== $ids->count()) {
            throw ValidationException::withMessages(['operations' => '包装用料包含无效或已停用物料。']);
        }
    }

    private function validateRoutingExecution(ProductionRouting $routing): void
    {
        $stages = $this->routingStages($routing->operations->pluck('production_stage_id'));
        foreach ($routing->operations as $operation) {
            $stage = $this->enabledStage($stages, $operation->production_stage_id, $operation->sequence);
            // 草稿期间允许修改阶段归属，直接启用时不能把旧供料或包装配置无声带入另一种业务。
            if ($operation->execution_context !== $stage->execution_context) {
                throw ValidationException::withMessages(['operations' => "阶段【{$stage->name}】的业务环节已变化，请重新编辑路线，确认工序配置并保存后再启用。"]);
            }
        }
        $this->lastProductionSequence($routing->operations);
        $routing->loadMissing(['applicabilities.item', 'operations.materialSupplyRules.componentItem']);
        $this->assertRoutingManagementScope($routing);
        $scopes = $routing->applicabilities;
        if ($scopes->isEmpty()) throw ValidationException::withMessages(['applicable_item_ids' => '请至少选择一个适用物料或适用类目。']);
        $disabled = $scopes->where('scope_type', 'item')->filter(fn ($scope) => $scope->item?->status !== 'enabled');
        if ($disabled->isNotEmpty()) throw ValidationException::withMessages(['applicable_item_ids' => '适用物料包含不存在或已停用的物料。']);
        $production = $routing->operations->where('execution_context', 'production');
        // 纯发货路线可以按类目复用；类目中的物料在实际匹配时按履约方式筛选。
        if ($production->isEmpty() && $scopes->where('scope_type', 'item')
            ->contains(fn ($scope) => ! app(ShipmentDirectSourcePolicy::class)->allowsShipmentOnlyRouting($scope->item))) {
            throw ValidationException::withMessages(['operations' => '自制物料的工艺路线必须至少包含一道生产工序；外购物料的独立发货路线可按物料或类目配置。']);
        }
        foreach ($routing->operations as $operation) {
            // 直接启用存量草稿也要冻结能力，不能要求用户先手动重存一遍。
            $operation->fill($this->operationSettings($operation->parameters, $operation->execution_context,
                $operation->shipment_operation_type, $operation->quality_mode));
            $this->validatePackaging($operation);
            if ($operation->isDirty()) $operation->save();
        }
        $this->validatePackagingReferences($routing->operations);
        // BOM 决定总需求量；路线只分配需求到工序。跨工序占比必须合计为一，避免重复备料。
        $rules = $routing->operations->flatMap(fn ($operation) => $operation->materialSupplyRules);
        foreach ($rules->groupBy('component_item_id') as $componentRules) {
            $ratio = (float) $componentRules->sum('required_qty_ratio');
            if (abs($ratio - 1) > 0.000001) {
                $name = $componentRules->first()->componentItem?->item_name ?: ('#'.$componentRules->first()->component_item_id);
                $percent = rtrim(rtrim(number_format($ratio * 100, 4, '.', ''), '0'), '.');
                throw ValidationException::withMessages(['operations' => "物料 {$name} 的工序用量占比合计为 {$percent}%，必须等于 100%。"]);
            }
            if ($componentRules->contains(fn ($rule) => $rule->componentItem?->status !== 'enabled')
                || $componentRules->pluck('target_routing_operation_id')->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages(['operations' => '同一物料的工序用量占比必须合计为100%，目标工序不能重复，且物料必须启用。']);
            }
        }
    }

    /**
     * 适用范围：路线不挂产出物料，适用物料和适用类目至少一项，不分主次。
     * 限定 SKU 的路线只适用于该 SKU 当前的默认物料（未传时自动带入）。
     */
    private function syncApplicabilities(ProductionRouting $routing, array $data, bool $creating = false): void
    {
        $existing = $creating ? collect() : $routing->applicabilities()->get();
        $itemIds = array_values(array_unique(array_map('intval', (array) ($data['applicable_item_ids'] ?? $existing->where('scope_type', 'item')->pluck('item_id')->all()))));
        $categoryIds = array_values(array_unique(array_map('intval', (array) ($data['applicable_category_ids'] ?? $existing->where('scope_type', 'category')->pluck('item_category_id')->all()))));
        if ($routing->sku_id) {
            $primary = $this->skuPrimaryItemId((int) $routing->sku_id);
            if (! $itemIds) $itemIds = [$primary];
            if ($itemIds !== [$primary] || $categoryIds) {
                throw ValidationException::withMessages(['applicable_item_ids' => '限定 SKU 的工艺路线只适用于该 SKU 当前的默认物料，不能再选其他物料或类目。']);
            }
        }
        if (! $itemIds && ! $categoryIds) throw ValidationException::withMessages(['applicable_item_ids' => '请至少选择一个适用物料或适用类目。']);
        if ($itemIds) $this->assertProductionItems($itemIds, 'applicable_item_ids');
        if ($categoryIds && DB::table('erp_item_categories')->whereIn('id', $categoryIds)->where('category_type', 'item')->count() !== count($categoryIds))
            throw ValidationException::withMessages(['applicable_category_ids' => '适用类目必须是已存在的物料类目。']);
        $current = $existing->map(fn ($scope) => $scope->scope_key)->sort()->values()->all();
        $target = collect(array_merge(array_map(fn ($id) => 'item:'.$id, $itemIds), array_map(fn ($id) => 'category:'.$id, $categoryIds)))->sort()->values()->all();
        if (! $creating && $current === $target) return;
        ProductionRoutingApplicability::query()->where('routing_id', $routing->id)->delete();
        foreach ($itemIds as $id) $routing->applicabilities()->create(['scope_type' => 'item', 'item_id' => $id, 'scope_key' => 'item:'.$id]);
        foreach ($categoryIds as $id) $routing->applicabilities()->create(['scope_type' => 'category', 'item_category_id' => $id, 'scope_key' => 'category:'.$id]);
        $routing->unsetRelation('applicabilities');
    }

    private function assertObjectRelation(mixed $productId, mixed $skuId): void
    {
        if ($productId && ! $skuId) throw ValidationException::withMessages(['sku_id' => '关联产品时必须同时选择对应 SKU，不能绕过 SKU-物料关系校验。']);
        if (! $skuId) return;
        $sku = Sku::find((int) $skuId);
        if (! $sku || ($productId && (int) $sku->product_id !== (int) $productId)) {
            throw ValidationException::withMessages(['sku_id' => '所选 SKU 不属于当前产品。']);
        }
        $this->skuPrimaryItemId((int) $sku->id);
    }

    private function skuPrimaryItemId(int $skuId): int
    {
        $itemId = DB::table('erp_sku_item_relations')->where('sku_id', $skuId)
            ->whereIn('status', ['active', 'enabled'])->where('is_primary', true)
            ->where(fn ($q) => $q->whereNull('effective_at')->orWhere('effective_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expired_at')->orWhere('expired_at', '>', now()))->value('item_id');
        if (! $itemId) throw ValidationException::withMessages(['sku_id' => '该 SKU 没有当前启用的默认物料，不能限定路线。']);
        return (int) $itemId;
    }

    private function assertProductionItems(array $itemIds, string $field): void
    {
        foreach (array_unique(array_map('intval', $itemIds)) as $itemId) {
            $item = Item::query()->lockForUpdate()->find($itemId);
            if (! $item) throw ValidationException::withMessages([$field => '生产资料包含不存在的物料。']);
            app(ItemManagementScopeService::class)->assertProductionAllowed($item, $field);
        }
    }

    private function assertReportCategories(\Illuminate\Support\Collection $operations): void
    {
        // 草稿保存、复制与生效均批量复核。分类可能在草稿保存后被停用。
        $reportIds = $operations->flatMap(function ($row) {
            $report = $row->parameters['actual_material_report'] ?? [];
            return ! empty($report['enabled']) ? (array) ($report['category_ids'] ?? []) : [];
        })->unique()->values();
        if ($reportIds->isNotEmpty() && DB::table('erp_item_categories')->whereIn('id', $reportIds)
            ->where('category_type', 'item')->where('management_scope', 'factory')->where('status', 'enabled')
            ->orderBy('id')->sharedLock()->pluck('id')->count() !== $reportIds->count()) {
            throw ValidationException::withMessages(['operations' => '现场按实申报材料仅允许选择已启用的工厂物料分类。']);
        }
    }

    private function assertSupplyRules(\Illuminate\Support\Collection $nodes): void
    {
        $production = $nodes->filter(fn ($row) => ($row->execution_context ?: 'production') === 'production');
        $enabled = $defaults = 0;
        $assignments = [];
        foreach ($production as $node) {
            $settings = $this->supplySettings($node->parameters, 'production');
            $default = $settings['is_default_material_operation'];
            if (! $settings['default_enabled']) {
                if ($default) throw ValidationException::withMessages(['operations' => '默认跳过的工序不能设为默认接料工序']);
                if (($node->output_mode ?: 'flow_only') !== 'flow_only') {
                    throw ValidationException::withMessages(['operations' => '带有入库去向的工序不能设为默认跳过。']);
                }
            } else {
                $enabled++;
            }
            if ($default && ++$defaults > 1) {
                throw ValidationException::withMessages(['operations' => '同一条工艺路线最多只能设置一道默认接料工序。']);
            }
            foreach ($settings['category_supply_rules'] as $rule) $assignments[$rule['category_id']][] = $node;
        }
        if ($production->isNotEmpty() && ! $enabled) {
            throw ValidationException::withMessages(['operations' => '工艺路线至少要保留一道默认启用的车间生产工序。']);
        }
        $targets = $production->keyBy('id');
        foreach ($nodes as $node) {
            foreach ($node->materialSupplyRules as $rule) {
                if (! $targets->has($node->id) || ! $targets->has($rule->target_routing_operation_id)) {
                    throw ValidationException::withMessages(['operations' => '物料供应规则只能分配到本路线的车间生产工序。']);
                }
            }
        }
        if (! $assignments) return;
        // 只限制分类本身唯一，允许不同车间工序分别负责父分类与子分类。
        $categories = DB::table('erp_item_categories')->whereIn('id', array_keys($assignments))
            ->where('category_type', 'item')->where('management_scope', 'factory')
            ->orderBy('id')->sharedLock()->get(['id', 'category_name', 'status'])->keyBy('id');
        foreach ($assignments as $id => $owners) {
            $category = $categories->get($id);
            $name = $category?->category_name ?? "#{$id}";
            if ($category?->status !== 'enabled') {
                throw ValidationException::withMessages(['operations' => "物料分类【{$name}】已停用或不是有效的工厂物料分类，请重新选择。"]);
            }
            if (count($owners) > 1) {
                $operation = $owners[0]->operation?->operation_name ?: "顺序 {$owners[0]->sequence}";
                throw ValidationException::withMessages(['operations' => "物料分类【{$name}】已分配给工序【{$operation}】，不能重复分配。"]);
            }
        }
    }

    private function assertRoutingManagementScope(ProductionRouting $routing): void
    {
        $routing->loadMissing(['operations.materialSupplyRules', 'applicabilities']);
        $this->assertSupplyRules($routing->operations);
        $this->assertReportCategories($routing->operations);
        $categoryIds = $routing->applicabilities->where('scope_type', 'category')->pluck('item_category_id')->filter()->all();
        if ($categoryIds && \App\Models\Erp\ItemCategory::query()->whereIn('id', $categoryIds)->get()->contains(fn ($category) => $category->managementScope() !== 'factory'))
            throw ValidationException::withMessages(['applicable_category_ids' => '适用类目必须是工厂物料类目。']);
        $this->assertProductionItems(array_merge(
            $routing->applicabilities->where('scope_type', 'item')->pluck('item_id')->filter()->all(),
            $routing->operations->flatMap(fn ($row) => $row->materialSupplyRules)->pluck('component_item_id')->all(),
            $routing->operations->flatMap(fn ($row) => $row->packaging_materials ?? [])->pluck('component_item_id')->all()), 'operations');
    }

    private function command(string $type, string $entityType, array $data, object $user, callable $action)
    {
        $id = $data['client_command_id'];
        $hash = hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        try {
            return DB::transaction(function () use ($type, $entityType, $data, $user, $action, $id, $hash) {
            $existing = DB::table('erp_production_master_commands')->where('client_command_id', $id)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->request_hash !== $hash || $existing->command_type !== $type) throw ValidationException::withMessages(['client_command_id' => '该请求标识已用于不同操作。']);
                $model = $entityType === 'operation' ? ProductionOperation::class : ProductionRouting::class;
                $entity = $model::findOrFail($existing->entity_id);
                return $entityType === 'routing' ? $this->presentRouting($entity->load(['product', 'sku', 'applicabilities.item:id,item_code,item_name,spec,item_type,management_scope', 'applicabilities.category:id,category_code,category_name', 'operations.operation'])) : $entity;
            }
            DB::table('erp_production_master_commands')->insert([
                'client_command_id' => $id, 'command_type' => $type, 'entity_type' => $entityType,
                'request_hash' => $hash, 'initiated_by_legacy_id' => $this->userId($user), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $entity = $action();
            // 仅资料变为可用后重试；适用范围编辑仍遵守草稿限制，不提前下达工单。
            if ($entityType === 'routing' && $entity->status === 'active'
                && in_array($type, ['create_routing', 'activate_routing', 'default_routing', 'update_routing'], true)) {
                if (! empty($data['activate_after_save'])) app(WorkOrderService::class)->retryBlockedForMasterData(null, (int) $entity->id, $user, true);
                else app(WorkOrderService::class)->retryBlockedForMasterDataAfterCommit(null, (int) $entity->id, $user);
            }
            $responseSnapshot = ['id' => $entity->id];
            if ($type === 'configure_actual_materials') {
                $responseSnapshot['business_version'] = $entity->business_version;
                $responseSnapshot['actual_material_reports'] = $entity->operations
                    ->mapWithKeys(fn ($row) => [$row->id => $this->snapshotParameters($row)['actual_material_report'] ?? null]);
            }
            DB::table('erp_production_master_commands')->where('client_command_id', $id)->update([
                'entity_id' => $entity->id, 'response_snapshot' => json_encode($responseSnapshot, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), 'updated_at' => now(),
            ]);
            return $entityType === 'routing' ? $this->presentRouting($entity) : $entity;
            }, 5);
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== '23000' && (int) ($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            $existing = DB::table('erp_production_master_commands')->where('client_command_id', $id)->first();
            if (! $existing || $existing->request_hash !== $hash || $existing->command_type !== $type || ! $existing->entity_id) {
                throw ValidationException::withMessages(['client_command_id' => '重复请求正在处理或已用于不同操作，请刷新后重试。']);
            }
            $model = $entityType === 'operation' ? ProductionOperation::class : ProductionRouting::class;
            $entity = $model::findOrFail($existing->entity_id);
            return $entityType === 'routing' ? $this->presentRouting($entity->load(['product', 'sku', 'applicabilities.item:id,item_code,item_name,spec,item_type,management_scope', 'applicabilities.category:id,category_code,category_name', 'operations.operation'])) : $entity;
        }
    }

    private function deleteCommand(string $type, string $entityType, int $entityId, array $data, object $user, callable $action): array
    {
        $commandId = trim((string) ($data['client_command_id'] ?? ''));
        if ($commandId === '') throw ValidationException::withMessages(['client_command_id' => '写操作必须提供 client_command_id。']);
        $hashPayload = $data + ['entity_id' => $entityId];
        ksort($hashPayload);
        $hash = hash('sha256', json_encode($hashPayload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));

        return DB::transaction(function () use ($type, $entityType, $entityId, $user, $action, $commandId, $hash): array {
            $existing = DB::table('erp_production_master_commands')->where('client_command_id', $commandId)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->request_hash !== $hash || $existing->command_type !== $type) {
                    throw ValidationException::withMessages(['client_command_id' => '该请求标识已用于不同操作。']);
                }
                return ['id' => (int) $existing->entity_id, 'deleted' => true];
            }
            DB::table('erp_production_master_commands')->insert([
                'client_command_id' => $commandId, 'command_type' => $type, 'entity_type' => $entityType,
                'entity_id' => $entityId, 'request_hash' => $hash,
                'initiated_by_legacy_id' => $this->userId($user),
                'response_snapshot' => json_encode(['id' => $entityId, 'deleted' => true]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $action();
            return ['id' => $entityId, 'deleted' => true];
        }, 5);
    }

    private function version($model, array $data): void
    {
        if ((int) ($data['expected_version'] ?? 0) !== (int) $model->business_version) throw ValidationException::withMessages(['expected_version' => '数据版本已变化，请刷新后重试。']);
    }

    private function operationDeletionReferences(?int $id = null): array
    {
        $queries = [
            // 移除覆盖规则只会停用并保留版本历史，停用记录不再占用主档。
            'share_rule' => DB::table('erp_production_share_rules as reference')
                ->where('reference.scope_type', 'operation')->where('reference.status', 'enabled'),
            'routing' => DB::table('erp_production_routing_operations as reference'),
            // 回收站 BOM 的正式引用仍需保留；已软删的旧用料明细不阻止删除。
            'bom' => DB::table('erp_bom_item_operations as reference')->join('erp_bom_items as bi', 'bi.id', '=', 'reference.bom_item_id')->whereNull('bi.deleted_at'),
            'position' => DB::table('erp_bom_position_performance as reference'),
            'template' => DB::table('erp_production_performance_template_lines as reference'),
            'production' => DB::table('erp_mfg_work_order_operations as reference'),
            'shipment' => DB::table('erp_shipment_packing_operations as reference'),
        ];
        foreach ($queries as $key => $query) {
            $column = $key === 'share_rule' ? 'reference.scope_id' : 'reference.operation_id';
            $id === null ? $query->whereColumn($column, 'erp_production_operations.id') : $query->where($column, $id);
        }
        return $queries;
    }

    private function presentOperationDeletion(ProductionOperation $operation): ProductionOperation
    {
        $referenced = false;
        foreach (array_keys($this->operationDeletionReferences()) as $key) {
            $attribute = 'delete_reference_'.$key;
            $referenced = $referenced || (bool) $operation->getAttribute($attribute);
            $operation->offsetUnset($attribute);
        }
        $operation->setAttribute('deletable', $operation->status === 'disabled' && ! $referenced);
        return $operation;
    }

    /** 只返回覆盖规则的引用数量，工序查看权限不包含分摊详情。 */
    public function operationReferences(int $id, array $permissions, bool $superAdmin): array
    {
        $this->authorize($permissions, $superAdmin, 'production.operation.view');
        ProductionOperation::query()->findOrFail($id);
        $routings = DB::table('erp_production_routing_operations as ro')
            ->join('erp_production_routings as r', 'r.id', '=', 'ro.routing_id')
            ->where('ro.operation_id', $id)->whereIn('r.status', ['draft', 'active'])
            ->distinct()->orderBy('r.id')->get(['r.id', 'r.routing_no', 'r.routing_name', 'r.status']);
        return [
            'routings' => $routings->map(fn ($r) => (array) $r)->all(),
            'boms' => app(BomOperationBindingService::class)->referencesForOperation($id),
            'share_rule_count' => $this->operationDeletionReferences($id)['share_rule']->count(),
        ];
    }

    /** 停用工序的 BOM 规则：生效 BOM 引用时阻止；草稿 BOM 不阻止，停用后解除其绑定。 */
    private function prepareOperationDisable(ProductionOperation $operation, object $user): void
    {
        $bindings = app(BomOperationBindingService::class);
        $bindings->clearDraftBindings((int) $operation->id, (string) $operation->operation_name, $this->userId($user));
    }

    private function hasActiveRoutingReference(int $operationId): bool
    {
        try {
            return DB::table('erp_production_routing_operations as ro')
                ->join('erp_production_routings as r', 'r.id', '=', 'ro.routing_id')
                ->where('ro.operation_id', $operationId)->where('r.status', 'active')
                ->lock('FOR UPDATE NOWAIT')->first(['ro.id']) !== null;
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 3572) throw $exception;
            throw ValidationException::withMessages(['status' => '关联工艺路线正在变更，本次工序启停未生效，请稍后重试。']);
        }
    }

    private function authorize(array $permissions, bool $superAdmin, string|array $required): void
    {
        $required = (array) $required;
        if (! $superAdmin && collect($required)->every(fn ($code) => ! in_array($code, $permissions, true))) abort(403, '无权执行该生产基础数据操作。');
    }

    private function userId(object $user): ?int { return isset($user->legacy_id) ? (int) $user->legacy_id : null; }
}
