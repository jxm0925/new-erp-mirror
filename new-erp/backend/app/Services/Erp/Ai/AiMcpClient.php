<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\AiConnector;
use Closure;
use Illuminate\Http\Client\Response;

/** 每次发现或调用独立完成握手，远端 session 仅在当前请求内有效，不跨员工复用。 */
final class AiMcpClient
{
    private const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];
    private const ACCEPT = ['Accept' => 'application/json, text/event-stream'];

    public function __construct(private readonly AiOutboundHttp $http) {}

    public function discover(AiConnector $connector): array
    {
        $deadline = microtime(true) + $connector->timeout_sec;
        $headers = $this->initialize($connector, $deadline);
        $tools = [];
        $bytes = 0;
        $params = [];
        // 完整取得分页后才替换目录。超时、游标循环、残缺页面都不能让半份目录误停其他已启用工具。
        for ($id = 2; $id <= 21; ++$id) {
            $page = $this->result($this->send($connector, $deadline, $headers, [
                'id' => $id, 'method' => 'tools/list', 'params' => (object) $params,
            ]), $id);
            $bytes += strlen(json_encode($page['tools'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            abort_unless($bytes <= 2097152 && is_array($page['tools'] ?? null) && array_is_list($page['tools'])
                && count($tools) + count($page['tools']) <= 500, 502, 'MCP 工具列表格式无效或超出限制。');
            foreach ($page['tools'] as $tool) {
                $name = $tool['name'] ?? null;
                abort_unless(is_string($name) && $name !== '' && !isset($tools[$name]), 502, 'MCP 工具名称缺失或重复。');
                $tools[$name] = $tool;
            }
            $next = $page['nextCursor'] ?? null;
            if ($next === null || $next === '') return array_values($tools);
            abort_unless(is_string($next) && strlen($next) <= 4096 && $next !== ($params['cursor'] ?? null), 502, 'MCP 分页游标无效。');
            $params = ['cursor' => $next];
        }
        abort(502, 'MCP 工具分页超出限制。');
    }

    public function call(AiConnector $connector, string $name, array $arguments): array
    {
        $deadline = microtime(true) + $connector->timeout_sec;
        $headers = $this->initialize($connector, $deadline);
        // 不复用过期的发现结果，也不自动重试 tools/call，避免未知远端重复执行。
        abort_unless($connector->status === 'enabled' && in_array($name, $connector->enabled_tools_json ?? [], true)
            && AiConnector::query()->whereKey($connector->id)->where('business_version', $connector->business_version)
                ->where('status', 'enabled')->exists(), 403, 'MCP 连接器或工具已停用或发生变更。');
        $result = $this->result($this->send($connector, $deadline, $headers, [
            'id' => 2, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments],
        ]), 2);
        abort_if(!empty($result['isError']), 502, 'MCP 工具未能完成检索。');
        return $result;
    }

    private function initialize(AiConnector $connector, float $deadline): array
    {
        $response = $this->send($connector, $deadline, self::ACCEPT, [
            'id' => 1, 'method' => 'initialize', 'params' => [
                'protocolVersion' => self::VERSIONS[0], 'capabilities' => (object) [],
                'clientInfo' => ['name' => 'jiantan-erp-mcp', 'version' => '1.0.0'],
            ],
        ]);
        $result = $this->result($response, 1);
        abort_unless(in_array($result['protocolVersion'] ?? null, self::VERSIONS, true)
            && isset($result['capabilities']['tools']), 502, '远端不支持所需的 MCP 协议或工具能力。');
        $headers = self::ACCEPT + ['MCP-Protocol-Version' => $result['protocolVersion']];
        $sessionId = $response->header('Mcp-Session-Id');
        if ($sessionId !== '') {
            abort_unless(preg_match('/^[\x21-\x7e]{1,1024}$/D', $sessionId), 502, 'MCP 会话标识无效。');
            $headers['Mcp-Session-Id'] = $sessionId;
        }
        $this->send($connector, $deadline, $headers, ['method' => 'notifications/initialized']);
        return $headers;
    }

    private function send(AiConnector $connector, float $deadline, array $headers, array $message): Response
    {
        $remaining = (int) ceil($deadline - microtime(true));
        abort_if($remaining <= 0 || $connector->protocol !== 'mcp_http', 502, 'MCP 请求超时或协议不受支持。');
        return $this->http->request('POST', $connector->endpoint_url, ['jsonrpc' => '2.0'] + $message,
            $connector->allow_private_network, $remaining, $connector->auth_type, $connector->auth_header_name,
            $connector->encrypted_secrets, $headers, isset($message['id']) ? $this->sseParser($message['id']) : null);
    }

    private function result(Response $response, int $id): array
    {
        $body = $response->body();
        $sse = str_starts_with(strtolower($response->header('Content-Type')), 'text/event-stream');
        $rpc = $sse ? ($this->sseParser($id))($body."\n\n") : json_decode($body, true, 48);
        abort_unless(($rpc['jsonrpc'] ?? null) === '2.0' && ($rpc['id'] ?? null) === $id
            && !isset($rpc['error']) && is_array($rpc['result'] ?? null), 502, '未收到与 MCP 请求匹配的有效结果。');
        return $rpc['result'];
    }

    /** 逐行累计，兼容 CRLF 刚好跨网络分块和多行 data。通知、注释或其他 ID 都不能结束当前请求。 */
    private function sseParser(int $id): Closure
    {
        $line = $data = '';
        $afterCr = false;
        return static function (string $chunk) use ($id, &$line, &$data, &$afterCr): ?array {
            if ($afterCr && str_starts_with($chunk, "\n")) $chunk = substr($chunk, 1);
            $afterCr = str_ends_with($chunk, "\r");
            $chunk = str_replace(["\r\n", "\r"], "\n", $chunk);
            $offset = 0;
            while (($pos = strpos($chunk, "\n", $offset)) !== false) {
                $line .= substr($chunk, $offset, $pos - $offset);
                $offset = $pos + 1;
                if ($line === '' && $data !== '') {
                    $rpc = json_decode($data, true, 48);
                    $data = '';
                    if (($rpc['jsonrpc'] ?? null) === '2.0' && ($rpc['id'] ?? null) === $id
                        && (isset($rpc['result']) || isset($rpc['error']))) return $rpc;
                } elseif (str_starts_with($line, 'data:')) {
                    $data .= ltrim(substr($line, 5), ' ')."\n";
                }
                $line = '';
            }
            $line .= substr($chunk, $offset);
            return null;
        };
    }
}
