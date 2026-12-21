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
    ) {}

    public function save(Bom $bom, array $payload): void
    {
        $bom->load(['optionDefinitions' => fn ($q) => $q->lockForUpdate(), 'conditionRules' => fn ($q) => $q->lockForUpdate()]);
        // 老客户端省略整组数据时必须保留原规则，并用本次新存的明细复核位置，不能留下悬空引用。
        $definitions = $payload['option_definitions'] ?? $bom->optionDefinitions->toArray();
        $rules = $payload['condition_rules'] ?? $bom->conditionRules->toArray();
        if (!$definitions && !$rules && $bom->optionDefinitions->isEmpty() && $bom->conditionRules->isEmpty()) return;
        $lines = $bom->items()->get(['position_uid', 'component_item_id', 'qty', 'fixed_qty']);
        [$definitions, $rules] = $this->normalize($definitions, $rules, $lines, (int) $bom->output_item_id, true, (int) $bom->routing_id ?: null);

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
        $this->save($copy, ['option_definitions' => $source->optionDefinitions->toArray(), 'condition_rules' => $rules]);
        $components = $this->additionalComponents($copy);
        if ($components) app(BomExplosionEngine::class)->assertGraph((int) $copy->output_item_id, $components, lock: true);
    }

    /** 只在返回详情时补充名称，禁止把客户端展示字段写入规则事实。 */
    public function describe(Bom $bom): void
    {
        $bom->loadMissing(['optionDefinitions', 'conditionRules']);
        $allActions = $bom->conditionRules->pluck('actions_json')->collapse();
        $ids = $allActions->pluck('component_item_id')->filter()->unique();
        if ($ids->isEmpty()) return;
        $items = Item::with('unit.standardUnit')->whereKey($ids)->get()->keyBy('id');
        $operationIds = $allActions->pluck('operation_id')->filter()->unique();
        $operations = $operationIds->isEmpty() ? collect() : ProductionOperation::whereKey($operationIds)->pluck('operation_name', 'id');
        foreach ($bom->conditionRules as $rule) {
            $actions = $rule->actions_json;
            foreach ($actions as &$action) {
                if (!isset($action['component_item_id'])) continue;
                $item = $items->get($action['component_item_id']);
                $action['component_item_code'] = $item?->item_code;
                $action['component_item_name'] = $item?->item_name;
                $action['unit_name'] = $this->units->canonicalUnit($item?->unit)?->unit_name;
                if (isset($action['operation_id'])) $action['operation_name'] = $operations->get($action['operation_id']);
            }
            unset($action);
            $rule->actions_json = $actions;
        }
    }

    public function preview(array $payload): array
    {
        $bom = isset($payload['bom_id']) ? Bom::with(['optionDefinitions', 'conditionRules'])->findOrFail($payload['bom_id']) : null;
        $outputId = $payload['output_item_id'] ?? $bom?->output_item_id;
        $routingId = $payload['routing_id'] ?? $bom?->routing_id;
        $items = $payload['items'] ?? ($bom ? app(LengthCutRequirementService::class)->resolveBomLines($bom, null)->all() : []);
        [$definitions, $rules] = $this->normalize($payload['option_definitions'] ?? $bom?->optionDefinitions->toArray() ?? [],
            $payload['condition_rules'] ?? $bom?->conditionRules->toArray() ?? [], collect($items), $outputId ? (int) $outputId : null,
            false, $routingId ? (int) $routingId : null);
        return app(BomConditionRuleEvaluator::class)->previewDraft($items, $definitions, $rules, $payload['selected_options'] ?? [], $outputId ? (int) $outputId : null);
    }

    private function normalize(array $definitions, array $rules, Collection $lines, ?int $outputId, bool $lock, ?int $routingId): array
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
            'rules.*.actions_json.required' => '每条规则至少需要一个用料动作。',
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
            foreach ($row['actions_json'] as $action) {
                $actions[] = $this->normalizeAction($action, $targets, $row['rule_name']);
            }
            $rules[$index] = [
                'rule_name' => trim($row['rule_name']), 'priority' => (int) ($row['priority'] ?? 10),
                'enabled' => (bool) ($row['enabled'] ?? true), 'remark' => $row['remark'] ?? null,
                'conditions_json' => $conditions, 'actions_json' => $actions,
            ];
            if (isset($row['id'])) $rules[$index]['id'] = (int) $row['id'];
        }
        $this->validateMaterials(collect($rules)->pluck('actions_json')->collapse(), $targets, $outputId, $lock, $routingId);
        return [$definitions, $rules];
    }

    private function normalizeAction(array $action, Collection $targets, string $name): array
    {
        $type = $action['type'] ?? $action['action'] ?? $action['action_type'] ?? null;
        if (!in_array($type, ['set_qty', 'remove_item', 'replace_item', 'add_item'], true)) {
            throw ValidationException::withMessages(['condition_rules' => "规则「{$name}」包含不支持的用料动作。"]);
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
            $fields['qty'] .= '|gt:0';
        }
        if ($type === 'add_item') {
            $fields += [
                'fixed_qty' => 'nullable|numeric|min:0|max:9999999999.9999',
                'loss_rate' => 'nullable|numeric|between:0,100',
                'operation_id' => 'nullable|integer|min:1',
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
                    throw ValidationException::withMessages(['condition_rules' => '新增用料指定的工序不在当前工艺路线中。']);
                }
            }
        }
    }
}
