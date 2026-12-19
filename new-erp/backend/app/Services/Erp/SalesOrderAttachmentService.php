<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesOrderAttachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SalesOrderAttachmentService
{
    public function upload(UploadedFile $file, array $attributes, ?object $user = null): SalesOrderAttachment
    {
        $disk = app(ThirdPartyServiceConfigService::class)->resolveUploadDisk(config('erp.sales_order_attachment_disk', 'oss'), 'public');
        $directory = trim((string) config('erp.sales_order_attachment_prefix', 'erp/sales-order'), '/').'/'.date('Ymd');
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $storedName = Str::uuid().'.'.$extension;
        $path = UploadStorage::putFileAs($disk, $directory, $file, $storedName, $disk === 'oss' ? ['visibility' => 'public'] : []);

        try {
            $record = [
                ...$attributes,
                'original_name' => $file->getClientOriginalName(),
                'stored_name' => $storedName,
                'storage_disk' => $disk,
                'storage_path' => $path,
                'url' => $disk === 'public' ? UploadStorage::publicUrl(request(), $path) : Storage::disk($disk)->url($path),
                'mime_type' => $file->getMimeType(),
                'file_size' => $file->getSize(),
                'file_hash' => hash_file('sha256', $file->getRealPath()),
                'uploaded_by_legacy_id' => $user->legacy_id ?? null,
                'uploaded_by' => $user ? ($user->nickname ?: $user->username) : null,
                'uploaded_at' => now(),
                'status' => 'active',
            ];
            // 新版本登记失败时，旧附件仍应有效，且只清理这次上传的文件。
            return DB::transaction(function () use ($record) {
                $record['version_no'] = 1;
                if (!empty($record['replaced_attachment_id'])) {
                    $previous = SalesOrderAttachment::query()->where('status', 'active')->lockForUpdate()->findOrFail($record['replaced_attachment_id']);
                    $record['version_no'] = (int) $previous->version_no + 1;
                    $previous->update(['status' => 'replaced']);
                }
                return SalesOrderAttachment::create($record);
            });
        } catch (\Throwable $error) {
            UploadStorage::discard($disk, $path);
            throw $error;
        }
    }

    public function softDelete(SalesOrderAttachment $attachment, string $operator): void
    {
        $attachment->update([
            'status' => 'deleted',
            'deleted_by' => $operator,
            'deleted_at' => now(),
        ]);
    }

    public function bindOrderDraft(int $orderId, ?string $draftToken): void
    {
        if (!$draftToken) return;
        SalesOrderAttachment::query()
            ->where('draft_token', $draftToken)
            ->where('attachment_scope', 'order')
            ->whereNull('sales_order_id')
            ->where('status', 'active')
            ->update(['sales_order_id' => $orderId, 'updated_at' => now()]);
    }

    public function bindLineDraft(int $orderId, int $lineId, ?string $draftToken, ?string $lineUuid): void
    {
        if (!$draftToken || !$lineUuid) return;
        SalesOrderAttachment::query()
            ->where('draft_token', $draftToken)
            ->where('line_uuid', $lineUuid)
            ->whereNull('sales_order_line_id')
            ->where('status', 'active')
            ->update([
                'sales_order_id' => $orderId,
                'sales_order_line_id' => $lineId,
                'updated_at' => now(),
            ]);
    }
}
