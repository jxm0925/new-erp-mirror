<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderFulfillment;
use App\Models\Erp\SalesOrderLog;
use App\Services\Erp\Notification\ErpNotificationService;
use Illuminate\Support\Facades\DB;

final class SalesOrderCancellationApplicationService
{
    /** 撤单各域同步执行；身份回调也保留原调用位置，避免重排认证令牌锁。 */
    public function cancel(int $id, array $payload, \Closure $operatorName, \Closure $resolveActor, \Closure $authorize): SalesOrder
    {
        return DB::transaction(function () use ($id, $payload, $operatorName, $resolveActor, $authorize) {
            $order = SalesOrder::with(['lines', 'fulfillments'])->lockForUpdate()->findOrFail($id);
            $authorize($order);
            abort_if($order->order_status === 'cancelled', 422, '订单已经取消，不能重复取消');
            abort_if(isset($payload['expected_version']) && (int) $payload['expected_version'] !== (int) $order->business_version, 409, '订单已变化，请刷新后取消。');
            abort_if(SalesOrderFulfillmentPolicy::hasShipmentFacts($order), 422, '已有发货事实，请先处理发货逆向流程。');
            app(\App\Services\Erp\SalesShipmentApplicationService::class)->cancelEmptyDraftsForOrder($order, $operatorName(), '随销售订单取消：'.$payload['reason']);
            abort_if($order->shipments()->where('shipment_status', '<>', 'cancelled')->exists(), 422, '已有实物或发货作业，请先处理发货逆向流程。');
            $actor = $resolveActor();
            abort_unless($actor, 401, '请先登录 ERP');

            $beforeStatus = $order->order_status;
            app(\App\Services\Erp\SalesCancellationService::class)->request($order, $payload, $operatorName());
            $order->update([
                'order_status' => 'cancelled',
                'fulfillment_status' => 'cancelled',
                'cancel_reason' => $payload['reason'],
                'cancelled_at' => now(),
                'cancelled_by' => $operatorName(),
                'business_version' => (int) $order->business_version + 1,
                'inventory_lock_status' => 'released',
            ]);
            foreach ($order->lines as $line) $line->update(['cancelled_qty' => max(0, (float) $line->order_qty - (float) $line->shipped_qty)]);
            app(InventoryReservationService::class)->releaseForSalesOrder($order, '订单取消：'.$payload['reason']);
            SalesOrderFulfillment::where('sales_order_id', $order->id)->whereIn('demand_status', ['pending', 'confirmed'])
                ->update(['demand_status' => 'cancelled', 'production_requirement_status' => 'cancelled']);
            SalesOrderFulfillment::where('sales_order_id', $order->id)->where('reservation_status', 'awaiting_purchase')->update(['reservation_status' => 'cancelled']);
            // 未开工的工单跟着取消；已开工的留给生产主管处理（工单动态里会记一笔）。
            $workOrders = app(\App\Services\Erp\Manufacturing\WorkOrderService::class)->cancelForSalesOrder($order, '订单取消：'.$payload['reason'], $actor);
            app(ErpNotificationService::class)->resolveByBusiness('sales_order', (int) $order->id, ['production_order_confirm']);
            $this->log($order->id, null, 'cancel', $beforeStatus, 'cancelled', '取消销售订单：'.$payload['reason']
                .($workOrders['cancelled'] ? '；已取消工单 '.implode('、', $workOrders['cancelled']) : '')
                .($workOrders['kept'] ? '；工单 '.implode('、', $workOrders['kept']).' 已暂停，待生产主管处置' : ''));

            return $order->fresh(['lines', 'fulfillments']);
        });
    }

    private function log(int $orderId, ?int $lineId, string $action, ?string $before, ?string $after, string $content, array $payload = []): void
    {
        SalesOrderLog::create([
            'sales_order_id' => $orderId,
            'sales_order_line_id' => $lineId,
            'action' => $action,
            'before_status' => $before,
            'after_status' => $after,
            'payload' => $payload,
            'operator' => 'system',
            'content' => $content,
        ]);
    }
}
