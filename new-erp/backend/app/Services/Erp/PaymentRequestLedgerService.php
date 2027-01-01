<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PaymentRequestLedgerService
{
    public function __construct(
        private readonly FinanceExchangeRateService $rates,
        private readonly FinanceAccountApplicationService $accounts,
        private readonly FinanceAccountLedgerService $ledger,
    ) {}

    public function snapshot(string $currency, string $amount, string $date): array
    {
        $exchange = $this->rates->businessSnapshot($currency, $date);
        $base = $this->rates->convert($amount, $exchange['rate']);
        if (strlen($base) > 19) {
            throw ValidationException::withMessages(['amount' => '折合本位币金额超出付款单范围。']);
        }

        return [
            'base_currency' => $exchange['target_currency'], 'exchange_rate_id' => $exchange['exchange_rate_id'],
            'business_exchange_rate' => $exchange['rate'], 'exchange_rate_date' => $exchange['rate_date'],
            'base_amount' => $base,
        ];
    }

    /**
     * 调用方已锁住或刚插入付款申请，退款还须先生成独立退款 ID。统一按父单 → 账户的顺序锁定；
     * 仅登记时也复核账户和业务汇率，外币收支与收付款单一致按发生日折算，不走换汇账面成本。
     */
    public function settlement(
        int $sourceId, bool $refund, string $currency, string $amount, string $time,
        ?int $accountId, ?string $accountName, bool $post, ?int $operatorId,
    ): array {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('付款和退款必须在单据事务中登记。');
        }
        $prefix = $refund ? 'refund' : 'pay';
        if ($accountId !== null) {
            $account = $this->accounts->enabledAccount($accountId, $prefix.'_account_id', true, $currency);
            $accountName = mb_substr($account->account_name, 0, 160);
        }
        $date = substr($time, 0, 10);
        $fields = $this->snapshot($currency, $amount, $date);
        $base = $fields['base_amount'];
        unset($fields['base_amount']);
        $movementId = null;
        if ($post && $accountId !== null) {
            // 流水为 decimal(18,4)，小于付款申请的 decimal(18,2)，越界必须整单拒绝。
            if (strlen($amount) > 17 || strlen($base) > 17) {
                throw ValidationException::withMessages(['amount' => '原币或本位币金额超出资金流水范围。']);
            }
            $source = $refund ? 'payment_request_refund' : 'payment_request';
            $movementId = $this->ledger->append([
                'finance_account_id' => $accountId, 'movement_type' => $source, 'source_type' => $source,
                'source_id' => $sourceId, 'direction' => $refund ? 'in' : 'out', 'currency' => $currency,
                'original_amount' => $amount, 'base_currency' => $fields['base_currency'], 'base_amount' => $base,
                'business_date' => $date, 'status' => 'confirmed', 'created_by' => $operatorId,
            ])->id;
        }

        return $fields + [
            $prefix.'_account_id' => $accountId, $prefix.'_account_name' => $accountName,
            ($refund ? 'base_refund_amount' : 'base_paid_amount') => $base,
            'post_to_ledger' => $movementId !== null, 'ledger_movement_id' => $movementId,
        ];
    }
}
