<?php

namespace App\Services\Erp;

use App\Domain\Finance\FinanceConstants;
use App\Domain\Finance\Money;
use App\Models\Erp\PurchaseReceipt;
use App\Models\Erp\PurchaseReturn;
use App\Models\Erp\PurchaseSettlementSource;
use App\Models\Erp\SalesOrder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class FinanceBusinessSourceQueryService
{
    public function __construct(
        private readonly SalesFinanceSettlementService $salesSettlements,
        private readonly FinanceAllocationBalanceQueryService $balances,
    ) {}

    public function paginate(string $type, array $filters, int $perPage): LengthAwarePaginator
    {
        $query = match ($type) {
            FinanceConstants::SOURCE_SALES_ORDER => SalesOrder::query()->where('order_source', '!=', 'legacy')->whereNotIn('order_status', ['draft', 'cancelled']),
            FinanceConstants::SOURCE_SALES_ORDER_REFUND => SalesOrder::query()->where('order_source', '!=', 'legacy')->where('order_status', '!=', 'draft'),
            FinanceConstants::SOURCE_PURCHASE_RECEIPT => PurchaseReceipt::query()->with('supplier')->where('confirm_status', 'confirmed')->where('settlement_mode', '<>', 'replacement_no_charge'),
            FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE => PurchaseSettlementSource::query()
                ->whereIn('status', ['open', 'partially_paid']),
            FinanceConstants::SOURCE_PURCHASE_RETURN_SUPPLIER_REFUND => PurchaseReturn::query()
                ->with('supplier')
                ->where('settlement_effect_type', FinanceConstants::PURCHASE_EFFECT_SUPPLIER_REFUND)
                ->whereNotIn('return_status', ['draft', 'submitted', 'cancelled']),
            default => throw ValidationException::withMessages(['type' => '该业务来源不支持列表选择。']),
        };
        if ($type === FinanceConstants::SOURCE_SALES_ORDER_REFUND) {
            $sum = fn ($source, $direction) => "COALESCE((SELECT SUM(a.allocated_amount) FROM erp_finance_allocations a JOIN erp_finance_cash_documents c ON c.id=a.cash_document_id WHERE a.source_document_id=erp_sales_orders.id AND a.source_business_type='{$source}' AND a.status='active' AND c.status='confirmed' AND c.direction='{$direction}'),0)";
            $query->whereRaw($sum('sales_order', 'receipt').' - '.$sum('sales_order_refund', 'payment')." - IF(order_status='cancelled',COALESCE((SELECT retained_amount FROM erp_sales_cancellations sc WHERE sc.sales_order_id=erp_sales_orders.id),0),0) > 0")
                ->where(fn ($q) => $q->where('order_status', '!=', 'cancelled')->orWhereExists(fn ($q) => $q->selectRaw('1')->from('erp_sales_cancellations as sc')->whereColumn('sc.sales_order_id', 'erp_sales_orders.id')->whereNotNull('sc.finance_confirmed_at')));
        }
        $this->applyParty($query, $type, $filters);
        if (! empty($filters['currency'])) {
            $field = in_array($type, [FinanceConstants::SOURCE_PURCHASE_RECEIPT, FinanceConstants::SOURCE_PURCHASE_RETURN_SUPPLIER_REFUND], true)
                ? 'currency_snapshot' : 'currency';
            $query->whereRaw("COALESCE(NULLIF({$field}, ''), 'CNY') = ?", [strtoupper($filters['currency'])]);
        }
        $this->applyKeyword($query, $type, trim((string) ($filters['keyword'] ?? '')));
        return $query->latest('id')->paginate($perPage)->through(fn ($row) => $this->payload($type, $row));
    }

    private function applyParty(Builder $query, string $type, array $filters): void
    {
        if (empty($filters['party_id'])) return;
        $field = in_array($type, [FinanceConstants::SOURCE_SALES_ORDER, FinanceConstants::SOURCE_SALES_ORDER_REFUND], true) ? 'customer_id' : 'supplier_id';
        $query->where($field, (int) $filters['party_id']);
    }

    private function applyKeyword(Builder $query, string $type, string $keyword): void
    {
        if ($keyword === '') return;
        $query->where(function (Builder $q) use ($type, $keyword): void {
            if (in_array($type, [FinanceConstants::SOURCE_SALES_ORDER, FinanceConstants::SOURCE_SALES_ORDER_REFUND], true)) {
                $q->where('sales_order_no', 'like', "%{$keyword}%")->orWhere('customer_name_snapshot', 'like', "%{$keyword}%");
            } elseif ($type === FinanceConstants::SOURCE_PURCHASE_RECEIPT) {
                $q->where('receipt_no', 'like', "%{$keyword}%");
            } elseif ($type === FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE) {
                $q->where('source_document_no', 'like', "%{$keyword}%")
                    ->orWhere('purchase_order_no_snapshot', 'like', "%{$keyword}%")
                    ->orWhere('supplier_name_snapshot', 'like', "%{$keyword}%");
            } else {
                $q->where('return_no', 'like', "%{$keyword}%");
            }
        });
    }

    private function payload(string $type, object $row): array
    {
        $isSales = in_array($type, [FinanceConstants::SOURCE_SALES_ORDER, FinanceConstants::SOURCE_SALES_ORDER_REFUND], true);
        if ($type === FinanceConstants::SOURCE_SALES_ORDER_REFUND) {
            $amount = $this->allocated(FinanceConstants::SOURCE_SALES_ORDER, (int) $row->id);
            if ($row->order_status === 'cancelled') $amount = Money::maxZero(Money::sub($amount, (string) (\App\Models\Erp\SalesCancellation::where('sales_order_id', $row->id)->value('retained_amount') ?? 0)));
        } elseif ($type === FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE) {
            $amount = Money::maxZero(Money::sub(Money::settle((string) $row->eligible_amount), Money::settle((string) $row->ap_offset_amount)));
        } elseif ($type === FinanceConstants::SOURCE_PURCHASE_RECEIPT) {
            $offset = Money::normalize((string) PurchaseReturn::query()->where('source_receipt_id', $row->id)
                ->where('settlement_effect_type', FinanceConstants::PURCHASE_EFFECT_AP_OFFSET)
                ->whereNotIn('return_status', ['draft', 'submitted', 'cancelled'])->sum('settlement_amount'));
            $amount = Money::maxZero(Money::sub(Money::settle((string) $row->settlement_amount), Money::settle($offset)));
        } elseif ($type === FinanceConstants::SOURCE_PURCHASE_RETURN_SUPPLIER_REFUND) {
            $amount = Money::normalize((string) $row->settlement_amount);
        } else {
            $amount = $this->salesSettlements->receivableAmount($row);
        }
        return $this->withBalances([
            'type' => $type, 'id' => (int) $row->id,
            'no' => (string) ($isSales ? $row->sales_order_no : ($type === FinanceConstants::SOURCE_PURCHASE_RECEIPT ? $row->receipt_no : ($type === FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE ? $row->source_document_no : $row->return_no))),
            'partyType' => $isSales ? FinanceConstants::PARTY_CUSTOMER : FinanceConstants::PARTY_SUPPLIER,
            'partyId' => (int) ($isSales ? $row->customer_id : $row->supplier_id),
            'partyName' => (string) ($isSales ? ($row->customer_name_snapshot ?: $row->customer_name) : ($type === FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE ? $row->supplier_name_snapshot : ($row->supplier?->supplier_name ?? ''))),
            'currency' => (string) (($row->currency ?? $row->currency_snapshot) ?: 'CNY'),
            'amount' => $amount,
        ]);
    }

    public function withBalances(array $source): array
    {
        $source['amount'] = Money::settle($source['amount']);
        // 单笔采购投影已用本次读取的付款核销额计算可付状态，余额沿用同一笔数额。
        $allocated = $source['allocatedAmount'] ?? $this->allocated($source['type'], (int) $source['id']);
        if ($source['type'] === FinanceConstants::SOURCE_SALES_ORDER_REFUND && SalesOrder::whereKey($source['id'])->where('order_status', 'cancelled')->exists()) {
            $reserved = app(SalesCancellationService::class)->reservedRefunds((int) $source['id']);
            return [...$source, 'allocatedAmount' => $allocated, 'reservedAmount' => $reserved,
                'remainingAmount' => Money::maxZero(Money::sub($source['amount'], $allocated)),
                'availableRefundAmount' => Money::maxZero(Money::sub(Money::sub($source['amount'], $allocated), $reserved))];
        }
        return [...$source, 'allocatedAmount' => $allocated,
            'remainingAmount' => Money::maxZero(Money::sub($source['amount'], $allocated))];
    }

    private function allocated(string $type, int $id): string
    {
        return $this->balances->forSource($type, $id);
    }
}
