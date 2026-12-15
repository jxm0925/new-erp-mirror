<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{AiConnector, AiDataSource, AiTool, CrmOpportunity, MfgWorkOrder, SalesCustomer, SalesOrder, Sku};
use App\Services\Erp\{AuthContextService, SalesOrderVisibilityService};
use App\Services\Erp\Crm\{CrmCustomerAccessService, OpportunityOrderEligibilityService};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\{DB, Schema, Validator};

final class AiDynamicToolRunner
{
    public const LEXIANG_URL = 'https://lxapi.lexiangla.com/cgi-bin/v1/ai/search';

    // 业务名和物理列名严格隔离，字段映射也用于搜索和过滤，不能由请求提供表达式或别名。
    private const COLUMN_MAP = [
        'work_orders' => ['order_type' => 'source_type', 'due_date' => 'planned_finish_date'],
        'skus' => ['spec_summary' => 'spec_text'],
    ];

    public function __construct(
        private readonly AuthContextService $auth,
        private readonly CrmCustomerAccessService $customers,
        private readonly OpportunityOrderEligibilityService $opportunities,
        private readonly SalesOrderVisibilityService $orders,
        private readonly AiOutboundHttp $http,
        private readonly AiConnectorService $connectors,
        private readonly AiToolOutput $output,
        private readonly AiDataSourceService $sources,
    ) {}

    public static function builtinEntities(): array
    {
        return [
            'sales_orders' => [
                'is_builtin' => true, 'name' => '销售订单', 'required_permissions' => ['sales_order.view'],
                'fields' => ['sales_order_no', 'customer_name', 'order_date', 'required_delivery_date', 'order_status', 'shipment_status', 'fulfillment_status', 'total_amount', 'final_receivable_amount', 'currency'],
                'amount_fields' => ['total_amount', 'final_receivable_amount', 'currency'],
            ],
            'customers' => [
                'is_builtin' => true, 'name' => '客户', 'required_permissions' => ['sales.customer', 'sales.customer.view', 'crm.lead.view', 'crm.opportunity.view'],
                'fields' => ['customer_code', 'customer_name', 'owner_name', 'status', 'created_at'],
            ],
            'opportunities' => [
                'is_builtin' => true, 'name' => '商机', 'required_permissions' => ['crm.opportunity.view', 'crm.lead.view'],
                'fields' => ['opportunity_no', 'customer_name', 'name', 'stage', 'status', 'owner_name', 'current_blocker', 'last_contact_at', 'next_contact_at', 'expected_amount', 'currency'],
                'amount_fields' => ['expected_amount', 'currency'],
            ],
            'work_orders' => [
                'is_builtin' => true, 'name' => '生产工单', 'required_permissions' => ['production.work_order.view', 'production.task.view', 'production.task.execute'],
                'fields' => ['work_order_no', 'order_type', 'product_name', 'sku_name', 'planned_qty', 'completed_qty', 'status', 'due_date', 'priority'],
            ],
            'skus' => [
                'is_builtin' => true, 'name' => '商品 SKU', 'required_permissions' => ['master.sku', 'master.sku.view', 'sales_order.view', 'crm.lead.view', 'crm.opportunity.view', 'bom.manage', 'bom.manage.view'],
                'fields' => ['sku_code', 'sku_name', 'spec_summary', 'sale_price', 'status'],
            ],
        ];
    }

    public function entityCatalog(): array
    {
        $catalog = self::builtinEntities();
        if (!Schema::hasTable('erp_ai_data_sources')) return $catalog;

        $sources = AiDataSource::query()->where('enabled', true)->orderBy('id')->get();
        return $catalog + $this->sources->verifiedDefinitions($sources);
    }

    /** @return array{array, array} 规范化配置及同一次核验得到的实体定义 */
    public function validateView(array $config, bool $forSave = false): array
    {
        $entity = $config['entity'] ?? null;
        abort_unless(is_string($entity), 422, '不支持该 ERP 数据源。');
        $definition = self::builtinEntities()[$entity] ?? null;
        if (!$definition) {
            abort_unless(Schema::hasTable('erp_ai_data_sources'), 422, '不支持该 ERP 数据源。');
            // 工具写入与源删除必须锁定同一行。实际读取不沿用目录快照，重新核验物理结构及权限。
            $query = AiDataSource::query()->where('code', $entity)->where('enabled', true);
            if ($forSave) $query->sharedLock();
            $definition = $this->sources->verifiedDefinitions($query->get())[$entity] ?? null;
            abort_unless($definition, 422, '数据源不存在、已停用或配置已失效。');
        }
        return [$this->validateFields($config, $definition['fields']), $definition];
    }

