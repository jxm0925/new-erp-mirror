<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** 仅由个人知识库在鉴权后调用。目录和对象元数据都由服务端确定。 */
final class AiPersonalMediaService
{
    public const TTL = 1800;
    private const MIME = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'webp' => 'image/webp', 'gif' => 'image/gif',
        'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
    ];

    public function __construct(private readonly AiOssMediaSigner $signer) {}

    public function prefix(int $uid): string
    {
        return "ai-personal-kb/u{$uid}/";
    }

    public function assertOwned(string $key, int $uid): void
    {
        $prefix = $this->prefix($uid);
        // 只接受上传端生成的单层文件名，拒绝编码、反斜杠、控制字符及所有额外路径段。
        abort_unless(str_starts_with($key, $prefix)
            && preg_match('~\A[0-9]{6}/[0-9a-f-]{36}_[\p{L}\p{N}_-]{1,120}\.[a-z0-9]{3,4}\z~uD', substr($key, strlen($prefix))),
            422, '媒体路径无效或不属于当前员工。');
    }

    public function upload(UploadedFile $file, int $uid, int $remaining): array
    {
        abort_unless($file->isValid() && $file->getSize() > 0, 422, '请选择有效的媒体文件。');
        $size = $file->getSize();
        $extension = strtolower($file->getClientOriginalExtension());
        $mime = self::MIME[$extension] ?? null;
        abort_unless($mime && $mime === $file->getMimeType(), 422, '仅支持真实格式与扩展名一致的 JPG、PNG、WebP、GIF、MP4、MOV 或 WebM 文件。');
        $type = str_starts_with($mime, 'image/') ? 'image' : 'video';
        abort_if($size > ($type === 'image' ? 15 : 100) * 1024 * 1024, 422, '图片不得超过 15 MB，视频不得超过 100 MB。');
        abort_if($size > $remaining, 422, '个人知识库媒体空间不足。');

        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        abort_unless(mb_check_encoding($name) && mb_strlen($name) <= 255, 422, '文件名无效或超过 255 字。');
        $base = preg_replace('~[^\p{L}\p{N}_-]+~u', '_', pathinfo($name, PATHINFO_FILENAME));
        $stored = Str::uuid().'_'.(mb_substr($base, 0, 120) ?: 'file').'.'.$extension;
        $directory = $this->prefix($uid).now()->format('Ym');
        $key = $directory.'/'.$stored;
        $item = ['type' => $type, 'name' => $name, 'oss_key' => $key, 'mime_type' => $mime, 'size_bytes' => $size, 'caption' => ''];
        $item['id'] = $this->mediaId($item, app('encrypter')->getKey());
        $this->assertOwned($key, $uid);
        try {
            // Flysystem 自行应用 oss.prefix。上传、删除及签名入口均传同一相对键。
            $path = Storage::disk('oss')->putFileAs($directory, $file, $stored, ['visibility' => 'private']);
        } catch (Throwable) {
            abort(503, '媒体上传失败，请稍后重试。');
        }
        abort_unless($path === $key, 503, '媒体上传未完成。');
        // 从上传完成时计算有效期，避免大视频传输消耗预览时间。签名失败时客户端拿不到清理键。
        $preview = $this->preview($item, $uid);
        if (!$preview['preview_url']) {
            try {
                $this->remove($key, $uid);
            } catch (Throwable) {
                Log::warning('个人知识库暂存媒体清理失败', ['owner' => $uid, 'object_hash' => hash('sha256', $key)]);
            }
            abort(503, '当前无法签发私有媒体预览地址，请检查 OSS 配置。');
        }
        return $preview;
    }

    private function mediaId(array $item, string $secret): string
    {
        // 单表方案无暂存行。将媒体 ID 与服务端实测的大小、类型和对象绑定，
        // 避免客户端调小 size_bytes 绕过配额。密钥轮换后仍接受框架保留的旧密钥。
        $identity = [$item['oss_key'], $item['type'], $item['mime_type'], (int) $item['size_bytes']];
        return hash_hmac('sha256', json_encode($identity, JSON_THROW_ON_ERROR), $secret);
    }

    public function normalize(array $item, int $uid): array
    {
        $this->assertOwned($item['oss_key'], $uid);
        $valid = false;
        foreach (app('encrypter')->getAllKeys() as $secret) {
            if (hash_equals($this->mediaId($item, $secret), $item['id'])) {
                $valid = true;
                break;
            }
        }
        abort_unless($valid, 422, '媒体信息与上传结果不符，请重新上传。');
        // 预览地址、占位符及前端本地状态不入库。
        return [
            'id' => $item['id'], 'type' => $item['type'], 'name' => trim($item['name']),
            'oss_key' => $item['oss_key'], 'mime_type' => $item['mime_type'],
            'size_bytes' => (int) $item['size_bytes'], 'caption' => trim($item['caption'] ?? ''),
        ];
    }

    public function checkNewObjects(array $items, array $previousKeys, int $uid): void
    {
        // 上传回执只能证明曾经上传过。仅新增挂载时，在员工锁内排除已清理的暂存或旧附件。
        foreach (array_diff(array_column($items, 'oss_key'), $previousKeys) as $key) {
            $this->assertOwned($key, $uid);
            try {
                $exists = Storage::disk('oss')->fileExists($key);
            } catch (Throwable) {
                abort(503, '暂时无法确认媒体文件，请稍后重试。');
            }
            abort_unless($exists, 422, '媒体文件已清理，请重新上传。');
        }
    }

    public function preview(array $item, int $uid): array
    {
        $this->assertOwned($item['oss_key'], $uid);
        $placeholder = 'oss://'.$item['oss_key'];
        $signed = $this->signer->signInText($placeholder, $this->prefix($uid), self::TTL);
        $item['placeholder'] = $placeholder;
        $item['preview_url'] = $signed['media_links'][0]['url'] ?? null;
        return $item;
    }

    public function remove(string $key, int $uid): void
    {
        $this->assertOwned($key, $uid);
        try {
            $deleted = Storage::disk('oss')->delete($key);
        } catch (Throwable) {
            abort(503, '媒体清理失败，请稍后重试。');
        }
        abort_unless($deleted, 503, '媒体清理未完成。');
    }
}
