<?php

namespace App\Services\Erp;

use App\Domain\Finance\FinanceConstants;
use App\Domain\Finance\Money;
use App\Models\Erp\FinanceInvoiceAllocation;
use App\Models\Erp\FinanceOperationLog;
use App\Models\Erp\PurchaseReceipt;
use App\Models\Erp\PurchaseReceiptItem;
use App\Models\Erp\PurchaseReturnItem;
use App\Models\Erp\PurchaseSettlementSource;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * 采购结算来源是已冻结采购事实的财务索引，不替代到货、退货或库存事实。
 */
class PurchaseSettlementSourceApplicationService
{
    public const SOURCE_TYPE_RECEIPT_QUALIFIED = 'purchase_receipt_qualified';
    public const FINANCE_SOURCE_TYPE = 'purchase_settlement_source';

    public function __construct(private readonly FinanceAllocationBalanceQueryService $balances) {}

    public function syncReceipt(int|PurchaseReceipt $receipt, ?int $operatorId = null, ?string $operatorName = null): array
    {
        $receiptId = $receipt instanceof PurchaseReceipt ? $receipt->id : $receipt;
        $receipt = PurchaseReceipt::query()
            ->with(['supplier', 'order'])
            ->lockForUpdate()
            ->findOrFail($receiptId);
        // Eager-loading items uses a consistent read even after the receipt lock.
        // Current rows are required so a prior snapshot cannot restore an amount
        // that a concurrent quality/return operation already removed.
        $receipt->setRelation('items', $receipt->items()->orderBy('id')->lockForUpdate()->get());

        if ($receipt->confirm_status !== 'confirmed' || $receipt->settlement_mode === 'replacement_no_charge') {
            return [];
        }

        $offsets = $this->offsetsByReceiptLine($receipt->id, true);
        $sources = [];
        foreach ($receipt->items as $line) {
            $sources[] = $this->syncLine($receipt, $line, $offsets[(int) $line->id] ?? '0.0000', $operatorId, $operatorName);
        }

        return $sources;
    }

    public function refresh(int $sourceId, ?int $operatorId = null, ?string $operatorName = null): PurchaseSettlementSource
    {
        // Match syncReceipt's receipt -> settlement-source order. Other
        // purchasing entry points also lock quality/return rows, so their
        // outer transaction retries still handle cross-document deadlocks.
        $source = PurchaseSettlementSource::query()->findOrFail($sourceId);
        $this->syncReceipt((int) $source->source_receipt_id, $operatorId, $operatorName);

        return PurchaseSettlementSource::query()->lockForUpdate()->findOrFail($sourceId);
    }

    /** 只投影请求行。查看来源不能触发整单同步、生成结算事实或写操作日志。 */
    public function project(int $sourceId): PurchaseSettlementSource
    {
        $source = PurchaseSettlementSource::query()
            ->with(['receipt.supplier', 'receipt.order', 'receiptItem'])
            ->findOrFail($sourceId);
        $receipt = $source->receipt;
        $line = $source->receiptItem;
        if (!$receipt || !$line || (int) $line->receipt_id !== (int) $receipt->id
            || $source->source_type !== self::SOURCE_TYPE_RECEIPT_QUALIFIED
            || $source->source_document_type !== 'purchase_receipt'
            || (int) $source->source_document_id !== (int) $receipt->id || (int) $source->source_version !== 1
            || $receipt->confirm_status !== 'confirmed' || $receipt->settlement_mode === 'replacement_no_charge') {
            throw ValidationException::withMessages(['source_document_id' => '该结算来源已无有效的采购到货明细，请刷新后重新选择。']);
        }

        $offsets = $this->offsetsByReceiptLine($receipt->id, false, $line->id);
        return $source->fill($this->lineFacts($receipt, $line, $sourceId, $offsets[$line->id] ?? '0.0000', false));
    }