    private function validateFields(array $config, array $fields): array
    {
        abort_if(array_diff(array_keys($config), ['entity', 'fields', 'search_fields', 'filters', 'max_limit', 'allowed_roles']), 422, '存在不支持的视图配置。');
        $config += ['search_fields' => [], 'filters' => [], 'max_limit' => AiToolRegistry::ERP_MAX_LIMIT];
        Validator::make($config, [
            'allowed_roles' => 'sometimes|array|list|max:50', 'allowed_roles.*' => 'required|string|distinct:strict|max:120',
            'fields' => 'required|array|list|min:1|max:20', 'fields.*' => 'required|string|distinct:strict',
            'search_fields' => 'array|list|max:20', 'search_fields.*' => 'required|string|distinct:strict',
            'filters' => 'array|list|max:20', 'filters.*' => 'array:field,operator,value',
            'filters.*.field' => 'required|string', 'filters.*.operator' => 'required|string|in:=,!=,in',
            'filters.*.value' => 'required', 'max_limit' => 'sometimes|integer|between:1,'.AiToolRegistry::ERP_MAX_LIMIT,
        ])->validate();
        foreach (array_merge($config['fields'], $config['search_fields'], array_column($config['filters'], 'field')) as $field) {
            abort_unless(in_array($field, $fields, true), 422, '字段不在当前实体白名单中。');
        }
        foreach ($config['filters'] as $filter) {
            $values = $filter['operator'] === 'in' ? $filter['value'] : [$filter['value']];
            abort_unless(is_array($values) && array_is_list($values) && count($values) >= 1 && count($values) <= 50, 422, 'in 条件须提供 1 至 50 个值。');
            foreach ($values as $value) {
                abort_unless(is_scalar($value) && mb_strlen((string) $value) <= 200, 422, '过滤值必须是短文本、数字或布尔值。');
            }
        }

        return $config;
    }

    /** 旧编辑器自动复制整组实体权限。只有明确提交开放范围时才存 allowed_roles，空数组也保留。 */
    public static function usesEntityAccess(array $config, array $permissions, array $definition): bool
    {
        return !isset($config['allowed_roles']) && (!$permissions || $permissions === $definition['required_permissions']);
    }

    /** 目录、签发与真实执行共用判断。传入的定义仅在本次目录构建或执行中复用。 */
    public function visibleFields(
        array $config, object $actor, array $actual, bool $super, ?array $definition = null,
        array $requiredPermissions = [], ?array $roles = null,
    ): array {
        $entity = $config['entity'] ?? null;
        if (!is_string($entity)) return [];
        $definition ??= $this->entityCatalog()[$entity] ?? null;
        if (!$definition) return [];
        if (!$super) {
            $allowedRoles = $config['allowed_roles'] ?? [];
            if (self::usesEntityAccess($config, $requiredPermissions, $definition)) {
                if (!array_intersect($actual, $definition['required_permissions'])) return [];
                if ($entity === 'customers' && !$this->customers->can($actor, 'sales.customer')) return [];
                if ($entity === 'opportunities' && !$this->customers->can($actor, 'crm.opportunity.view')) return [];
            } elseif ($allowedRoles || $requiredPermissions) {
                // 独立开放只替代实体的入口权限，不得伪造超管身份或把工具权限加入员工的实际权限。
                $roles ??= $allowedRoles ? $this->auth->roleCodes($actor) : [];
                if (!AiToolRegistry::matchesAccess($allowedRoles, $requiredPermissions, $roles, $actual)) return [];
            }
        }
        $fields = $config['fields'] ?? [];
        $search = $config['search_fields'] ?? [];
        $conditions = $config['filters'] ?? [];
        if (!is_array($fields) || !is_array($search) || !is_array($conditions)) return [];
        $filters = array_column($conditions, 'field');
        if (count($filters) !== count($conditions)) return [];
        foreach (array_merge($fields, $search, $filters) as $field) {
            if (!is_string($field) || !in_array($field, $definition['fields'], true)) return [];
        }
        if (!$super && !in_array('sales_order.amount.view', $actual, true)) {
            $hidden = $definition['amount_fields'] ?? [];
            // 金额即使不返回，也不能通过筛选结果条数反查金额。
            if (array_intersect($hidden, $search) || array_intersect($hidden, $filters)) return [];
            $fields = array_diff($fields, $hidden);
        }
        return array_values($fields);
    }

