<?php

namespace App\Services\Erp\Manufacturing;

use App\Models\Erp\{Item, MfgDrawing, MfgWorkOrder, MfgWorkOrderLink, MfgWorkOrderTech, Product, SalesOrderAttachment, SalesOrderLine, SalesShipment, SalesShipmentLine, ShipmentPackingContent, ShipmentPackingOperation, Sku, TechnicalDrawingRevision, TechnicalDrawingUsage};
use App\Services\Erp\ShipmentPackingReadContext;
use App\Services\Erp\TechnicalDrawingApplicationService;
use App\Services\Erp\TechnicalDrawingSourceService;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/** 车间执行资料：只返回生产要求与有效图纸，不返回订单金额、合同或付款附件。 */
class WorkshopReferenceService
{
    private const ATTACHMENT_LABELS = [
        'public_attachment' => '订单附件', 'design_drawing' => '设计图纸', 'customer_drawing' => '客户图纸',
        'technical_agreement' => '技术协议', 'configuration_note' => '配置说明', 'other' => '其他技术附件',
    ];
    private const SOURCE_BADGES = [
        'customer_confirmed' => '客户过审', 'work_order_upload' => '工单上传', 'order_upload' => '订单上传',
    ];

    public function forWorkOrder(MfgWorkOrder $wo, ?int $routingOperationId = null, ?array $currentDrawings = null): array
    {
        $result = ['notes' => [], 'files' => []];
        $seen = [];
        $current = $wo;
        $workOrderDrawings = app(WorkOrderDrawingService::class);
        $drawingSources = app(TechnicalDrawingSourceService::class);
        for ($depth = 0; $current && $depth < 8 && ! isset($seen[$current->id]); $depth++) {
            $seen[$current->id] = true;
            $tech = MfgWorkOrderTech::query()->where('work_order_id', $current->id)->first();
            $confirmed = $drawingSources->confirmedVersionsForWorkOrder($current);
            $drawings = $depth === 0 && $currentDrawings !== null ? $currentDrawings : $workOrderDrawings->activeForWorkOrder((int) $current->id);
            $this->appendWorkOrder($result, $current, $depth, $tech?->remark, $drawings, $confirmed, $routingOperationId);
            foreach (TechnicalDrawingRevision::query()->with('drawing')->whereIn('id', array_keys($confirmed))->get() as $revision) {
                $version = $drawingSources->confirmedWorkOrderRow($current, $revision, $confirmed[$revision->id]);
                if (!$version) continue;
                foreach ($version['files'] as $file) {
                    $this->file($result, 'customer_confirmed', ['id' => 'confirmed-'.$current->id.'-'.$revision->id.'-'.$file['id'], 'name' => $file['original_name'],
                        'original_name' => $file['original_name'], 'url' => $file['download_url'], 'mime_type' => $file['mime_type'],
                        'version' => $version['version_no'], 'source' => ($depth ? '关联工单 '.$current->work_order_no.' · ' : '').$version['drawing_no'].' · '.$file['file_type_label']]);
                }
            }
            $parentId = MfgWorkOrderLink::query()->where('child_work_order_id', $current->id)->value('parent_work_order_id')
                ?: $current->rework_of_work_order_id;
            $current = $parentId ? MfgWorkOrder::query()->find($parentId) : null;
        }
        [$orderId, $lineId] = app(OrderBrief::class)->resolve($wo);
        return $this->merge($result, $orderId ? $this->forSalesOrder($orderId, $lineId) : []);
    }

