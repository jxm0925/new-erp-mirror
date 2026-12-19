<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** 上传凭据只证明上传，业务表内的影像、旧照片和视频封面才证明已使用。 */
final class StorageProductionMedia
{
    private const RECEIPTS = 'erp/production/media-receipts';

    // 报废也落在逐台报工。发货工序重配后，历史日志及已成功命令仍可能独立引用影像。
    private const SOURCES = [
        'erp_mfg_unit_reports' => ['生产报工及报废', ['media', 'photos'], 'work_order_id', 'reporter_name'],
        'erp_mfg_material_returns' => ['退料处置', ['disposition_plan'], 'work_order_id', 'requested_by_name'],
        'erp_shipment_packing_operations' => ['打包及装车', ['media'], 'shipment_id'],
        'erp_shipment_serial_results' => ['逐台试水及质检', ['media'], 'shipment_id'],
        'erp_shipment_packing_logs' => ['打包操作记录', ['payload'], 'shipment_id'],
        'erp_sales_shipment_logs' => ['发货记录', ['payload'], 'shipment_id'],
        'erp_mfg_work_order_logs' => ['工单记录', ['payload'], 'work_order_id', 'operator_name'],
        'erp_cancellation_production_dispositions' => ['生产处置记录', ['history'], 'work_order_id'],
        'erp_sales_cancellations' => ['销售撤单记录', ['history'], 'sales_order_id'],
        'erp_production_execution_events' => ['生产执行记录', ['fact_snapshot'], null, 'operator_name'],
        'erp_shipment_packing_commands' => ['发货作业回执', ['response']],
        'erp_warehouse_commands' => ['仓库作业记录', ['request_payload', 'response']],
    ];

    public function __construct(private readonly StorageFilePaths $paths) {}

    public function records(bool $lock = false, ?string $targetPath = null): iterable
    {
        $files = $receiptDisks = $uploaders = [];
        foreach ($this->receipts($targetPath) as [$receiptPath, $time, $disk, $path, $size, $actor]) {
            if ($targetPath !== null && mb_strtolower($targetPath) !== mb_strtolower($path)) {
                continue;
            }
            $receiptDisks[$path] = $disk;
            $key = $this->paths->identity($disk, $path);
            $files[$key] = $this->file($disk, $path, $size, date('Y-m-d H:i:s', $time), null);
            $files[$key]['receipt_paths'][] = $receiptPath;
            $files[$key]['uploader_id'] = $actor;
            if ($actor) {
                $uploaders[$key] = $actor;
            }
        }
        if ($uploaders) {
            $names = DB::table('erp_legacy_admin_users')->whereIntegerInRaw('legacy_id', array_unique($uploaders))
                ->pluck('nickname', 'legacy_id');
            foreach ($uploaders as $key => $actor) {
                $files[$key]['uploaded_by'] = $names[$actor] ?? '#'.$actor;
            }
        }

        foreach (self::SOURCES as $table => $source) {
            foreach ($this->rows($table, $source) as $row) {
                $matched = false;
                foreach ($source[1] as $column) {
                    $data = json_decode($row->{$column} ?? 'null', true, 512, JSON_THROW_ON_ERROR);
                    $direct = in_array($column, ['media', 'photos'], true);
                    foreach ($this->links($data, $direct, $receiptDisks) as [$disk, $path, $extra, $size]) {
                        if ($targetPath !== null && mb_strtolower($path) !== mb_strtolower($targetPath)) {
                            continue;
                        }
                        // 媒体是无索引 JSON，直接对整表加锁会阻塞其他工单。只锁命中的业务行。
                        if ($lock && !$matched) {
                            DB::table($table)->where('id', $row->id)->lockForUpdate()->first(['id']);
                        }
                        $matched = true;
                        $key = $this->paths->identity($disk, $path);
                        $files[$key] ??= $this->file($disk, $path, $size, $row->created_at, $row->actor ?? null);
                        if ($extra) {
                            $files[$key]['extra_identities'] = array_unique([
                                ...($files[$key]['extra_identities'] ?? []), ...$extra,
                            ]);
                        }
                        $ref = $this->reference($row, $source);
                        $files[$key]['references'][$table.':'.$row->id] = $ref;
                        if ($files[$key]['usage_status'] === 'unused') {
                            $files[$key] = array_replace($files[$key], $ref, [
                                'usage_status' => 'in_use', 'usage_detail' => $source[0].'已引用',
                            ]);
                        }
                    }
                }
            }
        }
        foreach ($files as $file) {
            $file['references'] = array_values($file['references']);
            yield $file;
        }
    }

