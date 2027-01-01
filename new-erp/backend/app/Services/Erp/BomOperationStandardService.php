<?php

namespace App\Services\Erp;

use App\Models\Erp\Bom;
use App\Models\Erp\BomOperationStandard;
use App\Models\Erp\ProductionRouting;
use App\Models\Erp\ProductionRoutingOperation;
use Illuminate\Validation\ValidationException;

/**
 * BOM 选用路线后，按每道路线节点维护工时与提成（第 1 步：只覆盖本产品自身工序和发货工序）。
 * 多款产品可共用同一条路线，各自在 BOM 里维护；工单下达时由 resolveForPlan 解析并冻结。
 *
 * 规则：
 * - 工时 NULL=未设、0=明确为 0，二者分开存，未设不阻止生产。
 * - 提成 inherit 沿用模板兜底（商品分类 → 默认模板）、override 指定比例或单价、zero 明确不计且停止兜底。
 * - 没有提成编辑权限时，服务端忽略提交里的 mode/rate 并保留原值，不把缺字段当作清空。
 */
final class BomOperationStandardService
{
    public function __construct(private readonly ProductionPerformanceRateResolver $resolver) {}

    /** 校验 BOM 选用的路线：必须有效（draft/active）且适用于产出物料。 */
    public function assertRouting(?int $routingId, int $outputItemId): ?ProductionRouting
    {
        if (! $routingId) return null;
        $routing = ProductionRouting::query()->whereIn('status', ['draft', 'active'])->applicableToItem($outputItemId)->find($routingId);
        if (! $routing) throw ValidationException::withMessages(['routing_id' => '所选工艺路线已停用或不适用于这个产出物料，请重新选择。']);
        return $routing;
    }

    /** BOM 详情中的“工艺路线与工时提成”：canView=false 时不返回任何提成字段。 */
    public function describe(Bom $bom, bool $canView): array
    {
        $routing = $bom->routing_id ? ProductionRouting::query()->find($bom->routing_id) : null;
        if (! $routing) return ['routing' => null, 'nodes' => [], 'summary' => null, 'newer_routing' => null];
        $nodes = $this->nodes($routing);
        $saved = BomOperationStandard::query()->where('bom_id', $bom->id)->get()->keyBy('routing_operation_id');
        $fallback = $canView ? $this->resolver->forItem((int) $bom->output_item_id, $bom->product_id ? (int) $bom->product_id : null) : [];
        $rows = [];
        foreach ($nodes as $node) {
            $row = $saved->get($node->id);
            $production = ($node->execution_context ?: 'production') === 'production';
            $item = [
                'routing_operation_id' => (int) $node->id, 'operation_id' => (int) $node->operation_id,
                'operation_name' => $node->operation?->operation_name, 'sequence' => (int) $node->sequence,
                ...OperationStageDisplay::describe($node), 'shipment_operation_type' => $node->shipment_operation_type,
                'output_mode' => $node->output_mode ?: 'flow_only',
                'default_enabled' => ! $production || ($node->parameters['default_enabled'] ?? true) !== false,
                'is_default_material_operation' => $production && ! empty($node->parameters['is_default_material_operation']),
                'setup_minutes' => $row && $row->setup_minutes !== null ? (float) $row->setup_minutes : null,
                'unit_minutes' => $row && $row->unit_minutes !== null ? (float) $row->unit_minutes : null,
            ];
            if ($canView) {
                $mode = $row?->performance_mode ?: 'inherit';
                $item += ['performance_mode' => $mode, 'performance_rate' => $mode === 'override' && $row->performance_rate !== null ? (float) $row->performance_rate : null,
                    'pricing_mode' => $mode === 'override' ? ($row->pricing_mode ?? 'sales_ratio') : null,
                    'fixed_unit_price' => $mode === 'override' ? $row->fixed_unit_price : null,
                    'resolved' => $this->resolver->resolvePerformanceRate($mode, $row?->performance_rate,
                        $fallback[(int) $node->operation_id] ?? null, $row?->pricing_mode, $row?->fixed_unit_price)];
            }
            $rows[] = $item;
        }
        $newer = ProductionRouting::query()->where('routing_no', $routing->routing_no)->where('status', 'active')->where('version', '>', $routing->version)->orderByDesc('version')->first(['id', 'version']);
        return [
            'routing' => ['id' => (int) $routing->id, 'routing_no' => $routing->routing_no, 'routing_name' => $routing->routing_name,
                'version' => (int) $routing->version, 'status' => $routing->status],
            'nodes' => $rows,
            'summary' => $this->summary($rows, $canView),
            'newer_routing' => $newer ? ['id' => (int) $newer->id, 'version' => (int) $newer->version] : null,
            'default_template' => $canView ? $this->resolver->defaultTemplate() : null,
        ];
    }

