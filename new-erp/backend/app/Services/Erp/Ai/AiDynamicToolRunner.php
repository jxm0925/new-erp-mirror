<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{AiConnector, AiDataSource, AiTool, MfgWorkOrder, SalesOrder, Sku};
use App\Services\Erp\{AuthContextService, MasterDataAccessService, SalesOrderVisibilityService};
use App\Services\Erp\Crm\CrmDashboardScopeService;
use App\Services\Erp\Manufacturing\WorkOrderReadAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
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
        private readonly CrmDashboardScopeService $crm,
        private readonly SalesOrderVisibilityService $orders,
        private readonly WorkOrderReadAccessService $workOrders,
        private readonly MasterDataAccessService $master,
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
        abort_if(array_diff(array_keys($config), ['entity', 'fields', 'search_fields', 'filters', 'max_limit']), 422, '存在不支持的视图配置。');
        $config += ['search_fields' => [], 'filters' => [], 'max_limit' => 15];
        Validator::make($config, [
            'fields' => 'required|array|list|min:1|max:20', 'fields.*' => 'required|string|distinct:strict',
            'search_fields' => 'array|list|max:20', 'search_fields.*' => 'required|string|distinct:strict',
            'filters' => 'array|list|max:20', 'filters.*' => 'array:field,operator,value',
            'filters.*.field' => 'required|string', 'filters.*.operator' => 'required|string|in:=,!=,in',
            'filters.*.value' => 'required', 'max_limit' => 'integer|between:1,15',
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

    /** 目录、签发与真实执行共用判断。传入的定义仅在本次目录构建或执行中复用。 */
    public function visibleFields(array $config, object $actor, array $actual, bool $super, ?array $definition = null): array
    {
        $entity = $config['entity'] ?? null;
        if (!is_string($entity)) return [];
        $definition ??= $this->entityCatalog()[$entity] ?? null;
        if (!$definition || (!$super && !array_intersect($actual, $definition['required_permissions']))) return [];
        if (in_array($entity, ['customers', 'opportunities'], true) && !$this->crm->abilities($actor)[$entity]) return [];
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
        $fields = $this->visibleFields($config, $actor, $actual, $super, $definition);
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
        $limit = min((int) $config['max_limit'], max(1, (int) ($args['limit'] ?? 10)), 15);
        $rows = $query->orderByDesc($order)->limit($limit)->select($projection)->get();
        return ['items' => $rows->map(fn ($row) => (array) $row)->all()];
    }

    private function queryFor(string $entity, object $actor): Builder
    {
        switch ($entity) {
            case 'sales_orders':
                $query = SalesOrder::query();
                $this->orders->apply($query, $actor, true);
                return $query;
            case 'customers':
                return $this->crm->customers($actor) ?? abort(403);
            case 'opportunities':
                return $this->crm->opportunities($actor) ?? abort(403);
            case 'work_orders':
                $this->workOrders->assertView($actor, true);
                return MfgWorkOrder::query();
            case 'skus':
                // 与内置 SKU 工具共用主数据选择权限。只传已认证员工，不转发入向 PAT。
                $request = Request::create('/');
                $request->setUserResolver(fn () => (object) ['source_user_id' => (int) $actor->legacy_id]);
                $this->master->authorizeRead($request, 'skus');
                return Sku::query()->where('status', 'enabled')->whereHas('product', fn ($q) => $q->where('status', 'enabled'));
            default:
                abort(422, '无效数据源。');
        }
    }

    public function validateHttp(array $config): array
    {
        $config += [
            'method' => 'GET', 'auth_type' => 'none', 'auth_header_name' => null, 'timeout_sec' => 15,
            'allow_private_network' => false, 'max_limit' => 15, 'result_path' => null,
            'body_template' => ['keyword' => '{{keyword}}', 'limit' => '{{limit}}'],
        ];
        $rules = [
            'url' => 'required|string|max:500', 'method' => 'required|string|in:GET,POST',
            'auth_type' => 'required|in:none,bearer,header', 'auth_header_name' => 'nullable|string|max:80',
            'allow_private_network' => 'required|boolean', 'timeout_sec' => 'required|integer|between:1,60',
            'max_limit' => 'required|integer|between:1,15', 'body_template' => 'required|array|max:40',
            'result_path' => ['nullable', 'string', 'max:180', 'regex:/\A[\w-]+(?:\.[\w-]+){0,9}\z/'],
        ];
        abort_if(array_diff(array_keys($config), array_keys($rules)), 422, '存在不支持的 HTTP 配置。');
        Validator::make($config, $rules)->validate();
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
        $this->render($config['body_template'], '', 1);

        return $config;
    }

    private function render(array $template, string $keyword, int $limit, int $depth = 0): array
    {
        abort_if($depth > 8, 422, '模板嵌套过深。');
        $rendered = [];
        foreach ($template as $key => $value) {
            abort_if(!preg_match('/\A[a-zA-Z0-9_.-]{1,80}\z/', (string) $key)
                || preg_match('/token|secret|api.?key|authorization|password|cookie|_method|^method$|^sql$|^mutation$/i', (string) $key), 422, '模板不得包含认证、方法覆盖或执行指令。');
            // 在解码后的叶子值替换，禁止替换 URL、键名或拼接 JSON。单独的 limit 保留整数类型。
            if (is_array($value)) {
                $value = $this->render($value, $keyword, $limit, $depth + 1);
            } elseif (is_string($value)) {
                $value = $value === '{{limit}}' ? $limit : strtr($value, ['{{keyword}}' => $keyword, '{{limit}}' => (string) $limit]);
            }
            $rendered[$key] = $value;
        }
        return $rendered;
    }

    public function runHttpReadonly(AiTool $tool, array $args, object $actor): array
    {
        $config = $this->validateHttp($tool->config_json ?? []);
        $limit = min((int) $config['max_limit'], max(1, (int) ($args['limit'] ?? 10)), 15);
        $keyword = trim($args['keyword'] ?? '');
        $headers = [];
        if ($config['url'] === self::LEXIANG_URL) {
            abort_unless($keyword !== '' && preg_match('/\A[\x21-\x7e]{1,128}\z/', (string) ($actor->username ?? '')), 422, '乐享检索需要关键词和有效的员工帐号。');
            $headers = ['x-staff-id' => $actor->username];
        }
        $response = $this->http->request(
            $config['method'], $config['url'], $this->render($config['body_template'], $keyword, $limit),
            (bool) $config['allow_private_network'], (int) $config['timeout_sec'],
            $config['auth_type'], $config['auth_header_name'], $tool->encrypted_secrets, $headers
        );
        abort_unless($response->successful(), 502);
        // 必须先脱敏整包，再选路径。否则 result_path=…cost 会使数值丢失字段名并逃过脱敏。
        $data = $this->output->sanitize(json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR));
        if ($config['result_path'] !== null && $config['result_path'] !== '') {
            foreach (explode('.', $config['result_path']) as $part) {
                abort_unless(is_array($data) && array_key_exists($part, $data), 502);
                $data = $data[$part];
            }
        }
        $items = is_array($data) && array_is_list($data) ? $data : [$data];
        return ['items' => array_slice($items, 0, $limit), 'truncated' => count($items) > $limit];
    }

    public function runMcpRemote(AiTool $tool, array $args): array
    {
        $connector = AiConnector::query()->where('status', 'enabled')->find($tool->connector_id);
        abort_unless($connector && in_array($tool->remote_tool_name, $connector->enabled_tools_json ?? [], true), 403);
        return $this->connectors->callTool($connector, $tool->remote_tool_name, $args);
    }
}
