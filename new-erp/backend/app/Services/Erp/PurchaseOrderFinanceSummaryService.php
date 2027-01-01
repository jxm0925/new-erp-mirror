<?php

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use App\Domain\Finance\FinanceConstants;
use App\Models\Erp\FinanceAllocation;
use App\Models\Erp\FinanceInvoiceAllocation;
use App\Models\Erp\PurchaseOrder;
use App\Models\Erp\PurchaseReturn;
use App\Models\Erp\PurchaseSettlementSource;
use Illuminate\Validation\ValidationException;

/**
 * Read-only financial projection for a purchase order.
 *
 * It deliberately aggregates settlement sources rather than deriving any
 * payable fact from the purchase order itself. Payment and allocation remain
 * exclusively in Finance Core.
 */
class PurchaseOrderFinanceSummaryService
{
    public function forOrder(PurchaseOrder|int $order): array
    {
        $order = $order instanceof PurchaseOrder
            ? $order
            : PurchaseOrder::query()->findOrFail($order);

        $sources = PurchaseSettlementSource::query()
            ->where('purchase_order_id', $order->id)
            ->get();

        $currency = $order->currency ?: 'CNY';
        if ($sources->contains(fn ($source) => $source->currency !== $currency)) {
            throw ValidationException::withMessages(['currency' => '结算来源与采购订单币种不一致，请先核对原单。']);
        }
        $sum = fn (string $field): string => $this->sum($sources->pluck($field)->all());
        $confirmedReceiptAmount = $sum('original_amount');
        $eligibleAmount = $sum('eligible_amount');
        $qualityFrozenAmount = $sum('frozen_amount');
        $returnOffsetAmount = $sum('ap_offset_amount');
        $paidAmount = $sum('allocated_amount');
        $currentPayableAmount = $sources->reduce(fn (string $total, PurchaseSettlementSource $source): string => Money::add($total, Money::maxZero(Money::sub(Money::settle((string) $source->eligible_amount), Money::settle((string) $source->ap_offset_amount)))), '0.0000');
        $unpaidAmount = $sources->reduce(fn (string $total, PurchaseSettlementSource $source): string => Money::add($total, Money::maxZero(Money::sub(Money::maxZero(Money::sub(Money::settle((string) $source->eligible_amount), Money::settle((string) $source->ap_offset_amount))), Money::settle((string) $source->allocated_amount)))), '0.0000');
        $invoiceMatchedAmount = $sum('invoice_matched_amount');
        $invoiceUnmatchedAmount = $sum('invoice_unmatched_amount');
        $sourceIds = $sources->pluck('id')->map(fn ($id) => (int) $id)->all();
        $receiptIds = $sources->pluck('source_receipt_id')->map(fn ($id) => (int) $id)->all();
        $pendingRefundAmount = $this->pendingRefundAmount($receiptIds, $currency);
        $prepaymentAppliedAmount = $this->prepaymentAppliedAmount($sourceIds);
        $redInvoiceAmount = $this->redInvoiceAmount($sourceIds);

        return [
            'currency' => $currency,
            'contract_amount' => Money::settle((string) ($order->amount_incl_tax ?? $order->total_amount ?? 0)),
            'confirmed_receipt_amount' => $confirmedReceiptAmount,
            'eligible_amount' => $eligibleAmount,
            'quality_frozen_amount' => $qualityFrozenAmount,
            'current_payable_amount' => $currentPayableAmount,
            'return_offset_amount' => $returnOffsetAmount,
            'paid_amount' => $paidAmount,
            'unpaid_amount' => $unpaidAmount,
            'prepayment_applied_amount' => $prepaymentAppliedAmount,
            'pending_refund_amount' => $pendingRefundAmount,
            'invoice_matched_amount' => $invoiceMatchedAmount,
            'red_invoice_amount' => $redInvoiceAmount,
            'net_received_invoice_amount' => $invoiceMatchedAmount,
            'invoice_unmatched_amount' => $invoiceUnmatchedAmount,
            'fulfillment_status' => $this->fulfillmentStatus($order),
            'payment_status' => $this->paymentStatus($eligibleAmount, $unpaidAmount, $paidAmount),
            'invoice_status' => $this->invoiceStatus($eligibleAmount, $invoiceUnmatchedAmount),
            'financial_settlement_status' => $this->financialSettlementStatus($order, $qualityFrozenAmount, $unpaidAmount, $invoiceUnmatchedAmount, $pendingRefundAmount),
            'source_count' => $sources->count(),
        ];
    }