    /**
     * 保存 BOM 的路线节点设置（与 BOM 主表同一事务、同一行锁内调用）。
     * @param array<int, array> $rows 前端节点行；未出现的节点删除设置
     */
    public function save(Bom $bom, array $rows, bool $canEditRate, object $actor): void
    {
        if (! $bom->routing_id) {
            BomOperationStandard::query()->where('bom_id', $bom->id)->delete();
            return;
        }
        $nodeIds = ProductionRoutingOperation::query()->where('routing_id', $bom->routing_id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        // 换路线后旧节点设置不再适用，删除而不是猜测迁移到新节点。
        BomOperationStandard::query()->where('bom_id', $bom->id)->whereNotIn('routing_operation_id', $nodeIds ?: [0])->delete();
        $existing = BomOperationStandard::query()->where('bom_id', $bom->id)->get()->keyBy('routing_operation_id');
        $projection = app(ProductionFinancialProjectionService::class);
        $canEditPiecePrice = $canEditRate && $projection->canViewPiecePrices($actor);
        $seen = [];
        foreach (array_values($rows) as $index => $row) {
            $nodeId = (int) ($row['routing_operation_id'] ?? 0);
            $label = '第 '.($index + 1).' 道工序';
            if (! in_array($nodeId, $nodeIds, true) || isset($seen[$nodeId])) throw ValidationException::withMessages(["operation_standards.$index" => $label.'不属于所选工艺路线，请刷新后重试。']);
            $seen[$nodeId] = true;
            $old = $existing->get($nodeId);
            if ($canEditRate && ! $canEditPiecePrice && isset($row['performance_mode'])) {
                $row = $projection->preservePiecePrice($row, $old?->toArray());
            }
            $values = $this->normalizeOverride($row, "operation_standards.$index", $label, $canEditRate);
            BomOperationStandard::query()->updateOrCreate(['bom_id' => $bom->id, 'routing_operation_id' => $nodeId], [
                'setup_minutes' => $values['setup_minutes'] ?? null, 'unit_minutes' => $values['unit_minutes'] ?? null,
                'performance_mode' => $values['performance_mode'] ?? $old?->performance_mode ?? 'inherit',
                'performance_rate' => isset($values['performance_mode']) ? $values['performance_rate'] : $old?->performance_rate,
                'pricing_mode' => isset($values['performance_mode']) ? $values['pricing_mode'] : $old?->pricing_mode,
                'fixed_unit_price' => isset($values['performance_mode']) ? $values['fixed_unit_price'] : $old?->fixed_unit_price,
                'updated_by_legacy_id' => (int) ($actor->legacy_id ?? 0) ?: null,
            ] + ($old ? [] : ['created_by_legacy_id' => (int) ($actor->legacy_id ?? 0) ?: null]));
        }
    }

    /** 复制 BOM 时连同路线节点设置一起复制。 */
    public function copy(Bom $from, Bom $to): void
    {
        if (! $from->routing_id || (int) $from->routing_id !== (int) $to->routing_id) return;
        foreach (BomOperationStandard::query()->where('bom_id', $from->id)->get() as $row) {
            BomOperationStandard::query()->create(['bom_id' => $to->id, 'routing_operation_id' => $row->routing_operation_id,
                'setup_minutes' => $row->setup_minutes, 'unit_minutes' => $row->unit_minutes,
                'performance_mode' => $row->performance_mode, 'performance_rate' => $row->performance_rate,
                'pricing_mode' => $row->pricing_mode, 'fixed_unit_price' => $row->fixed_unit_price,
                'created_by_legacy_id' => $row->created_by_legacy_id, 'updated_by_legacy_id' => $row->updated_by_legacy_id]);
        }
    }

    /**
     * 工单规划使用：按 routing_operation_id 返回工时与最终比例（含来源），供冻结到工单工序。
     * BOM 未选这条路线时，工时全部视为未设，比例只走模板兜底。
     * @return array<int, array{setup_minutes: ?float, unit_minutes: ?float, pricing_mode: string, performance_rate: ?string, fixed_unit_price: ?string, performance_source: string}>
     */
    public function resolveForPlan(?int $bomId, int $routingId, ?int $itemId, ?int $productId, ?array $overrides = null): array
    {
        $bom = $bomId ? Bom::query()->find($bomId, ['id', 'routing_id']) : null;
        $saved = $bom && (int) $bom->routing_id === $routingId ? BomOperationStandard::query()->where('bom_id', $bom->id)->get()->keyBy('routing_operation_id') : collect();
        $fallback = $this->resolver->forItem($itemId, $productId);
        $result = [];
        foreach (ProductionRoutingOperation::query()->where('routing_id', $routingId)->get(['id', 'operation_id']) as $node) {
            $values = array_replace($saved->get($node->id)?->toArray() ?? [], $overrides[$node->id] ?? []);
            $result[(int) $node->id] = $this->resolveNode($values, $fallback[$node->operation_id] ?? null);
        }
        return $result;
    }

    private function nodes(ProductionRouting $routing)
    {
        return ProductionRoutingOperation::query()->with(['operation', 'stage:id,name,code'])->where('routing_id', $routing->id)->orderBy('sequence')->get();
    }

    private function summary(array $rows, bool $canView): array
    {
        $unset = collect($rows)->filter(fn ($r) => $r['setup_minutes'] === null || $r['unit_minutes'] === null)->count();
        $summary = [
            'node_count' => count($rows),
            'standards_status' => $unset === 0 ? 'complete' : ($unset === count($rows) ? 'unset' : 'partial'),
            'unset_count' => $unset,
            'unit_minutes_total' => round(collect($rows)->sum(fn ($r) => (float) ($r['unit_minutes'] ?? 0)), 4),
            'setup_minutes_total' => round(collect($rows)->sum(fn ($r) => (float) ($r['setup_minutes'] ?? 0)), 4),
        ];
        if ($canView) {
            $resolved = collect($rows)->pluck('resolved');
            $summary += ['performance_configured' => $resolved->where('source', '!=', 'missing')->count(),
                'performance_missing' => $resolved->where('source', 'missing')->count(),
                'performance_total_rate' => (float) $resolved->reduce(fn ($sum, $r) => bcadd($sum, $r['rate'] ?? '0', 6), '0'),
                'fixed_count' => $resolved->where('pricing_mode', 'fixed_piece_rate')->count(),
                'total_fixed_unit_price' => $resolved->reduce(fn ($sum, $r) => bcadd($sum, $r['fixed_unit_price'] ?? '0', 4), '0')];
        }
        return $summary;
    }

    public function resolveNode(array $values, ?array $fallback): array
    {
        $resolved = $this->resolver->resolvePerformanceRate($values['performance_mode'] ?? 'inherit', $values['performance_rate'] ?? null,
            $fallback, $values['pricing_mode'] ?? null, $values['fixed_unit_price'] ?? null);
        return [
            'setup_minutes' => isset($values['setup_minutes']) ? (float) $values['setup_minutes'] : null,
            'unit_minutes' => isset($values['unit_minutes']) ? (float) $values['unit_minutes'] : null,
            'performance_rate' => $resolved['rate'], 'performance_source' => $resolved['source'],
            'pricing_mode' => $resolved['pricing_mode'], 'fixed_unit_price' => $resolved['fixed_unit_price'],
            'performance_template' => $resolved['template'] ?? null,
        ];
    }

    /** 规则 inherit 回到 BOM 节点基准。技术定制按字段最后覆盖，不能因只改一个工时就丢掉规则比例。 */
    public function mergeOverrides(array $rules, array $custom = []): array
    {
        foreach ($rules as $id => $row) {
            if (($row['performance_mode'] ?? null) === 'inherit') {
                unset($rules[$id]['performance_mode'], $rules[$id]['performance_rate'], $rules[$id]['pricing_mode'], $rules[$id]['fixed_unit_price']);
            }
        }
        // 历史动作只有比例。把它按完整计酬组覆盖，避免把基准中的固定单价带入旧动作。
        foreach ([$rules, $custom] as $layer) {
            foreach ($layer as $id => $row) {
                if (isset($row['performance_mode'])) {
                    $row += ['pricing_mode' => 'sales_ratio', 'performance_rate' => null, 'fixed_unit_price' => null];
                }
                $rules[$id] = array_replace($rules[$id] ?? [], $row);
            }
        }
        return $rules;
    }

    /** 空工时在条件动作中表示不改，不能用空值过滤把明确的 0 分钟一并丢掉。 */
    public function normalizeOverride(array $row, string $path, string $label, bool $canEditRate = true): array
    {
        $values = [];
        foreach (['setup_minutes' => '准备工时', 'unit_minutes' => '单件工时'] as $key => $name) {
            $value = $row[$key] ?? null;
            if ($value === null || $value === '') continue;
            if (! $this->validDecimal($value, 4) || (float) $value < 0 || (float) $value > 999999) {
                throw ValidationException::withMessages(["$path.$key" => $label.$name.'须在 0 至 999999 分钟之间，最多 4 位小数。']);
            }
            $values[$key] = number_format((float) $value, 4, '.', '');
        }
        if (! $canEditRate || ! isset($row['performance_mode'])) return $values;
        $mode = $row['performance_mode'];
        if (! in_array($mode, BomOperationStandard::MODES, true)) {
            throw ValidationException::withMessages(["$path.performance_mode" => $label.'提成方式不正确。']);
        }
        return $values + ['performance_mode' => $mode] + $this->resolver::normalizePricing($row, $path, $label);
    }

    private function validDecimal(mixed $value, int $scale): bool
    {
        // JSON 数字可能被 PHP 转成科学计数法，字符串则在转浮点前核实精度。
        if (is_string($value)) return is_numeric($value) && preg_match('/^\d*(?:\.\d{0,'.$scale.'}0*)?$/D', $value) === 1;
        return is_int($value) || (is_float($value) && is_finite($value) && round($value, $scale) === $value);
    }
}
