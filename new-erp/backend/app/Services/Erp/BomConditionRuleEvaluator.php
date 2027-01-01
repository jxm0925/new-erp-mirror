<?php

namespace App\Services\Erp;

use App\Models\Erp\Bom;
use App\Models\Erp\Item;
use App\Models\Erp\ProductionRoutingOperation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** 草稿试算和正式展开使用相同的选配、命中顺序及用料变换，不修改 BOM 主档或原行。 */
final class BomConditionRuleEvaluator
{
    public const OPERATION_ACTIONS = ['include_operation', 'exclude_operation', 'set_operation_standard'];
    public const ROUTING_REQUIRED = '配置工序或工时条件动作前，请先在「工艺路线与工时提成」中选定工艺路线';

    public const PUMP_VALUES = [
        ['需要控制水泵', '需要', '是', '1', 'true'],
        ['不需要控制水泵', '不需要', '否', '0', 'false'],
    ];

    public function __construct(
        private readonly UnitConversionDomainService $units,
        private readonly ItemManagementScopeService $scope,
        private readonly CuttingQuantityCalculator $cutting,
    ) {}

    public function evaluate(Bom $bom, Collection $baseLines, ?array $configuration = null): array
    {
        // 只设选配、不改用料的标准 BOM 也必须冻结实际选值。
        $definitions = ! $bom->relationLoaded('optionDefinitions') && $bom->option_definitions_exists === false
            ? [] : $bom->optionDefinitions->toArray();
        $rules = ! $bom->relationLoaded('conditionRules') && $bom->condition_rules_exists === false
            ? [] : $bom->conditionRules->toArray();
        // 无选配定义的旧版本不校验历史订单里的选项，仍返回一致的空工序计划。
        return $this->apply($baseLines, $definitions, $rules, $definitions || $rules ? ($configuration ?? []) : [],
            $bom->output_item_id, false, (int) $bom->routing_id ?: null);
    }

    public function previewDraft(array $baseLines, array $optionDefinitions, array $conditionRules, array $selectedOptions,
        ?int $outputItemId = null, ?int $routingId = null, ?Collection $routingNodes = null): array
    {
        return $this->apply(collect($baseLines), $optionDefinitions, $conditionRules,
            ['bom_options' => $selectedOptions], $outputItemId, true, $routingId, $routingNodes);
    }

    public function resolveOptions(array $definitions, array $configuration, bool $checkRequired = true): array
    {
        $selected = $configuration['bom_options'] ?? [];
        if (! is_array($selected) || array_diff(array_keys($selected), array_column($definitions, 'option_code'))) {
            throw ValidationException::withMessages(['bom_options' => '选配条件已变化，请重新选择。']);
        }
        $resolved = [];
        foreach ($definitions as $definition) {
            $code = $definition['option_code'];
            $values = $definition['option_values'];
            $value = $selected[$code] ?? null;
            if ($value !== null && ! is_scalar($value)) {
                throw ValidationException::withMessages(["bom_options.$code" => "{$definition['option_name']}只能选择一个值。"]);
            }
            if (blank($value) && in_array($code, ['electric', 'need_pump'], true)) {
                $value = $configuration[$code] ?? null;
            }
            if (blank($value)) $value = $definition['default_value'] ?? null;
            if (blank($value)) {
                // 旧订单没有 bom_options，标准 BOM 也要能无配置展开；明确提交选配或试算时才要求补齐。
                if ($checkRequired && ! empty($definition['is_required']) && isset($configuration['bom_options'])) {
                    throw ValidationException::withMessages(["bom_options.$code" => "请选择{$definition['option_name']}。"]);
                }
                continue;
            }
            $text = is_bool($value) ? (string) (int) $value : (is_scalar($value) ? trim((string) $value) : '');
            if ($code === 'need_pump' && ! in_array($text, $values, true)) {
                foreach (self::PUMP_VALUES as $aliases) {
                    if (in_array(strtolower($text), $aliases, true)) {
                        $text = array_values(array_intersect($aliases, $values))[0] ?? $text;
                        break;
                    }
                }
            }
            if (! in_array($text, $values, true)) {
                throw ValidationException::withMessages(["bom_options.$code" => "{$definition['option_name']}的选值无效，请重新选择。"]);
            }
            $resolved[$code] = $text;
        }
        return $resolved;
    }

