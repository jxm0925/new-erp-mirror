<?php

namespace App\Services\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\Item;
use App\Models\Erp\ItemCategory;
use App\Models\Erp\SalesOrderFulfillment;
use App\Models\Erp\SalesOrderLine;
use App\Models\Erp\Unit;
use App\Services\Erp\Manufacturing\WorkOrderPlanBuilder;
use App\Services\Erp\Manufacturing\WorkOrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SalesProductionBomService
{
    public function __construct(
        private readonly BomMatcher $matcher,
        private readonly WorkOrderPlanBuilder $plans,
        private readonly UnitConversionDomainService $units,
        private readonly ItemCategoryApplicationService $categories,
        private readonly CuttingQuantityCalculator $cutting,
    ) {}

    public static function hasConfirmedAdjustments(?array $snapshot): bool
    {
        return (bool) (data_get($snapshot, 'sales_confirmation.has_adjustments')
            || data_get($snapshot, 'sales_confirmation.has_replacements')
            || data_get($snapshot, 'sales_confirmation.has_removals')
            || data_get($snapshot, 'sales_confirmation.has_additions'));
    }

    public function preview(SalesOrderLine $line, float $baseQty): array
    {
        try {
            $resolved = $this->resolve($line, $baseQty);
            $operations = $this->productionOperations($resolved['plan']);
            $detail = $this->detail($resolved['snapshot'], $baseQty);
            // 无标准版时仅给编辑器提供路线和版本，不能用空清单充当已匹配的标准 BOM。
            if ($detail === null && $operations) {
                $detail = [
                    'id' => null, 'bom_no' => null, 'version' => null, 'has_standard_bom' => false,
                    'revision' => $resolved['revision'], 'production_base_qty' => $baseQty, 'items' => [], 'removed_items' => [],
                ];
            }
            if ($detail !== null) {
                $detail['available_operations'] = $operations;
                $detail['block_reason'] = $resolved['block_reason'];
            }
            return ['detail' => $detail, 'block_reason' => $resolved['block_reason'],
                'routing_summary' => $this->routingSummary($resolved['plan']),
                'has_bom' => $resolved['snapshot'] !== null];
        } catch (ValidationException|WorkOrderDomainException $error) {
            return ['detail' => null, 'block_reason' => $error->getMessage(), 'has_bom' => false];
        }
    }

    public function confirm(SalesOrderLine $line, float $baseQty, array $decision): array
    {
        $replacements = $decision['bom_replacements'] ?? [];
        $removals = $decision['bom_removals'] ?? [];
        $additions = $decision['bom_additions'] ?? [];
        if (! $replacements && ! $removals && ! $additions) return $this->resolve($line, $baseQty, true);
        $reason = trim((string) ($decision['bom_adjustment_reason'] ?? ''));
        if ($baseQty <= 0) $this->invalid('调整本单 BOM 时，本次工单生产数量必须大于零。', 'production_qty');
        if ($reason === '') $this->invalid('请填写本单 BOM 的调整原因。', 'bom_adjustment_reason');

        $resolved = $this->resolve($line, $baseQty, true);
        $this->assertRevision($resolved, $decision['bom_revision'] ?? null);
        if (! $resolved['snapshot'] && ($replacements || $removals)) {
            $this->invalid('暂无标准 BOM，只能添加本单物料。', $replacements ? 'bom_replacements' : 'bom_removals');
        }
        $snapshot = $resolved['snapshot'] ?? [
            'id' => null, 'bom_no' => null, 'bom_name' => null, 'version' => 'V1.0', 'items' => [],
            'phantom_expansion_complete' => true,
            'sales_confirmation' => ['revision' => $resolved['revision'], 'has_replacements' => false],
        ];
        $positions = collect($snapshot['items'])->keyBy('sales_position_key');
        $removedKeys = [];
        foreach ($removals as $key) {
            if (isset($removedKeys[$key])) $this->invalid('同一 BOM 位置不能重复移除。', 'bom_removals');
            $position = $positions->get($key);
            if (! $position) $this->invalid('移除位置不在当前销售行的标准 BOM 中，请重新核对。', 'bom_removals');
            if ($position['removal_block_reason'] !== null) $this->invalid($position['removal_block_reason'], 'bom_removals');
            $removedKeys[$key] = true;
        }
        $selected = [];
        foreach ($replacements as $replacement) {
            $key = $replacement['position_key'];
            if (isset($removedKeys[$key])) $this->invalid('同一 BOM 位置不能同时替换和移除。', 'bom_removals');
            if (isset($selected[$key])) $this->invalid('同一 BOM 位置只能选择一项替换物料。');
            $position = $positions->get($key);
            if (! $position) $this->invalid('所选位置不在当前销售行的标准 BOM 中，请重新选择。');
            $this->assertPosition($position);
            $selected[$key] = (int) $replacement['replacement_item_id'];
        }

        // 同一物料可能在多个位置使用。按位置分开完整快照，只有保留项参与用料、齐套和子工单计算。
        [$removed, $kept] = collect($snapshot['items'])->partition(fn (array $row) => isset($removedKeys[$row['sales_position_key']]));
        // 标准位置可因选配或下料重复出现，只限制“新增”。以本次移除和替换后的实际物料为准。
        $occupied = $kept->map(fn ($row) => $selected[$row['sales_position_key']] ?? (int) $row['component_item_id'])->flip()->all();
        $addedItems = $additions ? $this->addedItems($additions, (int) $line->item_id,
            $this->productionOperations($resolved['plan']), count($snapshot['items']), $occupied) : [];
        $snapshot['items'] = [...$kept->values()->all(), ...$addedItems];
        if (! $snapshot['items']) $this->invalid('本单 BOM 至少保留 1 项物料，不能全部移除。', 'bom_removals');
        $snapshot['sales_confirmation'] = array_merge($snapshot['sales_confirmation'], [
            'adjustment_reason' => $reason,
            'has_replacements' => (bool) $replacements,
            'has_removals' => (bool) $removals,
            'has_additions' => (bool) $additions,
            'has_adjustments' => true,
            'replacements' => array_values($replacements),
            'removed_items' => $removed->values()->all(),
            'additions' => array_map(fn (array $row) => [
                'position_key' => $row['sales_position_key'], 'component_item_id' => $row['component_item_id'],
                'qty' => $row['qty'], 'operation_id' => $row['operation_id'],
            ], $addedItems),
        ]);
        if ($selected) $this->applyReplacements($snapshot['items'], $selected, (int) $line->item_id);

        $plan = $this->plans->applyConfirmedMaterials($resolved['plan'], $snapshot, $baseQty);
        $assignments = $this->assignments($plan);
        foreach ($snapshot['items'] as $index => &$position) {
            $position['sales_operation_name'] = $assignments[$index]['name'] ?? null;
            $position['operation_assignment_source'] = $assignments[$index]['source'] ?? null;
        }
        unset($position);
        $plan['bom'] = $snapshot;
        return ['snapshot' => $snapshot, 'plan' => $plan, 'block_reason' => implode('；', $plan['block_reasons']) ?: null];
    }

    private function addedItems(array $additions, int $outputItemId, array $operations, int $start, array $occupied): array
    {
        if (! $operations) $this->invalid('请先为产出物料配置有效的车间生产工序。', 'bom_additions');
        if (count($additions) > 100) $this->invalid('每行最多新增 100 项物料。', 'bom_additions');
        $items = $this->additionQuery($outputItemId)
            ->with(['unit' => fn ($q) => $q->lockForUpdate(), 'unit.standardUnit' => fn ($q) => $q->lockForUpdate()])
            ->whereKey(array_column($additions, 'component_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $rows = [];
        foreach (array_values($additions) as $index => $addition) {
            $field = "bom_additions.{$index}";
            $id = (int) $addition['component_item_id'];
            $item = $items->get($id);
            $unit = $this->units->canonicalUnit($item?->unit);
            if (! $item || ! $unit || $item->unit->status !== 'enabled' || $unit->status !== 'enabled') {
                $this->invalid($id === $outputItemId ? '不能将产出物料本身添加到本单 BOM。' : '新增物料或库存基本单位不可用，请重新选择。', "$field.component_item_id");
            }
            $qty = (float) $addition['qty'];
            if (! is_finite($qty) || $qty <= 0 || $qty > 9999999999.9999 || round($qty, 4) !== $qty) {
                $this->invalid('每台用量须大于零、最多四位小数且不超过 9999999999.9999。', "$field.qty");
            }
            // 整根、整张的领用精度不能限制每台的理论耗用。沿用手填下料数量快照，不推算几何尺寸。
            $cut = null;
            if (in_array($item->cuttingMode(), ['length', 'sheet'], true)) {
                $cut = $this->cutting->calculate($item, $unit, ['qty' => $addition['qty']], path: $field);
            } else {
                $this->units->assertUnitPrecision($qty, $unit, "$field.qty");
            }
            $opId = isset($addition['operation_id']) ? (int) $addition['operation_id'] : null;
            $op = $opId === null ? null : collect($operations)->firstWhere('operation_id', $opId);
            if ($opId !== null && ! $op) $this->invalid('用料工序不在当前路线的车间工序中。', "$field.operation_id");
            if (isset($occupied[$id])) $this->invalid("物料「{$item->item_name}」已在本单 BOM 中，请勿重复添加。", $field);
            $occupied[$id] = true;

            // 新位置没有标准明细 ID，工单和临时 BOM 靠同一条路径回绑；默认工序留空供路线分配。
            $uid = (string) Str::uuid();
            $rows[] = [
                'id' => null, 'position_uid' => $uid, 'position_path' => $uid,
                'sales_position_key' => 'added:'.$uid, 'sales_position_index' => $start + $index, 'added' => true,
                'component_item_id' => $id, 'component_item_code' => $item->item_code, 'component_item_name' => $item->item_name,
                'component_snapshot' => $this->additionComponent($item, $unit),
                'qty' => $qty, 'unit_id' => $unit->id, 'sales_unit_id' => $unit->id, 'loss_rate' => 0, 'fixed_qty' => 0,
                'cutting_quantity_snapshot' => $cut, 'operation_id' => $opId,
                'target_routing_operation_id' => $op['routing_operation_id'] ?? null,
                'sales_operation_name' => $op['operation_name'] ?? null,
            ];
        }
        return $rows;
    }

    private function applyReplacements(array &$positions, array $selected, int $outputItemId): void
    {
        // 多个位置按统一物料顺序加锁，避免同批验证和随后建工单读到不同物料状态。
        $items = $this->materialQuery()->with(['unit' => fn ($q) => $q->lockForUpdate(), 'unit.standardUnit' => fn ($q) => $q->lockForUpdate()])
            ->whereKey(array_values($selected))->orderBy('erp_items.id')->lockForUpdate()->get()->keyBy('id');
        foreach ($positions as &$position) {
            $id = $selected[$position['sales_position_key']] ?? null;
            if ($id === null) continue;
            $item = $items->get($id);
            $unit = $this->units->canonicalUnit($item?->unit);
            if (! $item || $id === $outputItemId || $id === (int) $position['component_item_id']
                || (int) $unit?->id !== (int) $position['sales_unit_id']) {
                $this->invalid('所选物料已不可替换或库存基本单位与标准物料不一致，请重新选择。');
            }
            $position['original_component'] = $position['component_snapshot'];
            $position['component_snapshot'] = $this->component($item);
            $position['component_item_id'] = $id;
            $position['component_item_code'] = $item->item_code;
            $position['component_item_name'] = $item->item_name;
            $position['unit_id'] = $item->unit_id;
        }
        unset($position);
    }

    public function candidates(SalesOrderLine $line, array $input): array
    {
        $allocated = $line->fulfillments()->where('demand_status', 'confirmed')->get()
            ->sum(fn (SalesOrderFulfillment $row) => $row->sales_qty !== null ? (float) $row->sales_qty
                : (float) $row->fulfillment_qty / ((float) $line->fulfillment_factor_snapshot ?: 1));
        if (! SalesOrderFulfillmentPolicy::isPhysical($line->line_type) || (SalesOrderFulfillmentPolicy::isPurchaseLine($line) && ! $line->is_customized && ! $line->is_special_customized)
            || $allocated >= (float) $line->order_qty - (float) $line->cancelled_qty - 0.00000001) {
            $this->invalid('此销售行没有待确认的生产数量。');
        }
        $resolved = $this->resolve($line, 0);
        $adding = ($input['mode'] ?? 'replace') === 'add';
        if ($adding) {
            if (isset($input['bom_revision'])) $this->assertRevision($resolved, $input['bom_revision']);
            $query = $this->additionQuery((int) $line->item_id);
        } else {
            $this->assertRevision($resolved, $input['bom_revision']);
            $position = collect($resolved['snapshot']['items'] ?? [])->firstWhere('sales_position_key', $input['position_key']);
            if (! $position) $this->invalid('所选位置不在当前销售行的标准 BOM 中。');
            $this->assertPosition($position);

            $query = $this->materialQuery()->whereKeyNot((int) $position['component_item_id'])->whereKeyNot((int) $line->item_id)
                ->whereHas('unit', fn ($units) => $units->where(fn ($unit) => $unit->whereKey((int) $position['sales_unit_id'])
                    ->orWhere(fn ($legacy) => $legacy->where('is_legacy', true)->where('standard_unit_id', (int) $position['sales_unit_id']))));
        }
        $categoryId = (int) ($input['category_id'] ?? 0);
        if ($categoryId) $query->whereIn('category_id', [$categoryId, ...$this->categories->descendantIds($categoryId)]);
        $keyword = trim((string) ($input['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(fn ($items) => $items->where('item_code', 'like', "%{$keyword}%")->orWhere('item_name', 'like', "%{$keyword}%")
                ->orWhere('spec', 'like', "%{$keyword}%")->orWhere('model', 'like', "%{$keyword}%"));
        }
        $page = $query->orderBy('item_code')->orderBy('id')->paginate((int) ($input['per_page'] ?? 10), ['*'], 'page', (int) ($input['page'] ?? 1));
        $candidates = $page->getCollection()->map(fn (Item $item) => ($adding
            ? $this->additionComponent($item, $this->units->canonicalUnit($item->unit))
            : $this->component($item)) + ['category_id' => $item->category_id])->all();
        if ($adding && $candidates && $resolved['plan']) {
            // 新增行默认单台用量为 1。只解析当前候选页，展示默认归属，正式确认仍按锁内路线重算。
            $draft = ['items' => array_map(fn ($row) => ['component_item_id' => $row['id'], 'qty' => 1], $candidates)];
            $assignments = $this->assignments($this->plans->applyConfirmedMaterials($resolved['plan'], $draft, 1));
            foreach ($assignments as $index => $assignment) {
                $candidates[$index]['default_operation_name'] = $assignment['name'];
            }
        }
        $categories = ItemCategory::query()->where('management_scope', 'factory')->where('status', 'enabled')
            ->orderBy('sort_order')->orderBy('id')->get(ItemCategory::TREE_COLUMNS);
        $tree = $categories->groupBy(fn (ItemCategory $category) => $category->parent_id ?: 0);
        $treeNodes = function (int $parent) use (&$treeNodes, $tree): array {
            return $tree->get($parent, collect())->map(fn (ItemCategory $category) => [
                'id' => (int) $category->id, 'name' => $category->category_name,
                'is_default_packing_material_category' => $category->is_default_packing_material_category,
                'parent_id' => $category->parent_id ? (int) $category->parent_id : null, 'children' => $treeNodes((int) $category->id),
            ])->values()->all();
        };

        return [
            'data' => $candidates,
            'total' => $page->total(), 'current_page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'categories' => $treeNodes(0),
        ];
    }

    public function history(SalesOrderFulfillment $fulfillment): array
    {
        $snapshot = data_get($fulfillment->match_snapshot, 'production_bom');
        $baseQty = (float) data_get($fulfillment->match_snapshot, 'item_base_qty', $fulfillment->item_base_qty ?? $fulfillment->fulfillment_qty);
        return [
            'fulfillment_id' => (int) $fulfillment->id,
            'demand_status' => $fulfillment->demand_status,
            'production_qty' => (float) data_get($fulfillment->match_snapshot, 'sales_qty', $fulfillment->sales_qty),
            'production_base_qty' => $baseQty,
            'sales_unit' => $fulfillment->sales_unit_name_snapshot,
            'base_unit' => $fulfillment->base_unit_name_snapshot,
            'confirmed_at' => data_get($fulfillment->match_snapshot, 'planning.confirmed_at') ?? $fulfillment->created_at?->toDateTimeString(),
            'confirmed_by' => data_get($fulfillment->match_snapshot, 'planning.confirmed_by'),
            'has_bom' => $snapshot !== null, 'bom_detail' => $this->detail($snapshot, $baseQty, true),
        ];
    }

    private function resolve(SalesOrderLine $line, float $baseQty, bool $lock = false): array
    {
        $configuration = $line->bomConfiguration();
        $match = $this->matcher->match($line->product_id, $line->sku_id, $line->item_id, $configuration,
            lock: $lock, requireMaterials: true, standardOnly: true);
        if ($line->item && in_array($match['status'], ['missing', 'empty_materials'], true)) {
            // 无清单也可直接排产，冻结本次锁内解析的路线，避免建单时再次自动匹配。
            $plan = $this->plans->build($line->item, $line->product_id, $line->sku_id, $configuration, $baseQty,
                skipAutoMatch: true, lockRouting: $lock);
            $revision = hash('sha256', json_encode(['no_standard_bom', (int) $line->item_id, $this->routingIdentity($plan)], JSON_THROW_ON_ERROR));
            return ['snapshot' => null, 'plan' => $plan, 'block_reason' => null, 'revision' => $revision];
        }
        if (! $line->item || $match['status'] !== 'matched') return ['snapshot' => null, 'plan' => null, 'block_reason' => $match['block_reason']];

        $snapshot = $this->plans->freezeBom($match['bom_snapshot'], (int) $line->item_id, $lock);
        $plan = $this->plans->build($line->item, $line->product_id, $line->sku_id, $configuration, $baseQty, bomSnapshot: $snapshot, lockRouting: $lock);
        $assignments = $this->assignments($plan);
        $items = Item::query()->with('unit.standardUnit')->whereKey(array_values(array_unique(array_column($snapshot['items'], 'component_item_id'))))
            ->when($lock, fn ($q) => $q->with(['unit' => fn ($unit) => $unit->lockForUpdate(), 'unit.standardUnit' => fn ($unit) => $unit->lockForUpdate()]))
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        $bomUnits = Unit::query()->with('standardUnit')->whereKey(array_values(array_unique(array_filter(array_column($snapshot['items'], 'unit_id')))))
            ->when($lock, fn ($q) => $q->lockForUpdate()->with(['standardUnit' => fn ($unit) => $unit->lockForUpdate()]))->get()->keyBy('id');

        $routingIdentity = $this->routingIdentity($plan);
        $removalBlock = $snapshot['phantom_expansion_complete'] ? null : 'BOM 还有虚拟件未完整展开，请先补齐生产资料。';
        foreach ($snapshot['items'] as $index => &$position) {
            $item = $items->get((int) $position['component_item_id']);
            $unit = $this->units->canonicalUnit($item?->unit);
            $bomUnit = $this->units->canonicalUnit($bomUnits->get($position['unit_id'] ?? 0)) ?? $unit;
            // 配置下料可重复引用原行，保留配置序号以区分这些用料位置。
            $position['sales_position_key'] = ($position['position_path'] ?? $position['position_uid'] ?? $position['id'])
                .':'.$position['id'].(isset($position['configuration_requirement_index']) ? ':'.$position['configuration_requirement_index'] : '');
            $position['component_snapshot'] = $item ? $this->component($item) : [
                'id' => (int) $position['component_item_id'], 'item_code' => $position['component_item_code'],
                'item_name' => $position['component_item_name'], 'spec' => null, 'unit_name' => $bomUnit?->unit_name,
            ];
            $position['sales_unit_id'] = $unit?->id;
            $position['sales_operation_name'] = $assignments[$index]['name'] ?? null;
            $position['replacement_block_reason'] = match (true) {
                $removalBlock !== null => $removalBlock,
                ! $item || ! $unit || $bomUnit?->id !== $unit->id => '原物料的库存基本单位和 BOM 用量单位不一致。',
                $item->isPhantom(), ! empty($position['child_bom_id']), WorkOrderService::isChildOrderItem($item) => '此位置涉及子 BOM，请由技术处理。',
                $item->cuttingMode() !== 'none', $item->materialManagementMode() !== 'quantity', ! empty($position['cutting_quantity_snapshot']) => '此位置涉及尺寸下料或按实物管理，请由技术处理。',
                default => null,
            };
        }
        unset($position);

        $revision = hash('sha256', json_encode([$this->revisionSource($snapshot), $routingIdentity], JSON_THROW_ON_ERROR));
        $snapshot['sales_confirmation'] = ['revision' => $revision, 'has_replacements' => false];
        // 移除资格和展开行序均由已有快照决定，追加展示字段不应使旧版替换草稿失效。
        foreach ($snapshot['items'] as $index => &$position) {
            $position['removal_block_reason'] = $removalBlock;
            $position['sales_position_index'] = $index;
            $position['operation_assignment_source'] = $assignments[$index]['source'] ?? null;
        }
        unset($position);
        $plan['bom'] = $snapshot;
        return ['snapshot' => $snapshot, 'plan' => $plan, 'block_reason' => implode('；', $plan['block_reasons']) ?: null];
    }

    /** 每次调整后按本次展开行号回填，规则新增行可能没有明细 ID，比例分配也可能一行对应多道工序。 */
    private function assignments(array $plan): Collection
    {
        $names = collect($plan['operations'])->pluck('operation_name', 'key');
        return collect($plan['materials'])->groupBy('source_line_index')->map(fn ($rows) => [
            'name' => $rows->map(fn ($row) => $names->get($row['operation_key']))->filter()->unique()->implode('、') ?: null,
            'source' => $rows->first()['operation_assignment_source'] ?? null,
        ]);
    }

    /** 旧版销售调整草稿按 JSON 字段顺序校验版本。缺省计划不改变旧指纹，实际生效的动作仍须参与核对。 */
    private function revisionSource(array $snapshot): array
    {
        if (empty($snapshot['routing_plan']['operation_diffs'])) unset($snapshot['routing_plan']);
        foreach ($snapshot['items'] as &$line) {
            if (isset($line['child_bom_snapshot'])) $line['child_bom_snapshot'] = $this->revisionSource($line['child_bom_snapshot']);
        }
        unset($line);
        return $snapshot;
    }

    /** 订单确认摘要必须取本次实际路线，不能再单独匹配未经裁剪的默认路线。 */
    private function routingSummary(?array $plan): ?array
    {
        $routing = $plan['routing'] ?? null;
        if (! $routing) return null;
        $ops = collect($plan['operations']);
        $shipment = $ops->where('execution_context', 'shipment');
        return [
            'routing_id' => $routing['routing_id'], 'routing_name' => $routing['routing_name'], 'version' => $routing['version'],
            'production_operations' => $ops->where('execution_context', 'production')->pluck('operation_name')->values()->all(),
            'shipment_operations' => $shipment->pluck('operation_name')->values()->all(),
            'packaging_schemes' => $shipment->pluck('packaging_scheme_name')->filter()->unique()->values()->all(),
        ];
    }

    private function routingIdentity(array $plan): array
    {
        return collect([...$plan['operations'], ...($plan['routing']['skipped_operations'] ?? [])])->map(function (array $op) {
            $identity = array_intersect_key($op, array_flip([
                'routing_operation_id', 'operation_id', 'sequence', 'execution_context', 'operation_name', 'material_supply_rules',
            ]));
            $settings = $op['parameters'] ?? [];
            if (($settings['default_enabled'] ?? true) === false) $identity['default_enabled'] = false;
            if (! empty($settings['is_default_material_operation'])) $identity['is_default_material_operation'] = true;
            if (! empty($settings['category_supply_rules'])) $identity['category_supply_rules'] = $settings['category_supply_rules'];
            return $identity;
        })->all();
    }

    private function productionOperations(?array $plan): array
    {
        return collect($plan['operations'] ?? [])->where('execution_context', 'production')
            ->map(fn (array $op) => [
                'operation_id' => (int) $op['operation_id'], 'routing_operation_id' => (int) $op['routing_operation_id'],
                'sequence' => (int) $op['sequence'], 'operation_name' => $op['operation_name'],
            ])->values()->all();
    }

    private function detail(?array $snapshot, float $baseQty, bool $historical = false): ?array
    {
        if ($snapshot === null) return null;
        $display = fn (array $position) => [
            'position_key' => $position['sales_position_key'],
            'position_index' => $position['sales_position_index'] ?? null,
            'added' => (bool) ($position['added'] ?? false),
            'component_item_id' => (int) $position['component_item_id'],
            'component_item_code' => $position['component_item_code'], 'component_item_name' => $position['component_item_name'],
            'spec' => $position['component_snapshot']['spec'], 'unit_name' => $position['component_snapshot']['unit_name'],
            'qty' => (float) (data_get($position, 'cutting_quantity_snapshot.theoretical_qty') ?? $position['qty']),
            'loss_rate' => (float) ($position['loss_rate'] ?? 0), 'fixed_qty' => (float) ($position['fixed_qty'] ?? 0),
            'total_required_qty' => $baseQty > 0 ? WorkOrderPlanBuilder::requiredQuantity($position, $baseQty) : 0,
            'operation_name' => $position['sales_operation_name'],
            'operation_assignment_source' => $position['operation_assignment_source'] ?? null,
            'rule_source' => $position['rule_source'] ?? null,
            'can_replace' => ! $historical && $position['replacement_block_reason'] === null,
            'replacement_block_reason' => $position['replacement_block_reason'] ?? null,
            'can_remove' => ! $historical && ($position['removal_block_reason'] ?? null) === null,
            'removal_block_reason' => $position['removal_block_reason'] ?? null,
            'original_component' => $position['original_component'] ?? null,
        ];
        return [
            'id' => isset($snapshot['id']) ? (int) $snapshot['id'] : null, 'bom_no' => $snapshot['bom_no'], 'version' => $snapshot['version'],
            'has_standard_bom' => ! empty($snapshot['id']),
            'temporary_bom_no' => data_get($snapshot, 'sales_confirmation.temporary_bom_no')
                ?? (($snapshot['bom_type'] ?? null) === 'temporary' ? $snapshot['bom_no'] : null),
            'revision' => data_get($snapshot, 'sales_confirmation.revision'),
            'production_base_qty' => $baseQty,
            'applied_rules' => $snapshot['applied_rules'] ?? [],
            'resolved_bom_options' => $snapshot['resolved_bom_options'] ?? [],
            'bom_option_labels' => $snapshot['bom_option_labels'] ?? [],
            'adjustment_reason' => data_get($snapshot, 'sales_confirmation.adjustment_reason'),
            'block_reason' => implode('；', $snapshot['phantom_expansion_block_reasons'] ?? []) ?: null,
            'items' => array_map($display, $snapshot['items']),
            'removed_items' => array_map(fn (array $position) => $display($position) + ['removed' => true],
                data_get($snapshot, 'sales_confirmation.removed_items', [])),
        ];
    }

    private function component(Item $item): array
    {
        return [
            'id' => (int) $item->id, 'item_code' => $item->item_code, 'item_name' => $item->item_name,
            'spec' => $item->spec ?: $item->model, 'model' => $item->model, 'material_grade' => $item->material_grade, 'unit_name' => $item->unit?->unit_name,
        ];
    }

    private function additionComponent(Item $item, Unit $unit): array
    {
        // 保持标准位置的快照结构不变，避免旧版替换草稿因新增展示字段而发生版本冲突。
        return array_replace($this->component($item), [
            'unit_name' => $unit->unit_name,
            'unit_precision' => in_array($item->cuttingMode(), ['sheet', 'length'], true) ? 4 : min(4, (int) $unit->decimal_places),
        ]);
    }

    private function additionQuery(int $outputItemId): Builder
    {
        return Item::query()->with('unit.standardUnit')->whereKeyNot($outputItemId)
            ->where('management_scope', 'factory')->where('status', 'enabled')->where('is_stock_item', true)
            ->whereNotIn('item_type', ['service', 'office_consumable'])->where('material_management_mode', 'quantity')
            ->where(fn ($q) => $q->whereNull('manufacturing_strategy')->orWhere('manufacturing_strategy', '!=', 'phantom'))
            ->whereHas('unit', fn ($unit) => $unit->where('status', 'enabled')->where(fn ($q) => $q
                ->where('is_legacy', false)->orWhereNull('standard_unit_id')
                ->orWhereHas('standardUnit', fn ($standard) => $standard->where('status', 'enabled'))));
    }

    private function materialQuery(): Builder
    {
        return Item::query()->with('unit.standardUnit')->where('management_scope', 'factory')->where('status', 'enabled')
            ->where('is_stock_item', true)->whereNotIn('item_type', ['service', 'office_consumable'])
            ->where('material_management_mode', 'quantity')->where('is_length_cut_material', false)
            ->where(fn ($q) => $q->whereNull('cutting_mode')->orWhereIn('cutting_mode', ['none', '']))
            ->where('manufacturing_strategy', '!=', 'phantom')
            ->where(fn ($q) => $q->whereNotIn('item_type', ['semi_finished', 'finished_product'])->orWhere('manufacturing_strategy', 'purchase')
                ->orWhere(fn ($legacy) => $legacy->whereIn('manufacturing_strategy', ['', 'unspecified'])
                    ->where('is_purchase_item', true)->where('is_production_item', false)));
    }

    private function assertPosition(array $position): void
    {
        if ($position['replacement_block_reason']) $this->invalid($position['replacement_block_reason']);
    }

    private function assertRevision(array $resolved, ?string $revision): void
    {
        $current = $resolved['snapshot']['sales_confirmation']['revision'] ?? $resolved['revision'] ?? null;
        if (! $current || ! $revision || ! hash_equals($current, $revision)) {
            throw new WorkOrderDomainException('bom_revision_conflict', '标准 BOM 或用料工序已变化，请重新计算并核对本单调整。', 409);
        }
    }

    private function invalid(string $message, string $field = 'bom_replacements'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