    private function syncLine(PurchaseReceipt $receipt, PurchaseReceiptItem $line, string $apOffset, ?int $operatorId, ?string $operatorName): PurchaseSettlementSource
    {
        $source = PurchaseSettlementSource::query()
            ->where('source_type', self::SOURCE_TYPE_RECEIPT_QUALIFIED)
            ->where('source_document_type', 'purchase_receipt')
            ->where('source_document_id', $receipt->id)
            ->where('source_line_id', $line->id)
            ->where('source_version', 1)
            ->lockForUpdate()
            ->first();

        $created = ! $source;
        $source ??= new PurchaseSettlementSource([
            'source_type' => self::SOURCE_TYPE_RECEIPT_QUALIFIED,
            'source_document_type' => 'purchase_receipt',
            'source_document_id' => $receipt->id,
            'source_document_no' => $receipt->receipt_no,
            'source_receipt_id' => $receipt->id,
            'source_line_id' => $line->id,
            'source_version' => 1,
        ]);

        $facts = $this->lineFacts($receipt, $line, (int) ($source->id ?? 0), $apOffset, true);
        $source->fill([
            ...$facts,
            'eligible_at' => Money::compare($facts['eligible_amount'], '0') > 0 ? ($source->eligible_at ?: now()) : null,
            'frozen_at' => Money::compare($facts['frozen_amount'], '0') > 0 ? ($source->frozen_at ?: now()) : null,
            'closed_at' => in_array($facts['status'], ['paid', 'offset', 'closed'], true) ? ($source->closed_at ?: now()) : null,
        ]);
        $beforeStatus = $source->getOriginal('status');
        $changed = $created || $source->isDirty();
        $source->save();

        if ($changed) {
            FinanceOperationLog::create([
                'document_type' => 'purchase_settlement_source',
                'document_id' => $source->id,
                'action' => $created ? 'create_source' : 'sync_source',
                'from_status' => $created ? null : $beforeStatus,
                'to_status' => $source->status,
                'fact_snapshot' => [
                    'receipt_no' => $receipt->receipt_no,
                    'source_line_id' => $line->id,
                    ...Arr::only($facts, ['original_amount', 'eligible_amount', 'frozen_amount', 'ap_offset_amount',
                        'allocated_amount', 'invoice_matched_amount']),
                ],
                'operator_id' => $operatorId,
                'operator_name' => $operatorName ?: '系统',
                'content' => $created ? '由已确认采购到货事实生成结算来源。' : '根据采购结算/质量/退货事实刷新结算来源。',
            ]);
        }

        return $source->fresh();
    }

    /** 预览和落库共用金额、状态口径，写入时用当前读防止锁等待后覆盖新事实。 */
    private function lineFacts(PurchaseReceipt $receipt, PurchaseReceiptItem $line, int $sourceId, string $apOffset, bool $forUpdate): array
    {
        $original = Money::normalize((string) ($line->amount_incl_tax ?? '0'));
        $eligible = Money::settle((string) ($line->settlement_amount ?? '0'));
        $frozen = Money::settle((string) ($line->quality_hold_amount ?? '0'));
        $apOffset = Money::settle($apOffset);
        $allocated = $this->activePaymentAllocated($sourceId);
        $invoiceMatched = $this->activeInvoiceMatched($sourceId, $forUpdate);
        $payableAfterOffset = Money::maxZero(Money::sub($eligible, $apOffset));
        $unallocated = Money::maxZero(Money::sub($payableAfterOffset, $allocated));
        $invoiceUnmatched = Money::maxZero(Money::sub($payableAfterOffset, Money::settle($invoiceMatched)));
        $status = $this->status($eligible, $frozen, $apOffset, $allocated, $unallocated);
        $snapshot = app(PurchaseCurrencyService::class)->frozen($receipt);
        $rates = app(FinanceExchangeRateService::class);
        $amounts = [
            'original_amount' => $original, 'eligible_amount' => $eligible,
            'frozen_amount' => $frozen, 'ap_offset_amount' => $apOffset,
            'allocated_amount' => $allocated, 'unallocated_amount' => $unallocated,
        ];
        $baseAmounts = [];
        foreach ($amounts as $key => $amount) {
            $baseAmounts['base_'.$key] = $rates->convert($amount, $snapshot['business_exchange_rate'], 4);
        }

        return [
            'purchase_order_id' => $receipt->order_id,
            'purchase_order_no_snapshot' => $receipt->order?->purchase_order_no,
            'supplier_id' => $receipt->supplier_id,
            'supplier_name_snapshot' => $receipt->supplier?->supplier_name ?: '供应商',
            'currency' => $receipt->currency_snapshot ?: $snapshot['base_currency'],
            ...$snapshot,
            'business_date' => $receipt->receipt_date ?: now()->toDateString(),
            ...$amounts,
            ...$baseAmounts,
            'invoice_matched_amount' => $invoiceMatched,
            'invoice_unmatched_amount' => $invoiceUnmatched,
            'status' => $status,
        ];
    }

