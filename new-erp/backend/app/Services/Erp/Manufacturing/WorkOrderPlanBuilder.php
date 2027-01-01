<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\Bom;
use App\Models\Erp\Item;
use App\Models\Erp\ItemCategory;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\ProductionRouting;
use App\Services\Erp\BomMatcher;
use App\Services\Erp\BomOperationStandardService;
use App\Services\Erp\InventoryAvailabilityService;
use App\Services\Erp\BomExplosionEngine;
use App\Services\Erp\ProductionMasterDataService;
use Illuminate\Support\Facades\DB;

/**
 * 工单“怎么做”：按产品匹配 BOM 和工艺路线，把 BOM 用量按路线分到各工序。
 * 只算不写库；建单、换版本、预览都走这里，保证同一口径。
 */
final class WorkOrderPlanBuilder
{
    public function __construct(
        private readonly BomMatcher $bomMatcher,
        private readonly BomExplosionEngine $explosion,
        private readonly ProductionMasterDataService $masterData,
        private readonly InventoryAvailabilityService $availability,
    ) {}

    /**
     * @return array{bom: ?array, routing: ?array, operations: array, materials: array, block_reasons: array, non_material_block_reasons: array, bom_selection_error: ?string}
     */
    public function build(Item $item, ?int $productId, ?int $skuId, ?array $configuration, float $qty, ?int $bomId = null, ?int $routingId = null, ?array $bomSnapshot = null, ?array $routingSnapshot = null, bool $allowAnyActiveRouting = false, bool $skipAutoMatch = false, bool $standardOnly = false, bool $lockRouting = true): array
    {
        $blocks = [];
        // 已保存工单的用量依据来自自身快照，换路线不能重新解析已修改的 BOM 主档。
        if ($item->isPhantom()) $blocks[] = '这个物料是虚拟件，不单独建工单，用料会在上级工单里直接展开';
        $bom = $bomSnapshot ?? ($skipAutoMatch && $bomId === null ? null : $this->bom($item, $productId, $skuId, $configuration, $bomId, $blocks, $standardOnly));
        if ($bom && $bomSnapshot === null) {
            $bom = $this->freezeBom($bom, (int) $item->id, $bomId && DB::transactionLevel() > 0);
        }
        if (($bom['phantom_expansion_complete'] ?? null) === false) {
            $blocks = array_merge($blocks, $bom['phantom_expansion_block_reasons'] ?? ['虚拟件用料尚未完整展开，请调整工单重新选择 BOM 后保存。']);
        } elseif ($bom && empty($bom['items'])) {
            $blocks['bom_selection'] = BomMatcher::emptyMaterialsMessage((string) ($bom['bom_no'] ?? $bom['id']));
            $bom = null;
        }
        // 未指定路线时优先用 BOM 选用的路线（仍须有效且适用于本物料），否则按原默认路线规则匹配。
        $bomId = ! empty($bom['standalone_custom']) && ($bom['id'] ?? null) === null ? null : (isset($bom['id']) ? (int) $bom['id'] : $bomId);
        $routingPlan = $bom['routing_plan'] ?? [];
        if (! $routingId && $bomId) {
            // 新快照保留求值时选定的版本。老快照没有 routing_plan 才回读 BOM。
            $bomRouting = (int) (array_key_exists('routing_id', $routingPlan)
                ? $routingPlan['routing_id'] : Bom::query()->whereKey($bomId)->value('routing_id'));
            if ($bomRouting && ProductionRouting::query()->where('status', 'active')->applicableToItem((int) $item->id)
                ->whereHas('operations', fn ($q) => $q->where('execution_context', 'production')->orWhereNull('execution_context'))
                ->whereKey($bomRouting)->exists()) $routingId = $bomRouting;
        }
        $routing = $routingSnapshot ?? $this->routing($item, $productId, $skuId, $routingId, $blocks, $allowAnyActiveRouting, $lockRouting);
        if ($routing) $routing = $this->applyRoutingPlan($routing, $routingPlan, $blocks);
        // 仅自动重试传入已核验有效的原路线；补上新 BOM 时须计算其标准，不能沿用无 BOM 时的计酬。
        if ($routing && ($routingSnapshot === null || (int) ($routing['standards_bom_id'] ?? 0) !== (int) $bomId))
            $routing = $this->applyBomStandards($routing, $bomId, $item, $productId, $bom ?? []);
        $operations = $routing ? $routing['operations'] : [];
        // 销售确认调整后会重新分配用料。路线等阻断须保留，已移除物料的工序阻断不能带入新计划。
        $nonMaterialBlocks = array_values($blocks);
        $materials = $bom && ($bom['phantom_expansion_complete'] ?? null) !== false ? $this->materials($bom['items'], $routing, $qty, $blocks) : [];

        return ['bom' => $bom, 'routing' => $routing, 'operations' => $operations, 'materials' => $materials,
            'block_reasons' => array_values(array_unique($blocks)), 'non_material_block_reasons' => $nonMaterialBlocks,
            'bom_selection_error' => $blocks['bom_selection'] ?? null];
    }

