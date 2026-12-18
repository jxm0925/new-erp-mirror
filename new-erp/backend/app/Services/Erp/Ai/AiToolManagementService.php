<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\AiTool;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\{DB, Schema, Validator};

final class AiToolManagementService
{
    private const CUSTOM = ['erp_view', 'http_readonly', 'dify_kb'];
    private const SOURCES = [...self::CUSTOM, 'mcp_remote'];
    private const EXCLUDED_PERMISSIONS = [
        'ai.cost.analyze', 'ai.mcp.token.manage', 'inventory.amount.view',
        'system.third_party_service', 'system.third_party_service.view', 'system.third_party_service.manage',
    ];
    private const ACCESS_RULES = [
        'allowed_roles' => 'sometimes|array|list|max:50',
        'allowed_roles.*' => 'required|string|distinct:strict|max:120',
        'required_permissions' => 'sometimes|array|list|max:50',
        'required_permissions.*' => 'required|string|distinct:strict|max:120',
    ];

    public function __construct(
        private readonly AiToolAccess $access,
        private readonly AiToolRegistry $registry,
        private readonly AiDynamicToolRunner $runner,
        private readonly AiDifyKnowledgeService $dify,
        private readonly AiOutboundHttp $http,
        private readonly AiToolAudit $audit,
    ) {}

    public function listTools(array $filters, object $actor): array
    {
        $this->access->assertManageTools($actor);
        $filters = Validator::make($filters, [
            'page' => 'sometimes|integer|min:1|max:10000000', 'per_page' => 'sometimes|integer|between:1,100',
            'keyword' => 'nullable|string|max:160', 'source_type' => 'nullable|in:builtin,'.implode(',', self::SOURCES),
            'security_level' => 'nullable|in:L1,L2,L3', 'enabled' => 'nullable|boolean', 'allow_external_mcp' => 'nullable|boolean',
        ])->validate();
        $page = (int) ($filters['page'] ?? 1);
        $size = (int) ($filters['per_page'] ?? 10);
        $offset = ($page - 1) * $size;
        $keyword = trim($filters['keyword'] ?? '');
        $builtins = $this->registry->builtinOverrides();
        $reserved = array_keys($builtins);
        if (!$this->access->canAnalyzeCost($actor)) {
            // 先过滤再做计数、搜索与分页，工具管理员也无法从总数或翻页偏移看到隐藏工具。
            $builtins = array_filter($builtins, static fn ($tool) => in_array($tool['security_level'], ['L1', 'L2'], true));
        }
        $kpi = [
            'enabled_count' => count(array_filter($builtins, fn ($t) => $t['enabled'])),
            'builtin_count' => count($builtins), 'custom_count' => 0,
            'external_count' => count(array_filter($builtins, fn ($t) => $t['enabled'] && $t['allow_external_mcp'])),
        ];
        $conditions = array_filter(array_intersect_key($filters, array_flip(['source_type', 'security_level', 'enabled', 'allow_external_mcp'])),
            fn ($value) => $value !== null && $value !== '');
        $matching = array_filter($builtins, function ($tool) use ($keyword, $conditions) {
            foreach ($conditions as $key => $value) {
                if (is_bool($tool[$key]) ? $tool[$key] !== (bool) $value : $tool[$key] !== $value) return false;
            }
            return $keyword === '' || mb_stripos($tool['code'].' '.$tool['name'].' '.$tool['description'], $keyword) !== false;
        });
        $total = count($matching);
        $items = array_map($this->builtinDetail(...), array_slice(array_values($matching), $offset, $size));
        if (Schema::hasTable('erp_ai_tools')) {
            // 前段是内置目录与覆盖行的并集。按筛选后的内置数量校正数据库偏移，不把所有自定义配置加载到内存。
            $query = AiTool::query()->whereIn('source_type', self::SOURCES)->whereIn('security_level', ['L1', 'L2'])
                ->whereNotIn('code', $reserved);
            // 管理列表含完整投影和筛选配置，普通工具管理员不能从此处反查自定义白名单。
            if (!$this->access->canManageDataSources($actor)) {
                $query->where(fn ($q) => $q->where('source_type', '!=', 'erp_view')
                    ->orWhereIn('config_json->entity', array_keys(AiDynamicToolRunner::builtinEntities())));
            }
            $kpi['custom_count'] = (clone $query)->count();
            $enabled = (clone $query)->where('enabled', true);
            $kpi['enabled_count'] += $enabled->count();
            $kpi['external_count'] += $enabled->where('allow_external_mcp', true)->where('source_type', '!=', 'mcp_remote')->count();
            foreach ($conditions as $key => $value) $query->where($key, $value);
            if ($keyword !== '') {
                $like = '%'.addcslashes($keyword, '\\%_').'%';
                $query->where(fn ($q) => $q->where('code', 'like', $like)->orWhere('name', 'like', $like)->orWhere('description', 'like', $like));
            }
            $count = (clone $query)->count();
            if ($count && count($items) < $size) {
                $rows = $query->orderBy('sort_order')->orderBy('id')->offset(max(0, $offset - $total))->limit($size - count($items))->get();
                foreach ($rows as $row) $items[] = $this->customDetail($row);
            }
            $total += $count;
        }
        return ['items' => $items, 'page' => $page, 'per_page' => $size, 'total' => $total, 'kpi' => $kpi];
    }

