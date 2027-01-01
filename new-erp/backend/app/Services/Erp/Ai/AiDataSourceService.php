<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{AiDataSource, AiTool};
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema, Validator};
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AiDataSourceService
{
    private const EXCLUDED_PERMISSIONS = ['ai.cost.analyze', 'ai.mcp.token.manage', 'inventory.amount.view'];
    private const INTEGER_TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'];
    private const IDENTIFIER = '/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/';
    private const CODE = '/\A[a-z][a-z0-9_-]{0,63}\z/';

    private const BLOCKED_TABLES = [
        'erp_employee_hr_profiles', 'erp_attendance_annual_leave_logs',
        'erp_attendance_annual_leave_plans', 'erp_attendance_annual_leave_plan_items',
        'users', 'erp_users', 'personal_access_tokens', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks',
        'jobs', 'job_batches', 'failed_jobs', 'migrations', 'erp_legacy_admin_users', 'erp_third_party_services',
        'erp_dingtalk_user_bindings', 'erp_ai_personal_docs',
        'erp_attendance_duty_rules', 'erp_attendance_duty_schedules', 'erp_attendance_comp_leave_logs',
        'erp_attendance_daily_records', 'erp_attendance_approval_records',
        'erp_operation_logs', 'erp_department_users', 'erp_crm_assign_grants', 'erp_crm_customer_identities',
        'erp_approval_action_executions', 'erp_crm_cockpit_scopes', 'erp_crm_lead_delegations',
        'erp_sales_order_share_users', 'erp_crm_customer_collaborators',
        'erp_production_execution_events', 'erp_inventory_serial_events', 'erp_sales_order_versions',
        'erp_sales_order_changes', 'erp_sales_cancellations',
        // 客户在本库实际使用 SalesCustomer；两个表名都不能绕过 CRM 数据范围。
        'erp_sales_orders', 'erp_customers', 'erp_sales_customers', 'erp_crm_opportunities', 'erp_mfg_work_orders', 'erp_skus',
        'erp_bom_position_performance', 'erp_supplier_item_stats', 'erp_supplier_quotation_histories',
        'erp_sales_order_purchase_links', 'erp_sales_funding_policies', 'erp_sales_return_item_credits',
        'erp_sales_return_terms', 'erp_aftersales_claims', 'erp_mfg_cutting_allocations',
        'erp_mfg_cutting_run_allocations', 'erp_mfg_cutting_batches',
    ];

    public function __construct(
        private readonly AiToolAccess $access,
        private readonly AiToolAudit $audit,
    ) {}

    public function isBlockedTable(string $table): bool
    {
        $table = strtolower($table);
        return !preg_match(self::IDENTIFIER, $table) || in_array($table, self::BLOCKED_TABLES, true)
            || preg_match('/^(?:telescope|pulse|sys|system|erp_(?:ai|rbac|audit|auth|sso|system|admin|third_party|legacy|import|finance|production_share|production_performance|inventory_fifo))_/', $table)
            || preg_match('/^erp_(?:document_number|approval_business_|sales_order_change_candidate)|(?:^|_)(?:logs?|commands?|permissions?|roles?|oauth|audit|auth|api_?keys?|access_?keys?)(?:_|$)/', $table)
            || preg_match('/cost|profit|margin|payroll|salary|wage|commission|payout|settlement|purchase_?(?:unit_?)?price|supplier_?(?:unit_?)?price|receipt|payment|secret|token|password|credential|invoice|payable|receivable/', $table)
            || preg_match('/^erp_purchase_(?:order|plan|return|exchange|defect_handling)/', $table);
    }

    public function blockedColumnReason(string $column, string $table, string $type = '', string $comment = ''): ?string
    {
        if (!preg_match(self::IDENTIFIER, $column)) return '列名不符合标识符规则';
        if (in_array($type, ['tinyblob', 'blob', 'mediumblob', 'longblob', 'binary', 'varbinary', 'bit', 'geometry'], true)) {
            return '二进制列不可读取';
        }
        $name = strtolower($column);
        // 快照可以嵌套成本或凭据。仅在返回时脱敏无法阻止用搜索、条件命中与否推断其中内容。
        if ($type === 'json' || preg_match('/(?:^|_)(?:json|payload|raw_data|raw_value|legacy_snapshot|error_message|action_error|exception|stack_trace)(?:_|$)/', $name)) {
            return '复合数据可能包含受限字段';
        }
        if (preg_match('/password|passwd|pwd|salt|token|cookie|secret|api_?key|access_?key|private_?key|signing_?key|hash|encrypt|cipher|credential|authorization|session_?id|nonce|idempotency_key|request_key|bank_account/', $name)
            || preg_match('/密码|口令|密钥|凭据|令牌|哈希|加密|银行账号/', $comment)) {
            return '认证、密钥或账户信息';
        }
        if (preg_match('/cost|profit|margin|payroll|salary|wage|commission|payout|settlement|piece_?(?:rate|price)|performance_?(?:rate|amount|pay)|share_?(?:percent|ratio|amount)|bonus|remuneration/', $name)
            || preg_match('/成本|利润|毛利|提成|计酬|工资|薪[酬资]|奖金|分成/', $comment)) {
            return '成本、毛利或薪酬信息';
        }
        $context = strtolower($table).'_'.$name;
        if (preg_match('/freight|carrier_?(?:fee|price|amount)|actual_?(?:shipping|delivery|transport)_?(?:fee|amount)|source_contract_amount|recommended_price|payable|paid_amount|refund|compensation_amount|platform_fee|(?:^|_)in_(?:unit_)?price/', $name)
            || (preg_match('/purchas|procure|supplier|buy|incoming|inbound|inventory|stock|material_|warehouse|package|valuation/', $context)
                && preg_match('/price|amount|value|fee|tax|valuation/', $name))
            || preg_match('/采购价|采购单价|采购金额|进货价|进价|运费|承运费|库存金额|库存价值|结算|应付|实付/', $comment)) {
            return '采购、运费、结算或库存估值信息';
        }
        return null;
    }

    public function listDataSources(array $filters, object $actor): array
    {
        $this->access->assertManageDataSources($actor);
        [$page, $size, $like] = $this->filters($filters);
        $builtins = [];
        foreach (AiDynamicToolRunner::builtinEntities() as $code => $entity) {
            $builtins[] = ['code' => $code, 'enabled' => true, 'allowed_fields' => $entity['fields']] + $entity;
        }
        $items = [];
        $total = $custom = $enabled = 0;
        if (Schema::hasTable('erp_ai_data_sources')) {
            $query = AiDataSource::query();
            $custom = (clone $query)->count();
            $enabled = (clone $query)->where('enabled', true)->count();
            if (isset($filters['enabled'])) $query->where('enabled', (bool) $filters['enabled']);
            if ($like !== null) {
                $query->where(fn ($q) => $q->where('code', 'like', $like)->orWhere('name', 'like', $like)
                    ->orWhere('table_name', 'like', $like));
            }
            $total = $query->count();
            $items = $query->orderByDesc('id')->forPage($page, $size)->get()->map($this->detail(...))->all();
        }
        return [
            'items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $size, 'builtins' => $builtins,
            'kpi' => ['builtin_count' => count($builtins), 'custom_count' => $custom, 'enabled_custom_count' => $enabled],
        ];
    }

    public function listDatabaseTables(array $filters, object $actor): array
    {
        $this->access->assertManageDataSources($actor);
        [$page, $size, $like] = $this->filters($filters);
        $query = $this->tables();
        $registered = Schema::hasTable('erp_ai_data_sources')
            ? array_fill_keys(AiDataSource::query()->pluck('table_name')->all(), true) : [];
        if ($like !== null) {
            $query->where(fn ($q) => $q->where('TABLE_NAME', 'like', $like)->orWhere('TABLE_COMMENT', 'like', $like));
        }
        // 同一条 PHP 规则用于候选、保存与执行。只流式扫描目录元数据，黑名单过滤后再计数和取页。
        $items = [];
        $total = 0;
        $offset = ($page - 1) * $size;
        foreach ($query->select(['TABLE_NAME', 'TABLE_COMMENT', 'TABLE_ROWS'])->orderBy('TABLE_NAME')->cursor() as $table) {
            if (isset($registered[$table->TABLE_NAME]) || $this->isBlockedTable($table->TABLE_NAME)) continue;
            if ($total++ < $offset || count($items) >= $size) continue;
            $items[] = ['table_name' => $table->TABLE_NAME, 'table_comment' => $table->TABLE_COMMENT,
                'table_rows' => (int) $table->TABLE_ROWS];
        }
        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $size];
    }

    public function inspectTableColumns(string $table, object $actor): array
    {
        $this->access->assertManageDataSources($actor);
        return $this->inspect($table);
    }

    public function listPermissions(array $filters, object $actor): array
    {
        $this->access->assertManageDataSources($actor);
        [$page, $size, $like] = $this->filters($filters);
        $query = $this->permissions();
        if ($like !== null) {
            $query->where(fn ($q) => $q->where('code', 'like', $like)->orWhere('name', 'like', $like));
        }
        $total = $query->count();
        $items = $query->orderBy('code')->forPage($page, $size)->get(['code', 'name'])->map(fn ($row) => [
            'code' => $row->code, 'name' => $row->name, 'module' => explode('.', $row->code, 2)[0],
        ])->all();
        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $size];
    }

    private function filters(array $filters): array
    {
        $data = Validator::make($filters, [
            'page' => 'sometimes|integer|between:1,10000000', 'per_page' => 'sometimes|integer|between:1,100',
            'keyword' => 'nullable|string|max:160', 'enabled' => 'nullable|boolean',
        ])->validate();
        $keyword = trim($data['keyword'] ?? '');
        return [(int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 10),
            $keyword === '' ? null : '%'.addcslashes($keyword, '\\%_').'%'];
    }

    private function tables(): Builder
    {
        return DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_TYPE', 'BASE TABLE');
    }

    private function permissions(): Builder
    {
        return DB::table('erp_rbac_permissions')->where('enabled', true)->whereNotIn('code', self::EXCLUDED_PERMISSIONS);
    }

    private function columnRows(array $tables): Collection
    {
        return DB::table('information_schema.COLUMNS as c')
            ->join('information_schema.TABLES as t', function ($join) {
                $join->on('t.TABLE_SCHEMA', '=', 'c.TABLE_SCHEMA')->on('t.TABLE_NAME', '=', 'c.TABLE_NAME');
            })
            ->where('c.TABLE_SCHEMA', DB::getDatabaseName())->where('t.TABLE_TYPE', 'BASE TABLE')
            ->whereIn('c.TABLE_NAME', $tables)->orderBy('c.ORDINAL_POSITION')
            ->get(['t.TABLE_NAME', 't.TABLE_COMMENT', 'c.COLUMN_NAME', 'c.DATA_TYPE', 'c.COLUMN_COMMENT'])
            ->groupBy('TABLE_NAME');
    }

    private function inspect(string $table, ?Collection $metadata = null): array
    {
        abort_if($this->isBlockedTable($table), 422, '不允许使用该数据表。');
        $rows = ($metadata ?? $this->columnRows([$table]))->get($table);
        abort_unless($rows && $rows->isNotEmpty(), 422, '当前库中不存在该业务表。');
        $columns = [];
        foreach ($rows as $row) {
            $name = $row->COLUMN_NAME;
            $reason = $this->blockedColumnReason($name, $table, $row->DATA_TYPE, $row->COLUMN_COMMENT);
            $columns[] = [
                'column_name' => $name, 'data_type' => $row->DATA_TYPE, 'column_comment' => $row->COLUMN_COMMENT,
                'blocked' => $reason !== null, 'blocked_reason' => $reason,
                'suggested_label' => trim($row->COLUMN_COMMENT) ?: $name,
                'suggested_owner' => !$reason && in_array($row->DATA_TYPE, self::INTEGER_TYPES, true)
                    && (bool) preg_match('/^(?:owner|created_by|sales|sales_user|user|staff)_legacy_id$/i', $name),
                'suggested_amount' => !$reason && (bool) preg_match('/amount|price|total|receivable/i', $name),
            ];
        }
        $names = array_column($columns, 'column_name');
        $lookup = array_combine(array_map('strtolower', $names), $names);
        return [
            'table_name' => $table, 'table_comment' => $rows->first()->TABLE_COMMENT,
            'soft_delete_column' => $lookup['deleted_at'] ?? null,
            'default_order_column' => $lookup['id'] ?? $names[0],
            'columns' => $columns,
        ];
    }

    public function createDataSource(array $input, object $actor): array
    {
        $this->access->assertManageDataSources($actor);
        $this->requireTable();
        try {
            return DB::transaction(function () use ($input, $actor) {
                $source = new AiDataSource();
                $this->fill($source, $input);
                $this->save($source, $actor, 'create');
                return $this->detail($source);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, '该表已登记，或编码已被占用（含已删除的编码）。');
        }
    }

    public function updateDataSource(int $id, array $input, object $actor): array
    {
        $this->access->assertManageDataSources($actor);
        return DB::transaction(function () use ($id, $input, $actor) {
            $source = $this->lock($id, $input);
            $this->fill($source, $input);
            $this->save($source, $actor, 'update');
            return $this->detail($source);
        }, 3);
    }

    public function deleteDataSource(int $id, array $input, object $actor): array
    {
        $this->access->assertManageDataSources($actor);
        return DB::transaction(function () use ($id, $input, $actor) {
            $source = $this->lock($id, $input);
            // 与工具保存时的共享锁串行。当前读避免在事务旧快照中漏掉刚启用的工具。
            $tool = AiTool::query()->where('source_type', 'erp_view')->where('enabled', true)
                ->where('config_json->entity', $source->code)->lockForUpdate()->first(['id', 'code']);
            abort_if($tool, 409, '仍有启用中的 ERP 视图工具引用该数据源，请先停用或删除工具 '.$tool?->code.'。');
            $source->enabled = false;
            $source->deleted_at = now();
            // 保留编码，防止旧工具被重新绑定。释放表名唯一键，允许用新编码重新登记原表。
            $source->table_name = substr('#'.$source->id.':'.$source->table_name, 0, 64);
            $this->save($source, $actor, 'delete');
            return ['id' => $id, 'deleted' => true, 'business_version' => $source->business_version];
        }, 3);
    }

    private function requireTable(): void
    {
        abort_unless(Schema::hasTable('erp_ai_data_sources'), 503, 'AI 数据源表尚未就绪。');
    }

    private function lock(int $id, array $input): AiDataSource
    {
        $version = Validator::make($input, ['business_version' => 'required|integer|min:1'])->validate();
        $this->requireTable();
        $source = AiDataSource::query()->lockForUpdate()->findOrFail($id);
        abort_if($source->business_version !== (int) $version['business_version'], 409, '数据源已变化，请刷新后重试。');
        return $source;
    }

    private function fill(AiDataSource $source, array $input): void
    {
        $current = $source->exists ? $this->configuration($source) : [];
        if ($source->exists) {
            foreach (['code', 'table_name'] as $key) {
                abort_if(array_key_exists($key, $input) && $input[$key] !== $current[$key], 422, '数据源编码与表名不可修改。');
            }
        }
        $data = $this->validateDefinition($input + $current);
        abort_if(isset($input['soft_delete_column']) && $input['soft_delete_column'] !== $data['soft_delete_column'],
            422, '软删除字段由系统自动识别，不能手动指定。');
        $source->fill([
            'code' => $data['code'], 'name' => $data['name'], 'table_name' => $data['table_name'],
            'description' => $data['description'] ?? '', 'allowed_fields_json' => $data['allowed_fields'],
            'field_labels_json' => $data['field_labels'] ?: null, 'amount_fields_json' => $data['amount_fields'] ?: null,
            'required_permissions_json' => $data['required_permissions'], 'owner_column' => $data['owner_column'] ?? null,
            'soft_delete_column' => $data['soft_delete_column'], 'default_order_column' => $data['default_order_column'],
            'enabled' => (bool) ($data['enabled'] ?? true),
        ]);
    }

    /** @internal 只用于解析服务端已加载的工具定义。一次目录查询批量核验，执行时再单独核验目标源。 */
    public function verifiedDefinitions(Collection $sources): array
    {
        $sources = $sources->filter(fn (AiDataSource $source) => $source->exists && $source->enabled
            && !$source->trashed() && !$this->isBlockedTable($source->table_name));
        if ($sources->isEmpty()) return [];
        $metadata = $this->columnRows($sources->pluck('table_name')->all());
        $codes = $sources->pluck('required_permissions_json')->flatten()->filter(fn ($code) => is_string($code))->unique()->values();
        $real = $this->permissions()->whereIn('code', $codes)->pluck('code')->all();
        $result = [];
        foreach ($sources as $source) {
            try {
                $data = $this->validateDefinition($this->configuration($source), $metadata, $real);
            } catch (ValidationException|HttpExceptionInterface $e) {
                // 旧列被删除、权限失效时只撤下相关视图，不能让其他业务工具一起失效。
                if ($e instanceof HttpExceptionInterface && $e->getStatusCode() !== 422) throw $e;
                continue;
            }
            // 新增 deleted_at 时即时收窄。已配置的软删字段消失或被替换时禁止静默放宽。
            if ($source->soft_delete_column !== null && $source->soft_delete_column !== $data['soft_delete_column']) continue;
            $result[$source->code] = [
                'is_builtin' => false, 'name' => $data['name'], 'fields' => $data['allowed_fields'],
                'table_name' => $data['table_name'], 'field_labels' => (object) $data['field_labels'],
                'required_permissions' => $data['required_permissions'], 'amount_fields' => $data['amount_fields'],
                'owner_column' => $data['owner_column'], 'soft_delete_column' => $data['soft_delete_column'],
                'default_order_column' => $data['default_order_column'],
            ];
        }
        return $result;
    }

    private function validateDefinition(array $values, ?Collection $metadata = null, ?array $real = null): array
    {
        $data = Validator::make($values, [
            'code' => ['required', 'string', 'regex:'.self::CODE],
            'name' => 'required|string|max:100', 'description' => 'nullable|string|max:300',
            'table_name' => 'required|string|max:64',
            'allowed_fields' => 'required|array|list|between:1,40',
            'allowed_fields.*' => 'required|string|distinct:strict|max:64',
            'field_labels' => 'nullable|array|max:40', 'field_labels.*' => 'required|string|max:100',
            'amount_fields' => 'nullable|array|list|max:40', 'amount_fields.*' => 'required|string|distinct:strict|max:64',
            'required_permissions' => 'required|array|list|between:1,20',
            'required_permissions.*' => 'required|string|distinct:strict|max:120',
            'owner_column' => 'nullable|string|max:64', 'default_order_column' => 'sometimes|required|string|max:64',
            'enabled' => 'sometimes|boolean',
        ])->validate();
        abort_if(isset(AiDynamicToolRunner::builtinEntities()[$data['code']]), 422, '不能使用内置实体编码。');
        $info = $this->inspect($data['table_name'], $metadata);
        $columns = array_column($info['columns'], null, 'column_name');
        $data['soft_delete_column'] = $info['soft_delete_column'];
        $data['default_order_column'] ??= $info['default_order_column'];
        $data['field_labels'] ??= [];
        $data['amount_fields'] ??= [];
        $allowed = $data['allowed_fields'];
        abort_if(array_diff(array_keys($data['field_labels']), $allowed) || array_diff($data['amount_fields'], $allowed),
            422, '字段标签与金额列只能从已授权字段中选择。');
        $owner = $data['owner_column'] ?? null;
        $order = $data['default_order_column'];
        // 标识符不能靠参数绑定保护，必须逐字匹配当前库中真实且未封禁的列，包括隐式条件和排序。
        foreach (array_merge($allowed, [$owner, $order, $info['soft_delete_column']]) as $field) {
            if ($field === null) continue;
            abort_if(!isset($columns[$field]) || $columns[$field]['blocked'], 422, '所选字段不存在或已被禁用。');
        }
        abort_if($owner !== null && !in_array($columns[$owner]['data_type'], self::INTEGER_TYPES, true),
            422, '本人过滤字段必须是整数列。');
        // 明确的金额、单价不得因漏选标记而公开。total_qty 等仅建议，由超管补充标记。
        foreach ($allowed as $field) {
            if ($this->monetary($field) && !in_array($field, $data['amount_fields'], true)) $data['amount_fields'][] = $field;
        }
        foreach ([$owner, $order] as $field) {
            abort_if($field !== null && ($this->monetary($field) || in_array($field, $data['amount_fields'], true)),
                422, '本人过滤或排序不能使用金额字段。');
        }
        $codes = $data['required_permissions'];
        $real ??= $this->permissions()->whereIn('code', $codes)->pluck('code')->all();
        abort_if(array_diff($codes, $real), 422, '所选权限不存在、已停用或禁止用于 AI 数据源。');
        return $data;
    }

    private function monetary(string $field): bool
    {
        return (bool) preg_match('/amount|price|receivable|(?:^|_)(?:subtotal|grand_total|total|fee|currency)$/i', $field);
    }

    private function save(AiDataSource $source, object $actor, string $action): void
    {
        $name = mb_substr(($actor->nickname ?? '') ?: ($actor->username ?? ''), 0, 100);
        if (!$source->exists) $source->fill(['created_by_legacy_id' => $actor->legacy_id, 'created_by_name' => $name]);
        $source->fill([
            'business_version' => (int) $source->business_version + 1,
            'updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $name,
        ])->save();
        $this->audit->change($action, $source, $actor);
    }

    private function detail(AiDataSource $source): array
    {
        $data = $this->configuration($source);
        $data['field_labels'] = (object) $data['field_labels'];
        return $data;
    }

    private function configuration(AiDataSource $source): array
    {
        return $source->only([
            'id', 'code', 'name', 'table_name', 'description', 'owner_column', 'soft_delete_column', 'default_order_column',
            'enabled', 'business_version', 'created_by_legacy_id', 'created_by_name', 'updated_by_legacy_id',
            'updated_by_name', 'created_at', 'updated_at',
        ]) + [
            'is_builtin' => false, 'allowed_fields' => $source->allowed_fields_json,
            'field_labels' => $source->field_labels_json ?? [], 'amount_fields' => $source->amount_fields_json ?? [],
            'required_permissions' => $source->required_permissions_json,
        ];
    }
}