    public function freezeBom(array $bom, int $itemId, bool $lock = false): array
    {
        return $this->explosion->freeze($bom, $itemId, $lock);
    }

    public function applyConfirmedMaterials(array $plan, array $bom, float $qty): array
    {
        $plan['bom'] = $bom;
        $plan['block_reasons'] = $plan['non_material_block_reasons'];
        $plan['materials'] = $this->materials($bom['items'], $plan['routing'], $qty, $plan['block_reasons']);
        $plan['block_reasons'] = array_values(array_unique($plan['block_reasons']));
        return $plan;
    }

    /** 自制半成品可共用车间路线；其他自制件没有唯一默认路线时也允许手选，自动匹配仍遵守原适用范围。 */
    public function allowStockRouting(Item $item, ?int $productId = null, ?int $skuId = null): bool
    {
        if ($item->isPhantom() || $item->isPurchaseFulfilledItem() || $item->manufacturing_strategy === 'purchase') return false;
        if ($item->item_type === 'semi_finished') return true;
        return ($item->manufacturing_strategy === 'make' || $item->is_production_item || WorkOrderService::isChildOrderItem($item))
            && $this->masterData->defaultRoutingMatches((int) $item->id, $productId, $skuId, false)->count() !== 1;
    }

    public function isBomEligible(int $bomId, int $itemId): bool
    {
        // 下达事务与主档停用/编辑共用 BOM 行锁，资格校验须读取当前已提交状态。
        return $this->explosion->eligibleQuery(includeTemporary: true)->whereKey($bomId)->where('output_item_id', $itemId)->lockForUpdate()->first(['id']) !== null;
    }

    /**
     * 每道工序料够不够：已收的料 + 当前可用库存。
     * 板材、管材保留开料入口，已直接收料的数量也要计入齐套。
     */
    public function kitting(array $materials, array $operations, ?MfgWorkOrder $wo = null): array
    {
        $ids = array_values(array_unique(array_map('intval', array_column($materials, 'component_item_id'))));
        [$available] = $this->availableForKitting($ids);
        // 只有自用改装才额外核对原件库存，普通物料仍按原批量查询口径计算。
        if ($wo && in_array((int) $wo->item_id, $ids, true))
            $available[(int) $wo->item_id] = app(MaterialIssueService::class)->selfComponentAvailable($wo);
        $remaining = $available;
        $result = [];
        foreach ($operations as $op) {
            if ($op['execution_context'] !== 'production') continue;
            $key = $op['key'];
            $rows = [];
            foreach ($materials as $m) {
                if ($m['operation_key'] !== $key) continue;
                $m['participates_in_kitting'] = $m['participates_in_kitting'] && ! in_array($m['supply_mode'] ?? null, MaterialDeliveryService::NOT_DELIVERED, true);
                $coveredQty = (float) ($m['cutting_covered_qty'] ?? $m['issued_qty'] ?? 0);
                $need = max(0, (float) $m['required_qty'] - $coveredQty);
                $have = (float) ($remaining[$m['component_item_id']] ?? 0);
                $use = min($need, $have);
                if ($m['participates_in_kitting']) $remaining[$m['component_item_id']] = $have - $use;
                $rows[] = $m + [
                    'issue_mode' => in_array($m['cutting_mode'] ?? null, ['sheet', 'length'], true) ? 'cutting' : 'receive',
                    'available_qty' => round((float) ($available[$m['component_item_id']] ?? 0), 4),
                    'covered_qty' => round($use + $coveredQty, 4),
                    'shortage_qty' => $m['participates_in_kitting'] ? round(max(0, $need - $use), 4) : 0,
                ];
            }
            $short = array_values(array_filter($rows, fn ($r) => $r['shortage_qty'] > 0.00001));
            $result[] = ['operation_key' => $key, 'operation_name' => $op['operation_name'], 'sequence' => $op['sequence'],
                'status' => ! $rows ? 'no_material' : ($short ? 'short' : 'ready'), 'shortage_count' => count($short), 'materials' => $rows];
        }
        return $result;
    }

