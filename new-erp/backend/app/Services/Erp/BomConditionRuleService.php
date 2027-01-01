<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Models\Erp\{Bom, Item, ProductionOperation, ProductionRoutingOperation};
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** 编审、复制与草稿试算共用同一套规则契约。写入方已持有 BOM 主记录锁。 */
final class BomConditionRuleService
{
    public function __construct(
        private readonly UnitConversionDomainService $units,
        private readonly BomOperationBindingService $bindings,
        private readonly BomOperationStandardService $standards,
        private readonly BomConditionRuleEvaluator $evaluator,
    ) {}

    public function save(Bom $bom, array $payload, bool $canEditRate, bool $canEditPiecePrice = true): void
    {
        $bom->load(['optionDefinitions' => fn ($q) => $q->lockForUpdate(), 'conditionRules' => fn ($q) => $q->lockForUpdate()]);
        // 老客户端省略整组数据时必须保留原规则，并用本次新存的明细复核位置，不能留下悬空引用。
        $definitions = $payload['option_definitions'] ?? $bom->optionDefinitions->toArray();
        $rules = $payload['condition_rules'] ?? $bom->conditionRules->toArray();
        if (!$definitions && !$rules && $bom->optionDefinitions->isEmpty() && $bom->conditionRules->isEmpty()) return;
        $lines = $bom->items()->get(['position_uid', 'component_item_id', 'qty', 'fixed_qty']);
        [$definitions, $rules] = $this->normalize($definitions, $rules, $lines, (int) $bom->output_item_id, true,
            (int) $bom->routing_id ?: null, $canEditRate, $bom->conditionRules, $canEditPiecePrice || ! isset($payload['condition_rules']));

        // Eloquent 集合的 except 按模型主键比较；这里按编码同步，必须使用普通集合。
        $existing = $bom->optionDefinitions->toBase()->keyBy('option_code');
        $removed = $existing->except(array_column($definitions, 'option_code'))->pluck('id');
        if ($removed->isNotEmpty()) $bom->optionDefinitions()->whereKey($removed)->delete();
        foreach ($definitions as $definition) {
            $record = $existing->get($definition['option_code']) ?? $bom->optionDefinitions()->make();
            $record->fill($definition)->save();
        }

        // 新增用料的位置为 rule-{id}-{动作序号}。编辑既有规则时保留主键和同优先级执行顺序。
        $remaining = $bom->conditionRules->keyBy('id');
        foreach ($rules as $rule) {
            $record = isset($rule['id']) ? $remaining->pull($rule['id']) : $bom->conditionRules()->make();
            if (!$record) throw ValidationException::withMessages(['condition_rules' => '规则重复或不属于当前 BOM，请刷新后再保存。']);
            $record->fill(Arr::except($rule, 'id'))->save();
        }
        if ($remaining->isNotEmpty()) $bom->conditionRules()->whereKey($remaining->keys())->delete();
        $bom->unsetRelation('optionDefinitions')->unsetRelation('conditionRules');
    }

    public function assertReady(Bom $bom): void
    {
        $bom->load(['conditionRules' => fn ($q) => $q->lockForUpdate()]);
        if ($bom->conditionRules->isEmpty()) return;
        $this->normalize($bom->optionDefinitions()->lockForUpdate()->get()->toArray(), $bom->conditionRules->toArray(),
            $bom->items, (int) $bom->output_item_id, true, (int) $bom->routing_id ?: null);
    }

    /** 所有可能引入的组成物料都参与循环检查，不只检查当前默认选项。 */
    public function additionalComponents(Bom $bom): array
    {
        if (!$bom->relationLoaded('conditionRules') && $bom->condition_rules_exists === false) return [];
        return $bom->conditionRules->where('enabled', true)->pluck('actions_json')->collapse()
            ->pluck('component_item_id')->filter()->unique()->map(fn ($id) => ['component_item_id' => (int) $id])->values()->all();
    }

    public function copy(Bom $source, Bom $copy, array $uidMap): void
    {
        $source->load(['optionDefinitions' => fn ($q) => $q->lockForUpdate(), 'conditionRules' => fn ($q) => $q->lockForUpdate()]);
        if ($source->optionDefinitions->isEmpty() && $source->conditionRules->isEmpty()) return;
        $rules = $source->conditionRules->toArray();
        foreach ($rules as &$rule) {
            unset($rule['id']);
            foreach ($rule['actions_json'] as &$action) {
                if (!isset($action['target_position_uid'])) continue;
                $action['target_position_uid'] = $uidMap[$action['target_position_uid']]
                    ?? throw ValidationException::withMessages(['condition_rules' => '原规则引用的用料行不存在，无法复制。']);
            }
            unset($action);
        }
        unset($rule);
        // 这里只复制已锁定的原始数据库动作，不接受客户端提成。改换路线时仍经 normalize 复核节点归属。
        $this->save($copy, ['option_definitions' => $source->optionDefinitions->toArray(), 'condition_rules' => $rules], true);
        $components = $this->additionalComponents($copy);
        if ($components) app(BomExplosionEngine::class)->assertGraph((int) $copy->output_item_id, $components, lock: true);
    }

