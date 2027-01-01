<?php

namespace App\Services\Erp;

use App\Domain\Finance\FinanceConstants;
use App\Models\Erp\FinanceAccount;
use App\Models\Erp\FinanceAccountMovement;
use App\Models\Erp\FinanceAccountTransfer;
use App\Models\Erp\FinanceCashDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinanceAccountApplicationService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly FinanceExchangeRateService $rates,
        private readonly SystemSettingService $settings,
    ) {}

    public function create(array $data, ?int $operatorId): FinanceAccount
    {
        return DB::transaction(function () use ($data, $operatorId): FinanceAccount {
            $this->assertAccountType($data['account_type']);
            $currency = $this->rates->assertEnabledCurrency($data['currency'] ?? 'CNY')->currency_code;
            $number = $this->numbers->reservedNumber($data['reservation_token'], 'finance_account', $operatorId, $data['creation_session_id'] ?? null);
            $account = FinanceAccount::create([
                'account_no' => $number, 'account_name' => trim($data['account_name']),
                'account_type' => $data['account_type'], 'bank_name' => $data['bank_name'] ?? null,
                'bank_account_no' => $data['bank_account_no'] ?? null, 'currency' => $currency,
                'status' => $data['status'] ?? 'enabled', 'sort' => $data['sort'] ?? 0,
                'remark' => $data['remark'] ?? null, 'created_by' => $operatorId, 'updated_by' => $operatorId,
            ]);
            $this->numbers->consume($data['reservation_token'], 'finance_account', $number, $operatorId, 'finance_account', $account->id);
            return $account;
        }, 5);
    }

    public function update(int $id, array $data, ?int $operatorId): FinanceAccount
    {
        return DB::transaction(function () use ($id, $data, $operatorId): FinanceAccount {
            $account = FinanceAccount::query()->lockForUpdate()->findOrFail($id);
            if (isset($data['account_type']) && $data['account_type'] !== $account->account_type) {
                $this->assertAccountType($data['account_type']);
            }
            // 账户表及 PC 表单使用 currency，传入币种档案的 currency_code 时也必须走同一校验。
            if (isset($data['currency_code'])) {
                if (isset($data['currency']) && strcasecmp(trim($data['currency']), trim($data['currency_code'])) !== 0) {
                    throw ValidationException::withMessages(['currency' => '账户币种参数不一致，请重新选择。']);
                }
                $data['currency'] = $data['currency_code'];
            }
            if (array_key_exists('currency', $data)) {
                $data['currency'] = $this->rates->assertEnabledCurrency($data['currency'])->currency_code;
                if ($data['currency'] !== $account->currency) {
                    // 新增或改绑草稿也必须先锁住相应账户。这里在取得账户锁后查引用，
                    // 不再反向锁单据，避免和确认时的“单据 → 账户”锁顺序冲突。
                    if (FinanceCashDocument::query()->where('status', FinanceConstants::STATUS_DRAFT)
                        ->where(fn ($query) => $query->where('finance_account_id', $id)->orWhere('platform_fee_account_id', $id))->exists()
                        || FinanceAccountTransfer::query()->where('status', FinanceConstants::STATUS_DRAFT)
                            ->where(fn ($query) => $query->where('source_account_id', $id)->orWhere('target_account_id', $id)->orWhere('fee_account_id', $id))->exists()) {
                        throw ValidationException::withMessages(['currency' => '该账户已被收付款或转账草稿引用，请先处理相关草稿后再变更币种。']);
                    }
                    if (FinanceAccountMovement::query()->where('finance_account_id', $id)->exists()) {
                        throw ValidationException::withMessages(['currency' => '已产生资金流水的账户不能变更币种；请新建对应币种的资金账户。']);
                    }
                    // 仅登记也会冻结实付或退款币种，不能仅凭没有流水就允许改币。
                    if (DB::table('erp_payment_requests')->where('pay_account_id', $id)
                        ->whereNotIn('status', ['withdrawn', 'rejected'])->exists()
                        || DB::table('erp_payment_request_refunds')->where('refund_account_id', $id)->exists()) {
                        throw ValidationException::withMessages(['currency' => '该账户已被付款申请或退款记录引用，不能变更币种，请新建对应币种的资金账户。']);
                    }
                }
            }
            $account->update(array_filter([
                'account_name' => $data['account_name'] ?? null, 'account_type' => $data['account_type'] ?? null,
                'bank_name' => $data['bank_name'] ?? null, 'bank_account_no' => $data['bank_account_no'] ?? null,
                'currency' => $data['currency'] ?? null, 'sort' => $data['sort'] ?? null,
                'remark' => $data['remark'] ?? null, 'updated_by' => $operatorId,
            ], fn ($value) => $value !== null));
            return $account->fresh();
        }, 5);
    }

    private function assertAccountType(string $code): void
    {
        if (!in_array($code, array_column($this->settings->financeAccountTypes(true), 'code'), true)) {
            throw ValidationException::withMessages(['account_type' => '账户类型不存在或已停用，请重新选择。']);
        }
    }

    /** 预览可只读，保存和入账必须在事务内锁住账户后核对状态及原币。 */
    public function enabledAccount(int $id, string $field, bool $forUpdate, ?string $currency = null): FinanceAccount
    {
        $account = FinanceAccount::query()->when($forUpdate, fn ($query) => $query->lockForUpdate())->find($id);
        $label = match ($field) {
            'source_account_id' => '转出账户',
            'target_account_id' => '转入账户',
            'fee_account_id', 'platform_fee_account_id' => '手续费账户',
            default => '资金账户',
        };
        if ($account?->status !== 'enabled') {
            throw ValidationException::withMessages([$field => $label.'不存在或已停用，请重新选择。']);
        }
        if ($currency !== null && $account->currency !== $currency) {
            throw ValidationException::withMessages([$field => $label.'币种与单据币种不一致，请重新核对。']);
        }
        return $account;
    }

    public function setStatus(int $id, string $status, ?int $operatorId): FinanceAccount
    {
        if (!in_array($status, ['enabled', 'disabled'], true)) throw ValidationException::withMessages(['status' => '账户状态无效。']);
        return DB::transaction(function () use ($id, $status, $operatorId): FinanceAccount {
            $account = FinanceAccount::query()->lockForUpdate()->findOrFail($id);
            $account->update(['status' => $status, 'updated_by' => $operatorId]);
            return $account->fresh();
        }, 5);
    }
}