    /**
     * 齐套口径的可用量：按数量管理的取可出库量，按实物管理的板料/管料按在库实物估算。
     * @return array{0: array<int, float>, 1: int[]} 可用量（按物料），按实物管理的物料 id
     */
    public function availableForKitting(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $available = $this->availability->availableBaseQuantities($ids);
        $physicalItems = $ids ? Item::query()->with('unit')->whereIn('id', $ids)->get()->filter(fn (Item $i) => $i->materialManagementMode() === 'physical') : collect();
        $physical = $physicalItems->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($physical) {
            $cutting = app(CuttingService::class);
            $heldBalances = MaterialDeliveryService::holds()['balances'];
            foreach ($physicalItems as $item) {
                $available[(int) $item->id] = 0;
                $remaining = [];
                // 与实际开料共用仓库、库位、实物状态及整张/整根可领口径；余料不计预计齐套。
                foreach ($cutting->sourceQuery($item)->where('cut_lot.material_form', '!=', 'REMNANT')->get() as $balance) {
                    $source = $cutting->source($balance, $item, [], $heldBalances);
                    $remaining[$balance->id] ??= $source['inventory_available_qty'];
                    if (bccomp($remaining[$balance->id], $source['inventory_qty'], 8) < 0) continue;
                    $available[(int) $item->id] += (float) $source['inventory_qty'];
                    $remaining[$balance->id] = bcsub($remaining[$balance->id], $source['inventory_qty'], 8);
                }
            }
        }
        return [$available, $physical];
    }

    /** 每台预计材料成本：按库存加权平均成本，没有库存时用标准成本或最近采购价。 */
    public function estimateMaterialCost(array $materials, float $qty): ?float
    {
        if (! $materials || $qty <= 0) return null;
        $ids = array_values(array_unique(array_column($materials, 'component_item_id')));
        $balances = \App\Models\Erp\InventoryBalance::query()->whereIn('item_id', $ids)
            ->selectRaw('item_id, SUM(quantity_on_hand) AS qty, SUM(inventory_value) AS value')->groupBy('item_id')->get()->keyBy('item_id');
        $items = Item::query()->whereIn('id', $ids)->get(['id', 'standard_cost', 'last_purchase_price'])->keyBy('id');
        $total = 0.0;
        foreach ($materials as $m) {
            $b = $balances->get($m['component_item_id']);
            $price = $b && (float) $b->qty > 0 ? (float) $b->value / (float) $b->qty : 0.0;
            if ($price <= 0) {
                $standard = (float) ($items->get($m['component_item_id'])?->standard_cost ?? 0);
                $price = $standard > 0 ? $standard : (float) ($items->get($m['component_item_id'])?->last_purchase_price ?? 0);
            }
            $total += $price * (float) $m['required_qty'];
        }
        return round($total / $qty, 2);
    }

    private function bom(Item $item, ?int $productId, ?int $skuId, ?array $configuration, ?int $bomId, array &$blocks, bool $standardOnly): ?array
    {
        if ($bomId) {
            // 换版事务锁定所选 BOM、用料与工序绑定，避免重建期间被主档编辑切到另一份依据。
            $selection = $this->explosion->select($productId, $skuId, (int) $item->id, $bomId,
                lock: DB::transactionLevel() > 0, requireMaterials: true, matchScope: false);
            if ($selection['status'] !== 'matched') {
                $blocks['bom_selection'] = $selection['block_reason'];
                return null;
            }
            $bom = $selection['bom'];
            // 重新规划本单临时 BOM 时有冻结快照。禁止手填其他工单的临时版本绕过候选过滤。
            if ($bom->bom_type === 'temporary') {
                $blocks['bom_selection'] = '临时 BOM 仅供所属工单使用，不能手动套用。';
                return null;
            }
            return $this->explosion->snapshot($bom, $configuration) + ['bom_type' => $bom->bom_type];
        }
        $match = $this->bomMatcher->match($productId, $skuId, $item->id, $configuration, requireMaterials: true, standardOnly: $standardOnly);
        // 历史空版本不提供任何可执行用料。只有明确指定版本时才要求它有有效明细。
        if (in_array($match['status'], ['missing', 'empty_materials'], true)) return null;
        if ($match['status'] !== 'matched') {
            $blocks[] = $match['status'] === 'conflict' ? '有多个可用 BOM 且没有唯一默认版本，请指定 BOM' : $match['block_reason'];
            return null;
        }
        // 已匹配时仅有唯一候选。保留同一次求值的选配和命中规则，不再回查主档重拼明细。
        return $match['bom_snapshot'] + $match['candidates'][0];
    }

