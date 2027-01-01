<?php

namespace App\Services\Erp;

use App\Exceptions\Erp\WorkOrderDomainException;
use App\Models\Erp\Bom;
use App\Models\Erp\BomPositionPerformance;
use App\Models\Erp\ProductionRoutingOperation;

/**
 * 半成品工序提成（整机整套）：位置由根 BOM 行的 position_uid 向下按 '/' 拼接，
 * 节点由子 BOM 路线的车间工序按 (operation_id, 第几次出现) 标识。
 * inherit 走根产出的分类/默认模板兜底；override/zero 由本 BOM 明确。
 */
final class BomPositionPerformanceService
{
    private const MADE_TYPES = ['semi_finished', 'finished_product'];
    public function __construct(
        private readonly BomExplosionEngine $explosion,
        private readonly ProductionPerformanceRateResolver $resolver,
    ) {}

    /** 半成品位置树：每个自制件位置给出其子 BOM 及路线车间节点（带本 BOM 的整套提成解析）。 */
    public function tree(Bom $bom, bool $canView): array
    {
        $fallback = $canView ? $this->resolver->forItem($bom->output_item_id ? (int) $bom->output_item_id : null, $bom->product_id ? (int) $bom->product_id : null) : [];
        $saved = BomPositionPerformance::query()->where('bom_id', $bom->id)->get()
            ->keyBy(fn ($r) => $r->position_path.'|'.$r->operation_id.'|'.$r->occurrence);
        return ['positions' => $this->positions($bom, $saved, $fallback, $canView)];
    }

    /** 保存整套提成：保留当前树内编辑，略过本次组成修改移除的旧节点；其余无效位置拒绝，树外已存行删除。 */
    public function save(Bom $bom, array $rows, bool $canEditRate, object $actor, array $previousPositions = []): void
    {
        if (! $canEditRate) return;
        $valid = [];
        $previousValid = [];
        $collect = function (array $positions, array &$keys) use (&$collect) {
            foreach ($positions as $p) {
                foreach ($p['nodes'] ?? [] as $n) $keys[$p['position_path'].'|'.$n['operation_id'].'|'.$n['occurrence']] = true;
                $collect($p['children'] ?? [], $keys);
            }
        };
        $collect($this->tree($bom, false)['positions'], $valid);
        $collect($previousPositions, $previousValid);
        $incoming = [];
        $existing = BomPositionPerformance::query()->where('bom_id', $bom->id)->get()
            ->keyBy(fn ($r) => $r->position_path.'|'.$r->operation_id.'|'.$r->occurrence);
        $projection = app(ProductionFinancialProjectionService::class);
        $canEditPiecePrice = $projection->canViewPiecePrices($actor);
        foreach (array_values($rows) as $i => $row) {
            $n = $i + 1;
            $path = (string) ($row['position_path'] ?? '');
            $opId = (int) ($row['operation_id'] ?? 0);
            $occ = (int) ($row['occurrence'] ?? 0);
            $key = $path.'|'.$opId.'|'.$occ;
            if (! isset($valid[$key])) {
                // 页面尚持有保存前的位置树；只允许忽略本次组成变更移除的旧合法节点。
                if (isset($previousValid[$key])) continue;
                throw new WorkOrderDomainException('pos_perf_invalid', "第 {$n} 行整套提成位置或工序不在当前树中，请刷新后重试。", 422);
            }
            $mode = (string) ($row['performance_mode'] ?? '');
            if (! in_array($mode, BomPositionPerformance::MODES, true)) throw new WorkOrderDomainException('pos_perf_invalid', "第 {$n} 行提成方式不正确。", 422);
            if (! $canEditPiecePrice) $row = $projection->preservePiecePrice($row, $existing->get($key)?->toArray());
            $incoming[$key] = ['performance_mode' => $mode]
                + $this->resolver::normalizePricing($row, "position_performance.$i", "第 {$n} 行");
        }
        $actorId = (int) ($actor->legacy_id ?? 0) ?: null;
        foreach ($existing as $row) {
            $key = $row->position_path.'|'.$row->operation_id.'|'.$row->occurrence;
            if (! isset($valid[$key])) $row->delete();
        }
        foreach ($incoming as $key => $val) {
            [$path, $opId, $occ] = explode('|', $key);
            $old = $existing->get($key);
            BomPositionPerformance::query()->updateOrCreate(
                ['bom_id' => $bom->id, 'position_path' => $path, 'operation_id' => (int) $opId, 'occurrence' => (int) $occ],
                $val + ['updated_by_legacy_id' => $actorId] + ($old ? [] : ['created_by_legacy_id' => $actorId]));
        }
    }