    private function matches(array $conditions, array $options): bool
    {
        foreach ($conditions as $condition) {
            // 可选项未填写表示未知，不能据此命中“不等于”。
            $actual = $options[$condition['option_code']] ?? null;
            if ($actual === null) return false;
            $expected = $condition['value'];
            $matches = match ($condition['operator']) {
                'eq' => $actual === $expected,
                'neq' => $actual !== $expected,
                'in' => in_array($actual, $expected, true),
                default => false,
            };
            if (! $matches) return false;
        }
        return $conditions !== [];
    }

    private function matchingActions(array $rules, array $options): array
    {
        // 草稿新行模拟自增顺序，同优先级排在已保存规则后，保证试算和保存后执行顺序一致。
        $nextId = (int) max([0, ...array_column($rules, 'id')]);
        foreach ($rules as $index => $rule) {
            $rules[$index]['id'] = (int) ($rule['id'] ?? 0) ?: ++$nextId;
            $rules[$index]['priority'] = (int) ($rule['priority'] ?? 10);
        }
        usort($rules, fn ($a, $b) => [$a['priority'], $a['id']] <=> [$b['priority'], $b['id']]);
        $matched = [];
        $actions = [];
        foreach ($rules as $rule) {
            if (! ($rule['enabled'] ?? true) || ! $this->matches($rule['conditions_json'], $options)) continue;
            $source = ['id' => $rule['id'], 'rule_name' => $rule['rule_name'], 'priority' => $rule['priority']];
            $matched[] = $source;
            foreach ($rule['actions_json'] as $index => $action) {
                $action['type'] = $action['type'] ?? $action['action'] ?? $action['action_type'] ?? null;
                if (! in_array($action['type'], ['set_qty', 'remove_item', 'replace_item', 'add_item', ...self::OPERATION_ACTIONS], true)) {
                    throw ValidationException::withMessages(['condition_rules' => "规则「{$rule['rule_name']}」动作无效。"]);
                }
                $action['rule_source'] = [
                    'rule_id' => $source['id'], 'rule_name' => $source['rule_name'], 'action_index' => $index,
                    'action' => $action['type'], 'action_label' => match ($action['type']) {
                        'add_item' => '新增物料', 'replace_item' => '替换物料', 'remove_item' => '移除物料',
                        'set_qty' => (float) $action['qty'] > 0 ? '调整用量' : '移除物料',
                        'include_operation' => '启用工序', 'exclude_operation' => '跳过工序', 'set_operation_standard' => '调整工序标准',
                    },
                ];
                $actions[] = $action;
            }
        }
        return [$matched, $actions];
    }

    /** 规则保存时锁住节点，正式展开时也复核主档，避免路线草稿修改后把条件套到别的节点。 */
    public function operationNodes(?int $routingId, Collection $actions, bool $lock = false): Collection
    {
        if ($actions->isEmpty()) return collect();
        if (! $routingId) throw ValidationException::withMessages(['routing_id' => self::ROUTING_REQUIRED]);
        $nodes = ProductionRoutingOperation::query()->with('operation:id,operation_name')
            ->where('routing_id', $routingId)->whereKey($actions->pluck('routing_operation_id')->unique())
            ->orderBy('id')->when($lock, fn ($query) => $query->sharedLock())->get()->keyBy('id');
        foreach ($actions as $action) {
            $node = $nodes->get($action['routing_operation_id'] ?? null);
            if (! $node) {
                throw ValidationException::withMessages(['condition_rules' => '条件动作引用的工序已不存在或不属于所选工艺路线，请重新核对工序。']);
            }
            if ($node->execution_context !== 'production') {
                throw ValidationException::withMessages(['condition_rules' => '条件动作只能调整车间生产工序，不能启用、跳过或调整发货工序。']);
            }
            if ($action['type'] === 'exclude_operation' && ($node->output_mode ?: 'flow_only') !== 'flow_only') {
                throw ValidationException::withMessages(['condition_rules' => "入库工序「{$node->operation?->operation_name}」不能由条件规则跳过。"]);
            }
        }
        return $nodes;
    }

