<?php

declare(strict_types=1);

namespace App\Services\Erp;

use App\Models\Erp\CrmAttachment;
use App\Models\Erp\CrmLead;
use App\Models\Erp\CrmOpportunity;
use App\Models\Erp\CrmOpportunityOrder;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderAttachment;
use App\Services\Erp\Crm\CrmLeadApplicationService;
use App\Services\Erp\Crm\CrmOpportunityApplicationService;
use App\Services\Erp\Crm\CrmOpportunityOrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use League\Flysystem\UnableToReadFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class SalesOrderOpportunityAttachmentService
{
    private const CONTEXT_RULES = [
        'opportunity_id' => 'required|integer|min:1',
        'sales_order_id' => 'nullable|integer|min:1',
    ];
    private const CATEGORIES = [
        'requirement' => '商机需求资料', 'quotation' => '商机报价', 'contract' => '商机合同',
        'solution' => '商机方案', 'lead' => '线索资料',
    ];
    private const TYPES = ['contract', 'customer_agreement', 'public_attachment'];
    private const PREVIEWABLE = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly AuthContextService $auth,
        private readonly SalesOrderVisibilityService $visibility,
        private readonly CrmOpportunityOrderService $orders,
        private readonly CrmOpportunityApplicationService $opportunities,
        private readonly CrmLeadApplicationService $leads,
        private readonly SalesOrderAttachmentService $attachments,
    ) {}

    public function candidates(array $params, object $actor): array
    {
        $data = Validator::make($params, self::CONTEXT_RULES + [
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100',
            'keyword' => 'nullable|string|max:255', 'category' => ['nullable', Rule::in(array_keys(self::CATEGORIES))],
        ])->validate();
        [, $query] = $this->source($data, $actor);
        $category = $data['category'] ?? null;
        if ($category === 'lead') $query->where('a.subject_type', 'lead');
        elseif ($category) $query->where('f.category', $category);
        $keyword = trim($data['keyword'] ?? '');
        if ($keyword !== '') $query->where('a.name', 'like', '%'.$keyword.'%');

        $page = $query->orderByDesc('a.id')->paginate($data['per_page'] ?? 10, ['*'], 'page', $data['page'] ?? 1);
        $policy = SalesOrderAttachmentService::policy();
        return [
            'data' => $page->getCollection()->map(fn ($file) => $this->candidate($file, $policy))->all(),
            'meta' => [
                'total' => $page->total(), 'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(), 'last_page' => $page->lastPage(),
            ],
        ];
    }

    public function streamCandidate(int $crmAttachmentId, array $params, object $actor, bool $inline): StreamedResponse
    {
        $data = Validator::make($params, self::CONTEXT_RULES)->validate();
        [, $query] = $this->source($data, $actor, download: true);
        $file = $query->where('a.id', $crmAttachmentId)->firstOrFail();
        $mime = strtolower($file->mime_type ?: 'application/octet-stream');
        abort_if($inline && !in_array($mime, self::PREVIEWABLE, true), 422, '该文件类型不支持在线预览，请下载后查看。');
        $disk = Storage::disk($file->storage_disk);
        abort_unless($disk->fileExists($file->storage_path), 404, '附件文件不存在。');
        return $disk->response($file->storage_path, $file->name, [
            'Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ], $inline ? 'inline' : 'attachment');
    }

    /**
     * 列表、文件和导入共用同一授权范围，不能只凭客户端给出的商机或附件编号读取原件。
     * @return array{?SalesOrder, Builder<CrmAttachment>}
     */
    private function source(array $data, object $actor, bool $download = false, bool $lock = false): array
    {
        $codes = $this->auth->permissionCodes($actor);
        abort_unless(in_array('sales_order.upload_attachment', $codes, true)
            || ($download && in_array('sales_order.view_attachment', $codes, true)), 403, '无权访问订单来源资料。');
        $opportunityId = (int) $data['opportunity_id'];
        $order = null;
        if (isset($data['sales_order_id'])) {
            $orders = SalesOrder::query();
            $this->visibility->apply($orders, $actor);
            $order = $orders->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($data['sales_order_id']);
            $order->assertCurrentBusiness();
            abort_unless(in_array($order->order_status, ['draft', 'confirmed'], true), 422, '订单已关闭或取消，不能选取资料。');
            if ($order->order_status === 'draft') $this->orders->assertDraftWrite($order, $actor);
            $link = CrmOpportunityOrder::query()->where('order_id', $order->id)
                ->when($lock, fn ($q) => $q->lockForUpdate())->first();
            abort_unless($link && (int) $link->opportunity_id === $opportunityId, 403, '该商机不是当前订单的来源商机。');
            $opportunity = CrmOpportunity::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($opportunityId);
        } else {
            $this->opportunities->permission($actor, 'crm.opportunity.view');
            $opportunity = $this->opportunities->visible($opportunityId, $actor, $lock);
            abort_unless($this->opportunities->abilities($opportunity, $actor, $lock)['order'] ?? false, 403, '当前商机不能新建订单。');
        }

        $leadId = $opportunity->source_lead_id;
        if ($leadId && in_array('crm.lead.view', $codes, true)) {
            $leads = CrmLead::query()->whereKey($leadId);
            $this->leads->applyVisible($leads, $actor);
            $leadId = $leads->when($lock, fn ($q) => $q->lockForUpdate())->value('id');
        } else {
            $leadId = null;
        }

        // 双向核对文件关联。商机历史版本仍可选，线索只开放该来源线索的沟通资料。
        $query = CrmAttachment::query()->from('erp_crm_attachments as a')
            ->leftJoin('erp_crm_opportunity_files as f', fn ($join) => $join
                ->on('f.attachment_id', '=', 'a.id')->on('f.id', '=', 'a.subject_id')
                ->where('a.subject_type', 'opportunity_file')->where('f.opportunity_id', $opportunityId))
            ->where('a.is_active', true)->where('a.storage_path', '!=', '')
            ->where(function ($q) use ($leadId) {
                $q->whereIn('f.category', array_keys(CrmOpportunityApplicationService::FILE_CATEGORIES));
                if ($leadId) $q->orWhere(fn ($lead) => $lead->where('a.subject_type', 'lead')
                    ->where('a.subject_id', $leadId)->where('a.category', 'communication'));
            })
            ->select('a.*', 'f.id as opportunity_file_id', 'f.category as file_category', 'f.version_no', 'f.status as file_status');
        return [$order, $query];
    }

    private function candidate(CrmAttachment $file, array $policy): array
    {
        $category = $file->file_category ?? 'lead';
        $extension = strtolower(pathinfo($file->name, PATHINFO_EXTENSION));
        $allowed = (int) $file->size > $policy['max_size_mb'] * 1024 * 1024 ? []
            : array_values(array_filter(self::TYPES,
                fn ($type) => in_array($extension, SalesOrderAttachmentService::allowedExtensions($type, $policy), true)));
        $default = match (true) {
            $category === 'contract' && in_array('contract', $allowed, true) => 'contract',
            in_array('customer_agreement', $allowed, true) => 'customer_agreement',
            in_array('public_attachment', $allowed, true) => 'public_attachment',
            default => null,
        };
        return [
            'crm_attachment_id' => $file->id, 'opportunity_file_id' => $file->opportunity_file_id, 'name' => $file->name,
            'category' => $category, 'category_label' => self::CATEGORIES[$category],
            'version_label' => $file->version_no ? 'V'.$file->version_no : '—',
            'status_label' => in_array($category, ['requirement', 'lead'], true) ? '有效资料'
                : (CrmOpportunityApplicationService::FILE_STATUSES[$file->file_status] ?? $file->file_status),
            'mime_type' => $file->mime_type, 'file_size' => (int) $file->size,
            'uploaded_by_name' => $file->uploaded_by_name, 'created_at' => $file->created_at?->toDateTimeString(),
            'can_preview' => in_array(strtolower((string) $file->mime_type), self::PREVIEWABLE, true),
            'allowed_order_types' => $allowed, 'default_order_type' => $default,
        ];
    }

    public function import(array $payload, object $actor, callable $assertAllowedFile, callable $logConfirmedOrder): array
    {
        $data = Validator::make($payload, self::CONTEXT_RULES + [
            'attachment_type' => ['required', Rule::in(self::TYPES)],
            'crm_attachment_ids' => 'required|array|min:1|max:20',
            'crm_attachment_ids.*' => 'required|integer|min:1|distinct',
            'draft_token' => 'required_without:sales_order_id|nullable|string|max:120',
        ])->validate();
        $ids = array_values(array_map('intval', $data['crm_attachment_ids']));
        [, $query] = $this->source($data, $actor);
        $files = $query->whereIn('a.id', $ids)->get()->keyBy('id');
        abort_unless($files->count() === count($ids), 422, '所选资料已不可用或不属于该商机，请刷新后重新选择。');

        $policy = SalesOrderAttachmentService::policy();
        $temps = $prepared = $stored = [];
        try {
            // OSS 读取和整批内容预检在事务外完成。只按实际字节数判断，不信任 CRM 记录的 MIME。
            foreach ($ids as $id) {
                $file = $files[$id];
                $temps[$id] = tmpfile();
                abort_unless($temps[$id], 500, '无法创建附件临时文件。');
                $size = $this->copySource($file, $temps[$id], $policy['max_size_mb']);
                $path = stream_get_meta_data($temps[$id])['uri'];
                $mime = $assertAllowedFile($path, $file->name, $data['attachment_type']);
                $prepared[$id] = [$path, $mime, $size];
            }

            return DB::transaction(function () use ($data, $actor, $files, $ids, $prepared, $policy, $logConfirmedOrder, &$stored) {
                // 读取 OSS 期间销售规则可能已收紧，锁读最新配置后才能将整批文件写入销售附件。
                abort_unless(SalesOrderAttachmentService::policy() === $policy, 409, '附件规则已变化，请刷新后重新选择。');
                // 预检期间可能撤销代开、关闭订单或移除资料，写入前按业务锁顺序重查。
                [$order, $query] = $this->source($data, $actor, lock: true);
                $current = $query->whereIn('a.id', $ids)->orderBy('a.id')->lockForUpdate()->get()->keyBy('id');
                $identity = ['storage_disk', 'storage_path', 'name', 'size', 'opportunity_file_id', 'file_category', 'version_no'];
                foreach ($ids as $id) {
                    $file = $current->get($id);
                    abort_unless($file && $file->only($identity) === $files[$id]->only($identity), 409, '商机资料已变化，请刷新后重新选择。');
                }

                $target = ['sales_order_id' => $order?->id, 'draft_token' => $order ? null : $data['draft_token'],
                    'attachment_scope' => 'order', 'attachment_type' => $data['attachment_type']];
                $existing = SalesOrderAttachment::query()->where('attachment_scope', 'order')->where('status', 'active')
                    ->where('sales_order_id', $order?->id)->when(!$order, fn ($q) => $q->where('draft_token', $target['draft_token']))
                    ->whereIn('metadata->crm_attachment_id', $ids)->lockForUpdate()->first(['id']);
                abort_if($existing, 409, '所选资料已加入合同附件，请刷新后查看。');

                foreach ($ids as $id) {
                    $file = $current[$id];
                    [$path, $mime, $size] = $prepared[$id];
                    $metadata = [
                        'source' => 'crm_opportunity', 'opportunity_id' => (int) $data['opportunity_id'],
                        'opportunity_file_id' => $file->opportunity_file_id, 'crm_attachment_id' => $id,
                        'crm_category' => $file->file_category ?? 'lead', 'crm_version_no' => $file->version_no,
                    ];
                    $attachment = $this->attachments->storeFromLocalFile($path, $file->name, $mime, $size,
                        $target + ['metadata' => $metadata], $actor);
                    $stored[] = $attachment;
                    if ($order && $order->order_status !== 'draft') $logConfirmedOrder($order, $attachment);
                }
                return $stored;
            });
        } catch (\Throwable $error) {
            // 数据库回滚不会删除已复制的对象。只清理本批新增的独立副本，原 CRM 资料不动。
            foreach ($stored as $attachment) UploadStorage::discard($attachment->storage_disk, $attachment->storage_path);
            throw $error;
        } finally {
            foreach ($temps as $temp) if (is_resource($temp)) fclose($temp);
        }
    }

    private function copySource(CrmAttachment $file, $temp, int $maxMB): int
    {
        // OSS 适配器可能先缓存整个对象，已知超限的文件不发起读取，复制时仍按实际字节限流。
        $maxBytes = $maxMB * 1024 * 1024;
        abort_if((int) $file->size > $maxBytes, 422, "单个附件不能超过 {$maxMB} MB。");
        try {
            $stream = Storage::disk($file->storage_disk)->readStream($file->storage_path);
        } catch (UnableToReadFile) {
            abort(502, '无法读取资料「'.$file->name.'」，请检查原件或稍后重试。');
        }
        abort_unless(is_resource($stream), 422, '无法读取资料「'.$file->name.'」，请检查原件。');
        try {
            $size = stream_copy_to_stream($stream, $temp, $maxBytes + 1);
            abort_if($size === false || !fflush($temp), 500, '附件读取失败，请重试。');
            abort_if(!$size, 422, '不能导入空文件「'.$file->name.'」。');
            abort_if($size > $maxBytes, 422, "单个附件不能超过 {$maxMB} MB。");
            abort_if($file->size && $size !== (int) $file->size, 422, '资料「'.$file->name.'」读取不完整，请检查原件。');
            return $size;
        } finally {
            fclose($stream);
        }
    }
}