    private function appendWorkOrder(array &$result, MfgWorkOrder $current, int $depth, ?string $techNote, array $drawings,
        array $confirmed, ?int $routingOperationId = null): void
    {
        $source = ($depth ? '关联工单 ' : '工单 ').$current->work_order_no;
        $this->note($result, '工单备注', $current->remark, $source);
        $this->note($result, '工艺与特殊要求', $current->special_requirement, $source);
        if ($depth === 0) {
            foreach ((array) data_get($current->routing_snapshot, 'operations', []) as $node) {
                if ($routingOperationId && (int) ($node['routing_operation_id'] ?? 0) !== $routingOperationId) continue;
                $name = $node['operation_name'] ?? '工序';
                $this->note($result, $name.'工艺参数', data_get($node, 'parameters.text'), $source);
                $this->note($result, $name.'工序备注', $node['remark'] ?? null, $source);
            }
        }

        $this->note($result, '技术说明', $techNote, $source);
        $drawingSource = $depth ? $source : '本工单 '.$current->work_order_no;
        foreach ($drawings as $drawing) {
            $version = $drawing['technical_drawing'];
            // 复用的工单附件可能仍指向整版首件；相同版本只走下方订单行的鉴权链接。
            if (isset($confirmed[$version['revision_id'] ?? 0])) continue;
            if (!empty($version['files'])) {
                foreach ($version['files'] as $file) {
                    $this->file($result, 'work_order_upload', ['id' => 'drawing-'.$drawing['id'].'-'.$file['id'], 'name' => $file['original_name'],
                        'original_name' => $file['original_name'], 'url' => $file['download_url'], 'mime_type' => $file['mime_type'],
                        'version' => $version['version_no'], 'updated_at' => $drawing['uploaded_at'],
                        'source' => $drawingSource.' · '.$version['drawing_no'].' · '.$file['file_type_label']]);
                }
                continue;
            }
            $this->file($result, 'work_order_upload', ['id' => 'drawing-'.$drawing['id'], 'name' => $drawing['drawing_name'] ?: $drawing['original_name'],
                'original_name' => $drawing['original_name'], 'url' => $drawing['url'], 'mime_type' => $drawing['mime_type'],
                'version' => $drawing['version_no'], 'updated_at' => $drawing['uploaded_at'],
                'source' => $drawingSource.' · 加工/焊接图纸']);
        }
    }

    public function forShipmentOperation(ShipmentPackingOperation $operation, ?ShipmentPackingReadContext $facts = null): array
    {
        $contents = $facts ? $facts->operationContents($operation) : $operation->contents()->current()->with('shipmentLine.orderLine')->get();
        // 作业可能只使用拆包后的部分序列号。以内容快照为准，按内容 ID 缓存，不能按销售行跨包共用工单。
        $byContent = $facts ? ($facts->salesReferences['contents'] ??= $this->shipmentReferences($facts->currentContents))
            : $this->shipmentReferences($contents);
        return $this->mergeShipmentRows($operation->shipment, $contents, $byContent);
    }

    /** $lines 必须已通过工位和仓库筛选。空集合不能回退到整单或其他包裹。 */
    public function forShipmentLines(SalesShipment $shipment, Collection $lines, ?array $byLine = null): array
    {
        return $this->mergeShipmentRows($shipment, $lines, $byLine ?? $this->shipmentReferences($lines));
    }

    private function mergeShipmentRows(?SalesShipment $shipment, Collection $rows, array $references): array
    {
        $result = ['notes' => [], 'files' => []];
        if (!$shipment || $rows->isEmpty()) return $result;
        $matched = false;
        foreach ($rows as $row) {
            $ref = $references[$this->shipmentRowKey($row)] ?? null;
            if ((int) $row->shipment_id !== (int) $shipment->id || !$ref || $ref['order_id'] !== (int) $shipment->sales_order_id) continue;
            $matched = true;
            $result = $this->merge($result, $ref);
        }
        if ($matched) $this->note($result, '发货备注', $shipment->remark, $shipment->shipment_no ?: '发货单');
        return $result;
    }

    private function shipmentRowKey($row): string
    {
        return ($row instanceof ShipmentPackingContent ? 'content:' : 'line:').$row->id;
    }

    private function shipmentContentLine(ShipmentPackingContent $content, ?SalesShipmentLine $line): ?SalesShipmentLine
    {
        if (!$line || (int) $line->id !== (int) $content->shipment_line_id || (int) $line->shipment_id !== (int) $content->shipment_id
            || (int) $line->sales_order_line_id !== (int) $content->sales_order_line_id || (int) $line->item_id !== (int) $content->item_id) return null;
        $line = clone $line;
        $line->serial_snapshot = $content->serial_snapshot;
        $line->packing_source_snapshot = $content->source_snapshot ?? $line->packing_source_snapshot;
        return $line;
    }

    private function shipmentConfirmedVersions(SalesOrderLine $line): Collection
    {
        return collect((array) data_get($line->drawing_snapshot, 'confirmed_versions', []))
            ->filter(fn ($v) => !empty($v['confirmed_at']) && (int) ($v['revision_id'] ?? 0) > 0);
    }