    private function receipts(?string $targetPath): iterable
    {
        $local = Storage::disk('local');
        foreach ($this->receiptFiles($targetPath) as [$name, $size, $time]) {
            if (!$this->paths->localSafe('local', $name) || $size > 65536) {
                throw new RuntimeException('生产影像凭据不可读取。');
            }
            $data = json_decode($local->getDriver()->read($name), true, 32, JSON_THROW_ON_ERROR);
            $media = $data['media'] ?? [];
            // 旧凭据没有 disk，上传时固定写 public。绝不能用现在的 OSS 开关回推旧文件。
            $disk = $data['disk'] ?? 'public';
            $path = $media['path'] ?? '';
            if (!in_array($disk, ['public', 'oss', 'local'], true) || !is_string($path)
                || !str_starts_with($path, 'erp/production/media/')
                || $this->paths->resolve($path, $disk) !== [$disk, $path]
                || $this->paths->identity('local', self::RECEIPTS.'/'.pathinfo($path, PATHINFO_FILENAME).'.json')
                    !== $this->paths->identity('local', $name)) {
                throw new RuntimeException('生产影像凭据与存储路径不一致。');
            }
            yield [$name, $time ?? $local->getDriver()->lastModified($name), $disk, $path,
                (int) ($media['size'] ?? 0), (int) ($data['uploader_legacy_id'] ?? 0)];
        }
    }

    private function receiptFiles(?string $targetPath): iterable
    {
        $driver = Storage::disk('local')->getDriver();
        if (!$this->paths->localSafe('local', self::RECEIPTS)) {
            throw new RuntimeException('无法安全核对生产影像凭据。');
        }
        // 逐项清理时直接由同名规则定位凭据，避免每次重新读取全部上传历史。
        if ($targetPath !== null) {
            if (str_starts_with($targetPath, 'erp/production/media/')) {
                $name = self::RECEIPTS.'/'.pathinfo($targetPath, PATHINFO_FILENAME).'.json';
                if (!$this->paths->localSafe('local', $name)) {
                    throw new RuntimeException('无法安全核对生产影像凭据。');
                }
                if ($driver->fileExists($name)) {
                    yield [$name, $driver->fileSize($name), $driver->lastModified($name)];
                }
            }
            return;
        }
        foreach ($driver->listContents(self::RECEIPTS, false) as $entry) {
            if ($entry->isFile() && str_ends_with($entry->path(), '.json')) {
                yield [$entry->path(), $entry->fileSize(), $entry->lastModified()];
            }
        }
    }

    private function rows(string $table, array $source): iterable
    {
        $query = DB::table($table.' as s')->select('s.id', 's.created_at');
        foreach ($source[1] as $column) {
            $query->addSelect('s.'.$column);
        }
        if (isset($source[3])) {
            $query->addSelect('s.'.$source[3].' as actor');
        }
        if (isset($source[2])) {
            $field = $source[2];
            [$parent, $number] = match ($field) {
                'shipment_id' => ['erp_sales_shipments', 'shipment_no'],
                'sales_order_id' => ['erp_sales_orders', 'sales_order_no'],
                'work_order_id' => ['erp_mfg_work_orders', 'work_order_no'],
            };
            $query->leftJoin($parent.' as p', 's.'.$field, '=', 'p.id')
                ->addSelect('s.'.$field.' as parent_id', 'p.'.$number.' as ref_no');
        }
        if ($table === 'erp_warehouse_commands') {
            $query->where('s.status', 'SUCCEEDED');
        }
        return $query->where(function ($q) use ($source) {
            foreach ($source[1] as $column) {
                if (in_array($column, ['media', 'photos'], true)) {
                    $q->orWhereNotNull('s.'.$column);
                } else {
                    $q->orWhere('s.'.$column, 'like', '%"media"%')->orWhere('s.'.$column, 'like', '%"photos"%');
                }
            }
        })->lazyById(200, 's.id', 'id');
    }

