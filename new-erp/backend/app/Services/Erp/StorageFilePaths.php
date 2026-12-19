<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Support\Facades\Storage;

final class StorageFilePaths
{
    private const ROOTS = [
        'erp/production/drawings' => 'work_order_drawing',
        'erp/production/media' => 'production_media',
        'erp/production/photos' => 'production_media',
        'erp/master/item-images' => 'master_image',
        'erp/master/product-images' => 'master_image',
        'erp/master/sku-images' => 'master_image',
        'erp/sales-order' => 'sales_order_attachment',
        'erp/aftersales' => 'aftersales_attachment',
        'erp/purchase-attachment' => 'purchase_attachment',
        'erp/finance-attachment' => 'finance_attachment',
        'erp/approval' => 'approval_attachment',
        'technical-drawings' => 'technical_drawing',
        'crm' => 'crm_attachment',
        'erp-imports' => 'import_batch',
    ];

    public function roots(): array
    {
        $roots = self::ROOTS;
        $prefix = trim((string) config('erp.sales_order_attachment_prefix'), '/');
        // 不允许配置值将授权范围扩大到 ERP 根、凭据目录或其他禁区。
        if ($this->valid($prefix) && ! preg_match('~^(?:erp|erp/production|erp/master|storage|public|private|app|uploads)$|(?:^|/)media-receipts(?:/|$)~i', $prefix)) {
            $roots += [$prefix => 'sales_order_attachment'];
        }

        return $roots;
    }

    public function valid(string $path): bool
    {
        if ($path === '' || strlen($path) > 1024 || ! preg_match('~\A[\pL\pN\pM _().@+/-]+\z~u', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || trim($part, ' .') !== $part
                || preg_match('~^(?:ai(?:[-_]|$)|erp[-_]ai|(?:con|prn|aux|nul|com\d|lpt\d)(?:\.|$))~i', $part)) {
                return false;
            }
        }

        return ! preg_match('~(?:^|/)erp/ai~i', $path);
    }

    public function module(string $path): ?string
    {
        if ($this->valid($path) && ! preg_match('~(?:^|/)media-receipts(?:/|$)~i', $path)) {
            foreach ($this->roots() as $root => $module) {
                if (str_starts_with($path, $root.'/')) {
                    return $module;
                }
            }
        }

        return null;
    }

    /** URL 仅提取对象键，不向记录中提供的主机发起请求。已经是相对键时不重复剥离 OSS 前缀。 */
    public function resolve(string $raw, ?string $disk = null): ?array
    {
        $path = $raw;
        if (preg_match('~^(local|public|oss)://(.+)$~D', $raw, $match)) {
            [, $disk, $path] = $match;
        } elseif (preg_match('~^https?://~i', $raw) || str_starts_with($raw, '/')) {
            $url = parse_url($raw);
            if (! $url || isset($url['user']) || str_starts_with($raw, '//')) {
                return null;
            }
            $path = $this->relative(rawurldecode(substr($url['path'] ?? '', 1)));
            if (! $this->valid($path)) {
                return null;
            }
            $prefix = trim((string) config('filesystems.disks.oss.prefix'), '/');
            $ossHost = isset($url['host']) && in_array(strtolower($url['host']), [
                strtolower((string) config('filesystems.disks.oss.domain')),
                strtolower(config('filesystems.disks.oss.bucket').'.'.config('filesystems.disks.oss.endpoint')),
            ], true);
            if (str_starts_with($path, 'storage/') && ! $ossHost) {
                $disk = 'public';
                $path = substr($path, 8);
            } elseif (isset($url['host'])) {
                $disk = 'oss';
                if ($prefix !== '' && str_starts_with($path, $prefix.'/')) {
                    $path = substr($path, strlen($prefix) + 1);
                }
            }
        } else {
            $path = $this->relative($path);
            if (str_starts_with($path, 'storage/')) {
                $path = substr($path, 8);
                $disk = 'public';
            }
        }
        $disk ??= 'public';
        if ($disk !== 'oss' && PHP_OS_FAMILY === 'Windows') {
            foreach ($this->roots() as $root => $_) {
                if (strncasecmp($path, $root.'/', strlen($root) + 1) === 0) {
                    $path = $root.substr($path, strlen($root));
                    break;
                }
            }
        }
        // 老商品图仅允许由数据库记录定位，不能将 uploads 加入孤儿扫描根目录。
        $legacy = $disk === 'oss' && preg_match('~^uploads/\d{8}/[a-f0-9-]{32,64}\.(?:jpe?g|png|gif|webp|bmp)$~iD', $path);
        if (! in_array($disk, ['oss', 'local', 'public'], true) || (! $legacy && ! $this->module($path))) {
            return null;
        }

        return [$disk, $path];
    }

    /** 仅兼容历史记录中的分隔符及单点，保留双点交给 valid 拒绝，绝不跨越目录。 */
    private function relative(string $path): string
    {
        return implode('/', array_filter(explode('/', str_replace('\\', '/', $path)),
            static fn ($part) => $part !== '' && $part !== '.'));
    }

    public function identity(string $disk, string $path): string
    {
        // Windows 本地盘不区分大小写，OSS 键始终区分。
        return $disk.':'.($disk !== 'oss' && PHP_OS_FAMILY === 'Windows' ? mb_strtolower($path) : $path);
    }

    public function localSafe(string $disk, string $path, bool $legacyImport = false): bool
    {
        if (! $this->valid($path)) {
            return false;
        }
        if ($legacyImport && ($disk !== 'local' || ! preg_match('~^erp-imports/[^/]+$~D', $path))) {
            return false;
        }
        $root = realpath($legacyImport ? storage_path('app') : Storage::disk($disk)->path(''));
        if ($root === false) {
            return false;
        }
        $expected = $root;
        foreach (explode('/', $path) as $part) {
            $expected .= DIRECTORY_SEPARATOR.$part;
            clearstatcache(true, $expected);
            if (is_link($expected)) {
                return false;
            }
            $real = realpath($expected);
            if ($real === false) {
                return ! file_exists($expected);
            }
            if (PHP_OS_FAMILY === 'Windows' ? strcasecmp($expected, $real) !== 0 : $expected !== $real) {
                return false;
            }
        }

        return ! is_file($expected) || (@stat($expected)['nlink'] ?? 0) === 1;
    }
}