    public function hasShipmentWorkOrderDrawing(SalesShipmentLine $line, TechnicalDrawingUsage $usage): bool
    {
        // 同版已按销售行选图时只允许走客户确认入口，避免用工单引用下载本行未选的文件。
        if ($this->shipmentConfirmedVersions($line->orderLine)->contains('revision_id', $usage->revision_id)) return false;
        if (!MfgDrawing::query()->whereKey($usage->source_file_id)->where('work_order_id', $usage->source_id)
            ->where('status', 'active')->exists()) return false;

        // 拣配读发货行，拆包后的作业读包裹内容。两种来源共用展示时的工单链，只认当前行的有效内容。
        $lines = ShipmentPackingContent::query()->current()->where('shipment_id', $line->shipment_id)
            ->where('shipment_line_id', $line->id)->get()
            ->map(fn ($content) => $this->shipmentContentLine($content, $line))->filter()->push($line);
        return $this->shipmentWorkOrders($lines)->contains(fn ($chain) => isset($chain[$usage->source_id]));
    }

    /** 同一批传入发货行或包裹内容。只预取本批来源，再按传入行逐一投影，禁止按销售单号展开商品。 */
    public function shipmentReferences(Collection $rows): array
    {
        if ($rows->isEmpty()) return [];
        $lines = $rows->keyBy(fn ($row) => $this->shipmentRowKey($row))
            ->map(fn ($row) => $row instanceof ShipmentPackingContent ? $this->shipmentContentLine($row, $row->shipmentLine) : $row)->filter();
        (new ModelCollection($lines->all()))->loadMissing('orderLine');
        $orderLines = $lines->pluck('orderLine')->filter()->keyBy('id');
        $orderIds = $orderLines->pluck('sales_order_id')->unique()->all();
        $orders = DB::table('erp_sales_orders')->whereIn('id', $orderIds)->get(['id', 'customer_id', 'sales_order_no', 'order_remark', 'remark'])->keyBy('id');
        $attachments = $this->salesAttachments($orderIds, $orderLines->keys()->all())->groupBy('sales_order_id');
        $sales = $orderLines->filter(fn ($line) => $orders->has($line->sales_order_id))->map(fn ($line) => $this->salesReference($orders[$line->sales_order_id], $line,
            $attachments->get($line->sales_order_id, collect())));
        $versions = $orderLines->map(fn ($line) => $this->shipmentConfirmedVersions($line));
        $sources = $this->shipmentWorkOrders($lines);
        $workOrders = $sources->flatten(1)->pluck('wo')->keyBy('id');
        $tech = MfgWorkOrderTech::query()->whereIn('work_order_id', $workOrders->keys())->pluck('remark', 'work_order_id');
        $usages = TechnicalDrawingUsage::query()->where('source_type', 'work_order')->where('active', true)
            ->whereIn('source_id', $workOrders->keys())->orderBy('id')->get()->keyBy('source_file_id');
        $revisionIds = $versions->flatten(1)->pluck('revision_id')->merge($usages->pluck('revision_id'))->unique();
        $revisions = TechnicalDrawingRevision::query()->with('drawing')->whereIn('id', $revisionIds)->get()->keyBy('id');
        $documents = app(TechnicalDrawingApplicationService::class);
        // 已清理的历史原件只保留元数据，不能用它拼出可点击的订单或工单下载地址。
        $files = array_map(fn ($rows) => array_values(array_filter($rows, fn ($file) => filled($file['storage_path'] ?? null))),
            $documents->revisionFilesById($revisions));
        $drawings = MfgDrawing::query()->whereIn('work_order_id', $workOrders->keys())->where('status', 'active')
            ->orderBy('id')->get()->groupBy('work_order_id');
        $result = [];
        foreach ($lines as $key => $line) {
            $sale = $line->orderLine;
            if (!$sale || !$sales->has($sale->id)) continue;
            $ref = $sales[$sale->id] + ['order_id' => (int) $sale->sales_order_id];
            $confirmed = $versions[$sale->id];
            $downloadBase = '/api/v1/erp/production/shipment-packing/lines/'.$line->id;
            $matchingWo = null;
            foreach ($sources[$key] as ['wo' => $wo, 'depth' => $depth]) {
                if ((int) $wo->sales_order_id === (int) $sale->sales_order_id && (int) $wo->sales_order_line_id === (int) $sale->id) $matchingWo ??= $wo;
                $uploads = [];
                foreach ($drawings->get($wo->id, []) as $drawing) {
                    $usage = $usages->get($drawing->id);
                    $version = null;
                    if ($usage) {
                        $revision = $revisions->get($usage->revision_id);
                        if (!$revision || !$files[$revision->id] || (int) $usage->source_id !== (int) $wo->id || $confirmed->contains('revision_id', $revision->id)) continue;
                        $uploadFiles = $documents->presentFiles($revision, revisionFiles: $files[$revision->id]);
                        foreach ($uploadFiles as $index => $file) {
                            $uploadFiles[$index]['download_url'] = $downloadBase.'/work-order-drawings/'.$usage->id.'/download?file_id='.$file['id'];
                        }
                        $version = ['revision_id' => $revision->id, 'drawing_no' => $revision->drawing->drawing_no,
                            'version_no' => $revision->version_no, 'files' => $uploadFiles];
                    }
                    $uploads[] = ['id' => $drawing->id, 'drawing_name' => $drawing->drawing_name, 'original_name' => $drawing->original_name,
                        'url' => $this->attachmentUrl($drawing), 'mime_type' => $drawing->mime_type, 'version_no' => $drawing->version_no,
                        'uploaded_at' => $drawing->uploaded_at?->toDateTimeString(), 'technical_drawing' => $version];
                }
                $this->appendWorkOrder($ref, $wo, $depth, $tech->get($wo->id), $uploads, []);
            }
            // 同版可能在不同订单行选择了不同文件。必须先按本行冻结的 selected_file_ids 过滤，下载仍走正式鉴权。
            foreach ($confirmed as $version) {
                $revision = $revisions->get($version['revision_id']);
                if (!$revision || (!$matchingWo && empty($version['request_revision_id']))) continue;
                // 仅缺少需求版本 ID 的历史快照沿用匹配工单的入口。
                if (!empty($version['request_revision_id'])) {
                    if ((int) ($version['customer_id'] ?? 0) !== (int) $orders[$sale->sales_order_id]->customer_id) continue;
                    $base = $downloadBase.'/confirmed-drawings/'.$version['request_revision_id'].'/download?file_id=';
                } else {
                    $base = '/api/v1/erp/production/technical-drawings/revisions/'.$revision->id.'/download?work_order_id='.$matchingWo->id.'&file_id=';
                }
                foreach ($documents->presentFiles($revision, version: $version, revisionFiles: $files[$revision->id]) as $file) {
                    $this->file($ref, 'customer_confirmed', ['id' => 'confirmed-'.($matchingWo?->id ?? 'line-'.$sale->id).'-'.$revision->id.'-'.$file['id'],
                        'name' => $file['original_name'], 'original_name' => $file['original_name'], 'url' => $base.$file['id'], 'mime_type' => $file['mime_type'],
                        'version' => $revision->version_no, 'source' => ($version['drawing_no'] ?? $revision->drawing->drawing_no).' · '.$file['file_type_label']]);
                }
            }
            $result[$key] = $ref;
        }
        return $result;
    }

