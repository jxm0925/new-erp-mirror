<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/** HTTP 检索和 MCP 共用网络出口。保存时校验地址，每次发送前重新解析并固定实际连接地址。 */
final class AiOutboundHttp
{
    private const MAX_BYTES = 2097152;

    public function validateEndpoint(string $url, bool $allowPrivate = false): void
    {
        $parts = parse_url($url);
        abort_unless($parts && in_array($parts['scheme'] ?? '', $allowPrivate ? ['https', 'http'] : ['https'], true)
            && !empty($parts['host']) && ($parts['port'] ?? 1) > 0 && mb_strlen($url) <= 500
            && !array_intersect(array_keys($parts), ['user', 'pass', 'query', 'fragment'])
            && !preg_match('/[\x00-\x20\x7f\\\\{}]/', $url), 422, '请填写固定服务地址，默认仅允许 HTTPS，认证和参数请单独配置。');
        $host = $parts['host'];
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $this->checkAddress($host, $allowPrivate);
        } elseif (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $ip = substr($host, 1, -1);
            abort_unless(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6), 422, 'IPv6 地址无效。');
            $this->checkAddress($ip, $allowPrivate);
        } else {
            // 禁用不同 URL 解析器可能按十六进制、八进制或整数 IP 解释的主机名。
            abort_unless(filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                && !str_ends_with($host, '.') && !preg_match('/^(?:0x[0-9a-f]+|\d+)(?:\.(?:0x[0-9a-f]+|\d+))*$/iD', $host),
                422, '服务主机名无效。');
        }
    }

    private function checkAddress(string $ip, bool $allowPrivate): void
    {
        // 即使明确放行内网，也不放行云元数据、链路本地及可携带 IPv4 目标的过渡地址。
        $forbidden = ['169.254.0.0/16', '100.100.100.200', 'fd00:ec2::254', 'fe80::/10',
            '::ffff:0:0/96', '::ffff:0:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16', '2001::/32',
            '0.0.0.0/8', '224.0.0.0/3', 'ff00::/8'];
        abort_if(!filter_var($ip, FILTER_VALIDATE_IP) || IpUtils::checkIp($ip, $forbidden)
            || (IpUtils::checkIp($ip, '::/96') && !IpUtils::checkIp($ip, '::1'))
            || (!$allowPrivate && (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
                || IpUtils::checkIp($ip, IpUtils::PRIVATE_SUBNETS))), 422, '服务地址不在允许访问的网络范围内。');
    }

    private function resolve(string $url, bool $allowPrivate): array
    {
        $this->validateEndpoint($url, $allowPrivate);
        $parts = parse_url($url);
        $host = strtolower($parts['host']);
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) return [];

        $records = @dns_get_record($host.'.', DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if ($ip === null) continue;
            $this->checkAddress($ip, $allowPrivate);
            $addresses[] = str_contains($ip, ':') ? '['.$ip.']' : $ip;
        }
        abort_unless($addresses, 422, '无法解析服务地址。');
        $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);
        // 仅向 cURL 提供已核验的 IP，保留原始主机名用于 Host、SNI 和证书检查。
        return [$host.':'.$port.':'.$addresses[0]];
    }

    public function validateAuth(string $type, ?string $header): void
    {
        abort_unless(in_array($type, ['none', 'bearer', 'header'], true), 422, '不支持此认证方式。');
        if ($type !== 'header') return;
        // 认证头不得控制主机、代理、消息分帧或改写请求方法。
        abort_unless(is_string($header) && strlen($header) <= 80
            && preg_match('/^(?:authorization|(?:[a-z0-9]+-)*(?:token|key|secret|signature|auth|apikey))$/iD', $header),
            422, '请使用有效的认证头名称，例如 X-API-Key。');
    }

    public function encryptSecret(#[\SensitiveParameter] string $token, string $authType): string
    {
        $this->validateSecret($token, $authType);
        return Crypt::encryptString(json_encode(['token' => $token], JSON_THROW_ON_ERROR));
    }

    private function validateSecret(#[\SensitiveParameter] string $token, string $authType): void
    {
        abort_unless($token !== '' && $token === trim($token) && strlen($token) <= 4096
            && preg_match('/^[\x20-\x7e]+$/D', $token) && ($authType !== 'bearer' || !str_contains($token, ' ')),
            422, '认证密钥无效。');
    }

    public function request(
        string $method, string $url, array $payload, bool $allowPrivate, int $timeout,
        string $authType = 'none', ?string $authHeader = null, ?string $encryptedSecrets = null, array $mcpHeaders = [],
        ?callable $onSseChunk = null,
    ): Response {
        abort_unless(extension_loaded('curl'), 503, '服务器未启用安全连接组件。');
        abort_unless(in_array($method, ['GET', 'POST'], true) && $timeout >= 1 && $timeout <= 60, 422, '请求方式或超时设置无效。');
        $this->validateAuth($authType, $authHeader);
        $pinned = $this->resolve($url, $allowPrivate);
        $headers = ['Accept' => 'application/json', 'Accept-Encoding' => 'identity'];
        foreach ($mcpHeaders as $key => $value) {
            $staffId = $key === 'x-staff-id' && $url === AiDynamicToolRunner::LEXIANG_URL;
            abort_unless(($staffId || in_array($key, ['Accept', 'Mcp-Session-Id', 'MCP-Protocol-Version'], true))
                && is_string($value) && preg_match('/^[\x20-\x7e]{1,1024}$/D', $value), 502, 'MCP 头信息无效。');
            $headers[$key] = $value;
        }
        $token = $received = $completed = null;
        try {
            if ($authType !== 'none') {
                $token = json_decode(Crypt::decryptString((string) $encryptedSecrets), true, 4, JSON_THROW_ON_ERROR)['token'];
                $this->validateSecret($token, $authType);
                if ($authType === 'bearer') $headers['Authorization'] = 'Bearer '.$token;
                else $headers[$authHeader] = $token;
            }
            // 避免环境代理、重定向或连接池复用绕过 DNS 固定。拒绝压缩，限制无 Content-Length 的 SSE 传输。
            $options = ['verify' => true, 'proxy' => '', 'decode_content' => false, 'curl' => [
                CURLOPT_RESOLVE => $pinned, CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => $allowPrivate ? CURLPROTO_HTTPS | CURLPROTO_HTTP : CURLPROTO_HTTPS,
                CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true, CURLOPT_NOPROGRESS => false,
                CURLOPT_XFERINFOFUNCTION => static fn ($ch, $total, $bytes): int => (int) (max($total, $bytes) > self::MAX_BYTES),
            ]];
            if ($onSseChunk !== null) {
                // Guzzle 在收到完整 HTTP 头后创建 PSR 响应，使用该响应原有的缓冲区，保留会话头。
                $options['on_headers'] = static function (ResponseInterface $head) use (&$received): void {
                    $received = $head;
                };
                $options['curl'][CURLOPT_WRITEFUNCTION] = static function ($ch, string $chunk) use (&$received, &$completed, $onSseChunk): int {
                    if (!$received || $received->getBody()->tell() + strlen($chunk) > self::MAX_BYTES) return 0;
                    $written = $received->getBody()->write($chunk);
                    if ($written === strlen($chunk) && $received->getStatusCode() >= 200 && $received->getStatusCode() < 300
                        && str_starts_with(strtolower($received->getHeaderLine('Content-Type')), 'text/event-stream')
                        && $onSseChunk($chunk) !== null) {
                        // 只在匹配请求 ID 的完整事件到达后中断传输，避免长连接保持打开直至超时。
                        $completed = $received;
                        return 0;
                    }
                    return $written;
                };
            }
            $client = Http::withHeaders($headers)->setHandler(new CurlHandler())
                ->connectTimeout(min(5, $timeout))->timeout($timeout)->withoutRedirecting()->withOptions($options);
            $response = $method === 'GET' ? $client->get($url, $payload) : $client->post($url, $payload);
        } catch (Throwable) {
            // 外部异常可能含明文、完整地址或业务参数，禁止把原文写入连接器状态或回传模型。
            abort_unless($completed, 502, '外部服务连接失败，请检查认证、网络和超时设置。');
            $response = new Response($completed);
        }
        $body = $response->body();
        abort_unless($response->successful() && strlen($body) <= self::MAX_BYTES, 502, '外部服务响应异常。');
        // 禁止将回显的认证头或会话 ID 当作检索结果、工具说明或可持久化的参数定义。
        $credentials = [$token, $mcpHeaders['Mcp-Session-Id'] ?? null];
        if ($token !== null && preg_match('/^(?:Bearer|Basic) (.+)$/i', $token, $match)) $credentials[] = $match[1];
        $body = preg_replace_callback('/\\\\u00([0-7][0-9a-f])/i', static fn ($m) => chr(hexdec($m[1])), str_replace('\/', '/', $body));
        foreach ($credentials as $secret) {
            if ($secret === null) continue;
            abort_if(str_contains($body, $secret) || str_contains($body, substr(json_encode($secret, JSON_UNESCAPED_SLASHES), 1, -1))
                || str_contains($body, rawurlencode($secret)), 502, '响应包含敏感认证信息，已拦截。');
        }
        return $response;
    }
}