    /** 只在返回详情时补充名称，禁止把客户端展示字段写入规则事实。 */
    public function describe(Bom $bom, bool $canViewRate): void
    {
        $bom->loadMissing(['optionDefinitions', 'conditionRules']);
        $allActions = $bom->conditionRules->pluck('actions_json')->collapse();
        $ids = $allActions->pluck('component_item_id')->filter()->unique();
        $items = $ids->isEmpty() ? collect() : Item::with('unit.standardUnit')->whereKey($ids)->get()->keyBy('id');
        $operationIds = $allActions->pluck('operation_id')->filter()->unique();
        $operations = $operationIds->isEmpty() ? collect() : ProductionOperation::whereKey($operationIds)->pluck('operation_name', 'id');
        $nodeIds = $allActions->pluck('routing_operation_id')->filter()->unique();
        $nodes = $nodeIds->isEmpty() ? collect() : ProductionRoutingOperation::with('operation:id,operation_name')
            ->where('routing_id', $bom->routing_id)->whereKey($nodeIds)->get()->keyBy('id');
        foreach ($bom->conditionRules as $rule) {
            $actions = $rule->actions_json;
            foreach ($actions as &$action) {
                if (isset($action['routing_operation_id'])) {
                    $action['operation_name'] = $nodes->get($action['routing_operation_id'])?->operation?->operation_name;
                }
                if (!isset($action['component_item_id'])) continue;
                $item = $items->get($action['component_item_id']);
                $action['component_item_code'] = $item?->item_code;
                $action['component_item_name'] = $item?->item_name;
                $action['unit_name'] = $this->units->canonicalUnit($item?->unit)?->unit_name;
                if (isset($action['operation_id'])) $action['operation_name'] = $operations->get($action['operation_id']);
            }
            unset($action);
            $rule->actions_json = $canViewRate ? $actions : $this->withoutRates($actions);
        }
    }

    public function preview(array $payload, bool $canViewRate, bool $canEditRate = false, bool $canEditPiecePrice = true): array
    {
        $bom = isset($payload['bom_id']) ? Bom::with(['optionDefinitions', 'conditionRules'])
            ->when(($payload['deleted'] ?? null) === 'only', fn ($query) => $query->onlyTrashed())->findOrFail($payload['bom_id']) : null;
        $outputId = $payload['output_item_id'] ?? $bom?->output_item_id;
        // 编辑中主动清空路线与省略路线含义不同，不能把旧节点带回试算。
        $routingId = (int) (array_key_exists('routing_id', $payload) ? $payload['routing_id'] : $bom?->routing_id) ?: null;
        $items = $payload['items'] ?? ($bom ? app(LengthCutRequirementService::class)->resolveBomLines($bom, null)->all() : []);
        [$definitions, $rules, $nodes] = $this->normalize($payload['option_definitions'] ?? $bom?->optionDefinitions->toArray() ?? [],
            $payload['condition_rules'] ?? $bom?->conditionRules->toArray() ?? [], collect($items), $outputId ? (int) $outputId : null,
            false, $routingId, $canViewRate && $canEditRate, $canViewRate ? $bom?->conditionRules : null,
            $canEditPiecePrice || ! isset($payload['condition_rules']));
        $result = $this->evaluator->previewDraft($items, $definitions, $rules, $payload['selected_options'] ?? [],
            $outputId ? (int) $outputId : null, $routingId, $nodes);
        $result = app(BomRoutingPreviewService::class)->preview($bom, $result, $payload, $canViewRate, $canViewRate && $canEditRate, $canEditPiecePrice);
        return $canViewRate ? $result : $this->withoutRates($result);
    }

