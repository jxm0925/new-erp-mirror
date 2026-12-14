<?php

namespace App\Services\Erp;

use App\Domain\Finance\FinanceConstants;
use App\Domain\Finance\Money;
use App\Models\Erp\PurchaseExchangeOrder;
use App\Models\Erp\PurchaseReceipt;
use App\Models\Erp\PurchaseReturn;
use App\Models\Erp\PurchaseSettlementSource;
use App\Models\Erp\SalesOrder;
use Illuminate\Validation\ValidationException;

class FinanceBusinessSourceResolver
{
    public function __construct(
        private readonly PurchaseSettlementSourceApplicationService $purchaseSettlementSources,
        private readonly SalesFinanceSettlementService $salesSettlements,
    ) {
    }

    /** 仅供查询。预览不刷新结算索引，付款及发票写入时仍需在事务内重新 resolve。 */
    public function preview(string $type, int $id): array
    {
        if ($type !== FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE) {
            return $this->document($type, $id, false);
        }

        $source = $this->purchaseSettlementSources->project($id);
        return [
            ...$this->purchaseSettlementSource($source, 'payment'),
            'purchase_order_id' => $source->purchase_order_id ? (int) $source->purchase_order_id : null,
            'allocatedAmount' => Money::settle((string) $source->allocated_amount),
            'invoiceMatchedAmount' => Money::settle((string) $source->invoice_matched_amount),
            'invoiceUnmatchedAmount' => Money::settle((string) $source->invoice_unmatched_amount),
        ];
    }

    public function resolve(string $type, int $id, string $purpose = 'payment'): array
    {
        if ($type === FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE) {
            if ($purpose === 'invoice_confirmation') {
                // 先检查当前结算来源的归属。若先 refresh，会用到货单覆盖来源上的异常供应商或币种。
                // 与采购同步保持到货单 → 结算来源的锁序，确认成功后再统一刷新开票覆盖额。
                $receiptId = PurchaseSettlementSource::query()->findOrFail($id)->source_receipt_id;
                $receipt = PurchaseReceipt::query()->lockForUpdate()->findOrFail($receiptId);
                $source = PurchaseSettlementSource::query()->lockForUpdate()->findOrFail($id);
                if ((int) $source->source_receipt_id !== (int) $receipt->id
                    || (int) $source->supplier_id !== (int) $receipt->supplier_id
                    || $source->currency !== ($receipt->currency_snapshot ?: 'CNY')
                    || $receipt->confirm_status !== 'confirmed' || $receipt->settlement_mode === 'replacement_no_charge') {
                    throw ValidationException::withMessages(['source_document_id' => '采购结算来源与到货单归属、币种或状态不一致，请重新核对匹配。']);
                }
                return $this->purchaseSettlementSource($source, $purpose);
            }
            return $this->purchaseSettlementSource($this->purchaseSettlementSources->refresh($id), $purpose);
        }

        return $this->document($type, $id, true);
    }

    private function document(string $type, int $id, bool $forUpdate): array
    {
        return match ($type) {
            FinanceConstants::SOURCE_SALES_ORDER,
            FinanceConstants::SOURCE_SALES_ORDER_REFUND => $this->salesOrder($type, $id, $forUpdate),
            FinanceConstants::SOURCE_PURCHASE_RECEIPT => $this->purchaseReceipt($id, $forUpdate),
            FinanceConstants::SOURCE_PURCHASE_RETURN_AP_OFFSET,
            FinanceConstants::SOURCE_PURCHASE_RETURN_SUPPLIER_REFUND => $this->purchaseReturn($type, $id, $forUpdate),
            FinanceConstants::SOURCE_PURCHASE_EXCHANGE => $this->purchaseExchange($id, $forUpdate),
            default => throw ValidationException::withMessages(['source_business_type' => '不支持的财务业务来源。']),
        };
    }