    public function runErpView(AiTool $tool, array $args, object $actor, array $permCodes): array
    {
        abort_unless((int) ($actor->legacy_id ?? 0) > 0 && empty($actor->deleted_at) && $this->auth->isActiveUser($actor), 403);
        [$config, $definition] = $this->validateView($tool->config_json ?? []);
        $entity = $config['entity'];
        $actual = array_intersect($this->auth->permissionCodes($actor), $permCodes);
        $super = $this->auth->isSuperAdmin($actor);
        $fields = $this->visibleFields($config, $actor, $actual, $super, $definition, $tool->required_permissions_json ?? []);
        abort_unless($fields, 403);
        if ($definition['is_builtin']) {
            $model = $this->queryFor($entity, $actor);
            $column = fn (string $field) => $model->qualifyColumn(self::COLUMN_MAP[$entity][$field] ?? $field);
            $projection = array_map(fn ($field) => $column($field).' as '.$field, $fields);
            $order = $model->qualifyColumn('id');
            $query = $model->toBase();
        } else {
            // 物理表、投影、隐式条件与排序均来自刚核验的定义。自定义视图不接受别名或表达式。
            $query = DB::table($definition['table_name']);
            if ($definition['soft_delete_column'] !== null) $query->whereNull($definition['soft_delete_column']);
            if (!$super && $definition['owner_column'] !== null) {
                $query->where($definition['owner_column'], (int) $actor->legacy_id);
            }
            $column = static fn (string $field) => $field;
            $projection = $fields;
            $order = $definition['default_order_column'];
        }
        foreach ($config['filters'] as $filter) {
            $name = $column($filter['field']);
            if ($filter['operator'] === 'in') {
                $query->whereIn($name, $filter['value']);
            } else {
                $query->where($name, $filter['operator'], $filter['value']);
            }
        }
        $keyword = trim($args['keyword'] ?? '');
        if ($keyword !== '') {
            abort_unless($config['search_fields'], 422, '此视图未设置搜索字段。');
            $like = '%'.addcslashes($keyword, '\\%_').'%';
            $query->where(function ($group) use ($config, $column, $like): void {
                foreach ($config['search_fields'] as $field) $group->orWhere($column($field), 'like', $like);
            });
        }
        // 旧 max_limit 仅作配置兼容。总数必须与明细共用全部权限、归属及搜索条件。
        $limit = min(AiToolRegistry::ERP_MAX_LIMIT, max(1, (int) ($args['limit'] ?? AiToolRegistry::ERP_DEFAULT_LIMIT)));
        $page = min(1000, max(1, (int) ($args['page'] ?? 1)));
        $total = (clone $query)->count();
        $query->orderByDesc($order);
        if (!$definition['is_builtin'] && $order !== 'id' && in_array('id', $fields, true)) {
            // 自定义排序列可能重复，仅用已授权的主键稳定跨页次序。
            $query->orderByDesc('id');
        }
        $rows = $query->forPage($page, $limit)->select($projection)->get();
        $hasMore = $page * $limit < $total;
        $labels = array_intersect_key((array) ($definition['field_labels'] ?? []), array_flip($fields));
        return [
            ...($labels ? ['field_labels' => $labels] : []),
            'items' => $rows->map(fn ($row) => (array) $row)->all(),
            'total' => $total, 'page' => $page, 'limit' => $limit,
            'has_more' => $hasMore, 'truncated' => $hasMore,
        ];
    }

