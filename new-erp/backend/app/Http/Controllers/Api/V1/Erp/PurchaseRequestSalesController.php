<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesErpPermissions;
use App\Services\Erp\PurchaseRequestSalesAllocationService;
use App\Services\Erp\PurchaseRequestProductionSourceService;
use App\Services\Erp\PurchaseSalesDemandQueryService;
use App\Services\Erp\TechnicalDrawingApplicationService;
use App\Models\Erp\TechnicalDrawingRevision;
use Illuminate\Http\Request;

class PurchaseRequestSalesController extends Controller
{
    use AuthorizesErpPermissions;

    public function demands(Request $request, PurchaseSalesDemandQueryService $service)
    {
        $actor = $this->erpAuthorize($request, PurchaseSalesDemandQueryService::VIEW_PERMISSIONS);
        $data = $request->validate(['keyword' => 'nullable|string|max:160', 'special_custom_only' => 'nullable|boolean',
            'sales_order_id' => 'nullable|integer|min:1', 'include_covered' => 'nullable|boolean',
            'fulfillment_ids' => 'sometimes|array|min:1|max:100', 'fulfillment_ids.*' => 'required|integer|min:1|distinct',
            'fulfillment_id' => 'nullable|integer|min:1', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
        $page = $service->demands($actor, $data);
        if (empty($data['sales_order_id'])) return response()->json($page);
        return response()->json($page->toArray() + [
            'sales_custom_context' => $service->forSalesOrder((int) $data['sales_order_id'], $actor),
        ]);
    }

    public function attachment(Request $request, int $lineId, int $attachmentId, string $action, PurchaseSalesDemandQueryService $service)
    {
        $actor = $this->erpAuthorize($request, PurchaseSalesDemandQueryService::FILE_PERMISSIONS);
        $line = $service->visibleLine($lineId, $actor);
        $file = $line->attachments()->where('sales_order_id', $line->sales_order_id)->where('status', 'active')->findOrFail($attachmentId);
        return $service->fileResponse($file->only(['storage_disk', 'storage_path', 'original_name', 'mime_type']), $action === 'preview');
    }

    public function drawing(Request $request, int $lineId, int $requestRevisionId, string $action, PurchaseSalesDemandQueryService $service)
    {
        $actor = $this->erpAuthorize($request, PurchaseSalesDemandQueryService::FILE_PERMISSIONS);
        $line = $service->visibleLine($lineId, $actor);
        $version = collect((array) data_get($line->drawing_snapshot, 'confirmed_versions', []))
            ->first(fn ($row) => (int) ($row['request_revision_id'] ?? 0) === $requestRevisionId
                && !empty($row['confirmed_at']) && (int) ($row['customer_id'] ?? 0) === (int) $line->order->customer_id);
        abort_unless($version, 404, '该销售行未关联此客户确认版本。');
        $params = $request->validate(['file_id' => 'nullable|integer|min:0']);
        $revision = TechnicalDrawingRevision::findOrFail((int) $version['revision_id']);
        $file = app(TechnicalDrawingApplicationService::class)->revisionFile($revision, isset($params['file_id']) ? (int) $params['file_id'] : null, $version);
        return $service->fileResponse($file, $action === 'preview');
    }

    public function workOrderCandidates(Request $request, PurchaseRequestProductionSourceService $service)
    {
        $actor = $this->erpAuthorize($request, ['purchase.request.create', 'purchase.request.edit']);
        $data = $request->validate(['keyword' => 'nullable|string|max:160', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100', 'ids' => 'nullable|array|max:100', 'ids.*' => 'integer|min:1']);
        $query = $service->eligibleWorkOrders($actor);
        if (!empty($data['ids'])) $query->whereIn('id', $data['ids']);
        $keyword = trim((string) ($data['keyword'] ?? ''));
        if ($keyword !== '') $query->where(fn ($search) => $search->where('work_order_no', 'like', '%'.$keyword.'%')->orWhere('item_name', 'like', '%'.$keyword.'%'));
        return response()->json($query->latest('id')->paginate($data['per_page'] ?? 10)->through(fn ($order) => [
            'id' => $order->id, 'work_order_no' => $order->work_order_no, 'item_name' => $order->item_name,
            'product_name' => $order->product_name, 'status' => $order->status,
        ]));
    }

    public function candidates(Request $request, PurchaseRequestSalesAllocationService $service)
    {
        $actor = $this->erpAuthorize($request, ['purchase.request.create', 'purchase.request.edit']);
        $data = $request->validate(['keyword' => 'nullable|string|max:160', 'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100', 'ids' => 'nullable|array|max:100', 'ids.*' => 'integer|min:1']);
        $orders = $service->eligibleOrders($actor);
        if (!empty($data['ids'])) $orders->whereIn('id', $data['ids']);
        $keyword = trim((string) ($data['keyword'] ?? ''));
        if ($keyword !== '') $orders->where(fn ($query) => $query->where('sales_order_no', 'like', '%'.$keyword.'%')
            ->orWhere('customer_name', 'like', '%'.$keyword.'%'));
        return response()->json($orders->latest('id')->paginate($data['per_page'] ?? 10)->through(fn ($order) => [
            'id' => $order->id, 'sales_order_no' => $order->sales_order_no, 'customer_name' => $order->customer_name,
        ]));
    }
}
