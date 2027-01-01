<?php

namespace App\Services\Erp\ApprovalActions;

use App\Models\Erp\ApprovalBusinessAction;
use App\Models\Erp\ApprovalTask;
use App\Models\Erp\ApprovalTaskNode;
use App\Models\Erp\ApprovalBusinessObject;
use App\Services\Erp\ApprovalBusinessObjectRegistry;
use App\Services\Erp\ApprovalFieldWritePolicy;
use App\Services\Erp\Contracts\ApprovalBusinessActionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class UpdateRegisteredFieldsAction implements ApprovalBusinessActionHandler
{
    public function __construct(
        private readonly ApprovalBusinessObjectRegistry $objects,
        private readonly ApprovalFieldWritePolicy $writePolicy,
    ) {}

    public function targets(ApprovalBusinessObject $object): array
    {
        $targets = [[
            'value' => 'business', 'label' => $object->object_name,
            'table' => $object->source_table, 'primary_key' => $object->primary_key,
            'fields' => $object->fields->where('approval_writable', true)->map(fn ($field) => [
                'value' => $field->field_code, 'label' => $field->field_name, 'type' => $field->field_type,
                'source_path' => $field->source_path, 'options' => $field->options ?: [],
            ])->values()->all(),
        ]];
        foreach (app(RegisteredFieldUpdateRegistry::class)->handlers($object) as $handler) {
            $targets[] = $handler->target($object);
        }
        return array_values(array_filter($targets, fn ($target) => count($target['fields']) > 0));
    }

    private function target(ApprovalBusinessObject $object, array $config): array
    {
        $target = collect($this->targets($object))->firstWhere('value', $config['target'] ?? 'business');
        if (!$target) throw ValidationException::withMessages(['completion_action' => '请选择具有可写字段的业务对象。']);
        return $target;
    }

    public function execute(ApprovalBusinessAction $action, ApprovalTask $task, ?ApprovalTaskNode $node, array $config, string $operator, ?string $decision = null, ?string $comment = null): array
    {
        $object = $this->objects->find((string) $task->business_object_code);
        $target = $this->target($object, $config);
        $payload = $this->validatedUpdates((string) $task->business_object_code, $config);
        $handler = app(RegisteredFieldUpdateRegistry::class)->handlers($object)[$target['value']] ?? null;
        $businessId = $handler ? $handler->businessId($object, $task) : $task->business_id;
        $query = DB::table($target['table'])->where($target['primary_key'], $businessId);
        // 历史登记只约束主键类型。若配置列无法唯一定位原单，不能任取一行或批量改写。
        $matches = (clone $query)->lockForUpdate()->limit(2)->get(array_keys($payload));
        if ($matches->count() > 1) throw ValidationException::withMessages(['completion_action' => '业务主键不能唯一定位原单，已停止回写。']);
        $before = $matches->first();
        if (!$before) throw ValidationException::withMessages(['completion_action' => '要更新的业务记录已不存在。']);
        if ($handler) $handler->update($businessId, $payload, $operator, $task);
        else {
            // 更新时间只参与落库，审计前后值仍与配置的业务字段逐项对应。
            $values = $payload;
            if (DB::getSchemaBuilder()->hasColumn($target['table'], 'updated_at')) $values['updated_at'] = now();
            $query->update($values);
        }
        return ['target' => $target['value'], 'business_id' => $businessId, 'updated_fields' => array_keys($payload), 'before' => (array) $before, 'after' => (array) $query->first(array_keys($payload)), 'operated_by' => $operator];
    }

    public function validatedUpdates(string $objectCode, array $config): array
    {
        $object = $this->objects->find($objectCode);
        $target = $this->target($object, $config);
        Validator::make($config, [
            'updates' => ['required', 'array', 'min:1'],
            'updates.*' => ['array'], 'updates.*.field' => ['required', 'string', 'distinct'],
            'updates.*.value' => ['present'],
        ])->validate();
        $writable = collect($target['fields'])->keyBy('value');
        $handler = app(RegisteredFieldUpdateRegistry::class)->handlers($object)[$target['value']] ?? null;
        $columns = DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $target['table'])->get()->keyBy('COLUMN_NAME');
        $uniqueColumns = $handler === null ? $this->writePolicy->uniqueColumns($target['table']) : [];
        $payload = [];
        foreach ($config['updates'] as $update) {
            $field = (string) ($update['field'] ?? '');
            if (!$writable->has($field)) throw ValidationException::withMessages(['completion_action' => '字段 '.$field.' 未注册为审批可写字段。']);
            $registered = (object) $writable[$field];
            $column = $columns->get($registered->source_path);
            if (!$column || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $registered->source_path)) {
                throw ValidationException::withMessages(['completion_action' => '字段 '.$field.' 不是可更新的业务列。']);
            }
            // 仅服务端注册的专属处理器可按其白名单写入，直接回写每次都必须重查真实列。
            if ($handler === null) {
                $policy = $this->writePolicy->evaluate($column, $target['primary_key'], $uniqueColumns);
                if (!$policy['allowed']) {
                    throw ValidationException::withMessages(['completion_action' => '字段 '.$field.'：'.$policy['reason']]);
                }
            }
            $rules = $column->IS_NULLABLE === 'YES' ? ['nullable'] : ['required'];
            $rules[] = match ($registered->type) {
                'integer', 'user', 'department' => 'integer', 'number' => 'numeric', 'boolean' => 'boolean',
                'date' => 'date_format:Y-m-d', 'datetime' => 'date_format:Y-m-d H:i:s',
                'json' => 'json', default => 'string',
            };
            if ($column->CHARACTER_MAXIMUM_LENGTH !== null && !in_array($registered->type, ['integer', 'number', 'boolean'], true)) $rules[] = 'max:'.$column->CHARACTER_MAXIMUM_LENGTH;
            if ($registered->options) $rules[] = \Illuminate\Validation\Rule::in(array_column($registered->options, 'value'));
            Validator::make(['value' => $update['value']], ['value' => $rules], [], ['value' => $registered->label])->validate();
            $payload[$registered->source_path] = $update['value'];
        }
        return $payload;
    }
}