    /**
     * 把 BOM 上这条路线每道节点的工时与解析后的比例写入路线快照：工单工序、包装作业都从同一快照取值，口径一致。
     * 工时未设保持 NULL（不按 0 计）；比例来源 bom/zero/category/default/missing 一并记录，模板后改不追溯。
     */
    private function applyBomStandards(array $routing, ?int $bomId, Item $item, ?int $productId, array $bom): array
    {
        $service = app(BomOperationStandardService::class);
        $overrides = $service->mergeOverrides($bom['routing_plan']['operation_standards'] ?? [], $bom['custom_operation_standards'] ?? []);
        $standards = $service->resolveForPlan($bomId, (int) $routing['routing_id'], (int) $item->id, $productId, $overrides);
        $routing['operations'] = array_map(function (array $op) use ($standards): array {
            $row = $standards[(int) $op['routing_operation_id']] ?? null;
            return array_merge($op, [
                'setup_standard_minutes' => $row['setup_minutes'] ?? null,
                'unit_standard_minutes' => $row['unit_minutes'] ?? null,
                'performance_rate' => $row['performance_rate'] ?? null,
                'pricing_mode' => $row['pricing_mode'] ?? 'sales_ratio',
                'fixed_unit_price' => $row['fixed_unit_price'] ?? null,
                'performance_source' => $row['performance_source'] ?? 'missing',
                'performance_template' => $row['performance_template'] ?? null,
            ]);
        }, $routing['operations']);
        $routing['standards_bom_id'] = $bomId;
        return $routing;
    }

    private function routing(Item $item, ?int $productId, ?int $skuId, ?int $routingId, array &$blocks, bool $allowAnyActiveRouting, bool $lock): ?array
    {
        if ($routingId) {
            $routing = ProductionRouting::query()->where('status', 'active')
                ->when(! $allowAnyActiveRouting, fn ($q) => $q->applicableToItem((int) $item->id))
                ->when($lock, fn ($q) => $q->lockForUpdate())->find($routingId);
            if (! $routing) { $blocks[] = '所选工艺路线已失效或不是这个产品的路线'; return null; }
        } else {
            $matches = $this->masterData->defaultRoutingMatches((int) $item->id, $productId, $skuId, $lock);
            if ($matches->isEmpty()) { $blocks[] = '没有适用的生效工艺路线，请先建路线'; return null; }
            if ($matches->count() > 1) { $blocks[] = '适用工艺路线不唯一且没有唯一默认，请指定路线'; return null; }
            $routing = $matches->first();
        }
        // 预览和选料由 snapshot 按需读取，真正确认时重读并锁住路线节点及其供料规则。
        if ($lock) {
            $routing->load(['operations' => fn ($q) => $q->lockForUpdate(), 'operations.operation' => fn ($q) => $q->lockForUpdate(),
                'operations.materialSupplyRules' => fn ($q) => $q->lockForUpdate()]);
        }
        $snapshot = $this->masterData->snapshot($routing, (int) $item->id);
        $snapshot['is_default'] = (bool) $routing->is_default;
        return $snapshot;
    }

