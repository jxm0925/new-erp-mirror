<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use FilesystemIterator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

/** 待发送的原件与当轮解析结果独立于 Laravel file cache，按文件物理回收。 */
final class AiAttachmentTempStore
{
    public const TTL = 600;
    public const ARCHIVE_TTL = 1800;
    public const MAX_MEMBERS = 30;

    private const CHUNK = 512 * 1024;
    private const GC_LIMIT = 200;
    private const GC_CURSOR = '00000000-0000-4000-8000-000000000000.cursor';
    private const MISSING = '附件已过期或文件不存在，请重新上传。';
    private const WRITE_ERROR = '附件暂存失败，请稍后重试。';

    private function directory(): string
    {
        return storage_path('framework/cache/ai-attachments');
    }

    private function path(string $id, string $suffix): string
    {
        abort_unless(Str::isUuid($id), 422, '附件编号无效。');
        return $this->directory().DIRECTORY_SEPARATOR.$id.'.'.$suffix;
    }

    private function suffix(?int $index): string
    {
        if ($index === null) return 'meta';
        abort_unless($index >= 0 && $index < self::MAX_MEMBERS, 422, '压缩包文件序号无效。');
        return 'idx_'.$index;
    }

    public function put(string $id, int $uid, array $data, #[\SensitiveParameter] string $raw): void
    {
        abort_unless($uid > 0, 403);
        abort_if($raw === '', 503, self::WRITE_ERROR);
        $ttl = ($data['metadata']['kind'] ?? '') === 'archive' ? self::ARCHIVE_TTL : self::TTL;
        $expires = now()->getTimestamp() + $ttl;
        // 每份附件回收一次，避免处理 30 份成员时反复扫描整个目录。
        $this->gc();
        $this->write($this->path($id, 'raw'), $uid, $expires, $raw);
        try {
            // 最后发布清单，读取到清单时原件和全部成员均已写完。
            $this->write($this->path($id, 'meta'), $uid, $expires, $this->encode($data));
        } catch (Throwable $e) {
            $this->forgetRaw($id, $uid);
            throw $e;
        }
    }

    public function putMember(string $id, int $uid, int $index, array $data): void
    {
        abort_unless($uid > 0, 403);
        $this->write($this->path($id, $this->suffix($index)), $uid, now()->getTimestamp() + self::ARCHIVE_TTL, $this->encode($data));
    }

    public function get(string $id, int $uid, ?int $index = null): array
    {
        return json_decode($this->read($this->path($id, $this->suffix($index)), $uid), true, 16, JSON_THROW_ON_ERROR);
    }

    public function raw(string $id, int $uid): string
    {
        return $this->read($this->path($id, 'raw'), $uid);
    }

    public function forgetRaw(string $id, int $uid): void
    {
        $this->removeOwned($this->path($id, 'raw'), $uid);
    }

    public function delete(string $id, int $uid): void
    {
        // 部分解压失败时尚无清单；逐项校验归属也能安全清理这些孤立成员。
        abort_unless($uid > 0, 403);
        $this->removeOwned($this->path($id, 'meta'), $uid);
        $this->forgetRaw($id, $uid);
        for ($i = 0; $i < self::MAX_MEMBERS; ++$i) {
            $this->removeOwned($this->path($id, $this->suffix($i)), $uid);
        }
    }

    private function removeOwned(string $path, int $uid): void
    {
        if (!is_file($path) || is_link($path)) return;
        $header = $this->header($path);
        if ($header === null) return; // 并发回收或损坏的缓存交给 GC 兜底。
        abort_unless($uid > 0 && $header['owner'] === $uid, 403, '无权移除该附件。');
        if (!@unlink($path)) {
            clearstatcache(true, $path);
            abort_if(is_file($path), 503, '附件暂存清理失败，请稍后重试。');
        }
    }

    private function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function write(string $path, int $uid, int $expires, #[\SensitiveParameter] string $bytes): void
    {
        $dir = $this->directory();
        abort_unless(is_dir($dir) || @mkdir($dir, 0700, true) || is_dir($dir), 503, self::WRITE_ERROR);
        $tmp = $this->path((string) Str::uuid(), 'tmp');
        $stream = @fopen($tmp, 'xb');
        abort_unless($stream, 503, self::WRITE_ERROR);
        try {
            // 30 MB 原件整体加密会因多次 base64 编码耗尽 PHP 内存。加密头绑定路径和完整摘要，
            // 既防换名、乱序或截短后被归档，也让 GC 仅读一行就能确认有效期。
            $header = ['file' => basename($path), 'owner' => $uid, 'expires' => $expires,
                'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
            $this->writeLine($stream, $this->encode($header));
            for ($offset = 0; $offset < $header['size']; $offset += self::CHUNK) {
                $this->writeLine($stream, substr($bytes, $offset, self::CHUNK));
            }
            abort_unless(fflush($stream) && fclose($stream) && @rename($tmp, $path), 503, self::WRITE_ERROR);
        } catch (Throwable) {
            if (is_resource($stream)) fclose($stream);
            @unlink($tmp);
            abort(503, self::WRITE_ERROR);
        }
    }

    private function writeLine($stream, #[\SensitiveParameter] string $bytes): void
    {
        $line = Crypt::encryptString($bytes)."\n";
        abort_unless(fwrite($stream, $line) === strlen($line), 503, self::WRITE_ERROR);
    }

    private function header(string $path): ?array
    {
        try {
            $line = @file_get_contents($path, false, null, 0, 1024);
            if (!$line) return null;
            $header = json_decode(Crypt::decryptString(explode("\n", $line, 2)[0]), true, 4, JSON_THROW_ON_ERROR);
            return ($header['file'] ?? null) === basename($path) ? $header : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function read(string $path, int $uid): string
    {
        $header = is_link($path) ? null : $this->header($path);
        abort_unless($header, 422, self::MISSING);
        abort_unless($uid > 0 && $header['owner'] === $uid, 403, '无权使用该附件。');
        if ($header['expires'] <= now()->getTimestamp()) {
            @unlink($path);
            abort(422, self::MISSING);
        }
        $stream = @fopen($path, 'rb');
        abort_unless($stream, 422, self::MISSING);
        try {
            fgets($stream, 1024);
            $bytes = '';
            while (($line = fgets($stream, 2 * self::CHUNK)) !== false) {
                $bytes .= Crypt::decryptString(rtrim($line, "\n"));
                abort_if(strlen($bytes) > $header['size'], 422);
            }
            abort_unless(strlen($bytes) === $header['size'] && hash_equals($header['sha256'], hash('sha256', $bytes)), 422);
            return $bytes;
        } catch (Throwable) {
            abort(422, '附件无法读取，请重新上传。');
        } finally {
            fclose($stream);
        }
    }

    public function gc(): void
    {
        if (!is_dir($this->directory())) return;
        $cursor = $this->directory().DIRECTORY_SEPARATOR.self::GC_CURSOR;
        $now = now()->getTimestamp();
        try {
            // 按目录位置轮转，避免前 200 项恰好都是新附件时长期扫不到后面的文件。
            $start = is_file($cursor) && !is_link($cursor) ? (int) Crypt::decryptString(file_get_contents($cursor)) : 0;
            $entries = new FilesystemIterator($this->directory());
            if ($start > 0) $entries->seek($start);
            $next = $start;
            for ($i = 0; $i < self::GC_LIMIT && $entries->valid(); ++$i, $entries->next()) {
                ++$next;
                $path = $entries->getPathname();
                $name = $entries->getFilename();
                if (!preg_match('/^([0-9a-f-]{36})\.(meta|raw|idx_[0-9]{1,2}|tmp)$/D', $name, $match)
                    || !Str::isUuid($match[1]) || is_link($path) || !is_file($path)) continue;
                $mtime = @filemtime($path);
                if ($mtime === false) continue;
                $stale = $mtime <= $now - 7200;
                if (!$stale && $match[2] !== 'tmp') $stale = ($this->header($path)['expires'] ?? PHP_INT_MAX) <= $now;
                if ($stale && @unlink($path)) --$next;
            }
            if ($entries->valid() && $next > 0) {
                $tmp = $this->path((string) Str::uuid(), 'tmp');
                $bytes = Crypt::encryptString((string) $next);
                if (@file_put_contents($tmp, $bytes) !== strlen($bytes) || !@rename($tmp, $cursor)) @unlink($tmp);
            } else {
                @unlink($cursor);
            }
        } catch (Throwable) {
            // 目录发生并发删除或轮转位置已无效时，下次从头扫，不影响新附件。
            @unlink($cursor);
        }
    }
}
