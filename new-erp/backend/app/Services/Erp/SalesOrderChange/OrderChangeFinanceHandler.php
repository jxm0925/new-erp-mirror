<?php

namespace App\Services\Erp\SalesOrderChange;

use App\Models\Erp\SalesOrder;
use App\Services\Erp\SalesOrderAmountService;

final class OrderChangeFinanceHandler
{
    public function __construct(private readonly SalesOrderAmountService $amounts) {}

    public function refresh(SalesOrder $order, OrderChangeExecutionPlan $plan): void
    {
        $this->amounts->refresh($order);
        if (in_array('funding_policy_id', $plan->changedHeaders, true)) {
            // 换付款条件后按变更后的应收重新冻结，资金门禁以新条件计算。
            $fresh = $order->fresh();
            $receivable = (string) ($fresh->final_receivable_amount ?: $fresh->total_amount);
            $snapshot = array_replace((array) $fresh->funding_policy_snapshot, ['receivable_amount' => $receivable, 'frozen_at' => now()->toISOString()]);
            $order->update(['funding_policy_snapshot' => $snapshot, 'payment_terms_snapshot' => $snapshot]);
        }
    }
}