    private function routingPlan(?int $routingId, Collection $actions, ?Collection $nodes): array
    {
        $nodes ??= $this->operationNodes($routingId, $actions);
        $enabled = $standards = $diffs = [];
        foreach ($actions as $action) {
            $id = (int) $action['routing_operation_id'];
            $node = $nodes->get($id);
            // 同一节点按 priority、规则 ID 和动作顺序叠加。工时逐字段覆盖，零分钟不能被当作空值。
            if ($action['type'] === 'set_operation_standard') {
                $changes = array_filter(Arr::only($action, ['setup_minutes', 'unit_minutes', 'performance_mode', 'performance_rate', 'pricing_mode', 'fixed_unit_price']),
                    fn ($value) => $value !== null && $value !== '');
                if (! $changes) continue;
                $before = $standards[$id] ?? [];
                $after = array_replace($before, $changes);
                if (isset($changes['performance_mode'])) {
                    // 多条动作命中同一工序时，计酬是一组互斥字段，不能把前次单价与后次比例合并。
                    if ($changes['performance_mode'] !== 'override') unset($after['performance_rate'], $after['pricing_mode'], $after['fixed_unit_price']);
                    elseif (($changes['pricing_mode'] ?? 'sales_ratio') === 'fixed_piece_rate') unset($after['performance_rate']);
                    else unset($after['fixed_unit_price'], $after['pricing_mode']);
                }
                $standards[$id] = $after;
            } else {
                $before = ['enabled' => $enabled[$id] ?? ($node->parameters['default_enabled'] ?? true)];
                $enabled[$id] = $action['type'] === 'include_operation';
                $after = ['enabled' => $enabled[$id]];
            }
            $diffs[] = [
                'type' => $action['type'], 'routing_operation_id' => $id, 'operation_name' => $node->operation?->operation_name,
                'rule_id' => $action['rule_source']['rule_id'], 'rule_name' => $action['rule_source']['rule_name'],
                'before' => $before, 'after' => $after,
            ];
        }
        // 路线选择与节点动作一起冻结，未来按条件换路线只需在此计划中确定最终路线。
        return [
            'routing_id' => $routingId,
            'included_operation_ids' => array_keys($enabled, true, true),
            'excluded_operation_ids' => array_keys($enabled, false, true),
            'operation_standards' => $standards, 'operation_diffs' => $diffs,
        ];
    }

    private function apply(Collection $base, array $definitions, array $rules, array $configuration, ?int $outputItemId,
        bool $preview, ?int $routingId, ?Collection $routingNodes = null): array
    {
        $options = $this->resolveOptions($definitions, $configuration);
        [$matched, $actions] = $this->matchingActions($rules, $options);
        // 动作序号已在拆分前冻结，否则插入工序动作后新增物料的位置可能与已保存规则不一致。
        [$operationActions, $materialActions] = collect($actions)->partition(fn ($action) => in_array($action['type'], self::OPERATION_ACTIONS, true));
        $result = ['lines' => $base, 'matched_rules' => $matched, 'resolved_options' => $options, 'diffs' => [],
            'routing_plan' => $this->routingPlan($routingId, $operationActions, $routingNodes)];
        $actions = $materialActions->all();
        if (! $actions && ! $preview) return $result;

        $lines = $base->values()->toArray();
        $ids = array_column($actions, 'component_item_id');
        if ($preview) $ids = array_merge($ids, array_column($lines, 'component_item_id'));
        $items = $ids ? Item::query()->with('unit.standardUnit')->whereIn('id', array_unique($ids))->get()->keyBy('id') : collect();
        $positions = [];
        $nextIndex = count($lines);
        $lastLine = 0;
        foreach ($lines as $index => $line) {
            $lastLine = max($lastLine, (int) ($line['line_no'] ?? ($index + 1) * 10));
            if (! empty($line['position_uid'])) $positions[strtolower($line['position_uid'])][] = $index;
            if ($preview) {
                $lines[$index] = $this->materialFields($items->get($line['component_item_id']), $outputItemId, "items.$index") + $line;
            }
        }
        foreach ($actions as $action) {
            $source = $action['rule_source'];
            $type = $action['type'];
            $added = $type === 'add_item';
            $removed = $type === 'remove_item' || ($type === 'set_qty' && (float) $action['qty'] <= 0);
            $uid = $added ? "rule-{$source['rule_id']}-{$source['action_index']}" : strtolower($action['target_position_uid']);
            $targets = $added ? [$nextIndex++] : ($positions[$uid] ?? []);
            // 下料配置可能把同一原行拆成多项。不能用 keyBy 悄悄丢失其他尺寸，也不能把一次改量重复到每一项。
            if (count($targets) > 1 && ! $removed) {
                throw ValidationException::withMessages(['condition_rules' => "规则「{$source['rule_name']}」的目标已拆分为多条下料要求，无法唯一定位。"]);
            }
            foreach ($targets as $index) {
                $before = $lines[$index] ?? null;
                $after = null;
                $change = 'removed';
                if ($removed) {
                    // 连同位置索引一起移除，后续动作不能再将该行恢复。
                    unset($lines[$index], $positions[$uid]);
                } elseif ($type === 'set_qty') {
                    $after = $before;
                    $after['qty'] = (string) $action['qty'];
                    // 工单按理论耗用优先计算。手工改量保留裁切依据，但不能继续沿用原理论量。
                    if (isset($after['cutting_quantity_snapshot'])) {
                        $after['cutting_quantity_snapshot']['quantity_source'] = 'manual';
                        $after['cutting_quantity_snapshot']['theoretical_qty'] = $after['qty'];
                        $after['cutting_quantity_snapshot']['stored_qty'] = $after['qty'];
                    }
                    $change = 'set_qty';
                } else {
                    if ($added) $lastLine += 10;
                    $after = $this->materialLine($before, $action, $items->get($action['component_item_id']), $outputItemId, $uid, $lastLine);
                    $change = $added ? 'added' : 'replaced';
                }
                if ($after !== null) {
                    $after['rule_source'] = $source;
                    $lines[$index] = $after;
                }
                $result['diffs'][] = ['type' => $change, 'position_uid' => $before['position_uid'] ?? $uid, 'before' => $before, 'after' => $after] + $source;
            }
        }
        $result['lines'] = collect(array_values($lines));
        return $result;
    }

