<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Services\Erp\CrmAnalysisProvider;
use Throwable;

/** 探测只发送固定白图，不能把用户的图片、问题或会话内容交给候选模型。 */
final class AiVisionProbeService
{
    private const TINY_PNG_DATA_URL = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAACAAAAAgCAIAAAD8GO2jAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAKElEQVRIx+3NQQEAAAQEMPTvfErw2wqsk9SnqWcCgUAgEAgEAoHgygLH8QM9RSN0NwAAAABJRU5ErkJggg==';

    public function probeModel(string $baseUrl, #[\SensitiveParameter] string $apiKey, string $model): string
    {
        return $this->probeTargets([['base_url' => $baseUrl, 'api_key' => $apiKey, 'model' => $model]])[0];
    }

    /** @return array{supported: string[], unsupported: string[], unknown: string[]} */
    public function probeModels(string $baseUrl, #[\SensitiveParameter] string $apiKey, array $models, int $limit = 6): array
    {
        $result = ['supported' => [], 'unsupported' => [], 'unknown' => []];
        $targets = [];
        $seen = [];
        foreach ($models as $model) {
            if (count($targets) >= $limit) break;
            if (!is_string($model)) continue;
            $model = trim($model);
            if ($model === '' || mb_strlen($model) > 120 || isset($seen[$model])) continue;
            $seen[$model] = true;
            $targets[] = ['base_url' => $baseUrl, 'api_key' => $apiKey, 'model' => $model];
        }
        foreach ($this->probeTargets($targets) as $index => $status) {
            $result[$status][] = $targets[$index]['model'];
        }
        return $result;
    }

    /**
     * 跨厂商同样并发，避免逐个超时超过工作台的 20 秒锁。按原始下标返回，不能把同名型号串到另一家。
     * @param list<array{base_url: string, api_key: string, model: string}> $targets
     * @return list<string>
     */
    public function probeTargets(#[\SensitiveParameter] array $targets): array
    {
        $statuses = array_fill(0, count($targets), 'unknown');
        if (!$targets || !function_exists('curl_multi_init')) return $statuses;

        // 两轮共用 18 秒预算，给工作台 20 秒锁内的配置读取、结果落库留出时间。
        $started = hrtime(true);
        $retry = $this->probeBatch($targets, $statuses, 16, false);
        if ($retry) {
            $remaining = (int) floor(18 - (hrtime(true) - $started) / 1e9);
            if ($remaining > 0) $this->probeBatch($retry, $statuses, min(16, $remaining), true);
        }
        return $statuses;
    }

    /** 只返回需要换参数的原下标目标，错误正文随本轮销毁。 */
    private function probeBatch(#[\SensitiveParameter] array $targets, array &$statuses, int $timeout, bool $retry): array
    {
        $multi = curl_multi_init();
        $handles = $bodies = $legacy = $retryTargets = [];
        try {
            foreach ($targets as $index => $target) {
                $key = trim($target['api_key']);
                $base = rtrim($target['base_url'], '/');
                $url = parse_url($base);
                if (($url['scheme'] ?? '') !== 'https' || empty($url['host']) || isset($url['user']) || isset($url['pass'])
                    || isset($url['query']) || isset($url['fragment']) || $key === '' || preg_match('/[\r\n\0]/', $key)) continue;
                $payload = [
                    'model' => CrmAnalysisProvider::normalizeGeminiModelId($base, $target['model']),
                    'stream' => false,
                    'messages' => [['role' => 'user', 'content' => [
                        ['type' => 'text', 'text' => '回复OK'],
                        ['type' => 'image_url', 'image_url' => ['url' => self::TINY_PNG_DATA_URL]],
                    ]]],
                ];
                if ($retry || CrmAnalysisProvider::usesMaxCompletionTokens($target['model'])) {
                    $payload['max_completion_tokens'] = 256;
                } else {
                    $legacy[$index] = true;
                    $payload['max_tokens'] = 16;
                    $payload['temperature'] = 0;
                }
                $ch = curl_init($base.'/chat/completions');
                $bodies[$index] = '';
                if (!$ch || !curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$key, 'Content-Type: application/json', 'Accept: application/json'],
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT => $timeout,
                    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bodies, $index): int {
                        $http = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                        if ($http >= 300) {
                            if ($http === 400 || $http === 422) {
                                $bodies[$index] .= substr($chunk, 0, 4096 - strlen($bodies[$index]));
                            }
                            return strlen($chunk);
                        }
                        if (strlen($bodies[$index]) + strlen($chunk) > 65536) return 0;
                        $bodies[$index] .= $chunk;
                        return strlen($chunk);
                    },
                ])) continue;
                if (curl_multi_add_handle($multi, $ch) === CURLM_OK) $handles[$index] = $ch;
            }
            do {
                $code = curl_multi_exec($multi, $running);
                if ($code !== CURLM_OK) break;
                while ($info = curl_multi_info_read($multi)) {
                    if ($info['result'] !== CURLE_OK) continue;
                    $index = array_search($info['handle'], $handles, true);
                    if ($index === false) continue;
                    $http = (int) curl_getinfo($info['handle'], CURLINFO_RESPONSE_CODE);
                    if (isset($legacy[$index]) && in_array($http, [400, 422], true)
                        && $this->rejectionReason($bodies[$index]) === 'parameter') {
                        $retryTargets[$index] = $targets[$index];
                        continue;
                    }
                    $statuses[$index] = $this->classify($http, $bodies[$index]);
                }
                if ($running && curl_multi_select($multi, 0.5) === -1) usleep(10000);
            } while ($running);
        } catch (Throwable) {
            // 异常可能包含请求头或上游原文。未完成项保留 unknown，不记录、不重试、不覆盖原结论。
        } finally {
            foreach ($handles as $handle) curl_multi_remove_handle($multi, $handle);
            curl_multi_close($multi);
        }
        return $retryTargets;
    }