    /** 试算包含嵌套的计划、命中差异及前后值，不能只隐藏节点列表中的提成。 */
    private function withoutRates(array $values): array
    {
        foreach ($values as $key => $value) {
            // 选配编码由用户定义，与提成字段同名时仍是用户实际选值。
            if ($key === 'resolved_options') continue;
            if (in_array($key, ['resolved', 'pricing_mode', 'fixed_unit_price', 'base_pricing_mode', 'base_fixed_unit_price'], true)
                || (is_string($key) && str_contains($key, 'performance'))) {
                unset($values[$key]);
                continue;
            }
            if ($value instanceof Collection) $value = $value->toArray();
            if (is_array($value)) $values[$key] = $this->withoutRates($value);
        }
        return $values;
    }

    private function normalize(array $definitions, array $rules, Collection $lines, ?int $outputId, bool $lock, ?int $routingId,
        bool $canEditRate = true, ?Collection $savedRules = null, bool $canEditPiecePrice = true): array
    {
        Validator::make(compact('definitions', 'rules'), [
            'definitions' => 'list',
            'definitions.*' => 'array',
            'definitions.*.option_code' => 'required|string|max:64|distinct:ignore_case|not_in:__proto__,constructor,prototype',
            'definitions.*.option_name' => 'required|string|max:100',
            'definitions.*.option_values' => 'required|array|list|min:1',
            'definitions.*.option_values.*' => 'required|string|max:100',
            'definitions.*.default_value' => 'nullable|string|max:100',
            'definitions.*.is_required' => 'sometimes|boolean',
            'definitions.*.sort_order' => 'sometimes|integer|between:0,4294967295',
            'rules' => 'list',
            'rules.*' => 'array',
            'rules.*.id' => 'nullable|integer|min:1|distinct',
            'rules.*.rule_name' => 'required|string|max:160',
            'rules.*.priority' => 'sometimes|integer|between:0,4294967295',
            'rules.*.enabled' => 'sometimes|boolean',
            'rules.*.remark' => 'nullable|string|max:500',
            'rules.*.conditions_json' => 'required|array|list|min:1',
            'rules.*.conditions_json.*' => 'array',
            'rules.*.conditions_json.*.option_code' => 'required|string',
            'rules.*.conditions_json.*.operator' => 'required|in:eq,neq,in',
            'rules.*.conditions_json.*.value' => 'required',
            'rules.*.actions_json' => 'required|array|list|min:1',
            'rules.*.actions_json.*' => 'array',
        ], [
            'definitions.*.option_code.distinct' => '选配编码不能重复。',
            'definitions.*.option_values.required' => '请至少填写一个可选值。',
            'rules.*.conditions_json.required' => '每条规则至少需要一个条件。',
            'rules.*.actions_json.required' => '每条规则至少需要一个执行动作。',
        ])->validate();

        $options = [];
        foreach ($definitions as $index => $row) {
            $code = $row['option_code'];
            $values = array_values(array_unique(array_map('trim', $row['option_values'])));
            $default = $row['default_value'] ?? null;
            if ($default !== null && !in_array($default, $values, true)) {
                throw ValidationException::withMessages(["option_definitions.$index.default_value" => '默认值必须属于本条件的可选值。']);
            }
            $options[$code] = $values;
            $definitions[$index] = [
                'option_code' => $code, 'option_name' => trim($row['option_name']), 'option_values' => $values,
                'default_value' => $default, 'is_required' => (bool) ($row['is_required'] ?? false), 'sort_order' => (int) ($row['sort_order'] ?? 10),
            ];
        }

        $positions = $lines->filter(fn ($line) => !empty($line['position_uid']));
        $targets = $positions->keyBy(fn ($line) => strtolower($line['position_uid']));
        if ($targets->count() !== $positions->count()) {
            throw ValidationException::withMessages(['items' => '用料位置重复，请重新选择物料。']);
        }
        if ($canEditRate && ! $canEditPiecePrice) $this->preserveRates($rules, $savedRules ?? collect(), $lock, true);
        foreach ($rules as $index => $row) {
            $conditions = [];
            foreach ($row['conditions_json'] as $condition) {
                $code = $condition['option_code'];
                $values = $condition['operator'] === 'in' ? $condition['value'] : [$condition['value']];
                if (!isset($options[$code]) || !is_array($values) || !array_is_list($values) || !$values
                    || collect($values)->contains(fn ($v) => !is_string($v) || !in_array($v, $options[$code], true))) {
                    throw ValidationException::withMessages(["condition_rules.$index.conditions_json" => '规则「'.$row['rule_name'].'」引用了不存在的选配条件或可选值。']);
                }
                $conditions[] = Arr::only($condition, ['option_code', 'operator', 'value']);
            }
            $actions = [];
            foreach ($row['actions_json'] as $i => $action) {
                $actions[] = $this->normalizeAction($action, $targets, $row['rule_name'], "condition_rules.$index.actions_json.$i",
                    $routingId, $canEditRate);
            }
            $rules[$index] = [
                'rule_name' => trim($row['rule_name']), 'priority' => (int) ($row['priority'] ?? 10),
                'enabled' => (bool) ($row['enabled'] ?? true), 'remark' => $row['remark'] ?? null,
                'conditions_json' => $conditions, 'actions_json' => $actions,
            ];
            if (isset($row['id'])) $rules[$index]['id'] = (int) $row['id'];
        }
        if (! $canEditRate && $savedRules) $this->preserveRates($rules, $savedRules, $lock);
        [$operations, $materials] = collect($rules)->pluck('actions_json')->collapse()
            ->partition(fn ($action) => in_array($action['type'], BomConditionRuleEvaluator::OPERATION_ACTIONS, true));
        if ($operations->isNotEmpty() && $routingId) {
            if (! $outputId) throw ValidationException::withMessages(['output_item_id' => '配置工序动作前，请先选定产出物料。']);
            $this->standards->assertRouting($routingId, $outputId);
        }
        $nodes = $this->evaluator->operationNodes($routingId, $operations, $lock);
        $this->validateMaterials($materials, $targets, $outputId, $lock, $routingId);
        return [$definitions, $rules, $nodes];
    }

