<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StorageFileManagementService
{
    private const USAGE = ['in_use' => '使用中', 'historical' => '历史文件', 'unused' => '未使用'];
    private const DISKS = ['oss' => '阿里云 OSS', 'local' => '服务器私有盘', 'public' => '服务器公开盘'];
    private const BASE = '/api/v1/erp/system/storage-files/';
    private const RECENT = '上传或修改未满 24 小时，仍在保护期内';

    public function __construct(
        private readonly StorageFileCatalog $catalog,
        private readonly StorageFilePaths $paths,
        private readonly StorageFileObjects $objects,
        private readonly StorageFileOrphanScanner $scanner,
        private readonly PaymentRequestAttachmentService $paymentFiles,
    ) {}

    public function listing(array $filters, bool $manage): array
    {
        $page = (int) ($filters['page'] ?? 1);
        $perPage = min(100, (int) ($filters['per_page'] ?? 10));
        $counts = array_fill_keys(array_keys(StorageFileCatalog::MODULES), 0);
        $summary = ['protected_recent_count' => 0, 'unknown_size_count' => 0];
        foreach (['total', 'oss', 'local', 'in_use', 'unused', 'historical', 'cleanable'] as $group) {
            $summary[$group.'_count'] = $summary[$group.'_bytes'] = 0;
        }
        $rows = $index = [];
        foreach ($this->catalog->records() as $row) {
            if ($row['file_size'] === 0 || ($row['disk'] !== 'oss' && $row['usage_status'] !== 'in_use')) {
                $stat = $this->objects->localMetadata($row);
                $row['file_size'] = $stat['file_size'] ?? 0;
                $row['size_known'] = $stat !== null;
                $row['local_missing'] = $row['disk'] !== 'oss' && $stat === null;
            }
            $rows[] = $row;
            foreach ($this->identities($row) as $key) {
                $index[$key][] = array_key_last($rows);
            }
        }

        $matches = $cleanable = [];
        foreach ($rows as $i => $row) {
            $peers = $row['usage_status'] === 'in_use' ? [] : array_map(static fn ($id) => $rows[$id], $index[$row['identity']]);
            $reason = $this->protection($row, $peers);
            if (! $this->matches($filters, $row, $reason)) {
                continue;
            }
            $counts[$row['module']]++;
            if (! empty($filters['module']) && $row['module'] !== $filters['module']) {
                continue;
            }
            $rows[$i]['protected_reason'] = $reason;
            $matches[] = $i;
            $groups = ['total', $row['usage_status'], $row['disk'] === 'oss' ? 'oss' : 'local'];
            if ($reason === null) {
                $summary['cleanable_count']++;
                $cleanable[$row['identity']] = $row['file_size'];
            }
            foreach ($groups as $group) {
                $summary[$group.'_count']++;
                $summary[$group.'_bytes'] += $row['file_size'];
            }
            $summary['protected_recent_count'] += (int) ($reason === self::RECENT);
            $summary['unknown_size_count'] += (int) ! ($row['size_known'] ?? true);
        }
        $summary['cleanable_bytes'] = array_sum($cleanable);
        usort($matches, static fn ($a, $b) => ($rows[$b]['uploaded_at'] <=> $rows[$a]['uploaded_at'])
            ?: ($rows[$a]['identity'] <=> $rows[$b]['identity']) ?: ($rows[$a]['id'] <=> $rows[$b]['id']));
        $data = [];
        foreach (array_slice($matches, ($page - 1) * $perPage, $perPage) as $i) {
            $data[] = $this->present($rows[$i]);
        }
        $modules = [];
        foreach (StorageFileCatalog::MODULES as $code => $label) {
            $modules[] = ['value' => $code, 'label' => $label, 'count' => $counts[$code]];
        }

        return [
            'data' => $data, 'meta' => ['current_page' => $page, 'per_page' => $perPage,
                'total' => count($matches), 'last_page' => max(1, (int) ceil(count($matches) / $perPage))],
            'summary' => $summary, 'modules' => $modules, 'oss_status' => $this->objects->ossStatus(),
            'permissions' => ['can_manage' => $manage],
        ];
    }

    private function matches(array $filters, array $row, ?string $reason): bool
    {
        $keyword = trim($filters['keyword'] ?? '');
        $date = substr($row['uploaded_at'] ?? '', 0, 10);

        return (empty($filters['disk']) || $filters['disk'] === $row['disk'])
            && (empty($filters['usage_status']) || $filters['usage_status'] === $row['usage_status'])
            && (empty($filters['file_type']) || $filters['file_type'] === $this->fileType($row))
            && (empty($filters['start_date']) || $date >= $filters['start_date'])
            && (empty($filters['end_date']) || ($date && $date <= $filters['end_date']))
            && (! isset($filters['can_clean']) || (bool) $filters['can_clean'] === ($reason === null))
            && ($keyword === '' || mb_stripos(implode(' ', [$row['file_name'], $row['storage_path'],
                $row['ref_no'], $row['ref_label'], $row['uploaded_by']]), $keyword) !== false);
    }

    public function scan(): array
    {
        $started = microtime(true);
        $scan = $this->scanner->scan($this->objects->ossAvailable());
        $referenced = [];
        foreach ($this->catalog->records() as $record) {
            foreach ($this->identities($record) as $identity) {
                $referenced[$identity] = true;
            }
        }
        $data = [];
        $bytes = $recent = $count = 0;
        foreach ($scan['files'] as $file) {
            if (isset($referenced[$this->paths->identity($file['disk'], $file['storage_path'])])) {
                continue;
            }
            $row = $this->orphan($file);
            $data[] = $this->present($row);
            if ($row['protected_reason'] === null) {
                $bytes += $row['file_size'];
                $count++;
            }
            $recent += (int) ($row['protected_reason'] === self::RECENT);
        }
        unset($scan['files']);

        return ['data' => $data, 'summary' => $scan + [
            'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
            'orphan_count' => count($data), 'cleanable_count' => $count,
            'cleanable_bytes' => $bytes, 'protected_recent_count' => $recent,
        ]];
    }

    private function orphan(array $file): array
    {
        $path = $file['storage_path'];
        $module = $this->paths->module($path);
        abort_unless($module, 404, '文件目录无效。');
        $time = $file['last_modified_at'] > 0 ? date('Y-m-d H:i:s', $file['last_modified_at']) : null;
        $row = [
            'source_kind' => 'orphan', 'module' => $module, 'file_name' => basename($path),
            'disk' => $file['disk'], 'storage_path' => $path, 'file_size' => (int) $file['file_size'],
            'identity' => $this->paths->identity($file['disk'], $path),
            'usage_status' => 'unused', 'usage_detail' => '白名单目录下未查到业务引用',
            'ref_no' => null, 'ref_label' => null, 'ref_route' => null,
            'uploaded_at' => $time, 'last_modified_at' => $time, 'uploaded_by' => null,
        ];
        $row['protected_reason'] = $this->protection($row, []);

        return $row;
    }

    private function identities(array $row): array
    {
        return [$row['identity'], ...($row['extra_identities'] ?? [])];
    }

    private function protection(array $row, array $peers): ?string
    {
        if ($row['usage_status'] === 'in_use') {
            return '文件正在使用中，禁止清理';
        }
        if (! empty($row['local_missing'])) {
            return '本地文件不存在或无法安全访问';
        }
        if ($row['usage_status'] === 'unused') {
            $time = strtotime($row['uploaded_at'] ?? '');
            if (! $time || $time < 0) {
                return '无法确认文件时间，禁止清理';
            }
            if ($time > now()->getTimestamp() - 86400) {
                return self::RECENT;
            }
        }
        foreach ($peers as $other) {
            if ($other['usage_status'] === 'in_use') {
                return '该物理文件正被其他有效单据共用，禁止清理';
            }
            if ($other['usage_status'] === 'unused' && $other !== $row && $this->protection($other, []) !== null) {
                return '该物理文件还有处于保护期或无法核验的引用';
            }
        }
        if (count($peers) > 1 && ! empty($row['receipt_paths'])) {
            return '影像另有历史引用，请先清理对应历史记录';
        }
        if ($row['disk'] === 'oss' && ! $this->objects->ossAvailable()) {
            return 'OSS 未配置或目录不可用';
        }
        if (! $this->paths->module($row['storage_path'])) {
            return '该目录只允许查看';
        }

        return null;
    }

    public function detail(string $key): array
    {
        [$row, $peers] = $this->lookup($key);
        $stat = $this->objects->stat($row['disk'], $row['storage_path'], $row['legacy_import'] ?? false);
        if (! $stat) {
            $row['protected_reason'] ??= '文件不存在或无法安全访问';
            $row['size_known'] = false;
            $row['file_size'] = 0;
        } else {
            $row['file_size'] = $stat['file_size'];
            $row['last_modified_at'] = date('Y-m-d H:i:s', $stat['last_modified_at']);
        }
        $refs = [];
        foreach ($peers as $peer) {
            $refs[] = Arr::only($peer, ['module', 'usage_status', 'ref_no', 'ref_label', 'ref_route']);
            foreach ($peer['references'] ?? [] as $ref) {
                $refs[] = $ref + ['module' => $peer['module'], 'usage_status' => $peer['usage_status']];
            }
        }

        return $this->present($row) + ['exists_on_storage' => (bool) $stat, 'references' => array_values(array_unique($refs, SORT_REGULAR))];
    }

    public function stream(string $key, bool $preview, object $actor): StreamedResponse
    {
        [$row] = $this->lookup($key);
        // 文件管理权限不能代替付款单权限。即使是共用对象或上传尚未登记时签出的孤儿键也不放行。
        if (isset($row['payment_attachment_id'])) {
            return $this->paymentFiles->file((int) $row['payment_attachment_id'], $actor, ! $preview);
        }
        abort_if(str_starts_with(strtolower($row['storage_path']), FinanceAttachmentApplicationService::PAYMENT_DIRECTORY),
            403, '请通过付款申请查看该附件。');
        $stat = $this->objects->stat($row['disk'], $row['storage_path'], $row['legacy_import'] ?? false);
        abort_unless($stat, 404, '文件不存在或无法安全访问。');

        return $this->objects->stream($stat + $row, $preview);
    }

    /** 即使是服务端签发的孤儿键，每次访问也须重新核验零引用、对象版本和白名单。 */
    public function lookup(string $key, bool $lock = false): array
    {
        [$kind, $disk, $path] = $this->decode($key);
        $identity = $this->paths->identity($disk, $path);
        $found = null;
        $peers = [];
        foreach ($this->catalog->records($path, $lock) as $row) {
            if (in_array($identity, $this->identities($row), true)) {
                $peers[] = $row;
                if ($kind === 'record' && hash_equals($this->key($row), $key)) {
                    $found = $row;
                }
            }
        }
        if ($kind === 'orphan') {
            abort_if($peers, 409, '该文件已有业务引用，请重新扫描。');
            abort_unless($this->paths->module($path), 404, '不允许访问该目录。');
            $stat = $this->objects->stat($disk, $path);
            abort_unless($stat, 404, '文件不存在或无法安全访问。');
            $found = $this->orphan($stat);
            abort_unless(hash_equals($this->key($found), $key), 409, '文件已变更，请重新扫描。');
        }
        abort_unless($found, 404, '记录不存在或已清理。');
        $found['protected_reason'] = $this->protection($found, $peers);

        return [$found, $peers];
    }

    private function key(array $row): string
    {
        $version = $row['source_kind'] === 'orphan'
            ? [$row['last_modified_at'], $row['file_size']]
            : [$row['table'] ?? 'media', $row['id'], $row['legacy_import'] ?? false];
        $payload = json_encode([$row['source_kind'], $row['disk'], $row['storage_path'], $version], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $token = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');

        return $token.'.'.$this->signature($token, $row['disk']);
    }

    private function signature(string $token, string $disk): string
    {
        $secret = (string) config('app.key');
        abort_if($secret === '', 503, '文件服务不可用。');
        $scope = $disk === 'oss' ? config('filesystems.disks.oss.bucket').'/'.config('filesystems.disks.oss.prefix') : $disk;

        return hash_hmac('sha256', 'storage-files|'.$scope.'|'.$token, $secret);
    }

    private function decode(string $key): array
    {
        [$token, $mac] = array_pad(explode('.', $key, 2), 2, '');
        $payload = json_decode(base64_decode(strtr($token, '-_', '+/'), true) ?: '', true, 8);
        abort_unless(is_array($payload) && isset($payload[0], $payload[1], $payload[2])
            && in_array($payload[0], ['record', 'orphan'], true) && in_array($payload[1], ['public', 'local', 'oss'], true)
            && hash_equals($this->signature($token, $payload[1]), $mac)
            && $this->paths->resolve($payload[2], $payload[1]) === [$payload[1], $payload[2]], 404, '文件标识无效。');

        return $payload;
    }

    private function fileType(array $row): string
    {
        $ext = strtolower(pathinfo($row['file_name'], PATHINFO_EXTENSION));
        return match (true) {
            str_starts_with(StorageFileObjects::PREVIEWS[$ext] ?? '', 'image/') => 'image',
            in_array($ext, ['mp4', 'mov'], true) => 'video',
            $ext === 'pdf' => 'pdf',
            in_array($ext, ['step', 'stp', 'dxf', 'dwg', 'sldprt', 'sldasm'], true) => 'cad',
            in_array($ext, ['xlsx', 'xls', 'csv', 'docx', 'doc', 'pptx', 'ppt'], true) => 'document',
            in_array($ext, ['zip', 'rar', '7z'], true) => 'archive',
            default => 'other',
        };
    }

    private function present(array $row): array
    {
        $key = $this->key($row);
        $ext = strtolower(pathinfo($row['file_name'], PATHINFO_EXTENSION));
        $preview = isset(StorageFileObjects::PREVIEWS[$ext]);
        $type = $this->fileType($row);

        return Arr::only($row, ['source_kind', 'module', 'file_name', 'file_size', 'disk', 'storage_path',
            'usage_status', 'usage_detail', 'ref_no', 'ref_label', 'ref_route', 'uploaded_by', 'uploaded_at', 'last_modified_at']) + [
            'file_key' => $key, 'module_label' => StorageFileCatalog::MODULES[$row['module']],
            'size_known' => $row['size_known'] ?? true,
            'extension' => $ext, 'file_type' => $type, 'disk_label' => self::DISKS[$row['disk']],
            'usage_label' => self::USAGE[$row['usage_status']], 'can_clean' => $row['protected_reason'] === null,
            'protected_reason' => $row['protected_reason'], 'is_image' => $type === 'image', 'can_preview' => $preview,
            'preview_url' => $preview ? self::BASE.'preview?file_key='.$key : null,
            'download_url' => self::BASE.'download?file_key='.$key,
        ];
    }
}