    /**
     * 冻结到工单的整套提成计划：根节点以本单裁剪、定制后的实际路线为准，位置按整套 BOM 解析。
     * 内部结算用途，不看操作者提成查看权限。
     */
    public function freezePlan(?Bom $bom, ?array $operations = null): array
    {
        $positions = [];
        $flatten = function (array $list) use (&$flatten, &$positions) {
            foreach ($list as $p) {
                $nodes = [];
                foreach ($p['nodes'] ?? [] as $n) {
                    $nodes[] = ['operation_id' => $n['operation_id'], 'occurrence' => $n['occurrence'],
                        'operation_name' => $n['operation_name']] + $n['resolved'];
                }
                $positions[$p['position_path']] = ['item_id' => $p['item_id'], 'item_name' => $p['item_name'], 'nodes' => $nodes];
                $flatten($p['children'] ?? []);
            }
        };
        if ($bom) {
            $fallback = $this->resolver->forItem($bom->output_item_id ? (int) $bom->output_item_id : null, $bom->product_id ? (int) $bom->product_id : null);
            $saved = BomPositionPerformance::query()->where('bom_id', $bom->id)->get()
                ->keyBy(fn ($r) => $r->position_path.'|'.$r->operation_id.'|'.$r->occurrence);
            $flatten($this->positions($bom, $saved, $fallback, true));
        }
        // 独立定制工单可能没有主档 BOM，仍须按实际采用的路线冻结本级工序。
        $ownNodes = [];
        $occurrences = [];
        foreach ($operations ?? ($bom ? $this->bomOperations($bom) : []) as $row) {
            $context = $row['execution_context'] ?? 'production';
            $key = $context.':'.$row['operation_id'];
            $occ = $occurrences[$key] = ($occurrences[$key] ?? 0) + 1;
            $ownNodes[] = ['operation_id' => (int) $row['operation_id'], 'occurrence' => $occ,
                'routing_operation_id' => (int) $row['routing_operation_id'], 'execution_context' => $context,
                'operation_name' => $row['operation_name'] ?? null, 'pricing_mode' => $row['pricing_mode'] ?? 'sales_ratio',
                'fixed_unit_price' => $row['fixed_unit_price'] ?? null, 'template' => $row['performance_template'] ?? null,
                'rate' => $row['performance_rate'] ?? null, 'source' => $row['performance_source'] ?? 'missing'];
        }
        return ['bom_id' => $bom?->id, 'bom_no' => $bom?->bom_no, 'frozen_at' => now()->toDateTimeString(),
            'own_nodes' => $ownNodes, 'positions' => $positions];
    }

    /** 半成品单独销售：冻结其默认 BOM 自己的节点提成（步骤 1）+ 其下位置的整套提成（步骤 3）。 */
    public function freezeAloneSale(Bom $bom): array
    {
        return ['source' => 'alone_sale'] + $this->freezePlan($bom);
    }

    private function bomOperations(Bom $bom): array
    {
        if (! $bom->routing_id) return [];
        $standards = app(BomOperationStandardService::class)
            ->resolveForPlan((int) $bom->id, (int) $bom->routing_id, (int) $bom->output_item_id, $bom->product_id ? (int) $bom->product_id : null);
        return ProductionRoutingOperation::query()->with('operation')->where('routing_id', $bom->routing_id)->orderBy('sequence')->get()
            ->map(fn ($node) => ['operation_id' => (int) $node->operation_id, 'routing_operation_id' => (int) $node->id,
                'execution_context' => $node->execution_context ?: 'production', 'operation_name' => $node->operation?->operation_name]
                + ($standards[(int) $node->id] ?? []))->all();
    }

