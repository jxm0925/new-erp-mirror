<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use AlphaSnow\Flysystem\Aliyun\AliyunAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OSS\Core\OssException;
use Throwable;

final class AiChatAttachmentStorageService
{
    public const ARCHIVE_FAILED = '对话附件归档至 OSS 失败，请检查 OSS 配置或稍后重试。';
    private const DELETE_FAILED = '暂时无法同步清理该对话的 OSS 附件，请稍后重试。';
    private const MIME = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'pdf' => 'application/pdf', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'txt' => 'text/plain', 'md' => 'text/markdown', 'csv' => 'text/csv', 'json' => 'application/json',
        'zip' => 'application/zip', 'rar' => 'application/vnd.rar',
    ];

    public function __construct(
        private readonly AiOssMediaSigner $signer,
        private readonly AiAttachmentTempStore $temp,
    ) {}

    public function prefix(int $uid): string
    {
        abort_unless($uid > 0, 403, '员工身份无效。');
        return "ai-chat-attachments/u{$uid}/";
    }

    private function owned(string $key, int $uid): bool
    {
        $prefix = $this->prefix($uid);
        return str_starts_with($key, $prefix)
            && preg_match('~\A[0-9]{4}(?:0[1-9]|1[0-2])/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}_[\p{L}\p{N}_-]{1,120}\.[a-z0-9]{2,4}\z~uD',
                substr($key, strlen($prefix)));
    }

    public function assertOwned(string $key, int $uid): void
    {
        abort_unless($this->owned($key, $uid), 422, '对话附件路径无效或不属于该员工。');
    }

    public function activeKey(array $file, int $uid): ?string
    {
        $key = $file['oss_key'] ?? null;
        return empty($file['oss_deleted']) && is_string($key) && $this->owned($key, $uid) ? $key : null;
    }

    public function configured(): bool
    {
        return $this->signer->configured();
    }

    /** 仅在员工行锁内调用。写出前登记键，覆盖 OSS 已接收但客户端超时的情况。 */
    public function archive(int $uid, array $attachment, array &$attempted): array
    {
        $files = $attachment['metadata'];
        foreach ($files as $i => $file) {
            $name = $file['name'];
            $ext = $file['type'];
            $mime = self::MIME[$ext] ?? null;
            abort_unless($mime, 422, '不支持该附件格式。');
            $base = preg_replace('~[^\p{L}\p{N}_-]+~u', '_', pathinfo($name, PATHINFO_FILENAME));
            $key = $this->prefix($uid).now()->format('Ym').'/'.Str::uuid().'_'.(mb_substr($base, 0, 120) ?: 'file').'.'.$ext;
            $this->assertOwned($key, $uid);
            $raw = $this->temp->raw($attachment['ids'][$i], $uid);
            abort_unless(strlen($raw) === $file['size'], 422, '附件暂存不完整，请重新上传。');
            $inline = str_starts_with($mime, 'image/') || $ext === 'pdf';
            $attempted[] = $key;
            $ok = Storage::disk('oss')->put($key, $raw, [
                'visibility' => 'private', 'options' => ['Content-Type' => $mime],
                'headers' => ['Content-Disposition' => ($inline ? 'inline' : 'attachment')."; filename*=UTF-8''".rawurlencode($name)],
            ]);
            unset($raw);
            abort_unless($ok, 503, self::ARCHIVE_FAILED);
            $files[$i] = array_replace($file, ['oss_key' => $key, 'mime_type' => $mime, 'oss_deleted' => false]);
        }
        return $files;
    }

    public function releaseOriginals(array $ids, int $uid): void
    {
        foreach ($ids as $id) {
            try {
                $this->temp->forgetRaw($id, $uid);
            } catch (Throwable) {
                // 消息已提交，不能因本地文件被并发清除或占用而重复发送。过期 GC 会再次尝试。
                Log::warning('对话原件暂存回收待重试', ['owner' => $uid]);
            }
        }
    }

    public function previews(array $files, int $uid): array
    {
        foreach ($files as $i => $file) {
            unset($files[$i]['preview_url'], $files[$i]['oss_key']);
            if ($key = $this->activeKey($file, $uid)) {
                $signed = $this->signer->signInText('oss://'.$key, $this->prefix($uid), 1800);
                $files[$i]['preview_url'] = $signed['media_links'][0]['url'] ?? null;
            }
        }
        return $files;
    }

    public function rollback(array $attempted, int $uid): void
    {
        // 某个对象清理失败也须继续补偿其余对象，日志只记录脱敏标识。全量清理会再核对该目录。
        foreach ($attempted as $key) {
            try {
                $this->deleteObjects([$key], $uid);
            } catch (Throwable) {
                Log::warning('对话附件归档补偿未完成', ['owner' => $uid, 'object_hash' => hash('sha256', $key)]);
            }
        }
    }

    public function deleteObjects(array $keys, int $uid): void
    {
        if (!$keys) return;
        $keys = array_unique($keys);
        foreach ($keys as $key) $this->assertOwned($key, $uid);
        // 清空员工空间可能涉及大量小文件。复用上传适配器的实际桶和前缀，核对逐键回执，
        // 对缺少回执的键使用幂等单删复核，避免仅凭批量请求 HTTP 成功便释放额度。
        if (count($keys) > 1) {
            try {
                $adapter = Storage::disk('oss')->getAdapter();
                if ($adapter instanceof AliyunAdapter) {
                    $full = array_map($adapter->getPrefixer()->prefixPath(...), $keys);
                    foreach (array_chunk($full, 500, true) as $batch) {
                        $deleted = $adapter->getClient()->deleteObjects($adapter->getBucket(), array_values($batch), ['quiet' => false]);
                        $confirmed = array_flip(array_map('strval', $deleted));
                        foreach ($batch as $i => $key) {
                            if (isset($confirmed[$key])) unset($keys[$i]);
                        }
                    }
                }
            } catch (Throwable $e) {
                if (!$e instanceof OssException || $e->getErrorCode() !== 'NoSuchKey') abort(503, self::DELETE_FAILED);
            }
        }
        foreach ($keys as $key) {
            try {
                // 使用驱动层保留错误码。OSS DELETE 对已不存在的键通常直接成功，禁止把桶不存在或鉴权失败当成成功。
                Storage::disk('oss')->getDriver()->delete($key);
            } catch (Throwable $e) {
                do {
                    if ($e instanceof OssException && $e->getErrorCode() === 'NoSuchKey') continue 2;
                } while ($e = $e->getPrevious());
                abort(503, self::DELETE_FAILED);
            }
        }
    }

    /** 仅全量清空时，在同一员工锁内扫尾，避免误删并发发送中尚未提交的对象。 */
    public function purgeRemainder(int $uid): void
    {
        if (!$this->configured()) return;
        $prefix = $this->prefix($uid);
        try {
            $disk = Storage::disk('oss')->getDriver();
            $keys = [];
            foreach ($disk->listContents($prefix, true) as $item) {
                if (!$item->isFile()) continue;
                $keys[] = $item->path();
                if (count($keys) === 500) {
                    $this->deleteObjects($keys, $uid);
                    $keys = [];
                }
            }
            $this->deleteObjects($keys, $uid);
        } catch (Throwable) {
            abort(503, self::DELETE_FAILED);
        }
    }
}