    private function sum(array $amounts): string
    {
        return array_reduce($amounts, fn (string $total, mixed $amount): string => Money::add($total, Money::settle((string) $amount)), '0.0000');
    }

    private function fulfillmentStatus(PurchaseOrder $order): string
    {
        return match ($order->receipt_status) {
            'received' => 'completed',
            'partial' => 'partial',
            default => 'pending',
        };
    }

    private function paymentStatus(string $eligible, string $unpaid, string $paid): string
    {
        if (Money::compare($eligible, '0') <= 0) return 'not_due';
        if (Money::compare($unpaid, '0') <= 0) return Money::compare($paid, '0') > 0 ? 'paid' : 'offset';
        return Money::compare($paid, '0') > 0 ? 'partial' : 'unpaid';
    }

    private function invoiceStatus(string $eligible, string $unmatched): string
    {
        if (Money::compare($eligible, '0') <= 0) return 'not_required';
        return Money::compare($unmatched, '0') <= 0 ? 'matched' : 'unmatched';
    }

    private function financialSettlementStatus(PurchaseOrder $order, string $frozen, string $unpaid, string $unreceivedInvoice, string $pendingRefund): string
    {
        if ($this->fulfillmentStatus($order) !== 'completed') return 'pending_fulfillment';
        if (Money::compare($frozen, '0') > 0) return 'quality_frozen';
        if (Money::compare($pendingRefund, '0') > 0) return 'pending_refund';
        if (Money::compare($unpaid, '0') > 0) return 'pending_payment';
        if (Money::compare($unreceivedInvoice, '0') > 0) return 'pending_invoice';
        return 'settled';
    }

    private function pendingRefundAmount(array $receiptIds, string $currency): string
    {
        if ($receiptIds === []) return '0.0000';
        return Money::settle((string) PurchaseReturn::query()
            ->whereIn('source_receipt_id', $receiptIds)
            ->whereRaw("COALESCE(NULLIF(currency_snapshot, ''), 'CNY') = ?", [$currency])
            ->where('settlement_effect_type', FinanceConstants::PURCHASE_EFFECT_SUPPLIER_REFUND)
            ->where('return_status', 'completed')
            ->sum('settlement_amount'));
    }

    private function prepaymentAppliedAmount(array $sourceIds): string
    {
        if ($sourceIds === []) return '0.0000';
        // 订单先合计未取分金额再取分，应付列表仍按各来源分别取分。
        return Money::settle($this->prepaymentsBySource($sourceIds)->reduce(fn (string $sum, $amount): string => Money::add($sum, (string) $amount), '0.0000'));
    }

    /** 按结算来源批量读取已使用预付款，返回未取分金额供不同投影保持各自的聚合顺序。 */
    public function prepaymentsBySource(array $sourceIds): \Illuminate\Support\Collection
    {
        if ($sourceIds === []) return collect();
        return FinanceAllocation::query()
            ->join('erp_finance_cash_documents as documents', 'documents.id', '=', 'erp_finance_allocations.cash_document_id')
            ->join('erp_purchase_settlement_sources as sources', 'sources.id', '=', 'erp_finance_allocations.source_document_id')
            ->where('erp_finance_allocations.source_business_type', FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE)
            ->where('erp_finance_allocations.status', FinanceConstants::ALLOCATION_ACTIVE)
            ->where('documents.direction', FinanceConstants::DIRECTION_PAYMENT)
            ->where('documents.status', FinanceConstants::STATUS_CONFIRMED)
            ->whereColumn('documents.currency', 'sources.currency')
            ->whereIn('erp_finance_allocations.source_document_id', $sourceIds)
            ->whereColumn('documents.business_date', '<', 'sources.business_date')
            ->groupBy('erp_finance_allocations.source_document_id')
            ->selectRaw('erp_finance_allocations.source_document_id, SUM(erp_finance_allocations.allocated_amount) AS amount')
            ->pluck('amount', 'erp_finance_allocations.source_document_id');
    }

    private function redInvoiceAmount(array $sourceIds): string
    {
        if ($sourceIds === []) return '0.0000';
        $signed = FinanceInvoiceAllocation::query()
            ->where('source_business_type', FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE)
            ->where('status', FinanceConstants::ALLOCATION_ACTIVE)
            ->whereIn('source_document_id', $sourceIds)
            ->whereHas('invoice', fn ($query) => $query->where('status', FinanceConstants::STATUS_RED))
            ->sum('allocated_amount');
        return Money::maxZero(Money::negate((string) $signed));
    }
}
