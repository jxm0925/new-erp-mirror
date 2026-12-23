<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Models\Erp\FinanceAttachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PaymentRequestAttachmentService
{
    public const LIMITS = [
        'voucher' => 9, 'pay_qrcode' => 3, 'receipt' => 5, 'invoice' => 10, 'refund_proof' => 5, 'user_payee_qr' => 1,
    ];

    public function __construct(
        private readonly FinanceAttachmentApplicationService $attachments,
        private readonly PaymentRequestAccess $access,
        private readonly StorageFileObjects $objects,
        private readonly StorageFilePaths $paths,
    ) {}

    public function upload(UploadedFile $file, string $type, int $legacyId): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $isPdf = $type === 'invoice' && $ext === 'pdf';
        $mime = $file->getMimeType();
        // 不信任浏览器提交的 Content-Type，预览时还会由文件服务再次核对实际内容。
        if ((! $isPdf && ! in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true))
            || $mime !== StorageFileObjects::PREVIEWS[$ext]
            || (! $isPdf && (@getimagesize($file->getRealPath())['mime'] ?? null) !== $mime)
            || preg_match('~[\x00-\x1f\x7f/\\\\]~', $file->getClientOriginalName())
            || mb_strlen($file->getClientOriginalName()) > 255) {
            throw ValidationException::withMessages(['file' => '请上传有效的 JPG、PNG、WebP 或 GIF 图片，发票也支持 PDF。']);
        }

        return $this->present($this->attachments->upload($file, 'payment_request', null, $type, $legacyId));
    }

    /**
     * 调用方已在业务事务内新增或锁定父单。所有草稿只能认领一次，避免同一员工在两个窗口串用付款凭证。
     * 退款按每笔独立限额，返回的 ID 与退款记录一同写入本次操作日志。
     */
    public function bind(int $requestId, int $legacyId, string $type, array $ids, bool $replace = false): array
    {
        $this->requireTransaction();
        abort_unless(isset(self::LIMITS[$type]) && $type !== 'user_payee_qr', 422, '附件类型无效。');
        abort_if($replace && ($type !== 'pay_qrcode' || ! $ids), 422, '请上传新的收款码。');
        if (! $ids) return [];

        $limit = self::LIMITS[$type];
        Validator::make(['ids' => $ids], [
            'ids' => ['array', 'list', 'max:'.$limit],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ], ['ids.max' => "该类附件最多允许 {$limit} 份。", 'ids.*.*' => '附件编号无效或重复。'])->validate();
        $ids = array_map('intval', $ids);
        $drafts = $this->drafts($legacyId, $type)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        abort_unless($drafts->count() === count($ids), 403, '附件已绑定、已失效或不属于当前上传人及用途。');

        $current = $this->bound($requestId)->where('attachment_type', $type);
        if ($replace) {
            $current->update(['status' => 'replaced']);
        } elseif ($type !== 'refund_proof') {
            abort_if($current->lockForUpdate()->get(['id'])->count() + count($ids) > $limit, 422, "该类附件累计最多允许 {$limit} 份。");
        }

        $this->drafts($legacyId, $type)->whereIn('id', $ids)->update(['document_id' => $requestId]);

        return $ids;
    }

    public function grouped(int $requestId): array
    {
        $groups = array_fill_keys(array_keys(self::LIMITS), []);
        foreach ($this->bound($requestId)->orderBy('id')->get() as $file) {
            $groups[$file->attachment_type][] = $this->present($file);
        }

        return $groups;
    }

    public function file(int $id, object $actor, bool $download): StreamedResponse
    {
        $file = FinanceAttachment::query()->whereIn('document_type', ['payment_request', 'payment_user_payee'])
            ->where('status', 'active')->where('storage_path', '<>', '')->find($id);
        abort_unless($file, 404, '付款附件不存在或已被替换。');
        $legacyId = (int) $actor->legacy_id;
        if ($file->document_type === 'payment_user_payee' || $file->document_id === null) {
            abort_unless($this->access->permissions($actor)['view'], 403, '没有付款申请查看权限。');
        }
        if ($file->document_type === 'payment_user_payee') {
            $allowed = (int) $file->uploaded_by === $legacyId && $this->payees($legacyId)
                ->where('id', $file->document_id)->where('qr_attachment_id', $id)->exists();
        } elseif ($file->document_id === null) {
            $allowed = (int) $file->uploaded_by === $legacyId;
        } else {
            // 已绑定的回执、发票等均以当前单据可见性为准，上传人无额外永久授权。
            $allowed = $this->access->visible($actor)->where('id', $file->document_id)->exists();
        }
        abort_unless($allowed, 403, '无权访问该付款附件。');

        $disk = $file->storage_disk;
        $path = $file->storage_path;
        abort_unless(in_array($disk, ['local', 'oss'], true) && str_starts_with($path, FinanceAttachmentApplicationService::PAYMENT_DIRECTORY)
            && $this->paths->valid($path) && ($disk !== 'local' || $this->paths->localSafe($disk, $path)), 404, '付款附件路径无效。');

        return $this->objects->stream([
            'disk' => $disk, 'storage_path' => $path, 'file_name' => $file->original_name, 'file_size' => $file->file_size,
        ], ! $download);
    }

    public function myPayee(int $legacyId): ?array
    {
        $row = $this->payees($legacyId)->first();
        if (! $row) return null;

        $qr = $row->qr_attachment_id ? $this->personalQr($row)->first() : null;

        return (array) $row + ['qr_attachment' => $qr ? $this->present($qr) : null];
    }

    public function saveMyPayee(object $actor, array $data): array
    {
        return DB::transaction(function () use ($actor, $data) {
            $legacyId = (int) $actor->legacy_id;
            $current = $this->payees($legacyId)->lockForUpdate()->first();
            $bank = $data['payee_type'] === 'bank';
            $qrId = $bank ? null : (int) $data['qr_attachment_id'];
            $fields = [
                'user_name' => PaymentRequestWriter::name($actor),
                'payee_type' => $data['payee_type'], 'qr_attachment_id' => $qrId,
                'bank_name' => $bank ? $data['bank_name'] : null, 'bank_account' => $bank ? $data['bank_account'] : null,
                'remark' => $data['remark'] ?? null, 'updated_at' => now(),
            ];
            if ($current) {
                $profileId = $current->id;
                $this->payees($legacyId)->update($fields);
            } else {
                $profileId = DB::table('erp_payment_user_payees')->insertGetId($fields + [
                    'user_legacy_id' => $legacyId, 'created_at' => now(),
                ]);
            }
            if ((int) ($current->qr_attachment_id ?? 0) !== (int) $qrId) {
                if ($qrId) {
                    $updated = $this->drafts($legacyId, 'user_payee_qr')->whereKey($qrId)
                        ->update(['document_type' => 'payment_user_payee', 'document_id' => $profileId]);
                    abort_unless($updated === 1, 403, '请使用当前员工上传且未绑定的个人收款码。');
                }
                if ($current?->qr_attachment_id) {
                    $this->personalQr($current)->update(['status' => 'replaced']);
                }
            }

            // 审计只记收款方式，禁止在通用操作日志中留存员工卡号、收款码或附件地址。
            DB::table('erp_operation_logs')->insert([
                'module' => 'finance', 'action' => 'payment_payee_save', 'target_type' => 'erp_payment_user_payees',
                'target_id' => $profileId, 'operator_id' => $legacyId, 'operator_name' => $fields['user_name'],
                'old_snapshot' => $current ? PaymentRequestWriter::json(['payee_type' => $current->payee_type]) : null,
                'new_snapshot' => PaymentRequestWriter::json(['payee_type' => $fields['payee_type']]), 'created_at' => now(),
            ]);

            return $this->myPayee($legacyId);
        }, 3);
    }

    /** 在创建报销单的事务内冻结收款资料。仅复制引用，单据与个人资料各自授权，文件目录按物理对象保护共用原件。 */
    public function snapshotPayee(int $requestId, int $legacyId): ?array
    {
        $this->requireTransaction();
        $row = $this->payees($legacyId)->lockForUpdate()->first();
        if (! $row) return null;

        $snapshot = Arr::only((array) $row, ['user_name', 'payee_type', 'bank_name', 'bank_account', 'qr_attachment_id']);
        if ($row->qr_attachment_id) {
            $source = $this->personalQr($row)->lockForUpdate()->first();
            abort_unless($source, 422, '个人收款码已失效，请先更新收款方式。');
            $copy = $source->replicate();
            $copy->document_type = 'payment_request';
            $copy->document_id = $requestId;
            $copy->save();
            $snapshot['qr_attachment_id'] = $copy->id;
        }

        return $snapshot;
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('附件绑定必须与付款申请在同一事务内执行。');
        }
    }

    private function present(FinanceAttachment $file): array
    {
        $url = '/api/v1/erp/finance/payment-requests/attachments/'.$file->id.'/file';

        return $file->only(['id', 'attachment_type', 'original_name', 'mime_type', 'file_size', 'uploaded_by', 'uploaded_at'])
            + ['preview_url' => $url, 'download_url' => $url.'?download=1'];
    }

    private function drafts(int $legacyId, string $type)
    {
        return FinanceAttachment::query()->where('document_type', 'payment_request')->whereNull('document_id')
            ->where('uploaded_by', $legacyId)->where('attachment_type', $type)->where('status', 'active')->where('storage_path', '<>', '');
    }

    private function bound(int $requestId)
    {
        return FinanceAttachment::query()->where('document_type', 'payment_request')->where('document_id', $requestId)->where('status', 'active');
    }

    private function payees(int $legacyId)
    {
        return DB::table('erp_payment_user_payees')->where('user_legacy_id', $legacyId);
    }

    private function personalQr(object $row)
    {
        return FinanceAttachment::query()->whereKey($row->qr_attachment_id)->where('document_type', 'payment_user_payee')
            ->where('document_id', $row->id)->where('attachment_type', 'user_payee_qr')->where('uploaded_by', $row->user_legacy_id)
            ->where('status', 'active')->where('storage_path', '<>', '');
    }
}