    /** 只信任已保存的规则 ID 和节点 ID。同节点多次调整时按出现顺序对应，不能靠删除或改绑清除已有提成。 */
    private function preserveRates(array &$rules, Collection $savedRules, bool $saving, bool $fixedOnly = false): void
    {
        $rates = [];
        foreach ($savedRules as $saved) {
            $occurrences = [];
            foreach ($saved->actions_json as $action) {
                if (($action['type'] ?? null) !== 'set_operation_standard') continue;
                $id = (int) $action['routing_operation_id'];
                $sequence = $occurrences[$id] = ($occurrences[$id] ?? 0) + 1;
                $rate = Arr::only($action, ['performance_mode', 'performance_rate', 'pricing_mode', 'fixed_unit_price']);
                if ($fixedOnly && ($rate['pricing_mode'] ?? null) !== 'fixed_piece_rate') continue;
                if ($rate) $rates["{$saved->id}:$id:$sequence"] = $rate;
            }
        }
        if (! $rates && ! $fixedOnly) return;
        foreach ($rules as &$rule) {
            $ruleId = $rule['id'] ?? 0;
            $occurrences = [];
            foreach ($rule['actions_json'] as &$action) {
                if (($action['type'] ?? $action['action'] ?? $action['action_type'] ?? null) !== 'set_operation_standard') continue;
                $id = (int) ($action['routing_operation_id'] ?? 0);
                $sequence = $occurrences[$id] = ($occurrences[$id] ?? 0) + 1;
                $key = "$ruleId:$id:$sequence";
                if ($fixedOnly) {
                    $action = app(ProductionFinancialProjectionService::class)->preservePiecePrice($action, $rates[$key] ?? null);
                } else $action += $rates[$key] ?? [];
                unset($rates[$key]);
            }
            unset($action);
        }
        unset($rule);
        if ($saving && $rates) {
            throw ValidationException::withMessages(['condition_rules' => '没有提成编辑权限，不能删除或改绑已配置提成的工序动作及所在规则。']);
        }
    }

