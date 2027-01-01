<?php

namespace App\Services\Erp;

use App\Models\Erp\{Item, ItemCategory, Location, Product, Sku, Unit, Warehouse};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MasterDataApplicationService
{
    private const UNIT_LOCK_REASON = '该计量单位已被物料、BOM、库存或开料记录引用，禁止修改下料物理角色或换算因子，请新建单位';

    // 包括停用、软删除与历史单据。实物、开料投料通过 item_id 和流水明细引用单位；
    // 制造模块的 unit_id 多数是工单设备 ID，不能据此误锁计量单位。
    private const UNIT_REFERENCES = [
        'erp_items' => ['unit_id'], 'erp_bom_items' => ['unit_id'],
        'erp_item_purchase_conversions' => ['purchase_unit_id', 'base_unit_id'],
        'erp_inventory_balances' => ['unit_id'], 'erp_inventory_transaction_items' => ['unit_id'],
        'erp_inventory_location_balances' => ['unit_id'], 'erp_inventory_quality_events' => ['unit_id'],
        'erp_inventory_adjustment_items' => ['unit_id'], 'erp_inventory_stocktake_lines' => ['unit_id'],
        'erp_inventory_transfer_lines' => ['unit_id'], 'erp_item_supplier_prices' => ['unit_id'],
        'erp_purchase_order_items' => ['purchase_unit_id', 'base_unit_id'],
        'erp_purchase_receipt_items' => ['purchase_unit_id', 'base_unit_id'],
        'erp_purchase_plan_items' => ['unit_id'], 'erp_purchase_request_items' => ['unit_id'],
        'erp_purchase_price_histories' => ['unit_id', 'base_unit_id'],
        'erp_purchase_return_items' => ['return_unit_id', 'base_unit_id'],
        'erp_products' => ['unit_id'], 'erp_skus' => ['sales_unit_id'], 'erp_sku_item_relations' => ['unit_id'],
        'erp_sales_order_fulfillments' => ['sales_unit_id', 'base_unit_id'],
        'erp_sales_order_lines' => ['item_base_unit_id', 'unit_id'],
        'erp_sales_return_items' => ['base_unit_id'], 'erp_sales_return_receipt_items' => ['base_unit_id'],
        'erp_sales_shipment_lines' => ['unit_id'], 'erp_shipment_packing_materials' => ['unit_id'],
        'erp_aftersales_reship_items' => ['unit_id'], 'erp_unit_conversions' => ['source_unit_id', 'target_unit_id'],
        'erp_units' => ['standard_unit_id'],
    ];

    private function referencedUnits(array $ids, bool $lock = false): array
    {
        if (!$ids) return [];
        // 按当前页一次查询，避免逐条枚举所有引用表。更新时在父行锁内使用当前读复核。
        $query = DB::table('erp_units as u')->whereIn('u.id', $ids);
        $query->where(function ($q) use ($lock) {
            foreach (self::UNIT_REFERENCES as $table => $columns) {
                foreach ($columns as $column) {
                    $q->orWhereExists(function ($ref) use ($table, $column, $lock) {
                        $ref->selectRaw('1')->from($table.' as r')->whereColumn('r.'.$column, 'u.id');
                        if ($lock) $ref->sharedLock();
                    });
                }
            }
            // 冻结的批次/开料行也可能仍指向旧库存单位，不能只查当前物料关系。
            foreach (['erp_mfg_cutting_batches' => 'input_lines', 'erp_mfg_cutting_runs' => 'lines'] as $table => $json) {
                $field = $json === 'lines' ? 'stock_unit_id' : 'unit_id';
                $q->orWhereExists(function ($ref) use ($table, $json, $field, $lock) {
                    $ref->selectRaw('1')->from($table)->whereRaw("JSON_CONTAINS(JSON_EXTRACT(`$json`, '$[*].$field'), CAST(u.id AS JSON))");
                    if ($lock) $ref->sharedLock();
                });
            }
        });
        return $query->pluck('u.id')->all();
    }

    public function exposeCuttingLocks(iterable $units): void
    {
        $units = collect($units);
        $references = array_flip($this->referencedUnits($units->pluck('id')->all()));
        foreach ($units as $unit) {
            $locked = isset($references[$unit->id]);
            $unit->setAttribute('cutting_role_locked', $locked);
            $unit->setAttribute('cutting_role_lock_reason', $locked ? self::UNIT_LOCK_REASON : null);
        }
    }

    private function cuttingUnitData(array $data, ?Unit $unit = null): array
    {
        if (!$unit && !array_key_exists('cutting_measure_role', $data)) {
            // 旧表单、旧导入未传角色时按标准码初始化，保证入库后的前后端都读到同一个值。
            [$role, $factor] = Unit::STANDARD_CUTTING_UNITS[strtoupper(trim((string) ($data['unit_code'] ?? '')))] ?? ['none', null];
            $data += ['cutting_measure_role' => $role, 'cutting_metric_factor' => $factor];
        }
        $role = array_key_exists('cutting_measure_role', $data) ? $data['cutting_measure_role'] : ($unit?->cutting_measure_role ?? 'none');
        if (!in_array($role, Unit::CUTTING_ROLES, true)) {
            throw ValidationException::withMessages(['cutting_measure_role' => '请选择有效的下料物理角色。']);
        }
        $factor = array_key_exists('cutting_metric_factor', $data) ? $data['cutting_metric_factor'] : $unit?->cutting_metric_factor;
        $changed = $unit && $role !== $unit->cutting_measure_role;
        if (is_float($factor) && is_finite($factor)) {
            $decimal = sprintf('%.8F', $factor);
            if ((float) $decimal === $factor) $factor = $decimal;
        }
        $valid = (is_string($factor) || is_int($factor)) && preg_match('/^\d{1,10}(?:\.\d{1,8})?$/D', (string) $factor)
            && bccomp((string) $factor, '0', 8) > 0;
        $oldFactor = $unit?->cutting_metric_factor;
        $factorChanged = $oldFactor === null
            ? $factor !== null
            : !$valid || bccomp((string) $factor, $oldFactor, 8) !== 0;
        if ($unit && ($changed || $factorChanged) && $this->referencedUnits([$unit->id], true)) {
            throw ValidationException::withMessages(['cutting_measure_role' => self::UNIT_LOCK_REASON]);
        }
        $measure = in_array($role, ['length_measure', 'area_measure'], true);
        if ($measure && (!$valid || ($changed && !array_key_exists('cutting_metric_factor', $data)))) {
            throw ValidationException::withMessages(['cutting_metric_factor' => '长度或面积计量必须填写正数折合基准因子，最多 8 位小数。']);
        }
        $data['cutting_measure_role'] = $role;
        $data['cutting_metric_factor'] = $measure ? bcadd((string) $factor, '0', 8) : null;
        return $data;
    }

    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly SupplierCapabilityService $supplierCapabilities,
        private readonly ItemManagementScopeService $itemScopes,
    ) {
    }

    private function validatePhysicalUnit(array $data, ?Item $item = null): void
    {
        if (($data['material_management_mode'] ?? $item?->materialManagementMode()) !== 'physical') return;
        $mode = $data['cutting_mode'] ?? $item?->cuttingMode();
        $unitId = (int) ($data['unit_id'] ?? $item?->unit_id);
        if ($item && $item->materialManagementMode() === 'physical' && $mode === $item->cuttingMode()
            && $unitId === (int) $item->unit_id) return;

        // 建立首次物料引用后单位即锁定。提前防止按重量采购的实物把采购单位误选为库存基本单位。
        $unit = Unit::query()->whereKey($unitId)->where('status', 'enabled')->sharedLock()->first();
        $unit = app(UnitConversionDomainService::class)->canonicalUnit($unit);
        $valid = match ($mode) {
            'sheet' => $unit?->isAreaPiece() || $unit?->isAreaMeasure(),
            'length' => $unit?->isLengthPiece() || $unit?->isLengthMeasure(),
            default => false,
        };
        if (!$valid) {
            throw ValidationException::withMessages(['unit_id' => '逐件实物管理的板材须选择面积计量或定尺板片，管材须选择长度计量或定长件数。按重量采购请另维护采购换算。']);
        }
    }

    /** 先共享锁定字典再锁档案，防止校验后字典被删除。只有锁定行的原值可保留停用码。 */
    private function validateStorageType(string $entity, array $data, ?Model $record = null): ?Model
    {
        $settings = app(SystemSettingService::class);
        [$field, $label, $rows] = $entity === 'warehouses'
            ? ['warehouse_type', '仓库类型', $settings->warehouseTypes(true)]
            : ['location_purpose', '库位用途', $settings->locationPurposes(true)];
        if ($record) $record = $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
        $value = array_key_exists($field, $data) ? $data[$field] : ($record?->{$field} ?? 'general');
        if ((!$record || $value !== $record->{$field}) && !in_array($value, array_column($rows, 'code'), true)) {
            throw ValidationException::withMessages([$field => "请选择已启用的{$label}。"]);
        }
        return $record;
    }

    public function create(string $entity, string $modelClass, array $data, ?int $operatorLegacyId): Model
    {
        if ($entity === 'skus') return app(SkuAggregateApplicationService::class)->save(null, $data, $this->skuOperator($operatorLegacyId));
        return DB::transaction(function () use ($entity, $modelClass, $data, $operatorLegacyId) {
            if ($entity === 'units') $data = $this->cuttingUnitData($data);
            if ($entity === 'categories') $data = $this->productCategoryData($data);
            if ($entity === 'products') $this->assertProductData($data);
            if (in_array($entity, ['warehouses', 'locations'], true)) $this->validateStorageType($entity, $data);
            if ($entity === 'warehouses') {
                $data = $this->warehouseScopeData($data);
                $data = $this->warehouseManagerData($data);
            }
            if ($entity === 'items') $data = $this->itemScopes->prepareItem($data);
            if ($entity === 'items') $this->validatePhysicalUnit($data);
            if ($entity === 'items') $this->assertItemCategory($data['category_id'] ?? null, false);
            if ($entity === 'items') $this->assertManufacturingStrategy($data);
            $categoryIds = $data['category_ids'] ?? [];
            $reservationToken = $data['reservation_token'] ?? null;
            if ($reservationToken) {
                // 带预占令牌时编码以预占号为准，避免与预占号不一致而创建失败、跳号。
                [$documentType, $codeField] = $this->numberConfig($entity);
                $data[$codeField] = $this->numbers->reservedNumber($reservationToken, $documentType, $operatorLegacyId, $data['creation_session_id'] ?? null);
            }
            unset($data['category_ids'], $data['expected_category_ids'], $data['reservation_token'], $data['creation_session_id']);

            /** @var Model $record */
            // 单商品与批量规格建档共用此事务，电气开关只写入商品扩展表。
            $record = $modelClass::create($entity === 'products' ? Arr::except($data, array_keys(ProductOrderConfigService::RULES)) : $data);
            if ($record instanceof Product) $this->saveProductOrderConfig($record, $data);

            if ($entity === 'suppliers') {
                $this->supplierCapabilities->syncCategories(
                    (int) $record->getKey(),
                    $categoryIds,
                    $operatorLegacyId,
                    '供应商主数据维护'
                );
            }

            if ($reservationToken) {
                [$documentType, $codeField] = $this->numberConfig($entity);
                $this->numbers->consume(
                    $reservationToken,
                    $documentType,
                    (string) $record->{$codeField},
                    $operatorLegacyId,
                    $entity,
                    (int) $record->getKey()
                );
            }

            if ($entity === 'warehouses') {
                $this->logWarehouseManager($record, null, $operatorLegacyId);
                $this->logWarehouseScope($record, null, $operatorLegacyId);
                return $record->fresh(['managerUser']);
            }
            if ($record instanceof Item) {
                $this->logItemScope($record, null, $operatorLegacyId);
                return $this->itemScopes->exposeCategoryScope($record->fresh('category'));
            }
            return $record->fresh();
        });
    }

    public function update(string $entity, Model $record, array $data, ?int $operatorLegacyId, ?string $managementContext = null): Model
    {
        if ($record instanceof Sku) return app(SkuAggregateApplicationService::class)->save((int) $record->id, $data, $this->skuOperator($operatorLegacyId));
        return DB::transaction(function () use ($entity, $record, $data, $operatorLegacyId, $managementContext) {
            if ($record instanceof Unit) {
                $record = Unit::query()->lockForUpdate()->findOrFail($record->getKey());
                unset($data['unit_code']);
                $data = $this->cuttingUnitData($data, $record);
            }
            if ($entity === 'categories') {
                $all = $this->lockedProductCategories();
                $record = $all->find($record->getKey());
                abort_unless($record, 404);
                $data = $this->productCategoryData($data, $record, $all);
            }
            $oldItemScope = null;
            if ($record instanceof Item) {
                $record = Item::whereKey($record->id)->lockForUpdate()->firstOrFail();
                $this->itemScopes->assertContext($record, $managementContext);
                $oldItemScope = ['management_scope' => $record->managementScope(), 'item_type' => $record->item_type,
                    'category_id' => $record->category_id];
                $data = $this->itemScopes->prepareItem($data, $record);
            }
            // 编辑入口与停用入口保持同一父商品状态约束，不能用“保存草稿”绕过。
            if ($record instanceof Product) {
                $record = $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
                $this->assertProductData($data, $record);
                $this->assertProductStatus($record, $data['status'] ?? $record->status);
            }
            $oldManager = null;
            $oldWarehouseScope = null;
            if (in_array($entity, ['warehouses', 'locations'], true)) {
                $record = $this->validateStorageType($entity, $data, $record);
            }
            if ($entity === 'warehouses') {
                $oldWarehouseScope = $record->management_scope;
                $data = $this->warehouseScopeData($data, $record);
                $oldManager = ['manager_user_id' => $record->manager_user_id, 'manager' => $record->manager];
                if (array_key_exists('manager_user_id', $data)
                    && (int) $data['manager_user_id'] !== (int) $record->manager_user_id
                    && !array_key_exists('expected_manager_user_id', $data)) {
                    throw ValidationException::withMessages(['expected_manager_user_id' => '请刷新仓库后重新选择负责人。']);
                }
                if (array_key_exists('expected_manager_user_id', $data)
                    && (int) $data['expected_manager_user_id'] !== (int) $record->manager_user_id) {
                    throw ValidationException::withMessages(['manager_user_id' => '仓管负责人已被修改，请刷新后重试。']);
                }
                $data = $this->warehouseManagerData($data, $record);
            }
            if ($record instanceof Location && array_key_exists('warehouse_id', $data)
                && (int) $data['warehouse_id'] !== (int) $record->warehouse_id) {
                foreach (['erp_inventory_balances', 'erp_inventory_location_balances', 'erp_inventory_transactions',
                    'erp_purchase_receipt_items', 'erp_purchase_receipt_item_allocations', 'erp_inventory_reservations'] as $table) {
                    if (Schema::hasColumn($table, 'location_id') && DB::table($table)->where('location_id', $record->id)->exists()) {
                        throw ValidationException::withMessages(['warehouse_id' => '该库位已有库存或业务引用，不能改变所属仓库。']);
                    }
                }
            }
            if ($entity === 'items') $this->assertItemCategory($data['category_id'] ?? $record->category_id, true);
            if ($entity === 'items') $this->assertItemInventoryIdentityChangeAllowed($record, $data);
            if ($record instanceof Item) $this->validatePhysicalUnit($data, $record);
            if ($entity === 'items') $this->assertManufacturingStrategy($data, $record);
            $categoryIds = $data['category_ids'] ?? null;
            $expectedCategoryIds = $data['expected_category_ids'] ?? null;
            unset($data['category_ids'], $data['expected_category_ids'], $data['reservation_token'], $data['creation_session_id']);
            if ($record instanceof Product) {
                $this->saveProductOrderConfig($record, $data);
                $data = Arr::except($data, array_keys(ProductOrderConfigService::RULES));
            }
            $record->update($data);

            if ($entity === 'suppliers' && is_array($categoryIds)) {
                $this->supplierCapabilities->syncCategories(
                    (int) $record->getKey(),
                    $categoryIds,
                    $operatorLegacyId,
                    '供应商主数据维护',
                    $expectedCategoryIds,
                    // 旧主档表单会把所有历史行混入选中项，没有原范围时不能将其当作主动重新勾选。
                    preserveCancelled: $expectedCategoryIds === null
                );
            }

            if ($entity === 'warehouses') {
                $this->logWarehouseManager($record, $oldManager, $operatorLegacyId);
                $this->logWarehouseScope($record, $oldWarehouseScope, $operatorLegacyId);
                return $record->fresh(['managerUser']);
            }
            if ($record instanceof Item) {
                $this->logItemScope($record, $oldItemScope, $operatorLegacyId);
                return $this->itemScopes->exposeCategoryScope($record->fresh('category'));
            }
            return $record->fresh();
        });
    }

    private function logItemScope(Item $item, ?array $before, ?int $operatorId): void
    {
        $after = ['management_scope' => $item->managementScope(), 'item_type' => $item->item_type, 'category_id' => $item->category_id];
        if ($before === $after) return;
        DB::table('erp_operation_logs')->insert(['module' => 'item', 'action' => 'set_management_scope',
            'target_type' => 'erp_items', 'target_id' => $item->id,
            'old_snapshot' => $before ? json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            'new_snapshot' => json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'reason' => $before ? '人工更正物料管理范围或归属类目' : '建立物料管理范围',
            'operator_id' => $operatorId, 'created_at' => now()]);
    }

    private function assertManufacturingStrategy(array $data, ?Model $record = null): void
    {
        $strategy = $data['manufacturing_strategy'] ?? $record?->manufacturing_strategy ?? 'unspecified';
        if (!in_array($strategy, ['unspecified', 'purchase', 'make', 'phantom'], true)) {
            throw ValidationException::withMessages(['manufacturing_strategy' => '请选择有效的生产供给方式。']);
        }
        if ($strategy === 'unspecified') return;
        // A BOM is also valid for purchased assemblies. Only an explicit, valid
        // strategy may create child production; unrelated item flags cannot infer it.
        if ($strategy === 'make' && (
            ($data['item_type'] ?? $record?->item_type) === 'service'
            || !(bool) ($data['is_stock_item'] ?? $record?->is_stock_item)
            || !(bool) ($data['is_production_item'] ?? $record?->is_production_item)
        )) {
            throw ValidationException::withMessages(['manufacturing_strategy' => '自制物料必须启用库存管理和生产使用，且不能是服务物料。']);
        }
        if ($strategy === 'phantom' && (
            ($data['item_type'] ?? $record?->item_type) === 'service'
            || !(bool) ($data['is_production_item'] ?? $record?->is_production_item)
            || (($data['cutting_mode'] ?? $record?->cutting_mode) ?: 'none') !== 'none'
        )) {
            throw ValidationException::withMessages(['manufacturing_strategy' => '虚拟件必须启用生产使用，不能是服务物料，也不能按下料管理。']);
        }
        if ($strategy === 'purchase' && !(bool) ($data['is_purchase_item'] ?? $record?->is_purchase_item)) {
            throw ValidationException::withMessages(['manufacturing_strategy' => '外购物料必须启用可采购。']);
        }
    }

    private function warehouseScopeData(array $data, ?Model $record = null): array
    {
        // Old clients creating a factory warehouse keep their established default;
        // explicit null/invalid values never turn an unknown warehouse into factory.
        $scope = array_key_exists('management_scope', $data) ? $data['management_scope']
            : ($record ? $record->management_scope : 'factory');
        if ($scope === null && $record && !array_key_exists('management_scope', $data)) return $data;
        if (!in_array($scope, ['factory', 'office'], true)) {
            throw ValidationException::withMessages(['management_scope' => '请选择工厂物料仓或办公用品仓。']);
        }
        if ($record && in_array($record->management_scope, ['factory', 'office'], true) && $scope !== $record->management_scope) {
            throw ValidationException::withMessages(['management_scope' => '仓库管理范围确定后不能更改，请为另一类型建立独立仓库。']);
        }
        if ($record && $record->management_scope === null) {
            // A historical unknown warehouse can be classified only when all live
            // stock identities agree. Never reclassify mixed stock by warehouse name.
            foreach (['erp_inventory_balances', 'erp_inventory_location_balances'] as $table) {
                $balances = DB::table($table)->where('warehouse_id', $record->id)->orderBy('id')->lockForUpdate()->get();
                foreach ($balances as $balance) {
                    if ((float) $balance->quantity_on_hand == 0 && (float) $balance->quantity_locked == 0
                        && (float) $balance->quantity_pending == 0) continue;
                    // Live stock already blocks Item reclassification. Reading its
                    // committed identity here avoids reversing inventory's Item →
                    // Warehouse lock order while classifying an unknown warehouse.
                    $item = Item::whereKey($balance->item_id)->first();
                    if (!$item || $item->management_scope !== $scope) {
                        throw ValidationException::withMessages(['management_scope' => '现有库存与所选仓库范围不一致，请先按实际库存拆分处理。']);
                    }
                }
            }
        }
        return [...$data, 'management_scope' => $scope];
    }

    private function logWarehouseScope(Model $record, ?string $old, ?int $operatorId): void
    {
        if ($old === $record->management_scope) return;
        DB::table('erp_operation_logs')->insert(['module' => 'warehouse', 'action' => 'set_management_scope',
            'target_type' => 'erp_warehouses', 'target_id' => $record->getKey(),
            'old_snapshot' => json_encode(['management_scope' => $old], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'new_snapshot' => json_encode(['management_scope' => $record->management_scope], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'reason' => $old === null ? '确定仓库管理范围' : '维护仓库管理范围',
            'operator_id' => $operatorId, 'created_at' => now()]);
    }

    private function warehouseManagerData(array $data, ?Model $record = null): array
    {
        unset($data['expected_manager_user_id']);
        // 姓名仅为服务端快照，不能把客户端任意字符串当作人员身份。
        if (!empty($data['manager'])) {
            throw ValidationException::withMessages(['manager_user_id' => '请从员工账号中选择仓管负责人。']);
        }
        unset($data['manager']);
        if (!array_key_exists('manager_user_id', $data)) return $data;
        $id = $data['manager_user_id'];
        if ($id === null) return [...$data, 'manager' => null];
        $account = DB::table('erp_legacy_admin_users')->where('legacy_id', $id)->lockForUpdate()->first();
        if (!$account || (!app(AuthContextService::class)->isActiveUser($account)
            && (int) $record?->manager_user_id !== (int) $id)) {
            throw ValidationException::withMessages(['manager_user_id' => '请选择正常启用的员工账号。']);
        }
        // 新分配的负责人须是业务员档案中有效的仓管员；未变更的历史负责人保留。
        if ((int) $record?->manager_user_id !== (int) $id && !app(BusinessStaffService::class)->isActive((int) $id, 'warehouse')) {
            throw ValidationException::withMessages(['manager_user_id' => '所选人员不是有效的仓管员，请先在“系统管理 / 业务员档案”登记并启用。']);
        }
        // 已任职员工停用后仍保留历史关联，允许编辑仓库其他字段；不得新分配停用账号。
        return [...$data, 'manager' => mb_substr($account->nickname ?: $account->username ?: (string) $id, 0, 80)];
    }

    private function logWarehouseManager(Model $record, ?array $old, ?int $operatorId): void
    {
        $new = ['manager_user_id' => $record->manager_user_id, 'manager' => $record->manager];
        if ($old === $new || ($old === null && !$record->manager_user_id)) return;
        DB::table('erp_operation_logs')->insert([
            'module' => 'warehouse', 'action' => 'set_manager', 'target_type' => 'erp_warehouses',
            'target_id' => $record->getKey(), 'old_snapshot' => $old ? json_encode($old, JSON_UNESCAPED_UNICODE) : null,
            'new_snapshot' => json_encode($new, JSON_UNESCAPED_UNICODE), 'reason' => '仓库负责人维护',
            'operator_id' => $operatorId, 'created_at' => now(),
        ]);
    }

    public function setStatus(Model $record, string $status): Model
    {
        return DB::transaction(function () use ($record, $status) {
            if ($record instanceof Sku) Product::whereKey($record->product_id)->lockForUpdate()->firstOrFail();
            if ($record instanceof ItemCategory) {
                $all = $this->lockedProductCategories();
                $locked = $all->find($record->getKey());
                abort_unless($locked, 404);
                $this->productCategoryData(['status' => $status], $locked, $all);
            } else {
                $locked = $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
            }
            if ($locked instanceof Product) $this->assertProductStatus($locked, $status);
            if ($locked instanceof Sku && $status === 'enabled') app(SkuAggregateApplicationService::class)->assertPhysicalSkuCanBeEnabled($locked);
            $locked->update(['status' => $status]);
            return $locked->fresh();
        });
    }

    private function saveProductOrderConfig(Product $product, array $data): void
    {
        app(ProductOrderConfigService::class)->saveForProduct(
            (int) $product->id, $data['electric_mode'] ?? null, $data['need_pump_mode'] ?? null, $data['custom_options'] ?? null
        );
    }

    private function assertProductData(array $data, ?Product $product = null): void
    {
        abort_if(($data['product_type'] ?? $product?->product_type) === 'bundle' && $product?->product_type !== 'bundle',
            422, '暂不支持新建套装商品。');
        $categoryId = array_key_exists('category_id', $data) ? $data['category_id'] : $product?->category_id;
        if ($categoryId) {
            abort_unless(ItemCategory::whereKey($categoryId)->where('category_type', 'product')->lockForUpdate()->first(),
                422, '商品只能选择商品分类。');
        }
    }

    private function lockedProductCategories()
    {
        // Use the same ordered locks for moves and status changes to protect the whole hierarchy.
        return ItemCategory::where('category_type', 'product')->orderBy('id')->lockForUpdate()->get();
    }

    private function productCategoryData(array $data, ?ItemCategory $category = null, $all = null): array
    {
        $all ??= $this->lockedProductCategories();
        abort_if(isset($data['category_type']) && $data['category_type'] !== 'product', 422, '此入口只维护商品分类。');
        $data['category_type'] = 'product';
        $data['is_default_packing_material_category'] = false;
        $parentId = array_key_exists('parent_id', $data) ? $data['parent_id'] : $category?->parent_id;
        $parents = $all->keyBy('id');
        if ($parentId) {
            abort_unless($parents->has($parentId), 422, '父级必须是有效的商品分类。');
            abort_if($category && ((int) $parentId === (int) $category->id
                || (new CategoryTreeEngine($all))->containsDescendant((int) $category->id, (int) $parentId)),
                422, '父级不能选择当前分类或其下级。');
        }
        $status = $data['status'] ?? $category?->status ?? 'enabled';
        if ($status === 'disabled') {
            abort_if($category && $all->contains(fn ($row) => (int) $row->parent_id === (int) $category->id && $row->status === 'enabled'),
                422, '当前分类下仍有启用的子分类，请先停用子分类。');
        } else {
            $visited = [];
            while ($parentId) {
                abort_if(isset($visited[$parentId]), 422, '上级分类存在循环，请先调整父子关系。');
                $visited[$parentId] = true;
                $parent = $parents->get($parentId);
                abort_unless($parent && $parent->status === 'enabled', 422, '上级分类未启用，不能启用当前分类。');
                $parentId = $parent->parent_id;
            }
        }
        return $data;
    }

    private function assertProductStatus(Product $product, string $status): void
    {
        abort_if($status !== 'enabled' && $product->skus()->where('status', 'enabled')->exists(),
            422, '该商品下仍有启用 SKU，请先停用或调整其 SKU 后再保存为草稿或停用商品。');
    }

    public function deleteUnusedSku(Sku $sku): void
    {
        DB::transaction(function () use ($sku) {
            $locked = Sku::query()->lockForUpdate()->findOrFail($sku->getKey());
            abort_if($locked->status === 'enabled', 422, '启用状态的 SKU 不能删除，请先停用。');

            $references = [
                ['erp_sales_order_lines', 'sku_id'],
                ['erp_boms', 'sku_id'],
                ['erp_boms', 'source_sku_id'],
                ['erp_customization_records', 'base_sku_id'],
                ['erp_customization_records', 'custom_sku_id'],
                ['erp_skus', 'base_sku_id'],
                ['erp_sku_item_relations', 'sku_id'],
                ['erp_sku_item_relation_logs', 'sku_id'],
            ];
            foreach ($references as [$table, $column]) {
                abort_if(DB::table($table)->where($column, $locked->getKey())->exists(), 422, '该 SKU 已产生订单、BOM、定制或默认物料关系记录，只能停用，不能删除。');
            }

            $this->assertNoForeignKeyReferences($locked);

            $locked->delete();
        });
    }

    public function deleteUnused(string $entity, Model $record): void
    {
        if ($record instanceof Sku) {
            $this->deleteUnusedSku($record);
            return;
        }

        DB::transaction(function () use ($entity, $record) {
            /** @var Model $locked */
            $query = $record->newQuery();
            if ($entity === 'categories') $query->where('category_type', 'product');
            if ($entity === 'item_categories') $query->where('category_type', 'item');
            $locked = $query->lockForUpdate()->findOrFail($record->getKey());
            abort_if(($locked->status ?? null) === 'enabled', 422, '启用状态的数据不能删除，请先停用。');

            $references = match ($entity) {
                'products' => [
                    ['erp_skus', 'product_id', '该商品下仍有 SKU'],
                    ['erp_sales_order_lines', 'product_id', '该商品已被销售订单引用'],
                    ['erp_boms', 'product_id', '该商品已被 BOM 引用'],
                ],
                'items' => [
                    ['erp_sku_item_relations', 'item_id', '该物料已建立 SKU-Item 关系'],
                    ['erp_bom_items', 'component_item_id', '该物料已被 BOM 引用'],
                    ['erp_purchase_request_items', 'item_id', '该物料已被采购需求引用'],
                    ['erp_purchase_plan_items', 'item_id', '该物料已被采购计划引用'],
                    ['erp_purchase_order_items', 'item_id', '该物料已被采购订单引用'],
                    ['erp_purchase_receipt_items', 'item_id', '该物料已被采购到货引用'],
                    ['erp_inventory_balances', 'item_id', '该物料已有库存余额'],
                    ['erp_inventory_transaction_items', 'item_id', '该物料已有库存流水'],
                    ['erp_inventory_serials', 'item_id', '该物料已有设备编号或序列号'],
                    ['erp_item_material_policies', 'item_id', '该物料已维护物资归属策略版本'],
                    ['erp_supplier_item_relations', 'item_id', '该物料已维护供应商供应关系'],
                    ['erp_item_supplier_prices', 'item_id', '该物料已维护供应商报价'],
                    ['erp_inventory_reservations', 'item_id', '该物料已有库存预留'],
                ],
                'units' => [
                    ['erp_products', 'unit_id', '该单位已被商品引用'],
                    ['erp_skus', 'sales_unit_id', '该单位已被 SKU 引用'],
                    ['erp_items', 'unit_id', '该单位已被物料引用'],
                    ['erp_item_purchase_conversions', 'purchase_unit_id', '该单位已被采购换算引用'],
                    ['erp_purchase_order_items', 'purchase_unit_id', '该单位已被采购订单引用'],
                    ['erp_purchase_receipt_items', 'purchase_unit_id', '该单位已被采购到货引用'],
                    ['erp_sales_order_lines', 'unit_id', '该单位已被销售订单引用'],
                    ['erp_sales_order_fulfillments', 'sales_unit_id', '该单位已被销售履约引用'],
                ],
                'categories', 'item_categories' => [
                    ['erp_item_categories', 'parent_id', '该类目下仍有子类目'],
                    ['erp_items', 'category_id', '该类目已被物料引用'],
                    ['erp_products', 'category_id', '该类目已被商品引用'],
                    ['erp_supplier_category_capabilities', 'item_category_id', '该类目已被供应商供应范围引用'],
                ],
                'suppliers' => [
                    ['erp_purchase_plan_supplier_splits', 'supplier_id', '该供应商已被采购计划引用'],
                    ['erp_purchase_orders', 'supplier_id', '该供应商已被采购订单引用'],
                    ['erp_purchase_receipts', 'supplier_id', '该供应商已被采购到货引用'],
                    ['erp_purchase_returns', 'supplier_id', '该供应商已被采购退货引用'],
                    ['erp_purchase_exchange_orders', 'supplier_id', '该供应商已被采购换货引用'],
                    ['erp_inventory_serials', 'supplier_id', '该供应商已进入序列号追溯记录'],
                ],
                'warehouses' => [
                    ['erp_locations', 'warehouse_id', '该仓库下仍有库位'],
                    ['erp_inventory_balances', 'warehouse_id', '该仓库已有库存余额'],
                    ['erp_inventory_transactions', 'warehouse_id', '该仓库已有库存事务'],
                    ['erp_purchase_receipt_items', 'warehouse_id', '该仓库已被采购到货引用'],
                    ['erp_inventory_reservations', 'warehouse_id', '该仓库已有库存预留'],
                ],
                'locations' => [
                    ['erp_locations', 'parent_id', '该库位下仍有子库位'],
                    ['erp_inventory_location_balances', 'location_id', '该库位已有库存余额'],
                    ['erp_inventory_transaction_items', 'location_id', '该库位已有库存流水'],
                    ['erp_purchase_receipt_items', 'location_id', '该库位已被采购到货引用'],
                    ['erp_inventory_reservations', 'location_id', '该库位已有库存预留'],
                ],
                default => abort(405, '当前数据类型不支持删除。'),
            };

            foreach ($references as [$table, $column, $message]) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)
                    && DB::table($table)->where($column, $locked->getKey())->exists()) {
                    abort(422, $message . '，只能停用，不能删除。');
                }
            }

            // 财务往来方使用 party_type/party_id 多态引用，不能依赖外键发现。
            // 即使只有一张资金或发票草稿，也要保留其供应商身份关系。
            if ($entity === 'suppliers') {
                foreach (['erp_finance_cash_documents', 'erp_finance_allocations', 'erp_finance_invoices'] as $table) {
                    if (DB::table($table)->where('party_type', 'supplier')->where('party_id', $locked->getKey())->exists()) {
                        abort(422, '该供应商已被财务往来事实引用，只能停用，不能删除。');
                    }
                }
            }

            // 覆盖后续模块新增的 RESTRICT、SET NULL 与 CASCADE 外键。硬删除主数据
            // 只允许用于从未参与任何配置或业务事实的停用档案，不能借 SET NULL
            // 悄悄抹掉历史关系，也不能依赖数据库异常向用户暴露约束名。
            $this->assertNoForeignKeyReferences($locked);
            $locked->delete();
        });
    }

    private function assertNoForeignKeyReferences(Model $record): void
    {
        $references = DB::select(
            'SELECT TABLE_NAME AS child_table, COLUMN_NAME AS child_column
             FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
             WHERE CONSTRAINT_SCHEMA = DATABASE()
               AND REFERENCED_TABLE_NAME = ?
               AND REFERENCED_COLUMN_NAME = ?',
            [$record->getTable(), $record->getKeyName()],
        );

        foreach ($references as $reference) {
            // 订单默认值是商品自身的扩展字段，随商品级联删除。其他配置及业务引用仍须全部拦截。
            if ($record instanceof Product && $reference->child_table === 'erp_product_order_configs'
                && $reference->child_column === 'product_id') continue;
            if (DB::table($reference->child_table)
                ->where($reference->child_column, $record->getKey())->exists()) {
                abort(422, '该主数据已被配置或业务事实引用，只能停用，不能删除。');
            }
        }
    }

    private function numberConfig(string $entity): array
    {
        return match ($entity) {
            'products' => ['product', 'product_code'],
            'skus' => ['sku', 'sku_code'],
            'items' => ['item', 'item_code'],
            'suppliers' => ['supplier', 'supplier_code'],
            'warehouses' => ['warehouse', 'warehouse_code'],
            'locations' => ['location', 'location_code'],
            default => throw new \InvalidArgumentException("{$entity} 不支持预占编号消费。"),
        };
    }

    private function assertItemCategory(?int $categoryId, bool $allowHistoricalNull): void
    {
        if (!$categoryId) {
            abort_unless($allowHistoricalNull, 422, '新增 Item 必须选择一个启用的末级 Item 类目。');
            return;
        }
        $category = ItemCategory::whereKey($categoryId)->where('category_type', 'item')->where('status', 'enabled')->first();
        abort_unless($category, 422, '请选择启用的 Item 类目。');
        abort_if($category->children()->where('category_type', 'item')->exists(), 422, '只能选择末级 Item 类目。');
    }

    private function assertItemInventoryIdentityChangeAllowed(Model $record, array $data): void
    {
        $unitChanged = isset($data['unit_id']) && (int) $record->unit_id !== (int) $data['unit_id'];
        $modeChanged = isset($data['material_management_mode']) && $record->materialManagementMode() !== $data['material_management_mode'];
        $shapeChanged = isset($data['cutting_mode']) && $record->cuttingMode() !== $data['cutting_mode']
            && ($record->materialManagementMode() === 'physical' || ($data['material_management_mode'] ?? null) === 'physical');
        if (! $unitChanged && ! $modeChanged && ! $shapeChanged) return;
        if ($this->itemBaseUnitLocked((int) $record->getKey(), $unitChanged)) {
            abort(422, '该物料已存在库存或业务引用，不能直接修改库存基本单位、逐件实物编码管理或实物下料类型。');
        }
    }

    public function itemBaseUnitLocked(int $itemId, bool $includeConversions = true): bool
    {
        $references = [
            ['erp_inventory_balances', 'item_id'],
            ['erp_inventory_location_balances', 'item_id'],
            ['erp_inventory_transaction_items', 'item_id'],
            ['erp_bom_items', 'component_item_id'],
            ['erp_purchase_order_items', 'item_id'],
            ['erp_purchase_receipt_items', 'item_id'],
            ['erp_sales_order_lines', 'item_id'],
            ['erp_material_physicals', 'item_id'],
            ['erp_mfg_cutting_run_inputs', 'item_id'],
        ];
        if ($includeConversions) $references[] = ['erp_item_purchase_conversions', 'item_id'];
        foreach ($references as [$table, $column]) {
            if (DB::table($table)->where($column, $itemId)->exists()) return true;
        }
        return DB::table('erp_mfg_cutting_batches')->where('item_id', $itemId)
            ->orWhereJsonContains('input_lines', ['item_id' => $itemId])->exists();
    }

    private function skuOperator(?int $operatorId): object
    {
        $operator = app(AuthContextService::class)->currentUser(request());
        abort_unless($operator && (int) $operator->legacy_id === (int) $operatorId, 401, '未登录或登录已过期。');
        return $operator;
    }
}
