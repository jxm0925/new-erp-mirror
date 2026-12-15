<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\AiTool;
use Illuminate\Support\Facades\Validator;

final class AiDifyKnowledgeService
{
    public const DEFAULT_LIMIT = 10;
    public const MAX_LIMIT = 50;
    private const CONTENT_LIMIT = 12000;
    private const ITEM_LIMIT = 16000;
    private const PAYLOAD_LIMIT = 60000;

    public function __construct(
        private readonly AiOutboundHttp $http,
        private readonly AiToolOutput $output,
        private readonly AiOssMediaSigner $signer,
    ) {}

    public function validateConfig(array $config): array
    {
        $config += [
            'search_method' => 'hybrid_search', 'score_threshold' => null, 'max_limit' => self::MAX_LIMIT,
            'timeout_sec' => 20, 'allow_private_network' => true, 'oss_sign_enabled' => true,
            'oss_allowed_prefix' => 'kb/', 'oss_sign_ttl_sec' => 1800,
        ];
        $rules = [
            'allowed_roles' => 'sometimes|array|list|max:50',
            'base_url' => 'required|string|max:500',
            'dataset_id' => ['required', 'string', 'regex:/\A[a-zA-Z0-9_-]{8,80}\z/D'],
            'search_method' => 'required|string|in:hybrid_search,semantic_search,full_text_search,keyword_search',
            'score_threshold' => 'nullable|numeric|between:0,1',
            'max_limit' => 'sometimes|integer|between:1,'.self::MAX_LIMIT,
            'timeout_sec' => 'required|integer|between:5,60',
            'allow_private_network' => 'required|boolean',
            'oss_sign_enabled' => 'required|boolean',
            'oss_allowed_prefix' => 'nullable|string',
            'oss_sign_ttl_sec' => 'required|integer|between:60,3600',
        ];
        abort_if(array_diff_key($config, $rules), 422, '存在不支持的 Dify 知识库配置。');
        if ($config['score_threshold'] === '') $config['score_threshold'] = null;
        Validator::make($config, $rules + ['allowed_roles.*' => 'required|string|distinct:strict|max:120'])->validate();

        $config['base_url'] = rtrim($config['base_url'], '/');
        $config['allow_private_network'] = (bool) $config['allow_private_network'];
        $config['oss_sign_enabled'] = (bool) $config['oss_sign_enabled'];
        $config['max_limit'] = (int) $config['max_limit'];
        $config['timeout_sec'] = (int) $config['timeout_sec'];
        $config['oss_sign_ttl_sec'] = (int) $config['oss_sign_ttl_sec'];
        if ($config['score_threshold'] !== null) $config['score_threshold'] = (float) $config['score_threshold'];
        if ($config['oss_sign_enabled'] || filled($config['oss_allowed_prefix'])) {
            $config['oss_allowed_prefix'] = $this->signer->normalizePrefix($config['oss_allowed_prefix'] ?? '');
        }
        $this->http->validateEndpoint($config['base_url'], $config['allow_private_network']);
        $this->http->validateEndpoint($this->retrieveUrl($config), $config['allow_private_network']);
        return $config;
    }

    private function retrieveUrl(array $config): string
    {
        $base = $config['base_url'];
        if (!str_ends_with((string) parse_url($base, PHP_URL_PATH), '/v1')) $base .= '/v1';
        return $base.'/datasets/'.$config['dataset_id'].'/retrieve';
    }