    private function shipmentWorkOrders(Collection $lines): Collection
    {
        $serials = $lines->map(fn ($line) => $line->serial_snapshot['inventory_serial_ids'] ?? []);
        $units = DB::table('erp_mfg_work_order_units')->whereIn('inventory_serial_id', $serials->flatten()->unique())
            ->get(['inventory_serial_id', 'work_order_id'])->groupBy('inventory_serial_id');
        $ids = $lines->map(function ($line, $key) use ($serials, $units) {
            $snapshot = $line->packing_source_snapshot ?? [];
            $ids = collect($snapshot['sources'] ?? $snapshot)
                ->map(fn ($source) => (int) ($source['work_order_id'] ?? data_get($source, 'source_evidence.work_order_id', 0)));
            foreach ($serials[$key] as $serialId) {
                foreach ($units->get($serialId, []) as $unit) $ids->push((int) $unit->work_order_id);
            }
            return $ids->filter()->unique()->all();
        });
        $workOrders = MfgWorkOrder::query()->where(fn ($q) => $q->whereIn('id', $ids->flatten()->unique())
            ->orWhereIn('work_order_no', $lines->pluck('batch_no')->filter()->unique()))
            ->orderBy('id')->get()->keyBy('id');
        $batch = $workOrders->pluck('id', 'work_order_no');
        // 保留工单与返工上溯规则。每层整批读取，沿链遇到不同订单或销售行立即截止。
        $parents = [];
        $frontier = $workOrders;
        for ($depth = 1; $depth < 8 && $frontier->isNotEmpty(); $depth++) {
            $links = MfgWorkOrderLink::query()->whereIn('child_work_order_id', $frontier->keys())->pluck('parent_work_order_id', 'child_work_order_id');
            foreach ($frontier as $wo) $parents[$wo->id] = $links->get($wo->id) ?: $wo->rework_of_work_order_id;
            $pending = array_diff(array_filter(array_unique($parents)), $workOrders->keys()->all());
            if (!$pending) break;
            $frontier = MfgWorkOrder::query()->whereIn('id', $pending)->get()->keyBy('id');
            $workOrders = $workOrders->union($frontier);
        }
        return $lines->map(function ($line, $key) use ($ids, $workOrders, $batch, $parents) {
            // 编号、冻结来源或批号必须属于当前物料；库存重新分配给其他订单时绝不带出原客户的要求。
            $result = [];
            // 现货批次可以不对应任何工单，此时只查实物编号或冻结来源中明确记录的工单。
            $sourceIds = $ids[$key];
            if ($batchId = $batch->get($line->batch_no)) $sourceIds[] = $batchId;
            foreach ($workOrders->only($sourceIds) as $wo) {
                for ($depth = 0; $wo && $depth < 8 && !isset($result[$wo->id]); $depth++) {
                    if ((int) $wo->item_id !== (int) $line->item_id
                        || ($wo->sales_order_id && (int) $wo->sales_order_id !== (int) $line->orderLine?->sales_order_id)
                        || ($wo->sales_order_line_id && (int) $wo->sales_order_line_id !== (int) $line->sales_order_line_id)) break;
                    $result[$wo->id] = compact('wo', 'depth');
                    $wo = $workOrders->get($parents[$wo->id] ?? 0);
                }
            }
            return $result;
        });
    }