    private function materialFields(?Item $item, ?int $outputItemId, string $path): array
    {
        // 保存后物料仍可能被停用或换单位，正式求值必须按当前物料校验，不能信任动作里的显示投影。
        $unit = $this->units->canonicalUnit($item?->unit);
        if ($item?->status !== 'enabled' || (int) $item->id === $outputItemId || $item->unit?->status !== 'enabled' || $unit?->status !== 'enabled') {
            throw ValidationException::withMessages([$path => '组成物料及其库存单位必须启用，且物料不能与产出相同。']);
        }
        $this->scope->assertProductionAllowed($item, $path);
        return ['component_item_id' => (int) $item->id, 'component_item_code' => $item->item_code,
            'component_item_name' => $item->item_name, 'unit_id' => (int) $unit->id, 'unit_name' => $unit->unit_name];
    }

    private function materialLine(?array $before, array $action, ?Item $item, ?int $outputItemId, string $uid, int $lineNo): array
    {
        $fields = $this->materialFields($item, $outputItemId, 'condition_rules');
        $line = $before ?? [
            'id' => null, 'position_uid' => $uid, 'line_no' => $lineNo, 'replaceable' => false,
            'fixed_qty' => (string) ($action['fixed_qty'] ?? 0), 'loss_rate' => (string) ($action['loss_rate'] ?? 0),
            'remark' => $action['remark'] ?? null,
        ];
        // 原行的子版本、下料规格及原料来源不属于新物料。新下料件只按明确用量计算，不反推几何尺寸。
        $line = $fields + [
            'qty' => (string) ($action['qty'] ?? $line['qty']), 'child_bom_id' => null,
            'operation_id' => isset($action['operation_id']) ? (int) $action['operation_id'] : null,
            'cut_length_mm' => null, 'cut_width_mm' => null, 'cut_thickness_mm' => null, 'allow_cut_rotation' => false,
            'piece_qty' => null, 'cutting_quantity_snapshot' => null, 'cutting_quantity_basis' => 'dimensions_pieces',
            'total_length_mm' => null, 'cut_requirement_source' => null,
        ] + $line;
        unset($line['child_bom_snapshot'], $line['component_item'], $line['unit'], $line['stock_dimensions']);
        // 替换后旧物料的绑定和上一次规则的指定工序都失效。留空时由实际生效的路线重新分料。
        unset($line['target_routing_operation_id'], $line['assignment_source'], $line['operation_name']);
        if ($line['operation_id']) $line['assignment_source'] = 'rule_override';
        $unit = $this->units->canonicalUnit($item->unit);
        if (in_array($item->cuttingMode(), ['length', 'sheet'], true)) {
            $line['cutting_quantity_snapshot'] = $this->cutting->calculate($item, $unit, $line, path: 'condition_rules');
            $line['cut_requirement_source'] = 'condition_rule';
        } else {
            $this->units->assertUnitPrecision($line['qty'], $unit, 'condition_rules');
            $this->units->assertUnitPrecision($line['fixed_qty'] ?? 0, $unit, 'condition_rules');
        }
        return $line;
    }
}
