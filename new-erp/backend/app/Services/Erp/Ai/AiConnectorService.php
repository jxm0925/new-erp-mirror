<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{AiConnector, AiTool};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\{DB, Validator};
use Throwable;

final class AiConnectorService
{
    public function __construct(
        private readonly AiToolAccess $access,
        private readonly AiOutboundHttp $http,
        private readonly AiMcpClient $mcp,
        private readonly AiToolOutput $output,
        private readonly AiToolAudit $audit,
    ) {}

    public function listConnectors(array $filters, object $actor): array
    {
        $this->access->assertManageTools($actor);
        $filters = Validator::make($filters, [
            'keyword' => 'nullable|string|max:100', 'status' => 'nullable|in:enabled,disabled',
            'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|between:1,100',
        ])->validate();
        $query = AiConnector::query();
        if (($filters['keyword'] ?? '') !== '') {
            $like = '%'.addcslashes($filters['keyword'], '\\%_').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like));
        }
        if (!empty($filters['status'])) $query->where('status', $filters['status']);
        $page = $query->orderByDesc('id')->paginate($filters['per_page'] ?? 10, ['*'], 'page', $filters['page'] ?? 1);
        return [
            'items' => array_map(fn (AiConnector $row) => $row->toArray(), $page->items()),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
        ];
    }

    public function createConnector(array $input, object $actor): array
    {
        $this->access->assertManageTools($actor);
        return DB::transaction(function () use ($input, $actor): array {
            $connector = new AiConnector([
                'protocol' => 'mcp_http', 'auth_type' => 'bearer', 'timeout_sec' => 15,
                'allow_private_network' => false, 'status' => 'disabled',
                'enabled_tools_json' => [], 'discovered_tools_json' => [],
            ]);
            return $this->saveConfiguration($connector, $input, $actor);
        }, 3);
    }

    public function updateConnector(int $id, array $input, object $actor): array
    {
        $this->access->assertManageTools($actor);
        $version = Validator::make($input, ['business_version' => 'required|integer|min:1'])->validate();
        return DB::transaction(function () use ($id, $input, $actor, $version): array {
            $connector = $this->locked($id, (int) $version['business_version']);
            return $this->saveConfiguration($connector, $input, $actor);
        }, 3);
    }

    private function saveConfiguration(AiConnector $connector, array $input, object $actor): array
    {
        $data = Validator::make($input + $connector->only([
            'code', 'name', 'protocol', 'endpoint_url', 'auth_type', 'auth_header_name',
            'timeout_sec', 'allow_private_network', 'status',
        ]), [
            'code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{0,63}$/D'],
            'name' => 'required|string|max:100', 'protocol' => 'required|in:mcp_http',
            'endpoint_url' => 'required|string|max:500', 'auth_type' => 'required|in:none,bearer,header',
            'auth_header_name' => 'nullable|string|max:80', 'secrets' => 'nullable|array:token',
            'secrets.token' => 'nullable|string|max:4096', 'timeout_sec' => 'required|integer|between:1,60',
            'allow_private_network' => 'required|boolean', 'status' => 'required|in:enabled,disabled',
        ])->validate();
        if ($connector->exists) {
            abort_unless($connector->code === $data['code'], 422, '连接器编码不可修改。');
        } else {
            // 旧工具和智能体依赖稳定编码，软删后也不能绑定到另一个服务。
            abort_if(AiConnector::withTrashed()->where('code', $data['code'])->lockForUpdate()->first(['id']), 409, '连接器编码已使用。');
        }
        if ($data['auth_type'] !== 'header') $data['auth_header_name'] = null;
        $this->http->validateEndpoint($data['endpoint_url'], (bool) $data['allow_private_network']);
        $this->http->validateAuth($data['auth_type'], $data['auth_header_name'] ?? null);
        $token = $data['secrets']['token'] ?? '';
        unset($data['secrets']);
        $connector->fill($data);
        $changed = $connector->isDirty(['endpoint_url', 'auth_type', 'auth_header_name', 'allow_private_network']);
        if ($connector->auth_type === 'none') {
            $connector->fill(['encrypted_secrets' => null, 'secret_mask' => null]);
        } elseif ($token !== '') {
            $connector->fill([
                'encrypted_secrets' => $this->http->encryptSecret($token, $connector->auth_type),
                'secret_mask' => '********',
            ]);
        } else {
            // 不能通过修改 URL 或切换网络范围，让系统把另一个服务的旧密钥发送到新地址。
            abort_if($changed || !$connector->encrypted_secrets, 422, '新增或更改服务地址、认证和网络范围时请重新填写密钥。');
        }
        if ($connector->exists && ($changed || $connector->isDirty('encrypted_secrets'))) {
            $this->disableExcept($connector, [], $actor);
            $connector->fill(['enabled_tools_json' => [], 'discovered_tools_json' => [],
                'last_checked_at' => null, 'last_check_ok' => null, 'last_check_message' => null]);
        }
        $this->saveWithActor($connector, $actor);
        $this->audit->change($connector->wasRecentlyCreated ? 'create' : 'update', $connector, $actor);
        return $connector->toArray();
    }

    public function deleteConnector(int $id, int $businessVersion, object $actor): array
    {
        $this->access->assertManageTools($actor);
        return DB::transaction(function () use ($id, $businessVersion, $actor): array {
            $connector = $this->locked($id, $businessVersion);
            $this->disableExcept($connector, [], $actor, true);
            $connector->fill(['status' => 'disabled', 'enabled_tools_json' => [], 'encrypted_secrets' => null, 'secret_mask' => null]);
            $this->saveWithActor($connector, $actor);
            $connector->delete();
            $this->audit->change('delete', $connector, $actor);
            return ['id' => $id, 'deleted' => true];
        }, 3);
    }

    public function syncTools(int $id, object $actor): array
    {
        $this->access->assertManageTools($actor);
        $snapshot = AiConnector::query()->findOrFail($id);
        try {
            $tools = $this->mcp->discover($snapshot);
            $catalog = [];
            foreach ($tools as $tool) {
                $definition = $this->readDefinition($tool);
                if ($definition !== null) $catalog[$definition['name']] = $definition;
            }
            $message = '发现 '.count($catalog).' 个可选工具，过滤 '.(count($tools) - count($catalog)).' 个工具。';
        } catch (Throwable) {
            $catalog = null;
            $message = '同步失败，请检查服务地址、网络、认证、协议及远端工具目录。';
        }
        // 网络调用不持行锁。若管理员在握手期间修改了连接器，旧响应不得覆盖新配置或勾选范围。
        return DB::transaction(function () use ($snapshot, $catalog, $message, $actor): array {
            $connector = $this->locked($snapshot->id, $snapshot->business_version);
            if ($catalog !== null) {
                $old = array_column($connector->discovered_tools_json ?? [], null, 'name');
                $keep = [];
                foreach ($connector->enabled_tools_json ?? [] as $name) {
                    // 消失或变更的工具需重新勾选，只有同一份定义可继承原授权。MySQL JSON 对象键可能重排。
                    if (isset($catalog[$name], $old[$name]) && $catalog[$name] == $old[$name]) $keep[] = $name;
                }
                $this->disableExcept($connector, $keep, $actor);
                $connector->fill(['discovered_tools_json' => array_values($catalog), 'enabled_tools_json' => $keep]);
            }
            $connector->fill(['last_checked_at' => now(), 'last_check_ok' => $catalog !== null, 'last_check_message' => $message]);
            $this->saveWithActor($connector, $actor);
            $this->audit->change('sync', $connector, $actor);
            return $connector->toArray();
        }, 3);
    }

    /** 远端自报的描述和注解不构成授权。过滤明显写操作及敏感目录，再由管理员逐项选择。 */
    private function readDefinition(array $tool): ?array
    {
        $name = $tool['name'] ?? null;
        $schema = $tool['inputSchema'] ?? null;
        $hint = $tool['annotations']['readOnlyHint'] ?? $tool['readOnlyHint'] ?? null;
        if (!is_string($name) || !preg_match('/^[\pL\pN_.-]{1,120}$/uD', $name)
            || ($hint !== null && $hint !== true) || !empty($tool['annotations']['destructiveHint']) || !empty($tool['destructiveHint'])
            || !is_array($schema) || ($schema['type'] ?? null) !== 'object'
            || !is_array($schema['properties'] ?? []) || !is_array($schema['required'] ?? [])
            || !array_is_list($schema['required'] ?? [])) return null;
        foreach ($schema['required'] ?? [] as $key) {
            if (!is_string($key) || !isset($schema['properties'][$key])) return null;
        }
        $action = preg_replace('/([a-z])([A-Z])/', '$1_$2', $name);
        if (preg_match('/(?:^|[._-])(create|add|insert|update|edit|set|upsert|delete|remove|drop|write|send|execute|run|publish|submit|post|upload|mutate|approve|cancel)(?:[._-]|$)|新增|修改|删除|写入|提交|审批|发起|发送/i', $action)) return null;
        $definition = [
            'name' => $name, 'description' => mb_substr(is_string($tool['description'] ?? null) ? $tool['description'] : $name, 0, 600),
            'inputSchema' => $schema, 'readOnlyHint' => $hint,
        ];
        $text = json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($text) > 16384 || $this->output->sanitize($definition) !== $definition
            || preg_match('/成本|利润|毛利|采购价|采购金额|实际运费|提成|库存|cost|profit|margin|commission|inventory|purchase.?price|jterp_pat_|password|api.?key|authorization|access.?token|secret|bearer\s+|"(?:token|cookie)"/i', $text)) return null;
        return $definition;
    }

    public function applyEnabledTools(int $id, array $remoteToolNames, int $businessVersion, object $actor): array
    {
        $this->access->assertManageTools($actor);
        Validator::make(['tools' => $remoteToolNames], [
            'tools' => 'present|array|list|max:500', 'tools.*' => 'required|string|max:120|distinct:strict',
        ])->validate();
        return DB::transaction(function () use ($id, $remoteToolNames, $businessVersion, $actor): array {
            // 勾选提交会替换全部授权，必须先在同一行锁内核对打开弹窗时的版本，避免旧集合恢复已停用的工具。
            $connector = $this->locked($id, $businessVersion);
            $catalog = array_column($connector->discovered_tools_json ?? [], null, 'name');
            abort_if(array_diff($remoteToolNames, array_keys($catalog)), 422, '只能勾选已发现的 MCP 工具。');
            $this->disableExcept($connector, $remoteToolNames, $actor);
            foreach ($remoteToolNames as $name) {
                $definition = $this->readDefinition($catalog[$name]);
                abort_unless($definition, 422, '远端工具不符合只读策略，请重新同步。');
                $code = $this->toolCode($connector->code, $name);
                $row = AiTool::withTrashed()->where('code', $code)->lockForUpdate()->first();
                abort_if($row && ($row->trashed() || $row->source_type !== 'mcp_remote'
                    || $row->connector_id !== $id || $row->remote_tool_name !== $name), 409, '远端工具编码冲突。');
                $row ??= new AiTool(['code' => $code, 'connector_id' => $id, 'source_type' => 'mcp_remote', 'remote_tool_name' => $name]);
                $row->fill([
                    'name' => mb_substr($name, 0, 100), 'description' => $definition['description'],
                    'parameters_schema_json' => $definition['inputSchema'], 'security_level' => 'L1',
                    'allow_external_mcp' => false, 'enabled' => true,
                ]);
                if ($row->isDirty()) $this->saveWithActor($row, $actor);
            }
            $connector->enabled_tools_json = $remoteToolNames;
            $this->saveWithActor($connector, $actor);
            $this->audit->change('enable_tools', $connector, $actor);
            return $connector->toArray();
        }, 3);
    }

    private function toolCode(string $connectorCode, string $name): string
    {
        $prefix = 'ext.'.$connectorCode.'.';
        $limit = max(11, 64 - strlen($prefix));
        $slug = preg_replace('/[^a-z0-9_-]+/', '_', strtolower($name));
        // 连接器和工具之间的点在模型接口中变成下划线。对含分隔符或被清洗的名字增加稳定后缀。
        if ($slug !== $name || strlen($slug) > $limit || str_contains($connectorCode, '_')) {
            $slug = substr($slug, 0, $limit - 11).'_'.substr(hash('sha256', $prefix.$name), 0, 10);
        }
        return $prefix.$slug;
    }

    public function callTool(AiConnector $connector, string $remoteToolName, array $arguments): array
    {
        $catalog = array_column($connector->discovered_tools_json ?? [], null, 'name');
        abort_unless($connector->status === 'enabled' && !$connector->trashed()
            && in_array($remoteToolName, $connector->enabled_tools_json ?? [], true)
            && isset($catalog[$remoteToolName]) && $this->readDefinition($catalog[$remoteToolName]), 403, '该远端工具未获授权。');
        $result = $this->mcp->call($connector, $remoteToolName, $arguments);
        $pagination = ['truncated' => false];
        if (is_array($result['structuredContent'] ?? null)) {
            $content = $this->output->sanitize($result['structuredContent']);
            $items = $content['items'] ?? $content;
            if (!is_array($items) || !array_is_list($items)) $items = [$items];
            // 只透传已脱敏结果中的分页标量，不把远端任意元数据或指令带入对话。
            if (isset($content['items'])) {
                foreach (['truncated', 'has_more'] as $key) {
                    if (is_bool($content[$key] ?? null)) $pagination[$key] = $content[$key];
                }
                foreach (['page', 'limit', 'total'] as $key) {
                    if (is_int($content[$key] ?? null) && $content[$key] >= 0) $pagination[$key] = $content[$key];
                }
            }
        } else {
            abort_unless(is_array($result['content'] ?? null), 502, 'MCP 工具未返回有效内容。');
            $items = [];
            foreach ($result['content'] ?? [] as $block) {
                if (($block['type'] ?? null) !== 'text' || !is_string($block['text'] ?? null)) continue;
                // MCP 常将 JSON 放在 text 中。先结构化才能按字段脱敏，禁止自动读取远端资源链接。
                $decoded = json_decode($block['text'], true, 32);
                $items[] = is_array($decoded) ? $decoded : ['text' => $block['text']];
            }
        }
        return $this->output->sanitize(['items' => $items] + $pagination);
    }

    private function disableExcept(AiConnector $connector, array $names, object $actor, bool $delete = false): void
    {
        $rows = AiTool::query()->where('source_type', 'mcp_remote')->where('connector_id', $connector->id)
            ->when(!$delete, fn ($query) => $query->where('enabled', true))->lockForUpdate()->get();
        foreach ($rows as $row) {
            if (in_array($row->remote_tool_name, $names, true)) continue;
            $row->fill(['enabled' => false, 'allow_external_mcp' => false]);
            $this->saveWithActor($row, $actor);
            if ($delete) $row->delete();
        }
    }

    private function locked(int $id, int $version): AiConnector
    {
        $connector = AiConnector::query()->lockForUpdate()->findOrFail($id);
        abort_unless($version === $connector->business_version, 409, '连接器已更新，请刷新后重试。');
        return $connector;
    }

    private function saveWithActor(Model $row, object $actor): void
    {
        $name = mb_substr(($actor->nickname ?? '') ?: ($actor->username ?? ''), 0, 100);
        if (!$row->exists) $row->fill(['created_by_legacy_id' => $actor->legacy_id, 'created_by_name' => $name]);
        $row->fill(['updated_by_legacy_id' => $actor->legacy_id, 'updated_by_name' => $name,
            'business_version' => (int) $row->business_version + 1]);
        $row->save();
    }
}