    private function normalizeAction(array $action, Collection $targets, string $name, string $path, ?int $routingId, bool $canEditRate): array
    {
        $type = $action['type'] ?? $action['action'] ?? $action['action_type'] ?? null;
        if (in_array($type, BomConditionRuleEvaluator::OPERATION_ACTIONS, true)) {
            if (! $routingId) throw ValidationException::withMessages(['routing_id' => BomConditionRuleEvaluator::ROUTING_REQUIRED]);
            Validator::make($action, ['routing_operation_id' => 'required|integer|min:1'], [],
                ['routing_operation_id' => "规则「{$name}」的路线工序"])->validate();
            $result = ['type' => $type, 'routing_operation_id' => (int) $action['routing_operation_id']];
            if ($type === 'set_operation_standard') {
                $result += $this->standards->normalizeOverride($action, $path, "规则「{$name}」", $canEditRate);
            }
            return $result;
        }
        if (!in_array($type, ['set_qty', 'remove_item', 'replace_item', 'add_item'], true)) {
            throw ValidationException::withMessages(['condition_rules' => "规则「{$name}」包含不支持的动作。"]);
        }
        $result = ['type' => $type];
        if ($type !== 'add_item') {
            $uid = $action['target_position_uid'] ?? null;
            if (!is_string($uid) || !$targets->has(strtolower($uid))) {
                throw ValidationException::withMessages(['condition_rules' => "规则「{$name}」的目标行不属于当前 BOM，请重新选择。"]);
            }
            $result['target_position_uid'] = strtolower($uid);
        }
        if ($type === 'remove_item') return $result;

        $fields = ['qty' => ($type === 'replace_item' ? 'nullable' : 'required').'|numeric|max:9999999999.9999'];
        if ($type !== 'set_qty') {
            $fields['component_item_id'] = 'required|integer|min:1';
            $fields['operation_id'] = 'nullable|integer|min:1';
            $fields['qty'] .= '|gt:0';
        }
        if ($type === 'add_item') {
            $fields += [
                'fixed_qty' => 'nullable|numeric|min:0|max:9999999999.9999',
                'loss_rate' => 'nullable|numeric|between:0,100',
                'remark' => 'nullable|string|max:500',
            ];
        }
        $data = Validator::make($action, $fields, [], ['qty' => "规则「{$name}」用量", 'component_item_id' => "规则「{$name}」物料"])->validate();
        foreach (['qty', 'fixed_qty', 'loss_rate'] as $field) {
            if (isset($data[$field]) && (float) $data[$field] > 0 && !preg_match('/^\d{1,10}(?:\.\d{1,4}0*)?$/D', (string) $data[$field])) {
                throw ValidationException::withMessages(['condition_rules' => "规则「{$name}」的数量和损耗率最多保留四位小数。"]);
            }
        }
        return $result + array_filter($data, fn ($v) => $v !== null);
    }

    private function validateMaterials(Collection $actions, Collection $targets, ?int $outputId, bool $lock, ?int $routingId): void
    {
        // 改量也要按目标库存单位校验。用于查主数据的物料号不进入 set_qty 的持久化动作。
        $actions = $actions->map(function ($action) use ($targets) {
            $base = $targets->get($action['target_position_uid'] ?? '');
            if ($action['type'] === 'set_qty' && (float) $action['qty'] > 0) {
                $action['component_item_id'] = $base['component_item_id'];
            } elseif ($action['type'] === 'replace_item') {
                $action['qty'] ??= $base['qty'];
                $action['fixed_qty'] = $base['fixed_qty'] ?? 0;
            }
            return $action;
        });
        $ids = $actions->pluck('component_item_id')->filter()->unique();
        if ($ids->isEmpty()) return;
        $items = Item::with('unit.standardUnit')->whereKey($ids)->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        $operations = [];
        foreach ($actions as $action) {
            if (!isset($action['component_item_id'])) continue;
            $item = $items->get($action['component_item_id']);
            $unit = $this->units->canonicalUnit($item?->unit);
            if ($item?->status !== 'enabled' || $item->unit?->status !== 'enabled' || $unit?->status !== 'enabled' || (int) $item->id === $outputId) {
                throw ValidationException::withMessages(['condition_rules' => '替换或新增物料必须已启用、具有有效库存单位且不能等于产出物料。']);
            }
            app(ItemManagementScopeService::class)->assertProductionAllowed($item, 'condition_rules');
            if ($item->cuttingMode() === 'none') {
                if (isset($action['qty'])) $this->units->assertUnitPrecision($action['qty'], $unit, 'condition_rules');
                $this->units->assertUnitPrecision($action['fixed_qty'] ?? 0, $unit, 'condition_rules');
            }
            if (isset($action['operation_id'])) $operations[] = ['operation_id' => $action['operation_id'], 'label' => $item->item_name];
        }
        if ($operations && $outputId) {
            if ($lock) {
                $this->bindings->assertBindings($outputId, $operations, 'condition_rules');
            } elseif (array_diff(array_column($operations, 'operation_id'), $this->bindings->options($outputId)->pluck('id')->all())) {
                throw ValidationException::withMessages(['condition_rules' => '规则中的用料工序不适用于当前产出物料。']);
            }
            if ($routingId) {
                $operationIds = array_column($operations, 'operation_id');
                $allowed = ProductionRoutingOperation::where('routing_id', $routingId)->whereIn('operation_id', $operationIds)
                    ->where('execution_context', 'production')->pluck('operation_id')->all();
                if (array_diff($operationIds, $allowed)) {
                    throw ValidationException::withMessages(['condition_rules' => '新增或替换物料指定的工序不在当前工艺路线的车间生产工序中。']);
                }
            }
        }
    }
}
