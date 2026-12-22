<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\MfgDrawing;
use App\Models\Erp\MfgWorkOrder;
use App\Models\Erp\MfgWorkOrderTech;
use App\Services\Erp\TechnicalDrawingSourceService;
use App\Services\Erp\ThirdPartyServiceConfigService;
use App\Services\Erp\UploadStorage;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** 工单直属图纸和定制技术共用版本、审计及文件存储，普通工单不生成技术单。 */
final class WorkOrderDrawingService
{
    use ProductionActor;

    public const PUBLIC_DIRECTORY = 'erp/production/drawings/';
    private const DRAWING_EXT = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'dwg', 'dxf', 'step', 'stp', 'zip'];
    private const MAX_KB = 51200;
    private const MAX_FILES = 10;

    public function __construct(
        private readonly TechnicalDrawingSourceService $sources,
        private readonly MfgWorkOrderAuditService $audit,
    ) {}

    /** 文件先落盘，避免持有工单锁时复制大文件。调用方只传服务端生成的元数据给建单服务。 */
    public function storeUploadedFiles(Request $request, array $files): array
    {
        $this->checkCount($files);
        foreach ($files as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) $this->fail('file_invalid', '请上传有效的图纸文件。');
            if (! in_array(strtolower($file->getClientOriginalExtension()), self::DRAWING_EXT, true)) {
                $this->fail('file_type', '图纸只支持 PDF、图片、DWG/DXF、STEP 或 ZIP。');
            }
            if ($file->getSize() > self::MAX_KB * 1024) $this->fail('file_size', '单份图纸不能超过 50 MB。');
        }

        $stored = [];
        $disk = app(ThirdPartyServiceConfigService::class)->resolveUploadDisk(
            config('erp.work_order_drawing_disk', env('ERP_WORK_ORDER_DRAWING_DISK', 'oss')), 'public'
        );
        $directory = self::PUBLIC_DIRECTORY.date('Ymd');
        try {
            foreach ($files as $file) {
                $name = Str::uuid().'.'.strtolower($file->getClientOriginalExtension());
                $path = UploadStorage::putFileAs($disk, $directory, $file, $name,
                    $disk === 'oss' ? ['visibility' => 'public'] : [], useStoreAs: $disk !== 'oss');
                // URL 或文件摘要计算异常时，本批已经成功写入的对象也需一起回滚。
                $stored[] = ['path' => $path, 'storage_path' => $path, 'storage_disk' => $disk];
                $stored[array_key_last($stored)] += [
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'url' => $disk === 'oss'
                        ? (self::ossPreviewUrl($path, null) ?? $this->fail('file_url_failed', '图纸访问地址生成失败，请检查 OSS 配置。', 502))
                        : $request->getSchemeAndHttpHost().'/'.ltrim($this->publicUrl($path), '/'),
                    'mime_type' => $file->getMimeType(), 'file_size' => (int) $file->getSize(),
                    'file_hash' => hash_file('sha256', $file->getRealPath()) ?: null,
                ];
            }
            // 若调用方已有外层事务，内层建单成功也可能被整体回滚。不要在可重试的内层事务里提前删图。
            if (DB::transactionLevel() > 0) DB::afterRollBack(fn () => $this->discardStoredFiles($stored));
        } catch (Throwable $error) {
            $this->discardStoredFiles($stored);
            throw $error;
        }
        return $stored;
    }

    public function discardStoredFiles(array $storedFiles): void
    {
        foreach ($storedFiles as $file) {
            $path = (string) ($file['storage_path'] ?? $file['path'] ?? '');
            if (! preg_match('#^erp/production/drawings/[0-9]{8}/[0-9a-f-]{36}\.[a-z]+$#D', $path)) continue;
            UploadStorage::discard($file['storage_disk'] ?? 'public', $path);
        }
    }

    /**
     * 调用方在事务内新建工单或持有工单写锁。替换只允许一对一，旧版本保留供追溯。
     * @return list<MfgDrawing>
     */
    public function attachToWorkOrder(MfgWorkOrder $wo, array $storedFiles, object $actor, ?string $drawingName = null, ?int $replaceId = null): array
    {
        if (DB::transactionLevel() < 1) throw new \LogicException('工单图纸必须随业务事务保存。');
        $this->checkOpen($wo);
        $this->checkCount($storedFiles);
        $tech = MfgWorkOrderTech::query()->where('work_order_id', $wo->id)->lockForUpdate()->first();
        $old = null;
        if ($replaceId !== null) {
            if (count($storedFiles) !== 1) $this->fail('drawing_replace', '替换图纸时请只上传 1 份文件。');
            $old = MfgDrawing::query()->where('work_order_id', $wo->id)->where('status', 'active')->lockForUpdate()->find($replaceId);
            if (! $old) $this->fail('drawing_invalid', '要替换的图纸不存在或已被替换。');
            $old->update(['status' => 'replaced']);
            $this->sources->deactivateFile('work_order', $wo->id, $old->id);
        }

        $created = [];
        foreach ($storedFiles as $file) {
            $name = trim((string) $drawingName) ?: $old?->drawing_name ?: Str::beforeLast($file['original_name'], '.') ?: $file['original_name'];
            $drawing = MfgDrawing::create([
                'work_order_id' => $wo->id, 'drawing_name' => mb_substr($name, 0, 200),
                'version_no' => $old ? $old->version_no + 1 : 1, 'replaced_drawing_id' => $old?->id,
                'original_name' => $file['original_name'], 'storage_disk' => $file['storage_disk'] ?? 'public', 'storage_path' => $file['storage_path'],
                'url' => $file['url'] ?? null, 'mime_type' => $file['mime_type'] ?? null, 'file_size' => $file['file_size'] ?? 0,
                'file_hash' => $file['file_hash'] ?? null, 'status' => 'active',
                'uploaded_by_legacy_id' => $this->actorId($actor), 'uploaded_by' => $this->actorName($actor), 'uploaded_at' => now(),
            ]);
            $content = ($old ? '替换图纸 ' : '上传图纸 ').$drawing->drawing_name.' V'.$drawing->version_no;
            if ($old) $content .= '（原 V'.$old->version_no.'）';
            if ($tech?->status === 'released') $content .= '，车间会看到“图纸已更新”';
            $this->audit->log($wo, 'tech_drawing', null, null, $content, $actor, ['drawing_id' => $drawing->id, 'replaced_drawing_id' => $old?->id]);
            $created[] = $drawing;
        }
        if ($tech?->status === 'released') $tech->update(['drawings_updated_at' => now()]);
        return $created;
    }

    public function uploadForWorkOrder(int $workOrderId, array $storedFiles, ?string $drawingName, ?int $replaceId, object $actor): array
    {
        try {
            return DB::transaction(function () use ($workOrderId, $storedFiles, $drawingName, $replaceId, $actor) {
                $wo = MfgWorkOrder::query()->lockForUpdate()->findOrFail($workOrderId);
                return $this->attachToWorkOrder($wo, $storedFiles, $actor, $drawingName, $replaceId);
            }, 5);
        } catch (Throwable $error) {
            $this->discardStoredFiles($storedFiles);
            throw $error;
        }
    }

    public function deleteForWorkOrder(int $workOrderId, int $drawingId, object $actor): void
    {
        DB::transaction(function () use ($workOrderId, $drawingId, $actor) {
            $wo = MfgWorkOrder::query()->lockForUpdate()->findOrFail($workOrderId);
            $this->checkOpen($wo);
            $tech = MfgWorkOrderTech::query()->where('work_order_id', $wo->id)->lockForUpdate()->first();
            $active = MfgDrawing::query()->where('work_order_id', $wo->id)->where('status', 'active')->lockForUpdate();
            $drawing = (clone $active)->find($drawingId);
            if (! $drawing) $this->fail('drawing_invalid', '工单图纸不存在、已删除或已被替换。');
            // 子单只能用自己仍有效的图纸满足开工要求，父单及客户确认版不能替代。锁定读避免并发删光。
            if ($wo->source_type === 'work_order' && in_array($wo->status, ['released', 'in_progress', 'paused'], true)
                && ! $active->where('id', '!=', $drawingId)->first(['id'])) {
                $this->fail('last_drawing', '已下达的半成品子工单至少需保留 1 份加工/焊接图纸，如需更换请先上传新图纸再删除旧图');
            }
            $drawing->update(['status' => 'deleted']);
            $this->sources->deactivateFile('work_order', $wo->id, $drawing->id);
            if ($tech?->status === 'released') $tech->update(['drawings_updated_at' => now()]);
            $this->audit->log($wo, 'tech_drawing', null, null, "删除图纸 {$drawing->drawing_name} V{$drawing->version_no}", $actor, ['drawing_id' => $drawing->id]);
        }, 5);
    }

    public function activeForWorkOrder(int $workOrderId): array
    {
        $drawings = MfgDrawing::query()->where('work_order_id', $workOrderId)->where('status', 'active')->orderBy('id')->get();
        if ($drawings->isEmpty()) return [];
        $versions = array_column($this->sources->forSource('work_order', $workOrderId), null, 'source_file_id');
        // 先显示随单上传的加工图，再显示关联的图纸版本。私有图纸保留带权限校验的下载地址。
        return $drawings->sortBy(fn ($d) => isset($versions[$d->id]) ? 1 : 0)->map(fn ($d) => self::withVersion([
            'id' => $d->id, 'drawing_name' => $d->drawing_name, 'version_no' => $d->version_no,
            'original_name' => $d->original_name,
            'url' => match ($d->storage_disk) {
                'oss' => self::ossPreviewUrl($d->storage_path, $d->url),
                'public' => $d->storage_path ? $this->publicUrl($d->storage_path) : $d->url,
                default => $d->url,
            },
            'mime_type' => $d->mime_type, 'file_size' => $d->file_size, 'uploaded_by' => $d->uploaded_by,
            'uploaded_at' => $d->uploaded_at?->toDateTimeString(),
        ], $versions[$d->id] ?? null))->filter()->values()->all();
    }

    /** 同一技术版又被订单按文件选用时，工单图纸记录上的整版首件可能不属于本行。 */
    public static function withVersion(array $row, ?array $version): ?array
    {
        $row['technical_drawing'] = $version;
        if (!isset($version['selected_file_ids'])) return $row;
        $primary = $version['files'][0] ?? null;
        if (!$primary) return null;
        return array_replace($row, ['original_name' => $primary['original_name'], 'url' => $primary['download_url'],
            'mime_type' => $primary['mime_type'], 'file_size' => $primary['file_size']]);
    }

    public static function ossPreviewUrl(?string $path, ?string $storedUrl): ?string
    {
        // 版本库和 CRM 私有文件也会被关联为工单图纸，必须保留绑定时生成的鉴权下载路由。
        if (! $path || str_starts_with((string) $storedUrl, '/api/v1/erp/production/technical-drawings/')
            || ! app(ThirdPartyServiceConfigService::class)->isAliyunOssAvailable()) {
            return $storedUrl;
        }
        try {
            return Storage::disk('oss')->url($path) ?: $storedUrl;
        } catch (Throwable) {
            // 读取历史图纸可保留上传时的原地址，绝不能将 OSS 对象路径拼到本地 public 盘。
            return $storedUrl;
        }
    }

    private function publicUrl(string $path): string
    {
        $url = Storage::disk('public')->url($path);
        return parse_url($url, PHP_URL_PATH) ?: $url;
    }

    private function checkCount(array $files): void
    {
        if (! $files || count($files) > self::MAX_FILES) $this->fail('drawing_count', '请一次上传 1 至 10 份图纸。');
    }

    private function checkOpen(MfgWorkOrder $wo): void
    {
        if (! in_array($wo->status, ['planned', 'released', 'in_progress', 'paused'], true)) {
            $this->fail('status_invalid', '工单已结束，不能再维护图纸。');
        }
    }
}
