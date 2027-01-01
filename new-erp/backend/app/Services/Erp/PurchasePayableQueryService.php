<?php

namespace App\Services\Erp;

use App\Domain\Finance\FinanceConstants;
use App\Domain\Finance\Money;
use App\Models\Erp\FinanceAllocation;
use App\Models\Erp\FinanceCashDocument;
use App\Models\Erp\FinanceInvoiceAllocation;
use App\Models\Erp\PurchaseReturn;
use App\Models\Erp\PurchaseReturnItem;
use App\Models\Erp\PurchaseSettlementSource;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read model for purchasing settlement facts in each original currency.
 *
 * It deliberately reads PurchaseSettlementSource instead of reconstructing
 * payable figures from receipt screens.  A receipt, a quality hold, a return,
 * a payment allocation and an invoice allocation are different facts; the
 * settlement source is the only place where their current settlement effect
 * is frozen together.
 */
class PurchasePayableQueryService
{
    public function payables(array $filters, int $perPage): array
    {
        $query = $this->baseSourceQuery($filters);
        $summary = $this->sourceSummary(clone $query);
        $page = $query->with('supplier:id,supplier_code,supplier_name')->latest('business_date')->latest('id')->paginate($perPage);
        $page->getCollection()->load('receiptItem.item');

        $sourceExtras = $this->sourceExtras($page->getCollection());
        $allocated = FinanceAllocation::query()->selectRaw('COALESCE(SUM(allocated_amount), 0)')
            ->whereColumn('cash_document_id', 'erp_finance_cash_documents.id')
            ->where('status', FinanceConstants::ALLOCATION_ACTIVE);
        $prepaidSuppliers = FinanceCashDocument::query()
            ->where('direction', FinanceConstants::DIRECTION_PAYMENT)
            ->where('party_type', 'supplier')->where('status', FinanceConstants::STATUS_CONFIRMED)
            ->whereIn('party_id', $page->getCollection()->pluck('supplier_id')->unique())
            ->where('amount', '>', $allocated)->distinct()->get(['party_id', 'currency'])
            ->keyBy(fn ($doc) => $doc->party_id.':'.$doc->currency);

        return [
            ...$page->toArray(),
            'data' => $page->getCollection()->map(fn (PurchaseSettlementSource $source) => $this->payablePayload(
                $source,
                $sourceExtras[(int) $source->id] ?? ['prepayment_applied_amount' => '0.0000', 'pending_refund_amount' => '0.0000', 'red_invoice_amount' => '0.0000'],
                $prepaidSuppliers->has($source->supplier_id.':'.$source->currency),
            ))->values(),
            'summary_by_currency' => $summary,
            'summary' => count($summary) === 1 ? $summary[0] : null,
        ];
    }

    public function supplierLedgers(array $filters, int $perPage): array
    {
        // Keep the public endpoint while sharing the complete supplier/currency
        // read model with the statistics page. Payable-source pagination above
        // retains its existing behavior and business-date filtering.
        return app(SupplierFinanceQueryService::class)->paginate($filters, $perPage);
    }

    private function baseSourceQuery(array $filters): Builder
    {
        $query = PurchaseSettlementSource::query();
        if (!empty($filters['currency'])) $query->where('currency', strtoupper(trim($filters['currency'])));
        if (!empty($filters['supplier_id'])) $query->where('supplier_id', (int) $filters['supplier_id']);
        if (!empty($filters['source_id'])) $query->whereKey((int) $filters['source_id']);
        if (!empty($filters['purchase_order_no'])) $query->where('purchase_order_no_snapshot', 'like', '%'.trim((string) $filters['purchase_order_no']).'%');
        if (!empty($filters['source_document_no'])) $query->where('source_document_no', 'like', '%'.trim((string) $filters['source_document_no']).'%');
        if (!empty($filters['business_date_start'])) $query->whereDate('business_date', '>=', $filters['business_date_start']);
        if (!empty($filters['business_date_end'])) $query->whereDate('business_date', '<=', $filters['business_date_end']);
        if (!empty($filters['supplier_keyword'])) {
            $keyword = trim((string) $filters['supplier_keyword']);
            $query->where(function (Builder $nested) use ($keyword): void {
                $nested->where('supplier_name_snapshot', 'like', "%{$keyword}%")
                    ->orWhereHas('supplier', fn (Builder $supplier) => $supplier->where('supplier_code', 'like', "%{$keyword}%"));
            });
        }
        if (($filters['has_balance'] ?? null) === 'yes') $query->whereRaw('(ROUND(eligible_amount, 2) - ROUND(ap_offset_amount, 2) - ROUND(allocated_amount, 2)) > 0');
        if (($filters['has_balance'] ?? null) === 'no') $query->whereRaw('(ROUND(eligible_amount, 2) - ROUND(ap_offset_amount, 2) - ROUND(allocated_amount, 2)) <= 0');
        if (!empty($filters['payment_status'])) $this->applyPaymentStatus($query, (string) $filters['payment_status']);
        if (!empty($filters['invoice_status'])) $this->applyInvoiceStatus($query, (string) $filters['invoice_status']);

        return $query;
    }

