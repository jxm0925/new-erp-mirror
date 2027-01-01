<?php

namespace App\Services\Erp;

use App\Models\Erp\{PurchaseOrder, PurchasePlan, PurchasePlanItem, PurchaseReceipt, PurchaseRequest, PurchaseRequestItem, PurchaseRequestSalesLink};
use App\Models\Erp\{SalesOrder, SalesOrderFulfillment, SalesOrderLine, SalesOrderPurchaseLink, TechnicalDrawingRevision};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/** 采购端只读投影；不改变销售履约、采购来源或客户已确认的图纸版本。 */
final class PurchaseSalesDemandQueryService
{
    public const VIEW_PERMISSIONS = ['purchase.request.view', 'purchase.request.create', 'purchase.order.view'];
    public const FILE_PERMISSIONS = [...self::VIEW_PERMISSIONS, 'purchase.plan.view', 'purchase.receipt.view'];
    private const INACTIVE_LINES = ['removed', 'cancelled', 'replaced'];
    private const PREVIEW_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'];

    public function demands(object $actor, array $filters)
    {
        $awaiting = SalesOrderFulfillment::query()
            ->where('fulfillment_type', 'purchase')->where('demand_status', 'confirmed')
            ->where('reservation_status', 'awaiting_purchase')->where('fulfillment_qty', '>', 0)
            ->whereHas('order', fn ($q) => $q->where('order_status', 'confirmed')->whereNull('cancelled_at'))
            ->whereHas('line', fn ($q) => $q->whereNotIn('line_status', self::INACTIVE_LINES)
                ->whereColumn('erp_sales_order_lines.sales_order_id', 'erp_sales_order_fulfillments.sales_order_id'));
        // 同单同料的前序行即使被搜索条件隐藏，也已占用在途量。单行、批量带入和列表必须在分配之后再筛选。
        $query = app(PurchaseSalesDemandCoverage::class)->withPendingQuantity($awaiting)
            ->with(['line.order', 'line.attachments', 'line.item.unit.standardUnit'])
            ->whereIn('sales_order_id', app(PurchaseRequestSalesAllocationService::class)->eligibleOrders($actor)->select('id'));
        if (empty($filters['include_covered'])) $query->where('pending.pending_base_qty', '>=', '0.00000001');
        if (!empty($filters['fulfillment_id'])) $query->whereKey($filters['fulfillment_id']);
        if (!empty($filters['fulfillment_ids'])) $query->whereKey($filters['fulfillment_ids']);
        if (!empty($filters['sales_order_id'])) $query->where('sales_order_id', $filters['sales_order_id']);
        if (!empty($filters['special_custom_only'])) $query->whereHas('line', fn ($q) => $q->where(
            fn ($custom) => $custom->where('is_customized', true)->orWhere('is_special_customized', true)
        ));
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') $query->where(function ($q) use ($keyword) {
            $like = '%'.$keyword.'%';
            $q->whereHas('order', fn ($order) => $order->where('sales_order_no', 'like', $like)->orWhere('customer_name', 'like', $like))
                ->orWhereHas('line', fn ($line) => $line->where('product_name', 'like', $like)->orWhere('sku_name', 'like', $like)
                    ->orWhere('customization_description', 'like', $like))
                ->orWhereHas('item', fn ($item) => $item->where('item_code', 'like', $like)->orWhere('item_name', 'like', $like)->orWhere('spec', 'like', $like));
        });
        $page = $query->orderBy('id')->paginate($filters['per_page'] ?? 10, page: $filters['page'] ?? null);
        $contexts = $this->lineContexts($page->getCollection()->pluck('line'));
        return $page->through(function (SalesOrderFulfillment $row) use ($contexts) {
            $baseQty = (float) $row->pending_base_qty;
            $factor = (float) $row->fulfillment_factor_snapshot;
            if ($factor <= 0) $factor = (float) $row->line->fulfillment_factor_snapshot;
            $original = (float) ($row->item_base_qty ?? $row->fulfillment_qty);
            $salesQty = $factor > 0 ? round($baseQty / $factor, 8)
                : ($row->sales_qty !== null && $original > 0 ? round($baseQty * (float) $row->sales_qty / $original, 8) : null);
            return $contexts[$row->sales_order_line_id] + [
                'id' => (int) $row->id, 'fulfillment_id' => (int) $row->id,
                'pending_base_qty' => $baseQty,
                'pending_sales_qty' => $salesQty,
                'base_unit_id' => $row->base_unit_id ?: $row->line->item_base_unit_id,
                'base_unit' => $row->base_unit_name_snapshot ?: $row->line->item_base_unit_name_snapshot,
                'sales_unit' => $row->sales_unit_name_snapshot ?: $row->line->unit_name_snapshot,
                'fulfillment_factor' => $factor,
                'item' => $row->line->item ? [
                    ...$row->line->item->only(['id', 'item_code', 'item_name', 'spec', 'model', 'unit_id', 'management_scope']),
                    'unit' => $row->line->item->unit,
                ] : null,
            ];
        });
    }

    public function forDocument(Model $document, object $actor): array
    {
        $pairs = $this->sourcePairs($document);
        if (!$pairs) return [];
        $lines = $this->contextLines($this->visibleOrders($actor))
            ->where(function ($query) use ($pairs) {
                foreach ($pairs as $orderId => $items) {
                    $query->orWhere(fn ($q) => $q->where('sales_order_id', $orderId)->whereIn('item_id', array_keys($items)));
                }
            })->get();
        $field = match (true) {
            $document instanceof PurchaseRequest => 'request_item_ids',
            $document instanceof PurchasePlan => 'plan_item_ids',
            default => 'order_item_ids',
        };
        $sources = [];
        foreach ($lines as $line) {
            $matches = $pairs[$line->sales_order_id][$line->item_id];
            $ids = ($matches[0] ?? []) + ($matches[$line->id] ?? []);
            if ($ids) $sources[$line->id] = array_keys($ids);
        }
        return $this->lineContexts($lines->filter(fn ($line) => isset($sources[$line->id])), true)
            ->map(fn ($row, $id) => $row + [$field => $sources[$id]])->values()->all();
    }

    /** 申请尚未保存时沿用来源订单选择器的权限和范围，不能依赖当前页或剩余待采购量。 */
    public function forSalesOrder(int $orderId, object $actor): array
    {
        if (!$this->canSelectSource($actor)) return [];
        $orders = app(PurchaseRequestSalesAllocationService::class)->eligibleOrders($actor)->whereKey($orderId);
        return $this->lineContexts($this->contextLines($orders)->get(), true)->values()->all();
    }

    private function contextLines(Builder $orders): Builder
    {
        return SalesOrderLine::query()->with(['order', 'attachments', 'item'])
            ->whereIn('sales_order_id', $orders->select('id'))->whereNotNull('item_id')
            ->whereNotIn('line_status', self::INACTIVE_LINES)->orderBy('sales_order_id')->orderBy('line_no');
    }

    /**
     * 销售订单 → 物料 → 销售行（0 表示整单归属）→ 本单来源行 ID 集合。
     * 同物料可能分别为不同客户采购，部分到货和拆单必须先按订单明细收窄，再追溯采购来源。
     */
    private function sourcePairs(Model $document): array
    {
        $document->loadMissing('items');
        $lines = $document->items->keyBy('id');
        $order = $document instanceof PurchaseOrder ? $document : null;
        if ($document instanceof PurchaseReceipt) {
            $document->loadMissing(['order', 'items.orderItem']);
            $order = $document->order;
            if (!$order) return [];
            $lines = $lines->filter(fn ($line) => (int) $line->orderItem?->order_id === (int) $order->id
                && (int) $line->orderItem->item_id === (int) $line->item_id)->pluck('orderItem')->keyBy('id');
        }
        if ($lines->isEmpty()) return [];
        $pairs = [];
        $planItems = collect();
        if ($order) {
            $links = SalesOrderPurchaseLink::where('purchase_order_id', $order->id)->where('status', 'active')
                ->whereIn('purchase_order_item_id', $lines->keys())->get();
            foreach ($links as $link) {
                $line = $lines[$link->purchase_order_item_id];
                $pairs[$link->sales_order_id][$line->item_id][0][$line->id] = true;
            }
            $planItems = PurchasePlanItem::whereKey($lines->pluck('plan_item_id')->filter())->get()->keyBy('id');
        }

        $refs = [];
        foreach ($lines as $line) {
            $plan = $planItems->get($line->plan_item_id);
            if ($plan && (int) $plan->item_id !== (int) $line->item_id) continue;
            $requestId = $line->request_id ?: $plan?->request_id;
            $requestItemId = $document instanceof PurchaseRequest ? $line->id : ($line->request_item_id ?: $plan?->request_item_id);
            if ($requestId || $requestItemId) $refs[$line->id] = [$requestId, $requestItemId];
        }
        if (!$refs) return $pairs;
        $withLegacy = app(PurchaseRequestSalesAllocationService::class)->available();
        $requestItemIds = array_filter(array_column($refs, 1));
        $headerIds = array_column(array_filter($refs, fn ($ref) => !$ref[1]), 0);
        $items = PurchaseRequestItem::query()->with(['request' => fn ($q) => $q->withTrashed()])
            ->when($withLegacy, fn ($q) => $q->with('salesAllocations'))
            ->whereIn('item_id', $lines->pluck('item_id'))
            ->where(fn ($q) => $q->whereKey($requestItemIds)->orWhereIn('request_id', $headerIds))
            ->get()->keyBy('id');
        $byMaterial = $items->groupBy(fn ($item) => $item->request_id.':'.$item->item_id);
        foreach ($refs as $lineId => [$requestId, $requestItemId]) {
            $itemId = $lines[$lineId]->item_id;
            $matches = $byMaterial->get($requestId.':'.$itemId);
            $item = $requestItemId ? $items->get($requestItemId) : $matches?->first();
            if (!$item || !$item->request || (int) $item->item_id !== (int) $itemId
                || ($requestId && (int) $requestId !== (int) $item->request_id)) continue;
            $request = $item->request;
            if ($request->source_type === 'sales' && ctype_digit((string) $request->source_id) && (int) $request->source_id > 0) {
                $pairs[(int) $request->source_id][$itemId][0][$lineId] = true;
            }
            // 只有申请头时，相同物料的多条旧分配无法确定属于哪一行，不猜客户。
            if (!$withLegacy || (!$requestItemId && $matches->count() !== 1)) continue;
            foreach ($item->salesAllocations as $link) {
                if ((int) $link->purchase_request_id !== (int) $request->id) continue;
                $pairs[$link->sales_order_id][$itemId][$link->sales_order_item_id][$lineId] = true;
            }
        }
        return $pairs;
    }

    private function visibleOrders(object $actor): Builder
    {
        $query = SalesOrder::query();
        app(SalesOrderVisibilityService::class)->apply($query, $actor);
        return $query;
    }

    private function canSelectSource(object $actor): bool
    {
        $auth = app(AuthContextService::class);
        return $auth->isSuperAdmin($actor)
            || array_intersect(['purchase.request.create', 'purchase.request.edit'], $auth->permissionCodes($actor));
    }

    public function visibleLine(int $lineId, object $actor): SalesOrderLine
    {
        $line = SalesOrderLine::query()->whereIn('sales_order_id', $this->visibleOrders($actor)->select('id'))
            ->whereNotIn('line_status', self::INACTIVE_LINES)->findOrFail($lineId);
        // 文件 URL 不是授权凭证。直连采购订单和旧申请分配都要复核来源行及物料，已撤销的关联不能继续授权。
        $purchase = $line->fulfillments()->where('fulfillment_type', 'purchase')
            ->where('sales_order_id', $line->sales_order_id)->where('item_id', $line->item_id)->exists()
            || PurchaseRequest::withTrashed()->where('source_type', 'sales')->where('source_id', (string) $line->sales_order_id)
                ->whereHas('items', fn ($q) => $q->where('item_id', $line->item_id))->exists()
            || SalesOrderPurchaseLink::join('erp_purchase_order_items as poi', 'poi.id', '=', 'purchase_order_item_id')
                ->whereColumn('poi.order_id', 'erp_sales_order_purchase_links.purchase_order_id')
                ->where('sales_order_id', $line->sales_order_id)->where('poi.item_id', $line->item_id)
                ->where('erp_sales_order_purchase_links.status', 'active')->exists()
            || (app(PurchaseRequestSalesAllocationService::class)->available()
                && PurchaseRequestSalesLink::join('erp_purchase_request_items as pri', 'pri.id', '=', 'purchase_request_item_id')
                    ->whereColumn('pri.request_id', 'erp_purchase_request_sales_links.purchase_request_id')
                    ->where('sales_order_id', $line->sales_order_id)->where('sales_order_item_id', $line->id)
                    ->where('pri.item_id', $line->item_id)->where('erp_purchase_request_sales_links.status', 'active')->exists());
        // 尚未保存的来源订单没有采购关联，只允许具备选择权限且仍可选该单的申请人员预览。
        if (!$purchase && $line->item_id && $this->canSelectSource($actor)) {
            $purchase = app(PurchaseRequestSalesAllocationService::class)->eligibleOrders($actor)->whereKey($line->sales_order_id)->exists();
        }
        abort_unless($purchase, 404, '该销售行未关联采购需求。');
        return $line;
    }

    /** 批量读取版本和物理文件；同一版本在不同销售行上选中的文件可能不同，输出时仍逐行过滤。 */
    private function lineContexts(Collection $lines, bool $customOnly = false): Collection
    {
        $lines = $lines->keyBy('id');
        if ($customOnly) {
            $lines = $lines->filter(fn ($line) => $line->isCustomized()
                || filled($line->customization_description) || filled(data_get($line->configuration_snapshot, 'special_custom_description'))
                || filled(data_get($line->drawing_snapshot, 'confirmed_versions'))
                || $line->attachments->contains(fn ($file) => $file->status === 'active'
                    && (int) $file->sales_order_id === (int) $line->sales_order_id));
        }
        if ($lines->isEmpty()) return collect();
        $versions = $lines->map(fn ($line) => collect((array) data_get($line->drawing_snapshot, 'confirmed_versions', []))
            ->filter(fn ($version) => !empty($version['confirmed_at']) && (int) ($version['request_revision_id'] ?? 0) > 0
                && (int) ($version['revision_id'] ?? 0) > 0 && (int) ($version['customer_id'] ?? 0) === (int) $line->order->customer_id));
        $revisions = TechnicalDrawingRevision::whereKey($versions->flatten(1)->pluck('revision_id')->unique())->get()->keyBy('id');
        $revisionFiles = app(TechnicalDrawingApplicationService::class)->revisionFilesById($revisions);
        return $lines->map(fn ($line) => $this->lineContext($line, $versions[$line->id], $revisions, $revisionFiles));
    }

    private function lineContext(SalesOrderLine $line, Collection $versions, Collection $revisions, array $revisionFiles): array
    {
        $order = $line->order;
        $base = '/api/v1/erp/purchase/sales-context/'.$line->id;
        $attachments = $line->attachments->where('status', 'active')->where('sales_order_id', $order->id)->values()->map(fn ($file) => [
            ...$file->only(['id', 'attachment_type', 'original_name', 'mime_type', 'file_size', 'version_no']),
            'preview_url' => in_array($file->mime_type, self::PREVIEW_TYPES, true) ? $base.'/attachments/'.$file->id.'/preview' : null,
            'download_url' => $base.'/attachments/'.$file->id.'/download',
        ])->all();
        $drawings = $versions->filter(fn ($version) => $revisions->has($version['revision_id']))->map(function ($version) use ($base, $revisions, $revisionFiles) {
            $files = app(TechnicalDrawingApplicationService::class)->presentFiles($revisions->get($version['revision_id']),
                version: $version, revisionFiles: $revisionFiles[$version['revision_id']]);
            if (!$files) return null;
            foreach ($files as &$file) {
                $url = $base.'/drawings/'.$version['request_revision_id'];
                $file['can_download'] = true;
                $file['preview_url'] = in_array($file['mime_type'], self::PREVIEW_TYPES, true) ? $url.'/preview?file_id='.$file['id'] : null;
                $file['download_url'] = $url.'/download?file_id='.$file['id'];
            }
            unset($file);
            return array_intersect_key($version, array_flip(['request_revision_id', 'request_no', 'drawing_no', 'drawing_name', 'version_no', 'confirmed_at']))
                + ['files' => $files, 'file_count' => count($files)];
        })->filter()->values()->all();
        return [
            'sales_order_id' => (int) $order->id, 'sales_order_no' => $order->sales_order_no,
            'customer_name' => $order->customer_name_snapshot ?: $order->customer_name,
            'required_delivery_date' => $order->required_delivery_date,
            'sales_order_line_id' => (int) $line->id, 'line_no' => $line->line_no,
            'item_id' => $line->item_id, 'item_code' => data_get($line->item_snapshot, 'item_code') ?: $line->item?->item_code,
            'item_name' => $line->item_name, 'spec' => data_get($line->item_snapshot, 'spec') ?: $line->item?->spec,
            'product_name' => $line->product_name, 'sku_name' => $line->sku_name,
            'is_customized' => (bool) $line->is_customized,
            'is_special_customized' => (bool) $line->is_special_customized,
            'line_remark' => $line->remark,
            'customization_description' => filled($line->customization_description)
                ? $line->customization_description : data_get($line->configuration_snapshot, 'special_custom_description'),
            'attachments' => $attachments, 'confirmed_drawings' => $drawings,
        ];
    }

    public function fileResponse(array $file, bool $preview)
    {
        if ($preview) abort_unless(in_array($file['mime_type'], self::PREVIEW_TYPES, true), 422, '此格式请下载后查看。');
        $disk = Storage::disk($file['storage_disk']);
        abort_unless($disk->exists($file['storage_path']), 404, '文件不存在。');
        return $disk->response($file['storage_path'], $file['original_name'], [
            'Content-Type' => $file['mime_type'] ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ], $preview ? 'inline' : 'attachment');
    }
}
