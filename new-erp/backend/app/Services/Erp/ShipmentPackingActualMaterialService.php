<?php

namespace App\Services\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\Item;
use App\Models\Erp\ItemCategory;
use App\Models\Erp\ProductionRoutingOperation;
use App\Models\Erp\SalesShipment;
use App\Models\Erp\ShipmentPackingOperation;
use App\Models\Erp\Unit;
use App\Services\Erp\Inventory\SalesInventoryPosting;
use App\Services\Erp\Manufacturing\MaterialIssueService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** 一次现场登记对应一张出库单。库存按批次拆行，展示、重试和撤销始终以整笔为单位。 */
final class ShipmentPackingActualMaterialService
{
    private const OFF = ['enabled' => false, 'required_before_complete' => false, 'category_ids' => [], 'categories' => []];

    public function __construct(
        private readonly AuthContextService $auth,
        private readonly ShipmentPackingKittingService $kitting,
        private readonly ShipmentPackingMaterialUsagePolicy $usage,
        private readonly UnitConversionDomainService $units,
    ) {}

    public static function factoryCategories(): Collection
    {
        return ItemCategory::query()->where('status', 'enabled')->where('management_scope', 'factory')->where('category_type', 'item')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())
            ->orderBy('sort_order')->orderBy('id')->get([...ItemCategory::TREE_COLUMNS, 'category_code'])
            ->map(fn ($row) => ['id' => (int) $row->id, 'parent_id' => (int) $row->parent_id,
                'code' => $row->category_code, 'name' => $row->category_name,
                'is_default_packing_material_category' => (bool) $row->is_default_packing_material_category])->keyBy('id');
    }

    public static function routingOperations(array $routingIds): Collection
    {
        if (! $routingIds) return collect();
        return ProductionRoutingOperation::query()->whereIn('routing_id', $routingIds)->where('execution_context', 'shipment')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())
            ->get(['id', 'routing_id', 'operation_id', 'sequence', 'parameters', 'shipment_operation_type', 'quality_mode'])
            ->filter(fn ($node) => ShipmentOperationCapabilities::requiresPackaging($node)
                || array_key_exists('actual_material_report', $node->parameters ?? []))->keyBy('id');
    }

    private function reportParameters(ShipmentPackingOperation $op, ?ShipmentPackingReadContext $facts): array
    {
        $contents = $facts ? $facts->operationContents($op, false) : $op->contents()->orderBy('id')->get(['routing_snapshot']);
        // 随整机合箱的配件借用主件工序，自身的路线不能覆盖主件的冻结配置。
        foreach ($contents as $content) {
            $route = $content->routing_snapshot;
            if (! empty($route['mixed_accessory'])) continue;
            $nodes = collect($route['operations'] ?? []);
            $node = $op->routing_operation_id ? $nodes->firstWhere('routing_operation_id', $op->routing_operation_id) : null;
            $node ??= $nodes->first(fn ($n) => ($n['execution_context'] ?? null) === 'shipment'
                && (int) ($n['operation_id'] ?? 0) === (int) $op->operation_id && (int) ($n['sequence'] ?? 0) === (int) $op->sequence);
            $parameters = (array) ($node['parameters'] ?? []);
            if (array_key_exists('actual_material_report', $parameters)) return $parameters;
        }
        // 只有缺键时才回读原路线同一节点。快照的明确关闭不能退回路线或系统默认。
        if (! $op->routing_id) return [];
        $sources = $facts?->packingRoutingOperations ?? self::routingOperations([$op->routing_id]);
        $source = $sources->get($op->routing_operation_id);
        if (! $source || (int) $source->routing_id !== (int) $op->routing_id) {
            $source = $sources->where('routing_id', $op->routing_id)->where('operation_id', $op->operation_id)
                ->firstWhere('sequence', $op->sequence);
        }
        return $source?->parameters ?? [];
    }

    public function configForOperation(ShipmentPackingOperation $op, ?ShipmentPackingReadContext $facts = null): array
    {
        $parameters = $this->reportParameters($op, $facts);
        $explicit = array_key_exists('actual_material_report', $parameters);
        $report = $parameters['actual_material_report'] ?? [];
        if ($explicit ? ($report['enabled'] ?? false) !== true : ! ShipmentPackingPolicy::isPackagingNode($op)) {
            return self::OFF;
        }
        $tree = $facts?->factoryCategories ?? self::factoryCategories();
        if ($explicit) {
            $ids = $report['category_ids'] ?? [];
        } else {
            // 参考用料只用于排序推荐，不能把未勾选的分类悄悄加入允许申报范围。
            $ids = $tree->whereStrict('is_default_packing_material_category', true)->pluck('id')->all();
        }
        $categories = $this->descendants($tree, $ids);
        if (! $explicit && ! $categories) return self::OFF;
        return ['enabled' => true, 'required_before_complete' => ($report['required_before_complete'] ?? false) === true,
            'category_ids' => array_column($categories, 'id'), 'categories' => $categories];
    }

    private function descendants(Collection $tree, array $ids): array
    {
        $children = $tree->groupBy('parent_id');
        $selected = [];
        while ($ids) {
            $next = [];
            foreach ($ids as $id) {
                $id = (int) $id;
                if (isset($selected[$id]) || ! $tree->has($id)) continue;
                $selected[$id] = $tree[$id];
                foreach ($children[$id] ?? [] as $child) $next[] = $child['id'];
            }
            $ids = $next;
        }
        return array_values($selected);
    }

    private function open(ShipmentPackingOperation $op): bool
    {
        // 这里仅判断单据可编辑性。登记还须核对能力或显式配置；即便配置已关也要允许撤销原记录。
        return in_array($op->status, ['WAITING', 'READY', 'IN_PROGRESS'], true)
            && $op->package && ! in_array($op->package->package_status, ['shipped', 'cancelled'], true)
            && $op->shipment && ShipmentPackagePreparationService::isEditable($op->shipment);
    }

    private function assertOpen(ShipmentPackingOperation $op): void
    {
        if (! $this->open($op)) throw new WorkOrderDomainException('status_invalid', '仅未完成的发货工序可办理现场实耗，包裹和发货单须可编辑。');
    }

    /** 执行权限决定能否操作，发货权限另允许管理人员跨工人办理。 */
    private function permissions(object $actor): array
    {
        if ($this->auth->isSuperAdmin($actor)) return [true, true];
        $codes = $this->auth->permissionCodes($actor);
        return [in_array('sales_order.shipment.packing.execute', $codes, true), in_array('sales_order.shipment.post', $codes, true)];
    }

    private function canRecord(ShipmentPackingOperation $op, int $actorId, bool $execute, bool $manage): bool
    {
        return $actorId > 0 && $op->owner_legacy_id && ($manage || ($execute && ((int) $op->owner_legacy_id === $actorId
            || $op->participants->contains(fn ($p) => $p->is_active && $p->role === 'COLLABORATOR' && (int) $p->employee_legacy_id === $actorId))));
    }

    private function checkRecord(ShipmentPackingOperation $op, object $actor): array
    {
        $this->assertOpen($op);
        if (! $this->kitting->canReceive($op)) throw new WorkOrderDomainException('status_invalid', '当前工序尚不能登记实耗材料。');
        if (! $this->canRecord($op, (int) $actor->legacy_id, ...$this->permissions($actor))) {
            throw new WorkOrderDomainException('permission_denied', '请先接单，只有本道接单人、有效协同人或发货管理员可以登记现场实耗。', 403);
        }
        $config = $this->configForOperation($op);
        if (! $config['enabled']) throw new WorkOrderDomainException('report_disabled', '本道工序未开启现场实耗登记。');
        return $config;
    }

    private function eligible(array $ids): Builder
    {
        return Item::query()->whereIn('erp_items.category_id', $ids)->where('erp_items.status', 'enabled')
            ->where('erp_items.management_scope', 'factory')->where('erp_items.is_stock_item', true)
            ->whereHas('unit', fn ($q) => $q->where('status', 'enabled'))
            ->whereNotIn('erp_items.item_type', ['office_consumable', 'service', 'phantom'])
            ->where(fn ($q) => $q->whereNull('erp_items.manufacturing_strategy')->orWhere('erp_items.manufacturing_strategy', '!=', 'phantom'));
    }

    private function restriction(Item $item): ?string
    {
        if ($item->serialTrackingMode() !== 'none') return '该物料按序列号管理，不能只按数量登记。';
        if ($item->materialManagementMode() !== 'quantity') return '该物料按实物管理，不能只按数量登记。';
        if ($this->units->canonicalUnit($item->unit)?->status !== 'enabled') return '物料计量单位未启用，请联系仓库核对。';
        return null;
    }

    private function selection(array $ids): Builder
    {
        return $this->eligible($ids)->with(['category:id,category_name', 'unit.standardUnit'])
            ->leftJoinSub(app(MaterialIssueService::class)->freeStockTotals($ids), 'free', 'free.item_id', '=', 'erp_items.id')
            ->select('erp_items.*')->selectRaw('COALESCE(free.available_qty, 0) AS available_qty')
            ->orderByRaw('COALESCE(free.available_qty, 0) > 0 DESC')->orderBy('erp_items.item_code')->orderBy('erp_items.id');
    }

    private function option(Item $item): array
    {
        $unit = $this->units->canonicalUnit($item->unit);
        return $item->only(['id', 'item_code', 'item_name', 'spec', 'model', 'material_grade', 'category_id']) + $item->cuttingSpec($unit) + [
            'category_name' => $item->category?->category_name,
            'unit_allow_decimal' => (bool) $unit?->allow_decimal, 'unit_decimal_places' => ShipmentPackingMaterialUsagePolicy::stockPlaces($unit),
            'available_qty' => (float) $item->available_qty, 'unavailable_reason' => $this->restriction($item),
        ];
    }

    public function candidates(int $opId, array $filters, object $actor): array
    {
        $op = ShipmentPackingOperation::query()->findOrFail($opId);
        $config = $this->checkRecord($op, $actor);
        $ids = $config['category_ids'];
        if (! empty($filters['category_id'])) {
            $ids = array_column($this->descendants(collect($config['categories'])->keyBy('id'), [(int) $filters['category_id']]), 'id');
        }
        $query = $this->selection($ids);
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                foreach (['item_code', 'item_name', 'spec', 'model', 'material_grade'] as $field) {
                    $q->orWhere('erp_items.'.$field, 'like', '%'.$keyword.'%');
                }
            });
        }
        $page = $query->paginate(max(1, min(50, (int) ($filters['per_page'] ?? 10))), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));
        return ['list' => $page->getCollection()->map(fn ($item) => $this->option($item))->all(), 'total' => $page->total(),
            'per_page' => $page->perPage(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()];
    }

    private function withLockedOperation(int $opId, \Closure $action): array
    {
        // 先定位发货单，再按发货命令的顺序加锁。拿到锁后重新核对归属，避免等锁前的快照参与权限判断。
        $shipmentId = ShipmentPackingOperation::query()->findOrFail($opId, ['shipment_id'])->shipment_id;
        return DB::transaction(function () use ($shipmentId, $opId, $action) {
            $shipment = SalesShipment::query()->lockForUpdate()->findOrFail($shipmentId);
            $op = ShipmentPackingOperation::query()->where('shipment_id', $shipment->id)->lockForUpdate()->findOrFail($opId);
            $op->setRelation('shipment', $shipment);
            return $action($op);
        }, 5);
    }

    private function sameArea(?array $input, array $snapshot, string $qty): bool
    {
        if ($input === null || ! isset($snapshot['area_usage'])) return $input === ($snapshot['area_usage'] ?? null);
        // 用原登记时的精度规范化，既允许 1200 与 1200.00 重试，也不受之后单位主档变化影响。
        $unit = new Unit(['allow_decimal' => $snapshot['unit_allow_decimal'], 'decimal_places' => $snapshot['unit_decimal_places'],
            'cutting_measure_role' => $snapshot['cutting_measure_role'] ?? 'none', 'cutting_metric_factor' => $snapshot['cutting_metric_factor'] ?? null]);
        try {
            return $this->usage->areaUsage(['area_usage' => $input], $qty, $unit) == $snapshot['area_usage'];
        } catch (WorkOrderDomainException) {
            return false;
        }
    }

    public function record(int $opId, array $data, object $actor): array
    {
        $data = validator($data, [
            'item_id' => 'required|integer|min:1', 'qty' => 'required|numeric|decimal:0,4|min:0.0001|max:1000000',
            'remark' => 'nullable|string|max:500', 'area_usage' => 'nullable|array', 'client_command_id' => 'required|string|max:120',
        ])->validate();
        return $this->withLockedOperation($opId, function (ShipmentPackingOperation $op) use ($actor, $data) {
            $config = $this->checkRecord($op, $actor);
            $actorId = (int) $actor->legacy_id;
            $command = trim($data['client_command_id']);
            $qty = number_format((float) $data['qty'], 8, '.', '');
            $remark = trim((string) ($data['remark'] ?? ''));
            // 同一工序只允许一个登记或撤销命令持锁。重放先查整笔（含已撤销），不能再按现存库存挑料。
            $prior = $op->materials()->where('usage_snapshot->mode', 'actual_report')
                ->where('usage_snapshot->client_command_id', $command)->orderBy('id')->lockForUpdate()->get();
            if ($prior->isNotEmpty()) {
                $first = $prior->first();
                $snapshot = $first->usage_snapshot;
                if ((int) $snapshot['operator_legacy_id'] !== $actorId || (int) $first->item_id !== (int) $data['item_id']
                    || bccomp((string) $snapshot['total_qty'], $qty, 8) !== 0 || (string) $snapshot['remark'] !== $remark
                    || ! $this->sameArea($data['area_usage'] ?? null, $snapshot, $qty)) {
                    throw new WorkOrderDomainException('command_conflict', '同一登记请求的内容已变化，请刷新后重新登记。', 409);
                }
                if ($snapshot['status'] !== 'active') throw new WorkOrderDomainException('already_revoked', '该笔实耗已撤销，请重新登记。');
                return $this->formatGroup($prior, true) + ['business_version' => $op->business_version];
            }

            $item = $this->eligible($config['category_ids'])->lockForUpdate()->find($data['item_id']);
            if (! $item) throw new WorkOrderDomainException('material_invalid', '物料已停用或不在本道工序可用的物料范围内。');
            $item->load(['unit' => fn ($q) => $q->where('status', 'enabled')->sharedLock(), 'unit.standardUnit' => fn ($q) => $q->sharedLock()]);
            if ($reason = $this->restriction($item)) throw new WorkOrderDomainException('quantity_unsupported', $reason);
            $unit = $this->units->canonicalUnit($item->unit);
            $this->usage->assertQuantity($qty, '9999999999.00000000', $unit);
            $area = $this->usage->areaUsage(['area_usage' => $data['area_usage'] ?? null], $qty, $unit);
            [$picks, $short] = app(MaterialIssueService::class)->freeStockPicks($item, (float) $qty);
            if ($short > 0) {
                $available = round((float) $qty - $short, 4);
                $requested = (float) $qty;
                throw new WorkOrderDomainException('stock_short',
                    "「{$item->item_name}」当前可用库存仅 {$available} {$unit->unit_name}，不足本次登记的 {$requested} {$unit->unit_name}，请先联系仓库办理入库后再登记。",
                    422, ['available_qty' => $available, 'short_qty' => $short, 'unit_name' => $unit->unit_name]);
            }
            $snapshot = [
                'mode' => 'actual_report', 'status' => 'active', 'client_command_id' => $command, 'group_key' => $command,
                'total_qty' => $qty, 'operator_legacy_id' => $actorId, 'operator_name' => $actor->nickname ?: $actor->username,
                'remark' => $remark, 'area_usage' => $area, 'unit_name' => $unit->unit_name,
                'unit_allow_decimal' => (bool) $unit->allow_decimal, 'unit_decimal_places' => ShipmentPackingMaterialUsagePolicy::stockPlaces($unit),
            ] + $item->only(['item_code', 'item_name', 'spec', 'model', 'material_grade']) + $item->cuttingSpec($unit);
            $rows = collect();
            foreach ($picks as $pick) {
                // FIFO 查询已限定库存行与物料的基础单位一致。标准单位只用于校验和展示，不能替换库存行的单位 ID。
                $rows->push($op->materials()->create([
                    'inventory_balance_id' => $pick['balance_id'], 'item_id' => $item->id, 'unit_id' => $item->unit_id,
                    'base_qty' => number_format($pick['qty'], 8, '.', ''), 'usage_snapshot' => $snapshot, 'posted_by_legacy_id' => $actorId,
                ])->setRelation('item', $item));
            }
            $transaction = app(SalesInventoryPosting::class)->postShipmentPackingMaterials($op, $rows, $actor);
            $this->log($op, $actor, $rows, $transaction->id);
            return $this->formatGroup($rows, true) + ['business_version' => $op->business_version];
        });
    }

    private function canRevoke(ShipmentPackingOperation $op, array $snapshot, int $actorId, bool $execute, bool $manage): bool
    {
        return $actorId > 0 && ($manage || ($execute && ((int) $op->owner_legacy_id === $actorId
            || (int) ($snapshot['operator_legacy_id'] ?? 0) === $actorId)));
    }

    public function revoke(int $opId, int $materialId, object $actor): array
    {
        return $this->withLockedOperation($opId, function (ShipmentPackingOperation $op) use ($materialId, $actor) {
            $this->assertOpen($op);
            $row = $op->materials()->where('usage_snapshot->mode', 'actual_report')->lockForUpdate()->find($materialId);
            if (! $row || ! $row->inventory_transaction_id) throw new WorkOrderDomainException('material_invalid', '该记录不属于本道工序已过账的现场实耗。');
            $rows = $op->materials()->where('inventory_transaction_id', $row->inventory_transaction_id)->orderBy('id')->lockForUpdate()->get();
            if ($row->usage_snapshot['status'] === 'revoked') throw new WorkOrderDomainException('already_revoked', '该笔实耗已撤销，不能重复撤销。');
            $actorId = (int) $actor->legacy_id;
            if (! $this->canRevoke($op, $row->usage_snapshot, $actorId, ...$this->permissions($actor))) {
                throw new WorkOrderDomainException('permission_denied', '仅原登记人、本道接单人或发货管理员可以撤销现场实耗。', 403);
            }
            // 允许原登记人在分类调整或停用后冲回。按来源行关联，不能假设库存锁序与登记顺序相同。
            $reversal = app(SalesInventoryPosting::class)->reverseShipmentPackingMaterials($op, $rows, $actorId);
            $items = $reversal->items->keyBy('source_item_id');
            $revokedAt = now()->toDateTimeString();
            foreach ($rows as $material) {
                $material->update(['cost_amount_snapshot' => '0.0000', 'usage_snapshot' => array_replace($material->usage_snapshot, [
                    'status' => 'revoked', 'revoked_at' => $revokedAt, 'revoked_by' => $actorId,
                    'reversal_transaction_id' => $reversal->id, 'reversal_transaction_item_id' => $items[$material->id]->id,
                    'original_cost_amount' => $material->cost_amount_snapshot,
                ])]);
            }
            $this->log($op, $actor, $rows, $row->inventory_transaction_id, $reversal->id);
            return ['id' => (int) $rows->first()->id, 'status' => 'revoked', 'reversal_transaction_id' => $reversal->id,
                'business_version' => $op->business_version];
        });
    }

    private function log(ShipmentPackingOperation $op, object $actor, Collection $rows, int $transactionId, ?int $reversalId = null): void
    {
        $op->business_version++;
        $op->save();
        $first = $rows->first();
        app(ShipmentPackagePreparationService::class)->log($op->shipment_id, $op->id,
            $reversalId ? 'actual_material_revoked' : 'actual_material_reported', $actor, [
                'material_ids' => $rows->pluck('id')->all(), 'item_id' => $first->item_id, 'qty' => $first->usage_snapshot['total_qty'],
                'client_command_id' => $first->usage_snapshot['client_command_id'], 'inventory_transaction_id' => $transactionId,
                'reversal_transaction_id' => $reversalId, 'business_version' => $op->business_version,
            ]);
    }

    public function assertForCompletion(ShipmentPackingOperation $op): bool
    {
        $config = $this->configForOperation($op);
        if ($config['required_before_complete'] && ! $op->materials()->whereNotNull('posted_at')
            ->where(fn ($q) => $q->whereNull('usage_snapshot->status')->orWhere('usage_snapshot->status', '!=', 'revoked'))
            ->lockForUpdate()->first(['id'])) {
            throw new WorkOrderDomainException('actual_material_required', '本道工序要求完工前至少登记 1 项实耗材料。');
        }
        return $config['enabled'];
    }

    private function formatGroup(Collection $rows, bool $canRevoke): array
    {
        $first = $rows->first();
        $snapshot = $first->usage_snapshot;
        $qty = $rows->reduce(fn ($sum, $row) => bcadd($sum, (string) $row->base_qty, 8), '0');
        return [
            'id' => (int) $rows->min('id'), 'item_id' => (int) $first->item_id,
            'item_code' => $snapshot['item_code'] ?? $first->item?->item_code, 'item_name' => $snapshot['item_name'] ?? $first->item?->item_name,
            'spec' => $snapshot['spec'] ?? $first->item?->spec, 'model' => $snapshot['model'] ?? $first->item?->model,
            'material_grade' => $snapshot['material_grade'] ?? $first->item?->material_grade, 'qty' => (float) $qty,
            'unit_name' => $snapshot['unit_name'] ?? $this->units->canonicalUnit($first->item?->unit)?->unit_name,
            'operator_name' => $snapshot['operator_name'], 'created_at' => $first->created_at?->toDateTimeString(),
            'remark' => $snapshot['remark'] ?? null, 'area_usage' => $snapshot['area_usage'] ?? null, 'can_revoke' => $canRevoke,
        ] + self::materialSpec($first->item, $snapshot);
    }

    public static function materialSpec(?Item $item, ?array $snapshot): array
    {
        // 新记录以登记时的尺寸和因子为准，明确为空的字段不能被后续档案覆盖。
        $spec = ($item ?? new Item())->cuttingSpec();
        return array_intersect_key($snapshot ?? [], $spec) + $spec;
    }

    public function operationReport(ShipmentPackingOperation $op, int $actorId, ShipmentPackingReadContext $facts, bool $list = false): array
    {
        $config = $this->configForOperation($op, $facts);
        $open = $this->open($op) && (int) ($facts->actor?->legacy_id ?? 0) === $actorId;
        $canRecord = $config['enabled'] && $open && $this->kitting->canReceive($op, $facts)
            && $this->canRecord($op, $actorId, $facts->canExecutePacking, $facts->canPostShipment);
        $suggestions = [];
        $source = 'common';
        if (! $list && $canRecord) {
            $references = ShipmentPackingPolicy::isPackagingNode($op)
                ? array_column($op->packaging_materials_snapshot ?? [], 'component_item_id') : [];
            $choices = $this->selection($config['category_ids'])
                ->whereRaw("COALESCE(erp_items.material_management_mode, 'quantity') = 'quantity'")
                ->whereRaw("COALESCE(erp_items.serial_tracking_mode, IF(erp_items.is_serial_managed, 'required', 'none')) = 'none'");
            $items = $references ? (clone $choices)->whereIn('erp_items.id', $references)->limit(10)->get() : collect();
            if ($items->isNotEmpty()) $source = 'reference';
            else $items = $choices->limit(6)->get();
            $suggestions = $items->map(fn ($item) => $this->option($item))->all();
        }
        $records = $op->materials->whereNotNull('posted_at')->whereNotNull('inventory_transaction_id')
            ->filter(fn ($row) => ($row->usage_snapshot['mode'] ?? null) === 'actual_report' && ($row->usage_snapshot['status'] ?? null) !== 'revoked')
            ->sortBy('id')->groupBy('inventory_transaction_id')
            ->map(fn ($rows) => $this->formatGroup($rows, $open && $this->canRevoke($op, $rows->first()->usage_snapshot,
                $actorId, $facts->canExecutePacking, $facts->canPostShipment)))
            ->sortByDesc('id')->values()->all();
        return $config + ['can_record' => $canRecord, 'suggestion_source' => $source, 'suggestions' => $suggestions, 'records' => $records];
    }
}
