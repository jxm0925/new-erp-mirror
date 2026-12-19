<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\AiPersonalDoc;
use App\Services\Erp\AuthContextService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Log, Validator};
use Throwable;

final class AiPersonalKnowledgeService
{
    private const MAX_DOCS = 200;
    private const FILTERS = [
        'keyword' => 'nullable|string|max:200', 'category' => 'nullable|string|max:40',
        'media_type' => 'nullable|string|in:doc,image,video', 'page' => 'sometimes|integer|between:1,1000',
    ];
    private const FIELDS = [
        'title' => 'required|string|max:160', 'category' => 'required|string|max:40',
        'tags_json' => 'nullable|array|list|max:12', 'tags_json.*' => 'required|string|max:30',
        'source_type' => 'required|string|in:manual,upload,mixed', 'source_file_name' => 'nullable|string|max:255',
        'content_text' => 'nullable|string|max:50000', 'status' => 'required|string|in:enabled,disabled',
        'media_json' => 'nullable|array|list|max:10', 'media_json.*' => 'required|array',
        'media_json.*.id' => 'required|string|max:64|distinct:strict',
        'media_json.*.type' => 'required|string|in:image,video,document',
        'media_json.*.name' => 'required|string|max:255',
        'media_json.*.oss_key' => 'required|string|max:1023|distinct:strict',
        'media_json.*.mime_type' => 'required|string|max:80',
        'media_json.*.size_bytes' => 'required|integer|between:1,104857600',
        'media_json.*.caption' => 'nullable|string|max:500',
    ];

    public function __construct(
        private readonly AuthContextService $auth,
        private readonly AiAgentService $agents,
        private readonly AiAttachmentService $attachments,
        private readonly AiPersonalMediaService $media,
        private readonly AiStorageQuotaService $storage,
        private readonly AiOssMediaSigner $signer,
        private readonly AiToolOutput $output,
        private readonly AiToolAudit $audit,
    ) {}

    private function owner(object $actor): int
    {
        abort_unless((int) ($actor->legacy_id ?? 0) > 0, 401, '请先登录 ERP。');
        $this->agents->assertWorkspace($actor, $this->auth->permissionCodes($actor));
        return (int) $actor->legacy_id;
    }

    private function docs(int $uid): Builder
    {
        // 超管、角色和部门范围均不扩大个人库。所有读写（包括软删）只能从这个查询开始。
        return AiPersonalDoc::query()->where('user_legacy_id', $uid)
            ->where('category', '!=', AiPersonalMemoryService::MEMORY_CATEGORY);
    }

    public function summary(object $actor): array
    {
        return $this->quota($this->owner($actor));
    }

    private function quota(int $uid): array
    {
        $row = $this->docs($uid)->selectRaw("COUNT(*) AS total, SUM(status = 'enabled') AS enabled")->first();
        $space = $this->storage->summaryForUser($uid);
        return [
            'total_count' => (int) $row->total, 'enabled_count' => (int) $row->enabled,
            'max_docs' => self::MAX_DOCS, 'media_bytes' => $space['used_bytes'], 'max_media_bytes' => $space['max_bytes'],
            'personal_kb_bytes' => $space['personal_kb_bytes'], 'chat_attachment_bytes' => $space['chat_attachment_bytes'],
            'total_used_bytes' => $space['used_bytes'], 'is_custom_quota' => $space['is_custom_quota'],
        ];
    }

    public function list(array $filters, object $actor): array
    {
        $uid = $this->owner($actor);
        $filters = Validator::make($filters, self::FILTERS + [
            'status' => 'nullable|string|in:enabled,disabled', 'per_page' => 'sometimes|integer|between:1,50',
        ])->validate();
        $query = $this->filtered($uid, $filters)->select([
            'id', 'title', 'category', 'tags_json', 'source_type', 'source_file_name', 'char_count',
            'image_count', 'video_count', 'media_bytes', 'status', 'business_version', 'created_at', 'updated_at',
        ])->selectRaw('LEFT(content_text, 180) AS content_preview, COALESCE(JSON_LENGTH(media_json), 0) AS media_preview_count')
            ->selectRaw("COALESCE(JSON_LENGTH(JSON_SEARCH(media_json, 'all', 'document', NULL, '$[*].type')), 0) AS doc_file_count");
        $page = $query->paginate((int) ($filters['per_page'] ?? 10), ['*'], 'page', (int) ($filters['page'] ?? 1));
        return [
            'items' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'has_more' => $page->hasMorePages(),
            'quota' => $this->quota($uid), 'categories' => $this->docs($uid)->distinct()->orderBy('category')->pluck('category')->all(),
        ];
    }