    private function offsetsByReceiptLine(int $receiptId, bool $forUpdate, ?int $lineId = null): array
    {
        $rows = PurchaseReturnItem::query()
            ->join('erp_purchase_returns as offset_return', 'offset_return.id', '=', 'erp_purchase_return_items.return_id')
            ->where('offset_return.source_receipt_id', $receiptId)
            ->where('offset_return.settlement_effect_type', FinanceConstants::PURCHASE_EFFECT_AP_OFFSET)
            // Only completed returns are payable offsets. Read both the return
            // status and line amounts in one current read, never snapshot SUM.
            ->where('offset_return.return_status', 'completed')
            ->when($lineId !== null, fn ($query) => $query->where('erp_purchase_return_items.source_receipt_item_id', $lineId))
            ->orderBy('erp_purchase_return_items.id')
            ->when($forUpdate, fn ($query) => $query->lockForUpdate())
            ->get(['erp_purchase_return_items.source_receipt_item_id', 'erp_purchase_return_items.settlement_amount']);
        $totals = [];
        foreach ($rows as $row) {
            $lineId = (int) $row->source_receipt_item_id;
            $totals[$lineId] = Money::add($totals[$lineId] ?? '0.0000', (string) $row->settlement_amount);
        }
        return $totals;
    }

    private function activePaymentAllocated(int $sourceId): string
    {
        if ($sourceId <= 0) return '0.0000';
        return $this->balances->forSource(self::FINANCE_SOURCE_TYPE, $sourceId, FinanceConstants::DIRECTION_PAYMENT);
    }

    private function activeInvoiceMatched(int $sourceId, bool $forUpdate): string
    {
        if ($sourceId <= 0) return '0.0000';
        // Refresh may follow a lock wait; current invoice facts must not be replaced with an earlier RR snapshot.
        return FinanceInvoiceAllocation::query()
            ->join('erp_finance_invoices as source_invoice', 'source_invoice.id', '=', 'erp_finance_invoice_allocations.invoice_id')
            ->where('source_business_type', self::FINANCE_SOURCE_TYPE)
            ->where('source_document_id', $sourceId)
            ->where('erp_finance_invoice_allocations.status', FinanceConstants::ALLOCATION_ACTIVE)
            // Editable draft matches are not received-invoice facts. Only a
            // confirmed invoice or a red-invoice fact changes official source coverage.
            ->whereIn('source_invoice.status', [FinanceConstants::STATUS_CONFIRMED, FinanceConstants::STATUS_RED])
            ->orderBy('erp_finance_invoice_allocations.id')
            ->when($forUpdate, fn ($query) => $query->lockForUpdate())
            ->get(['erp_finance_invoice_allocations.allocated_amount'])
            ->reduce(fn (string $sum, $row): string => Money::add($sum, (string) $row->allocated_amount), '0.0000');
    }

    private function status(string $eligible, string $frozen, string $offset, string $allocated, string $unallocated): string
    {
        if (Money::compare($eligible, '0') <= 0) return Money::compare($frozen, '0') > 0 ? 'frozen' : 'pending';
        if (Money::compare($unallocated, '0') > 0) return Money::compare($allocated, '0') > 0 ? 'partially_paid' : 'open';
        if (Money::compare($offset, $eligible) >= 0) return 'offset';
        return Money::compare($allocated, '0') > 0 ? 'paid' : 'closed';
    }
}
