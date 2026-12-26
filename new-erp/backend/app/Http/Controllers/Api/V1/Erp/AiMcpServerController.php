<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Models\Erp\AiAccessToken;
use App\Services\Erp\Ai\{AiAccessTokenService, AiToolAudit, AiToolRegistry};
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** 无状态 Streamable HTTP。每个请求都重新鉴权，客户端会话和前次目录均不能作为授权依据。 */
final class AiMcpServerController extends Controller
{
    private const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    public function __construct(
        private readonly AiAccessTokenService $tokens,
        private readonly AiToolRegistry $tools,
        private readonly AiToolAudit $audit,
    ) {}

    public function mcp(Request $request): Response
    {
        return $this->handle($request, 'mcp');
    }

    public function openapi(Request $request): Response
    {
        return $this->handle($request, 'openapi');
    }

    public function invoke(Request $request, string $toolCode): Response
    {
        return $this->handle($request, 'openapi', $toolCode);
    }

    private function handle(Request $request, string $channel, ?string $toolCode = null): Response
    {
        $started = microtime(true);
        $rpc = $channel === 'mcp';
        try {
            [$token, $actor, $permissions] = $this->tokens->authenticateRequest($request, $channel);
        } catch (HttpExceptionInterface $e) {
            // 鉴权拒绝已由 PAT 服务记账一次。协议接入不经 Laravel 默认异常页，防止调试信息进入外部响应。
            $status = $e->getStatusCode();
            $response = $rpc ? $this->rpcError(null, -32000, $e->getMessage(), $status) : $this->error($e->getMessage(), $status);
            if ($status === 401) $response->headers->set('WWW-Authenticate', 'Bearer');
            if ($status === 429) $response->headers->set('Retry-After', (string) (60 - time() % 60));
            return $response;
        } catch (Throwable) {
            return $this->unavailable($rpc);
        }

        $id = null;
        $tool = null;
        $error = null;
        try {
            if ($rpc && !$this->validOrigin($request)) {
                $error = 'origin_denied';
                $response = $this->rpcError(null, -32000, '请求来源不受信任。', 403);
            } elseif (!$rpc && $toolCode === null) {
                $response = $this->document($request, $this->catalog($token, $actor, $permissions));
            } else {
                $body = $this->body($request, $toolCode);
                if ($rpc) {
                    $id = $body->id ?? null;
                    if (!is_int($id) && !is_string($id)) $id = null;
                    [$response, $error, $tool] = $this->rpcReply($request, $body, $id, $token, $actor, $permissions);
                } else {
                    $tool = $this->catalog($token, $actor, $permissions)[$toolCode] ?? null;
                    [$response, $error] = $this->call($tool, $body, $token, $actor, $permissions, false);
                }
            }
        } catch (JsonException) {
            $error = 'parse_error';
            $response = $rpc ? $this->rpcError(null, -32700, 'JSON 解析失败。', 400) : $this->error('请提交有效的 JSON 对象。', 422);
        } catch (Throwable) {
            $error = 'internal_error';
            $response = $this->unavailable($rpc, $id);
        }

        $status = match ($error) {
            null => 'ok',
            'origin_denied', 'tool_denied' => 'denied',
            default => 'failed',
        };
        try {
            $this->audit->record($channel, $status, $actor, $token, $request->ip(), (int) round((microtime(true) - $started) * 1000),
                $tool['code'] ?? null, $error, $tool['security_level'] ?? null);
        } catch (Throwable) {
            // 若审计不可用，不向外部返回未留痕的数据。
            return $this->unavailable($rpc, $id);
        }
        return $response;
    }

    private function validOrigin(Request $request): bool
    {
        if (!$request->headers->has('Origin')) return true;
        $origins = $request->headers->all('Origin');
        if (count($origins) !== 1) return false;
        if (strcasecmp($this->tokens->publicOrigin($request), $origins[0]) === 0) return true;
        $base = parse_url((string) config('app.url'));
        if (!isset($base['scheme'], $base['host'])) return false;
        $origin = $base['scheme'].'://'.$base['host'].(isset($base['port']) ? ':'.$base['port'] : '');
        return strcasecmp($origin, $origins[0]) === 0;
    }

    private function body(Request $request, ?string $toolCode): mixed
    {
        $raw = $request->getContent();
        if (!$request->isJson() || strlen($raw) > 2 * 1024 * 1024) throw new JsonException();
        // 保留对象/数组的区别，尤其是空 arguments 对象；不能合并 query string 或取 Laravel 转换后的表单输入。
        $body = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
        if (strlen($raw) > 65536) {
            // 录入表单支持十万字沟通内容，计入 Unicode 转义后的体积。其他工具和提交令牌仍限 64 KiB。
            $prepare = $toolCode !== null
                ? $toolCode === AiToolRegistry::CRM_LEAD_WRITE && ($body->action ?? null) === 'prepare'
                : ($body->method ?? null) === 'tools/call'
                    && ($body->params->name ?? null) === str_replace('.', '_', AiToolRegistry::CRM_LEAD_WRITE)
                    && ($body->params->arguments->action ?? null) === 'prepare';
            if (!$prepare) throw new JsonException();
        }
        return $body;
    }