    private function filtered(int $uid, array $filters): Builder
    {
        $query = $this->docs($uid);
        if (!empty($filters['status'])) $query->where('status', $filters['status']);
        $category = trim($filters['category'] ?? '');
        if ($category !== '') $query->where('category', $category);
        $type = $filters['media_type'] ?? null;
        if ($type === 'doc') {
            // OR 必须在员工、启用状态等限制之内，避免把其他员工的文档原件纳入命中。
            $query->where(fn (Builder $doc) => $doc->where('char_count', '>', 0)
                ->orWhereJsonContains('media_json', ['type' => 'document']));
        } elseif (in_array($type, ['image', 'video'], true)) {
            $query->where($type.'_count', '>', 0);
        }

        $terms = array_unique(preg_split('/[\s,，;；、。]+/u', $filters['keyword'] ?? '', -1, PREG_SPLIT_NO_EMPTY));
        if ($terms) {
            // 只检索用户可读的名称和说明，不让内部对象键、MIME、签名等参与命中。
            // LOCATE 按字面匹配，避免 % 和 _ 被解释为通配符。多词命中累加，同分再按时间排序。
            $labels = "CONCAT_WS('\n', category, tags_json, JSON_EXTRACT(media_json, '$[*].name', '$[*].caption')) COLLATE utf8mb4_unicode_ci";
            $score = "CASE WHEN LOCATE(?, title) > 0 THEN 5 WHEN LOCATE(?, {$labels}) > 0 THEN 3 WHEN LOCATE(?, content_text) > 0 THEN 1 ELSE 0 END";
            $expression = implode(' + ', array_fill(0, count($terms), $score));
            $bindings = [];
            foreach ($terms as $term) array_push($bindings, $term, $term, $term);
            $query->whereRaw('('.$expression.') > 0', $bindings)->orderByRaw('('.$expression.') DESC', $bindings);
        }
        return $query->orderByDesc('updated_at')->orderByDesc('id');
    }

    public function detail(int $id, object $actor): array
    {
        $uid = $this->owner($actor);
        return $this->present($this->docs($uid)->findOrFail($id), $uid);
    }

    private function present(AiPersonalDoc $doc, int $uid): array
    {
        $data = $doc->toArray();
        $data['media_json'] = array_map(fn ($item) => $this->media->preview($item, $uid), $doc->media_json ?? []);
        return $data;
    }

    public function extractDocument(UploadedFile $file, object $actor): array
    {
        $this->owner($actor);
        return $this->attachments->extractForPersonalKb($file);
    }

    public function uploadMedia(UploadedFile $file, object $actor): array
    {
        $uid = $this->owner($actor);
        // 暂存不占用正式额度。先在员工锁内检查实测大小，释放锁后再上传大文件，
        // 保存时重新锁定同一员工，以当前占用复核整篇文档。
        abort_unless($file->isValid(), 422, '请选择有效的附件。');
        DB::transaction(function () use ($uid, $file) {
            $this->storage->lockOwner($uid);
            $this->storage->assertCapacity($uid, (int) $file->getSize());
        });
        return $this->media->upload($file, $uid);
    }

    public function create(array $input, object $actor): array
    {
        $uid = $this->owner($actor);
        $data = $this->attributes($input + ['category' => '工作笔记', 'source_type' => 'manual', 'status' => 'enabled'], $uid);
        $doc = DB::transaction(function () use ($actor, $uid, $data) {
            $this->storage->lockOwner($uid);
            abort_if($this->docs($uid)->count() >= self::MAX_DOCS, 422, '每人最多保存 200 条个人知识。');
            $this->storage->assertCapacity($uid, $data['media_bytes']);
            $this->media->checkNewObjects($data['media_json'], [], $uid);
            $doc = $this->docs($uid)->create(['user_legacy_id' => $uid, 'business_version' => 1] + $data);
            $this->audit->change('create', $doc, $actor);
            return $doc;
        }, 3);
        return $this->present($doc, $uid);
    }

