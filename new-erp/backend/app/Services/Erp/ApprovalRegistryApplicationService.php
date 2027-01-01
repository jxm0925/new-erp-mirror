<?php

namespace App\Services\Erp;

use App\Models\Erp\ApprovalBusinessAction;
use App\Models\Erp\ApprovalBusinessEvent;
use App\Models\Erp\ApprovalBusinessObject;
use App\Models\Erp\ApprovalBusinessObjectField;
use App\Models\Erp\ApprovalFlowVersion;
use App\Services\Erp\ApprovalProviders\DatabaseBusinessObjectProvider;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovalRegistryApplicationService
{
    private const EXCLUDED_TABLES = [
        'erp_employee_hr_profiles', 'erp_attendance_annual_leave_logs',
        'erp_attendance_annual_leave_plans', 'erp_attendance_annual_leave_plan_items',
        'erp_third_party_services', 'erp_system_settings', 'erp_departments', 'erp_crm_customer_pools',
        'erp_regions', 'erp_product_order_configs',
    ];

    public function __construct(
        private readonly ApprovalFieldWritePolicy $writePolicy,
        private readonly ApprovalBusinessObjectRegistry $objects,
        private readonly ApprovalInstalledCapabilityCatalog $capabilities,
    ) {}

    public function candidates(array $filters): LengthAwarePaginator
    {
        $registered = ApprovalBusinessObject::query()->whereNotNull('source_table')->pluck('source_table')->all();
        $query = DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', 'like', 'erp\_%')
            ->whereNotIn('TABLE_NAME', self::EXCLUDED_TABLES)
            ->when($registered, fn ($q) => $q->whereNotIn('TABLE_NAME', $registered))
            ->when(trim((string) ($filters['keyword'] ?? '')), function ($q, $keyword) {
                $q->where(fn ($scope) => $scope->where('TABLE_NAME', 'like', "%{$keyword}%")
                    ->orWhere('TABLE_COMMENT', 'like', "%{$keyword}%"));
            })
            ->where('TABLE_NAME', 'not like', 'erp\_approval\_%')
            ->where('TABLE_NAME', 'not like', 'erp\_rbac\_%')
            ->where('TABLE_NAME', 'not like', 'erp\_sync\_%')
            ->where('TABLE_NAME', 'not like', 'erp\_legacy\_%')
            ->orderBy('TABLE_NAME');

        $page = $query->paginate(min(max((int) ($filters['per_page'] ?? 10), 1), 50), [
            'TABLE_NAME', 'TABLE_COMMENT', 'ENGINE', 'TABLE_ROWS',
        ]);
        $page->getCollection()->transform(function ($row) {
            $adapter = $this->capabilities->forTable((string) $row->TABLE_NAME);
            return [
                'table' => (string) $row->TABLE_NAME,
                'label' => (string) ($row->TABLE_COMMENT ?: $row->TABLE_NAME),
                'engine' => (string) $row->ENGINE,
                'estimated_rows' => (int) $row->TABLE_ROWS,
                'adapter' => $adapter ? Arr::except($adapter, ['actions', 'field_labels', 'field_defaults']) : null,
            ];
        });
        return $page;
    }

    public function candidate(string $table): array
    {
        $this->assertCandidateTable($table);
        $adapter = $this->capabilities->forTable($table);
        $defaults = $adapter['defaults'] ?? [];

        return [
            'table' => $table,
            'adapter' => $adapter ? Arr::except($adapter, ['field_labels', 'field_defaults']) : null,
            'defaults' => $defaults,
            ...$this->describeFields($table, $defaults['primary_key'] ?? 'id', $adapter),
            'installed_actions' => array_values(array_merge(
                (array) ($adapter['actions'] ?? []),
                $this->capabilities->globalActions(),
            )),
        ];
    }

    public function inspectRegistered(string $objectCode): array
    {
        $object = $this->registeredTable($objectCode);
        return [
            ...$object->only([
                'object_code', 'object_name', 'business_module', 'source_table', 'primary_key', 'route_pattern',
                'view_permission_code', 'owner_column', 'owner_column_type', 'department_column',
            ]),
            ...$this->describeFields($object->source_table, $object->primary_key,
                $this->capabilities->forTable($object->source_table), $object),
        ];
    }

    private function registeredTable(string $code, bool $lock = false): ApprovalBusinessObject
    {
        $object = ApprovalBusinessObject::query()->where('object_code', $code)
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        if ($object->source_type !== 'database' || !$object->source_table) {
            throw ValidationException::withMessages(['source_table' => '仅支持编辑已登记的数据库表对象。']);
        }
        return $object->load('fields');
    }

    private function columns(string $table): Collection
    {
        $columns = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $table)->orderBy('ORDINAL_POSITION')->get()->keyBy('COLUMN_NAME');
        if ($columns->isEmpty()) throw ValidationException::withMessages(['source_table' => '来源数据表不存在。']);
        return $columns;
    }

    private function describeFields(string $table, string $primaryKey, ?array $adapter, ?ApprovalBusinessObject $object = null): array
    {
        $columns = $this->columns($table);
        $uniqueColumns = $this->writePolicy->uniqueColumns($table);
        $registered = $object?->fields->keyBy('field_code') ?? collect();
        $defaults = $object ? [] : ($adapter['field_defaults'] ?? []);
        $scope = $fields = [];
        // 已登记的别名以实际 source_path 校验。历史已登记但物理列缺失时保留定义，禁止新增回写。
        foreach ($columns->keys()->merge($registered->keys())->unique() as $code) {
            $existing = $registered->get($code);
            $source = $existing?->source_path ?? $code;
            // 可以查看物理列的禁写原因，但凭证列不能登记为条件、展示、检索或人员来源。
            $sensitive = $this->writePolicy->isSensitive($source, $table) || $this->writePolicy->isSensitive($code, $table);
            $column = $columns->get($source);
            $policy = $column ? $this->writePolicy->evaluate($column, $primaryKey, $uniqueColumns)
                : ['allowed' => false, 'reason' => '来源列不存在，禁止回写。'];
            $name = $existing?->field_name ?? $adapter['field_labels'][$code] ?? ($column?->COLUMN_COMMENT ?: $code);
            $flags = $existing?->toArray() ?? $defaults[$code] ?? [];
            $fields[] = [
                'field_code' => $code, 'field_name' => $name,
                'field_type' => $existing?->field_type ?? $this->fieldType($column->DATA_TYPE, $column->COLUMN_TYPE),
                'source_path' => $source, 'options' => $existing?->options,
                'register_allowed' => !$sensitive && $column !== null,
                'nullable' => $column?->IS_NULLABLE === 'YES',
                'selected' => $existing !== null || isset($defaults[$code]),
                'condition_enabled' => (bool) ($flags['condition_enabled'] ?? false),
                'display_enabled' => (bool) ($flags['display_enabled'] ?? false),
                'search_enabled' => $object ? in_array($code, $object->search_fields ?? [], true) : (bool) ($flags['search_enabled'] ?? false),
                'reference_enabled' => (bool) ($flags['reference_enabled'] ?? false),
                'approval_writable' => (bool) ($flags['approval_writable'] ?? false),
                'writable_allowed' => $policy['allowed'], 'writable_blocked_reason' => $policy['reason'],
                'sort' => $existing?->sort ?? count($fields),
            ];
            $physical = $columns->get($code);
            if (!$sensitive && $physical && ($type = ApprovalBusinessObjectAccessService::inferOwnerColumnType($physical->DATA_TYPE))) {
                $scope[] = ['column_name' => $code, 'field_name' => $name, 'data_type' => $physical->DATA_TYPE, 'owner_column_type' => $type];
            }
        }
        return ['fields' => $fields, 'scope_column_candidates' => $scope];
    }

    private function scopeColumns(array $payload, Collection $columns): array
    {
        $owner = trim((string) ($payload['owner_column'] ?? '')) ?: null;
        $department = trim((string) ($payload['department_column'] ?? '')) ?: null;
        $inferred = function (?string $name) use ($columns) {
            if (!$name || !$columns->has($name) || $this->writePolicy->isSensitive($name, $columns[$name]->TABLE_NAME)) return null;
            return ApprovalBusinessObjectAccessService::inferOwnerColumnType($columns[$name]->DATA_TYPE);
        };
        if ($owner && !$inferred($owner)) {
            throw ValidationException::withMessages(['owner_column' => '请选择来源表中有效的整数或字符串归属人列。']);
        }
        if ($department && $inferred($department) !== 'user_id') {
            throw ValidationException::withMessages(['department_column' => '请选择来源表中有效的整数归属部门列。']);
        }
        $type = ($payload['owner_column_type'] ?? null) ?: $inferred($owner);
        if ($type && !in_array($type, ['user_id', 'username'], true)) {
            throw ValidationException::withMessages(['owner_column_type' => '归属人列类型只能是用户 ID 或用户名。']);
        }
        return ['owner_column' => $owner, 'owner_column_type' => $owner ? $type : null, 'department_column' => $department];
    }

    public function register(array $payload, string $operator): array
    {
        $table = (string) $payload['source_table'];
        $this->assertCandidateTable($table);
        $adapter = $this->capabilities->forTable($table);
        if (($payload['adapter_key'] ?? null) && (!$adapter || $adapter['key'] !== $payload['adapter_key'])) {
            throw ValidationException::withMessages(['adapter_key' => '所选业务适配器与候选数据表不匹配。']);
        }

        return DB::transaction(function () use ($payload, $table, $adapter, $operator) {
            $now = now();
            $object = new ApprovalBusinessObject([
                'object_code' => strtoupper((string) $payload['object_code']),
                'source_type' => 'database',
                'source_table' => $table,
                'primary_key' => $payload['primary_key'],
                'provider_class' => DatabaseBusinessObjectProvider::class,
                'context_provider_class' => DatabaseBusinessObjectProvider::class,
                'enabled' => true,
            ]);
            $this->saveDefinition($object, $payload, (bool) $payload['event']['manual_start_allowed']);

            ApprovalBusinessEvent::create([
                'business_object_id' => $object->id,
                'event_code' => $payload['event']['event_code'],
                'event_name' => $payload['event']['event_name'],
                'manual_start_allowed' => (bool) $payload['event']['manual_start_allowed'],
                'event_trigger_allowed' => (bool) $payload['event']['event_trigger_allowed'],
                'enabled' => true,
            ]);

            foreach ($this->capabilities->globalActions() as $action) {
                ApprovalBusinessAction::updateOrCreate(['action_code' => $action['action_code']], [
                    ...$action, 'business_object_id' => null, 'config_schema' => null, 'enabled' => true,
                ]);
            }
            foreach ((array) ($adapter['actions'] ?? []) as $action) {
                ApprovalBusinessAction::updateOrCreate(['action_code' => $action['action_code']], [
                    ...$action, 'business_object_id' => $object->id, 'config_schema' => null, 'enabled' => true,
                ]);
            }

            $object->load(['fields', 'events', 'actions']);
            return [
                'object' => $this->objects->serialize($object),
                'registered_by' => $operator,
                'registered_at' => $now->toDateTimeString(),
            ];
        });
    }

    public function updateRegistered(string $objectCode, array $payload, string $operator): array
    {
        return DB::transaction(function () use ($objectCode, $payload, $operator) {
            $object = $this->registeredTable($objectCode, true);
            // 自定义表单等历史对象有独立访问门禁，不强制补填从未配置过的来源权限。
            $requiresPermission = filled($object->view_permission_code)
                && $object->events->contains(fn ($event) => $event->enabled && $event->manual_start_allowed);
            $this->saveDefinition($object, $payload, $requiresPermission);
            return [
                'object' => $this->objects->serialize($object->load(['fields', 'events', 'actions'])),
                'updated_by' => $operator, 'updated_at' => now()->toDateTimeString(),
            ];
        });
    }

    private function saveDefinition(ApprovalBusinessObject $object, array $payload, bool $requiresPermission): void
    {
        $columns = $this->columns($object->source_table);
        $primary = $columns->get($object->primary_key);
        if (str_starts_with(strtolower($object->source_table), 'erp_payment_request')
            && $this->writePolicy->isSensitive($object->primary_key, $object->source_table)) {
            throw ValidationException::withMessages(['primary_key' => '付款敏感字段不能作为审批业务主键。']);
        }
        if (!$primary || ApprovalBusinessObjectAccessService::inferOwnerColumnType($primary->DATA_TYPE) !== 'user_id') {
            throw ValidationException::withMessages(['primary_key' => '业务主键必须是来源表中真实存在的整数列。']);
        }
        $meta = Arr::only($payload, ['object_name', 'business_module', 'route_pattern', 'view_permission_code']);
        $scope = $payload + $object->only(['owner_column', 'department_column']);
        if (!array_key_exists('owner_column', $payload)) $scope += $object->only(['owner_column_type']);
        $object->fill($meta + $this->scopeColumns($scope, $columns));
        if ($requiresPermission && blank($object->view_permission_code)) {
            throw ValidationException::withMessages(['view_permission_code' => '允许手动发起时必须配置来源业务查看权限码。']);
        }

        $existing = $object->exists ? $object->fields->keyBy('field_code') : collect();
        $changes = collect($payload['fields'])->keyBy('field_code');
        // 忽略未提交的字段，只按显式取消登记删除。保留原主键、类型、选项和路径，避免替换行破坏模板引用。
        $selected = $existing->keys()->merge($changes->keys())->unique()
            ->filter(fn ($code) => $changes[$code]['selected'] ?? true);
        if ($selected->isEmpty()) throw ValidationException::withMessages(['fields' => '请至少选择一个可用于审核的真实字段。']);

        $uniqueColumns = $this->writePolicy->uniqueColumns($object->source_table);
        $fields = [];
        $display = $object->display_fields ?? [];
        $search = $object->search_fields ?? [];
        foreach ($selected->values() as $index => $code) {
            $old = $existing->get($code);
            $row = $changes->get($code, []);
            $source = $old?->source_path ?? $code;
            $column = $columns->get($source);
            $write = (bool) ($row['approval_writable'] ?? $old?->approval_writable);
            if ($write && $column) {
                $policy = $this->writePolicy->evaluate($column, $object->primary_key, $uniqueColumns);
                if (!$policy['allowed']) throw ValidationException::withMessages(['fields' => "字段 {$code}：".$policy['reason']]);
            }
            $sensitive = $this->writePolicy->isSensitive($source, $object->source_table)
                || $this->writePolicy->isSensitive($code, $object->source_table);
            if ((!$column && (!$old || $write)) || ($sensitive && !$old)) {
                throw ValidationException::withMessages(['fields' => "字段 {$code} 不存在或禁止登记。"]);
            }
            $field = $old ?? new ApprovalBusinessObjectField([
                'field_code' => $code, 'source_path' => $source,
                'field_type' => $this->fieldType($column->DATA_TYPE, $column->COLUMN_TYPE),
                'field_name' => $code, 'sort' => $index,
            ]);
            $field->fill(Arr::only($row, ['field_name', 'condition_enabled', 'display_enabled', 'reference_enabled']));
            $field->approval_writable = $write;
            // 旧登记包含所有用途均关闭的付款敏感列。允许原样保留，不能通过编辑启用任何用途。
            if ($sensitive && ($write || $field->condition_enabled || $field->display_enabled || $field->reference_enabled
                || ($row['search_enabled'] ?? in_array($code, $search, true)))) {
                throw ValidationException::withMessages(['fields' => "字段 {$code} 禁止启用。"]);
            }
            $field->sort = $row['sort'] ?? $field->sort;
            $fields[$code] = $field;
            // 原始清单的展示列可能只是快照可见列的子集，保留其单号优先顺序，避免改备注后单号变成 id。
            if ($field->display_enabled && (!$old || $field->isDirty('display_enabled'))) $display[] = $code;
            if (!empty($row['search_enabled'])) $search[] = $code;
        }
        $object->display_fields = array_values(array_unique(array_filter($display, fn ($code) => !empty($fields[$code]->display_enabled))));
        $object->search_fields = array_values(array_unique(array_filter($search, fn ($code) =>
            isset($fields[$code]) && ($changes[$code]['search_enabled'] ?? true))));
        if ($object->exists) $this->protectReferences($object, $fields);
        $object->save();
        // Eloquent 的 except() 按行主键而非 field_code 排除，必须逐个核实明确取消的字段。
        foreach ($existing as $code => $original) {
            if (isset($changes[$code]) && !isset($fields[$code])) $original->delete();
        }
        foreach ($fields as $field) {
            if ($field->isDirty()) $object->fields()->save($field);
        }
    }

    private function protectReferences(ApprovalBusinessObject $object, array $fields): void
    {
        // 草稿和已发布版本都可能再次使用。只检查本次撤掉的能力，不因其他历史配置问题阻止改名。
        $lost = [];
        foreach ($object->fields as $old) {
            $code = $old->field_code;
            foreach (['condition_enabled', 'reference_enabled', 'approval_writable'] as $flag) {
                if ($old->getOriginal($flag) && empty($fields[$code]->{$flag})) $lost[$flag][$code] = true;
            }
            if (!isset($fields[$code]) && in_array($old->field_type, ['user', 'department'], true)) {
                $lost['reference_enabled'][$code] = true;
            }
        }
        $scopeChanged = $object->isDirty(['owner_column', 'department_column']);
        if (!$lost && !$scopeChanged) return;
        $versions = ApprovalFlowVersion::query()->where(function ($query) use ($object) {
            $query->where('definition_snapshot->business_object_code', $object->object_code)
                ->orWhereHas('template', fn ($template) => $template->where('business_object_code', $object->object_code));
        })->cursor();
        $check = static function (string $flag, $code) use ($lost) {
            if (is_string($code) && isset($lost[$flag][$code])) {
                throw ValidationException::withMessages(['fields' => "已有流程引用字段 {$code}，请先调整流程再取消该用途。"]);
            }
        };
        foreach ($versions as $version) {
            $definition = $version->definition_snapshot;
            $conditions = [$definition['start_conditions'] ?? []];
            foreach ($definition['nodes'] ?? [] as $node) {
                $conditions[] = $node['entry_conditions'] ?? $node['conditions'] ?? $node['condition'] ?? [];
                $rule = $node['approver_rule'] ?? [];
                $type = $rule['type'] ?? '';
                if (!in_array($type, ['business_record_owner', 'business_record_department_manager', 'field_user', 'field_user_manager', 'field_department_manager'], true)) continue;
                $source = trim((string) ($rule['field'] ?? '')) ?: ($rule['value'] ?? '');
                $check('reference_enabled', $source);
                if (!$source && $scopeChanged && in_array($type, ['business_record_owner', 'business_record_department_manager', 'field_user'], true)
                    && !app(ApprovalAssigneeResolver::class)->configuredRuleField($type, $object)) {
                    throw ValidationException::withMessages(['owner_column' => '已有流程按默认归属列派单，请先调整处理人来源。']);
                }
            }
            foreach (Arr::dot($conditions) as $key => $value) {
                if (str_ends_with($key, '.field')) $check('condition_enabled', $value);
            }
            foreach ($definition['completion_actions'] ?? [] as $action) {
                if (($action['config']['target'] ?? 'business') !== 'business') continue;
                foreach ($action['config']['updates'] ?? [] as $update) $check('approval_writable', $update['field'] ?? null);
            }
        }
    }

    private function assertCandidateTable(string $table): void
    {
        if (!preg_match('/^erp_[a-z0-9_]+$/', $table)) {
            throw ValidationException::withMessages(['source_table' => '候选数据表名称非法。']);
        }
        if (in_array($table, self::EXCLUDED_TABLES, true)
            || str_starts_with($table, 'erp_approval_') || str_starts_with($table, 'erp_rbac_')
            || str_starts_with($table, 'erp_sync_') || str_starts_with($table, 'erp_legacy_')) {
            throw ValidationException::withMessages(['source_table' => '系统内部表不能登记为审核业务对象。']);
        }
        $exists = DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $table)->where('ENGINE', 'InnoDB')->exists();
        if (!$exists) throw ValidationException::withMessages(['source_table' => '候选数据表不存在或不是 InnoDB 表。']);
        if (ApprovalBusinessObject::query()->where('source_table', $table)->exists()) {
            throw ValidationException::withMessages(['source_table' => '该数据表已登记为审核业务对象。']);
        }
    }

    private function fieldType(string $dataType, string $columnType): string
    {
        return match (strtolower($dataType)) {
            'tinyint' => preg_match('/tinyint\(1\)/i', $columnType) ? 'boolean' : 'integer',
            'smallint', 'mediumint', 'int', 'bigint' => 'integer',
            'decimal', 'float', 'double' => 'number',
            'date' => 'date',
            'datetime', 'timestamp' => 'datetime',
            'json' => 'json',
            'enum' => 'select',
            default => 'text',
        };
    }
}
