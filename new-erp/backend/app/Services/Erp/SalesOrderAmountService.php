<?php

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use App\Models\Erp\SalesOrder;
use App\Models\Erp\SalesOrderLine;

class SalesOrderAmountService
{
    public function refresh(SalesOrder $order): SalesOrder
    {
        // 短交关闭后应收已按实发金额定格，不能再按订单行全额回算。
        if ($order->short_closed_at) return $order->fresh();
        $totals = SalesOrderLine::query()
            ->where('sales_order_id', $order->id)
            ->where('line_status', '!=', 'removed')
            ->selectRaw("COALESCE(SUM(CASE WHEN line_type = 'deduction' THEN 0 ELSE order_qty END), 0) AS qty, COALESCE(SUM(COALESCE(amount_incl_tax, amount)), 0) AS amount")
            ->first();

        $order->update(['total_qty' => (float) $totals->qty] + $this->receivableFields($order, (string) $totals->amount));

        return $order->fresh();
    }

    /** 改单试算与正式刷新共用结算精度，并同步冻结条款中优先读取的应收。 */
    public function receivableFields(SalesOrder $order, string $goodsAmount): array
    {
        $receivable = Money::settle(Money::add($goodsAmount, (string) ($order->freight_amount ?? 0)));
        $updates = [
            'total_amount' => $receivable,
            'final_receivable_amount' => $receivable,
            // 本币金额 = 应收 × 订单业务汇率（本币订单汇率为 1），供财务汇总和分析按本币口径统计。
            'base_total_amount' => Money::settle(bcmul($receivable, (string) ($order->business_exchange_rate ?: 1), 12)),
        ];
        foreach (['funding_policy_snapshot', 'payment_terms_snapshot'] as $field) {
            $snapshot = $order->getAttribute($field);
            if (is_array($snapshot) && array_key_exists('receivable_amount', $snapshot)) {
                $updates[$field] = array_replace($snapshot, ['receivable_amount' => $receivable]);
            }
        }
        return $updates;
    }
}
