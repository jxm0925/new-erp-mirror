<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class StorageFileCleanupService
{
    public function __construct(
        private readonly StorageFileManagementService $files,
        private readonly StorageFileObjects $objects,
    ) {}

    public function cleanup(array $items, object $actor): array
    {
        $cleaned = $skipped = [];
        foreach ($items as $item) {
            $key = $item['file_key'];
            try {
                $result = $this->one($key, $actor);
                if (isset($result['reason'])) {
                    $skipped[] = ['file_key' => $key] + $result;
                } else {
                    $cleaned[] = ['file_key' => $key] + $result;
                }
            } catch (Throwable $e) {
                // 签名校验前的输入和存储 SDK 报文均不进入审计日志。
                $reason = $e instanceof HttpExceptionInterface && in_array($e->getStatusCode(), [404, 409], true)
                    ? $e->getMessage() : '存储或数据库操作失败，请刷新后核对文件状态';
                $skipped[] = ['file_key' => $key, 'reason' => $reason];
            }
        }
        $totals = [
            'cleaned_count' => count($cleaned), 'freed_bytes' => array_sum(array_column($cleaned, 'freed_bytes')),
            'skipped_count' => count($skipped),
        ];
        $audit = static fn (array $entry) => ['key_hash' => hash('sha256', $entry['file_key'])] + array_diff_key($entry, ['file_key' => true]);
        Log::info('业务文件管理执行清理', $totals + [
            'actor_id' => $actor->legacy_id, 'cleaned' => array_map($audit, $cleaned), 'skipped' => array_map($audit, $skipped),
        ]);

        return $totals + compact('cleaned', 'skipped');
    }

    private function one(string $key, object $actor): array
    {
        [$candidate] = $this->files->lookup($key);
        if ($candidate['protected_reason']) {
            return ['reason' => $candidate['protected_reason']];
        }

        // 孤儿没有可锁的数据库主键。不同模块对同一物理对象的清理也必须串行，不能重复计算释放量。
        $mutex = hash('sha256', 'storage-files|'.$candidate['identity']);
        if (! DB::selectOne('SELECT GET_LOCK(?, 1) AS acquired', [$mutex], false)->acquired) {
            return ['reason' => '该文件正在被其他人清理'];
        }
        try {
            // 禁止自动重试包含物理删除的事务。锁定原记录以后才建立本次引用查询的读视图。
            return DB::transaction(function () use ($key, $candidate, $actor) {
                $this->lockRecord($candidate);
                [$row, $peers] = $this->files->lookup($key, true);
                if ($row['protected_reason']) {
                    return ['reason' => $row['protected_reason']];
                }
                $stat = $this->objects->stat($row['disk'], $row['storage_path'], $row['legacy_import'] ?? false);
                if (! $stat) {
                    return ['reason' => '物理文件不存在或无法安全访问'];
                }
                if ($row['source_kind'] === 'orphan' && ($stat['file_size'] !== $row['file_size']
                    || $stat['last_modified_at'] !== strtotime($row['last_modified_at'])
                    || $stat['last_modified_at'] > now()->getTimestamp() - 86400)) {
                    return ['reason' => '文件已变更或仍在保护期内，请重新扫描'];
                }
                $shared = count($peers) > 1;
                // 共用的其他记录均为可清理历史时，只解除所选记录的关联，最后一条才释放物理文件。
                if ($row['source_kind'] === 'record' && $row['module'] !== 'production_media') {
                    $this->retire($row, $actor);
                }
                if (! $shared) {
                    $this->objects->delete($row);
                }

                return [
                    'module' => $row['module'], 'source_kind' => $row['source_kind'], 'disk' => $row['disk'],
                    'record_id' => $row['id'] ?? null, 'storage_path' => $row['storage_path'],
                    'physical_deleted' => ! $shared, 'freed_bytes' => $shared ? 0 : $stat['file_size'],
                ];
            });
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$mutex], false);
        }
    }

    private function lockRecord(array $row): void
    {
        if (! empty($row['uploader_id'])) {
            DB::table('erp_legacy_admin_users')->where('legacy_id', $row['uploader_id'])->lockForUpdate()->first(['legacy_id']);
        }
        if ($row['module'] === 'technical_drawing' && isset($row['revision'])) {
            DB::table('erp_technical_drawings')->where('id', $row['drawing'])->lockForUpdate()->first(['id']);
            DB::table('erp_technical_drawing_revisions')->where('id', $row['revision'])->lockForUpdate()->first(['id']);
            DB::table('erp_technical_drawing_usages')->where('revision_id', $row['revision'])->lockForUpdate()->get(['id']);
        }
        if (isset($row['table'])) {
            DB::table($row['table'])->where('id', $row['id'])->lockForUpdate()->first(['id']);
        }
    }

    private function retire(array $row, object $actor): void
    {
        $record = DB::table($row['table'])->where('id', $row['id']);
        $module = $row['module'];
        $draft = $row['usage_status'] === 'unused';
        if ($module === 'crm_attachment' && $draft) {
            // 三个 CRM 绑定入口均以未绑定 ID 作为上传凭证。草稿不留可再次提交的空壳。
            abort_if(DB::table('erp_crm_opportunity_files')->where('attachment_id', $row['id'])->lockForUpdate()->first(),
                409, '该文件仍被商机版本引用。');
            abort_unless($record->whereNull('subject_type')->delete() === 1, 409, '该附件已变更。');
            return;
        }

        // storage_path 均为非空且不参与唯一索引。保留版本、原名、大小、哈希、外键及历史状态。
        $fields = $module === 'import_batch' ? ['stored_path' => null] : ['storage_path' => ''];
        if (in_array($module, ['work_order_drawing', 'sales_order_attachment', 'purchase_attachment',
            'aftersales_attachment', 'finance_attachment'], true)) {
            $fields['url'] = null;
        }
        if ($draft && $module === 'finance_attachment') {
            // 财务附件以 NULL 父单和上传人认领，没有其他模块的 draft_token、deleted_at 等字段。
            $record->where('document_type', 'payment_request')->whereNull('document_id')->where('status', 'active');
            $fields['status'] = 'deleted';
        } elseif ($draft) {
            $fields += ['status' => 'deleted', 'draft_token' => null];
            if ($module !== 'aftersales_attachment') {
                $fields += ['deleted_at' => now(), 'deleted_by' => mb_substr(($actor->nickname ?? null) ?: $actor->username, 0, 80)];
            }
        }
        if ($module === 'sales_order_attachment' && ! $draft) {
            // 少数旧行仅写 deleted_at，原草稿绑定只判断 active，不能重新绑定已清理的附件。
            $fields['status'] = DB::raw("CASE WHEN status = 'active' AND deleted_at IS NOT NULL THEN 'deleted' ELSE status END");
        }
        abort_unless($record->update($fields + ['updated_at' => now()]) === 1, 409, '记录已变更，请刷新。');

        if ($row['table'] === 'erp_technical_drawing_revision_files') {
            DB::table('erp_technical_drawing_revisions')->where('id', $row['revision'])
                ->where('storage_disk', $row['disk'])->whereRaw('BINARY storage_path = ?', [$row['storage_path']])
                ->update(['storage_path' => '', 'updated_at' => now()]);
        }
    }
}
