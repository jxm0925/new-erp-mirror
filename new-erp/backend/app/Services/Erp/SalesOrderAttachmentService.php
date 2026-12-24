<?php

namespace App\Services\Erp;

use App\Models\Erp\CrmOpportunityOrder;
use App\Models\Erp\SalesOrderAttachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SalesOrderAttachmentService
{
    /** 商机选取和本机上传共用白名单，实际入库前还要校验文件内容。 */
    public static function allowedExtensions(string $attachmentType): array
    {
        $office = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];
        $images = ['jpg', 'jpeg', 'png', 'webp'];
        return match ($attachmentType) {
            'design_drawing', 'customer_drawing' => ['dwg', 'dxf', 'pdf', ...$images, ...$office],
            // 保留旧客户端上传 Excel、PPT 合同的能力，新建页合同卡片只提供常用格式。
            'contract', 'customer_agreement', 'technical_agreement' => ['pdf', ...$office, ...$images],
            'public_attachment', 'configuration_note', 'other' => [...$images, 'pdf', ...$office, 'txt', 'zip', 'rar'],
            default => abort(422, '无效的销售订单附件类型'),
        };
    }

    public function upload(UploadedFile $file, array $attributes, ?object $user = null): SalesOrderAttachment
    {
        return $this->store($file, $file->getMimeType(), $file->getSize(), $attributes, $user);
    }

    public function storeFromLocalFile(string $localPath, string $originalName, string $mimeType, int $fileSize, array $attributes, ?object $user = null): SalesOrderAttachment
    {
        return $this->store(new UploadedFile($localPath, $originalName, $mimeType), $mimeType, $fileSize, $attributes, $user);
    }

    private function store(UploadedFile $file, ?string $mimeType, int $fileSize, array $attributes, ?object $user): SalesOrderAttachment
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
                'mime_type' => $mimeType,
                'file_size' => $fileSize,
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
        $pending = SalesOrderAttachment::query()
            ->where('draft_token', $draftToken)
            ->where('attachment_scope', 'order')
            ->whereNull('sales_order_id')
            ->where('status', 'active');
        // 新建时尚无订单 ID。最终挂单以创建事务已保存的商机、开单人为准，防止复用草稿令牌串单。
        $imports = (clone $pending)->where('metadata->source', 'crm_opportunity')->lockForUpdate()
            ->get(['metadata', 'uploaded_by_legacy_id']);
        if ($imports->isNotEmpty()) {
            $link = CrmOpportunityOrder::query()->where('order_id', $orderId)->first();
            foreach ($imports as $file) {
                abort_unless($link && (int) $link->opportunity_id === (int) ($file->metadata['opportunity_id'] ?? 0)
                    && (int) $link->created_by_legacy_id === (int) $file->uploaded_by_legacy_id,
                    422, '所选商机资料与当前订单来源或开单人不一致，请重新选择。');
            }
        }
        $pending->update(['sales_order_id' => $orderId, 'updated_at' => now()]);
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
