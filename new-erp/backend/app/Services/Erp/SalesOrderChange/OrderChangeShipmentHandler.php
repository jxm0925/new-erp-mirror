<?php

namespace App\Services\Erp\SalesOrderChange;

use App\Models\Erp\SalesOrder;
use App\Services\Erp\SalesShipmentApplicationService;

final class OrderChangeShipmentHandler
{
    public function cancelResetLines(SalesOrder $order, OrderChangeExecutionPlan $plan, string $operator, ?object $actor): void
    {
        if ($plan->resetLineIds) app(SalesShipmentApplicationService::class)->cancelForOrderChange($order, $operator, $actor, $plan->resetLineIds);
    }

    public function syncReceiver(SalesOrder $order, string $operator): void
    {
        app(SalesShipmentApplicationService::class)->syncReceiverForOrderChange($order, $operator);
    }
}