    private function queryFor(string $entity, object $actor): Builder
    {
        switch ($entity) {
            case 'sales_orders':
                $query = SalesOrder::query();
                $this->orders->apply($query, $actor, true);
                return $query;
            case 'customers':
                // 看板入口会二次检查菜单权限。直接复用看板底层的可见范围，保留本人、部门、协作和代班隔离。
                $query = SalesCustomer::query();
                $this->customers->applyVisible($query, $actor);
                return $query;
            case 'opportunities':
                $query = CrmOpportunity::query();
                $this->opportunities->applyVisible($query, $actor);
                return $query;
            case 'work_orders':
                return MfgWorkOrder::query();
            case 'skus':
                return Sku::query()->where('status', 'enabled')->whereHas('product', fn ($q) => $q->where('status', 'enabled'));
            default:
                abort(422, '无效数据源。');
        }
    }

    public function validateHttp(array $config): array
    {
        $config += [
            'method' => 'GET', 'auth_type' => 'none', 'auth_header_name' => null, 'timeout_sec' => 15,
            'allow_private_network' => false, 'max_limit' => AiToolRegistry::HTTP_MAX_LIMIT, 'result_path' => null,
            'body_template' => ['keyword' => '{{keyword}}', 'limit' => '{{limit}}', 'page' => '{{page}}'],
        ];
        $rules = [
            'allowed_roles' => 'sometimes|array|list|max:50',
            'url' => 'required|string|max:500', 'method' => 'required|string|in:GET,POST',
            'auth_type' => 'required|in:none,bearer,header', 'auth_header_name' => 'nullable|string|max:80',
            'allow_private_network' => 'required|boolean', 'timeout_sec' => 'required|integer|between:1,60',
            'max_limit' => 'sometimes|integer|between:1,'.AiToolRegistry::HTTP_MAX_LIMIT, 'body_template' => 'required|array|max:40',
            'result_path' => ['nullable', 'string', 'max:180', 'regex:/\A[\w-]+(?:\.[\w-]+){0,9}\z/'],
        ];
        abort_if(array_diff(array_keys($config), array_keys($rules)), 422, '存在不支持的 HTTP 配置。');
        Validator::make($config, $rules + ['allowed_roles.*' => 'required|string|distinct:strict|max:120'])->validate();
        $config['allow_private_network'] = (bool) $config['allow_private_network'];
        $config['timeout_sec'] = (int) $config['timeout_sec'];
        $config['max_limit'] = (int) $config['max_limit'];
        if ($config['auth_type'] !== 'header') $config['auth_header_name'] = null;
        $this->http->validateAuth($config['auth_type'], $config['auth_header_name']);
        $this->http->validateEndpoint($config['url'], (bool) $config['allow_private_network']);
        $path = parse_url($config['url'], PHP_URL_PATH) ?: '/';
        // 不接受把普通写入端点标为“只读”的开关。POST 必须使用检索路径及结构化检索模板。
        if ($config['method'] === 'POST') {
            abort_unless(preg_match('~/(search|query|lookup|retrieve|list|find|_search)/?$~iD', $path)
                && str_contains(json_encode($config['body_template'], JSON_THROW_ON_ERROR), '{{keyword}}'), 422, 'POST 仅允许带关键词的检索接口。');
        }
        abort_if(array_is_list($config['body_template']) || strlen(json_encode($config['body_template'], JSON_THROW_ON_ERROR)) > 16384, 422, '请填写有效的 JSON 对象模板。');
        $this->render($config['body_template'], '', 1, 1);

        return $config;
    }

    private function render(array $template, string $keyword, int $limit, int $page, int $depth = 0): array
    {
        abort_if($depth > 8, 422, '模板嵌套过深。');
        $rendered = [];
        foreach ($template as $key => $value) {
            abort_if(!preg_match('/\A[a-zA-Z0-9_.-]{1,80}\z/', (string) $key)
                || preg_match('/token|secret|api.?key|authorization|password|cookie|_method|^method$|^sql$|^mutation$/i', (string) $key), 422, '模板不得包含认证、方法覆盖或执行指令。');
            // 仅替换解码后的叶子值，禁止替换 URL、键名或拼接 JSON。单独的分页占位符保留整数类型。
            if (is_array($value)) {
                $value = $this->render($value, $keyword, $limit, $page, $depth + 1);
            } elseif (is_string($value)) {
                $value = match ($value) {
                    '{{limit}}' => $limit,
                    '{{page}}' => $page,
                    default => strtr($value, ['{{keyword}}' => $keyword, '{{limit}}' => (string) $limit, '{{page}}' => (string) $page]),
                };
            }
            $rendered[$key] = $value;
        }
        return $rendered;
    }