    private function applyPaymentStatus(Builder $query, string $status): void
    {
        match ($status) {
            'unpaid' => $query->whereRaw('ROUND(allocated_amount, 2) <= 0')->whereRaw('(ROUND(eligible_amount, 2) - ROUND(ap_offset_amount, 2)) > 0'),
            'partial' => $query->whereRaw('ROUND(allocated_amount, 2) > 0')->whereRaw('ROUND(allocated_amount, 2) < (ROUND(eligible_amount, 2) - ROUND(ap_offset_amount, 2))'),
            'paid' => $query->whereRaw('ROUND(allocated_amount, 2) >= (ROUND(eligible_amount, 2) - ROUND(ap_offset_amount, 2))')->whereRaw('(ROUND(eligible_amount, 2) - ROUND(ap_offset_amount, 2)) > 0'),
            'frozen' => $query->whereRaw('ROUND(frozen_amount, 2) > 0'),
            default => null,
        };
    }

    private function applyInvoiceStatus(Builder $query, string $status): void
    {
        match ($status) {
            'unreceived' => $query->whereRaw('ROUND(invoice_matched_amount, 2) <= 0')->whereRaw('(ROUND(eligible_amount, 2) - ROUND(ap_offset_amount, 2)) > 0'),
            'partial' => $query->whereRaw('ROUND(invoice_matched_amount, 2) > 0')->whereRaw('ROUND(invoice_matched_amount, 2) < (ROUND(eligible_amount, 2) - ROUND(ap_offset_amount, 2))'),
            'received' => $query->whereRaw('ROUND(invoice_matched_amount, 2) >= (ROUND(eligible_amount, 2) - ROUND(ap_offset_amount, 2))')->whereRaw('(ROUND(eligible_amount, 2) - ROUND(ap_offset_amount, 2)) > 0'),
            default => null,
        };
    }

    private function sourceSummary(Builder $query): array
    {
        // 与明细一致，逐笔取分、抵扣、截零后才按原币汇总，避免一笔超付吞掉另一笔未付。
        $payable = 'GREATEST(ROUND(eligible_amount, 2) - ROUND(ap_offset_amount, 2), 0)';
        return $query->toBase()->select('currency')
            ->selectRaw("SUM($payable) AS current_payable_amount")
            ->selectRaw('SUM(ROUND(frozen_amount, 2)) AS quality_frozen_amount')
            ->selectRaw('SUM(ROUND(allocated_amount, 2)) AS paid_amount')
            ->selectRaw("SUM(GREATEST($payable - ROUND(allocated_amount, 2), 0)) AS unpaid_amount")
            ->selectRaw('SUM(ROUND(invoice_matched_amount, 2)) AS received_invoice_amount')
            ->selectRaw("SUM(GREATEST($payable - ROUND(invoice_matched_amount, 2), 0)) AS unreceived_invoice_amount")
            ->groupBy('currency')->orderBy('currency')->get()->map(function ($row): array {
                $values = (array) $row;
                unset($values['currency']);
                return ['currency' => $row->currency] + array_map([Money::class, 'normalize'], $values);
            })->all();
    }

    private function payablePayload(PurchaseSettlementSource $source, array $extras, bool $hasAvailablePrepayment): array
    {
        $payable = Money::maxZero(Money::sub(Money::settle((string) $source->eligible_amount), Money::settle((string) $source->ap_offset_amount)));
        $paid = Money::settle((string) $source->allocated_amount);
        $receivedInvoice = Money::settle((string) $source->invoice_matched_amount);
        return [
            'id' => $source->id,
            'supplier_id' => $source->supplier_id,
            'supplier_code' => $source->supplier?->supplier_code,
            'supplier_name' => $source->supplier_name_snapshot,
            'source_document_no' => $source->source_document_no,
            'source_type' => $source->source_type,
            'source_document_type' => $source->source_document_type,
            'receipt_item_id' => $source->source_line_id,
            'item_code' => $source->receiptItem?->item?->item_code,
            'item_name' => $source->receiptItem?->item?->item_name,
            'spec_model' => $source->receiptItem?->spec_model ?: ($source->receiptItem?->item?->spec ?: $source->receiptItem?->item?->model),
            'original_amount' => Money::settle((string) ($source->receiptItem?->amount_incl_tax ?? $source->original_amount)),
            'current_actual_amount' => $source->receiptItem?->effectiveAmount(),
            'finance_actual_amount' => $source->receiptItem?->finance_actual_amount,
            'purchase_order_no' => $source->purchase_order_no_snapshot,
            'business_date' => $source->business_date?->toDateString(),
            'currency' => $source->currency,
            'base_currency' => $source->base_currency,
            'business_exchange_rate' => $source->business_exchange_rate,
            'current_payable_amount' => $payable,
            'quality_frozen_amount' => Money::settle((string) $source->frozen_amount),
            'ap_offset_amount' => Money::settle((string) $source->ap_offset_amount),
            'paid_amount' => $paid,
            'unpaid_amount' => Money::maxZero(Money::sub($payable, $paid)),
            'prepayment_applied_amount' => $extras['prepayment_applied_amount'],
            'has_available_prepayment' => $hasAvailablePrepayment,
            'pending_refund_amount' => $extras['pending_refund_amount'],
            'red_invoice_amount' => $extras['red_invoice_amount'],
            'received_invoice_amount' => $receivedInvoice,
            'unreceived_invoice_amount' => Money::maxZero(Money::sub($payable, $receivedInvoice)),
            'payment_status' => $this->paymentStatus($payable, $paid, Money::settle((string) $source->frozen_amount)),
            'invoice_status' => $this->invoiceStatus($payable, $receivedInvoice),
            'finance_status' => $this->financeStatus($payable, $paid, $receivedInvoice, Money::settle((string) $source->frozen_amount), $extras['pending_refund_amount']),
        ];
    }

