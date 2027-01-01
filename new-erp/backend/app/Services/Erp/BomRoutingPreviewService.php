<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Models\Erp\{Bom, BomOperationStandard, Item, ProductionOperation};
use App\Services\Erp\Manufacturing\WorkOrderPlanBuilder;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/** 草稿可以选未生效路线。只替换主档读取和展示投影，分料、裁剪、比例解析与工单共用。 */
final class BomRoutingPreviewService
{
    private const SOURCES = [
        'custom_bom' => '手工指定', 'bom_line' => '手工指定', 'rule_override' => '规则指定',
        'routing_item_rule' => '单料规则', 'routing_category_rule' => '分类规则',
        'routing_default_operation' => '默认兜底', 'routing_first_operation' => '首道工序',
    ];

    public function __construct(
        private readonly ProductionMasterDataService $master,
        private readonly WorkOrderPlanBuilder $plans,
        private readonly BomOperationStandardService $standards,
        private readonly ProductionPerformanceRateResolver $rates,
    ) {}

    public function preview(?Bom $bom, array $result, array $data, bool $canViewRate, bool $canEditRate, bool $canEditPiecePrice = true): array
    {
        $plan = $result['routing_plan'];
        $result += ['routing' => null, 'final_operations' => [], 'operation_diffs' => $plan['operation_diffs'], 'block_reasons' => []];
        $lines = $result['lines']->values();
        if (! $plan['routing_id']) {
            $ids = $lines->pluck('operation_id')->filter()->unique();
            $names = $ids->isEmpty() ? collect() : ProductionOperation::whereKey($ids)->pluck('operation_name', 'id');
            $result['lines'] = $lines->map(function ($line) use ($names) {
                $source = empty($line['operation_id']) ? null : ($line['assignment_source'] ?? 'bom_line');
                return $this->assignedLine($line, null, $names->get($line['operation_id'] ?? null), $source);
            })->all();
            return $result;
        }

        $itemId = (int) ($data['output_item_id'] ?? $bom?->output_item_id);
        $productId = (int) (array_key_exists('product_id', $data) ? $data['product_id'] : $bom?->product_id) ?: null;
        $routing = $this->standards->assertRouting($plan['routing_id'], $itemId);
        $snapshot = $this->master->snapshot($routing, $itemId);
        $result['routing'] = ['id' => (int) $routing->id] + Arr::only($snapshot, ['routing_id', 'routing_no', 'routing_name', 'version']);
        $active = $this->plans->applyRoutingPlan($snapshot, $plan, $result['block_reasons']);
        $byKey = collect($active['operations'])->keyBy('key');
        $saved = $bom && (int) $bom->routing_id === (int) $routing->id
            ? BomOperationStandard::where('bom_id', $bom->id)->get()->keyBy('routing_operation_id')->toArray() : [];
        $nodes = array_column($snapshot['operations'], null, 'routing_operation_id');
        $seen = [];
        foreach ($data['operation_standards'] ?? [] as $index => $row) {
            $id = (int) $row['routing_operation_id'];
            if (! isset($nodes[$id]) || isset($seen[$id])) {
                throw ValidationException::withMessages(["operation_standards.$index" => '工序重复或不属于所选工艺路线，请重新核对。']);
            }
            $seen[$id] = true;
            if ($canEditRate && ! $canEditPiecePrice && isset($row['performance_mode'])) {
                $row = app(ProductionFinancialProjectionService::class)->preservePiecePrice($row, $saved[$id] ?? null);
            }
            // 与草稿保存一致，基准时长允许清空。查看者提交的提成字段不能替换真实基准。
            $values = $this->standards->normalizeOverride($row, "operation_standards.$index", (string) $nodes[$id]['operation_name'], $canEditRate);
            $saved[$id] = $values + ['setup_minutes' => null, 'unit_minutes' => null] + ($saved[$id] ?? []);
        }
        $fallback = $canViewRate ? $this->rates->forItem($itemId, $productId) : [];
        $overrides = $this->standards->mergeOverrides($plan['operation_standards']);
        $changes = collect($plan['operation_diffs'])->groupBy('routing_operation_id');
        $activeIds = $byKey->keyBy('routing_operation_id');
        foreach ($nodes as $id => $op) {
            $base = $saved[$id] ?? [];
            $values = array_replace($base, $overrides[$id] ?? []);
            $template = $fallback[$op['operation_id']] ?? null;
            $before = $this->standards->resolveNode($base, $template);
            $after = $this->standards->resolveNode($values, $template);
            $status = $activeIds->has($id)
                ? (in_array($id, $plan['included_operation_ids'], true) ? 'rule_included' : 'active')
                : (in_array($id, $plan['excluded_operation_ids'], true) ? 'rule_excluded' : 'default_skipped');
            $entry = Arr::only($op, ['routing_operation_id', 'operation_id', 'operation_name', 'sequence', 'output_mode']) + [
                ...OperationStageDisplay::describe($op),
                'status' => $status, 'default_enabled' => $op['parameters']['default_enabled'] ?? true,
                'is_default_material_operation' => $op['parameters']['is_default_material_operation'] ?? false,
                'base_setup_minutes' => $before['setup_minutes'], 'base_unit_minutes' => $before['unit_minutes'],
                'setup_minutes' => $after['setup_minutes'], 'unit_minutes' => $after['unit_minutes'],
                'standard_changed' => $before['setup_minutes'] !== $after['setup_minutes'] || $before['unit_minutes'] !== $after['unit_minutes']
                    || ($canViewRate && ($before['performance_rate'] !== $after['performance_rate']
                        || $before['pricing_mode'] !== $after['pricing_mode'] || $before['fixed_unit_price'] !== $after['fixed_unit_price'])),
                'rule_names' => $changes->get($id, collect())->pluck('rule_name')->unique()->values()->all(),
            ];
            if ($canViewRate) {
                $entry += [
                    'base_performance_rate' => $before['performance_rate'], 'performance_mode' => $values['performance_mode'] ?? 'inherit',
                    'base_performance_source' => $before['performance_source'] ?? 'missing',
                    'base_pricing_mode' => $before['pricing_mode'], 'base_fixed_unit_price' => $before['fixed_unit_price'],
                    'pricing_mode' => $after['pricing_mode'], 'fixed_unit_price' => $after['fixed_unit_price'],
                    'performance_rate' => $after['performance_rate'],
                    'resolved_performance' => ['rate' => $after['performance_rate'], 'source' => $after['performance_source'],
                        'pricing_mode' => $after['pricing_mode'], 'fixed_unit_price' => $after['fixed_unit_price'], 'template' => $after['performance_template']],
                ];
            }
            $result['final_operations'][] = $entry;
        }

        // 虚拟件实际由父工单直接领其下层物料。沿用工单展开路径，避免把虚拟件本身分到车间。
        if ($lines->isEmpty()) {
            $result['block_reasons'][] = '当前选配下没有剩余用料，请检查 BOM 条件规则。';
        } elseif (Item::whereKey($lines->pluck('component_item_id'))->where('manufacturing_strategy', 'phantom')->exists()) {
            $expanded = $this->plans->freezeBom(['items' => $lines->all()], $itemId);
            $result['block_reasons'] = array_merge($result['block_reasons'], $expanded['phantom_expansion_block_reasons'] ?? []);
            // 子版本的内部快照含独立的计酬依据，不属于本级试算响应。
            $lines = collect($expanded['items'])->map(fn ($line) => Arr::except($line, 'child_bom_snapshot'));
        }
        $result['lines'] = [];
        foreach ($this->plans->materials($lines->all(), $active, 1, $result['block_reasons']) as $material) {
            $line = $lines[$material['source_line_index']];
            $op = $byKey->get($material['operation_key']);
            $line = $this->assignedLine($line, $op['routing_operation_id'] ?? null, $op['operation_name'] ?? null, $material['operation_assignment_source']);
            $line['unit_name'] ??= $material['unit_name'];
            // 分工序拆行后显示各自份额，保留原位置供物料变化比对。
            $ratio = $material['qty_ratio'];
            if ($ratio !== 1.0) {
                $line['qty'] = round($material['unit_qty'] * $ratio, 6);
                $line['fixed_qty'] = round($material['fixed_qty'] * $ratio, 4);
            }
            $result['lines'][] = $line + Arr::only($material, ['qty_ratio', 'supply_mode', 'participates_in_kitting']);
        }
        $result['block_reasons'] = array_values(array_unique($result['block_reasons']));
        return $result;
    }

    private function assignedLine(array $line, ?int $id, ?string $name, ?string $source): array
    {
        return [
            'assigned_routing_operation_id' => $id, 'assigned_operation_name' => $name,
            'assignment_source' => $source, 'assignment_source_label' => self::SOURCES[$source] ?? null,
        ] + $line;
    }
}