    private function catalog(AiAccessToken $token, object $actor, array $permissions): array
    {
        return $this->tools->availableForExternalToken($actor, $permissions, $token->allowed_tools_json, $token->max_security_level);
    }

    /** @return array{Response, ?string, ?array} 响应、审计错误分类、已确认的工具定义 */
    private function rpcReply(Request $request, mixed $body, int|string|null $id, AiAccessToken $token, object $actor, array $permissions): array
    {
        if (!is_object($body) || ($body->jsonrpc ?? null) !== '2.0' || !is_string($body->method ?? null)
            || property_exists($body, 'error') || property_exists($body, 'result') || (property_exists($body, 'id') && $id === null)) {
            return [$this->rpcError(null, -32600, '无效的 JSON-RPC 请求。', 400), 'invalid_request', null];
        }
        $version = $request->header('MCP-Protocol-Version');
        if ($version !== null && !in_array($version, self::VERSIONS, true) && $body->method !== 'initialize') {
            return [$this->rpcError($id, -32600, '不支持该协议版本。', 400), 'invalid_version', null];
        }
        $params = property_exists($body, 'params') ? $body->params : (object) [];
        if (!is_object($params)) return [$this->rpcError($id, -32602, 'params 必须为对象。'), 'invalid_params', null];
        if ($id === null) {
            if (!str_starts_with($body->method, 'notifications/')) {
                return [$this->rpcError(null, -32600, '请求缺少 id。', 400), 'invalid_request', null];
            }
            // notifications/initialized 及其他通知无 JSON-RPC 应答，不接受无 id 的隐式工具调用。
            return [response('', 202, ['Cache-Control' => 'no-store']), null, null];
        }
        switch ($body->method) {
            case 'initialize':
                if (!is_string($params->protocolVersion ?? null) || !is_object($params->capabilities ?? null)
                    || !is_string($params->clientInfo->name ?? null) || !is_string($params->clientInfo->version ?? null)) {
                    return [$this->rpcError($id, -32602, '初始化参数不完整。'), 'invalid_params', null];
                }
                $result = [
                    'protocolVersion' => in_array($params->protocolVersion, self::VERSIONS, true) ? $params->protocolVersion : self::VERSIONS[0],
                    'capabilities' => ['tools' => (object) []],
                    'serverInfo' => ['name' => 'jiantan-erp-mcp', 'version' => '1.0.0'],
                ];
                break;
            case 'ping':
                $result = (object) [];
                break;
            case 'tools/list':
                if (property_exists($params, 'cursor')) return [$this->rpcError($id, -32602, '无效游标。'), 'invalid_params', null];
                $catalog = $this->catalog($token, $actor, $permissions);
                $result = ['tools' => array_values(array_map(fn ($tool) => [
                    'name' => str_replace('.', '_', $tool['code']), 'title' => $tool['name'],
                    'description' => $tool['description'], 'inputSchema' => $this->schema($tool),
                ], $catalog))];
                break;
            case 'tools/call':
                if (!is_string($params->name ?? null) || $params->name === '') {
                    return [$this->rpcError($id, -32602, '请指定工具名称。'), 'invalid_params', null];
                }
                // 原始编码可以含下划线，直接反向替换会串到另一工具。仅从本次可见目录匹配，重名一律拒绝。
                $matches = array_filter($this->catalog($token, $actor, $permissions),
                    fn ($tool) => str_replace('.', '_', $tool['code']) === $params->name);
                $tool = count($matches) === 1 ? reset($matches) : null;
                $args = property_exists($params, 'arguments') ? $params->arguments : (object) [];
                [$response, $error] = $this->call($tool, $args, $token, $actor, $permissions, true, $id);
                return [$response, $error, $tool];
            default:
                return [$this->rpcError($id, -32601, '未知方法。'), 'method_not_found', null];
        }
        return [$this->rpcResult($id, $result), null, null];
    }