    private function classify(int $http, #[\SensitiveParameter] string $body): string
    {
        if ($http >= 200 && $http < 300) {
            $json = json_decode($body, true, 32);
            if (!isset($json['error'])) {
                return isset($json['choices'][0]['message']) ? 'supported' : 'unknown';
            }
            if ($http !== 200) return 'unknown';
        } elseif (!in_array($http, [400, 422], true)) {
            return 'unknown';
        }

        // 部分兼容端点用 200 包装错误。只有明确拒图才能持久化为仅支持文本。
        return $this->rejectionReason($body) === 'vision' ? 'unsupported' : 'unknown';
    }

    private function rejectionReason(#[\SensitiveParameter] string $body): string
    {
        $json = json_decode($body, true, 32);
        if (json_last_error() === JSON_ERROR_NONE) {
            $error = $json['error'] ?? null;
        } else {
            // 截断的 JSON、HTML 和请求回显不能当作纯文本错误来推断能力。
            if (preg_match('/^\s*[\[{"<]/', $body)) return 'unknown';
            $error = substr($body, 0, 4096);
        }
        $fields = is_array($error) ? array_intersect_key($error, array_flip(['code', 'type', 'message', 'param'])) : [$error];
        // 字段之间保留分隔，避免型号尾部的 vision 与下一字段的 invalid_request_error 拼成拒图短语。
        $text = str_replace(['_', '"', "'", '`'], ' ', implode(' | ', array_filter($fields, 'is_string')));
        $text = preg_replace('/\s+/', ' ', $text);
        if (preg_match('/api[ -]?key|unauthori[sz]ed|unauthenticated|\bauth\b|authentication|authori[sz]ation|not authori[sz]ed|credentials?'
            .'|forbidden|permission|access denied|no access|not have access|rate[ -]?limit|too many requests|quota|balance|billing|insufficient credits?'
            .'|timed?[ -]?out|does not exist|not found|鉴权|认证|权限|无权|限流|超时|配额|余额|额度|模型不存在/iu', $text)) {
            return 'unknown';
        }

        // 参数错误优先保留 unknown。若同时明确拒图，换参数也无济于事，不能触发第二轮。
        $parameter = preg_match('/\b(?:max (?:completion )?tokens|temperature|reasoning effort|unsupported (?:parameter|value))\b/i', $text);
        $image = '(?:\bimages?\b(?: url)?|\bvision\b|multi[ -]?modal|图像|图片|视觉|多模态)';
        $reject = '(?:unsupported|invalid|not[ -]?(?:support(?:ed)?|allowed|accept(?:ed)?|enabled|permitted)|only supported by|不支持|不允许|无法接收)';
        if (preg_match('/only (?:supports?|accepts?) text|text[ -]only|only text (?:(?:inputs?|messages?) )?(?:is|are) supported|仅支持(?:纯)?文本/iu', $text)
            || (preg_match('/\bunknown variant\b/i', $text) && preg_match('/\bimage url\b/i', $text))
            || (preg_match('/\bcontent\b/i', $text) && preg_match('/invalid type\s*:\s*sequence|(?:expected|must be) (?:a )?string\b/i', $text))
            || preg_match('/'.$reject.'[\s:.-]*(?:(?:input|parameter|content|type|value|of|for)[\s:.-]+){0,3}'.$image.'/iu', $text)
            || preg_match('/'.$image.'(?:[\s-]*(?:inputs?|content|messages?|type|field|is|are|输入|参数|类型|暂|尚)){0,4}[\s:.-]*'.$reject.'/iu', $text)) {
            return $parameter ? 'unknown' : 'vision';
        }
        if ($parameter && is_string($fields['param'] ?? null) && preg_match('/\bimage_url\b/i', $fields['param'])) {
            return 'unknown';
        }
        return $parameter ? 'parameter' : 'unknown';
    }
}