    private function salesOrder(string $type, int $id, bool $forUpdate): array
    {
        $order = SalesOrder::query()->when($forUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($id);
        $order->assertCurrentBusiness();
        if (!$order->customer_id) throw ValidationException::withMessages(['source_document_id' => '销售订单尚未绑定客户。']);
        $amount = $this->salesSettlements->receivableAmount($order);
        if ($type === FinanceConstants::SOURCE_SALES_ORDER_REFUND) {
            $amount = app(SalesCancellationService::class)->refundCeiling($order);
        }
        elseif ($order->order_status === 'cancelled') throw ValidationException::withMessages(['source_document_id' => '已取消订单不能新增收款核销。']);
        return $this->fact($type, $order->id, $order->sales_order_no, FinanceConstants::PARTY_CUSTOMER,
            (int) $order->customer_id, (string) ($order->customer_name_snapshot ?: $order->customer_name),
            (string) ($order->currency ?: 'CNY'), $amount);
    }

    private function purchaseReceipt(int $id, bool $forUpdate): array
    {
        $receipt = PurchaseReceipt::query()->with('supplier')->when($forUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($id);
        if ($receipt->confirm_status !== 'confirmed') {
            throw ValidationException::withMessages(['source_document_id' => '只有已确认到货才能作为付款核销来源。']);
        }
        if ($receipt->settlement_mode === 'replacement_no_charge') {
            throw ValidationException::withMessages(['source_document_id' => '换货补发新增应付为 0，不能作为付款来源。']);
        }
        $offset = PurchaseReturn::query()
            ->where('source_receipt_id', $receipt->id)
            ->where('settlement_effect_type', FinanceConstants::PURCHASE_EFFECT_AP_OFFSET)
            ->whereNotIn('return_status', ['draft', 'submitted', 'cancelled'])
            ->when($forUpdate, fn ($query) => $query->lockForUpdate())
            ->get(['settlement_amount'])
            ->reduce(fn (string $sum, PurchaseReturn $row): string => Money::add($sum, (string) $row->settlement_amount), '0.0000');
        $amount = Money::maxZero(Money::sub(Money::settle((string) $receipt->settlement_amount), Money::settle($offset)));
        return $this->fact(FinanceConstants::SOURCE_PURCHASE_RECEIPT, $receipt->id, $receipt->receipt_no,
            FinanceConstants::PARTY_SUPPLIER, (int) $receipt->supplier_id, (string) $receipt->supplier?->supplier_name,
            (string) ($receipt->currency_snapshot ?: 'CNY'), $amount);
    }

    private function purchaseReturn(string $type, int $id, bool $forUpdate): array
    {
        $return = PurchaseReturn::query()->with('supplier')->when($forUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($id);
        $expected = $type === FinanceConstants::SOURCE_PURCHASE_RETURN_AP_OFFSET
            ? FinanceConstants::PURCHASE_EFFECT_AP_OFFSET
            : FinanceConstants::PURCHASE_EFFECT_SUPPLIER_REFUND;
        if ($return->settlement_effect_type !== $expected || in_array($return->return_status, ['draft', 'submitted', 'cancelled'], true)) {
            throw ValidationException::withMessages(['source_document_id' => "采购退货尚未形成 {$expected} 正式财务语义。"]);
        }
        return $this->fact($type, $return->id, $return->return_no, FinanceConstants::PARTY_SUPPLIER,
            (int) $return->supplier_id, (string) $return->supplier?->supplier_name,
            (string) ($return->currency_snapshot ?: 'CNY'), Money::normalize((string) $return->settlement_amount));
    }

    private function purchaseSettlementSource(PurchaseSettlementSource $source, string $purpose): array
    {
        if ($source->currency !== 'CNY') {
            throw ValidationException::withMessages(['currency' => '采购财务联动 V1 当前仅允许 CNY 结算来源。']);
        }
        if ($purpose === 'payment' && ! in_array($source->status, ['open', 'partially_paid'], true)) {
            throw ValidationException::withMessages(['source_document_id' => '该采购结算来源当前不可付款：'.$source->status]);
        }
        $amount = Money::maxZero(Money::sub(Money::settle((string) $source->eligible_amount), Money::settle((string) $source->ap_offset_amount)));
        if (Money::compare($amount, '0') <= 0) {
            throw ValidationException::withMessages(['source_document_id' => '该采购结算来源没有可付款金额。']);
        }
        return $this->fact(FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE, $source->id, $source->source_document_no,
            FinanceConstants::PARTY_SUPPLIER, (int) $source->supplier_id, (string) $source->supplier_name_snapshot,
            (string) $source->currency, $amount);
    }

    private function purchaseExchange(int $id, bool $forUpdate): array
    {
        $exchange = PurchaseExchangeOrder::query()->with('supplier')->when($forUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($id);
        if (Money::compare((string) $exchange->replacement_payable_amount, '0') !== 0) {
            throw ValidationException::withMessages(['source_document_id' => '换货补发的新增应付必须为 0。']);
        }
        return $this->fact(FinanceConstants::SOURCE_PURCHASE_EXCHANGE, $exchange->id, $exchange->exchange_no,
            FinanceConstants::PARTY_SUPPLIER, (int) $exchange->supplier_id, (string) $exchange->supplier?->supplier_name,
            (string) ($exchange->currency_snapshot ?: 'CNY'), '0.0000');
    }

    private function fact(string $type, int $id, string $no, string $partyType, int $partyId, string $partyName, string $currency, string $amount): array
    {
        $amount = Money::settle($amount);
        return compact('type', 'id', 'no', 'partyType', 'partyId', 'partyName', 'currency', 'amount');
    }
}