    /** @return array{Response, ?string} */
    private function call(?array $tool, mixed $arguments, AiAccessToken $token, object $actor, array $permissions, bool $rpc, int|string|null $id = null): array
    {
        if (!$tool) {
            return [$rpc ? $this->rpcError($id, -32602, '工具不可用。') : $this->error('工具不可用。', 403), 'tool_denied'];
        }
        if (!$this->matchesSchema($arguments, $tool['parameters'])) {
            $message = '工具参数不符合定义。';
            if (in_array($tool['code'], AiToolRegistry::CRM_LEAD_ACTION_TOOLS, true)) {
                $message = match ($arguments->action ?? null) {
                    'commit' => '提交时只能传 action 和有效的 confirmation_token，修改任何字段必须重新调用 prepare 校验并再次向用户确认。',
                    'prepare' => '线索参数不符合定义，请核对字段名称、类型、长度和取值范围。',
                    default => '必须指定 action 为 prepare 或 commit。',
                };
            }
            return [$rpc ? $this->rpcError($id, -32602, $message) : $this->error($message, 422), 'invalid_params'];
        }
        $execution = $this->tools->execute($tool['code'], (array) $arguments, $actor, $permissions, $token->max_security_level, $token->allowed_tools_json);
        $trace = $execution['trace_summary'];
        // 线索业务错误已由 Registry 脱敏，保留拒绝、版本冲突、字段错误的区别，审计仍只记分类。
        if (isset($trace['business_status'])) {
            $status = $trace['business_status'];
            $error = match ($status) { 403 => 'tool_denied', 409 => 'lead_conflict', default => 'invalid_params' };
            return [$rpc ? $this->rpcResult($id, [
                'content' => [['type' => 'text', 'text' => $execution['payload_for_llm']]], 'isError' => true,
            ]) : $this->error($trace['summary'], $status), $error];
        }
        if ($trace['denied']) {
            return [$rpc ? $this->rpcError($id, -32602, '工具不可用。') : $this->error('工具不可用。', 403), 'tool_denied'];
        }
        if (!empty($trace['invalid'])) {
            return [$rpc ? $this->rpcError($id, -32602, '工具参数不合法。') : $this->error('工具参数不合法。', 422), 'invalid_params'];
        }
        $error = $trace['ok'] ? null : 'tool_failed';
        // 只使用 Registry 已脱敏的 JSON。工具业务失败走 MCP isError，保留与协议错误的区别。
        if ($rpc) {
            return [$this->rpcResult($id, [
                'content' => [['type' => 'text', 'text' => $execution['payload_for_llm']]], 'isError' => !$trace['ok'],
            ]), $error];
        }
        if ($error) {
            $message = in_array($tool['code'], AiToolRegistry::CRM_LEAD_ACTION_TOOLS, true) ? $trace['summary'] : '读取工具失败。';
            return [$this->error($message, 502), $error];
        }
        return [$this->json(['data' => json_decode($execution['payload_for_llm'], false, 128, JSON_THROW_ON_ERROR)]), null];
    }

    /** 原始 arguments 必须为 JSON 对象，嵌套数组保留 JSON 原生类型并按同一套工具定义逐项检查。 */
    private function matchesSchema(mixed $arguments, array $schema): bool
    {
        return is_object($arguments) && AiToolRegistry::matchesParameters((array) $arguments, $schema);
    }

    private function schema(array $tool): array
    {
        $schema = $tool['parameters'];
        if (($schema['properties'] ?? null) === []) $schema['properties'] = (object) [];
        return $schema;
    }

    private function document(Request $request, array $catalog): Response
    {
        $paths = [];
        foreach ($catalog as $code => $tool) {
            $leadAction = in_array($code, AiToolRegistry::CRM_LEAD_ACTION_TOOLS, true);
            $paths['/api/v1/erp/ai/tools/'.$code.'/invoke'] = ['post' => [
                'operationId' => str_replace('.', '_', $code), 'summary' => $tool['name'], 'description' => $tool['description'],
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => $this->schema($tool)]]],
                'responses' => [
                    '200' => ['description' => $leadAction ? '校验清单或确认提交结果，ready_to_confirm 为 false 时禁止确认' : '只读查询结果',
                        'content' => ['application/json' => ['schema' => [
                        'type' => 'object', 'properties' => ['data' => ['type' => 'object']],
                    ]]]],
                    '401' => ['description' => '接入密钥无效'], '403' => ['description' => '访问被拒绝'],
                    '422' => ['description' => '参数错误'], '429' => ['description' => '调用过于频繁'],
                    '502' => ['description' => '工具执行失败'], '503' => ['description' => '服务暂不可用'],
                ] + ($leadAction ? ['409' => ['description' => '线索状态变化或客户冲突，请重新校验']] : []),
            ]];
        }
        return $this->json([
            'openapi' => '3.1.0', 'info' => [
                'title' => '简谈 ERP 只读查询与线索两步确认工具', 'version' => '1.1.0',
                'description' => '已授权的线索录入、修改与分配须先查询清单和选项，再用 action=prepare 校验。只有 ready_to_confirm 为 true 时才可完整展示 confirmation_summary 请用户确认。用户明确确认后，5 分钟内仅传 action=commit 和一次性 confirmation_token。修改任何字段必须重新校验和确认。',
            ],
            'servers' => [['url' => $this->tokens->publicOrigin($request)]],
            'components' => ['securitySchemes' => ['BearerAuth' => ['type' => 'http', 'scheme' => 'bearer']]],
            'security' => [['BearerAuth' => []]], 'paths' => (object) $paths,
        ]);
    }

    private function unavailable(bool $rpc, int|string|null $id = null): Response
    {
        return $rpc ? $this->rpcError($id, -32603, '服务暂不可用。', 503) : $this->error('服务暂不可用。', 503);
    }

    private function rpcError(int|string|null $id, int $code, string $message, int $status = 200): Response
    {
        return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function rpcResult(int|string $id, array|object $result): Response
    {
        return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function error(string $message, int $status): Response
    {
        return $this->json(['message' => $message], $status);
    }

    private function json(array $payload, int $status = 200): Response
    {
        return response()->json($payload, $status, ['Cache-Control' => 'private, no-store', 'Vary' => 'Authorization']);
    }
}