    public function retrieve(AiTool $tool, array $args): array
    {
        $config = $this->validateConfig($tool->config_json ?? []);
        abort_if(array_diff(array_keys($args), ['keyword', 'limit']), 422);
        Validator::make($args, [
            'keyword' => 'required|string|max:500',
            'limit' => 'sometimes|required|integer|between:1,'.self::MAX_LIMIT,
        ])->validate();
        // 旧配置中的 max_limit 仅为兼容已保存的工具，实际 top_k 与公开工具参数保持一致。
        $limit = (int) ($args['limit'] ?? self::DEFAULT_LIMIT);
        $retrievalModel = [
            'search_method' => $config['search_method'],
            'reranking_enable' => false,
            'top_k' => $limit,
            'score_threshold_enabled' => $config['score_threshold'] !== null,
        ];
        if ($config['score_threshold'] !== null) $retrievalModel['score_threshold'] = $config['score_threshold'];
        $payload = ['query' => trim($args['keyword']), 'retrieval_model' => $retrievalModel];
        $response = $this->http->request(
            'POST', $this->retrieveUrl($config), $payload, $config['allow_private_network'], $config['timeout_sec'],
            'bearer', null, $tool->encrypted_secrets,
        );
        $body = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
        $records = $body['records'] ?? $body;
        abort_unless(is_array($records) && array_is_list($records), 502, 'Dify 检索响应格式异常。');

        $items = $warnings = [];
        $truncated = count($records) > $limit;
        // 投影会丢掉外围密级，必须先检查记录、段落和文档，不能让 L3 的正文单独流出。
        if ($this->output->isL3($body)) $records = [];
        foreach (array_slice($records, 0, $limit) as $record) {
            if (!is_array($record) || $this->output->isL3($record)) continue;
            $segment = (array) ($record['segment'] ?? []);
            $document = (array) ($record['document'] ?? []);
            $segmentDocument = (array) ($segment['document'] ?? []);
            if ($this->output->isL3($segment) || $this->output->isL3($document) || $this->output->isL3($segmentDocument)) continue;

            $name = $segmentDocument['name'] ?? $document['name'] ?? '';
            $content = $segment['content'] ?? $record['content'] ?? '';
            $score = $record['score'] ?? null;
            $item = [
                'document_name' => $this->output->sanitizeSecretsOnly(is_string($name) ? $name : ''),
                'content' => $this->output->sanitizeSecretsOnly(is_string($content) ? $content : ''),
                'score' => is_numeric($score) && is_finite((float) $score) ? round((float) $score, 4) : null,
            ];
            if ($config['oss_sign_enabled']) {
                // 长文末尾的媒体也要进入 media_links。先签名再裁正文，限制单条可展开的 URL 总量。
                $signed = $this->signer->signInText(
                    $item['content'], $config['oss_allowed_prefix'], $config['oss_sign_ttl_sec'], self::ITEM_LIMIT,
                );
                $item['content'] = $signed['content'];
                if ($signed['media_links']) $item['media_links'] = $signed['media_links'];
                if ($signed['warning']) $warnings[] = $signed['warning'];
            }
            $items[] = $item;
        }

        $data = ['items' => $items, 'total' => count($items),
            'oss_signed_ttl_sec' => $config['oss_sign_enabled'] ? $config['oss_sign_ttl_sec'] : null];
        if ($warnings) $data['oss_warning'] = implode(' ', array_unique($warnings));
        if ($truncated) $data['truncated'] = true;
        return $data;
    }

    private function clipText(string $text, int $limit, bool &$truncated, ?int $jsonBudget = null): string
    {
        $length = mb_strlen($text);
        if ($length <= $limit && ($jsonBudget === null || $this->jsonLength($text) - 2 <= $jsonBudget)) return $text;
        $truncated = true;
        $end = min($length, $limit) - 1;
        // 换行、引号等转义后占多字。空字符串的两个引号已计入记录，只计算正文增加的长度。
        if ($jsonBudget !== null && $this->jsonLength(mb_substr($text, 0, $end).'…') - 2 > $jsonBudget) {
            $start = 0;
            while ($start < $end) {
                $mid = intdiv($start + $end + 1, 2);
                if ($this->jsonLength(mb_substr($text, 0, $mid).'…') - 2 <= $jsonBudget) $start = $mid;
                else $end = $mid - 1;
            }
        }
        // 切点落在占位符或签名中时回退到链接起点，避免发出残缺 URL。
        $head = mb_substr($text, 0, $end);
        return preg_replace('~(?:https?|oss)://[^\s"\'<>\]\)），。、；：！？]*\z~iu', '', $head).'…';
    }

    private function jsonLength(array|string $data): int
    {
        return mb_strlen(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** 按最终 JSON 的字符数限长，签名 URL 只能整条保留或舍弃。 */
    public function compact(array $data): array
    {
        $truncated = $data['truncated'] ?? false;
        foreach ($data['items'] as &$item) {
            $links = $item['media_links'] ?? [];
            unset($item['media_links']);
            $content = $item['content'];
            $item['content'] = '';
            $needed = $this->jsonLength(mb_substr($content, 0, self::CONTENT_LIMIT)) - 2;
            if ($this->jsonLength($item) + $needed > self::ITEM_LIMIT) {
                $item['document_name'] = $this->clipText($item['document_name'], 120, $truncated);
            }
            // 首条完整媒体链接可以占用部分正文空间，其余链接只用剩余空间。
            foreach ($links as $link) {
                $candidate = $item;
                $candidate['media_links'][] = $link;
                $available = self::ITEM_LIMIT - $this->jsonLength($candidate);
                if ($available < 1 || (isset($item['media_links']) && $available < $needed)) {
                    $truncated = true;
                    continue;
                }
                $item = $candidate;
            }
            $item['content'] = $this->clipText($content, self::CONTENT_LIMIT, $truncated, self::ITEM_LIMIT - $this->jsonLength($item));
        }
        unset($item);
        if ($truncated) $data['truncated'] = true;
        while ($this->jsonLength($data) > self::PAYLOAD_LIMIT && $data['items']) {
            array_pop($data['items']);
            $data['truncated'] = true;
        }
        $data['total'] = count($data['items']);
        return $data;
    }
}
