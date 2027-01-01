<?php

namespace App\Services\Erp;

use App\Domain\Finance\FinanceConstants;
use App\Domain\Finance\Money;
use App\Models\Erp\FinanceCashDocument;
use App\Models\Erp\FinanceAccountMovement;
use App\Models\Erp\FinanceOperationLog;
use App\Models\Erp\FinancePlatformFee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class FinanceCashDocumentApplicationService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly FinancePartyResolver $parties,
        private readonly FinanceExchangeRateService $rates,
        private readonly FinanceAccountApplicationService $accounts,
        private readonly FinanceAccountLedgerService $ledger,
        private readonly PaymentMethodApplicationService $paymentMethods,
        private readonly FinanceAllocationApplicationService $allocations,
        private readonly FinanceCashPurchaseAllocationApplicationService $purchasePurposes,
        private readonly SystemSettingService $settings,
    ) {}

    public function create(string $direction, array $data, ?int $operatorId, ?string $operatorName): FinanceCashDocument
    {
        if (!in_array($direction, FinanceConstants::directions(), true)) throw ValidationException::withMessages(['direction' => '资金方向无效。']);
        $draftItems = $this->normalizeDraftItems($data['draft_allocation_items'] ?? []);
        $purchaseOrders = $this->purchasePurposes->normalize($data['purchase_order_allocations'] ?? []);
        return DB::transaction(function () use ($direction, $data, $draftItems, $purchaseOrders, $operatorId, $operatorName): FinanceCashDocument {
            $this->allocations->lockSources($draftItems);
            $currency = $this->rates->assertEnabledCurrency($data['currency'] ?? 'CNY')->currency_code;
            $account = $this->accounts->enabledAccount($data['finance_account_id'], 'finance_account_id', true, $currency);
            $paymentMethod = $this->paymentMethods->resolveForFinance(
                $data['payment_method_id'] ?? $data['payment_method'],
                $direction
            );
            $party = $this->parties->resolve($data['party_type'], (int) $data['party_id']);
            $amount = Money::settle((string) $data['amount']);
            if (Money::compare($amount, '0') <= 0) throw ValidationException::withMessages(['amount' => '收付金额必须大于 0。']);
            $fee = Money::settle((string) ($data['platform_fee_amount'] ?? '0'));
            if (Money::compare($fee, '0') < 0 || Money::compare($fee, $amount) >= 0) throw ValidationException::withMessages(['platform_fee_amount' => '平台手续费必须大于等于零且小于收付款金额。']);
            $feeAccount = null;
            if (Money::compare($fee, '0') > 0) {
                $feeAccount = $this->accounts->enabledAccount($data['platform_fee_account_id'] ?? $account->id, 'platform_fee_account_id', true, $currency);
            }
            $exchange = $this->rates->businessSnapshot($currency, $data['business_date']);
            $baseAmount = $this->rates->convert($amount, $exchange['rate']);
            $type = $direction === FinanceConstants::DIRECTION_RECEIPT ? 'finance_receipt' : 'finance_payment';
            $number = $this->numbers->reservedNumber($data['reservation_token'], $type, $operatorId, $data['creation_session_id'] ?? null);
            $document = FinanceCashDocument::create([
                'direction' => $direction, 'document_no' => $number, ...$party,
                'business_date' => $data['business_date'], 'finance_account_id' => $account->id,
                'currency' => $currency,
                'base_currency' => $exchange['target_currency'],
                'exchange_rate_id' => $exchange['exchange_rate_id'],
                'business_exchange_rate' => $exchange['rate'],
                'exchange_rate_date' => $exchange['rate_date'],
                'exchange_rate_source' => $exchange['rate_source'],
                'amount' => $amount,
                'platform_fee_amount' => $fee,
                'platform_fee_currency' => $feeAccount?->currency,
                'platform_fee_account_id' => $feeAccount?->id,
                'platform_fee_base_amount' => $feeAccount ? $this->rates->convert($fee, $exchange['rate']) : '0.0000',
                'platform_fee_type' => $feeAccount ? $this->settings->resolveFeeType($data['platform_fee_type'] ?? null) : null,
                'base_amount' => $baseAmount,
                'payment_method' => $paymentMethod->method_code,
                'payment_method_id' => $paymentMethod->id,
                'payment_method_snapshot' => $this->paymentMethods->snapshot($paymentMethod),
                'external_reference_no' => $data['external_reference_no'] ?? null,
                'operator_id' => $operatorId, 'operator_name_snapshot' => $operatorName,
                'remark' => $data['remark'] ?? null, 'status' => FinanceConstants::STATUS_DRAFT,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'draft_allocation_items' => $draftItems,
                'purchase_order_allocations' => $purchaseOrders,
                'purchase_order_allocation_reason' => $data['purchase_order_allocation_reason'] ?? null,
            ]);
            $this->validateDraftSources($document, $draftItems);
            $this->purchasePurposes->validateDraft($document, $purchaseOrders);
            $this->numbers->consume($data['reservation_token'], $type, $number, $operatorId, $type, $document->id);
            $this->log($document, 'create', null, FinanceConstants::STATUS_DRAFT, $operatorId, $operatorName, '创建资金单据草稿');
            return $document->fresh(['account', 'allocations', 'attachments', 'logs']);
        }, 5);
    }

    public function updateDraft(int $id, array $data, ?int $operatorId, ?string $operatorName): FinanceCashDocument
    {
        $draftItems = array_key_exists('draft_allocation_items', $data)
            ? $this->normalizeDraftItems($data['draft_allocation_items']) : null;
        $purchaseOrders = array_key_exists('purchase_order_allocations', $data)
            ? $this->purchasePurposes->normalize($data['purchase_order_allocations']) : null;
        return DB::transaction(function () use ($id, $data, $draftItems, $purchaseOrders, $operatorId, $operatorName): FinanceCashDocument {
            $this->allocations->lockSources($draftItems ?? []);
            $document = FinanceCashDocument::query()->lockForUpdate()->findOrFail($id);
            // 保存并确认分两次请求，旧表单不得先覆盖他人改动，再拿新版本入账。
            if (isset($data['expected_lock_version'])) {
                $this->assertExpectedSnapshot($document, (int) $data['expected_lock_version']);
            }
            if ($document->status !== FinanceConstants::STATUS_DRAFT) throw ValidationException::withMessages(['status' => '只有草稿资金单可以编辑。']);
            $changes = collect($data)->only(['business_date', 'finance_account_id', 'amount', 'external_reference_no', 'remark', 'platform_fee_amount', 'platform_fee_account_id', 'platform_fee_type', 'purchase_order_allocation_reason'])->all();
            if ($purchaseOrders !== null) $changes['purchase_order_allocations'] = $purchaseOrders;
            if ($draftItems !== null) {
                $this->validateDraftSources($document, $draftItems);
                $changes['draft_allocation_items'] = $draftItems;
            }
            if (array_key_exists('payment_method_id', $data) || array_key_exists('payment_method', $data)) {
                $method = $this->paymentMethods->resolveForFinance(
                    $data['payment_method_id'] ?? $data['payment_method'],
                    $document->direction
                );
                $changes['payment_method'] = $method->method_code;
                $changes['payment_method_id'] = $method->id;
                $changes['payment_method_snapshot'] = $this->paymentMethods->snapshot($method);
            }
            if (isset($changes['amount'])) {
                $changes['amount'] = Money::settle((string) $changes['amount']);
                if (Money::compare($changes['amount'], '0') <= 0) throw ValidationException::withMessages(['amount' => '收付金额必须大于 0。']);
            }
            $currency = $this->rates->assertEnabledCurrency((string) $document->currency)->currency_code;
            $account = $this->accounts->enabledAccount($changes['finance_account_id'] ?? $document->finance_account_id, 'finance_account_id', true, $currency);
            if (array_key_exists('business_date', $changes) || array_key_exists('amount', $changes)) {
                $exchange = $this->rates->businessSnapshot($currency, (string) ($changes['business_date'] ?? $document->business_date->toDateString()));
                $changes = [
                    ...$changes,
                    'base_currency' => $exchange['target_currency'],
                    'exchange_rate_id' => $exchange['exchange_rate_id'],
                    'business_exchange_rate' => $exchange['rate'],
                    'exchange_rate_date' => $exchange['rate_date'],
                    'exchange_rate_source' => $exchange['rate_source'],
                    'base_amount' => $this->rates->convert((string) ($changes['amount'] ?? $document->amount), $exchange['rate']),
                ];
            }
            $fee = Money::settle((string) ($changes['platform_fee_amount'] ?? $document->platform_fee_amount));
            $amount = Money::settle((string) ($changes['amount'] ?? $document->amount));
            if (Money::compare($fee, '0') < 0 || Money::compare($fee, $amount) >= 0) throw ValidationException::withMessages(['platform_fee_amount' => '平台手续费必须大于等于零且小于收付款金额。']);
            if (Money::compare($fee, '0') > 0) {
                $feeAccount = $this->accounts->enabledAccount($changes['platform_fee_account_id'] ?? $document->platform_fee_account_id ?? $account->id, 'platform_fee_account_id', true, $currency);
                $changes['platform_fee_type'] = $this->settings->resolveFeeType($changes['platform_fee_type'] ?? $document->platform_fee_type);
                $rate = $changes['business_exchange_rate'] ?? $document->business_exchange_rate;
                $changes = [...$changes, 'platform_fee_currency' => $feeAccount->currency, 'platform_fee_account_id' => $feeAccount->id, 'platform_fee_base_amount' => $this->rates->convert($fee, (string) $rate)];
            } else {
                $changes = [...$changes, 'platform_fee_currency' => null, 'platform_fee_account_id' => null, 'platform_fee_base_amount' => '0.0000', 'platform_fee_type' => null];
            }
            $changes['platform_fee_amount'] = $fee;
            $document->fill($changes);
            $this->purchasePurposes->validateDraft($document, $purchaseOrders ?? $this->purchasePurposes->normalize($document->purchase_order_allocations ?? []));
            $document->lock_version = DB::raw('lock_version + 1');
            $document->save();
            $this->log($document, 'update_draft', FinanceConstants::STATUS_DRAFT, FinanceConstants::STATUS_DRAFT, $operatorId, $operatorName, '修改资金单据草稿');
            return $document->fresh(['account', 'allocations', 'attachments', 'logs']);
        }, 5);
    }

    public function assertExpectedSnapshot(FinanceCashDocument $document, int $expectedVersion, ?string $expectedAmount = null): void
    {
        // 表单按分展示，历史草稿可能仍有四位小数。金额和最终入账采用同一舍入口径，版本始终严格比较。
        if ((int) $document->lock_version !== $expectedVersion
            || ($expectedAmount !== null && Money::settle((string) $document->amount) !== Money::settle($expectedAmount))) {
            abort(409, '单据内容或金额已变更，请刷新后核对再操作。');
        }
    }

    public function confirm(int $id, ?int $operatorId, ?string $operatorName, bool $deferPurchaseBalanceCheck = false): FinanceCashDocument
    {
        return DB::transaction(function () use ($id, $operatorId, $operatorName, $deferPurchaseBalanceCheck): FinanceCashDocument {
            $document = FinanceCashDocument::query()->lockForUpdate()->findOrFail($id);
            if ($document->status !== FinanceConstants::STATUS_DRAFT) throw ValidationException::withMessages(['status' => '只有草稿资金单可以确认。']);
            $this->accounts->enabledAccount($document->finance_account_id, 'finance_account_id', true, $document->currency);
            $method = $this->paymentMethods->resolveForFinance(
                $document->payment_method_id ?: $document->payment_method,
                $document->direction
            );
            // The draft rate is only a preview. Confirmation fixes the final
            // historical snapshot so later rate changes cannot recalculate it.
            $exchange = $this->rates->businessSnapshot((string) $document->currency, $document->business_date->toDateString());
            $document->amount = Money::settle((string) $document->amount);
            $document->platform_fee_amount = Money::settle((string) ($document->platform_fee_amount ?? 0));
            if (Money::compare($document->amount, '0') <= 0 || Money::compare($document->platform_fee_amount, $document->amount) >= 0) {
                throw ValidationException::withMessages(['amount' => '按分结算后收付金额必须大于零且大于手续费，请调整草稿金额。']);
            }
            $feeAccount = Money::compare((string) $document->platform_fee_amount, '0') > 0
                ? $this->accounts->enabledAccount($document->platform_fee_account_id ?: $document->finance_account_id, 'platform_fee_account_id', true, $document->currency)
                : null;
            $baseAmount = $this->rates->convert((string) $document->amount, $exchange['rate']);
            if ($feeAccount) $document->platform_fee_type = $this->settings->resolveFeeType($document->platform_fee_type);
            $this->purchasePurposes->freezeForConfirmation($document, $operatorId, $operatorName);
            $document->update([
                'base_currency' => $exchange['target_currency'], 'exchange_rate_id' => $exchange['exchange_rate_id'],
                'business_exchange_rate' => $exchange['rate'], 'exchange_rate_date' => $exchange['rate_date'],
                'exchange_rate_source' => $exchange['rate_source'], 'base_amount' => $baseAmount,
                'status' => FinanceConstants::STATUS_CONFIRMED, 'confirmed_by' => $operatorId, 'confirmed_at' => now(), 'lock_version' => DB::raw('lock_version + 1'),
                'payment_method' => $method->method_code,
                'payment_method_id' => $method->id,
                'payment_method_snapshot' => [...$this->paymentMethods->snapshot($method), 'frozen_at' => now()->toISOString()],
                'draft_allocation_items' => [],
            ]);
            $this->ledger->append([
                'finance_account_id' => $document->finance_account_id, 'movement_type' => 'cash_document', 'source_type' => 'cash_document', 'source_id' => $document->id,
                'direction' => $document->direction === FinanceConstants::DIRECTION_RECEIPT ? 'in' : 'out', 'currency' => $document->currency,
                'original_amount' => $document->amount, 'base_currency' => $exchange['target_currency'], 'base_amount' => $baseAmount,
                'business_date' => $document->business_date, 'status' => 'confirmed', 'created_by' => $operatorId,
            ]);
            if ($feeAccount) {
                $feeBase = $this->rates->convert((string) $document->platform_fee_amount, $exchange['rate']);
                $fee = FinancePlatformFee::create(['fee_no' => $this->numbers->next('finance_platform_fee', 'FF'), 'finance_account_id' => $feeAccount->id, 'cash_document_id' => $document->id, 'currency' => $feeAccount->currency, 'amount' => $document->platform_fee_amount, 'base_currency' => $exchange['target_currency'], 'exchange_rate_id' => $exchange['exchange_rate_id'], 'exchange_rate' => $exchange['rate'], 'base_amount' => $feeBase, 'fee_type' => $document->platform_fee_type, 'business_date' => $document->business_date, 'status' => 'confirmed', 'created_by' => $operatorId]);
                $this->ledger->append(['finance_account_id' => $feeAccount->id, 'movement_type' => 'platform_fee', 'source_type' => 'platform_fee', 'source_id' => $fee->id, 'direction' => 'out', 'currency' => $feeAccount->currency, 'original_amount' => $fee->amount, 'base_currency' => $exchange['target_currency'], 'base_amount' => $feeBase, 'business_date' => $document->business_date, 'status' => 'confirmed', 'created_by' => $operatorId]);
                $document->update(['platform_fee_base_amount' => $feeBase]);
            }
            $this->log($document, 'confirm', FinanceConstants::STATUS_DRAFT, FinanceConstants::STATUS_CONFIRMED, $operatorId, $operatorName, '确认真实资金事实');
            // A return refund may acquire its official return allocation in the
            // same outer confirmation transaction; validate its net balance last.
            if (! $deferPurchaseBalanceCheck) $this->purchasePurposes->assertNetAvailableForCash($document->id);
            return $document->fresh(['account', 'allocations', 'attachments', 'logs']);
        }, 5);
    }

    public function void(int $id, string $reason, ?int $operatorId, ?string $operatorName): FinanceCashDocument
    {
        return DB::transaction(function () use ($id, $reason, $operatorId, $operatorName): FinanceCashDocument {
            $document = FinanceCashDocument::query()->lockForUpdate()->findOrFail($id);
            if ($document->status !== FinanceConstants::STATUS_CONFIRMED) throw ValidationException::withMessages(['status' => '只有已确认资金单可以作废。']);
            if ($document->allocations()->where('status', FinanceConstants::ALLOCATION_ACTIVE)->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages(['allocations' => '资金单仍有有效核销，必须先撤销核销再作废。']);
            }
            if (trim($reason) === '') throw ValidationException::withMessages(['void_reason' => '作废必须填写原因。']);
            $document->update(['status' => FinanceConstants::STATUS_VOIDED, 'voided_by' => $operatorId, 'voided_at' => now(), 'void_reason' => $reason, 'lock_version' => DB::raw('lock_version + 1')]);
            FinanceAccountMovement::query()->where('source_type', 'cash_document')->where('source_id', $document->id)->where('status', 'confirmed')->update(['status' => 'voided']);
            $feeIds = FinancePlatformFee::query()->where('cash_document_id', $document->id)->where('status', 'confirmed')->pluck('id');
            FinancePlatformFee::query()->whereIn('id', $feeIds)->update(['status' => 'voided']);
            FinanceAccountMovement::query()->where('source_type', 'platform_fee')->whereIn('source_id', $feeIds)->where('status', 'confirmed')->update(['status' => 'voided']);
            $this->log($document, 'void', FinanceConstants::STATUS_CONFIRMED, FinanceConstants::STATUS_VOIDED, $operatorId, $operatorName, $reason);
            $this->purchasePurposes->assertNetAvailableForCash($document->id);
            return $document->fresh(['account', 'allocations', 'attachments', 'logs']);
        }, 5);
    }

    private function log(FinanceCashDocument $document, string $action, ?string $from, ?string $to, ?int $operatorId, ?string $operatorName, string $content): void
    {
        FinanceOperationLog::create([
            'document_type' => 'cash_document', 'document_id' => $document->id, 'action' => $action,
            'from_status' => $from, 'to_status' => $to,
            'fact_snapshot' => ['document_no' => $document->document_no, 'direction' => $document->direction, 'amount' => (string) $document->amount, 'currency' => $document->currency],
            'operator_id' => $operatorId, 'operator_name' => $operatorName, 'content' => $content,
        ]);
    }

    private function normalizeDraftItems(mixed $items): array
    {
        Validator::make(['draft_allocation_items' => $items], FinanceAllocationApplicationService::itemRules('draft_allocation_items', 'present|array|max:100'))->validate();
        return array_map(fn (array $row): array => [
            'source_business_type' => $row['source_business_type'],
            'source_document_id' => (int) $row['source_document_id'],
            'source_line_id' => isset($row['source_line_id']) ? (int) $row['source_line_id'] : null,
            'allocated_amount' => $this->allocations->amountForRow($row),
            'idempotency_key' => $row['idempotency_key'],
        ], $items);
    }

    private function validateDraftSources(FinanceCashDocument $document, array $items): void
    {
        app(SalesCancellationService::class)->assertRefundIntents($document, $items);
        // Draft rows are intent only: validate identity and source eligibility,
        // but reserve no balance. Allocation rechecks amounts under its locks
        // when the caller explicitly supplies items to confirmation.
        foreach ($items as $row) $this->allocations->sourceForDocument($document, $row);
    }
}
