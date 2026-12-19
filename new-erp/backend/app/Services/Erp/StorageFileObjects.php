<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class StorageFileObjects
{
    public const PREVIEWS = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'bmp' => 'image/bmp', 'pdf' => 'application/pdf',
        'mp4' => 'video/mp4', 'mov' => 'video/quicktime',
    ];

    public function __construct(
        private readonly StorageFilePaths $paths,
        private readonly StorageFileOrphanScanner $scanner,
        private readonly ThirdPartyServiceConfigService $services,
    ) {}

    public function ossAvailable(): bool
    {
        $prefix = trim((string) config('filesystems.disks.oss.prefix'), '/');

        return $this->services->isAliyunOssAvailable() && ($prefix === '' || $this->paths->valid($prefix));
    }

    public function ossStatus(): array
    {
        $source = $this->services->getAliyunOssConfig()['effective_source'];
        // 配置页还包含未生效的保存值和凭据状态。只输出运行盘的三个定位字段。
        return [
            'available' => $this->ossAvailable(), 'effective_source' => $source,
            'bucket' => (string) config('filesystems.disks.oss.bucket'),
            'prefix' => (string) config('filesystems.disks.oss.prefix'),
            'domain' => (string) config('filesystems.disks.oss.domain'),
        ];
    }

    private function driver(string $disk, bool $legacy = false): \League\Flysystem\FilesystemOperator
    {
        return ($legacy ? Storage::build(storage_path('app')) : Storage::disk($disk))->getDriver();
    }

    /** 列表不向远程盘逐图发起请求。缺少元数据时保留未知标识，详情及清理均按实物复核。 */
    public function localMetadata(array $row): ?array
    {
        try {
            if ($row['disk'] === 'oss' && (! $this->ossAvailable()
                || ! (Storage::disk('oss')->getAdapter() instanceof LocalFilesystemAdapter))) {
                return null;
            }

            return $this->stat($row['disk'], $row['storage_path'], $row['legacy_import'] ?? false);
        } catch (Throwable) {
            return null;
        }
    }

    public function stat(string $disk, string $path, bool $legacy = false): ?array
    {
        if ($this->paths->resolve($path, $disk) !== [$disk, $path]) {
            return null;
        }
        try {
            if ($disk === 'oss') {
                $meta = $this->ossAvailable() ? $this->scanner->ossStat($path) : null;

                return $meta ? $meta + ['disk' => $disk, 'storage_path' => $path] : null;
            } elseif (! $this->paths->localSafe($disk, $path, $legacy)
                || ! is_file($legacy ? storage_path('app/'.$path) : Storage::disk($disk)->path($path))) {
                return null;
            }
            $store = $this->driver($disk, $legacy);

            return ['disk' => $disk, 'storage_path' => $path, 'file_size' => $store->fileSize($path),
                'last_modified_at' => $store->lastModified($path)];
        } catch (Throwable) {
            abort(502, '无法核验文件，请检查存储服务。');
        }
    }

    public function stream(array $row, bool $preview): StreamedResponse
    {
        $name = basename(str_replace('\\', '/', $row['file_name']));
        $mime = self::PREVIEWS[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        abort_if($preview && ! $mime, 415, '该文件格式仅支持下载。');
        try {
            $stream = $this->driver($row['disk'], $row['legacy_import'] ?? false)->readStream($row['storage_path']);
            $head = fread($stream, 8192);
            $actual = $preview ? (new \finfo(FILEINFO_MIME_TYPE))->buffer($head) : null;
        } catch (Throwable) {
            abort(502, '无法读取文件，请检查存储服务。');
        }
        // 原始文件名和上传时的 MIME 均可能由客户端提供。内联预览还要按文件内容核验。
        if ($preview && $actual !== $mime && ! ($mime === 'image/bmp' && $actual === 'image/x-ms-bmp')) {
            fclose($stream);
            abort(415, '文件内容与预览格式不符。');
        }

        return response()->stream(static function () use ($stream, $head) {
            try {
                echo $head;
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $preview ? $mime : 'application/octet-stream',
            'Content-Length' => $row['file_size'],
            'Content-Disposition' => HeaderUtils::makeDisposition($preview ? 'inline' : 'attachment', $name, 'file'),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** 凭据是后续绑定的唯一入口，先撤下，媒体删除失败再恢复原内容及保护期。 */
    public function delete(array $row): void
    {
        $backups = [];
        $local = Storage::disk('local')->getDriver();
        try {
            foreach ($row['receipt_paths'] ?? [] as $receipt) {
                if (! $this->paths->localSafe('local', $receipt)) {
                    throw new RuntimeException();
                }
                $backups[$receipt] = [$local->read($receipt), $local->lastModified($receipt)];
                $local->delete($receipt);
            }
            $this->driver($row['disk'], $row['legacy_import'] ?? false)->delete($row['storage_path']);
        } catch (Throwable) {
            foreach ($backups as $receipt => [$json, $time]) {
                if (! $local->fileExists($receipt)) {
                    $local->write($receipt, $json);
                    touch(Storage::disk('local')->path($receipt), $time);
                }
            }
            throw new RuntimeException('删除文件失败。');
        }
    }
}
