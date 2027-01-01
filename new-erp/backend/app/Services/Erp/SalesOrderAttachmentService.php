<?php

namespace App\Services\Erp;

use App\Models\Erp\CrmOpportunityOrder;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderAttachment;
use App\Models\Erp\SalesOrderLine;
use App\Models\Erp\SalesOrderLog;
use App\Services\Erp\Crm\CrmOpportunityOrderService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SalesOrderAttachmentService
{
    private const MAX_OFFICE_BYTES = 200 * 1024 * 1024;
    private const IMAGE = ['jpg', 'jpeg', 'png', 'webp'];
    private const OFFICE = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];
    private const CAD = ['dwg', 'dxf', 'step', 'stp', 'igs', 'iges'];
    public const SAFE_EXTENSIONS = [...self::IMAGE, 'pdf', ...self::OFFICE, 'txt', 'zip', 'rar', ...self::CAD];

    public static function policy(): array
    {
        return app(SystemSettingService::class)->salesRules()['order_attachment_policy'];
    }

    /** 分类上限始终由服务端决定。配置只能缩小范围，商机候选与实际导入使用同一交集。 */
    public static function allowedExtensions(string $attachmentType, ?array $policy = null): array
    {
        $formats = match ($attachmentType) {
            'contract' => ['pdf', ...self::OFFICE, ...self::IMAGE],
            'design_drawing', 'customer_drawing', 'customer_agreement', 'technical_agreement'
                => [...self::CAD, 'pdf', ...self::IMAGE, ...self::OFFICE],
            'public_attachment', 'configuration_note', 'other' => self::SAFE_EXTENSIONS,
            default => abort(422, '无效的销售订单附件类型'),
        };
        return array_values(array_intersect($formats, ($policy ?? self::policy())['allowed_extensions']));
    }

    public static function matchesDocument(string $path, string $ext, string $mime): bool
    {
        return match ($ext) {
            'pdf' => $mime === 'application/pdf'
                && preg_match('/\A%PDF-\d\.\d[ \t]*[\r\n]/', file_get_contents($path, false, null, 0, 32)) === 1
                && preg_match('/%%EOF\s*\z/', file_get_contents($path, false, null, max(0, filesize($path) - 1024))) === 1,
            'docx', 'xlsx', 'pptx' => self::matchesOfficeArchive($path, $ext, $mime),
            // 部分 finfo 直接识别成 Word/Excel 等，仍必须验证 OLE2 头。
            'doc', 'xls', 'ppt' => in_array($mime, [
                ['doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'ppt' => 'application/vnd.ms-powerpoint'][$ext],
                'application/vnd.ms-office', 'application/x-ole-storage', 'application/cdfv2', 'application/octet-stream',
            ], true) && file_get_contents($path, false, null, 0, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1",
            'txt' => in_array($mime, ['text/plain', 'text/csv', 'application/octet-stream'], true)
                && self::matchesText($path),
            default => false,
        };
    }

    private static function matchesText(string $path): bool
    {
        // 最大文件可达 200 MB，逐块核对完整 UTF-8，保留块尾识别跨界的脚本标记。
        $stream = fopen($path, 'rb');
        if (!$stream) return false;
        try {
            $tail = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && !feof($stream))) return false;
                for ($extra = 0; !mb_check_encoding($chunk, 'UTF-8'); ++$extra) {
                    if ($extra === 3 || ($byte = fgetc($stream)) === false) return false;
                    $chunk .= $byte;
                }
                $text = $tail.$chunk;
                if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|<\?|<\s*(?:!doctype|html|script|svg|iframe|object|embed|img|link|style|body|meta)\b|javascript\s*:|#!\s*\/|@echo\s+off/i', $text) !== 0) {
                    return false;
                }
                $tail = substr($text, -256);
            }
            return true;
        } finally {
            fclose($stream);
        }
    }

    public static function matchesOfficeArchive(string $path, string $extension, string $mime): bool
    {
        $parts = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'];
        if (!isset($parts[$extension]) || (!str_starts_with($mime, 'application/vnd.openxmlformats-officedocument.')
            && !in_array($mime, ['application/zip', 'application/x-zip-compressed', 'application/octet-stream', 'application/vnd.ms-office'], true))) {
            return false;
        }

        try {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS) !== true) return false;
            try {
                if ($zip->numFiles > 2000) return false;
                $main = $parts[$extension];
                $required = ['[Content_Types].xml' => 'Types', $main => pathinfo($main, PATHINFO_FILENAME)];
                $seen = [];
                $declared = $compDeclared = $read = 0;
                // 必选部件按标准路径匹配。其余部件也要按索引核对，按名字读取可能漏掉同名的第二个文件。
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if (!$stat || $stat['size'] < 0 || $stat['comp_size'] < 0) return false;
                    $raw = (string) $stat['name'];
                    if ($raw === '' || str_contains($raw, '\\') || str_starts_with($raw, '/')
                        || preg_match('/^[A-Za-z]:/', $raw) === 1) return false;
                    $name = $raw;
                    $key = mb_strtolower(rtrim($name, '/'), 'UTF-8');
                    if ($key === '' || isset($seen[$key]) || preg_match('~\p{C}|(?:^|/)\.{1,2}(?:/|$)|//~u', $name) !== 0) return false;
                    $seen[$key] = true;

                    $size = $stat['size'];
                    // 小表格允许高重复率，同时限制累计压缩比，避免拆分成多个小条目绕过。
                    $compDeclared += $stat['comp_size'];
                    if (($declared += $size) > self::MAX_OFFICE_BYTES
                        || ($size > 10 * 1024 * 1024 && $size > max(1, $stat['comp_size']) * 100)
                        || ($declared > 10 * 1024 * 1024 && $declared > max(1, $compDeclared) * 100)) return false;
                    if (str_ends_with($name, '/')) {
                        if ($size !== 0) return false;
                        continue;
                    }
                    $xml = str_ends_with($key, '.xml') || str_ends_with($key, '.rels');
                    $root = $required[$stat['name']] ?? null;
                    if ($xml && (!$size || $size > 100 * 1024 * 1024)) return false;
                    if (!self::matchesOfficePart($zip, $i, $stat, $xml, $root, $read)) return false;
                    unset($required[$stat['name']]);
                }
                return !$required && $read === $declared;
            } finally {
                $zip->close();
            }
        } catch (\Throwable) {
            // 统一拒绝损坏包和解码异常，不能把上传临时路径带回客户端。
            return false;
        }
    }

    private static function matchesOfficePart(\ZipArchive $zip, int $index, array $stat, bool $xml, ?string $expectedRoot, int &$read): bool
    {
        $stream = $zip->getStreamIndex($index);
        if (!$stream) return false;
        try {
            $root = null;
            if ($xml) {
                $parser = xml_parser_create_ns(null, '|');
                xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, false);
                xml_set_external_entity_ref_handler($parser, static fn () => false);
                xml_set_element_handler($parser, static function ($parser, string $name) use (&$root) {
                    $root ??= $name;
                }, null);
            }
            $crc = hash_init('crc32b');
            $remaining = $stat['size'];
            $tail = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && !feof($stream))) return false;
                $bytes = strlen($chunk);
                if (($remaining -= $bytes) < 0 || ($read += $bytes) > self::MAX_OFFICE_BYTES) return false;
                hash_update($crc, $chunk);
                if (!$xml) continue;
                // 先拦截声明再交给解析器。去掉 UTF-16 零字节并保留上块末尾，避免跨块漏检。
                $text = $tail.str_replace("\0", '', $chunk);
                if (stripos($text, '<!DOCTYPE') !== false || stripos($text, '<!ENTITY') !== false
                    || !xml_parse($parser, $chunk, false)) return false;
                $tail = substr($text, -16);
            }
            if ($remaining !== 0 || hexdec(hash_final($crc)) !== $stat['crc']) return false;
            return !$xml || (xml_parse($parser, '', true) && $root !== null
                && ($expectedRoot === null || Str::afterLast($root, '|') === $expectedRoot));
        } finally {
            fclose($stream);
        }
    }

    public static function matchesCadText(string $path, string $extension, string $mime): bool
    {
        $step = in_array($extension, ['step', 'stp'], true);
        $specific = $step ? ['application/step', 'model/step', 'application/x-step'] : ['application/iges', 'model/iges', 'application/x-iges'];
        if (!in_array($mime, ['text/plain', 'application/octet-stream', ...$specific], true)) return false;

        $stream = fopen($path, 'rb');
        if (!$stream) return false;
        try {
            return $step ? self::matchesStep($stream) : self::matchesIges($stream);
        } finally {
            fclose($stream);
        }
    }

    private static function matchesStep($stream): bool
    {
        // 按块扫描整份图纸，避免 200 MB 文件耗尽 PHP 内存。保留上块尾部以识别跨块脚本和段标记。
        $tail = '';
        $header = $data = false;
        while (!feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) return false;
            if ($chunk === '') break;
            // STEP 交换文本可包含 UTF-8 中文名。块尾若截断多字节字符，最多补读其余三字节。
            for ($extra = 0; !mb_check_encoding($chunk, 'UTF-8'); ++$extra) {
                if ($extra === 3 || ($byte = fgetc($stream)) === false) return false;
                $chunk .= $byte;
            }
            if ($tail === '' && !preg_match('/\A(?:\xEF\xBB\xBF)?\s*ISO-10303-21;/', $chunk)) return false;
            $text = $tail.$chunk;
            if (self::unsafeCadText($text)) return false;
            $header = $header || preg_match('/\bHEADER\s*;/', $text);
            $data = $data || ($header && preg_match('/\bDATA\s*[(;]/', $text));
            $tail = substr($text, -256);
        }
        return $data && preg_match('/END-ISO-10303-21;\s*\z/', $tail) === 1;
    }

    private static function matchesIges($stream): bool
    {
        // IGES 固定 80 列，第 73 列为段名，末 7 列为各段内连续序号，终止段只允许一条。
        $sections = 'SGDPT';
        $section = -1;
        $sequence = 0;
        while (($line = fgets($stream, 84)) !== false) {
            $line = rtrim($line, "\r\n");
            if (strlen($line) !== 80 || !preg_match('/^[ -~]{72}([SGDPT]) *([0-9]+)$/D', $line, $match)
                || self::unsafeCadText($line)) return false;
            $index = strpos($sections, $match[1]);
            if ($index === $section + 1) {
                $section = $index;
                $sequence = 0;
            }
            if ($index !== $section || (int) $match[2] !== ++$sequence) return false;
        }
        return feof($stream) && $section === 4 && $sequence === 1;
    }

    private static function unsafeCadText(string $text): bool
    {
        return preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|<\?|<\s*(?:!doctype|html|script|svg|iframe|object|embed)\b|javascript\s*:|#!\s*\/|@echo\s+off/i', $text) !== 0;
    }

    public function upload(UploadedFile $file, array $attributes, object $user): SalesOrderAttachment
    {
        return $this->store($file, $file->getMimeType(), $file->getSize(), $attributes, $user, function (array $record) use ($user) {
            // 文件传输期间订单、代开授权和规则都可能变化。先锁配置，随后按订单 → 行 → 附件锁序重新确认。
            $policy = self::policy();
            $ext = strtolower(pathinfo($record['original_name'], PATHINFO_EXTENSION));
            abort_unless(in_array($ext, self::allowedExtensions($record['attachment_type'], $policy), true)
                && $record['file_size'] > 0 && $record['file_size'] <= $policy['max_size_mb'] * 1024 * 1024,
                422, '附件格式或大小不符合当前销售附件规则。');
            $order = $this->lockOrder($record, $user);
            if ($order) {
                abort_unless(in_array($order->order_status, ['draft', 'confirmed'], true), 422, '订单已关闭或取消，不能再上传附件');
                abort_if($order->order_status !== 'draft' && !empty($record['replaced_attachment_id']), 422, '已确认订单只能补传附件，不能替换原附件');
                $record['sales_order_id'] = $order->id;
                $record['draft_token'] = null;
            }

            $record['version_no'] = 1;
            if (!empty($record['replaced_attachment_id'])) {
                $previous = SalesOrderAttachment::query()->where('status', 'active')->whereNull('deleted_at')
                    ->lockForUpdate()->findOrFail($record['replaced_attachment_id']);
                abort_if((int) $previous->sales_order_id !== (int) $order?->id
                    || (int) $previous->sales_order_line_id !== (int) ($record['sales_order_line_id'] ?? 0)
                    || $previous->attachment_scope !== $record['attachment_scope']
                    || (!$order && ($previous->draft_token !== ($record['draft_token'] ?? null)
                        || $previous->line_uuid !== ($record['line_uuid'] ?? null))), 422, '被替换的附件不属于当前订单或订单行');
                if (!$order) $this->assertDraftOwner($previous, $user);
                $record['version_no'] = (int) $previous->version_no + 1;
                $previous->update(['status' => 'replaced']);
            }
            $attachment = SalesOrderAttachment::create($record);
            if ($order) $this->logChange($order, $attachment, $user, 'attachment_added',
                $order->order_status === 'confirmed' ? '已确认订单补传附件' : (isset($previous) ? '草稿订单替换附件' : '草稿订单上传附件'));
            return $attachment;
        });
    }

    public function storeFromLocalFile(string $localPath, string $originalName, string $mimeType, int $fileSize, array $attributes, ?object $user = null): SalesOrderAttachment
    {
        // 商机导入的批量事务已锁定并核对来源、订单与当前规则。
        return $this->store(new UploadedFile($localPath, $originalName, $mimeType), $mimeType, $fileSize, $attributes,
            $user, static fn (array $record) => SalesOrderAttachment::create($record));
    }

    private function store(UploadedFile $file, ?string $mimeType, int $fileSize, array $attributes, ?object $user, callable $register): SalesOrderAttachment
    {
        $disk = app(ThirdPartyServiceConfigService::class)->resolveUploadDisk(config('erp.sales_order_attachment_disk', 'oss'), 'local');
        if ($disk === 'public') $disk = 'local';
        $directory = trim((string) config('erp.sales_order_attachment_prefix', 'erp/sales-order'), '/').'/'.date('Ymd');
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $storedName = Str::uuid().'.'.$extension;
        $path = UploadStorage::putFileAs($disk, $directory, $file, $storedName, ['visibility' => 'private']);

        try {
            $record = [
                ...$attributes,
                'original_name' => $file->getClientOriginalName(),
                'stored_name' => $storedName,
                'storage_disk' => $disk,
                'storage_path' => $path,
                'url' => null,
                'mime_type' => $mimeType,
                'file_size' => $fileSize,
                'file_hash' => hash_file('sha256', $file->getRealPath()),
                'uploaded_by_legacy_id' => $user->legacy_id ?? null,
                'uploaded_by' => $user ? ($user->nickname ?: $user->username) : null,
                'uploaded_at' => now(),
                'status' => 'active',
            ];
            return DB::transaction(fn () => $register($record));
        } catch (\Throwable $error) {
            // 事务回滚不能撤销磁盘写入。任何复核、登记、日志或提交失败仅清理本次分配的文件。
            UploadStorage::discard($disk, $path);
            throw $error;
        }
    }

    private function lockOrder(array $attributes, object $user): ?SalesOrder
    {
        $lineId = $attributes['sales_order_line_id'] ?? null;
        $orderId = $attributes['sales_order_id'] ?? null;
        // 仅提供行号时先定位订单，不凭这次普通读授权。订单加锁后再当前读确认行归属。
        if (!$orderId && $lineId) $orderId = SalesOrderLine::query()->findOrFail($lineId)->sales_order_id;
        if (!$orderId) return null;
        $order = SalesOrder::query()->lockForUpdate()->findOrFail($orderId);
        $visible = SalesOrder::query()->whereKey($order->id);
        app(SalesOrderVisibilityService::class)->apply($visible, $user);
        abort_unless($visible->sharedLock()->first(['id']), 403, '无权访问该销售订单');
        $order->assertCurrentBusiness();
        app(CrmOpportunityOrderService::class)->assertDraftWrite($order, $user);
        if ($lineId) {
            abort_unless($order->lines()->whereKey($lineId)->lockForUpdate()->first(['id']), 422, '订单行不属于当前订单');
        }
        return $order;
    }

    private function assertDraftOwner(SalesOrderAttachment $attachment, object $user): void
    {
        abort_unless((int) $attachment->uploaded_by_legacy_id === (int) $user->legacy_id
            || app(AuthContextService::class)->isSuperAdmin($user), 403, '无权操作该临时附件');
    }

    public function deleteDraft(int $id, object $user): void
    {
        DB::transaction(function () use ($id, $user) {
            $target = SalesOrderAttachment::query()->where('status', 'active')->findOrFail($id);
            $order = $this->lockOrder($target->getAttributes(), $user);
            abort_if($order && $order->order_status !== 'draft', 422, '只有草稿订单允许删除附件');
            // 草稿附件可能刚被正式归单，锁定后核对归属，防止沿用未归单时的上传人权限。
            $current = SalesOrderAttachment::query()->where('status', 'active')->whereNull('deleted_at')
                ->where('sales_order_id', $target->sales_order_id)->where('sales_order_line_id', $target->sales_order_line_id)
                ->lockForUpdate()->findOrFail($id);
            if (!$order) $this->assertDraftOwner($current, $user);
            $this->softDelete($current, $user->nickname ?: $user->username);
            if ($order) $this->logChange($order, $current, $user, 'attachment_deleted', '草稿订单移除附件');
        });
    }

    private function logChange(SalesOrder $order, SalesOrderAttachment $attachment, object $user, string $action, string $label): void
    {
        SalesOrderLog::create([
            'sales_order_id' => $order->id, 'sales_order_line_id' => $attachment->sales_order_line_id,
            'action' => $action, 'operator' => $user->nickname ?: $user->username,
            'before_status' => $order->order_status, 'after_status' => $order->order_status,
            'content' => $label.'：'.$attachment->original_name,
            'payload' => $attachment->only(['attachment_type', 'replaced_attachment_id']) + ['attachment_id' => $attachment->id],
        ]);
    }

    public static function canPreview(SalesOrderAttachment $attachment): bool
    {
        return in_array(strtolower((string) $attachment->mime_type), [
            'application/pdf', 'image/jpeg', 'image/png', 'image/webp',
        ], true);
    }

    public static function response(SalesOrderAttachment $attachment, bool $inline, bool $requirePreview = false): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $disk = Storage::disk($attachment->storage_disk);
        abort_unless($disk->exists($attachment->storage_path), 404, '附件文件不存在。');
        $previewable = self::canPreview($attachment);
        abort_if($requirePreview && !$previewable, 422, '该文件类型不支持在线预览');
        return $disk->response($attachment->storage_path, $attachment->original_name, [
            'Content-Type' => $previewable ? $attachment->mime_type : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], $inline && $previewable ? 'inline' : 'attachment');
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