    public function runHttpReadonly(AiTool $tool, array $args, object $actor): array
    {
        $config = $this->validateHttp($tool->config_json ?? []);
        $limit = min(AiToolRegistry::HTTP_MAX_LIMIT, max(1, (int) ($args['limit'] ?? AiToolRegistry::HTTP_DEFAULT_LIMIT)));
        $page = min(1000, max(1, (int) ($args['page'] ?? 1)));
        $template = json_encode($config['body_template'], JSON_THROW_ON_ERROR);
        $remotePaging = str_contains($template, '{{page}}');
        // 旧检索模板只有 top_n / limit，没有页码。第 N 页必须重取前 N 页后再切片，仍受单次上限约束。
        $prefixPaging = !$remotePaging && str_contains($template, '{{limit}}');
        $requestLimit = $prefixPaging ? min($page * $limit, AiToolRegistry::HTTP_MAX_LIMIT) : $limit;
        $keyword = trim($args['keyword'] ?? '');
        $headers = [];
        if ($config['url'] === self::LEXIANG_URL) {
            abort_unless($keyword !== '' && preg_match('/\A[\x21-\x7e]{1,128}\z/', (string) ($actor->username ?? '')), 422, '乐享检索需要关键词和有效的员工帐号。');
            $headers = ['x-staff-id' => $actor->username];
        }
        $response = $this->http->request(
            $config['method'], $config['url'], $this->render($config['body_template'], $keyword, $requestLimit, $page),
            (bool) $config['allow_private_network'], (int) $config['timeout_sec'],
            $config['auth_type'], $config['auth_header_name'], $tool->encrypted_secrets, $headers
        );
        abort_unless($response->successful(), 502);
        // 必须先脱敏整包，再选路径。否则 result_path=…cost 会使数值丢失字段名并逃过脱敏。
        $data = $this->output->sanitize(json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR));
        $remoteTotal = $remoteHasMore = null;
        if ($config['result_path'] !== null && $config['result_path'] !== '') {
            foreach (explode('.', $config['result_path']) as $part) {
                abort_unless(is_array($data) && array_key_exists($part, $data), 502);
                if (is_int($data['total'] ?? null) && $data['total'] >= 0) $remoteTotal = $data['total'];
                if (is_bool($data['has_more'] ?? null)) $remoteHasMore = $data['has_more'];
                $data = $data[$part];
            }
        }
        $items = is_array($data) && array_is_list($data) ? $data : [$data];
        // 未声明 page 的旧模板只能在本次返回的集合内切页。上游已分页时不可再次按页偏移。
        $count = count($items);
        $offset = $remotePaging ? 0 : ($page - 1) * $limit;
        $truncated = $count > $offset + $limit;
        // 无总数时满页允许再试一页；未提供分页参数或已取到上限时，只能在已收到的集合内继续翻页。
        $full = $count === $requestLimit;
        $mayHaveMore = $remoteHasMore ?? ($remoteTotal !== null
            ? ($remotePaging ? $page * $limit : $count) < $remoteTotal : $full);
        $canExtend = $remotePaging || ($prefixPaging && $full && $requestLimit < AiToolRegistry::HTTP_MAX_LIMIT);
        $limited = !$canExtend && $mayHaveMore;
        return [
            'items' => array_slice($items, $offset, $limit),
            'total' => $canExtend ? ($remoteTotal ?? $count) : $count, 'page' => $page, 'limit' => $limit,
            'has_more' => $truncated || ($canExtend && $mayHaveMore), 'truncated' => $truncated || $limited,
            ...($limited ? ['note' => '当前模板仅能翻阅已返回的 '.$count.' 条记录。如需更多，请配置支持 {{page}} 的上游接口。'] : []),
        ];
    }

    public function runMcpRemote(AiTool $tool, array $args): array
    {
        $connector = AiConnector::query()->where('status', 'enabled')->find($tool->connector_id);
        abort_unless($connector && in_array($tool->remote_tool_name, $connector->enabled_tools_json ?? [], true), 403);
        return $this->connectors->callTool($connector, $tool->remote_tool_name, $args);
    }
}