    private function forSalesOrder(int $orderId, ?int $lineId): array
    {
        $result = ['notes' => [], 'files' => []];
        $order = DB::table('erp_sales_orders')->where('id', $orderId)->first(['sales_order_no', 'order_remark', 'remark']);
        if (! $order) return $result;
        $line = $lineId ? SalesOrderLine::query()->where('sales_order_id', $orderId)->find($lineId) : null;
        return $this->salesReference($order, $line, $this->salesAttachments([$orderId], $line ? [$line->id] : []));
    }

    /** 预览和看板只取车间可见的资料。按订单、销售行双重隔离，避免同单不同机型串图。 */
    public function salesFilesByLine(Collection $lines): array
    {
        if ($lines->isEmpty()) return [];
        $orderIds = $lines->pluck('sales_order_id')->unique()->all();
        $orders = DB::table('erp_sales_orders')->whereIn('id', $orderIds)
            ->get(['id', 'sales_order_no', 'order_remark', 'remark'])->keyBy('id');
        $attachments = $this->salesAttachments($orderIds, $lines->pluck('id')->all())->groupBy('sales_order_id');
        $files = [];
        foreach ($lines as $line) {
            if (!isset($orders[$line->sales_order_id])) continue;
            $files[$line->id] = $this->salesReference($orders[$line->sales_order_id], $line,
                $attachments->get($line->sales_order_id, collect()))['files'];
        }
        return $files;
    }

    public static function salesAttachmentUrl(SalesOrderAttachment $attachment): ?string
    {
        // 生产确认可能还未建工单，不能借公开看板取件。只给已获单据访问权的当前账号签发短时凭据。
        $actor = app()->bound('request') ? (int) request()->attributes->get('erp_legacy_id') : 0;
        if (!$actor || !isset(self::ATTACHMENT_LABELS[$attachment->attachment_type])) return null;
        return URL::temporarySignedRoute('erp.production.sales-attachment.download', now()->addMinutes(30), [
            'id' => $attachment->id, 'actor' => $actor, 'order' => (int) $attachment->sales_order_id,
            'line' => (int) $attachment->sales_order_line_id,
        ], absolute: false);
    }

    public function salesAttachment(int $id, int $orderId, int $lineId): SalesOrderAttachment
    {
        $attachment = $this->salesAttachmentQuery([$orderId], $lineId ? [$lineId] : [])
            ->whereHas('order', fn ($q) => $q->whereIn('order_status', ['confirmed', 'closed']))
            ->findOrFail($id);
        abort_unless(isset(self::ATTACHMENT_LABELS[$attachment->attachment_type])
            && (int) $attachment->sales_order_line_id === $lineId
            && ($attachment->attachment_scope !== 'order' || $attachment->attachment_type !== 'other'
                || str_starts_with((string) $attachment->mime_type, 'image/')), 404);
        return $attachment;
    }

