<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Domain\Finance\FinanceConstants;
use App\Domain\Finance\Money;
use App\Http\Controllers\Controller;
use App\Models\Erp\FinanceAccount;
use App\Models\Erp\FinanceAllocation;
use App\Models\Erp\FinanceAttachment;
use App\Models\Erp\FinanceCashDocument;
use App\Models\Erp\FinanceCurrency;
use App\Models\Erp\FinanceExchangeRate;
use App\Models\Erp\FinanceAccountTransfer;
use App\Models\Erp\FinanceInvoice;
use App\Models\Erp\FinanceInvoiceAllocation;
use App\Models\Erp\PaymentMethod;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\CounterpartyBalanceService;
use App\Services\Erp\FinanceAccountApplicationService;
use App\Services\Erp\FinanceAllocationApplicationService;
use App\Services\Erp\FinanceAttachmentApplicationService;
use App\Services\Erp\FinanceDraftDeletionApplicationService;
use App\Services\Erp\FinanceBusinessSourceResolver;
use App\Services\Erp\FinanceBusinessSourceQueryService;
use App\Services\Erp\PurchasePayableQueryService;
use App\Services\Erp\PurchaseActualAmountApplicationService;
use App\Services\Erp\FinanceInvoiceQueryService;
use App\Services\Erp\FinanceInvoiceApplicationService;
use App\Services\Erp\FinanceCashDocumentApplicationService;
use App\Services\Erp\FinanceCashConfirmationApplicationService;
use App\Services\Erp\FinanceCashPurchaseAllocationApplicationService;
use App\Services\Erp\FinanceCurrencyApplicationService;
use App\Services\Erp\FinanceExchangeRateApplicationService;
use App\Services\Erp\FinanceAccountTransferApplicationService;
use App\Services\Erp\FinanceAccountLedgerService;
use App\Services\Erp\PaymentMethodApplicationService;
use App\Services\Erp\SalesFundingPolicyApplicationService;
use App\Services\Erp\SystemSettingService;
use App\Services\Erp\FinanceExchangeRateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FinanceController extends Controller
{
    public function paymentMethods(Request $request)
    {
        $this->authorizeAnyPermission($request, [
            'finance.payment_method.view', 'finance.payment_method.manage',
            'finance.receipt.view', 'finance.receipt.create',
            'finance.payment.view', 'finance.payment.create',
        ]);
        $data = $request->validate([
            'status' => 'nullable|in:enabled,disabled',
            'usage' => 'nullable|in:sales,receipt,payment',
            'keyword' => 'nullable|string|max:120',
            'ids' => 'nullable|array|max:1000',
            'ids.*' => 'required|integer|min:1|distinct',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $query = PaymentMethod::query()->orderBy('sort')->orderBy('id');
        if (! empty($data['status'])) $query->where('status', $data['status']);
        if (! empty($data['usage'])) $query->where('available_for_'.$data['usage'], true);
        if (isset($data['ids'])) $query->whereIn('id', $data['ids']);
        if ($keyword = trim((string) ($data['keyword'] ?? ''))) {
            $query->where(fn ($q) => $q->where('method_code', 'like', "%{$keyword}%")
                ->orWhere('method_name', 'like', "%{$keyword}%"));
        }
        $stats = $request->boolean('include_stats') ? [
            'enabled' => (clone $query)->where('status', 'enabled')->count(),
            'sales' => (clone $query)->where('available_for_sales', true)->count(),
            'payment' => (clone $query)->where('available_for_payment', true)->count(),
        ] : null;
        $page = $query->paginate(isset($data['ids']) ? max(1, count($data['ids'])) : $this->perPage($request));
        return response()->json([...$page->toArray(), ...($stats === null ? [] : ['stats' => $stats])]);
    }

    public function storePaymentMethod(Request $request, PaymentMethodApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.payment_method.manage');
        return response()->json(['data' => $service->create($this->validatePaymentMethod($request, true), $user->legacy_id)], 201);
    }

    public function updatePaymentMethod(Request $request, int $id, PaymentMethodApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.payment_method.manage');
        return response()->json(['data' => $service->update($id, $this->validatePaymentMethod($request, false), $user->legacy_id)]);
    }

    public function paymentMethodStatus(Request $request, int $id, PaymentMethodApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.payment_method.manage');
        $data = $request->validate(['status' => 'required|in:enabled,disabled', 'expected_version' => 'required|integer|min:1']);
        return response()->json(['data' => $service->setStatus($id, $data['status'], $data['expected_version'], $user->legacy_id)]);
    }

    public function fundingPolicies(Request $request)
    {
        $this->authorizeAnyPermission($request, [
            'sales_order.view', 'sales_order.funding_policy.manage',
            'finance.receipt.view', 'finance.payment.view',
        ]);
        $data = $request->validate(['status' => 'nullable|in:enabled,disabled', 'keyword' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
        $query = \App\Models\Erp\SalesFundingPolicy::query()->orderBy('id');
        if (! empty($data['status'])) $query->where('status', $data['status']);
        if ($keyword = trim((string) ($data['keyword'] ?? ''))) {
            $query->where(fn ($q) => $q->where('policy_code', 'like', "%{$keyword}%")->orWhere('policy_name', 'like', "%{$keyword}%"));
        }
        return response()->json($query->paginate($this->perPage($request)));
    }

    public function storeFundingPolicy(Request $request, SalesFundingPolicyApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'sales_order.funding_policy.manage');
        return response()->json(['data' => $service->create($this->validateFundingPolicy($request, true), $user->legacy_id)], 201);
    }

    public function updateFundingPolicy(Request $request, int $id, SalesFundingPolicyApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'sales_order.funding_policy.manage');
        return response()->json(['data' => $service->update($id, $this->validateFundingPolicy($request, false), $user->legacy_id)]);
    }

    public function fundingPolicyStatus(Request $request, int $id, SalesFundingPolicyApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'sales_order.funding_policy.manage');
        $data = $request->validate(['status' => 'required|in:enabled,disabled', 'expected_version' => 'required|integer|min:1']);
        return response()->json(['data' => $service->setStatus($id, $data['status'], $data['expected_version'], $user->legacy_id)]);
    }

    public function currencies(Request $request)
    {
        $this->authorizePermission($request, 'finance.view');
        $selected = $request->validate(['ids' => 'nullable|array|max:1000', 'ids.*' => 'required|string|max:10|distinct']);
        $query = FinanceCurrency::query()->orderByDesc('is_base')->orderBy('sort')->orderBy('currency_code');
        if (isset($selected['ids'])) $query->whereIn('currency_code', $selected['ids']);
        if ($request->filled('status')) $query->where('status', $request->string('status'));
        if ($keyword = trim((string) $request->input('keyword'))) $query->where(fn ($q) => $q->where('currency_code', 'like', "%{$keyword}%")->orWhere('currency_name', 'like', "%{$keyword}%"));
        return response()->json($query->paginate(isset($selected['ids']) ? max(1, count($selected['ids'])) : $this->perPage($request)));
    }

    public function storeCurrency(Request $request, FinanceCurrencyApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.account.manage');
        $data = $request->validate(['currency_code' => 'required|string|max:10', 'currency_name' => 'required|string|max:60', 'symbol' => 'nullable|string|max:12', 'decimal_places' => 'nullable|integer|min:0|max:6', 'is_base' => 'nullable|boolean', 'status' => 'nullable|in:enabled,disabled', 'sort' => 'nullable|integer|min:0|max:9999', 'remark' => 'nullable|string|max:1000']);
        return response()->json(['data' => $service->create($data, $user->legacy_id)], 201);
    }

    public function updateCurrency(Request $request, int $id, FinanceCurrencyApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.account.manage');
        $data = $request->validate(['currency_code' => 'sometimes|string|max:10', 'currency_name' => 'sometimes|required|string|max:60', 'symbol' => 'nullable|string|max:12', 'decimal_places' => 'nullable|integer|min:0|max:6', 'is_base' => 'nullable|boolean', 'status' => 'nullable|in:enabled,disabled', 'sort' => 'nullable|integer|min:0|max:9999', 'remark' => 'nullable|string|max:1000']);
        return response()->json(['data' => $service->update($id, $data, $user->legacy_id)]);
    }

    public function exchangeRates(Request $request)
    {
        $this->authorizePermission($request, 'finance.view');
        $query = FinanceExchangeRate::query()->latest('effective_at')->latest('id');
        foreach (['source_currency', 'target_currency', 'rate_type', 'status'] as $field) {
            if ($request->filled($field)) $query->where($field, in_array($field, ['source_currency', 'target_currency'], true) ? strtoupper((string) $request->input($field)) : (string) $request->input($field));
        }
        return response()->json($query->paginate($this->perPage($request)));
    }

    /**
     * Master-rate versions and actual FX settlements intentionally remain
     * distinct source records. This read model lets the history page place
     * both on one paginated timeline without making actual settlements
     * editable rate-master rows.
     */
    public function exchangeRateHistory(Request $request)
    {
        $this->authorizePermission($request, 'finance.view');
        $master = FinanceExchangeRate::query()->selectRaw("id as record_id, 'rate_master' as record_type, source_currency, target_currency, rate, rate_type, effective_at, source, status, 0 as business_reference_count, NULL as source_document_no, NULL as source_document_id, created_at");
        $actual = FinanceAccountTransfer::query()->whereColumn('source_currency', '<>', 'target_currency')->selectRaw("id as record_id, 'actual_settlement' as record_type, source_currency, target_currency, actual_exchange_rate as rate, 'actual_settlement' as rate_type, business_date as effective_at, 'fx_settlement' as source, 'frozen' as status, 1 as business_reference_count, transfer_no as source_document_no, id as source_document_id, created_at");
        $query = DB::query()->fromSub($master->unionAll($actual), 'finance_rate_history');
        foreach (['source_currency', 'target_currency', 'rate_type', 'status', 'source'] as $field) {
            if ($request->filled($field)) $query->where($field, in_array($field, ['source_currency', 'target_currency'], true) ? strtoupper((string) $request->input($field)) : (string) $request->input($field));
        }
        if ($request->filled('effective_start')) $query->whereDate('effective_at', '>=', $request->date('effective_start'));
        if ($request->filled('effective_end')) $query->whereDate('effective_at', '<=', $request->date('effective_end'));
        return response()->json($query->orderByDesc('effective_at')->orderByDesc('record_id')->paginate($this->perPage($request)));
    }

    public function storeExchangeRate(Request $request, FinanceExchangeRateApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.account.manage');
        $data = $request->validate(['source_currency' => 'required|string|max:10', 'target_currency' => 'required|string|max:10', 'rate' => ['required', 'regex:/^\d+(\.\d{1,10})?$/'], 'rate_type' => 'required|in:business,valuation', 'source' => 'required|in:manual,external,bank,platform', 'effective_at' => 'required|date', 'remark' => 'nullable|string|max:1000']);
        return response()->json(['data' => $service->create($data, $user->legacy_id)], 201);
    }

    public function disableExchangeRate(Request $request, int $id, FinanceExchangeRateApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.account.manage');
        return response()->json(['data' => $service->disable($id, $user->legacy_id)]);
    }

    public function accounts(Request $request)
    {
        $this->authorizePermission($request, 'finance.view');
        $selected = $request->validate(['ids' => 'nullable|array|max:1000', 'ids.*' => 'required|integer|min:1|distinct']);
        // 余额由已确认的账户流水实时汇总（与 FinanceAccountLedgerService::carryingBalance 口径一致），不另存余额字段。
        $query = FinanceAccount::query()->withExists('movements')
            ->addSelect(['current_balance' => DB::table('erp_finance_account_movements')
                ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN original_amount ELSE -original_amount END), 0)")
                ->whereColumn('finance_account_id', 'erp_finance_accounts.id')
                ->where('status', 'confirmed')])
            ->orderBy('sort')->orderByDesc('id');
        if (isset($selected['ids'])) $query->whereIn('id', $selected['ids']);
        if ($request->filled('status')) $query->where('status', $request->string('status'));
        if ($request->filled('account_type')) $query->where('account_type', $request->string('account_type'));
        if ($request->filled('currency')) $query->where('currency', $request->string('currency'));
        if ($accountName = trim((string) $request->input('account_name'))) $query->where('account_name', 'like', "%{$accountName}%");
        if ($keyword = trim((string) $request->input('keyword'))) $query->where(fn ($q) => $q->where('account_no', 'like', "%{$keyword}%")->orWhere('account_name', 'like', "%{$keyword}%")->orWhere('bank_account_no', 'like', "%{$keyword}%"));
        return response()->json($query->paginate(isset($selected['ids']) ? max(1, count($selected['ids'])) : $this->perPage($request)));
    }

    public function storeAccount(Request $request, FinanceAccountApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.account.manage');
        $data = $request->validate([
            'reservation_token' => 'required|string', 'creation_session_id' => 'required|string|max:100',
            'account_name' => 'required|string|max:160', 'account_type' => ['required', 'string', Rule::in(array_column(app(SystemSettingService::class)->financeAccountTypes(true), 'code'))],
            'bank_name' => 'nullable|string|max:160', 'bank_account_no' => 'nullable|string|max:120',
            'currency' => 'required|string|max:10', 'status' => 'nullable|in:enabled,disabled', 'sort' => 'nullable|integer|min:0|max:9999', 'remark' => 'nullable|string|max:1000',
        ]);
        return response()->json(['data' => $service->create($data, $user->legacy_id)], 201);
    }

    public function updateAccount(Request $request, int $id, FinanceAccountApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.account.manage');
        $data = $request->validate([
            'account_name' => 'sometimes|required|string|max:160', 'account_type' => [
                'sometimes', 'required', 'string', Rule::in([
                    ...array_column(app(SystemSettingService::class)->financeAccountTypes(true), 'code'),
                    FinanceAccount::findOrFail($id)->account_type,
                ]),
            ],
            'bank_name' => 'nullable|string|max:160', 'bank_account_no' => 'nullable|string|max:120', 'currency' => 'sometimes|required|string|max:10',
            'currency_code' => 'sometimes|required|string|max:10',
            'sort' => 'nullable|integer|min:0|max:9999', 'remark' => 'nullable|string|max:1000',
        ]);
        return response()->json(['data' => $service->update($id, $data, $user->legacy_id)]);
    }

    public function accountStatus(Request $request, int $id, FinanceAccountApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.account.manage');
        $data = $request->validate(['status' => 'required|in:enabled,disabled']);
        return response()->json(['data' => $service->setStatus($id, $data['status'], $user->legacy_id)]);
    }

    public function accountValuation(Request $request, int $id, FinanceAccountLedgerService $ledger, FinanceExchangeRateService $rates)
    {
        $this->authorizePermission($request, 'finance.view');
        $account = FinanceAccount::findOrFail($id);
        $data = $request->validate(['valuation_date' => 'nullable|date']);
        return response()->json(['data' => [...$ledger->carryingBalance($account->id), 'valuation' => $ledger->valuation($account->id, $account->currency, $data['valuation_date'] ?? now()->toDateString(), $rates)]]);
    }

    /**
     * A valuation is an accounting view, never a replacement for the
     * original-currency ledger. Missing rate rows are returned explicitly so
     * the user can complete the valuation instead of seeing a fabricated zero.
     */
    public function accountValuations(Request $request, FinanceAccountLedgerService $ledger, FinanceExchangeRateService $rates)
    {
        $this->authorizePermission($request, 'finance.view');
        $data = $request->validate(['valuation_date' => 'nullable|date', 'currency' => 'nullable|string|max:10', 'status' => 'nullable|in:enabled,disabled', 'keyword' => 'nullable|string|max:160']);
        $query = FinanceAccount::query()->orderBy('sort')->orderBy('id');
        if (!empty($data['currency'])) $query->where('currency', strtoupper($data['currency']));
        if (!empty($data['status'])) $query->where('status', $data['status']);
        if (!empty($data['keyword'])) {
            $keyword = trim((string) $data['keyword']);
            $query->where(fn ($q) => $q->where('account_no', 'like', "%{$keyword}%")
                ->orWhere('account_name', 'like', "%{$keyword}%")
                ->orWhere('bank_name', 'like', "%{$keyword}%"));
        }
        $date = $data['valuation_date'] ?? now()->toDateString();
        $baseCurrency = $rates->baseCurrency()->currency_code;
        $evaluate = function (FinanceAccount $account) use ($ledger, $rates, $date, $baseCurrency) {
            $carrying = $ledger->carryingBalance($account->id);
            if ($account->currency === $baseCurrency) {
                return ['account' => $account, 'valuation_status' => 'base_currency', 'block_reason' => null, 'original_balance' => $carrying['original_balance'], 'carrying_base_amount' => $carrying['base_balance'], 'valuation_date' => $date, 'valuation_rate' => null, 'current_base_valuation' => $carrying['original_balance'], 'unrealized_fx_gain_loss' => '0.0000'];
            }
            if (Money::compare($carrying['original_balance'], '0') === 0) {
                return ['account' => $account, 'valuation_status' => 'zero_balance', 'block_reason' => null, 'original_balance' => '0.0000', 'carrying_base_amount' => $carrying['base_balance'], 'valuation_date' => $date, 'valuation_rate' => null, 'current_base_valuation' => '0.0000', 'unrealized_fx_gain_loss' => '0.0000'];
            }
            try {
                $valuation = $ledger->valuation($account->id, $account->currency, $date, $rates);
                return ['account' => $account, 'valuation_status' => 'complete', 'block_reason' => null, ...$valuation];
            } catch (ValidationException $exception) {
                return ['account' => $account, 'valuation_status' => 'missing_rate', 'block_reason' => collect($exception->errors())->flatten()->first(), 'original_balance' => $carrying['original_balance'], 'carrying_base_amount' => $carrying['base_balance'], 'valuation_date' => $date, 'valuation_rate' => null, 'current_base_valuation' => null, 'unrealized_fx_gain_loss' => null];
            }
        };
        // The table remains paginated, while the header totals deliberately
        // cover every successfully valued account in the current filter. A
        // missing-rate account must never silently turn the totals into zero.
        $summaryRows = (clone $query)->get()->map($evaluate);
        $completeRows = $summaryRows->filter(fn (array $row) => $row['valuation_status'] !== 'missing_rate');
        $complete = $completeRows->count();
        $incomplete = $summaryRows->where('valuation_status', 'missing_rate')->count();
        $currentBaseTotal = $completeRows->reduce(fn (string $sum, array $row) => Money::add($sum, $row['current_base_valuation']), '0.0000');
        $carryingBaseTotal = $completeRows->reduce(fn (string $sum, array $row) => Money::add($sum, $row['carrying_base_amount']), '0.0000');
        $page = $query->paginate($this->perPage($request));
        $page->setCollection($page->getCollection()->map($evaluate));
        return response()->json([...$page->toArray(), 'summary' => [
            'valuation_date' => $date, 'base_currency' => $baseCurrency,
            'foreign_count' => $summaryRows->filter(fn (array $row) => $row['account']->currency !== $baseCurrency)->count(),
            'complete_accounts' => $complete, 'missing_rate_accounts' => $incomplete, 'valuation_complete' => $incomplete === 0,
            'current_base_valuation_total' => $currentBaseTotal, 'carrying_base_amount_total' => $carryingBaseTotal,
            'unrealized_fx_gain_loss_total' => Money::sub($currentBaseTotal, $carryingBaseTotal),
        ]]);
    }

    public function transfers(Request $request)
    {
        $this->authorizePermission($request, 'finance.view');
        $query = FinanceAccountTransfer::query();
        foreach (['source_account_id', 'target_account_id', 'source_currency', 'target_currency', 'status'] as $field) if ($request->filled($field)) $query->where($field, $request->input($field));
        if ($request->filled('business_date_start')) $query->whereDate('business_date', '>=', $request->input('business_date_start'));
        if ($request->filled('business_date_end')) $query->whereDate('business_date', '<=', $request->input('business_date_end'));
        if ($keyword = trim((string) $request->input('keyword'))) {
            $query->where(function ($builder) use ($keyword): void {
                $builder->where('transfer_no', 'like', "%{$keyword}%")
                    ->orWhere('remark', 'like', "%{$keyword}%")
                    ->orWhereHas('sourceAccount', fn ($account) => $account->where('account_no', 'like', "%{$keyword}%")->orWhere('account_name', 'like', "%{$keyword}%"))
                    ->orWhereHas('targetAccount', fn ($account) => $account->where('account_no', 'like', "%{$keyword}%")->orWhere('account_name', 'like', "%{$keyword}%"));
            });
        }
        $summary = (clone $query)->selectRaw('status, count(*) as record_count')->groupBy('status')->pluck('record_count', 'status');
        $page = $query->with(['sourceAccount', 'targetAccount'])->latest('business_date')->latest('id')->paginate($this->perPage($request));
        $page->setCollection($page->getCollection()->map(fn (FinanceAccountTransfer $transfer) => $this->transferPayload($transfer)));
        return response()->json([...$page->toArray(), 'summary' => [
            'all' => (int) $summary->sum(),
            'draft' => (int) ($summary['draft'] ?? 0),
            'confirmed' => (int) ($summary['confirmed'] ?? 0),
            'voided' => (int) ($summary['voided'] ?? 0),
        ]]);
    }

    public function showTransfer(Request $request, int $id)
    {
        $this->authorizePermission($request, 'finance.view');
        $transfer = FinanceAccountTransfer::query()
            ->with(['sourceAccount', 'targetAccount', 'feeAccount', 'attachments', 'logs'])
            ->findOrFail($id);
        return response()->json(['data' => $this->transferPayload($transfer)]);
    }

    public function storeTransfer(Request $request, FinanceAccountTransferApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.payment.create');
        $data = $this->transferData($request, true);
        return response()->json(['data' => $service->createDraft($data, $user->legacy_id)], 201);
    }

    public function updateTransfer(Request $request, int $id, FinanceAccountTransferApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.payment.create');
        return response()->json(['data' => $service->updateDraft($id, $this->transferData($request, false), $user->legacy_id)]);
    }

    public function previewTransfer(Request $request, FinanceAccountTransferApplicationService $service)
    {
        $this->authorizePermission($request, 'finance.payment.create');
        return response()->json(['data' => $service->preview($this->transferData($request, true))]);
    }

    public function confirmTransfer(Request $request, int $id, FinanceAccountTransferApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.payment.confirm');
        $data = $request->validate(['preview_token' => 'required|string|max:255']);
        return response()->json(['data' => $service->confirm($id, $user->legacy_id, $data['preview_token'])]);
    }

    public function voidTransfer(Request $request, int $id, FinanceAccountTransferApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.payment.void');
        $data = $request->validate(['reason' => 'required|string|max:255']);
        return response()->json(['data' => $service->void($id, $data['reason'], $user->legacy_id)]);
    }

    public function deleteTransferDraft(Request $request, int $id, FinanceDraftDeletionApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.transfer.delete_draft');
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $service->deleteTransfer($id, $data['reason'], $user);
        return response()->json(['message' => '资金转账/换汇草稿已删除。']);
    }

    public function uploadTransferAttachment(Request $request, int $id, FinanceAttachmentApplicationService $service)
    {
        $transfer = FinanceAccountTransfer::findOrFail($id);
        $user = $this->authorizePermission($request, 'finance.payment.create');
        abort_unless($transfer->status === 'draft', 422, '仅草稿资金转账/换汇单允许上传附件。');
        $data = $request->validate(['file' => 'required|file|max:20480', 'attachment_type' => 'nullable|string|max:50']);
        return response()->json(['data' => $service->upload($data['file'], 'account_transfer', $id, $data['attachment_type'] ?? 'settlement_voucher', $user?->legacy_id)], 201);
    }

    public function cashDocuments(Request $request, string $direction)
    {
        $user = app(AuthContextService::class)->currentUser($request);
        abort_unless($user, 401, '未登录或登录已过期。');
        app(\App\Services\Erp\FinanceCashDocumentReadAccessService::class)->assertView($user);
        abort_unless(in_array($direction, FinanceConstants::directions(), true), 404);
        $data = $request->validate(['allocation_status' => 'nullable|in:pending,settled']);
        $query = FinanceCashDocument::query()->with('account')->where('direction', $direction)->latest('business_date')->latest('id');
        foreach (['status', 'party_type', 'currency', 'finance_account_id'] as $field) if ($request->filled($field)) $query->where($field, $request->input($field));
        if ($request->filled('party_id')) $query->where('party_id', $request->integer('party_id'));
        if ($partyKeyword = trim((string) $request->input('party_keyword'))) $query->where('party_name_snapshot', 'like', "%{$partyKeyword}%");
        if ($request->filled('business_date_start')) $query->whereDate('business_date', '>=', $request->date('business_date_start'));
        if ($request->filled('business_date_end')) $query->whereDate('business_date', '<=', $request->date('business_date_end'));
        if ($keyword = trim((string) $request->input('keyword'))) $query->where(fn ($q) => $q->where('document_no', 'like', "%{$keyword}%")->orWhere('party_name_snapshot', 'like', "%{$keyword}%")->orWhere('external_reference_no', 'like', "%{$keyword}%"));
        if (! empty($data['allocation_status'])) {
            $allocated = FinanceAllocation::query()->selectRaw('COALESCE(SUM(allocated_amount), 0)')
                ->whereColumn('cash_document_id', 'erp_finance_cash_documents.id')
                ->where('status', FinanceConstants::ALLOCATION_ACTIVE);
            // Filter before pagination so totals and page membership reflect
            // confirmed cash facts; saved draft intent never consumes money.
            $query->where('status', FinanceConstants::STATUS_CONFIRMED)
                ->where('amount', $data['allocation_status'] === 'pending' ? '>' : '=', $allocated);
        }
        $page = $query->paginate($this->perPage($request));
        // 收款列表仅展示当前页有效核销的销售单号，不将已撤销核销或草稿意向算作已关联。
        $salesOrders = $direction === FinanceConstants::DIRECTION_RECEIPT
            ? FinanceAllocation::query()->whereIn('cash_document_id', $page->getCollection()->modelKeys())
                ->where('status', FinanceConstants::ALLOCATION_ACTIVE)
                ->where('source_business_type', FinanceConstants::SOURCE_SALES_ORDER)
                ->orderBy('id')->get(['cash_document_id', 'source_document_no'])->groupBy('cash_document_id')
            : null;

        return response()->json($page->through(fn ($doc) => [
            ...$this->cashPayload($doc),
            ...($salesOrders === null ? [] : ['sales_order_numbers' => $salesOrders->get($doc->id, collect())
                ->pluck('source_document_no')->filter()->unique()->values()]),
        ]));
    }

    public function showCashDocument(Request $request, int $id)
    {
        $user = app(AuthContextService::class)->currentUser($request);
        abort_unless($user, 401, '未登录或登录已过期。');
        app(\App\Services\Erp\FinanceCashDocumentReadAccessService::class)->assertView($user);
        return response()->json(['data' => $this->cashPayload(FinanceCashDocument::with(['account', 'allocations', 'attachments', 'logs'])->findOrFail($id))]);
    }

    public function storeCashDocument(Request $request, string $direction, FinanceCashDocumentApplicationService $service)
    {
        $permission = $direction === FinanceConstants::DIRECTION_RECEIPT ? 'finance.receipt.create' : 'finance.payment.create';
        $user = $this->authorizePermission($request, $permission);
        $data = $request->validate([
            'reservation_token' => 'required|string', 'creation_session_id' => 'required|string|max:100',
            'party_type' => 'required|in:customer,supplier', 'party_id' => 'required|integer|min:1',
            'business_date' => 'required|date', 'finance_account_id' => 'required|integer|exists:erp_finance_accounts,id',
            'currency' => 'required|string|max:10', 'amount' => ['required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'payment_method_id' => 'required_without:payment_method|integer|exists:erp_payment_methods,id',
            'payment_method' => 'nullable|required_without:payment_method_id|string|max:60', 'external_reference_no' => 'nullable|string|max:160',
            'platform_fee_amount' => ['nullable', 'regex:/^\d+(\.\d{1,4})?$/'], 'platform_fee_account_id' => 'nullable|integer|exists:erp_finance_accounts,id', 'platform_fee_type' => ['nullable', 'string', Rule::in(array_column(app(SystemSettingService::class)->financeFeeTypes(true), 'code'))],
            'remark' => 'nullable|string|max:1000', 'idempotency_key' => 'nullable|string|max:100',
            ...FinanceAllocationApplicationService::itemRules('draft_allocation_items', 'sometimes|array|max:100'),
            ...FinanceCashPurchaseAllocationApplicationService::rules(),
            'purchase_order_allocation_reason' => 'nullable|string|max:1000',
        ]);
        return response()->json(['data' => $this->cashPayload($service->create($direction, $data, $user->legacy_id, $this->operatorName($user)))], 201);
    }

    public function updateCashDocument(Request $request, int $id, FinanceCashDocumentApplicationService $service)
    {
        $document = FinanceCashDocument::findOrFail($id);
        $permission = $document->direction === FinanceConstants::DIRECTION_RECEIPT ? 'finance.receipt.create' : 'finance.payment.create';
        $user = $this->authorizePermission($request, $permission);
        $data = $request->validate([
            'expected_lock_version' => 'sometimes|integer|min:0',
            'business_date' => 'sometimes|date', 'finance_account_id' => 'sometimes|integer|exists:erp_finance_accounts,id', 'amount' => ['sometimes', 'regex:/^\d+(\.\d{1,4})?$/'], 'payment_method_id' => 'sometimes|integer|exists:erp_payment_methods,id', 'payment_method' => 'sometimes|nullable|string|max:60', 'external_reference_no' => 'nullable|string|max:160', 'platform_fee_amount' => ['nullable', 'regex:/^\d+(\.\d{1,4})?$/'], 'platform_fee_account_id' => 'nullable|integer|exists:erp_finance_accounts,id', 'platform_fee_type' => ['nullable', 'string', Rule::in(array_column(app(SystemSettingService::class)->financeFeeTypes(true), 'code'))], 'remark' => 'nullable|string|max:1000',
            ...FinanceAllocationApplicationService::itemRules('draft_allocation_items', 'sometimes|array|max:100'),
            ...FinanceCashPurchaseAllocationApplicationService::rules(),
            'purchase_order_allocation_reason' => 'nullable|string|max:1000',
        ]);
        return response()->json(['data' => $this->cashPayload($service->updateDraft($id, $data, $user->legacy_id, $this->operatorName($user)))]);
    }

    public function replacePurchaseOrderAllocations(Request $request, int $id, FinanceCashPurchaseAllocationApplicationService $service)
    {
        $document = FinanceCashDocument::query()->findOrFail($id);
        $user = $this->authorizePermission($request, $document->direction === FinanceConstants::DIRECTION_PAYMENT ? 'finance.payment.confirm' : 'finance.receipt.confirm');
        $data = $request->validate([
            'version' => 'required|integer|min:0', 'reason' => 'required|string|max:1000', 'idempotency_key' => 'required|string|max:100',
            ...FinanceCashPurchaseAllocationApplicationService::rules('purchase_order_allocations', 'present|array|max:100'),
        ]);
        return response()->json(['data' => $this->cashPayload($service->replaceConfirmed($id, (int) $data['version'],
            $data['purchase_order_allocations'], $data['reason'], $data['idempotency_key'], $user->legacy_id, $this->operatorName($user)))]);
    }

    public function confirmCashDocument(Request $request, int $id, FinanceCashConfirmationApplicationService $service)
    {
        $document = FinanceCashDocument::findOrFail($id);
        $permission = $document->direction === FinanceConstants::DIRECTION_RECEIPT ? 'finance.receipt.confirm' : 'finance.payment.confirm';
        $user = $this->authorizePermission($request, $permission);
        $data = $request->validate([
            ...FinanceAllocationApplicationService::itemRules('items', 'sometimes|array|max:100'),
            'expected_lock_version' => 'required|integer|min:0',
            'expected_amount' => ['sometimes', 'required', 'regex:/^\d+(\.\d{1,4})?$/'],
        ], ['expected_lock_version.required' => '缺少单据版本，请刷新后核对再确认。']);
        $items = $data['items'] ?? [];
        if ($items !== []) $this->authorizePermission($request, 'finance.allocation.create');
        return response()->json(['data' => $this->cashPayload($service->confirm(
            $id, $items, $user->legacy_id, $this->operatorName($user),
            (int) $data['expected_lock_version'], $data['expected_amount'] ?? null,
        ))]);
    }

    public function voidCashDocument(Request $request, int $id, FinanceCashDocumentApplicationService $service)
    {
        $document = FinanceCashDocument::findOrFail($id);
        $permission = $document->direction === FinanceConstants::DIRECTION_RECEIPT ? 'finance.receipt.void' : 'finance.payment.void';
        $user = $this->authorizePermission($request, $permission);
        $data = $request->validate(['reason' => 'required|string|max:255']);
        return response()->json(['data' => $this->cashPayload($service->void($id, $data['reason'], $user->legacy_id, $this->operatorName($user)))]);
    }

    public function deleteCashDocumentDraft(Request $request, int $id, FinanceDraftDeletionApplicationService $service)
    {
        $document = FinanceCashDocument::findOrFail($id);
        $permission = $document->direction === FinanceConstants::DIRECTION_RECEIPT
            ? 'finance.receipt.delete_draft'
            : 'finance.payment.delete_draft';
        $user = $this->authorizePermission($request, $permission);
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $service->deleteCashDocument($id, $data['reason'], $user);
        return response()->json(['message' => '收付款草稿已删除。']);
    }

    public function allocate(Request $request, int $id, FinanceAllocationApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.allocation.create');
        $data = $request->validate(FinanceAllocationApplicationService::itemRules());
        return response()->json(['data' => $service->allocate($id, $data['items'], $user->legacy_id, $this->operatorName($user))]);
    }

    public function reverseAllocation(Request $request, int $id, FinanceAllocationApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.allocation.reverse');
        $data = $request->validate(['reason' => 'required|string|max:255']);
        return response()->json(['data' => $service->reverse($id, $data['reason'], $user->legacy_id, $this->operatorName($user))]);
    }

    public function source(Request $request, FinanceBusinessSourceResolver $resolver, FinanceBusinessSourceQueryService $service)
    {
        $this->authorizePermission($request, 'finance.view');
        $data = $request->validate(['type' => 'required|string|max:60', 'id' => 'required|integer|min:1']);
        $source = $service->withBalances($resolver->preview($data['type'], (int) $data['id']));
        if (!array_key_exists('purchase_order_id', $source)) {
            $source['purchase_order_id'] = app(\App\Services\Erp\PurchasePaymentBalanceQueryService::class)
                ->sourceOrderId($data['type'], (int) $data['id']);
        }
        return response()->json(['data' => $source]);
    }

    public function sources(Request $request, FinanceBusinessSourceQueryService $service)
    {
        $this->authorizePermission($request, 'finance.view');
        $data = $request->validate([
            'type' => 'required|string|max:60', 'party_id' => 'nullable|integer|min:1',
            'currency' => 'nullable|string|max:10',
            'keyword' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:5|max:100',
        ]);
        return response()->json($service->paginate($data['type'], $data, $this->perPage($request)));
    }

    public function payables(Request $request, PurchasePayableQueryService $service)
    {
        $this->authorizePermission($request, 'finance.payable.view');
        $data = $request->validate([
            'supplier_id' => 'nullable|integer|min:1', 'source_id' => 'nullable|integer|min:1',
            'currency' => 'nullable|string|max:10',
            'supplier_keyword' => 'nullable|string|max:160', 'purchase_order_no' => 'nullable|string|max:100',
            'source_document_no' => 'nullable|string|max:100', 'business_date_start' => 'nullable|date',
            'business_date_end' => 'nullable|date|after_or_equal:business_date_start',
            'payment_status' => 'nullable|in:unpaid,partial,paid,frozen',
            'invoice_status' => 'nullable|in:unreceived,partial,received', 'has_balance' => 'nullable|in:yes,no',
        ]);
        return response()->json($service->payables($data, $this->perPage($request)));
    }

    public function previewPurchaseActualAmount(Request $request, int $id, PurchaseActualAmountApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.payable.view');
        return response()->json(['data' => $service->preview($id, $request->validate($service::rules()), $user)]);
    }

    public function confirmPurchaseActualAmount(Request $request, int $id, PurchaseActualAmountApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.payment.confirm');
        return response()->json(['message' => '本行最终实际金额已确认，应付与库存成本已同步。',
            'data' => $service->apply($id, $request->validate($service::rules(true)), $user)]);
    }

    public function purchaseActualAmountHistory(Request $request, int $id, PurchaseActualAmountApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.payable.view');
        $data = $request->validate(['page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100']);
        return response()->json($service->history($id, (int) ($data['per_page'] ?? 10), $user));
    }

    public function supplierLedgers(Request $request, PurchasePayableQueryService $service)
    {
        $this->authorizePermission($request, 'finance.supplier-ledger.view');
        $data = $request->validate([
            'supplier_id' => 'nullable|integer|min:1', 'supplier_keyword' => 'nullable|string|max:160',
            'currency' => 'nullable|string|max:10',
            'business_date_start' => 'nullable|date', 'business_date_end' => 'nullable|date|after_or_equal:business_date_start',
            'payment_status' => 'nullable|in:unpaid,partial,paid,frozen',
            'invoice_status' => 'nullable|in:unreceived,partial,received', 'has_balance' => 'nullable|in:yes,no',
        ]);
        return response()->json($service->supplierLedgers($data, $this->perPage($request)));
    }

    public function invoices(Request $request, FinanceInvoiceQueryService $service)
    {
        $this->authorizePermission($request, 'finance.invoice.view');
        $data = $request->validate([
            'invoice_direction' => 'nullable|in:purchase,sales',
            'currency' => 'nullable|string|max:10',
            'supplier_keyword' => 'nullable|string|max:160',
            'invoice_no' => 'nullable|string|max:120',
            'invoice_code' => 'nullable|string|max:80',
            'status' => 'nullable|in:draft,confirmed,voided,pending_red,red',
            'match_status' => 'nullable|in:pending,unmatched,partial,matched',
            'invoice_date_start' => 'nullable|date',
            'invoice_date_end' => 'nullable|date|after_or_equal:invoice_date_start',
            'received_date_start' => 'nullable|date',
            'received_date_end' => 'nullable|date|after_or_equal:received_date_start',
        ]);
        return response()->json($service->paginate($data, $this->perPage($request)));
    }

    public function showInvoice(Request $request, int $id)
    {
        $this->authorizePermission($request, 'finance.invoice.view');
        $invoice = FinanceInvoice::query()->with(['allocations', 'attachments', 'logs'])->findOrFail($id);
        return response()->json(['data' => $this->invoicePayload($invoice)]);
    }

    public function invoiceDetail(Request $request, int $id, FinanceInvoiceQueryService $service)
    {
        $this->authorizePermission($request, 'finance.invoice.view');
        $data = $request->validate([
            'match_page' => 'nullable|integer|min:1',
            'match_per_page' => 'nullable|integer|min:5|max:100',
            'log_page' => 'nullable|integer|min:1',
            'log_per_page' => 'nullable|integer|min:5|max:100',
        ]);
        return response()->json(['data' => $service->detail(
            $id,
            (int) ($data['match_per_page'] ?? 10),
            (int) ($data['match_page'] ?? 1),
            (int) ($data['log_per_page'] ?? 10),
            (int) ($data['log_page'] ?? 1),
        )]);
    }

    public function invoiceRedPreview(Request $request, int $id, FinanceInvoiceQueryService $service)
    {
        $data = $request->validate(['draft_id' => 'sometimes|required|integer|min:1']);
        $draftId = isset($data['draft_id']) ? (int) $data['draft_id'] : null;
        if ($draftId !== null) {
            $this->authorizeAnyPermission($request, ['finance.invoice.create', 'finance.invoice.confirm']);
        } else {
            $this->authorizePermission($request, 'finance.invoice.create');
        }
        return response()->json(['data' => $service->redPreview($id, $draftId)]);
    }

    public function invoiceMatchingSources(Request $request, int $id, FinanceInvoiceQueryService $service)
    {
        $this->authorizePermission($request, 'finance.invoice.match');
        $invoice = FinanceInvoice::findOrFail($id);
        abort_if($invoice->red_invoice_of_id !== null, 422, '该单据为红冲发票，请通过红冲流程处理。');
        abort_unless($invoice->status === FinanceConstants::STATUS_DRAFT, 422, '仅发票草稿可匹配业务来源。');
        $data = $request->validate([
            'settlement_source_no' => 'nullable|string|max:100', 'purchase_order_no' => 'nullable|string|max:100',
            'business_date_start' => 'nullable|date', 'business_date_end' => 'nullable|date|after_or_equal:business_date_start',
        ]);
        return response()->json($service->matchingSources($invoice->id, (int) $invoice->party_id, $data, $this->perPage($request)));
    }

    public function storeInvoice(Request $request, FinanceInvoiceApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.invoice.create');
        return response()->json(['data' => $service->create($this->invoiceData($request, true), $user->legacy_id)], 201);
    }

    public function updateInvoice(Request $request, int $id, FinanceInvoiceApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.invoice.edit_draft');
        return response()->json(['data' => $service->updateDraft($id, $this->invoiceData($request, false, $id), $user->legacy_id)]);
    }

    public function storeRedInvoice(Request $request, int $id, FinanceInvoiceApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.invoice.create');
        $this->authorizePermission($request, 'finance.invoice.confirm');
        return response()->json(['data' => $service->createRedInvoice($id, $this->redInvoiceData($request, false), $user->legacy_id)], 201);
    }

    private function redInvoiceData(Request $request, bool $draft): array
    {
        return $request->validate([
            'draft_id' => $draft ? 'sometimes|required|integer|min:1' : 'prohibited',
            'draft_token' => $draft ? 'required_with:draft_id|nullable|string|size:64' : 'prohibited',
            'reservation_token' => 'required_without:draft_id|nullable|string|max:100',
            'creation_session_id' => 'required_without:draft_id|nullable|uuid',
            'invoice_no' => 'nullable|string|max:120', 'invoice_code' => 'nullable|string|max:80',
            'invoice_type' => 'required|string|max:40', 'red_date' => 'required|date',
            'currency' => 'sometimes|required|string|max:10',
            'invoice_direction' => 'sometimes|required|in:purchase,sales',
            'red_scope' => 'required|in:full,partial', 'red_reason' => 'required|string|max:255',
            'amount_excl_tax' => ['required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'tax_amount' => ['required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'amount_incl_tax' => ['required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'tax_detail' => 'nullable|array|max:50', 'tax_detail.*' => 'array', 'tax_detail.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            'tax_detail.*.amount_excl_tax' => ['nullable', 'regex:/^\d+(\.\d{1,4})?$/'], 'tax_detail.*.tax_amount' => ['nullable', 'regex:/^\d+(\.\d{1,4})?$/'],
            'remark' => 'nullable|string|max:200',
        ]);
    }

    public function storeRedInvoiceDraft(Request $request, int $id, FinanceInvoiceApplicationService $service, FinanceInvoiceQueryService $query)
    {
        $user = $this->authorizePermission($request, 'finance.invoice.create');
        $data = $this->redInvoiceData($request, true);
        $draft = $service->createRedInvoiceDraft($id, $data, $user->legacy_id);
        return response()->json(['data' => $query->redDraftPayload($draft)], isset($data['draft_id']) ? 200 : 201);
    }

    public function confirmRedInvoiceDraft(Request $request, int $id, FinanceInvoiceApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.invoice.confirm');
        $data = $request->validate(['draft_token' => 'sometimes|required|string|size:64']);
        return response()->json(['data' => $service->confirmRedInvoiceDraft($id, $user->legacy_id, $data['draft_token'] ?? null)]);
    }

    public function saveInvoiceMatches(Request $request, int $id, FinanceInvoiceApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.invoice.match');
        $data = $request->validate([
            'items' => 'present|array|max:100',
            'items.*.source_business_type' => 'required|in:purchase_settlement_source,sales_order',
            'items.*.source_document_id' => 'required|integer|min:1',
            'items.*.allocated_amount' => ['required', 'regex:/^\d+(\.\d{1,4})?$/'],
        ]);
        return response()->json(['data' => $service->saveMatches($id, $data['items'], $user->legacy_id)]);
    }

    public function confirmInvoice(Request $request, int $id, FinanceInvoiceApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.invoice.confirm');
        return response()->json(['data' => $service->confirm($id, $user->legacy_id)]);
    }

    public function deleteInvoiceDraft(Request $request, int $id, FinanceDraftDeletionApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.invoice.delete_draft');
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $service->deleteInvoice($id, $data['reason'], $user);
        return response()->json(['message' => '发票草稿已删除，匹配占用已释放。']);
    }

    public function reverseInvoiceMatch(Request $request, int $id, FinanceInvoiceApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.invoice.reverse_match');
        $data = $request->validate(['reason' => 'required|string|max:255']);
        return response()->json(['data' => $service->reverseAllocation($id, $data['reason'], $user->legacy_id)]);
    }

    public function uploadInvoiceAttachment(Request $request, int $id, FinanceAttachmentApplicationService $service)
    {
        $user = $this->authorizePermission($request, 'finance.invoice.edit_draft');
        $invoice = FinanceInvoice::findOrFail($id);
        abort_unless($invoice->status === FinanceConstants::STATUS_DRAFT, 422, '仅草稿发票允许上传附件。');
        $data = $request->validate(['file' => 'required|file|max:10240', 'attachment_type' => 'required|in:invoice_scan,reconciliation_voucher,other']);
        return response()->json(['data' => $service->upload($data['file'], 'finance_invoice', $id, $data['attachment_type'], $user->legacy_id)], 201);
    }

    public function deleteInvoiceAttachment(Request $request, int $id, FinanceAttachmentApplicationService $service)
    {
        $service->deleteDraftAttachment($id, true, fn (string $permission) => $this->authorizePermission($request, $permission));
        return response()->json(['data' => ['id' => $id]]);
    }

    public function counterpartyBalance(Request $request, string $partyType, int $partyId, CounterpartyBalanceService $service)
    {
        $this->authorizePermission($request, 'finance.view');
        $data = $partyType === FinanceConstants::PARTY_CUSTOMER ? $service->customer($partyId) : $service->supplier($partyId);
        return response()->json(['data' => $data]);
    }

    public function uploadAttachment(Request $request, int $id, FinanceAttachmentApplicationService $service)
    {
        $document = FinanceCashDocument::findOrFail($id);
        $permission = $document->direction === FinanceConstants::DIRECTION_RECEIPT ? 'finance.receipt.create' : 'finance.payment.create';
        $user = $this->authorizePermission($request, $permission);
        abort_unless($document->status === FinanceConstants::STATUS_DRAFT, 422, '只有草稿资金单允许上传附件。');
        $data = $request->validate(['file' => 'required|file|max:20480', 'attachment_type' => 'nullable|string|max:50']);
        return response()->json(['data' => $service->upload($data['file'], 'cash_document', $id, $data['attachment_type'] ?? 'other', $user?->legacy_id)], 201);
    }

    public function previewAttachment(Request $request, int $id)
    {
        $attachment = FinanceAttachment::query()->where('status', 'active')->findOrFail($id);
        // 预览地址独立于详情页，须按附件真实归属复用父单读权，并拒绝父单已删除的孤立附件。
        switch ($attachment->document_type) {
            case 'finance_invoice':
                $this->authorizePermission($request, 'finance.invoice.view');
                FinanceInvoice::query()->findOrFail($attachment->document_id, ['id']);
                break;
            case 'account_transfer':
                $this->authorizePermission($request, 'finance.view');
                FinanceAccountTransfer::query()->findOrFail($attachment->document_id, ['id']);
                break;
            case 'cash_document':
                $user = app(AuthContextService::class)->currentUser($request);
                abort_unless($user, 401, '未登录或登录已过期。');
                app(\App\Services\Erp\FinanceCashDocumentReadAccessService::class)->assertView($user);
                FinanceCashDocument::query()->findOrFail($attachment->document_id, ['id']);
                break;
            default:
                abort(404, '未找到附件所属单据。');
        }
        abort_unless(str_starts_with((string) $attachment->mime_type, 'image/') || $attachment->mime_type === 'application/pdf', 422, '该附件不支持在线预览。');
        return Storage::disk($attachment->storage_disk)->response($attachment->storage_path, $attachment->original_name, ['Content-Type' => $attachment->mime_type, 'Content-Disposition' => 'inline']);
    }

    public function deleteAttachment(Request $request, int $id, FinanceAttachmentApplicationService $service)
    {
        $service->deleteDraftAttachment($id, false, fn (string $permission) => $this->authorizePermission($request, $permission));
        return response()->json(['data' => ['id' => $id]]);
    }

    private function transferData(Request $request, bool $creating): array
    {
        return $request->validate([
            'source_account_id' => $creating ? ['required', 'integer', 'exists:erp_finance_accounts,id'] : ['sometimes', 'required', 'integer', 'exists:erp_finance_accounts,id'],
            'target_account_id' => $creating ? ['required', 'different:source_account_id', 'integer', 'exists:erp_finance_accounts,id'] : ['sometimes', 'required', 'different:source_account_id', 'integer', 'exists:erp_finance_accounts,id'],
            'source_amount' => $creating ? ['required', 'regex:/^\d+(\.\d{1,4})?$/'] : ['sometimes', 'required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'target_amount' => $creating ? ['required', 'regex:/^\d+(\.\d{1,4})?$/'] : ['sometimes', 'required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'mode' => 'nullable|in:transfer,exchange', 'fee_amount' => ['nullable', 'regex:/^\d+(\.\d{1,4})?$/'],
            'fee_currency' => 'nullable|string|max:10', 'fee_bearer' => 'nullable|in:source,target,third_account',
            'fee_account_id' => 'nullable|integer|exists:erp_finance_accounts,id', 'fee_type' => ['nullable', 'string', Rule::in(array_column(app(SystemSettingService::class)->financeFeeTypes(true), 'code'))],
            'business_date' => $creating ? ['required', 'date'] : ['sometimes', 'required', 'date'], 'remark' => 'nullable|string|max:1000',
        ]);
    }

    private function cashPayload(FinanceCashDocument $document): array
    {
        $active = $document->relationLoaded('allocations')
            ? $document->allocations->where('status', FinanceConstants::ALLOCATION_ACTIVE)
                ->reduce(fn (string $sum, $row) => Money::add($sum, (string) $row->allocated_amount), '0.0000')
            : Money::normalize((string) FinanceAllocation::where('cash_document_id', $document->id)
                ->where('status', FinanceConstants::ALLOCATION_ACTIVE)->sum('allocated_amount'));
        $payload = $document->toArray();
        if (isset($payload['allocations']) && is_array($payload['allocations'])) {
            // 核销记录只存操作人 ID，详情里补上姓名，页面“操作人”列不再为空。
            $ids = collect($payload['allocations'])->flatMap(fn ($row) => [$row['allocated_by'] ?? null, $row['reversed_by'] ?? null])->filter()->unique()->values();
            $names = $ids->isEmpty() ? collect() : DB::table('erp_legacy_admin_users')->whereIn('legacy_id', $ids)
                ->get(['legacy_id', 'nickname', 'username'])->mapWithKeys(fn ($user) => [(int) $user->legacy_id => $user->nickname ?: $user->username]);
            $payload['allocations'] = array_map(fn ($row) => [...$row,
                'operator_name' => $names[(int) ($row['allocated_by'] ?? 0)] ?? null,
                'reversed_by_name' => $names[(int) ($row['reversed_by'] ?? 0)] ?? null,
            ], $payload['allocations']);
        }
        $active = Money::settle($active);
        return [...$payload, 'allocated_amount' => $active, 'unallocated_amount' => Money::settle(Money::sub(Money::settle((string) $document->amount), $active)),
            'purchase_order_allocations' => app(FinanceCashPurchaseAllocationApplicationService::class)->present($document),
            'purchase_order_allocation_version' => (int) $document->purchase_order_allocation_version];
    }

    private function invoicePayload(FinanceInvoice $invoice): array
    {
        $active = $invoice->relationLoaded('allocations')
            ? $invoice->allocations->where('status', FinanceConstants::ALLOCATION_ACTIVE)
                ->reduce(fn (string $sum, $row) => Money::add($sum, (string) $row->allocated_amount), '0.0000')
            : Money::normalize((string) FinanceInvoiceAllocation::query()->where('invoice_id', $invoice->id)->where('status', FinanceConstants::ALLOCATION_ACTIVE)->sum('allocated_amount'));
        $payload = $invoice->toArray();
        $payload['invoice_date'] = $invoice->invoice_date?->toDateString();
        $payload['received_date'] = $invoice->received_date?->toDateString();
        $payload['red_date'] = $invoice->red_date?->toDateString();

        $unmatched = $invoice->red_invoice_of_id !== null ? '0.0000' : Money::maxZero(Money::sub((string) $invoice->amount_incl_tax, $active));
        return [...$payload, 'matched_amount' => $active, 'unmatched_amount' => $unmatched];
    }

    private function configuredTaxRate(?int $invoiceId): \Closure
    {
        $rates = app(SystemSettingService::class)->taxRates();
        if ($invoiceId !== null) {
            // 历史草稿允许保留原税率。早期仅保存合计的票据，仍允许表单按票面金额还原税率。
            $invoice = FinanceInvoice::query()->findOrFail($invoiceId);
            $history = array_column($invoice->tax_detail ?? [], 'tax_rate');
            if (!$history && (float) $invoice->amount_excl_tax > 0) {
                $history[] = round((float) $invoice->tax_amount * 100 / (float) $invoice->amount_excl_tax, 4);
            }
            $rates = array_merge($rates, $history);
        }
        return static function ($attribute, $rate, $fail) use ($rates) {
            if (is_numeric($rate) && !in_array((float) $rate, $rates)) $fail('请从财务规则配置的可选税率中选择。');
        };
    }

    private function invoiceData(Request $request, bool $creating, ?int $invoiceId = null): array
    {
        return $request->validate([
            'reservation_token' => ($creating ? 'required' : 'nullable').'|string|max:100',
            'creation_session_id' => ($creating ? 'required' : 'nullable').'|uuid',
            'invoice_direction' => ($creating ? 'required' : 'sometimes').'|in:purchase,sales',
            'party_type' => ($creating ? 'required' : 'sometimes').'|in:supplier,customer',
            'party_id' => ($creating ? 'required' : 'sometimes').'|integer|min:1',
            'invoice_no' => ($creating ? 'required' : 'sometimes|required').'|string|max:120', 'invoice_code' => 'nullable|string|max:80',
            'invoice_type' => ($creating ? 'required' : 'sometimes|required').'|string|max:40',
            'invoice_date' => ($creating ? 'required' : 'sometimes|required').'|date',
            'received_date' => ($creating ? 'required' : 'sometimes|required').'|date',
            'currency' => 'nullable|string|max:10',
            'amount_excl_tax' => $creating
                ? ['required', 'regex:/^\d+(\.\d{1,4})?$/']
                : ['sometimes', 'required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'tax_amount' => $creating
                ? ['required', 'regex:/^\d+(\.\d{1,4})?$/']
                : ['sometimes', 'required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'amount_incl_tax' => $creating
                ? ['required', 'regex:/^\d+(\.\d{1,4})?$/']
                : ['sometimes', 'required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'tax_detail' => 'required|array|min:1|max:50',
            'tax_detail.*.tax_rate' => ['required', 'numeric', 'min:0', 'max:100', $this->configuredTaxRate($invoiceId)],
            'tax_detail.*.amount_basis' => 'sometimes|in:net,gross',
            'tax_detail.*.amount_incl_tax' => ['sometimes', 'required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'tax_detail.*.amount_excl_tax' => ['required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'tax_detail.*.tax_amount' => ['required', 'regex:/^\d+(\.\d{1,4})?$/'],
            'remark' => 'nullable|string|max:200',
        ]);
    }

    private function transferPayload(FinanceAccountTransfer $transfer): array
    {
        $payload = $transfer->toArray();
        $payload['business_date'] = $transfer->business_date?->toDateString();

        return $payload;
    }

    private function authorizePermission(Request $request, string $permission): object
    {
        $auth = app(AuthContextService::class); $user = $auth->currentUser($request);
        abort_unless($user, 401, '请先登录。');
        abort_unless($auth->isSuperAdmin($user) || in_array($permission, $auth->permissionCodes($user), true), 403, '无按钮权限：'.$permission);
        return $user;
    }

    private function authorizeAnyPermission(Request $request, array $permissions): object
    {
        $auth = app(AuthContextService::class); $user = $auth->currentUser($request);
        abort_unless($user, 401, '请先登录。');
        abort_unless($auth->isSuperAdmin($user) || array_intersect($permissions, $auth->permissionCodes($user)), 403, '无按钮权限：'.implode(' 或 ', $permissions));
        return $user;
    }

    private function validatePaymentMethod(Request $request, bool $creating): array
    {
        return $request->validate([
            'method_code' => $creating ? 'required|string|max:60|alpha_dash:ascii|unique:erp_payment_methods,method_code' : 'prohibited',
            'method_name' => ($creating ? 'required' : 'sometimes|required').'|string|max:120',
            'expected_version' => $creating ? 'prohibited' : 'required|integer|min:1',
            'available_for_sales' => ($creating ? 'required' : 'sometimes').'|boolean',
            'available_for_receipt' => ($creating ? 'required' : 'sometimes').'|boolean',
            'available_for_payment' => ($creating ? 'required' : 'sometimes').'|boolean',
            'status' => 'nullable|in:enabled,disabled',
            'sort' => 'nullable|integer|min:0|max:9999',
            'remark' => 'nullable|string|max:1000',
        ]);
    }

    private function validateFundingPolicy(Request $request, bool $creating): array
    {
        return $request->validate([
            'policy_code' => $creating ? 'required|string|max:60|alpha_dash:ascii|unique:erp_sales_funding_policies,policy_code' : 'prohibited',
            'policy_name' => ($creating ? 'required' : 'sometimes|required').'|string|max:120',
            'policy_type' => ($creating ? 'required' : 'sometimes|required').'|in:full_prepay,deposit_production,installment_contract,custom_threshold',
            'production_threshold_type' => ($creating ? 'required_unless:policy_type,full_prepay' : 'sometimes|required').'|in:amount,ratio',
            'production_threshold_value' => ($creating ? 'required_unless:policy_type,full_prepay' : 'sometimes|required').'|numeric|min:0',
            'shipment_requires_full_payment' => 'sometimes|required|boolean',
            'is_default' => 'sometimes|required|boolean',
            'status' => 'nullable|in:enabled,disabled',
            'remark' => 'nullable|string|max:1000',
            'expected_version' => $creating ? 'prohibited' : 'required|integer|min:1',
        ]);
    }

    private function operatorName(object $user): string { return (string) ($user->nickname ?: $user->username ?: '系统'); }
    private function perPage(Request $request): int { return min(100, max(5, (int) $request->input('per_page', 10))); }
}