    public function listAssignablePermissions(array $filters, object $actor): array
    {
        $this->access->assertManageTools($actor);
        $data = Validator::make($filters, [
            'page' => 'sometimes|integer|between:1,10000000', 'per_page' => 'sometimes|integer|between:1,100',
            'keyword' => 'nullable|string|max:160',
        ])->validate();
        $page = (int) ($data['page'] ?? 1);
        $size = (int) ($data['per_page'] ?? 10);
        $keyword = trim($data['keyword'] ?? '');
        $query = $this->assignablePermissions();
        if ($keyword !== '') {
            $like = '%'.addcslashes($keyword, '\\%_').'%';
            $query->where(fn ($q) => $q->where('code', 'like', $like)->orWhere('name', 'like', $like));
        }
        $total = $query->count();
        $items = $query->orderBy('code')->forPage($page, $size)->get(['code', 'name'])->map(fn ($row) => [
            'code' => $row->code, 'name' => $row->name, 'module' => explode('.', $row->code, 2)[0],
        ])->all();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $size];
    }

    public function listDifyDatasets(array $input, object $actor): array
    {
        $this->access->assertManageTools($actor);
        $rules = [
            'base_url' => 'required|string|max:500',
            'allow_private_network' => 'sometimes|boolean',
            'timeout_sec' => 'sometimes|integer|between:5,60',
            'token' => 'nullable|string|max:4096',
            'tool_id' => 'nullable|integer|min:1',
        ];
        abort_if(array_diff_key($input, $rules), 422, '存在不支持的 Dify 知识库列表参数。');
        $data = Validator::make($input, $rules)->validate();
        $baseUrl = rtrim($data['base_url'], '/');
        $allowPrivate = (bool) ($data['allow_private_network'] ?? true);
        $timeoutSec = (int) ($data['timeout_sec'] ?? 20);
        $token = $data['token'] ?? '';
        $encryptedSecrets = null;
        if (filled($token) && $token !== '********') {
            $encryptedSecrets = $this->http->encryptSecret($token, 'bearer');
        } elseif (isset($data['tool_id'])) {
            $this->requireTable();
            $tool = AiTool::query()->where('source_type', 'dify_kb')
                ->find((int) $data['tool_id'], ['config_json', 'encrypted_secrets']);
            if ($tool) {
                $this->assertAuthScope($tool, true, ['base_url' => $baseUrl, 'allow_private_network' => $allowPrivate]);
                $encryptedSecrets = $tool->encrypted_secrets;
            }
        }
        abort_unless(filled($encryptedSecrets), 422, '请先填写 Dify 知识库 API Key。');

        return $this->dify->listWorkspaceDatasets($baseUrl, $allowPrivate, $timeoutSec, $encryptedSecrets);
    }

    private function assignablePermissions(): Builder
    {
        return DB::table('erp_rbac_permissions')->where('enabled', true)->whereNotIn('code', self::EXCLUDED_PERMISSIONS);
    }

    private function enabledRoles(): Builder
    {
        return DB::table('erp_rbac_roles')->where('enabled', true);
    }

    private function assertAssignable(array $roles, array $permissions): void
    {
        if ($roles) {
            $real = $this->enabledRoles()->whereIn('code', $roles)->pluck('code')->all();
            abort_if(array_diff($roles, $real), 422, '所选角色不存在或已停用。');
        }
        if ($permissions) {
            $real = $this->assignablePermissions()->whereIn('code', $permissions)->pluck('code')->all();
            abort_if(array_diff($permissions, $real), 422, '所选权限不存在、已停用或禁止用于 AI 工具。');
        }
    }

    public function meta(object $actor): array
    {
        $this->access->assertManageTools($actor);
        $manageSources = $this->access->canManageDataSources($actor);
        $canAnalyzeCost = $this->access->canAnalyzeCost($actor);
        return [
            'entities' => $manageSources ? $this->runner->entityCatalog() : AiDynamicToolRunner::builtinEntities(),
            'roles' => $this->enabledRoles()->orderBy('id')->get(['code', 'name'])->all(),
            'operators' => ['=', '!=', 'in'],
            'security_levels' => $canAnalyzeCost ? ['L1', 'L2', 'L3'] : ['L1', 'L2'], 'max_limit' => AiToolRegistry::ERP_MAX_LIMIT,
            'permissions' => ['tools_manage' => true, 'token_manage' => $this->access->canManageTokens($actor),
                'data_sources_manage' => $manageSources, 'cost_analyze' => $canAnalyzeCost],
            'http_templates' => [
                ['name' => '通用 GET 检索', 'config' => ['url' => '', 'method' => 'GET', 'auth_type' => 'none',
                    'body_template' => ['keyword' => '{{keyword}}', 'limit' => '{{limit}}', 'page' => '{{page}}'], 'result_path' => 'data.list']],
                ['name' => '腾讯乐享 AI 检索', 'config' => ['url' => AiDynamicToolRunner::LEXIANG_URL, 'method' => 'POST', 'auth_type' => 'bearer',
                    'body_template' => ['query' => '{{keyword}}', 'top_n' => '{{limit}}'], 'result_path' => 'data.list']],
            ],
        ];
    }

    public function updateBuiltin(string $code, array $input, object $actor): array
    {
        $this->access->assertManageTools($actor);
        $default = $this->registry->builtins()[$code] ?? null;
        abort_unless($default && ($default['security_level'] !== 'L3' || $this->access->canAnalyzeCost($actor)), 404, '内置工具不存在。');
        $data = Validator::make($input, [
            'name' => 'sometimes|required|string|max:100', 'description' => 'nullable|string|max:600',
            'enabled' => 'sometimes|boolean', 'allow_external_mcp' => 'sometimes|boolean',
            'max_limit' => 'sometimes|integer|between:1,'.AiToolRegistry::ERP_MAX_LIMIT, 'reset_default' => 'sometimes|boolean',
            'business_version' => 'sometimes|integer|min:0', 'security_level' => 'prohibited',
            ...self::ACCESS_RULES,
        ])->validate();
        if ($default['security_level'] === 'L3') {
            abort_if(!empty($data['allow_external_mcp']) || !empty($data['allowed_roles'])
                || ($data['required_permissions'] ?? $default['required_permissions']) !== $default['required_permissions']
                || (int) ($data['max_limit'] ?? $default['max_limit']) !== $default['max_limit'],
                422, 'L3 成本工具禁止对外开放，权限和查询上限固定。');
            // 编辑器可能回传系统权限，此权限不能写进支持角色并集的普通自定义授权。
            unset($data['required_permissions'], $data['allowed_roles']);
        }
        $this->requireTable();
        DB::transaction(function () use ($actor, $code, $default, $data) {
            $tool = AiTool::withTrashed()->where('code', $code)->lockForUpdate()->first();
            abort_if($tool && ($tool->trashed() || $tool->source_type !== 'builtin'), 409, '工具编码冲突。');
            $reset = !empty($data['reset_default']);
            if (!$tool && $reset) return;
            $base = $reset || !$tool ? $default : $this->registry->builtinOverrides()[$code];
            $values = $reset ? $default : array_replace($base, $data);
            abort_if($code === 'erp.dingtalk.attendance' && $values['allow_external_mcp'], 422, '考勤工具禁止对外开放。');
            $config = ['max_limit' => (int) $values['max_limit']];
            // 仅改名称、开关时不能丢掉原范围，也不能把系统默认冻结成自定义授权。
            if (!$reset && (isset($data['allowed_roles']) || isset($data['required_permissions']) || $base['access_custom'])) {
                $this->assertAssignable($data['allowed_roles'] ?? [], $data['required_permissions'] ?? []);
                $config['access_custom'] = true;
            }
            $config['allowed_roles'] = $values['allowed_roles'];
            $tool ??= new AiTool(['code' => $code, 'source_type' => 'builtin']);
            $tool->fill([
                'name' => $values['name'], 'description' => $values['description'] ?? '',
                'enabled' => (bool) $values['enabled'], 'allow_external_mcp' => (bool) $values['allow_external_mcp'],
                'config_json' => $config, 'security_level' => $default['security_level'],
                'required_permissions_json' => $values['required_permissions'],
            ]);
            // 重试相同内容不递增版本。恢复默认也保留覆盖行及版本，避免旧页面继续覆盖新配置。
            if ($tool->exists && !$tool->isDirty()) return;
            if (isset($data['business_version'])) $this->checkVersion($tool, (int) $data['business_version']);
            $this->save($tool, $actor, $reset ? 'reset' : 'configure');
        }, 3);
        return $this->builtinDetail($this->registry->builtinOverrides()[$code]);
    }

    public function createCustom(array $input, object $actor): array
    {
        $this->access->assertManageTools($actor);
        $this->requireTable();
        try {
            return DB::transaction(function () use ($input, $actor) {
                $tool = new AiTool();
                $this->fillCustom($tool, $input, $actor);
                $name = str_replace('.', '_', $tool->code);
                $codes = AiTool::withTrashed()->whereIn('source_type', self::CUSTOM)->pluck('code')->all();
                foreach (array_merge(array_keys($this->registry->builtins()), $codes) as $code) {
                    abort_if(str_replace('.', '_', $code) === $name, 409, '工具编码或 MCP 名称已存在。');
                }
                $this->save($tool, $actor, 'create');
                return $this->customDetail($tool);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, '工具编码已被占用。');
        }
    }

    public function updateCustom(int $id, array $input, object $actor): array
    {
        $this->access->assertManageTools($actor);
        $version = Validator::make($input, ['business_version' => 'required|integer|min:1'])->validate();
        return DB::transaction(function () use ($id, $input, $actor, $version) {
            $tool = $this->lockCustom($id, (int) $version['business_version'], $actor, includeRemote: true);
            // 数据源、列或绑定权限失效时仍允许单独停用。重新启用或修改配置均需完整校验。
            if ($tool->source_type === 'mcp_remote') {
                $this->fillRemoteAccess($tool, $input);
            } elseif (!array_diff(array_keys($input), ['enabled', 'business_version'])
                && in_array($input['enabled'] ?? null, [false, 0, '0'], true)) {
                $tool->enabled = false;
            } else {
                $this->fillCustom($tool, $input, $actor);
            }
            $this->save($tool, $actor, 'update');
            return $this->customDetail($tool);
        }, 3);
    }

    public function deleteCustom(int $id, int $businessVersion, object $actor): array
    {
        $this->access->assertManageTools($actor);
        return DB::transaction(function () use ($id, $businessVersion, $actor) {
            $tool = $this->lockCustom($id, $businessVersion, $actor);
            $tool->enabled = false;
            $tool->allow_external_mcp = false;
            $tool->encrypted_secrets = null;
            $tool->secret_masks_json = null;
            $tool->deleted_at = now();
            $this->save($tool, $actor, 'delete');
            return ['id' => $id, 'deleted' => true];
        }, 3);
    }

    public function testTool(string $code, array $arguments, object $actor, array $permCodes, ?string $ip): array
    {
        $this->access->assertManageTools($actor);
        $costTool = in_array($code, AiToolRegistry::COST_TOOLS, true);
        if ($costTool) {
            abort_unless(in_array('ai.cost.analyze', $permCodes, true) && $this->access->canAnalyzeCost($actor), 403, '当前账号无权试跑该工具。');
        }
        $result = $this->registry->execute($code, $arguments, $actor, $permCodes, $costTool ? 'L3' : 'L2');
        $trace = $result['trace_summary'];
        $data = json_decode($result['payload_for_llm'], false, 128, JSON_THROW_ON_ERROR);
        $status = $trace['ok'] ? 'ok' : ($trace['denied'] ? 'denied' : 'failed');
        $this->audit->record('tool_test', $status, $actor, null, $ip, $trace['ms'],
            $trace['tool'] === 'unknown' ? null : $code, $data->error ?? null, $costTool ? 'L3' : $trace['security_level']);
        return ['ok' => $trace['ok'], 'latency_ms' => $trace['ms'], 'status' => $status, 'result' => $data];
    }

    /** 远程工具仅在此维护本地授权，启停、描述和参数仍由连接器的只读目录管理。 */
    private function fillRemoteAccess(AiTool $tool, array $input): void
    {
        abort_if(array_diff(array_keys($input), ['business_version', 'allowed_roles', 'required_permissions']),
            422, '远程 MCP 工具仅可修改开放范围。');
        $data = Validator::make($input, self::ACCESS_RULES)->validate();
        abort_unless($data, 422, '请提交工具开放范围。');
        $this->assertAssignable($data['allowed_roles'] ?? [], $data['required_permissions'] ?? []);
        if (isset($data['allowed_roles'])) {
            $tool->config_json = array_replace($tool->config_json ?? [], ['allowed_roles' => $data['allowed_roles']]);
        }
        if (isset($data['required_permissions'])) $tool->required_permissions_json = $data['required_permissions'];
    }

    private function fillCustom(AiTool $tool, array $input, object $actor): void
    {
        // 兼容编辑器回传完整 config。嵌套角色也须走同一校验，显式提交的顶层空数组表示清空。
        if (is_array($input['config'] ?? null) && array_key_exists('allowed_roles', $input['config'])) {
            $input += ['allowed_roles' => $input['config']['allowed_roles']];
        }
        $data = Validator::make($input, [
            'code' => [$tool->exists ? 'sometimes' : 'required', 'string', 'max:80', 'regex:/\A[a-z][a-z0-9_-]*(?:\.[a-z0-9_-]+)*\z/'],
            'source_type' => ($tool->exists ? 'sometimes' : 'required').'|in:'.implode(',', self::CUSTOM),
            'name' => ($tool->exists ? 'sometimes|' : '').'required|string|max:100', 'description' => 'nullable|string|max:600',
            'security_level' => 'sometimes|string|in:L1,L2',
            ...self::ACCESS_RULES,
            'enabled' => 'sometimes|boolean', 'allow_external_mcp' => 'sometimes|boolean', 'sort_order' => 'sometimes|integer|between:0,4294967295',
            'config' => ($tool->exists ? 'sometimes' : 'required').'|array', 'secrets' => 'nullable|array:token',
            'secrets.token' => 'nullable|string|max:4096',
        ])->validate();
        if ($tool->exists) {
            // 编码可能已被智能体和在用密钥引用，换来源或改名须另建，防止旧授权被移交。
            abort_if(($data['code'] ?? $tool->code) !== $tool->code || ($data['source_type'] ?? $tool->source_type) !== $tool->source_type,
                422, '工具编码与类型不可修改。');
        }
        $source = $data['source_type'] ?? $tool->source_type;
        $code = $data['code'] ?? $tool->code;
        abort_if(preg_match('/^ext[._]/', $code), 422, 'ext 前缀保留给 MCP 连接器。');
        $previous = $tool->config_json ?? [];
        $changes = $data['config'] ?? [];
        // 新旧客户端可能只提交一种 ID。改选时不合并历史 ID，清空选择也必须明确传 all 才能扩大到整个工作区。
        if ($source === 'dify_kb' && $tool->exists && (array_key_exists('dataset_ids', $changes) || array_key_exists('dataset_id', $changes))) {
            unset($previous['dataset_ids'], $previous['dataset_id']);
            $previous['dataset_scope'] = 'selected';
        }
        $config = array_replace($previous, $changes);
        $submitted = isset($data['allowed_roles']) || isset($data['required_permissions']);
        $permissions = $tool->required_permissions_json ?? [];
        if ($source === 'erp_view') {
            abort_if(filled($data['secrets']['token'] ?? null), 422, 'ERP 视图不需要认证密钥。');
            $this->assertViewManagement($config, $actor);
            [$config, $entity] = $this->runner->validateView($config, forSave: true);
            // 换源不得把旧授权自动交给新实体。首次自定义时也不能把系统填充的权限带进角色并集。
            if (($previous['entity'] ?? null) !== $config['entity']
                || AiDynamicToolRunner::usesEntityAccess($previous, $permissions, $entity)) {
                unset($config['allowed_roles']);
                $permissions = $submitted ? [] : $entity['required_permissions'];
            }
        }
        if ($submitted) {
            $config['allowed_roles'] = $data['allowed_roles'] ?? $config['allowed_roles'] ?? [];
            $permissions = $data['required_permissions'] ?? $permissions;
        }
        $this->assertAssignable($config['allowed_roles'] ?? [], $permissions);
        if ($source !== 'erp_view') {
            abort_if($source === 'dify_kb' && !$permissions && empty($config['allowed_roles']), 422, '知识库工具请至少选择一个角色或一项 ERP 权限。');
            $config = $source === 'dify_kb' ? $this->dify->validateConfig($config) : $this->runner->validateHttp($config);
            $this->setAuth($tool, $source, $config, $data['secrets']['token'] ?? null);
        }
        $tool->fill([
            'code' => $code, 'source_type' => $source, 'name' => $data['name'] ?? $tool->name,
            'description' => array_key_exists('description', $data) ? ($data['description'] ?? '') : ($tool->description ?? ''),
            'security_level' => $data['security_level'] ?? $tool->security_level ?? 'L2',
            'required_permissions_json' => $permissions, 'config_json' => $config,
            'parameters_schema_json' => $this->registry->searchSchema($source, $config),
            'allow_external_mcp' => (bool) ($data['allow_external_mcp'] ?? $tool->allow_external_mcp ?? false),
            'enabled' => (bool) ($data['enabled'] ?? $tool->enabled ?? true),
            'sort_order' => (int) ($data['sort_order'] ?? $tool->sort_order ?? 100),
        ]);
    }

    private function setAuth(AiTool $tool, string $source, array $config, ?string $token): void
    {
        $dify = $source === 'dify_kb';
        $authType = $dify ? 'bearer' : $config['auth_type'];
        if ($authType === 'none') {
            abort_if(filled($token), 422, '请先选择认证方式。');
            $tool->encrypted_secrets = null;
            $tool->secret_masks_json = null;
            return;
        }
        // 编辑器回传掩码时不能把它当作新提供的 Dataset API Key。
        if ($dify && $token === '********') $token = null;
        if (filled($token)) {
            $tool->encrypted_secrets = $this->http->encryptSecret($token, $authType);
            $tool->secret_masks_json = ['token' => '********'];
            return;
        }
        abort_unless($tool->encrypted_secrets, 422, '请提供认证密钥。');
        $this->assertAuthScope($tool, $dify, $config);
    }

    private function assertAuthScope(AiTool $tool, bool $dify, array $config): void
    {
        // Dify 密钥属于工作区。预览和保存共用同一边界，防止借已存密钥请求其他地址或放开内网。
        $scope = $dify ? ['base_url', 'allow_private_network']
            : ['url', 'auth_type', 'auth_header_name', 'allow_private_network'];
        foreach ($scope as $key) {
            abort_if(($tool->config_json[$key] ?? null) !== $config[$key], 422,
                $dify ? '认证范围已变更，请重新填写 Dify 知识库 API Key。' : '认证范围已变更，请重新提供密钥。');
        }
    }

    private function requireTable(): void
    {
        abort_unless(Schema::hasTable('erp_ai_tools'), 503, 'AI 工具表尚未就绪。');
    }

    private function assertViewManagement(array $config, object $actor): void
    {
        $entity = $config['entity'] ?? null;
        if (!is_string($entity) || !isset(AiDynamicToolRunner::builtinEntities()[$entity])) {
            $this->access->assertManageDataSources($actor);
        }
    }

    private function lockCustom(int $id, int $version, object $actor, bool $includeRemote = false): AiTool
    {
        $this->requireTable();
        $tool = AiTool::query()->whereIn('source_type', $includeRemote ? self::SOURCES : self::CUSTOM)
            ->whereIn('security_level', ['L1', 'L2'])->whereNotIn('code', AiToolRegistry::COST_TOOLS)->lockForUpdate()->findOrFail($id);
        if ($tool->source_type === 'erp_view') $this->assertViewManagement($tool->config_json ?? [], $actor);
        $this->checkVersion($tool, $version);
        return $tool;
    }

    private function checkVersion(AiTool $tool, int $version): void
    {
        abort_if((int) $tool->business_version !== $version, 409, '工具已变化，请刷新后重试。');
    }

    private function save(AiTool $tool, object $actor, string $action): void
    {
        $name = mb_substr(($actor->nickname ?? '') ?: ($actor->username ?? ''), 0, 100);
        if (!$tool->exists) $tool->fill(['created_by_legacy_id' => $actor->legacy_id, 'created_by_name' => $name]);
        $tool->fill(['updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $name,
            'business_version' => (int) $tool->business_version + 1])->save();
        $this->audit->change($action, $tool, $actor);
    }

    private function builtinDetail(array $definition): array
    {
        return $definition + ['id' => null, 'config' => ['max_limit' => $definition['max_limit']], 'secret_masks' => []];
    }

    private function customDetail(AiTool $tool): array
    {
        return $this->registry->describeCustom($tool) + $tool->only(['id', 'connector_id', 'remote_tool_name', 'sort_order'])
            + ['config' => $tool->config_json ?? (object) [], 'secret_masks' => $tool->secret_masks_json ?? []];
    }
}