    private function salesAttachments(array $orderIds, array $lineIds): Collection
    {
        return $this->salesAttachmentQuery($orderIds, $lineIds)->orderBy('id')->get();
    }

    private function salesAttachmentQuery(array $orderIds, array $lineIds): \Illuminate\Database\Eloquent\Builder
    {
        return SalesOrderAttachment::query()->whereIn('sales_order_id', $orderIds)->where('status', 'active')->whereNull('deleted_at')
            ->whereIn('attachment_type', array_keys(self::ATTACHMENT_LABELS))->where(function ($query) use ($lineIds) {
                $query->where(fn ($q) => $q->where('attachment_scope', 'order')->whereNull('sales_order_line_id'));
                if ($lineIds) $query->orWhere(fn ($q) => $q->where('attachment_scope', 'line')->whereIn('sales_order_line_id', $lineIds)
                    ->whereHas('line', fn ($line) => $line->whereColumn('erp_sales_order_lines.sales_order_id', 'erp_sales_order_attachments.sales_order_id')
                        ->where('line_status', '!=', 'removed')));
            });
    }

    private function salesReference(object $order, ?SalesOrderLine $line, Collection $attachments): array
    {
        $result = ['notes' => [], 'files' => []];
        $source = $order->sales_order_no;
        $this->note($result, '订单备注', $order->order_remark ?: $order->remark, $source);
        if ($order->order_remark && $order->remark && trim($order->order_remark) !== trim($order->remark)) {
            $this->note($result, '订单补充备注', $order->remark, $source);
        }
        if ($line) {
            $source .= ' 第'.$line->line_no.'行';
            $this->note($result, '本行备注', $line->remark, $source);
            $this->note($result, '定制要求', $line->customization_description ?: data_get($line->configuration_snapshot, 'special_custom_description'), $source);
            $design = trim((string) $line->design);
            if ($design !== '' && ! preg_match('#^(https?://|/|storage/)#i', $design)) $this->note($result, '设计要求', $design, $source);
            elseif ($design !== '') $this->file($result, 'order_upload', ['id' => 'design-'.$line->id, 'name' => '订单设计图',
                'url' => $design, 'source' => $source.' · 设计图纸']);
        }
        foreach ($attachments as $attachment) {
            if (!isset(self::ATTACHMENT_LABELS[$attachment->attachment_type])) continue;
            if ($attachment->attachment_scope === 'line' && (int) $attachment->sales_order_line_id !== (int) $line?->id) continue;
            // 订单级“其他”只收图片；订单行明确上传的其他生产资料沿用技术资料范围。
            if ($attachment->attachment_scope === 'order' && $attachment->attachment_type === 'other'
                && ! str_starts_with((string) $attachment->mime_type, 'image/')) continue;
            $attachmentSource = $attachment->attachment_scope === 'line' ? $source : $order->sales_order_no;
            $this->file($result, 'order_upload', ['id' => 'attachment-'.$attachment->id, 'name' => $attachment->original_name,
                'url' => self::salesAttachmentUrl($attachment), 'version' => $attachment->version_no,
                'mime_type' => $attachment->mime_type, 'source' => $attachmentSource.' · '.self::ATTACHMENT_LABELS[$attachment->attachment_type],
                'updated_at' => $attachment->uploaded_at?->toDateTimeString()]);
        }
        return $result;
    }

    public function productImageForWorkOrder(MfgWorkOrder $wo): ?string
    {
        // 半成品可继承上级技术资料，产品卡只展示当前工单自己的商品或物料，避免把整机当作部件。
        $line = $wo->sales_order_id && $wo->sales_order_line_id
            ? SalesOrderLine::query()->where('sales_order_id', $wo->sales_order_id)
                ->find($wo->sales_order_line_id, ['id', 'image', 'sku_snapshot', 'product_snapshot', 'product_id', 'sku_id', 'item_id'])
            : null;
        $item = $wo->relationLoaded('item') ? $wo->item : null;
        if ($line) return $this->productImageForOrderLine($line, $wo->item_id, $item);

        return ($wo->product_id ? $this->firstImage(Product::query()->whereKey($wo->product_id)->value('image')) : null)
            ?? ($wo->sku_id ? $this->firstImage(Sku::query()->whereKey($wo->sku_id)->value('image')) : null)
            ?? $this->productImageForOrderLine(null, $wo->item_id, $item);
    }