    /**
     * Per-source supplementary facts are deliberately queried in bulk.  They
     * stay derived from their own immutable facts; the payable source remains
     * the only current balance projection.
     *
     * @param \Illuminate\Support\Collection<int, PurchaseSettlementSource> $sources
     * @return array<int, array{prepayment_applied_amount:string,pending_refund_amount:string,red_invoice_amount:string}>
     */
    private function sourceExtras($sources): array
    {
        $ids = $sources->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) return [];

        $prepayments = app(PurchaseOrderFinanceSummaryService::class)->prepaymentsBySource($ids);

        $lineIds = $sources->pluck('source_line_id')->map(fn ($id) => (int) $id)->all();
        $refundsByLine = PurchaseReturnItem::query()
            ->whereIn('source_receipt_item_id', $lineIds)
            ->whereHas('purchaseReturn', fn (Builder $query) => $query
                ->where('settlement_effect_type', FinanceConstants::PURCHASE_EFFECT_SUPPLIER_REFUND)
                ->where('return_status', 'completed'))
            ->groupBy('source_receipt_item_id')
            ->selectRaw('source_receipt_item_id, SUM(settlement_amount) AS amount')
            ->pluck('amount', 'source_receipt_item_id');

        $redBySource = FinanceInvoiceAllocation::query()
            ->where('source_business_type', FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE)
            ->where('status', FinanceConstants::ALLOCATION_ACTIVE)
            ->whereIn('source_document_id', $ids)
            ->whereHas('invoice', fn (Builder $query) => $query->where('status', FinanceConstants::STATUS_RED))
            ->groupBy('source_document_id')
            ->selectRaw('source_document_id, SUM(allocated_amount) AS amount')
            ->pluck('amount', 'source_document_id');

        return $sources->mapWithKeys(function (PurchaseSettlementSource $source) use ($prepayments, $refundsByLine, $redBySource): array {
            return [(int) $source->id => [
                'prepayment_applied_amount' => Money::settle((string) ($prepayments[$source->id] ?? '0')),
                'pending_refund_amount' => Money::settle((string) ($refundsByLine[$source->source_line_id] ?? '0')),
                'red_invoice_amount' => Money::maxZero(Money::negate((string) ($redBySource[$source->id] ?? '0'))),
            ]];
        })->all();
    }

    private function paymentStatus(string $payable, string $paid, string $frozen): string
    {
        if (Money::compare($frozen, '0') > 0 && Money::compare($payable, '0') === 0) return 'frozen';
        if (Money::compare($payable, '0') <= 0) return 'settled';
        if (Money::compare($paid, '0') <= 0) return 'unpaid';
        return Money::compare($paid, $payable) >= 0 ? 'paid' : 'partial';
    }

    private function invoiceStatus(string $payable, string $received): string
    {
        if (Money::compare($payable, '0') <= 0) return 'not_required';
        if (Money::compare($received, '0') <= 0) return 'unreceived';
        return Money::compare($received, $payable) >= 0 ? 'received' : 'partial';
    }

    private function financeStatus(string $payable, string $paid, string $received, string $frozen, string $pendingRefund): string
    {
        if (Money::compare($frozen, '0') > 0) return 'quality_frozen';
        if (Money::compare($pendingRefund, '0') > 0) return 'pending_refund';
        if (Money::compare($payable, $paid) <= 0 && Money::compare($payable, $received) <= 0) return 'settled';
        return 'unclosed';
    }
}