    private function attributes(array $input, int $uid): array
    {
        $data = Validator::make($input, self::FIELDS)->validate();
        $data['title'] = trim($data['title']);
        $data['category'] = trim($data['category']);
        // 与 category 列使用相同的比较规则。单纯的 PHP 字符串比较会漏掉大小写、重音等同值写法。
        abort_if(DB::scalar('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci = ?',
            [$data['category'], AiPersonalMemoryService::MEMORY_CATEGORY]), 422, '该分类为个人记忆保留，请换一个分类名称。');
        $data['tags_json'] = array_values(array_unique(array_map('trim', $data['tags_json'] ?? [])));
        $data['content_text'] = trim($data['content_text'] ?? '');
        $data['char_count'] = mb_strlen($data['content_text']);
        $items = array_map(fn ($item) => $this->media->normalize($item, $uid), $data['media_json'] ?? []);
        abort_if(!$items && $data['content_text'] === '', 422, '请填写正文说明或添加原件、图片、视频附件。');
        // 若解绑附件却保留可签名的正文占位符，空间会被归零但文件仍占用 OSS，且可绕过单条 10 件上限。
        $inline = $this->signer->referencedKeys($data['content_text'], $this->media->prefix($uid));
        abort_if(array_diff($inline, array_column($items, 'oss_key')), 422, '正文引用的个人媒体须同时保留在附件中。');
        $data['media_json'] = $items;
        $data['image_count'] = count(array_filter($items, fn ($item) => $item['type'] === 'image'));
        $data['video_count'] = count(array_filter($items, fn ($item) => $item['type'] === 'video'));
        $data['media_bytes'] = array_sum(array_column($items, 'size_bytes'));
        return $data;
    }

    public function update(int $id, array $input, object $actor): array
    {
        $uid = $this->owner($actor);
        $version = Validator::make($input, ['business_version' => 'required|integer|min:1'])->validate();
        return $this->change($id, (int) $version['business_version'], $actor, $uid, 'update', $input);
    }

    public function setStatus(int $id, array $input, object $actor): array
    {
        $uid = $this->owner($actor);
        $data = Validator::make($input, ['business_version' => 'required|integer|min:1', 'status' => self::FIELDS['status']])->validate();
        return $this->change($id, (int) $data['business_version'], $actor, $uid, 'status', $data);
    }

    public function delete(int $id, int $version, object $actor): array
    {
        return $this->change($id, $version, $actor, $this->owner($actor), 'delete', []);
    }

    private function change(int $id, int $version, object $actor, int $uid, string $action, array $input): array
    {
        $doc = DB::transaction(function () use ($id, $version, $actor, $uid, $action, $input) {
            $this->storage->lockOwner($uid);
            $doc = $this->docs($uid)->withTrashed()->lockForUpdate()->findOrFail($id);
            abort_if($doc->trashed() || $doc->business_version !== $version, 409, '记录已变更或删除，请刷新后重试。');
            $before = array_column($doc->media_json ?? [], 'oss_key');
            if ($action === 'update') {
                $data = $this->attributes($input + $doc->toArray(), $uid);
                $this->storage->assertCapacity($uid, $data['media_bytes'] - $doc->media_bytes);
                $this->media->checkNewObjects($data['media_json'], $before, $uid);
                $doc->fill($data);
            } elseif ($action === 'status') {
                $doc->status = $input['status'];
            } else {
                $doc->deleted_at = now();
            }
            $doc->business_version = $version + 1;
            $doc->updated_at = now();
            $changed = $this->docs($uid)->whereKey($id)->where('business_version', $version)->update($doc->getDirty());
            abort_unless($changed === 1, 409, '记录已变更，请刷新后重试。');
            $this->audit->change($action, $doc, $actor);
            $removed = $doc->trashed() ? $before : array_diff($before, array_column($doc->media_json ?? [], 'oss_key'));
            if ($removed) DB::afterCommit(fn () => $this->cleanup($removed, $uid));
            return $doc;
        }, 3);
        return $doc->trashed() ? ['id' => $id, 'deleted' => true] : $this->present($doc, $uid);
    }

    public function deleteStagingMedia(string $ossKey, object $actor): array
    {
        $uid = $this->owner($actor);
        $this->media->assertOwned($ossKey, $uid);
        $this->cleanup([$ossKey], $uid, true);
        return ['deleted' => true];
    }

