<?php

namespace App\Services\Erp;

use App\Models\Erp\SalesOrder;
use App\Domain\Finance\Money;
use App\Models\Erp\SalesReturn;

/**
 * 订单完结：已生产确认、实物全部发出（或无需发货）、收齐净应收或平台已确认全款且无未结退货时自动“已完成”（order_status=closed）；
 * 之后发生退货、退款等使条件不再满足时自动回到“已确认”，以便继续换货发货或收退款。
 */
final class SalesOrderCompletionService
{
    private const OPEN_RETURN_STATUSES = ['pending_receipt', 'partial_received', 'received'];

    /** 模型由调用方加锁并保持最新；按 ID 调用时自行锁读。 */
    public function refresh(SalesOrder|int|null $order): void
    {
        if ($order === null) return;
        $order = $order instanceof SalesOrder ? $order : SalesOrder::query()->lockForUpdate()->find($order);
        if (! $order || ! in_array($order->order_status, ['confirmed', 'closed'], true)) return;
        if ($order->isLegacyHistory()) return;
        $delivered = $order->production_confirm_status === 'confirmed'
            && in_array($order->shipment_status, ['shipped', 'not_required'], true)
            && $order->change_status !== 'processing';
        // 账期订单可在欠款时交付，发货放行投影无法证明收齐尾款。
        $funding = $delivered ? app(SalesOrderFundingGateService::class)->status($order) : null;
        $done = !empty($funding['full_payment_settled'])
            && SalesReturn::query()->where('sales_order_id', $order->id)->whereIn('return_status', self::OPEN_RETURN_STATUSES)
                ->orderBy('id')->lockForUpdate()->first(['id']) === null
            && ! $this->hasPendingReturnRefund($order, $funding);
        $target = $done ? 'closed' : 'confirmed';
        if ($order->order_status !== $target) $order->update(['order_status' => $target]);
    }

    /** 退货退款冲减应收后，客户多付的部分须由财务退款核销完毕，订单才算完结。 */
    private function hasPendingReturnRefund(SalesOrder $order, array $funding): bool
    {
        // 短交关闭后已收可能超过新应收，同样须财务退款核销完毕才算完结。
        if (! $order->short_closed_at && Money::compare($funding['return_credit_amount'], '0') <= 0) return false;
        return Money::compare($funding['available_prepayment_amount'], '0') > 0;
    }
}
