<?php

declare(strict_types=1);

namespace App\Services\Erp;

use AlphaSnow\Flysystem\Aliyun\AliyunAdapter;
use FilesystemIterator;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use OSS\Model\ObjectInfo;
use OSS\OssClient;
use RuntimeException;
use Throwable;

final class StorageFileOrphanScanner
{
    private const LIMIT = 5000;

    public function __construct(private readonly StorageFilePaths $paths) {}

    /** 仅枚举物理对象。这里的结果不能作为删除依据，清理时仍须重查引用和实际修改时间。 */
    public function scan(bool $ossAvailable): array
    {
        $result = [
            'files' => [], 'scanned_count' => 0, 'truncated' => false,
            'public_scanned' => false, 'local_scanned' => false, 'oss_scanned' => false,
        ];
        $deadline = microtime(true) + 20;
        $pages = 0;
        foreach ($ossAvailable ? ['public', 'local', 'oss'] : ['public', 'local'] as $disk) {
            try {
                $adapter = Storage::disk($disk)->getAdapter();
                $directories = array_keys($this->paths->roots());
                $seen = [];
                for ($i = 0; isset($directories[$i]); ++$i) {
                    $dir = (string) $directories[$i];
                    if (isset($seen[$dir]) || ! $this->paths->valid($dir)) {
                        continue;
                    }
                    $seen[$dir] = true;
                    $entries = match (true) {
                        $disk === 'oss' && $adapter instanceof AliyunAdapter => $this->ossEntries($adapter, $dir, $result, $pages, $deadline),
                        $adapter instanceof LocalFilesystemAdapter => $this->localEntries($disk, $dir),
                        default => throw new RuntimeException('存储盘类型不受支持'),
                    };
                    foreach ($entries as [$path, $size, $modified]) {
                        // 单独限制目录数量和请求时间，防止大量空目录绕过对象数上限。
                        if (count($directories) > self::LIMIT || microtime(true) > $deadline) {
                            $result['truncated'] = true;
                            break 2;
                        }
                        if ($size === null) {
                            if ($this->paths->module($path) && dirname($path) === $dir) {
                                $directories[] = $path;
                            }
                            continue;
                        }
                        ++$result['scanned_count'];
                        if ($path !== null && $this->paths->module($path) && dirname($path) === $dir) {
                            $result['files'][] = [
                                'disk' => $disk, 'storage_path' => $path,
                                'file_size' => $size, 'last_modified_at' => $modified,
                            ];
                        }
                        if ($result['scanned_count'] >= self::LIMIT) {
                            $result['truncated'] = true;
                            break 2;
                        }
                    }
                    if ($result['truncated']) {
                        break;
                    }
                }
                $result[$disk.'_scanned'] = true;
            } catch (Throwable) {
                // SDK 异常可能携带签名请求。仅返回该盘失败状态，保留其他盘结果。
                $result[$disk.'_scanned'] = false;
            }
            if ($result['truncated']) {
                break;
            }
        }

        return $result;
    }

    /** 目录的 size 为空。禁区、链接等条目仅占扫描额度，不读取其属性和内容。 */
    private function localEntries(string $disk, string $dir): iterable
    {
        $absolute = Storage::disk($disk)->path($dir);
        if (! $this->paths->localSafe($disk, $dir) || ! is_dir($absolute)) {
            return;
        }
        foreach (new FilesystemIterator($absolute) as $entry) {
            $path = $dir.'/'.$entry->getFilename();
            if (! $this->paths->valid($path) || $entry->isLink() || ! $this->paths->localSafe($disk, $path)) {
                yield [null, 0, 0];
            } elseif ($entry->isDir()) {
                yield [$path, null, null];
            } elseif ($entry->isFile()) {
                yield [$path, $entry->getSize(), $entry->getMTime()];
            } else {
                yield [null, 0, 0];
            }
        }
    }

    private function ossEntries(AliyunAdapter $adapter, string $dir, array &$result, int &$pages, float $deadline): iterable
    {
        $prefixer = $adapter->getPrefixer();
        $prefix = $prefixer->prefixDirectoryPath($dir);
        if (! $this->paths->valid(rtrim($prefix, '/'))) {
            throw new RuntimeException('OSS 目录无效');
        }
        $client = clone $adapter->getClient();
        $client->setMaxTries(0);
        $client->setConnectTimeout(3);
        $client->setTimeout(5);
        $token = '';
        do {
            if (++$pages > 200 || microtime(true) > $deadline) {
                $result['truncated'] = true;
                return;
            }
            // 按单层列举，先审查子目录再下探。递归列举会连同禁区内的对象一起返回。
            $page = $client->listObjectsV2($adapter->getBucket(), [
                OssClient::OSS_PREFIX => $prefix,
                OssClient::OSS_DELIMITER => '/',
                OssClient::OSS_MAX_KEYS => min(1000, self::LIMIT - $result['scanned_count']),
            ] + ($token === '' ? [] : [OssClient::OSS_CONTINUATION_TOKEN => $token]));
            foreach ($page->getPrefixList() as $subdir) {
                if (str_starts_with($subdir->getPrefix(), $prefix)) {
                    yield [$prefixer->stripDirectoryPrefix($subdir->getPrefix()), null, null];
                }
            }
            foreach ($page->getObjectList() as $object) {
                if (str_starts_with($object->getKey(), $prefix) && $this->regularObject($object)) {
                    yield [$prefixer->stripPrefix($object->getKey()), $object->getSize(), strtotime($object->getLastModified()) ?: 0];
                } else {
                    yield [null, 0, 0];
                }
            }
            if ($page->getIsTruncated() === 'false') {
                return;
            }
            $next = $page->getNextContinuationToken();
            if ($next === '' || $next === $token) {
                throw new RuntimeException('OSS 分页标识异常');
            }
            $token = $next;
        } while (true);
    }

    /** 通过对象清单确认精确键和类型，避免读取符号链接实际指向的其他目录。 */
    public function ossStat(string $path): ?array
    {
        if (! $this->paths->valid($path)) {
            return null;
        }
        try {
            $adapter = Storage::disk('oss')->getAdapter();
            if ($adapter instanceof LocalFilesystemAdapter) {
                $store = Storage::disk('oss');
                if (! $this->paths->localSafe('oss', $path) || ! is_file($store->path($path))) {
                    return null;
                }

                return ['file_size' => $store->size($path), 'last_modified_at' => $store->lastModified($path)];
            }
            if (! $adapter instanceof AliyunAdapter) {
                return null;
            }
            $key = $adapter->getPrefixer()->prefixPath($path);
            if (! $this->paths->valid($key)) {
                return null;
            }
            $page = $adapter->getClient()->listObjectsV2($adapter->getBucket(), [
                OssClient::OSS_PREFIX => $key, OssClient::OSS_DELIMITER => '/', OssClient::OSS_MAX_KEYS => 1,
            ]);
            $object = $page->getObjectList()[0] ?? null;

            if (! $object || $object->getKey() !== $key || ! $this->regularObject($object)) {
                return null;
            }

            return ['file_size' => (int) $object->getSize(), 'last_modified_at' => strtotime($object->getLastModified()) ?: 0];
        } catch (Throwable) {
            throw new RuntimeException('OSS 对象核验失败');
        }
    }

    private function regularObject(ObjectInfo $object): bool
    {
        return ! str_ends_with($object->getKey(), '/')
            && in_array(strtolower($object->getType()), ['normal', 'appendable', 'multipart'], true);
    }
}