    private function cleanup(array $keys, int $uid, bool $staging = false): void
    {
        // 文档事务回滚时绝不能删文件。提交后重新查同一员工的全部引用（含停用文档和正文），
        // 并与保存使用同一把锁，避免两篇共享附件的笔记相互误删。
        try {
            DB::transaction(function () use ($keys, $uid, $staging) {
                $this->storage->lockOwner($uid);
                foreach ($keys as $key) {
                    // 保存时已保证每一个正文引用也存在于 media_json，按 JSON 对象精确比较，避免同名误判。
                    if ($this->docs($uid)->whereJsonContains('media_json', ['oss_key' => $key])->exists()) {
                        abort_if($staging, 409, '该媒体已被个人知识库引用。');
                        continue;
                    }
                    try {
                        $this->media->remove($key, $uid);
                    } catch (Throwable $e) {
                        if ($staging) throw $e;
                        Log::warning('个人知识库媒体清理失败', ['owner' => $uid, 'object_hash' => hash('sha256', $key)]);
                    }
                }
            });
        } catch (Throwable $e) {
            if ($staging) throw $e;
            Log::warning('个人知识库媒体引用复查失败', ['owner' => $uid]);
        }
    }

    public function searchForActor(array $args, object $actor): array
    {
        return $this->searchForAi($args, $actor);
    }

    public function searchForAi(array $args, object $actor): array
    {
        $uid = $this->owner($actor);
        $rules = self::FILTERS + ['limit' => 'sometimes|integer|between:1,50'];
        abort_if(array_diff_key($args, $rules), 422, '不支持该检索参数。');
        $filters = Validator::make($args, $rules)->validate();
        $page = $this->filtered($uid, ['status' => 'enabled'] + $filters)
            ->paginate((int) ($filters['limit'] ?? 10), ['*'], 'page', (int) ($filters['page'] ?? 1));
        $items = [];
        foreach ($page->items() as $doc) {
            $item = $this->searchItem($doc, $uid);
            if ($item) $items[] = $item;
        }
        return [
            'items' => $items, 'total' => $page->total(), 'page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'has_more' => $page->hasMorePages(), 'oss_signed_ttl_sec' => AiPersonalMediaService::TTL,
        ];
    }

    private function searchItem(AiPersonalDoc $doc, int $uid): array
    {
        // 明确的键值凭据先局部遮盖，保留同一笔记的普通段落。结构化 JSON 和其他敏感内容
        // 仍交给统一脱敏器处理，不能把包含 L3 标记的 JSON 拆成单行后再判断。
        $content = $doc->content_text;
        if (!preg_match('/^\s*[\[{]/', $content)) {
            // 只局部替换格式明确的单值 API key。复杂凭据（如带空格的 Bearer）交给统一过滤，
            // 防止只抹掉前缀却留下真正的凭据值。
            $content = preg_replace('~api[_-]?key\h*[:=]\h*(?!bearer\s)(?:"[^"]*"|\'[^\']*\'|[^\s，。；"\']+)(?=\s|[，。；]|\z)~iu', '[已隐藏]', $content);
        }
        $content = $this->output->sanitizeSecretsOnly($content);
        $signed = $this->signer->signInText($content, $this->media->prefix($uid), AiPersonalMediaService::TTL, 60000);
        $links = $documents = [];
        foreach ($doc->media_json ?? [] as $item) {
            $preview = $this->media->preview($item, $uid);
            $link = [
                'type' => $item['type'], 'kind' => $item['type'], 'name' => $item['name'], 'caption' => $item['caption'] ?? '',
                'size_bytes' => (int) $item['size_bytes'],
                'url' => $preview['preview_url'], 'expires_in' => AiPersonalMediaService::TTL,
            ];
            $links[] = $link;
            // 工具预算不足时先裁剪通用媒体列表与正文，独立保留原件的完整签名链接。
            if ($item['type'] === 'document') $documents[] = $link;
        }
        $result = [
            'id' => $doc->id, 'title' => $doc->title, 'category' => $doc->category, 'tags' => $doc->tags_json ?? [],
            'content' => $signed['content'], 'media_links' => $links, 'document_links' => $documents,
            'updated_at' => $doc->updated_at?->toDateTimeString(),
        ];
        if ($signed['warning'] || in_array(null, array_column($links, 'url'), true)) {
            $result['oss_warning'] = '部分媒体暂时无法签名，请稍后重试。';
        }
        return $this->output->sanitizeSecretsOnly($result);
    }
}
