<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\AiTool;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AiDifyKnowledgeService
{
    public const READ_ONLY_NOTICE = '企业知识库仅支持只读检索，严禁在 AI 工作台上传或修改企业知识库；如需向企业知识库入库资料，请使用专用 SKILL 工具（AI 工作台仅支持对话临时附件与本人私有的「我的个人知识库」）。';
    public const DEFAULT_LIMIT = 10;
    public const MAX_LIMIT = 50;
    private const READ_LIMIT = 20;
    private const ID_PATTERN = '/\A[a-zA-Z0-9_-]{8,80}\z/D';
    private const ID_RULE = 'regex:'.self::ID_PATTERN;
    private const DATASET_LIMIT = 20;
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
            'dataset_scope' => 'sometimes|required|string|in:all,selected',
            'dataset_ids' => 'nullable|array|list|max:50',
            'dataset_id' => ['nullable', 'string', self::ID_RULE],
            'dataset_names' => 'nullable|array|max:50',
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
        Validator::make($config, $rules + [
            'allowed_roles.*' => 'required|string|distinct:strict|max:120',
            'dataset_ids.*' => ['required', 'string', self::ID_RULE, 'distinct:strict'],
            'dataset_names.*' => 'string|max:120',
        ])->validate();

        // 旧工具只有 dataset_id，编辑或执行时不能因缺少新字段扩大到整个工作区。
        $ids = $config['dataset_ids'] ?? [];
        if (isset($config['dataset_id']) && !in_array($config['dataset_id'], $ids, true)) {
            abort_unless(preg_match(self::ID_PATTERN, $config['dataset_id']), 422, '知识库 ID 无效。');
            $ids[] = $config['dataset_id'];
        }
        $config['dataset_scope'] ??= $ids ? 'selected' : 'all';
        if ($config['dataset_scope'] === 'all') {
            $ids = [];
        } else {
            abort_unless($ids, 422, '指定知识库模式请至少选择一个知识库。');
            abort_if(count($ids) > 50, 422, '最多可指定 50 个知识库。');
        }
        $names = [];
        foreach ($config['dataset_names'] ?? [] as $id => $name) {
            // PHP 数组会将纯数字 ID 转为整数键，比较时还原为字符串。
            $id = (string) $id;
            abort_unless(preg_match(self::ID_PATTERN, $id) && is_string($name)
                && !preg_match('/[\x00-\x1f\x7f]/', $name), 422, '知识库名称或 ID 无效。');
            if (in_array($id, $ids, true)) $names[$id] = $this->datasetName($name);
        }
        $config['dataset_ids'] = $ids;
        $config['dataset_id'] = count($ids) === 1 ? $ids[0] : null;
        $config['dataset_names'] = $names;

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
        $url = $this->datasetsUrl($config['base_url']);
        $this->http->validateEndpoint($url, $config['allow_private_network']);
        $id = str_repeat('a', 80);
        $this->http->validateEndpoint("$url/$id/documents/$id/segments", $config['allow_private_network']);
        return $config;
    }

    public static function isMultiDataset(array $config): bool
    {
        return ($config['dataset_scope'] ?? null) === 'all' || count($config['dataset_ids'] ?? []) > 1;
    }

    private function datasetsUrl(string $base): string
    {
        if (!str_ends_with((string) parse_url($base, PHP_URL_PATH), '/v1')) $base .= '/v1';
        return $base.'/datasets';
    }

    private function datasetName(mixed $name): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/', ' ', $this->safeText($name))), 0, 120);
    }

    public function listWorkspaceDatasets(string $baseUrl, bool $allowPrivate, int $timeoutSec, string $encryptedSecrets): array
    {
        $baseUrl = rtrim($baseUrl, '/');
        $url = $this->datasetsUrl($baseUrl);
        $this->http->validateEndpoint($baseUrl, $allowPrivate);
        $this->http->validateEndpoint($url, $allowPrivate);
        $items = [];
        for ($page = 1; $page <= 2; ++$page) {
            $response = $this->http->request(
                'GET', $url, ['page' => $page, 'limit' => 100], $allowPrivate, $timeoutSec, 'bearer', null, $encryptedSecrets,
            );
            $body = (array) json_decode($response->body(), false, 64);
            if ($this->output->isL3($body)) return ['items' => [], 'total' => 0, 'has_more' => false];
            abort_unless(is_array($body['data'] ?? null), 502, 'Dify 知识库列表响应格式异常。');
            foreach (array_slice($body['data'], 0, 100) as $row) {
                $row = (array) $row;
                $id = $row['id'] ?? null;
                if (!is_string($id) || !preg_match(self::ID_PATTERN, $id) || $this->output->isL3($row)) continue;
                $items[$id] = [
                    'id' => $id, 'name' => $this->datasetName($row['name'] ?? ''),
                    'description' => mb_substr($this->safeText($row['description'] ?? ''), 0, 500),
                    'document_count' => is_numeric($row['document_count'] ?? null) ? max(0, (int) $row['document_count']) : null,
                    'word_count' => is_numeric($row['word_count'] ?? null) ? max(0, (int) $row['word_count']) : null,
                ];
            }
            $hasMore = ($body['has_more'] ?? false) === true;
            if (!$hasMore) break;
        }
        $total = $hasMore && is_int($body['total'] ?? null) ? max($body['total'], count($items)) : count($items);
        return ['items' => array_values($items), 'total' => $total, 'has_more' => $hasMore];
    }

    public function execute(AiTool $tool, array $args): array
    {
        return match ($args['action'] ?? 'retrieve') {
            'retrieve' => $this->retrieve($tool, $args),
            'read_document', 'list_documents' => $this->documentPage($tool, $args),
            default => abort(422, '不支持此知识库查询方式。'),
        };
    }

    /**
     * 显式指定库时也必须在服务端核对范围。全部模式每次读取实时列表，不能信任编辑器缓存的名称或模型传来的 ID。
     * 跨库目录保留空库和超出遍历上限的摘要，便于用户指定其中一个库继续浏览。
     */
    private function resolveDatasets(AiTool $tool, array $config, ?string $id, bool $catalog = false): array
    {
        $all = $config['dataset_scope'] === 'all';
        $cross = $id === null && self::isMultiDataset($config);
        $warnings = $datasets = $metadata = [];
        $ids = $config['dataset_ids'];
        if ($all || ($cross && $catalog)) {
            $workspace = $this->listWorkspaceDatasets(
                $config['base_url'], $config['allow_private_network'], $config['timeout_sec'], $tool->encrypted_secrets,
            );
            $metadata = array_column($workspace['items'], null, 'id');
            if ($all) {
                $ids = array_column($workspace['items'], 'id');
            } else {
                // 目录已取得实时密级过滤结果，不能再把列表中不可见的库按手填 ID 补回来。
                $ids = array_filter($ids, fn ($key) => isset($metadata[$key]));
                if (count($ids) < count($config['dataset_ids'])) {
                    $warnings[] = '部分指定知识库不在当前可见列表中，未计入本次目录。';
                }
            }
            if ($workspace['has_more'] && $cross && ($all || $warnings)) {
                $warnings[] = '工作区列表仅获取前 200 个知识库。';
            }
        }
        if ($id !== null) {
            abort_unless(in_array($id, $ids, true), 422, '指定的知识库不在当前工具可用范围内。');
            $ids = [$id];
        }
        foreach ($ids as $key) {
            $datasets[] = [
                'dataset_id' => $key,
                'dataset_name' => $metadata[$key]['name'] ?? $config['dataset_names'][$key] ?? '',
                'document_count' => $metadata[$key]['document_count'] ?? null,
            ];
        }
        $targets = $cross ? array_values(array_filter($datasets, fn ($row) => $row['document_count'] !== 0)) : $datasets;
        if (count($targets) > self::DATASET_LIMIT) {
            $targets = array_slice($targets, 0, self::DATASET_LIMIT);
            $warnings[] = '本次仅查询前 20 个知识库，请指定 dataset_id 缩小范围。';
        }
        return [$targets, $datasets, $warnings];
    }

    private function queryWarnings(array $warnings, int $failures, int $attempted): array
    {
        abort_if($attempted && $failures === $attempted, 502, 'Dify 知识库查询全部失败，请检查连接与权限。');
        if ($failures) $warnings[] = "有 {$failures} 个知识库查询失败，仅返回成功结果。";
        return $warnings ? ['truncated' => true, 'warning' => implode(' ', $warnings)] : [];
    }

    public function retrieve(AiTool $tool, array $args): array
    {
        abort_if(array_diff(array_keys($args), ['action', 'keyword', 'limit', 'dataset_id']), 422);
        // 兼容旧调用方传入的整数字符串，避免普通 integer 规则把 true 当成 1。
        if (is_string($args['limit'] ?? null) && filter_var($args['limit'], FILTER_VALIDATE_INT) !== false) {
            $args['limit'] = (int) $args['limit'];
        }
        Validator::make($args, [
            'action' => 'sometimes|required|string|in:retrieve',
            'keyword' => 'required|string|max:500',
            'dataset_id' => ['sometimes', 'required', 'string', self::ID_RULE],
            'limit' => 'sometimes|required|integer:strict|between:1,'.self::MAX_LIMIT,
        ])->validate();
        $config = $this->validateConfig($tool->config_json ?? []);
        $multi = self::isMultiDataset($config);
        [$targets, , $warnings] = $this->resolveDatasets($tool, $config, $args['dataset_id'] ?? null);
        $limit = $args['limit'] ?? self::DEFAULT_LIMIT;
        $retrievalModel = [
            'search_method' => $config['search_method'],
            'reranking_enable' => false,
            'top_k' => count($targets) <= 3 ? $limit : min($limit, 10),
            'score_threshold_enabled' => $config['score_threshold'] !== null,
        ];
        if ($config['score_threshold'] !== null) $retrievalModel['score_threshold'] = $config['score_threshold'];
        $payload = ['query' => trim($args['keyword']), 'retrieval_model' => $retrievalModel];

        $hits = $items = $ossWarnings = [];
        $failures = 0;
        $truncated = false;
        foreach ($targets as $target) {
            try {
                $batch = $this->retrieveDataset($tool, $config, $target, $payload, $truncated);
            } catch (HttpExceptionInterface $e) {
                if (!$multi || isset($args['dataset_id'])) throw $e;
                ++$failures;
                continue;
            }
            // 先按原始分数排出跨库前 N 条，再脱敏与签名，避免为大量落选片段生成 OSS 链接。
            $hits = array_merge($hits, $batch);
            if ($multi && !isset($args['dataset_id'])) {
                usort($hits, fn ($a, $b) => ($b['score'] ?? -INF) <=> ($a['score'] ?? -INF));
            }
            if (count($hits) > $limit) {
                $truncated = true;
                $hits = array_slice($hits, 0, $limit);
            }
        }
        $status = $this->queryWarnings($warnings, $failures, count($targets));
        foreach ($hits as $hit) {
            $segment = $hit['segment'];
            unset($hit['segment']);
            if ($hit['score'] !== null) $hit['score'] = round($hit['score'], 4);
            $items[] = $hit + $this->segmentItem($segment, $config, $ossWarnings);
        }
        $ids = $multi ? 'dataset_id 和 document_id' : 'document_id';
        $data = [
            'action' => 'retrieve', 'items' => $items, 'total' => count($items),
            'usage_hint' => '若命中片段不完整，请传 action="read_document" 与 '.$ids.' 分页读取完整文档；若结果含 document_links 或 media_links，请在回答中保留完整云端文档或音视频参考链接。',
        ] + $status + $this->signingInfo($config, $ossWarnings);
        if ($truncated) $data['truncated'] = true;
        return $data;
    }

    private function retrieveDataset(AiTool $tool, array $config, array $target, array $payload, bool &$truncated): array
    {
        $url = $this->datasetsUrl($config['base_url']).'/'.$target['dataset_id'].'/retrieve';
        $response = $this->http->request(
            'POST', $url, $payload, $config['allow_private_network'], $config['timeout_sec'],
            'bearer', null, $tool->encrypted_secrets,
        );
        $body = json_decode($response->body(), false, 64);
        $records = $body->records ?? $body;
        abort_unless(is_array($records), 502, 'Dify 检索响应格式异常。');
        if ($this->output->isL3((array) $body)) return [];
        $limit = $payload['retrieval_model']['top_k'];
        if (count($records) > $limit) $truncated = true;
        $items = [];
        // 投影会丢掉外围密级，必须先检查记录、段落和文档，不能让 L3 的正文单独流出。
        foreach (array_slice($records, 0, $limit) as $record) {
            if (!is_object($record)) continue;
            $record = (array) $record;
            if ($this->output->isL3($record)) continue;
            $segment = (array) ($record['segment'] ?? []);
            $document = (array) ($record['document'] ?? []);
            $segmentDocument = (array) ($segment['document'] ?? []);
            if ($this->output->isL3($segment) || $this->output->isL3($document) || $this->output->isL3($segmentDocument)) continue;

            $score = $record['score'] ?? null;
            $items[] = [
                'dataset_id' => $target['dataset_id'], 'dataset_name' => $target['dataset_name'],
                'document_id' => $this->safeText($segment['document_id'] ?? $segmentDocument['id'] ?? $document['id'] ?? ''),
                'document_name' => $this->safeText($segmentDocument['name'] ?? $document['name'] ?? ''),
                'segment' => ['content' => $segment['content'] ?? $record['content'] ?? '', 'position' => $segment['position'] ?? null],
                'score' => is_numeric($score) && is_finite((float) $score) ? (float) $score : null,
            ];
        }
        return $items;
    }

    private function documentPage(AiTool $tool, array $args): array
    {
        $read = $args['action'] === 'read_document';
        $rules = [
            'dataset_id' => ['sometimes', 'required', 'string', self::ID_RULE],
            'keyword' => 'nullable|string|max:200',
            'page' => 'sometimes|required|integer:strict|between:1,200',
            'limit' => 'sometimes|required|integer:strict|between:1,'.self::MAX_LIMIT,
        ];
        if ($read) $rules['document_id'] = ['required', 'string', self::ID_RULE];
        abort_if(array_diff_key($args, $rules + ['action' => true]), 422);
        Validator::make($args, $rules)->validate();

        $config = $this->validateConfig($tool->config_json ?? []);
        $multi = self::isMultiDataset($config);
        abort_if($read && $multi && !isset($args['dataset_id']), 422, '跨知识库读取文档时请提供 dataset_id。');
        [$targets, $datasets, $warnings] = $this->resolveDatasets($tool, $config, $args['dataset_id'] ?? null, !$read);
        $page = $args['page'] ?? 1;
        $limit = $args['limit'] ?? ($read ? self::READ_LIMIT : self::DEFAULT_LIMIT);
        $query = ['page' => $page, 'limit' => $limit];
        $keyword = trim($args['keyword'] ?? '');
        if ($keyword !== '') $query['keyword'] = $keyword;
        $data = ['action' => $args['action'], 'page' => $page, 'limit' => $limit];
        if ($read || !$multi || isset($args['dataset_id'])) {
            $target = $targets[0];
            $result = $this->fetchDocumentPage($tool, $config, $target, $query, $args['document_id'] ?? null);
            $data += $result;
            if ($read) {
                return $data + [
                    'dataset_id' => $target['dataset_id'], 'dataset_name' => $target['dataset_name'],
                    'document_id' => $args['document_id'],
                ];
            }
        } else {
            $data['datasets'] = $datasets;
            $data += $this->mergedCatalog($tool, $config, $targets, $query, $warnings);
        }
        $data['usage_hint'] = $multi
            ? '可将 dataset_id 和 document_id 一同传给 action="read_document" 读取全文，或传 dataset_id 只看单库目录。'
            : '找到目标文档后，可传 action="read_document" 与 document_id 分页读取完整内容。';
        return $data;
    }

    private function mergedCatalog(AiTool $tool, array $config, array $targets, array $query, array $warnings): array
    {
        $items = [];
        $total = $failures = 0;
        $limit = $query['limit'];
        $start = ($query['page'] - 1) * $limit;
        $query['limit'] = self::MAX_LIMIT;
        foreach ($targets as $target) {
            try {
                // Dify 的 total 包含被本地密级、停用规则过滤的行。逐页累计可见数，只保留当前全局页，
                // 避免按原始偏移切片造成跨库漏项。整库成功后才合入，失败时不占后续库的位置。
                $query['page'] = 1;
                $visible = 0;
                $slice = [];
                $firstTotal = null;
                $deadline = microtime(true) + $config['timeout_sec'];
                do {
                    $part = $this->fetchDocumentPage($tool, $config, $target, $query);
                    $firstTotal ??= $part['total'];
                    foreach ($part['items'] as $item) {
                        $position = $total + $visible++;
                        if ($position >= $start && $position < $start + $limit) $slice[] = $item;
                    }
                    // 按首屏总量与该库的超时限制翻页，避免异常服务不断放大 total 或反复声明 has_more。
                    abort_if($part['has_more'] && ($query['page'] * $query['limit'] >= $firstTotal || microtime(true) >= $deadline), 502);
                    ++$query['page'];
                } while ($part['has_more']);
                $total += $visible;
                array_push($items, ...$slice);
            } catch (HttpExceptionInterface) {
                // 一库失败时不能将其半页内容或异常中的地址、凭证混进其他库的结果。
                ++$failures;
            }
        }
        return ['items' => $items, 'total' => $total, 'has_more' => $start + $limit < $total]
            + $this->queryWarnings($warnings, $failures, count($targets));
    }

    private function fetchDocumentPage(AiTool $tool, array $config, array $target, array $query, ?string $documentId = null): array
    {
        $url = $this->datasetsUrl($config['base_url']).'/'.$target['dataset_id'].'/documents';
        if ($documentId !== null) $url .= '/'.$documentId.'/segments';
        $response = $this->http->request(
            'GET', $url, $query, $config['allow_private_network'], $config['timeout_sec'],
            'bearer', null, $tool->encrypted_secrets,
        );
        // 保留 JSON 对象与列表的区别，避免把 data: {} 当作正常空页。
        $body = (array) json_decode($response->body(), false, 64);
        $rows = $body['data'] ?? null;
        abort_unless(is_array($rows) && array_is_list($rows), 502, 'Dify 分页响应格式异常。');
        if ($this->output->isL3($body) || $this->output->isL3((array) ($body['document'] ?? []))) {
            $rows = $body = [];
        }

        $items = $warnings = [];
        $limit = $query['limit'];
        foreach (array_slice($rows, 0, $limit) as $row) {
            if (!is_object($row)) continue;
            $row = (array) $row;
            if ($this->output->isL3($row) || ($row['enabled'] ?? true) === false) continue;
            if ($documentId !== null) {
                if (($row['status'] ?? '') === 'error' || $this->output->isL3((array) ($row['document'] ?? []))) continue;
                $items[] = $this->segmentItem($row, $config, $warnings);
            } else {
                $items[] = [
                    'dataset_id' => $target['dataset_id'], 'dataset_name' => $target['dataset_name'],
                    'document_id' => $this->safeText($row['id'] ?? ''),
                    'document_name' => mb_substr($this->safeText($row['name'] ?? ''), 0, 500),
                    'word_count' => is_numeric($row['word_count'] ?? null) ? (int) $row['word_count'] : null,
                    'indexing_status' => mb_substr($this->safeText($row['indexing_status'] ?? ''), 0, 80),
                ];
            }
        }

        $total = is_int($body['total'] ?? null) ? max(0, $body['total']) : count($items);
        $result = [
            'items' => $items, 'total' => $total,
            'has_more' => is_bool($body['has_more'] ?? null) ? $body['has_more'] : $query['page'] * $limit < $total,
        ];
        if (count($rows) > $limit) $result['truncated'] = $result['has_more'] = true;
        if ($documentId !== null) $result += $this->signingInfo($config, $warnings);
        return $result;
    }

    private function safeText(mixed $value): string
    {
        return $this->output->sanitizeSecretsOnly(is_string($value) ? $value : '');
    }

    private function segmentItem(array $segment, array $config, array &$warnings): array
    {
        $item = [
            'segment_position' => is_numeric($segment['position'] ?? null) ? (int) $segment['position'] : null,
            'content' => $this->safeText($segment['content'] ?? ''),
        ];
        if (!$config['oss_sign_enabled']) return $item;

        // 先脱敏再签名、最后裁正文，段尾的完整文档也能通过独立链接取回。
        $signed = $this->signer->signInText(
            $item['content'], $config['oss_allowed_prefix'], $config['oss_sign_ttl_sec'], self::ITEM_LIMIT,
        );
        $item['content'] = $signed['content'];
        foreach ($signed['media_links'] as $link) {
            $link['kind'] = $this->linkKind($link['placeholder']);
            $item['media_links'][] = $link;
            if ($link['kind'] === 'document') $item['document_links'][] = $link;
        }
        if ($signed['warning']) $warnings[] = $signed['warning'];
        return $item;
    }

    private function linkKind(string $placeholder): string
    {
        $path = strtolower(rawurldecode($placeholder));
        if (str_contains($path, '/docs/')) return 'document';
        return match (pathinfo($path, PATHINFO_EXTENSION)) {
            'md', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv' => 'document',
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg' => 'image',
            'mp4', 'mov', 'mkv', 'avi', 'webm' => 'video',
            default => 'file',
        };
    }

    private function signingInfo(array $config, array $warnings): array
    {
        $info = ['oss_signed_ttl_sec' => $config['oss_sign_enabled'] ? $config['oss_sign_ttl_sec'] : null];
        if ($warnings) $info['oss_warning'] = implode(' ', array_unique($warnings));
        return $info;
    }

    public function clipText(string $text, int $limit, bool &$truncated, ?int $jsonBudget = null): string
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
        // 切点也可能落在 https:// 自身。向后看 7 个字符，以免留下半个协议头。
        $tail = substr($head, -7);
        if (preg_match('~(?:https?|oss)://~i', $tail.substr($text, strlen($head), 7), $match, PREG_OFFSET_CAPTURE)) {
            [$scheme, $offset] = $match[0];
            if ($offset < strlen($tail) && $offset + strlen($scheme) > strlen($tail)) {
                $head = substr($head, 0, $offset - strlen($tail));
            }
        }
        return preg_replace('~(?:https?|oss)://[^\s"\'<>\]\)），。、；：！？]*\z~iu', '', $head).'…';
    }

    private function jsonLength(array|string $data): int
    {
        return mb_strlen(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function compactSegment(array $item, bool &$truncated): array
    {
        $content = $item['content'];
        $item['content'] = '';
        if (isset($item['document_name']) && $this->jsonLength($item)
            + $this->jsonLength(mb_substr($content, 0, self::CONTENT_LIMIT)) - 2 > self::ITEM_LIMIT) {
            $item['document_name'] = $this->clipText($item['document_name'], 120, $truncated);
        }

        // 文档也在 media_links 中。先为所有完整文档留位，再放通用列表，
        // 避免前一篇的两份链接挤掉后一篇。按实际 JSON 长度至少给正文省略号留一个字符。
        $groups = ['document_links' => $item['document_links'] ?? [], 'media_links' => $item['media_links'] ?? []];
        unset($item['document_links'], $item['media_links']);
        $remaining = self::ITEM_LIMIT - $this->jsonLength($item);
        foreach ($groups as $key => $links) {
            foreach ($links as $link) {
                // 首项含新字段名和数组括号，其余项只增加分隔逗号。
                $size = isset($item[$key]) ? 1 + $this->jsonLength($link) : $this->jsonLength([$key => [$link]]) - 1;
                if ($size >= $remaining) {
                    $truncated = true;
                    continue;
                }
                $item[$key][] = $link;
                $remaining -= $size;
            }
        }
        $item['content'] = $this->clipText($content, self::CONTENT_LIMIT, $truncated, $remaining);
        return $item;
    }

    /** 按最终 JSON 的字符数限长，保留单库或跨库目录的原始分页总量。 */
    public function compact(array $data): array
    {
        $retrieve = ($data['action'] ?? 'retrieve') === 'retrieve';
        $truncated = $data['truncated'] ?? false;
        $items = $data['items'] ?? [];
        $data['items'] = [];
        if (isset($data['datasets'])) {
            // 海量摘要不能挤掉当前页的文档。先为目录及截断标记留位，至少保留首条正常摘要。
            $datasets = $data['datasets'];
            $data['datasets'] = [];
            $remaining = self::PAYLOAD_LIMIT - $this->jsonLength($data + ['truncated' => true, 'has_more' => true]);
            if ($datasets) {
                $firstSize = min($remaining, $this->jsonLength(reset($datasets)));
                $remaining = max($firstSize, $remaining - ($this->jsonLength($items) - 2));
            }
            foreach ($datasets as $dataset) {
                $size = $this->jsonLength($dataset) + (int) !empty($data['datasets']);
                if ($size > $remaining) {
                    $truncated = true;
                    break;
                }
                $data['datasets'][] = $dataset;
                $remaining -= $size;
            }
        }
        $length = $this->jsonLength($data);
        foreach ($items as $item) {
            if (isset($item['content'])) $item = $this->compactSegment($item, $truncated);
            $size = $this->jsonLength($item);
            $length += $size + (int) !empty($data['items']);
            if ($size > self::ITEM_LIMIT || $length > self::PAYLOAD_LIMIT) break;
            $data['items'][] = $item;
        }
        if ($truncated) $data['truncated'] = true;
        if (count($data['items']) < count($items) || $this->jsonLength($data) > self::PAYLOAD_LIMIT) {
            $data['truncated'] = true;
            if (!$retrieve) $data['has_more'] = true;
            while ($data['items'] && $this->jsonLength($data) > self::PAYLOAD_LIMIT) array_pop($data['items']);
        }
        if ($retrieve) $data['total'] = count($data['items']);
        if ($this->jsonLength($data) > self::PAYLOAD_LIMIT) {
            return ['action' => $data['action'] ?? 'retrieve', 'items' => [], 'truncated' => true, 'has_more' => true]
                + (isset($data['datasets']) ? ['datasets' => []] : []);
        }
        return $data;
    }
}
