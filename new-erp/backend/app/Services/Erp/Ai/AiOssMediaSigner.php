<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use AlphaSnow\Flysystem\Aliyun\AliyunFactory;
use Illuminate\Validation\ValidationException;
use League\Flysystem\PathPrefixer;
use OSS\OssClient;
use Throwable;

final class AiOssMediaSigner
{
    // 允许文件名中的成对括号，Markdown 链接的右括号和行文标点留在原文中。
    private const PLACEHOLDER = '~oss://((?:[^\s"\'<>\]()（）。，、；：！？]++|\([^()\s"\'<>\]]*+\)|（[^（）\s"\'<>\]]*+）)++)(?![(（])~u';

    public function normalizePrefix(string $prefix): string
    {
        if (!preg_match('~\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*/?\z~D', $prefix)) {
            throw ValidationException::withMessages(['oss_allowed_prefix' => '请填写合法的 OSS 相对目录前缀，例如 kb/。']);
        }
        // Dify 的目录由管理员配置，不能借公司知识库给个人目录签名（包括已保存的旧配置）。
        $prefix = rtrim($prefix, '/').'/';
        if (str_starts_with($prefix, 'ai-personal-kb/') || str_starts_with($prefix, 'ai-chat-attachments/')) {
            throw ValidationException::withMessages(['oss_allowed_prefix' => '个人知识库和对话附件目录不可用于公司知识库。']);
        }
        return $prefix;
    }

    public function configured(): bool
    {
        $disk = (array) config('filesystems.disks.oss');
        foreach (['access_key_id', 'access_key_secret', 'bucket', 'endpoint'] as $field) {
            if (trim((string) ($disk[$field] ?? '')) === '') return false;
        }
        return empty($disk['security_token']) && !str_starts_with(trim($disk['access_key_id']), 'STS.')
            && !str_contains(strtolower($disk['endpoint']), '-internal.aliyuncs.com');
    }

    /** @return array{content:string, media_links:list<array{placeholder:string, url:string, expires_in:int}>, warning:?string} */
    public function signInText(
        string $content, string $allowedPrefix = 'kb/', int $ttlSec = 1800, ?int $urlBudget = null,
    ): array {
        // 个人服务只传由登录员工 ID 构造的完整目录，绝不允许整个个人库根目录。
        if (!preg_match('~\A(?:ai-personal-kb|ai-chat-attachments)/u[1-9][0-9]*/\z~D', $allowedPrefix)) {
            $allowedPrefix = $this->normalizePrefix($allowedPrefix);
        }
        $ttlSec = max(60, min(3600, $ttlSec));
        $links = [];
        $warning = $client = $disk = null;
        $signed = preg_replace_callback(self::PLACEHOLDER, function (array $match) use (
            $allowedPrefix, $ttlSec, &$links, &$warning, &$client, &$disk, &$urlBudget,
        ): string {
            [$placeholder, $rawKey] = $match;
            // Dify 内容可能密集重复同一占位符。已经超出整条结果容量后不再展开，防止小响应膨胀数十倍。
            if (($urlBudget !== null && $urlBudget <= 0) || ($warning !== null && $client === null)) return $placeholder;
            if (isset($links[$placeholder])) {
                $url = $links[$placeholder]['url'];
                if ($urlBudget !== null) $urlBudget -= strlen($url);
                return $url;
            }
            $key = $this->relativeKey($rawKey, $allowedPrefix);
            if ($key === null) return $placeholder;

            try {
                if ($client === null) {
                    // AppServiceProvider 已应用后台生效配置。只修改本地副本，防止影响 ERP 上传的内网通道。
                    $disk = (array) config('filesystems.disks.oss');
                    if (!$this->configured()) {
                        $warning = 'OSS 公网签名配置不完整或仅有临时凭证，已保留媒体占位符。';
                        return $placeholder;
                    }
                    $disk['internal'] = null;
                    unset($disk['provider'], $disk['security_token']);
                    $client = app(AliyunFactory::class)->createClient($disk);
                }
                // 与 AliyunAdapter::writeStream 使用相同的前缀规则，数据库始终只保留相对键。
                $fullKey = (new PathPrefixer((string) ($disk['prefix'] ?? '')))->prefixPath($key);
                if (strlen($fullKey) > 1023) {
                    $warning = 'OSS 对象路径过长，已保留对应占位符。';
                    return $placeholder;
                }
                $url = $client->signUrl($disk['bucket'], $fullKey, $ttlSec, OssClient::OSS_HTTP_GET);
                $host = strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));
                $query = (string) parse_url($url, PHP_URL_QUERY);
                if ($host === '' || str_ends_with($host, '-internal.aliyuncs.com') || $query === ''
                    || stripos(rawurldecode($query), 'security-token') !== false) {
                    $warning = 'OSS 未返回可用的标准公网签名链接，已保留媒体占位符。';
                    $client = null;
                    return $placeholder;
                }
                if (!empty($disk['use_ssl']) && str_starts_with($url, 'http://')) {
                    $url = 'https://'.substr($url, 7);
                }
                $links[$placeholder] = ['placeholder' => $placeholder, 'url' => $url, 'expires_in' => $ttlSec];
                if ($urlBudget !== null) $urlBudget -= strlen($url);
                return $url;
            } catch (Throwable) {
                // SDK 异常可能携带签名和配置详情，不向对话或 MCP 暴露。
                $warning = 'OSS 媒体签名失败，已保留对应占位符。';
                $client = null;
                return $placeholder;
            }
        }, $content);

        if ($signed === null) {
            return ['content' => $content, 'media_links' => [], 'warning' => 'OSS 媒体占位符解析失败，已保留原文。'];
        }
        return ['content' => $signed, 'media_links' => array_values($links), 'warning' => $warning];
    }

    /** 删除前也按签名时的分段、解码和标点规则识别正文中的引用。 */
    public function referencedKeys(string $content, string $allowedPrefix): array
    {
        if (!str_contains($content, 'oss://'.$allowedPrefix)) return [];
        abort_if(preg_match_all(self::PLACEHOLDER, $content, $matches) === false, 422, '无法识别正文媒体引用。');
        $keys = [];
        foreach ($matches[1] as $rawKey) {
            $key = $this->relativeKey($rawKey, $allowedPrefix);
            if ($key !== null) $keys[$key] = true;
        }
        return array_keys($keys);
    }

    private function relativeKey(string $rawKey, string $allowedPrefix): ?string
    {
        // SDK 对象名最长 1023 字节，先排除即使全部是 %XX 编码也必然超长的路径。
        if (strlen($rawKey) > 3 * 1023 || !str_starts_with($rawKey, $allowedPrefix)
            || preg_match('/%(?![a-f0-9]{2})/i', $rawKey)) return null;

        // 先分段再解码，禁止编码后的分隔符、双重编码及目录穿越被下游重新解释。
        $segments = explode('/', $rawKey);
        foreach ($segments as $index => $segment) {
            $decoded = rawurldecode($segment);
            if ($decoded === '.' || str_contains($decoded, '..') || preg_match('/%[a-f0-9]{2}/i', $decoded)
                || !preg_match('~\A[^/\\\\?#\p{Cc}\p{Cf}]+\z~u', $decoded)) return null;
            $segments[$index] = $decoded;
        }
        return implode('/', $segments);
    }
}
