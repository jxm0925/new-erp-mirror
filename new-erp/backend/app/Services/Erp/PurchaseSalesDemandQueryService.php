<?php

namespace App\Services\Erp;

use App\Models\Erp\{PurchasePlanItem, PurchaseRequest, PurchaseRequestItem, SalesOrder, SalesOrderFulfillment, SalesOrderLine, TechnicalDrawingRevision};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** 采购端只读投影；不改变销售履约、采购来源或客户已确认的图纸版本。 */
final class PurchaseSalesDemandQueryService
{
    public const VIEW_PERMISSIONS = ['purchase.request.view', 'purchase.request.create', 'purchase.order.view'];
    private const PREVIEW_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'];

    public function demands(object $actor, array $filters)
    {
        $query = SalesOrderFulfillment::query()->with(['order', 'line.attachments', 'line.item.unit.standardUnit'])
            ->where('fulfillment_type', 'purchase')->where('demand_status', 'confirmed')
            ->where('reservation_status', 'awaiting_purchase')->where('fulfillment_qty', '>', 0)
            ->whereIn('sales_order_id', app(PurchaseRequestSalesAllocationService::class)->eligibleOrders($actor)->select('id'))
            ->whereHas('line', fn ($q) => $q->whereNotIn('line_status', ['removed', 'cancelled', 'replaced']));
        if (!empty($filters['fulfillment_id'])) $query->whereKey($filters['fulfillment_id']);
        if (!empty($filters['special_custom_only'])) $query->whereHas('line', fn ($q) => $q->where('is_special_customized', true));
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') $query->where(function ($q) use ($keyword) {
            $like = '%'.$keyword.'%';
            $q->whereHas('order', fn ($order) => $order->where('sales_order_no', 'like', $like)->orWhere('customer_name', 'like', $like))
                ->orWhereHas('line', fn ($line) => $line->where('product_name', 'like', $like)->orWhere('sku_name', 'like', $like)
                    ->orWhere('customization_description', 'like', $like))
                ->orWhereHas('item', fn ($item) => $item->where('item_code', 'like', $like)->orWhere('item_name', 'like', $like)->orWhere('spec', 'like', $like));
        });
        return $query->orderBy('id')->paginate($filters['per_page'] ?? 10)->through(function (SalesOrderFulfillment $row) {
            $baseQty = (float) ($row->item_base_qty ?? $row->fulfillment_qty);
            $factor = (float) ($row->fulfillment_factor_snapshot ?: $row->line->fulfillment_factor_snapshot);
            return $this->lineContext($row->line, $row->order) + [
                'id' => (int) $row->id, 'fulfillment_id' => (int) $row->id,
                'pending_base_qty' => $baseQty,
                'pending_sales_qty' => $row->sales_qty !== null ? (float) $row->sales_qty : ($factor > 0 ? round($baseQty / $factor, 8) : null),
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
        $orders = $this->visibleOrders($actor)->whereKey(array_keys($pairs))->get()->keyBy('id');
        return SalesOrderLine::query()->with(['attachments', 'item'])->where('is_special_customized', true)
            ->whereNotIn('line_status', ['removed', 'cancelled', 'replaced'])
            ->where(function ($query) use ($pairs, $orders) {
                foreach ($pairs as $orderId => $itemIds) {
                    if ($orders->has($orderId)) $query->orWhere(fn ($q) => $q->where('sales_order_id', $orderId)->whereIn('item_id', $itemIds));
                }
            })->whereIn('sales_order_id', $orders->keys())->orderBy('sales_order_id')->orderBy('line_no')->get()
            ->map(fn ($line) => $this->lineContext($line, $orders->get($line->sales_order_id)))->all();
    }

    /** 按本单实际物料追溯来源申请，避免供应商拆单后带出另一供应商的定制资料。 */
    private function sourcePairs(Model $document): array
    {
        $document->loadMissing('items');
        $pairs = [];
        $add = static function ($source, array $itemIds) use (&$pairs) {
            if ($source && $source->source_type === 'sales' && (int) $source->source_id > 0) {
                $id = (int) $source->source_id;
                $pairs[$id] = array_values(array_unique(array_merge($pairs[$id] ?? [], $itemIds)));
            }
        };
        $add($document, $document->items->pluck('item_id')->all());
        if ($document instanceof PurchaseRequest) return $pairs;
        $planItems = PurchasePlanItem::query()->whereIn('id', $document->items->pluck('plan_item_id')->filter())->get()->keyBy('id');
        $requestItems = PurchaseRequestItem::query()->whereIn('id', $document->items->pluck('request_item_id')
            ->merge($planItems->pluck('request_item_id'))->filter())->get()->keyBy('id');
        $byRequest = [];
        foreach ($document->items as $line) {
            $planItem = $planItems->get($line->plan_item_id);
            $requestId = $line->request_id ?: $planItem?->request_id
                ?: $requestItems->get($line->request_item_id ?: $planItem?->request_item_id)?->request_id;
            if ($requestId) $byRequest[$requestId][] = (int) $line->item_id;
        }
        foreach (PurchaseRequest::withTrashed()->whereKey(array_keys($byRequest))->get() as $request) $add($request, $byRequest[$request->id]);
        return $pairs;
    }

    private function visibleOrders(object $actor): Builder
    {
        $query = SalesOrder::query();
        app(SalesOrderVisibilityService::class)->apply($query, $actor);
        return $query;
    }

    public function visibleLine(int $lineId, object $actor): SalesOrderLine
    {
        $line = SalesOrderLine::query()->whereIn('sales_order_id', $this->visibleOrders($actor)->select('id'))->findOrFail($lineId);
        // 文件 URL 不是授权凭证，每次读取都核对该行确实已进入采购业务。
        $purchase = $line->fulfillments()->where('fulfillment_type', 'purchase')->exists()
            || PurchaseRequest::withTrashed()->where('source_type', 'sales')->where('source_id', $line->sales_order_id)
                ->whereHas('items', fn ($q) => $q->where('item_id', $line->item_id))->exists();
        abort_unless($purchase, 404, '该销售行未关联采购需求。');
        return $line;
    }

    private function lineContext(SalesOrderLine $line, SalesOrder $order): array
    {
        $base = '/api/v1/erp/purchase/sales-context/'.$line->id;
        $attachments = $line->attachments->where('status', 'active')->where('sales_order_id', $order->id)->values()->map(fn ($file) => [
            ...$file->only(['id', 'attachment_type', 'original_name', 'mime_type', 'file_size', 'version_no']),
            'preview_url' => in_array($file->mime_type, self::PREVIEW_TYPES, true) ? $base.'/attachments/'.$file->id.'/preview' : null,
            'download_url' => $base.'/attachments/'.$file->id.'/download',
        ])->all();
        $versions = collect((array) data_get($line->drawing_snapshot, 'confirmed_versions', []))
            ->filter(fn ($version) => !empty($version['confirmed_at']) && (int) ($version['request_revision_id'] ?? 0) > 0 && (int) ($version['revision_id'] ?? 0) > 0
                && (int) ($version['customer_id'] ?? 0) === (int) $order->customer_id);
        $revisions = TechnicalDrawingRevision::whereKey($versions->pluck('revision_id'))->get()->keyBy('id');
        $drawings = $versions->filter(fn ($version) => $revisions->has($version['revision_id']))->map(function ($version) use ($base, $revisions) {
            $files = app(TechnicalDrawingApplicationService::class)->presentFiles($revisions->get($version['revision_id']), version: $version);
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
            'is_special_customized' => (bool) $line->is_special_customized,
            'customization_description' => $line->customization_description ?: data_get($line->configuration_snapshot, 'special_custom_description'),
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
