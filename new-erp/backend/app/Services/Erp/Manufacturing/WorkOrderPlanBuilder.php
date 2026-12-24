<?php

namespace App\Services\Erp\Manufacturing;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\Bom;
use App\Models\Erp\Item;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\ProductionRouting;
use App\Services\Erp\BomMatcher;
use App\Services\Erp\InventoryAvailabilityService;
use App\Services\Erp\BomExplosionEngine;
use App\Services\Erp\ProductionMasterDataService;
use Illuminate\Support\Collection;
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
        if (! $routingId && $bomId) {
            $bomRouting = (int) (Bom::query()->whereKey($bomId)->value('routing_id') ?? 0);
            if ($bomRouting && ProductionRouting::query()->where('status', 'active')->applicableToItem((int) $item->id)
                ->whereHas('operations', fn ($q) => $q->where('execution_context', 'production')->orWhereNull('execution_context'))
                ->whereKey($bomRouting)->exists()) $routingId = $bomRouting;
        }
        $routing = $routingSnapshot ?? $this->routing($item, $productId, $skuId, $routingId, $blocks, $allowAnyActiveRouting, $lockRouting);
        // 仅自动重试传入已核验有效的原路线；补上新 BOM 时须计算其标准，不能沿用无 BOM 时的计酬。
        if ($routing && ($routingSnapshot === null || (int) ($routing['standards_bom_id'] ?? 0) !== (int) $bomId))
            $routing = $this->applyBomStandards($routing, $bomId, $item, $productId, is_array($bom) ? ($bom['custom_operation_standards'] ?? null) : null);
        $operations = $routing ? $routing['operations'] : [];
        $production = array_values(array_filter($operations, fn ($op) => $op['execution_context'] === 'production'));
        if ($routing && ! $production) $blocks[] = '工艺路线里没有车间工序，请在路线里补上生产工序';
        // 销售确认调整后会重新分配用料。路线等阻断须保留，已移除物料的工序阻断不能带入新计划。
        $nonMaterialBlocks = array_values($blocks);
        $materials = $bom && ($bom['phantom_expansion_complete'] ?? null) !== false ? $this->materials($bom['items'], $operations, $qty, $blocks) : [];

        return ['bom' => $bom, 'routing' => $routing, 'operations' => $operations, 'materials' => $materials,
            'block_reasons' => array_values($blocks), 'non_material_block_reasons' => $nonMaterialBlocks,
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
        $plan['materials'] = $this->materials($bom['items'], $plan['operations'], $qty, $plan['block_reasons']);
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
    private function applyBomStandards(array $routing, ?int $bomId, Item $item, ?int $productId, ?array $overrides = null): array
    {
        $standards = app(\App\Services\Erp\BomOperationStandardService::class)
            ->resolveForPlan($bomId, (int) $routing['routing_id'], (int) $item->id, $productId, $overrides);
        $routing['operations'] = array_map(function (array $op) use ($standards): array {
            $row = $standards[(int) $op['routing_operation_id']] ?? null;
            return array_merge($op, [
                'setup_standard_minutes' => $row['setup_minutes'] ?? null,
                'unit_standard_minutes' => $row['unit_minutes'] ?? null,
                'performance_rate' => $row['performance_rate'] ?? null,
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
        $snapshot['operations'] = array_map(fn ($op) => $op + ['key' => 'r'.$op['routing_operation_id']], $snapshot['operations']);
        return $snapshot;
    }

    /** 正式需求和技术缺料提醒共用同一数量口径，固定用量只按整张工单加一次。 */
    public static function requiredQuantity(array $line, float $qty): float
    {
        return BomExplosionEngine::requiredQuantity($line, $qty);
    }

    /** BOM 决定总量，路线的供料规则决定分到哪道工序；没有规则的料默认给第一道车间工序。 */
    private function materials(array $bomItems, array $operations, float $qty, array &$blocks = []): array
    {
        $production = array_values(array_filter($operations, fn ($op) => $op['execution_context'] === 'production'));
        $firstKey = $production[0]['key'] ?? null;
        $rules = collect($operations)->flatMap(fn ($op) => collect($op['material_supply_rules'] ?? [])->map(fn ($rule) => $rule + ['host_key' => $op['key']]));
        $byRouting = collect($operations)->keyBy('routing_operation_id');
        $items = Item::query()->with('unit')->whereIn('id', array_column($bomItems, 'component_item_id'))->get()->keyBy('id');
        $rows = [];
        foreach ($bomItems as $line) {
            $componentId = (int) $line['component_item_id'];
            $unitQty = (float) (data_get($line, 'cutting_quantity_snapshot.theoretical_qty') ?? $line['qty']);
            $loss = (float) ($line['loss_rate'] ?? 0);
            $fixed = (float) ($line['fixed_qty'] ?? 0);
            $total = self::requiredQuantity($line, $qty);
            // 销售替换只改变此位置领用的物料，供料规则仍按该位置的标准物料匹配。
            $componentRules = $rules->where('component_item_id', (int) ($line['original_component']['id'] ?? $componentId));
            // 新增用料选“按路线默认”时会采用全部供料比例。若其中一部分落到发货节点，车间齐套将漏算这部分需求。
            if (! empty($line['added']) && empty($line['target_routing_operation_id']) && empty($line['operation_id'])
                && $componentRules->contains(fn ($rule) => ($byRouting->get($rule['target_routing_operation_id'])['execution_context'] ?? null) !== 'production')) {
                throw new WorkOrderDomainException('operation_invalid', '新增物料 '.($line['component_item_name'] ?? '').' 的供料规则未指向有效车间工序，请指定用料工序。');
            }
            // 定制 BOM 行可直接指定用在哪道工序。
            $lineTarget = (int) ($line['target_routing_operation_id'] ?? 0);
            if ($lineTarget && (! $byRouting->has($lineTarget) || $byRouting->get($lineTarget)['execution_context'] !== 'production')) {
                throw new WorkOrderDomainException('operation_invalid', '定制 BOM 的用料工序已不在当前车间路线中，请重新确认物料对应的工序。');
            }
            // 标准 BOM 行可按工序主档指定用料工序（共用路线时各规格用料不同也不用改路线），优先于路线供料规则。
            $bomOperationId = (int) ($line['operation_id'] ?? 0);
            $bomTarget = null;
            if (! $lineTarget && $bomOperationId) {
                $bomTarget = collect($production)->where('operation_id', $bomOperationId)->sortBy('sequence')->first();
                if (! $bomTarget) $blocks[] = 'BOM 物料 '.($line['component_item_name'] ?? '').' 指定的用料工序不在工艺路线的车间工序中，请调整 BOM 或路线';
            }
            $bomRule = $bomTarget ? $componentRules->first(fn ($rule) => (int) $rule['target_routing_operation_id'] === (int) $bomTarget['routing_operation_id']) : null;
            $lineRule = $lineTarget ? $componentRules->first(fn ($rule) => (int) $rule['target_routing_operation_id'] === $lineTarget) : null;
            $targets = $lineTarget
                ? [['key' => $byRouting->get($lineTarget)['key'], 'ratio' => 1.0, 'supply_mode' => $lineRule['supply_mode'] ?? null,
                    'kitting' => (bool) ($lineRule['participates_in_kitting'] ?? true)]]
                : ($bomTarget ? [['key' => $bomTarget['key'], 'ratio' => 1.0, 'supply_mode' => $bomRule['supply_mode'] ?? null,
                    'kitting' => (bool) ($bomRule['participates_in_kitting'] ?? true)]]
                : ($componentRules->isNotEmpty()
                ? $componentRules->map(fn ($rule) => ['key' => $byRouting->get($rule['target_routing_operation_id'])['key'] ?? $rule['host_key'],
                    'ratio' => (float) $rule['required_qty_ratio'], 'supply_mode' => $rule['supply_mode'] ?? null,
                    'kitting' => (bool) ($rule['participates_in_kitting'] ?? true)])->values()->all()
                : [['key' => $firstKey, 'ratio' => 1.0, 'supply_mode' => null, 'kitting' => true]]));
            $item = $items->get($componentId);
            foreach ($targets as $target) {
                $rows[] = [
                    'operation_key' => $target['key'], 'bom_item_id' => $line['id'] ?? null,
                    'component_item_id' => $componentId,
                    'component_item_code' => $line['component_item_code'] ?? $item?->item_code,
                    'component_item_name' => $line['component_item_name'] ?? $item?->item_name,
                    'unit_name' => $line['component_snapshot']['unit_name'] ?? $item?->unit?->unit_name,
                    'unit_qty' => $unitQty, 'loss_rate' => $loss, 'fixed_qty' => $fixed, 'qty_ratio' => $target['ratio'],
                    'required_qty' => round($total * $target['ratio'], 4), 'issued_qty' => 0,
                    'supply_mode' => $target['supply_mode'],
                    'participates_in_kitting' => $target['kitting'] && ! in_array($target['supply_mode'], MaterialDeliveryService::NOT_DELIVERED, true),
                    'cutting_mode' => $item ? $item->cuttingMode() : null,
                    'position_path' => $line['position_path'] ?? $line['position_uid'] ?? null,
                    'remark' => ($line['phantom_item_name'] ?? null) ? trim('来自虚拟件 '.$line['phantom_item_name'].' '.($line['remark'] ?? '')) : ($line['remark'] ?? null),
                ];
            }
        }
        return $rows;
    }
}
