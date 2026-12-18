<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/** 共享文档解析。对话原件先加密暂存，用户发送时再归档；个人知识库返回正文供员工确认。 */
final class AiAttachmentService
{
    private const CHAT_MAX_CHARS = 12000;
    private const PERSONAL_MAX_CHARS = 50000;

    public function __construct(
        private readonly AiDocumentExtractor $extractor,
        private readonly AiArchiveService $archives,
        private readonly AiAttachmentTempStore $temp,
    ) {}

    public function extract(UploadedFile $file): array
    {
        return $this->extractUpload($file, self::CHAT_MAX_CHARS, true)[0];
    }

    public function extractForPersonalKb(UploadedFile $file, int $maxChars = self::PERSONAL_MAX_CHARS): array
    {
        [$result] = $this->extractUpload($file, max(1, min($maxChars, self::PERSONAL_MAX_CHARS)), false);

        return [
            'name' => $result['metadata']['name'],
            'type' => $result['metadata']['type'],
            'size' => $result['metadata']['size'],
            'text' => $result['text'],
            'truncated' => $result['truncated'],
        ];
    }

    /** 解析正文和识图载荷只进入有时限的加密文件缓存，不放进消息的附件元数据。 */
    private function extractUpload(UploadedFile $file, int $maxChars, bool $allowImage): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        abort_if(in_array($extension, ['zip', 'rar'], true), 422, '压缩包仅支持在 AI 对话工作台临时上传，不能提取到个人知识库。');
        $maxMb = $extension === 'pdf' ? 15 : 5;
        abort_unless($file->isValid() && $file->getSize() > 0 && $file->getSize() <= $maxMb * 1024 * 1024, 422,
            $maxMb === 15 ? 'PDF 文件不超过 15 MB，超大 PDF 请在本地拆分后上传。' : '请选择不超过 5MB 的有效文件。');
        $data = $this->extractor->extract($file->getRealPath(), $extension, $maxChars, $allowImage);
        $metadata = ['name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255),
            'type' => $extension, 'size' => $file->getSize(), 'oss_key' => null, 'kind' => $data['kind']]
            + array_intersect_key($data, array_flip(['width', 'height', 'page_count', 'truncated']));
        $images = $data['images'];
        unset($data['images']);
        return [['supported' => true, 'metadata' => $metadata] + $data, $images];
    }

    public function store(UploadedFile $file, object $actor, ?callable $beforeStoreImage = null): array
    {
        if (in_array(strtolower($file->getClientOriginalExtension()), ['zip', 'rar'], true)) {
            return $this->archives->store($file, $actor);
        }
        [$result, $images] = $this->extractUpload($file, self::CHAT_MAX_CHARS, true);
        // 图片校验后再触发模型检测，避免伪造后缀触发计费或识图不可用时留下无人领取的缓存。
        if ($images && $beforeStoreImage !== null) $beforeStoreImage();
        $id = (string) Str::uuid();
        $this->temp->put($id, (int) $actor->legacy_id, [
            'text' => $result['text'], 'metadata' => $result['metadata'], 'images' => $images,
        ], $file->get());
        return $result + ['extraction_id' => $id, 'expires_in' => AiAttachmentTempStore::TTL];
    }

    public function forTurn(array $ids, object $actor): array
    {
        abort_if(count($ids) > 3, 422, '每轮最多上传 3 份附件。');
        $texts = [];
        $images = [];
        $archives = [];
        $metadata = [];
        $ids = array_values(array_unique($ids));
        foreach ($ids as $id) {
            $row = $this->temp->get($id, (int) $actor->legacy_id);
            $meta = $row['metadata'];
            $metadata[] = $meta;
            if ($meta['kind'] === 'archive') {
                unset($row['metadata']);
                $archives[] = $row;
                continue;
            }
            if (in_array($meta['kind'], ['image', 'scanned_pdf'], true)) {
                foreach ($row['images'] as $index => $image) {
                    $images[] = ['name' => $meta['name'].($meta['kind'] === 'scanned_pdf' ? ' · 图 '.($index + 1) : '')] + $image;
                }
            } else {
                $texts[] = ['name' => $meta['name'], 'text' => $row['text'], 'truncated' => !empty($meta['truncated'])];
            }
        }
        return ['text' => $this->turnText($texts), 'images' => $images,
            'archives' => $archives, 'metadata' => $metadata, 'ids' => $ids];
    }

    private function turnText(array $texts): string
    {
        // 先分配短文档，再平分剩余预算。避免首份长 PDF 吃完本轮额度，后面的附件连文件名都看不到。
        $remaining = self::CHAT_MAX_CHARS;
        $lengths = [];
        foreach ($texts as $index => $file) {
            $remaining -= mb_strlen($file['name']) + 16;
            $lengths[$index] = mb_strlen($file['text']);
        }
        asort($lengths);
        $count = count($texts);
        $parts = [];
        foreach ($lengths as $index => $length) {
            $file = $texts[$index];
            $take = min($length, intdiv($remaining, $count--));
            $remaining -= $take;
            $note = $take < $length || $file['truncated'] ? '（正文已截取）' : '';
            $parts[$index] = '文件：'.$file['name'].$note."\n".mb_substr($file['text'], 0, $take);
        }
        ksort($parts);
        return implode("\n\n", $parts);
    }
}
