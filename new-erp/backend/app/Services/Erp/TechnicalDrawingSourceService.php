<?php

namespace App\Services\Erp;

use App\Models\Erp\{Bom, CrmAttachment, CrmDrawingRequest, CrmOpportunity, CrmOpportunityFile, MfgDrawing, MfgWorkOrder, MfgWorkOrderTech, SalesOrder, SalesOrderLine, TechnicalDrawingRevision, TechnicalDrawingUsage};
use App\Services\Erp\Crm\CrmOpportunityApplicationService;
use App\Services\Erp\Crm\CrmDrawingRequestService;
use App\Services\Erp\Manufacturing\WorkOrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** 统一图纸只保存明确选中的文件引用，原 CRM 文件仍留在私有磁盘。 */
final class TechnicalDrawingSourceService
{
    private const PRODUCTION_READ = ['production.tech.manage', 'production.work_order.view', 'production.task.view', 'production.task.execute', 'production.board', 'sales_order.shipment.packing.execute', 'sales_order.shipment.packing.quality'];

    public function resolve(array $source, object $actor, bool $write = false, bool $lock = false): array
    {
        $type = $source['type'] ?? '';
        $id = (int) ($source['id'] ?? 0);
        $fileId = (int) ($source['file_id'] ?? 0);
        $position = trim((string) ($source['position_uid'] ?? ''));
        abort_unless(in_array($type, ['opportunity', 'bom', 'work_order', 'drawing_request'], true) && $id > 0, 422, '请选择有效的图纸使用位置。');
        if ($type === 'drawing_request') {
            abort_if($fileId || $position !== '', 422, '绘图需求直接使用技术交图，不关联其他业务附件或BOM位置。');
            return app(CrmDrawingRequestService::class)->technicalSource($id, $actor, $write, $lock, $source);
        }
        if ($write && $type !== 'bom') abort_unless(isset($source['version']) && ctype_digit((string) $source['version']) && (int) $source['version'] > 0, 422, '请刷新后提交当前业务版本。');
        $file = null;
        if ($type === 'opportunity') {
            abort_if($write, 422, '方案图请由承接技术人员从绘图需求交付。');
            $service = app(CrmOpportunityApplicationService::class);
            $service->permission($actor, $write ? 'crm.opportunity.file' : 'crm.opportunity.view');
            $record = $service->visible($id, $actor, $lock);
            if ($write) {
                abort_unless($service->abilities($record, $actor, $lock)['file'], 403, '无权维护该商机技术图纸。');
                $service->version($record, $source);
            }
            abort_if($position !== '', 422, '商机图纸不关联 BOM 明细位置。');
            if ($fileId) {
                $origin = CrmOpportunityFile::query()->where('opportunity_id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($fileId);
                abort_unless($origin->category === 'solution', 422, '仅方案文件可明确登记为技术图纸。');
                if ($write) abort_if($origin->status === 'history', 422, '历史方案不能登记或替换技术图纸。');
                $attachment = $origin->attachment;
                abort_unless($attachment && $attachment->subject_type === 'opportunity_file' && (int) $attachment->subject_id === (int) $origin->id, 422, '方案附件归属无效。');
                $file = $this->file($attachment->storage_disk, $attachment->storage_path, $attachment->name, $attachment->mime_type, (int) $attachment->size);
            }
            $no = $record->opportunity_no;
            $name = $record->name;
            $version = (int) $record->version;
        } elseif ($type === 'bom') {
            $this->permission($actor, $write ? ['bom.manage.edit'] : ['bom.manage.view']);
            $record = Bom::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
            if ($write) {
                abort_unless(in_array($record->status, ['draft', 'inactive'], true), 422, '仅草稿或停用 BOM 可维护图纸引用。');
                abort_if($record->submitted_at && ($record->status === 'draft' || $record->audit_status === 'pending'), 422, 'BOM 已提交审核，请先驳回或复制版本。');
                abort_unless(isset($source['version']) && (string) $source['version'] === (string) $record->version, 409, 'BOM 版本已变化，请刷新后重试。');
            }
            abort_if($fileId, 422, 'BOM 图纸请直接选择统一图纸版本。');
            if ($position !== '') abort_unless($record->items()->where('position_uid', $position)->exists(), 422, '图纸关联的 BOM 位置已不存在，请刷新后重选。');
            $no = $record->bom_no;
            $name = $record->bom_name;
            $version = $record->version;
        } else {
            $this->permission($actor, $write ? ['production.tech.manage'] : self::PRODUCTION_READ);
            $record = MfgWorkOrder::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
            if ($write) {
                abort_if(in_array($record->status, ['completed', 'closed', 'cancelled'], true), 422, '工单已结束，不能维护技术图纸。');
                abort_unless(isset($source['version']) && (int) $source['version'] === (int) $record->business_version, 409, '工单已变化，请刷新后重试。');
            }
            if ($position !== '') abort_unless(collect((array) data_get($record->bom_snapshot, 'items', []))->contains(fn ($line) => (string) ($line['position_uid'] ?? '') === $position), 422, '图纸关联的工单 BOM 位置不存在。');
            if ($fileId) {
                $origin = MfgDrawing::query()->where('work_order_id', $id)->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($fileId);
                if ($write) abort_unless($origin->status === 'active', 422, '图纸已删除或已被替换。');
                $file = $this->file($origin->storage_disk, $origin->storage_path, $origin->original_name, $origin->mime_type, (int) $origin->file_size, $origin->file_hash);
            }
            $no = $record->work_order_no;
            $name = $record->item_name;
            $version = (int) $record->business_version;
        }
        return ['type' => $type, 'id' => $id, 'file_id' => $fileId ?: null, 'position_uid' => $position, 'no' => $no, 'name' => $name, 'version' => $version, 'file' => $file];
    }

    public function applyVisible(Builder $query, object $actor): void
    {
        $query->where(function (Builder $visible) use ($actor) {
            $visible->whereRaw('1 = 0');
            if ($this->can($actor, ['crm.opportunity.view'])) {
                $opportunities = CrmOpportunity::query()->select('id');
                app(CrmOpportunityApplicationService::class)->applyVisible($opportunities, $actor);
                $visible->orWhere(fn ($q) => $q->where('source_type', 'opportunity')->whereIn('source_id', $opportunities));
            }
            if ($this->can($actor, ['bom.manage.view'])) $visible->orWhere(fn ($q) => $q->where('source_type', 'bom')->whereIn('source_id', Bom::query()->select('id')));
            if ($this->can($actor, self::PRODUCTION_READ)) $visible->orWhere(fn ($q) => $q->where('source_type', 'work_order')->whereIn('source_id', MfgWorkOrder::query()->select('id')));
            $requests = CrmDrawingRequest::query()->select('id');
            app(CrmDrawingRequestService::class)->applyVisible($requests, $actor);
            $visible->orWhere(fn ($q) => $q->where('source_type', 'drawing_request')->whereIn('source_id', $requests));
        });
    }

    public function canRead(TechnicalDrawingUsage $usage, object $actor): bool
    {
        try {
            $this->resolve(['type' => $usage->source_type, 'id' => $usage->source_id], $actor);
            return true;
        } catch (HttpExceptionInterface|ModelNotFoundException $error) {
            return false;
        }
    }

    public function contexts(iterable $sources, object $actor): array
    {
        $contexts = $ids = [];
        foreach ($sources as $source) {
            $type = data_get($source, 'source_type');
            $id = (int) data_get($source, 'source_id');
            $ids[$type][] = $id;
            $contexts[$type.':'.$id] = ['source_type' => $type, 'source_id' => $id,
                'source_no' => data_get($source, 'source_no'), 'source_name' => data_get($source, 'source_name'),
                'request_id' => null, 'request_no' => null, 'request_name' => null, 'opportunity_id' => null, 'opportunity_no' => null, 'opportunity_name' => null,
                'lead_no' => null, 'lead_name' => null, 'customer_name' => null, 'sales_user_legacy_id' => null, 'sales_user_name' => null];
        }

        foreach ($this->commercialQueries($actor, $ids) as [$type, $query]) {
            $rows = $this->withSalesUser($query)->whereIn('src.source_id', array_unique($ids[$type]))
                ->select('src.*')->selectRaw("COALESCE(NULLIF(TRIM(src.owner_name), ''), NULLIF(TRIM(sales.nickname), ''), NULLIF(TRIM(sales.username), '')) AS sales_user_name")
                ->get();
            foreach ($rows as $row) {
                $key = $type.':'.$row->source_id;
                unset($row->owner_name);
                $contexts[$key] = array_replace($contexts[$key], (array) $row);
            }
        }
        return $contexts;
    }

    public function applyCommercialKeyword(Builder $sources, object $actor, string $keyword): void
    {
        $like = '%'.$keyword.'%';
        $sources->where(function (Builder $matching) use ($actor, $like) {
            $matching->whereRaw('1 = 0');
            foreach ($this->commercialQueries($actor) as [$type, $query]) {
                $ids = $this->withSalesUser($query)->select('src.source_id')->where(function ($fields) use ($like) {
                    $fields->where('src.customer_name', 'like', $like)->orWhere('src.opportunity_no', 'like', $like)
                        ->orWhere('src.owner_name', 'like', $like)->orWhere('sales.nickname', 'like', $like)->orWhere('sales.username', 'like', $like);
                });
                $matching->orWhere(fn ($q) => $q->where('source_type', $type)->whereIn('source_id', $ids));
            }
        });
    }

    private function withSalesUser(QueryBuilder $query): QueryBuilder
    {
        return DB::query()->fromSub($query, 'src')->leftJoin('erp_legacy_admin_users as sales', 'sales.legacy_id', '=', 'src.sales_user_legacy_id');
    }

    /** 搜索和回显共用有权读取的来源。分页后仅生成该页涉及的查询，统计权限不扩大商业资料范围。 */
    private function commercialQueries(object $actor, ?array $ids = null): iterable
    {
        if ($ids !== null && !isset($ids['drawing_request']) && !isset($ids['opportunity']) && !isset($ids['work_order'])) return;
        $opportunities = null;
        if ($this->can($actor, ['crm.opportunity.view'])) {
            $opportunities = CrmOpportunity::query()->select(['id', 'opportunity_no', 'name', 'customer_id', 'customer_name', 'owner_legacy_id', 'owner_name']);
            app(CrmOpportunityApplicationService::class)->applyVisible($opportunities, $actor);
        }

        if ($ids === null || isset($ids['drawing_request'])) {
            yield ['drawing_request', $this->drawingRequestQuery($actor, $ids === null ? null : $opportunities)];
        }

        $workOrders = ($ids === null || isset($ids['work_order'])) && $this->can($actor, self::PRODUCTION_READ);
        if ($opportunities && ($workOrders || $ids === null || isset($ids['opportunity']))) {
            $query = DB::query()->fromSub($opportunities, 'o')
                ->leftJoin('erp_sales_customers as c', 'c.id', '=', 'o.customer_id')
                ->select(['o.id as opportunity_id', 'o.opportunity_no', 'o.name as opportunity_name', 'o.owner_legacy_id as sales_user_legacy_id', 'o.owner_name'])
                ->selectRaw("COALESCE(NULLIF(c.customer_name, ''), NULLIF(o.customer_name, '')) AS customer_name");
            if ($ids === null || isset($ids['opportunity'])) {
                yield ['opportunity', (clone $query)->addSelect('o.id as source_id')];
            }
            if ($workOrders) {
                yield ['work_order', $query->join('erp_crm_opportunity_orders as link', 'link.opportunity_id', '=', 'o.id')
                    ->join('erp_mfg_work_orders as w', 'w.sales_order_id', '=', 'link.order_id')->addSelect('w.id as source_id')];
            }
        }

        if ($workOrders && $this->can($actor, ['sales_order.view'])) {
            // 已挂商机但商机不可见时，不得当作直销订单绕过商机范围。
            $orders = SalesOrder::query()->whereDoesntHave('crmOpportunityOrder')
                ->select(['id', 'customer_name_snapshot', 'customer_name', 'sales_user_legacy_id']);
            app(SalesOrderVisibilityService::class)->apply($orders, $actor, true);
            yield ['work_order', DB::query()->fromSub($orders, 'so')->join('erp_mfg_work_orders as w', 'w.sales_order_id', '=', 'so.id')
                ->select(['w.id as source_id', 'so.sales_user_legacy_id'])
                ->selectRaw("COALESCE(NULLIF(so.customer_name_snapshot, ''), NULLIF(so.customer_name, '')) AS customer_name, NULL AS owner_name, NULL AS opportunity_no")];
        }
    }

    private function drawingRequestQuery(object $actor, ?Builder $opportunities): QueryBuilder
    {
        $requests = CrmDrawingRequest::query()->select(['id', 'request_no', 'title', 'customer_id', 'lead_id', 'opportunity_id']);
        app(CrmDrawingRequestService::class)->applyVisible($requests, $actor);
        // 承接技术可读需求关联的基础信息。仅无直接商机时按同客户的线索追溯转化商机，不能按客户串到其他需求。
        $query = DB::query()->fromSub($requests, 'r')
            ->leftJoin('erp_sales_customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('erp_crm_leads as l', fn ($join) => $join->on('l.id', '=', 'r.lead_id')->on('l.customer_id', '=', 'r.customer_id'))
            ->leftJoin('erp_crm_opportunities as converted', fn ($join) => $join->on('converted.source_lead_id', '=', 'r.lead_id')
                ->on('converted.customer_id', '=', 'r.customer_id')->whereNull('r.opportunity_id'))
            ->leftJoin('erp_crm_opportunities as o', fn ($join) => $join->on('o.id', '=', DB::raw('COALESCE(r.opportunity_id, converted.id)'))
                ->on('o.customer_id', '=', 'r.customer_id'))
            ->select(['r.id as source_id', 'r.id as request_id', 'r.request_no', 'r.title as request_name', 'o.opportunity_no', 'o.name as opportunity_name'])
            ->selectRaw('CASE WHEN o.id IS NULL THEN l.lead_no END AS lead_no')
            ->selectRaw("COALESCE(NULLIF(c.customer_name, ''), NULLIF(o.customer_name, ''), NULLIF(l.customer_name, '')) AS customer_name")
            ->selectRaw("CASE WHEN o.id IS NOT NULL THEN o.owner_legacy_id
                WHEN l.owner_legacy_id IS NOT NULL OR NULLIF(TRIM(l.owner_name), '') IS NOT NULL THEN l.owner_legacy_id
                ELSE c.owner_legacy_id END AS sales_user_legacy_id")
            ->selectRaw("CASE WHEN o.id IS NOT NULL THEN o.owner_name
                WHEN l.owner_legacy_id IS NOT NULL OR NULLIF(TRIM(l.owner_name), '') IS NOT NULL THEN l.owner_name
                ELSE c.owner_name END AS owner_name");
        // 只有可查看该商机时才返回用于跳转的 ID，搜索不需要这个字段。
        if ($opportunities) {
            $query->selectSub((clone $opportunities)->select('id')->whereColumn('erp_crm_opportunities.id', 'o.id'), 'opportunity_id');
        }
        return $query;
    }

    public function bind(TechnicalDrawingUsage $usage, TechnicalDrawingRevision $revision, array $resolved, object $actor, array $registration = []): void
    {
        if ($resolved['type'] === 'drawing_request') {
            app(CrmDrawingRequestService::class)->bindDelivery($usage, $revision, $actor, $registration);
            return;
        }
        if ($resolved['file']) {
            abort_unless($resolved['file']['storage_disk'] === $revision->storage_disk && $resolved['file']['storage_path'] === $revision->storage_path, 422, '所选来源附件与图纸版本不一致，请选择正确的版本。');
        }
        $actorId = (int) ($actor->legacy_id ?? $actor->id);
        $actorName = ($actor->nickname ?? null) ?: ($actor->username ?? '');
        $primary = app(TechnicalDrawingApplicationService::class)->revisionFile($revision);
        // 商机待客户确认的方案沿用原状态；BOM、工单的明确选版则立即替换本位置旧引用。
        if ($resolved['type'] !== 'opportunity') $this->activate($usage);
        if ($resolved['type'] === 'work_order') {
            $wo = MfgWorkOrder::query()->findOrFail($resolved['id']);
            $drawing = $resolved['file_id'] ? MfgDrawing::query()->findOrFail($resolved['file_id']) : MfgDrawing::create([
                'work_order_id' => $wo->id, 'drawing_name' => $revision->drawing->drawing_name, 'version_no' => $revision->version_no,
                'original_name' => $revision->original_name, 'storage_disk' => $revision->storage_disk, 'storage_path' => $revision->storage_path,
                'mime_type' => $revision->mime_type, 'file_size' => $revision->file_size, 'file_hash' => $primary['file_hash'], 'status' => 'active',
                'uploaded_by_legacy_id' => $actorId, 'uploaded_by' => $actorName, 'uploaded_at' => now(),
            ]);
            $usage->update(['source_file_id' => $drawing->id]);
            if (! $resolved['file_id']) $drawing->update(['url' => $this->fileUrl($revision->id, $usage->id)]);
            $tech = MfgWorkOrderTech::query()->where('work_order_id', $wo->id)->first();
            if ($tech?->status === 'released') $tech->update(['drawings_updated_at' => now()]);
            $wo->increment('business_version');
            app(WorkOrderService::class)->log($wo, 'technical_drawing', null, null, '关联技术图纸 '.$revision->drawing->drawing_no.' V'.$revision->version_no, $actor, ['revision_id' => $revision->id]);
        } elseif ($resolved['type'] === 'opportunity') {
            $opportunity = CrmOpportunity::query()->findOrFail($resolved['id']);
            if (! $resolved['file_id']) {
                $attachment = CrmAttachment::create(['name' => $revision->original_name, 'mime_type' => $revision->mime_type, 'size' => $revision->file_size,
                    'storage_disk' => $revision->storage_disk, 'storage_path' => $revision->storage_path, 'category' => 'solution',
                    'uploaded_by_legacy_id' => $actorId, 'uploaded_by_name' => $actorName]);
                $file = CrmOpportunityFile::create(['opportunity_id' => $opportunity->id, 'attachment_id' => $attachment->id, 'category' => 'solution',
                    'version_no' => (int) $opportunity->files()->where('category', 'solution')->max('version_no') + 1, 'status' => 'pending',
                    'note' => '沿用技术图纸 '.$revision->drawing->drawing_no.' V'.$revision->version_no, 'created_by_legacy_id' => $actorId, 'created_by_name' => $actorName]);
                $attachment->update(['subject_type' => 'opportunity_file', 'subject_id' => $file->id]);
                $usage->update(['source_file_id' => $file->id]);
            }
            $opportunity->increment('version');
            $file = CrmOpportunityFile::query()->find($usage->source_file_id);
            if ($file?->status === 'current') $this->activate($usage);
            app(CrmOpportunityApplicationService::class)->log($opportunity, 'technical_drawing', '关联技术图纸 '.$revision->drawing->drawing_no.' V'.$revision->version_no, null, ['revision_id' => $revision->id], null, $actor, $usage->source_file_id);
        } else {
            $bom = Bom::query()->findOrFail($resolved['id']);
            DB::table('erp_bom_logs')->insert(['bom_id' => $bom->id, 'action' => 'technical_drawing', 'message' => '关联技术图纸 '.$revision->drawing->drawing_no.' V'.$revision->version_no, 'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function forSource(string $type, int $id): array
    {
        $usages = TechnicalDrawingUsage::query()->with('revision.drawing')->where('source_type', $type)->where('source_id', $id)->where('active', true)->orderBy('id')->get();
        $versions = $type === 'work_order' && $usages->isNotEmpty()
            ? $this->confirmedVersionsForWorkOrder(MfgWorkOrder::query()->findOrFail($id, ['id', 'sales_order_id', 'sales_order_line_id'])) : [];
        return $usages->map(fn ($usage) => $this->present($usage, $versions[$usage->revision_id] ?? null))->all();
    }

    /** 订单行已明确锁定的客户确认版；不追商机现有附件或图号最新版本，也不跨订单明细。 */
    public function confirmedVersionsForWorkOrder(MfgWorkOrder $wo): array
    {
        if (!$wo->sales_order_id || !$wo->sales_order_line_id) return [];
        $line = SalesOrderLine::query()->where('sales_order_id', $wo->sales_order_id)->find($wo->sales_order_line_id, ['id', 'drawing_snapshot']);
        $versions = [];
        foreach ((array) data_get($line?->drawing_snapshot, 'confirmed_versions', []) as $version) {
            $id = (int) ($version['revision_id'] ?? 0);
            if ($id < 1 || empty($version['confirmed_at'])) continue;
            if (!isset($versions[$id])) {
                $versions[$id] = $version;
                continue;
            }
            // 同一行的多条需求可能沿用同一技术版本。任一旧引用代表整版，否则只合并本行已选文件。
            $current = SalesOrderConfirmedDrawingService::allowedFileIds($versions[$id]);
            $incoming = SalesOrderConfirmedDrawingService::allowedFileIds($version);
            if ($current === null || $incoming === null) {
                $versions[$id]['selected_file_ids'] = null;
            } else {
                $ids = array_values(array_unique([...$current, ...$incoming]));
                sort($ids);
                $versions[$id]['selected_file_ids'] = $ids;
            }
        }
        if (!$versions) return [];
        $existingIds = TechnicalDrawingRevision::query()->whereIn('id', array_keys($versions))->pluck('id');
        return array_intersect_key($versions, array_flip($existingIds->all()));
    }

    /** 工单另有相同版本的技术引用时，usage_id 入口也受本行选图约束。 */
    public function confirmedForUsage(TechnicalDrawingUsage $usage): ?array
    {
        if ($usage->source_type !== 'work_order') return null;
        $wo = MfgWorkOrder::query()->findOrFail($usage->source_id, ['id', 'sales_order_id', 'sales_order_line_id']);
        return $this->confirmedVersionsForWorkOrder($wo)[$usage->revision_id] ?? null;
    }

    public function confirmedWorkOrderRow(MfgWorkOrder $wo, TechnicalDrawingRevision $revision, array $version): array
    {
        $files = app(TechnicalDrawingApplicationService::class)->presentFiles($revision, version: $version);
        if (!$files) return [];
        foreach ($files as &$file) {
            $base = '/api/v1/erp/production/technical-drawings/revisions/'.$revision->id;
            $query = '?work_order_id='.$wo->id.'&file_id='.$file['id'];
            $file['can_download'] = true;
            $file['download_url'] = $base.'/download'.$query;
            $file['preview_url'] = in_array($file['mime_type'], ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) ? $base.'/preview'.$query : null;
        }
        unset($file);
        return ['id' => (int) $revision->id, 'revision_id' => (int) $revision->id, 'drawing_id' => (int) $revision->drawing_id,
            'drawing_no' => $version['drawing_no'] ?? $revision->drawing->drawing_no, 'drawing_name' => $version['drawing_name'] ?? $revision->drawing->drawing_name,
            'version_no' => (int) $revision->version_no, 'designer_name' => $version['designer_name'] ?? $revision->designer_name,
            'confirmed_at' => $version['confirmed_at'], 'status_label' => '客户确认 · 沿用版本', 'inherited_from_order' => true,
            'work_order_id' => (int) $wo->id, 'source_type' => 'work_order', 'source_id' => (int) $wo->id, 'source_no' => $wo->work_order_no,
            'can_download' => true, 'can_confirm' => false, 'files' => $files, 'file_count' => count($files),
            'original_name' => $files[0]['original_name'], 'mime_type' => $files[0]['mime_type'], 'file_size' => $files[0]['file_size']];
    }

    public function workOrderDrawingCount(MfgWorkOrder $wo, ?int $excludedFileId = null): int
    {
        $files = MfgDrawing::query()->where('work_order_id', $wo->id)->where('status', 'active')
            ->when($excludedFileId, fn ($query) => $query->where('id', '!=', $excludedFileId))->pluck('id');
        $confirmed = $this->confirmedVersionsForWorkOrder($wo);
        if (!$confirmed) return $files->count();
        // 工单自身也绑定了同版时只统计一次；已选文件全部失效不能满足技术下发条件。
        $represented = TechnicalDrawingUsage::query()->where('source_type', 'work_order')->where('source_id', $wo->id)
            ->where('active', true)->whereIn('source_file_id', $files)->whereIn('revision_id', array_keys($confirmed))->pluck('source_file_id');
        $count = $files->diff($represented)->count();
        $revisionFiles = DB::table('erp_technical_drawing_revision_files')->whereIn('revision_id', array_keys($confirmed))
            ->get(['id', 'revision_id'])->map(fn ($file) => (array) $file)->groupBy('revision_id');
        foreach ($confirmed as $id => $version) {
            $count += count(SalesOrderConfirmedDrawingService::filterRevisionFiles($version, $revisionFiles->get($id)?->all() ?? [['id' => 0]]));
        }
        return $count;
    }

    public function forFile(string $type, int $fileId): ?array
    {
        $usage = TechnicalDrawingUsage::query()->with('revision.drawing')->where('source_type', $type)->where('source_file_id', $fileId)->orderByDesc('active')->orderByDesc('id')->first();
        return $usage ? $this->present($usage, $this->confirmedForUsage($usage)) : null;
    }

    private function present(TechnicalDrawingUsage $usage, ?array $version = null): array
    {
        $revision = $usage->revision;
        $files = app(TechnicalDrawingApplicationService::class)->presentFiles($revision, (int) $usage->id, $version);
        $primary = $files[0] ?? null;
        return ['usage_id' => $usage->id, 'drawing_id' => $usage->drawing_id, 'revision_id' => $usage->revision_id,
            'drawing_no' => $revision->drawing->drawing_no, 'drawing_name' => $revision->drawing->drawing_name, 'drawing_type' => $revision->drawing->drawing_type,
            'version_no' => $revision->version_no, 'designer_name' => $revision->designer_name, 'completed_date' => $revision->completed_date?->format('Y-m-d'),
            'confirmed_at' => $revision->confirmed_at?->toDateTimeString(), 'source_file_id' => $usage->source_file_id, 'position_uid' => $usage->position_uid,
            ...array_intersect_key($version ?? [], ['selected_file_ids' => true]),
            'original_name' => $primary['original_name'] ?? null, 'mime_type' => $primary['mime_type'] ?? null, 'can_download' => $primary['can_download'] ?? false,
            'files' => $files, 'file_count' => count($files), 'preview_url' => $primary['preview_url'] ?? null,
            'download_url' => $primary['download_url'] ?? null, 'url' => $primary['download_url'] ?? null];
    }

    public function deactivateFile(string $type, int $id, int $fileId): void
    {
        TechnicalDrawingUsage::query()->where('source_type', $type)->where('source_id', $id)->where('source_file_id', $fileId)->update(['active' => false]);
    }

    /** 客户明确选择某个方案时，技术引用才跟随该文件切换，上传待确认方案不抢占当前方案。 */
    public function activateFile(string $type, int $id, int $fileId): void
    {
        foreach (TechnicalDrawingUsage::query()->where('source_type', $type)->where('source_id', $id)->where('source_file_id', $fileId)->get() as $usage) $this->activate($usage);
    }

    private function activate(TechnicalDrawingUsage $usage): void
    {
        $previous = TechnicalDrawingUsage::query()->where('source_type', $usage->source_type)->where('source_id', $usage->source_id)
            ->where('position_uid', $usage->position_uid)->where('drawing_id', $usage->drawing_id)->where('id', '!=', $usage->id)->where('active', true)->get();
        foreach ($previous as $old) {
            $old->update(['active' => false]);
            if ($old->source_type === 'work_order' && $old->source_file_id) MfgDrawing::query()->whereKey($old->source_file_id)->where('status', 'active')->update(['status' => 'replaced']);
        }
        if (! $usage->active) $usage->update(['active' => true]);
    }

    public function copyBom(Bom $source, Bom $target, array $positions, object $actor): void
    {
        foreach (TechnicalDrawingUsage::query()->where('source_type', 'bom')->where('source_id', $source->id)->where('active', true)->get() as $usage) {
            if ($usage->position_uid !== '' && ! isset($positions[$usage->position_uid])) continue;
            $this->copyUsage($usage, 'bom', $target->id, $target->bom_no, $target->bom_name, 0, $positions[$usage->position_uid] ?? '', $actor);
        }
    }

    public function retainBomPositions(Bom $bom, array $positions): void
    {
        TechnicalDrawingUsage::query()->where('source_type', 'bom')->where('source_id', $bom->id)->where('position_uid', '!=', '')
            ->whereNotIn('position_uid', $positions ?: [''])->where('active', true)->update(['active' => false]);
    }

    public function copyWorkOrder(MfgWorkOrder $source, MfgWorkOrder $target, array $files, object $actor): void
    {
        $frozen = [];
        $inheritedIds = array_column((array) data_get($source->bom_snapshot, 'technical_drawings', []), 'usage_id');
        foreach (TechnicalDrawingUsage::query()->where('source_type', 'work_order')->where('source_id', $source->id)->where('active', true)->get() as $usage) {
            if ($usage->source_file_id && ! isset($files[$usage->source_file_id])) continue;
            $copy = $this->copyUsage($usage, 'work_order', $target->id, $target->work_order_no, $target->item_name, $files[$usage->source_file_id] ?? 0, $usage->position_uid, $actor);
            if ($copy->source_file_id) MfgDrawing::query()->whereKey($copy->source_file_id)->update(['url' => $this->fileUrl($copy->revision_id, $copy->id)]);
            if (in_array($usage->id, $inheritedIds, true)) $frozen[] = $this->present($copy);
        }
        if (is_array($target->bom_snapshot)) $target->update(['bom_snapshot' => array_replace($target->bom_snapshot, ['technical_drawings' => $frozen])]);
    }

    /** 只有新建或明确换 BOM 才取主档版本，其余规划继续沿用工单冻结引用。 */
    public function freezeForWorkOrder(MfgWorkOrder $wo, ?array $bom, bool $refresh): ?array
    {
        if (! $bom) return $bom;
        if (! $refresh) {
            $bom['technical_drawings'] = $wo->bom_snapshot['technical_drawings'] ?? [];
            return $bom;
        }
        // 换 BOM 只退下之前从 BOM 继承的图纸，不动技术人员独立上传的加工图。
        Bom::query()->whereKey((int) ($bom['id'] ?? 0))->lockForUpdate()->first();
        foreach ((array) data_get($wo->bom_snapshot, 'technical_drawings', []) as $old) {
            $oldUsage = TechnicalDrawingUsage::query()->whereKey($old['usage_id'] ?? 0)->where('source_type', 'work_order')->where('source_id', $wo->id)->first();
            if (! $oldUsage) continue;
            $oldUsage->update(['active' => false]);
            if ($oldUsage->source_file_id) MfgDrawing::query()->whereKey($oldUsage->source_file_id)->where('status', 'active')->update(['status' => 'replaced']);
        }
        $bom['technical_drawings'] = [];
        $positions = collect((array) ($bom['items'] ?? []))->pluck('position_uid')->filter()->all();
        foreach (TechnicalDrawingUsage::query()->with('revision.drawing')->where('source_type', 'bom')->where('source_id', (int) ($bom['id'] ?? 0))->where('active', true)->lockForUpdate()->get() as $usage) {
            if ($usage->position_uid !== '' && ! in_array($usage->position_uid, $positions, true)) continue;
            $copy = $this->copyUsage($usage, 'work_order', $wo->id, $wo->work_order_no, $wo->item_name, 0, $usage->position_uid, (object) ['legacy_id' => $wo->created_by_legacy_id, 'nickname' => $wo->created_by_name]);
            $drawing = MfgDrawing::query()->whereKey($copy->source_file_id)->first();
            if (! $drawing) {
                $revision = $usage->revision;
                $primary = app(TechnicalDrawingApplicationService::class)->revisionFile($revision);
                $drawing = MfgDrawing::create(['work_order_id' => $wo->id, 'drawing_name' => $revision->drawing->drawing_name, 'version_no' => $revision->version_no,
                    'original_name' => $revision->original_name, 'storage_disk' => $revision->storage_disk, 'storage_path' => $revision->storage_path,
                    'mime_type' => $revision->mime_type, 'file_size' => $revision->file_size, 'file_hash' => $primary['file_hash'], 'status' => 'active',
                    'uploaded_by_legacy_id' => $wo->created_by_legacy_id, 'uploaded_by' => $wo->created_by_name, 'uploaded_at' => now()]);
                $copy->update(['source_file_id' => $drawing->id, 'source_file_key' => 'work_order:'.$wo->id.':'.$drawing->id]);
                $drawing->update(['url' => $this->fileUrl($copy->revision_id, $copy->id)]);
            }
            $copy->update(['active' => true]);
            if ($drawing->status !== 'active') $drawing->update(['status' => 'active']);
            $bom['technical_drawings'][] = $this->present($copy);
        }
        return $bom;
    }

    private function copyUsage(TechnicalDrawingUsage $usage, string $type, int $id, string $no, ?string $name, int $fileId, string $position, object $actor): TechnicalDrawingUsage
    {
        return TechnicalDrawingUsage::query()->firstOrCreate(['revision_id' => $usage->revision_id, 'source_type' => $type, 'source_id' => $id, 'position_uid' => $position],
            ['drawing_id' => $usage->drawing_id, 'source_file_id' => $fileId, 'source_file_key' => $fileId ? $type.':'.$id.':'.$fileId : null,
                'source_no' => $no, 'source_name' => $name, 'active' => true,
                'request_key' => (string) Str::uuid(), 'request_hash' => hash('sha256', implode('|', [$usage->id, $type, $id, $position])),
                'created_by_legacy_id' => $actor->legacy_id, 'created_by_name' => ($actor->nickname ?? null) ?: ($actor->username ?? '')]);
    }

    public function fileUrl(int $revisionId, int $usageId): string
    {
        return '/api/v1/erp/production/technical-drawings/revisions/'.$revisionId.'/download?usage_id='.$usageId;
    }

    private function file(string $disk, string $path, string $name, ?string $mime, int $size, ?string $hash = null): array
    {
        abort_unless(Storage::disk($disk)->exists($path), 404, '图纸文件不存在。');
        return ['storage_disk' => $disk, 'storage_path' => $path, 'original_name' => $name, 'mime_type' => $mime, 'file_size' => $size, 'file_hash' => $hash];
    }

    private function can(object $actor, array $codes): bool
    {
        $auth = app(AuthContextService::class);
        return $auth->isSuperAdmin($actor) || (bool) array_intersect($codes, $auth->permissionCodes($actor));
    }

    private function permission(object $actor, array $codes): void
    {
        abort_unless($this->can($actor, $codes), 403, '无权操作该业务的技术图纸。');
    }
}
