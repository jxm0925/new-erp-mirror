<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\AiTool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\{DB, Schema, Validator};

final class AiToolManagementService
{
    private const CUSTOM = ['erp_view', 'http_readonly'];
    private const SOURCES = ['erp_view', 'http_readonly', 'mcp_remote'];

    public function __construct(
        private readonly AiToolAccess $access,
        private readonly AiToolRegistry $registry,
        private readonly AiDynamicToolRunner $runner,
        private readonly AiOutboundHttp $http,
        private readonly AiToolAudit $audit,
    ) {}

    public function listTools(array $filters, object $actor): array
    {
        $this->access->assertManageTools($actor);
        $filters = Validator::make($filters, [
            'page' => 'sometimes|integer|min:1|max:10000000', 'per_page' => 'sometimes|integer|between:1,100',
            'keyword' => 'nullable|string|max:160', 'source_type' => 'nullable|in:builtin,erp_view,http_readonly,mcp_remote',
            'security_level' => 'nullable|in:L1,L2', 'enabled' => 'nullable|boolean', 'allow_external_mcp' => 'nullable|boolean',
        ])->validate();
        $page = (int) ($filters['page'] ?? 1);
        $size = (int) ($filters['per_page'] ?? 10);
        $offset = ($page - 1) * $size;
        $keyword = trim($filters['keyword'] ?? '');
        $builtins = $this->registry->builtinOverrides();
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
            // 前六条是内置目录与覆盖行的并集。按筛选后的内置数量校正数据库偏移，不把所有自定义配置加载到内存。
            $query = AiTool::query()->whereIn('source_type', self::SOURCES)->whereIn('security_level', ['L1', 'L2'])
                ->whereNotIn('code', array_keys($builtins));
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

    public function meta(object $actor): array
    {
        $this->access->assertManageTools($actor);
        $manageSources = $this->access->canManageDataSources($actor);
        return [
            'entities' => $manageSources ? $this->runner->entityCatalog() : AiDynamicToolRunner::builtinEntities(),
            'operators' => ['=', '!=', 'in'],
            'security_levels' => ['L1', 'L2'], 'max_limit' => 15,
            'permissions' => ['tools_manage' => true, 'token_manage' => $this->access->canManageTokens($actor),
                'data_sources_manage' => $manageSources],
            'http_templates' => [
                ['name' => '通用 GET 检索', 'config' => ['url' => '', 'method' => 'GET', 'auth_type' => 'none',
                    'body_template' => ['keyword' => '{{keyword}}', 'limit' => '{{limit}}'], 'result_path' => 'data.list']],
                ['name' => '腾讯乐享 AI 检索', 'config' => ['url' => AiDynamicToolRunner::LEXIANG_URL, 'method' => 'POST', 'auth_type' => 'bearer',
                    'body_template' => ['query' => '{{keyword}}', 'top_n' => '{{limit}}'], 'result_path' => 'data.list']],
            ],
        ];
    }

    public function updateBuiltin(string $code, array $input, object $actor): array
    {
        $this->access->assertManageTools($actor);
        $default = $this->registry->builtins()[$code] ?? null;
        abort_unless($default, 404, '内置工具不存在。');
        $data = Validator::make($input, [
            'name' => 'sometimes|required|string|max:100', 'description' => 'nullable|string|max:600',
            'enabled' => 'sometimes|boolean', 'allow_external_mcp' => 'sometimes|boolean',
            'max_limit' => 'sometimes|integer|between:1,15', 'reset_default' => 'sometimes|boolean',
            'business_version' => 'sometimes|integer|min:0', 'required_permissions' => 'prohibited', 'security_level' => 'prohibited',
        ])->validate();
        $this->requireTable();
        DB::transaction(function () use ($actor, $code, $default, $data) {
            $tool = AiTool::withTrashed()->where('code', $code)->lockForUpdate()->first();
            abort_if($tool && ($tool->trashed() || $tool->source_type !== 'builtin'), 409, '工具编码冲突。');
            $reset = !empty($data['reset_default']);
            if (!$tool && $reset) return;
            $base = $reset || !$tool ? $default : $this->registry->builtinOverrides()[$code];
            $values = $reset ? $default : array_replace($base, $data);
            $tool ??= new AiTool(['code' => $code, 'source_type' => 'builtin']);
            $tool->fill([
                'name' => $values['name'], 'description' => $values['description'] ?? '',
                'enabled' => (bool) $values['enabled'], 'allow_external_mcp' => (bool) $values['allow_external_mcp'],
                'config_json' => ['max_limit' => (int) $values['max_limit']], 'security_level' => $default['security_level'],
                'required_permissions_json' => $default['required_permissions'],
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
            $tool = $this->lockCustom($id, (int) $version['business_version'], $actor);
            // 源已停用或列被收回后仍必须允许单独停用旧视图。重新启用或任何配置修改均需完整校验。
            if ($tool->source_type === 'erp_view' && !array_diff(array_keys($input), ['enabled', 'business_version'])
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
        $result = $this->registry->execute($code, $arguments, $actor, $permCodes);
        $trace = $result['trace_summary'];
        $data = json_decode($result['payload_for_llm'], false, 128, JSON_THROW_ON_ERROR);
        $status = $trace['ok'] ? 'ok' : ($trace['denied'] ? 'denied' : 'failed');
        $this->audit->record('tool_test', $status, $actor, null, $ip, $trace['ms'],
            $trace['tool'] === 'unknown' ? null : $code, $data->error ?? null, $trace['security_level']);
        return ['ok' => $trace['ok'], 'latency_ms' => $trace['ms'], 'status' => $status, 'result' => $data];
    }

    private function fillCustom(AiTool $tool, array $input, object $actor): void
    {
        $data = Validator::make($input, [
            'code' => [$tool->exists ? 'sometimes' : 'required', 'string', 'max:80', 'regex:/\A[a-z][a-z0-9_-]*(?:\.[a-z0-9_-]+)*\z/'],
            'source_type' => ($tool->exists ? 'sometimes' : 'required').'|in:erp_view,http_readonly',
            'name' => ($tool->exists ? 'sometimes|' : '').'required|string|max:100', 'description' => 'nullable|string|max:600',
            'security_level' => 'sometimes|string|in:L1,L2',
            'required_permissions' => 'sometimes|array|list|max:50', 'required_permissions.*' => ['required', 'string', 'distinct:strict', 'max:100', 'regex:/\A[a-zA-Z0-9_.-]+\z/'],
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
        $config = array_replace($tool->config_json ?? [], $data['config'] ?? []);
        $permissions = $data['required_permissions'] ?? $tool->required_permissions_json ?? [];
        abort_if(in_array('ai.cost.analyze', $permissions, true), 422, '不支持成本分析权限。');
        if ($source === 'erp_view') {
            abort_if(filled($data['secrets']['token'] ?? null), 422, 'ERP 视图不需要认证密钥。');
            $this->assertViewManagement($config, $actor);
            [$config, $entity] = $this->runner->validateView($config, forSave: true);
            if (!$permissions || (!isset($data['required_permissions']) && ($tool->config_json['entity'] ?? null) !== $config['entity'])) {
                $permissions = $entity['required_permissions'];
            }
        } else {
            $config = $this->runner->validateHttp($config);
            $this->setAuth($tool, $config, $data['secrets']['token'] ?? null);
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

    private function setAuth(AiTool $tool, array $config, ?string $token): void
    {
        if ($config['auth_type'] === 'none') {
            abort_if(filled($token), 422, '请先选择认证方式。');
            $tool->encrypted_secrets = null;
            $tool->secret_masks_json = null;
            return;
        }
        if (filled($token)) {
            $tool->encrypted_secrets = $this->http->encryptSecret($token, $config['auth_type']);
            $tool->secret_masks_json = ['token' => '********'];
            return;
        }
        abort_unless($tool->encrypted_secrets, 422, '请提供认证密钥。');
        // 地址或认证头变化时不能把此前保存的密钥交给另一服务。
        foreach (['url', 'auth_type', 'auth_header_name', 'allow_private_network'] as $key) {
            abort_if(($tool->config_json[$key] ?? null) !== $config[$key], 422, '认证范围已变更，请重新提供密钥。');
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

    private function lockCustom(int $id, int $version, object $actor): AiTool
    {
        $this->requireTable();
        $tool = AiTool::query()->whereIn('source_type', self::CUSTOM)->lockForUpdate()->findOrFail($id);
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