    public function productImageForOrderLine(?SalesOrderLine $line, ?int $itemId = null, ?Item $item = null): ?string
    {
        $image = $this->productImageFromSnapshot($line)
            ?? $this->firstImage($line?->product?->image)
            ?? $this->firstImage($line?->sku?->image);
        if ($image) return $image;

        $itemId ??= $line?->item_id;
        if (!$itemId) return null;
        if ((int) $item?->id === $itemId && array_key_exists('image_url', $item->getAttributes())) {
            return $this->firstImage($item->image_url);
        }
        return $this->firstImage(Item::query()->whereKey($itemId)->value('image_url'));
    }

    public function productImageFromSnapshot(?SalesOrderLine $line): ?string
    {
        return $this->firstImage($line?->image)
            ?? $this->firstImage($line?->sku_snapshot['image'] ?? null)
            ?? $this->firstImage($line?->product_snapshot['image'] ?? null);
    }

    /** 历史图片字段既有单个地址，也有逗号分隔、JSON 列表和 {url/src}。只取第一张有效外观图。 */
    private function firstImage(mixed $value): ?string
    {
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '' || preg_match('#^(?:data|javascript|file):#i', $value)) return null;
            $value = str_contains('[{"', $value[0]) ? json_decode($value, true) : preg_split('/[\r\n,]+/', $value);
        }
        if (!is_array($value) || !array_is_list($value)) $value = [$value];
        foreach ($value as $entry) {
            $url = is_array($entry) ? ($entry['url'] ?? $entry['src'] ?? null) : $entry;
            if (!is_string($url) || ($url = trim($url)) === '') continue;
            if (str_starts_with($url, '//')) $url = 'https:'.$url;
            if (!preg_match('#^https?://#i', $url)) {
                if (preg_match('#^[a-z][a-z0-9+.-]*:|^(?:null|false)$#i', $url)) continue;
                $path = ltrim($url, '/');
                $origin = trim((string) config('filesystems.disks.oss.domain'));
                if ($origin === '' && !str_starts_with($path, 'storage/')) {
                    $origin = app(\App\Services\Erp\SystemSettingService::class)->brandProfile()['media_domain'] ?? '';
                }
                if ($origin !== '' && !str_contains($origin, '://')) $origin = 'https://'.$origin;
                $url = str_starts_with($path, 'storage/') || $origin === '' ? url($path) : rtrim($origin, '/').'/'.$path;
            }
            if (parse_url($url, PHP_URL_HOST)) return $url;
        }
        return null;
    }

    private function note(array &$result, string $label, mixed $value, string $source): void
    {
        $text = trim((string) $value);
        if ($text !== '') $result['notes'][] = ['label' => $label, 'text' => $text, 'source' => $source];
    }

    private function file(array &$result, string $kind, array $file): void
    {
        $file['url'] = trim((string) ($file['url'] ?? ''));
        if ($file['url'] === '') return;
        $result['files'][] = $file + ['source_kind' => $kind, 'source_badge' => self::SOURCE_BADGES[$kind]];
    }

    private function attachmentUrl(MfgDrawing $attachment): ?string
    {
        if ($attachment->storage_disk === 'oss') {
            return WorkOrderDrawingService::ossPreviewUrl($attachment->storage_path, $attachment->url);
        }
        if ($attachment->storage_disk === 'public' && $attachment->storage_path) {
            $public = Storage::disk('public')->url($attachment->storage_path);
            return parse_url($public, PHP_URL_PATH) ?: $public;
        }
        return $attachment->url;
    }

    private function merge(array $left, array $right): array
    {
        // 发货工位可能先读到订单附件。先稳定排序再按地址去重，同址时保留确认级别最高的来源。
        $priority = array_flip(array_keys(self::SOURCE_BADGES));
        return ['notes' => collect([...($left['notes'] ?? []), ...($right['notes'] ?? [])])
            ->unique(fn ($note) => $note['label'].'|'.$note['source'].'|'.$note['text'])->values()->all(),
            'files' => collect([...($left['files'] ?? []), ...($right['files'] ?? [])])
                ->sortBy(fn ($file) => $priority[$file['source_kind']])->uniqueStrict('url')->values()->all()];
    }
}