    /** 复制版本：根段 position_uid 按新旧行映射改写，更深层段属于子 BOM 原样保留。 */
    public function copy(Bom $from, Bom $to, array $uidMap): void
    {
        foreach (BomPositionPerformance::query()->where('bom_id', $from->id)->get() as $row) {
            $segments = explode('/', $row->position_path);
            if (empty($uidMap[$segments[0]])) continue;
            $segments[0] = $uidMap[$segments[0]];
            BomPositionPerformance::create([
                'bom_id' => $to->id, 'position_path' => implode('/', $segments),
                'operation_id' => $row->operation_id, 'occurrence' => $row->occurrence,
                'performance_mode' => $row->performance_mode, 'performance_rate' => $row->performance_rate,
                'pricing_mode' => $row->pricing_mode, 'fixed_unit_price' => $row->fixed_unit_price,
            ]);
        }
    }

    private function positions(Bom $bom, $saved, array $fallback, bool $canView, string $prefix = '', float $parentQty = 1.0, array $bomPath = [], int $depth = 0): array
    {
        $bomPath = $this->explosion->enterPath((int) $bom->output_item_id, $bom->bom_name ?: $bom->bom_no, $bomPath);
        $out = [];
        // 此树维护标准用料位置的提成。默认选配临时移除或替换的行仍须可编辑，避免保存时误删其提成。
        $resolved = app(LengthCutRequirementService::class)->resolveBomLines($bom, null)->keyBy('id');
        foreach ($bom->items as $line) {
            $component = $line->componentItem;
            if (! $component || ! in_array($component->item_type, self::MADE_TYPES, true) || ! $line->position_uid) continue;
            $path = $prefix === '' ? $line->position_uid : $prefix.'/'.$line->position_uid;
            $resolvedLine = $resolved->get((int) $line->id);
            $qtyPerRoot = BomExplosionEngine::requiredQuantity($resolvedLine, $parentQty);
            if (! $this->explosion->shouldExpand($component, $resolvedLine)) continue;
            $match = $this->explosion->resolveChild($resolvedLine, $component);
            $childBom = $match['bom'];
            $reason = $childBom ? null : ($match['block_reason'] ?: '未找到子 BOM');
            $nodes = [];
            if ($childBom && ! $childBom->routing_id) $reason = '子 BOM 未选路线';
            if ($childBom && $childBom->routing_id) {
                $occurrences = [];
                $routingNodes = ProductionRoutingOperation::query()->with(['operation', 'stage:id,name,code'])
                    ->where('routing_id', $childBom->routing_id)
                    ->where(fn ($q) => $q->whereNull('execution_context')->orWhere('execution_context', '!=', 'shipment'))
                    ->orderBy('sequence')->get();
                foreach ($routingNodes as $node) {
                    $occ = ($occurrences[(int) $node->operation_id] ?? 0) + 1;
                    $occurrences[(int) $node->operation_id] = $occ;
                    $n = [
                        ...OperationStageDisplay::describe($node),
                        'operation_id' => (int) $node->operation_id,
                        'occurrence' => $occ,
                        'operation_name' => $node->operation?->operation_name,
                        'sequence' => (int) $node->sequence,
                    ];
                    if ($canView) {
                        $row = $saved->get($path.'|'.$node->operation_id.'|'.$occ);
                        $mode = $row?->performance_mode ?: 'inherit';
                        $n += [
                            'mode' => $mode,
                            'rate' => $mode === 'override' ? $row?->performance_rate : null,
                            'pricing_mode' => $mode === 'override' ? ($row->pricing_mode ?? 'sales_ratio') : null,
                            'fixed_unit_price' => $mode === 'override' ? $row->fixed_unit_price : null,
                            'resolved' => $this->resolver->resolvePerformanceRate($mode, $row?->performance_rate,
                                $fallback[(int) $node->operation_id] ?? null, $row?->pricing_mode, $row?->fixed_unit_price),
                        ];
                    }
                    $nodes[] = $n;
                }
            }
            $out[] = [
                'position_path' => $path,
                'bom_item_id' => (int) $line->id,
                'item_id' => (int) $line->component_item_id,
                'item_name' => $line->component_item_name,
                'qty_per_root' => round($qtyPerRoot, 6),
                'child_bom' => $childBom ? ['id' => (int) $childBom->id, 'bom_no' => $childBom->bom_no, 'version' => $childBom->version] : null,
                'reason' => $reason,
                'nodes' => $nodes,
                'children' => $childBom ? $this->positions($childBom, $saved, $fallback, $canView, $path, $qtyPerRoot, $bomPath, $depth + 1) : [],
            ];
        }
        return $out;
    }
}