    /** 试算、销售确认、正式工单共用同一份裁剪结果。跳过的节点仅作追溯，不能进入执行工序和齐套。 */
    public function applyRoutingPlan(array $routing, array $plan, array &$blocks): array
    {
        $included = array_fill_keys($plan['included_operation_ids'] ?? [], true);
        $excluded = array_fill_keys($plan['excluded_operation_ids'] ?? [], true);
        $referenced = $included + $excluded + ($plan['operation_standards'] ?? []);
        $operations = $routing['operations'];
        // 自动重试可能是在原先无 BOM 的工单上补选 BOM，须能重新启用当时默认跳过的节点。
        if (! empty($routing['skipped_operations'])) {
            $operations = collect([...$operations, ...$routing['skipped_operations']])->sortBy('sequence')->values()->all();
        }
        $active = $skipped = [];
        $productionCount = 0;
        foreach ($operations as $op) {
            $id = (int) $op['routing_operation_id'];
            $op['key'] ??= 'r'.$id;
            $op['execution_context'] ??= 'production';
            if ($op['execution_context'] === 'production') {
                unset($referenced[$id]);
                $enabled = isset($included[$id]) || (! isset($excluded[$id]) && ($op['parameters']['default_enabled'] ?? true) !== false);
                if (! $enabled && ($op['output_mode'] ?? 'flow_only') !== 'flow_only') {
                    $blocks[] = '入库工序不能跳过，请检查工艺路线和 BOM 条件规则。';
                } elseif (! $enabled) {
                    $skipped[] = $op;
                    continue;
                }
                $productionCount++;
            }
            $active[] = $op;
        }
        if ($referenced) $blocks[] = 'BOM 条件规则指定的工序不属于当前车间路线，请重新核对工艺路线和条件规则。';
        if (! $productionCount) $blocks[] = '条件规则裁剪后工艺路线没有剩余车间生产工序，请检查 BOM 条件规则或工艺路线';
        $routing['operations'] = $active;
        $routing['skipped_operations'] = $skipped;
        $routing['operation_count'] = count($active);
        $routing['production_operation_count'] = $productionCount;
        return $routing;
    }

    /** 正式需求和技术缺料提醒共用同一数量口径，固定用量只按整张工单加一次。 */
    public static function requiredQuantity(array $line, float $qty): float
    {
        return BomExplosionEngine::requiredQuantity($line, $qty);
    }

