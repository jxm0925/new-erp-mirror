<?php

namespace App\Services\Erp;

use App\Domain\Finance\FinanceConstants;
use App\Models\Erp\FinanceAccountTransfer;
use App\Models\Erp\FinanceAttachment;
use App\Models\Erp\FinanceCashDocument;
use App\Models\Erp\FinanceInvoice;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FinanceAttachmentApplicationService
{
    public const PAYMENT_DIRECTORY = 'erp/finance-attachment/payment-request/';

    public function deleteDraftAttachment(int $id, bool $invoiceOnly, \Closure $authorize): void
    {
        // 初查只用于定位父单。与确认、删除草稿统一先锁父单，再锁附件并复核归属及有效状态。
        $target = FinanceAttachment::query()->where('status', 'active')->findOrFail($id);
        $type = $target->document_type;
        $allowed = $invoiceOnly ? ['finance_invoice'] : ['cash_document', 'account_transfer'];
        abort_unless(in_array($type, $allowed, true), 422, '该附件不属于此接口支持的单据类型。');

        DB::transaction(function () use ($id, $type, $target, $authorize): void {
            $document = match ($type) {
                'finance_invoice' => FinanceInvoice::query()->lockForUpdate()->findOrFail($target->document_id),
                'account_transfer' => FinanceAccountTransfer::query()->lockForUpdate()->findOrFail($target->document_id),
                'cash_document' => FinanceCashDocument::query()->lockForUpdate()->findOrFail($target->document_id),
            };
            $authorize(match ($type) {
                'finance_invoice' => 'finance.invoice.edit_draft',
                'account_transfer' => 'finance.payment.create',
                'cash_document' => match ($document->direction) {
                    FinanceConstants::DIRECTION_RECEIPT => 'finance.receipt.create',
                    FinanceConstants::DIRECTION_PAYMENT => 'finance.payment.create',
                    default => abort(422, '资金单收付方向无效，不能删除附件。'),
                },
            });
            abort_unless($document->status === FinanceConstants::STATUS_DRAFT && $document->confirmed_at === null,
                422, '仅未确认的草稿单据允许删除附件。');
            $attachment = FinanceAttachment::query()->where('document_type', $type)->where('document_id', $document->id)
                ->where('status', 'active')->lockForUpdate()->findOrFail($id);
            $attachment->update(['status' => 'deleted']);
        }, 5);
    }

    public function upload(UploadedFile $file, string $documentType, ?int $documentId, string $attachmentType, ?int $operatorId): FinanceAttachment
    {
        // 收款码及付款凭证须按单鉴权。禁止沿用公开盘或生成直链，草稿只在业务动作事务中绑定。
        $private = $documentType === 'payment_request';
        abort_unless($private ? ($documentId === null && $operatorId) : $documentId !== null, 422, '财务附件归属无效。');
        $disk = app(ThirdPartyServiceConfigService::class)->resolveUploadDisk(config('erp.finance_attachment_disk', 'oss'), 'local');
        if ($private && $disk !== 'oss') $disk = 'local';
        $directory = ($private ? self::PAYMENT_DIRECTORY : 'erp/finance-attachment/').date('Ymd');
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $options = $private ? ['visibility' => 'private'] : ($disk === 'oss' ? ['visibility' => 'public'] : []);
        $path = UploadStorage::putFileAs($disk, $directory, $file, Str::uuid().'.'.$extension, $options);
        try {
            return FinanceAttachment::create([
                'document_type' => $documentType, 'document_id' => $documentId, 'attachment_type' => $attachmentType,
                'original_name' => $file->getClientOriginalName(), 'storage_disk' => $disk, 'storage_path' => $path,
                'url' => $private || $disk === 'local' ? null : Storage::disk($disk)->url($path), 'mime_type' => $file->getMimeType(),
                'file_size' => $file->getSize(), 'uploaded_by' => $operatorId, 'uploaded_at' => now(), 'status' => 'active',
            ]);
        } catch (\Throwable $error) {
            UploadStorage::discard($disk, $path);
            throw $error;
        }
    }
}
