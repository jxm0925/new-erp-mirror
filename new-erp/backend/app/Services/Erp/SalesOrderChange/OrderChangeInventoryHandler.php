<?php

namespace App\Services\Erp\SalesOrderChange;

use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderFulfillment;
use App\Services\Erp\InventoryReservationService;

final class OrderChangeInventoryHandler
{
    public function __construct(private readonly InventoryReservationService $reservations) {}

    public function releaseResetLines(SalesOrder $order, OrderChangeExecutionPlan $plan): void
    {
        if ($plan->resetLineIds) {
            $this->reservations->releaseForSalesOrder($order, '订单商品变更，释放该行旧库存预留。', $plan->resetLineIds);
            SalesOrderFulfillment::where('sales_order_id', $order->id)->whereIn('sales_order_line_id', $plan->resetLineIds)
                ->whereIn('demand_status', ['pending', 'confirmed'])->update(['demand_status' => 'superseded', 'reservation_status' => 'superseded', 'production_requirement_status' => 'superseded']);
        }
    }
}