    /** 只用实际车间工序分料。跨工序单料比例须整体生效，丢掉任意一段都会少领料。 */
    public function materials(array $bomItems, ?array $routing, float $qty, array &$blocks): array
    {
        $production = collect($routing['operations'] ?? [])->where('execution_context', 'production');
        $byRouting = $production->keyBy('routing_operation_id');
        $byOperation = $production->groupBy('operation_id');
        $default = $production->first(fn ($op) => ! empty($op['parameters']['is_default_material_operation']));
        $rules = $production->concat($routing['skipped_operations'] ?? [])->flatMap(fn ($op) => $op['material_supply_rules'] ?? [])
            ->groupBy('component_item_id');
        $categories = [];
        foreach ($production as $op) {
            foreach ($op['parameters']['category_supply_rules'] ?? [] as $rule) {
                $categories[$rule['category_id']] = $rule + ['key' => $op['key']];
            }
        }
        $parents = $categories ? ItemCategory::query()->where('category_type', 'item')->where('management_scope', 'factory')
            ->pluck('parent_id', 'id')->all() : [];
        $ids = array_merge(array_column($bomItems, 'component_item_id'), array_column(array_column($bomItems, 'original_component'), 'id'));
        $items = Item::query()->with('unit')->whereIn('id', array_unique($ids))->get()->keyBy('id');
        $rows = [];
        foreach ($bomItems as $index => $line) {
            $componentId = (int) $line['component_item_id'];
            $item = $items->get($componentId);
            $name = $line['component_item_name'] ?? $item?->item_name ?? '#'.$componentId;
            $unitQty = (float) (data_get($line, 'cutting_quantity_snapshot.theoretical_qty') ?? $line['qty']);
            $loss = (float) ($line['loss_rate'] ?? 0);
            $fixed = (float) ($line['fixed_qty'] ?? 0);
            $total = self::requiredQuantity($line, $qty);
            // 销售人工替代保留原位置的供料依据。条件替换已清除旧绑定，按新物料重新匹配。
            $supplyId = (int) ($line['original_component']['id'] ?? $componentId);
            $componentRules = $rules->get($supplyId, collect());
            $categoryRule = $componentRules->isEmpty() && $categories
                ? $this->nearestCategoryRule((int) $items->get($supplyId)?->category_id, $parents, $categories) : null;
            $lineTarget = (int) ($line['target_routing_operation_id'] ?? 0);
            $operationId = (int) ($line['operation_id'] ?? 0);
            $targets = [];
            $source = null;
            if ($lineTarget || $operationId) {
                $op = $lineTarget ? $byRouting->get($lineTarget) : $byOperation->get($operationId)?->first();
                if (! $op) {
                    $blocks[] = ($lineTarget ? '定制 BOM' : 'BOM')." 物料 {$name} 指定的用料工序已被当前选配条件跳过或不在工艺路线中，请调整规则或物料工序绑定";
                } else {
                    $rule = $componentRules->firstWhere('target_routing_operation_id', $op['routing_operation_id']);
                    // 临时 BOM 会把自动分料冻结成显式目标。目标相同时保留该工序的供料和免齐套设置。
                    if (($categoryRule['key'] ?? null) === $op['key']) $rule = $categoryRule;
                    $targets[] = ['key' => $op['key']] + ($rule ?? []);
                    $source = $lineTarget ? 'custom_bom' : (($line['assignment_source'] ?? null) === 'rule_override' ? 'rule_override' : 'bom_line');
                }
            } elseif ($componentRules->isNotEmpty()) {
                if ($componentRules->contains(fn ($rule) => ! $byRouting->has($rule['target_routing_operation_id']))) {
                    $blocks[] = "物料 {$name} 的单料供料规则指向已跳过或无效的车间工序，请重新分配用量或指定用料工序。";
                } elseif (abs((float) $componentRules->sum('required_qty_ratio') - 1) > 0.000001) {
                    $blocks[] = "物料 {$name} 的工序用量占比合计必须等于 100%，请核对工艺路线。";
                } else {
                    $source = 'routing_item_rule';
                    foreach ($componentRules as $rule) {
                        $targets[] = ['key' => $byRouting->get($rule['target_routing_operation_id'])['key'],
                            'ratio' => (float) $rule['required_qty_ratio']] + $rule;
                    }
                }
            } elseif ($categoryRule) {
                $targets[] = $categoryRule;
                $source = 'routing_category_rule';
            } elseif ($production->isNotEmpty()) {
                $targets[] = ['key' => ($default ?? $production->first())['key']];
                $source = $default ? 'routing_default_operation' : 'routing_first_operation';
            }
            // 保留未分配的需求以便调整和预览。阻断行不能再落到首道或任意其他工序。
            if (! $targets) $targets[] = ['key' => null];
            foreach ($targets as $target) {
                $ratio = $target['ratio'] ?? 1.0;
                $mode = $target['supply_mode'] ?? null;
                $rows[] = [
                    'source_line_index' => $index, 'operation_assignment_source' => $source,
                    'operation_key' => $target['key'], 'bom_item_id' => $line['id'] ?? null,
                    'component_item_id' => $componentId,
                    'component_item_code' => $line['component_item_code'] ?? $item?->item_code,
                    'component_item_name' => $line['component_item_name'] ?? $item?->item_name,
                    'unit_name' => $line['component_snapshot']['unit_name'] ?? $item?->unit?->unit_name,
                    'unit_qty' => $unitQty, 'loss_rate' => $loss, 'fixed_qty' => $fixed, 'qty_ratio' => $ratio,
                    'required_qty' => round($total * $ratio, 4), 'issued_qty' => 0,
                    'supply_mode' => $mode,
                    'participates_in_kitting' => ($target['participates_in_kitting'] ?? true) && ! in_array($mode, MaterialDeliveryService::NOT_DELIVERED, true),
                    'cutting_mode' => $item ? $item->cuttingMode() : null,
                    'position_path' => $line['position_path'] ?? $line['position_uid'] ?? null,
                    'remark' => ($line['phantom_item_name'] ?? null) ? trim('来自虚拟件 '.$line['phantom_item_name'].' '.($line['remark'] ?? '')) : ($line['remark'] ?? null),
                ];
            }
        }
        return $rows;
    }

    private function nearestCategoryRule(int $categoryId, array $parents, array $rules): ?array
    {
        // 从自身分类向上查，子类覆盖父类。防止历史分类环导致无法结束。
        $seen = [];
        while ($categoryId && ! isset($seen[$categoryId])) {
            if (isset($rules[$categoryId])) return $rules[$categoryId];
            $seen[$categoryId] = true;
            $categoryId = (int) ($parents[$categoryId] ?? 0);
        }
        return null;
    }
}
