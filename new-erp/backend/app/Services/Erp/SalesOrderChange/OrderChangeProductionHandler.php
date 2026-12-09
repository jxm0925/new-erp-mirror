<?php

namespace App\Services\Erp\SalesOrderChange;

use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderChange;

final class OrderChangeProductionHandler
{
    public function reduceQuantities(SalesOrder $order, OrderChangeExecutionPlan $plan, ?object $actor): void
    {
        foreach ($plan->quantityReductions as $diff) {
            $line = $order->lines->firstWhere('id', (int) $diff['line_id']);
            if ($line && $line->line_type === 'physical') app(\App\Services\Erp\Manufacturing\WorkOrderService::class)->reduceSelectedSalesQuantity(
                $order, $line, (float) $diff['after'], $plan->productionSelection['selections'], $actor, $plan->productionSelection['quantity_adjustments']);
        }
    }

    public function cancelSelectedWork(SalesOrder $order, OrderChangeExecutionPlan $plan, SalesOrderChange $change, ?object $actor): void
    {
        if ($plan->resetLineIds || $plan->productionSelection['unit_ids']) app(\App\Services\Erp\Manufacturing\WorkOrderService::class)->cancelForSalesOrder(
            $order, '订单商品变更，处理本次指定编号', $actor,
            array_values(array_unique([...$plan->resetLineIds, ...array_column($plan->productionSelection['selections'], 'line_id')])),
            (int) $change->id, $plan->appliedAt, $plan->productionSelection['selections'], $plan->productionSelection['unnumbered_work_order_ids']);
    }
}
