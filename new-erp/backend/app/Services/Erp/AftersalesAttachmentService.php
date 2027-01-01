<?php

namespace App\Services\Erp;

use App\Models\Erp\AftersalesAttachment;
use App\Models\Erp\AftersalesCase;
use App\Models\Erp\AftersalesClaim;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 售后附件：沿用订单附件的 storage_disk/storage_path 落盘方式。
 * 新建售后单/索赔尚无 ID 时先记 draft_token，保存成功后归并。
 */
final class AftersalesAttachmentService
{
    // 后缀与服务端识别结果必须同时吻合。未知二进制内容不能只靠改名为视频进入预览。
    private const INLINE_MIMES = [
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
        'gif' => ['image/gif'], 'webp' => ['image/webp'], 'bmp' => ['image/bmp', 'image/x-ms-bmp'],
        'mp4' => ['video/mp4'], 'mov' => ['video/quicktime', 'video/mp4'],
        'avi' => ['video/x-msvideo', 'video/avi'], 'webm' => ['video/webm'],
        'mpg' => ['video/mpeg'], 'mpeg' => ['video/mpeg'],
        'wmv' => ['video/x-ms-wmv', 'video/x-ms-asf', 'application/vnd.ms-asf'],
        'mkv' => ['video/x-matroska', 'application/x-matroska'],
        'pdf' => ['application/pdf'],
    ];
    public const SAFE_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'mp4', 'mov', 'avi', 'webm', 'mpg', 'mpeg', 'wmv', 'mkv',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt',
    ];

    public function upload(UploadedFile $file, array $attributes, object $actor): AftersalesAttachment
    {
        $this->assertWritable($attributes);
        $ext = strtolower($file->getClientOriginalExtension());
        $size = (int) $file->getSize();
        $this->assertPolicy($ext, $size);
        $name = $file->getClientOriginalName();
        if (mb_strlen($name) > 255 || preg_match('/[\p{Cc}\p{Cf}]/u', $name) !== 0) {
            throw ValidationException::withMessages(['file' => '附件名不能超过 255 个字符或包含控制字符。']);
        }
        $mime = $this->verifiedMime($file->getRealPath(), $ext);
        $disk = app(ThirdPartyServiceConfigService::class)->resolveUploadDisk(config('erp.sales_order_attachment_disk', 'oss'), 'local');
        // public 磁盘有 Web 直连入口，文件权限不能替代售后单授权。
        if ($disk === 'public') $disk = 'local';
        $directory = trim((string) config('erp.aftersales_attachment_prefix', 'erp/aftersales'), '/').'/'.date('Ymd');
        $storedName = Str::uuid().'.'.$ext;
        $path = UploadStorage::putFileAs($disk, $directory, $file, $storedName, ['visibility' => 'private']);

        try {
            $attributes = [
                ...$attributes,
                'original_name' => $name,
                'stored_name' => $storedName,
                'storage_disk' => $disk,
                'storage_path' => $path,
                'url' => null,
                'mime_type' => $mime,
                'file_size' => $size,
                'file_hash' => hash_file('sha256', $file->getRealPath()),
                'uploaded_by_legacy_id' => (int) $actor->legacy_id,
                'uploaded_by' => (string) $actor->name,
                'uploaded_at' => now(),
                'status' => 'active',
            ];
            // 传输期间不持锁。登记前再共享锁定规则，策略收紧或索赔终结都要清理刚上传的对象。
            return DB::transaction(function () use ($attributes, $ext, $size) {
                $this->assertPolicy($ext, $size);
                $this->assertWritable($attributes, true);
                return AftersalesAttachment::create($attributes);
            });
        } catch (\Throwable $error) {
            UploadStorage::discard($disk, $path);
            throw $error;
        }
    }

    private function assertPolicy(string $ext, int $size): void
    {
        $policy = app(SystemSettingService::class)->aftersalesAttachmentPolicy();
        if (!in_array($ext, $policy['allowed_extensions'], true)) {
            throw ValidationException::withMessages(['file' => '售后附件不允许该文件格式，请检查扩展名。']);
        }
        $max = $policy['max_size_mb'];
        if ($size <= 0 || $size > $max * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => "售后附件不能为空，单个文件不得超过 {$max} MB。"]);
        }
    }

    private function verifiedMime(string $path, string $ext): string
    {
        try {
            $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->file($path));
            $valid = match ($ext) {
                'pdf', 'docx', 'xlsx', 'doc', 'xls', 'txt' => SalesOrderAttachmentService::matchesDocument($path, $ext, $mime),
                default => in_array($mime, self::INLINE_MIMES[$ext] ?? [], true)
                    && (!str_starts_with($mime, 'image/') || getimagesize($path) !== false),
            };
            // 部分 finfo 版本返回通用容器类型。通过前面的格式检查后再标准化，便于播放器识别。
            if ($valid) return match ($mime) {
                'application/vnd.ms-asf' => 'video/x-ms-wmv',
                'application/x-matroska' => 'video/x-matroska',
                default => $mime,
            };
        } catch (\Throwable) {
            // 损坏的媒体、压缩包和读取异常一律转为校验失败，不把临时文件路径返回客户端。
        }
        throw ValidationException::withMessages(['file' => '附件内容与文件格式不匹配或包含不安全内容。']);
    }

    public function canPreview(AftersalesAttachment $attachment): bool
    {
        $ext = strtolower(pathinfo($attachment->original_name, PATHINFO_EXTENSION));
        return in_array($attachment->mime_type, self::INLINE_MIMES[$ext] ?? [], true);
    }

    public function response(AftersalesAttachment $attachment, bool $inline): StreamedResponse
    {
        // 后续收紧上传策略不能影响历史附件读取。文档下载始终使用二进制响应，禁止浏览器猜测内容。
        $inline = $inline && $this->canPreview($attachment);
        $disk = Storage::disk($attachment->storage_disk);
        abort_unless($disk->exists($attachment->storage_path), 404, '附件文件不存在。');
        return $disk->response(
            $attachment->storage_path, $attachment->original_name, [
                'Content-Type' => $inline ? $attachment->mime_type : 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ], $inline ? 'inline' : 'attachment'
        );
    }

    /** 草稿附件归并：case_id 由空改到售后单，或 claim 级 draft 改到 claim_id。 */
    public function bindDraft(int $caseId, ?string $draftToken, object $actor, ?int $claimId = null): void
    {
        if (! $draftToken) return;
        AftersalesAttachment::query()
            ->where('draft_token', $draftToken)->where('status', 'active')
            ->where('uploaded_by_legacy_id', (int) $actor->legacy_id)
            ->where('attachment_scope', $claimId ? 'claim' : 'case')
            ->whereNull('claim_id')
            ->where(fn ($q) => $q->whereNull('case_id')->orWhere('case_id', $caseId))
            ->update(['case_id' => $caseId, 'claim_id' => $claimId, 'draft_token' => null, 'updated_at' => now()]);
    }

    public function softDelete(AftersalesAttachment $attachment): void
    {
        DB::transaction(function () use ($attachment) {
            $this->assertWritable($attachment->getAttributes(), true);
            // 归并草稿也会更新附件，必须锁内确认归属没有变化，不能沿用归并前的授权。
            $current = AftersalesAttachment::query()->where('status', 'active')
                ->where('case_id', $attachment->case_id)->where('claim_id', $attachment->claim_id)
                ->where('attachment_scope', $attachment->attachment_scope)->where('draft_token', $attachment->draft_token)
                ->where('uploaded_by_legacy_id', $attachment->uploaded_by_legacy_id)
                ->lockForUpdate()->findOrFail($attachment->id);
            $current->update(['status' => 'deleted']);
        });
    }

    private function assertWritable(array $attributes, bool $lock = false): void
    {
        $caseId = $attributes['case_id'] ?? null;
        $claimId = $attributes['claim_id'] ?? null;
        // 与索赔跟进一致，按索赔 → 售后单加锁。已关闭售后单仍可继续索赔，终态凭证只读。
        if ($claimId) {
            $claim = AftersalesClaim::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($claimId);
            abort_if($caseId && (int) $caseId !== (int) $claim->case_id, 422, '附件索赔与售后单不一致。');
            abort_if(in_array($claim->status, ['paid', 'rejected', 'abandoned'], true), 422, '索赔已终结，不能再上传或删除凭证。');
            $caseId = $claim->case_id;
        }
        if (! $caseId) return;
        $case = AftersalesCase::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($caseId);
        if ($claimId || ($attributes['attachment_scope'] ?? null) === 'claim') {
            abort_if($case->status === 'cancelled', 422, '售后单已取消，不能再上传或删除凭证。');
        } else {
            app(AftersalesCaseApplicationService::class)->assertEditable($case);
        }
    }
}
