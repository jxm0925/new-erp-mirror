<?php

namespace App\Services\Erp;

use App\Models\Erp\PurchaseAttachment;
use App\Models\Erp\PurchaseExchangeOrder;
use App\Models\Erp\PurchaseOrder;
use App\Models\Erp\PurchaseReceipt;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PurchaseAttachmentApplicationService
{
    public function upload(UploadedFile $file, array $attributes, ?object $user = null): PurchaseAttachment
    {
        $disk = app(ThirdPartyServiceConfigService::class)->resolveUploadDisk(config('erp.purchase_attachment_disk', 'oss'), 'local');
        $directory = trim((string) config('erp.purchase_attachment_prefix', 'erp/purchase-attachment'), '/').'/'.date('Ymd');
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $storedName = Str::uuid().'.'.$extension;
        $options = $disk === 'oss' ? ['visibility' => 'public'] : [];
        $path = UploadStorage::putFileAs($disk, $directory, $file, $storedName, $options);

        try {
            return DB::transaction(fn () => PurchaseAttachment::create([
                ...$attributes,
                'original_name' => $file->getClientOriginalName(),
                'stored_name' => $storedName,
                'storage_disk' => $disk,
                'storage_path' => $path,
                'url' => $disk === 'local' ? null : Storage::disk($disk)->url($path),
                'mime_type' => $file->getMimeType(),
                'file_size' => $file->getSize(),
                'file_hash' => hash_file('sha256', $file->getRealPath()),
                'uploaded_by_legacy_id' => $user->legacy_id ?? null,
                'uploaded_by' => $user ? ($user->nickname ?: $user->username) : null,
                'uploaded_at' => now(),
                'status' => 'active',
            ]));
        } catch (\Throwable $error) {
            UploadStorage::discard($disk, $path);
            throw $error;
        }
    }

    public function bindDraft(string $documentType, int $documentId, ?string $draftToken, ?int $operatorId): void
    {
        if ($draftToken === null || $draftToken === '') return;

        // 令牌来自浏览器，不能代替上传人的身份。锁定本批后再绑定，防止两个并发保存
        // 让后保存的单据看似成功却丢失附件。没有选过附件的页面也会传空批次的令牌。
        DB::transaction(function () use ($documentType, $documentId, $draftToken, $operatorId) {
            $attachments = PurchaseAttachment::query()
                ->where('draft_token', $draftToken)->where('status', 'active')
                ->lockForUpdate()->get(['id', 'document_id', 'document_type', 'uploaded_by_legacy_id', 'draft_token']);
            if ($attachments->isEmpty()) return;
            foreach ($attachments as $attachment) {
                abort_if(!$operatorId || (int) $attachment->uploaded_by_legacy_id !== $operatorId
                    || $attachment->document_type !== $documentType || $attachment->draft_token !== $draftToken,
                    403, '附件与当前上传人或单据类型不匹配，无法绑定');
                abort_if($attachment->document_id !== null && (int) $attachment->document_id !== $documentId,
                    409, '该批附件已绑定其他单据，请核对保存结果');
            }
            PurchaseAttachment::query()->whereKey($attachments->modelKeys())->whereNull('document_id')
                ->update(['document_id' => $documentId, 'updated_at' => now()]);
        });
    }

    public function softDelete(PurchaseAttachment $attachment, object $actor): void
    {
        DB::transaction(function () use ($attachment, $actor) {
            $type = $attachment->document_type;
            $documentId = $attachment->document_id;
            // 与保存、整单删除保持单头在前的锁序。提交或到货确认若先完成，必须按锁后的状态拒绝删除。
            if ($documentId !== null) {
                $model = match ($type) {
                    'order' => PurchaseOrder::class,
                    'receipt' => PurchaseReceipt::class,
                    'exchange' => PurchaseExchangeOrder::class,
                };
                $document = $model::query()->lockForUpdate()->findOrFail($documentId);
                $editable = match ($type) {
                    'order' => $document->purchase_status === 'draft',
                    'receipt' => $document->confirm_status === 'draft' && $document->receipt_status === 'draft'
                        && $document->confirmed_at === null && $document->stock_post_status === 'pending',
                    'exchange' => $document->exchange_status === 'processing',
                };
                abort_unless($editable, 422, '只有可编辑状态的采购单据允许删除附件');
            }

            // 预检后暂存附件可能已被保存绑定。不能沿用原来的未绑定身份越过单头状态检查。
            $current = PurchaseAttachment::query()->where('status', 'active')
                ->where('document_type', $type)->where('document_id', $documentId)
                ->lockForUpdate()->findOrFail($attachment->id);
            if ($documentId === null && in_array($type, ['order', 'receipt'], true)) {
                abort_unless(filled($current->draft_token) && (int) $actor->legacy_id > 0
                    && (int) $current->uploaded_by_legacy_id === (int) $actor->legacy_id,
                    403, '只能删除本人上传的暂存采购附件');
            }
            $current->update([
                'status' => 'deleted',
                'deleted_by' => $actor->nickname ?: $actor->username ?: '系统',
                'deleted_at' => now(),
            ]);
            if ($documentId !== null) {
                app(PurchaseDocumentApplicationService::class)->log(
                    'purchase_'.$type, (int) $documentId, 'delete_attachment', '删除采购附件：'.$current->original_name
                );
            }
        });
    }
}