    /** 旧 photos 是地址数组，media 用相对路径并附带 URL。封面与视频各有独立凭据。 */
    private function links(mixed $data, bool $direct, array $receiptDisks): iterable
    {
        if (is_string($data) && $direct) {
            $data = ['url' => $data];
        }
        if (!is_array($data)) {
            return;
        }
        if ($direct && (isset($data['path']) || isset($data['storage_path']) || isset($data['url']) || isset($data['poster_url']))) {
            $disk = $data['disk'] ?? $data['storage_disk'] ?? null;
            $url = $this->locate($data['url'] ?? null, $receiptDisks, $disk);
            $raw = $data['path'] ?? $data['storage_path'] ?? null;
            $hint = $url && $url[1] === $raw && !$url[2] ? $url[0] : null;
            $main = $this->locate($raw, $receiptDisks, $disk ?? $hint);
            $size = is_numeric($data['size'] ?? null) ? (int) $data['size'] : 0;
            if ($main) {
                yield [...$main, $size];
            }
            if ($url && $url !== $main) {
                yield [...$url, $size];
            }
            if ($poster = $this->locate($data['poster_url'] ?? null, $receiptDisks)) {
                yield [...$poster, 0];
            }
            return;
        }
        foreach ($data as $field => $item) {
            $inside = $direct || in_array($field, ['media', 'photos'], true);
            if (is_array($item) || $inside) {
                yield from $this->links($item, $inside, $receiptDisks);
            }
        }
    }

    private function locate(mixed $raw, array $receiptDisks, mixed $hint = null): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $hint = $receiptDisks[$raw] ?? $hint;
        $hint = in_array($hint, ['public', 'local', 'oss'], true) ? $hint : null;
        $location = $this->paths->resolve($raw, $hint);
        if (!$location && preg_match('~^https?://~i', $raw)) {
            // 老 OSS 域名或前缀已更换。校验完整路径，禁止从禁区或穿越路径截取看似合法的尾段。
            $url = parse_url($raw);
            $key = rawurldecode(substr($url['path'] ?? '', 1));
            if (isset($url['host']) && !isset($url['user']) && $this->paths->valid($key)
                && preg_match('~/(erp/production/(?:media|photos)/.+)$~D', $key, $match)) {
                $location = $this->paths->resolve($match[1], 'oss');
            }
        }
        if (!$location) {
            return null;
        }
        [$disk, $path] = $location;
        $extra = [];
        if (isset($receiptDisks[$path]) && $receiptDisks[$path] !== $disk) {
            // 配置指定 local 的旧数据也可能生成 /storage/ 地址。凭据决定原盘，地址涉及的另一盘同步保护。
            $extra[] = $this->paths->identity($disk, $path);
            $disk = $receiptDisks[$path];
        } elseif ($hint === null && ($raw === $path || $raw === '/'.$path)) {
            // 仅剩相对键且没有上传凭据时，展示一条，所有候选盘都禁止清理。
            $extra = [$this->paths->identity('oss', $path), $this->paths->identity('local', $path)];
        }

        return [$disk, $path, $extra];
    }

    private function reference(object $row, array $source): array
    {
        $route = match ($source[2] ?? null) {
            'work_order_id' => '/production/work-orders/',
            'shipment_id' => '/sales/shipments?shipment_id=',
            'sales_order_id' => '/sales/orders/',
            default => null,
        };
        return ['ref_label' => $source[0], 'ref_no' => $row->ref_no ?? '#'.$row->id,
            'ref_route' => $route && !empty($row->parent_id) ? $route.$row->parent_id : null];
    }

    private function file(string $disk, string $path, int $size, ?string $time, ?string $actor): array
    {
        if ($size <= 0 && $disk !== 'oss' && $this->paths->localSafe($disk, $path)) {
            $absolute = Storage::disk($disk)->path($path);
            if (is_file($absolute)) {
                $size = (int) @filesize($absolute);
            }
        }

        return ['module' => 'production_media', 'id' => hash('sha256', $disk.':'.$path),
            'disk' => $disk, 'storage_path' => $path, 'file_name' => basename($path), 'file_size' => max(0, $size),
            'uploaded_at' => $time, 'uploaded_by' => $actor, 'ref_no' => null, 'ref_label' => '上传凭据',
            'usage_status' => 'unused', 'usage_detail' => '仅有上传凭据，未被业务单据引用',
            'receipt_paths' => [], 'references' => []];
    }
}
