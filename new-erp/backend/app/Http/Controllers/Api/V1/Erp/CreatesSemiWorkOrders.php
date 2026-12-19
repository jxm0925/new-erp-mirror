<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Models\Erp\MfgWorkOrder;
use App\Services\Erp\Manufacturing\WorkOrderDrawingService;
use App\Services\Erp\Manufacturing\WorkOrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** PC 工单和车间任务共用同一 multipart 协议，任务入口固定到 URL 对应的工单工序。 */
trait CreatesSemiWorkOrders
{
    private function orderDrawings(Request $request): array
    {
        $files = array_merge(Arr::wrap($request->file('drawings')), Arr::wrap($request->file('drawing_file')));
        return $files ? app(WorkOrderDrawingService::class)->storeUploadedFiles($request, $files) : [];
    }

    private function createSemiOrderFromRequest(Request $request, int $parentId, object $user, bool $canManage, ?int $taskId = null): MfgWorkOrder
    {
        $data = $request->validate([
            'component_item_id' => 'required|integer|min:1', 'qty' => 'nullable|numeric|min:0.0001|max:100000|decimal:0,4',
            'operation_id' => 'nullable|integer|min:1', 'material_id' => 'nullable|integer|min:1',
            'routing_id' => 'nullable|integer|min:1', 'remark' => 'nullable|string|max:500',
        ]);
        return app(WorkOrderService::class)->createForParent(
            $parentId, (int) $data['component_item_id'], $data['qty'] ?? null, $user,
            $taskId ?? $data['operation_id'] ?? null, $data['material_id'] ?? null, $this->orderDrawings($request),
            $data['routing_id'] ?? null, $data['remark'] ?? null, $canManage,
        );
    }
}
