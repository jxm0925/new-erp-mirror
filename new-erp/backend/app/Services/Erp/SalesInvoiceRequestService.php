<?php

namespace App\Services\Erp;

use App\Domain\Finance\FinanceConstants;
use App\Domain\Finance\Money;
use App\Models\Erp\FinanceAttachment;
use App\Models\Erp\FinanceAccount;
use App\Models\Erp\FinanceInvoice;
use App\Models\Erp\FinanceInvoiceAllocation;
use App\Models\Erp\FinanceOperationLog;
use App\Models\Erp\SalesCustomer;
use App\Models\Erp\SalesInvoiceRequest;
use App\Models\Erp\SalesOrder;
use App\Services\Erp\Crm\CrmCustomerAccessService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 销售开票申请：销售按订单申请给客户开票，财务开票后登记发票号，
 * 系统生成已确认的销项发票并关联到订单。申请金额不超过订单应收减去已开票和开票中的金额。
 */
class SalesInvoiceRequestService
{
    public const PENDING = 'pending';
    public const ISSUED = 'issued';
    public const REJECTED = 'rejected';
    public const WITHDRAWN = 'withdrawn';

    public const INVOICE_TYPES = ['vat_normal', 'vat_special'];

    private const BILLING_FIELDS = ['invoice_type', 'invoice_title', 'invoice_tax_no', 'invoice_address_phone', 'invoice_bank_account', 'invoice_email'];

    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly FinancePartyResolver $parties,
        private readonly SalesFinanceSettlementService $settlements,
        private readonly FinanceAttachmentApplicationService $attachments,
        private readonly SystemSettingService $settings,
        private readonly FinanceInvoiceApplicationService $invoices,
        private readonly FinanceExchangeRateService $rates,
    ) {}

    /** 订单开票汇总：应收、已开票、开票中、还能申请。 */
    public function summary(SalesOrder $order): array
    {
        $receivable = $this->settlements->receivableAmount($order);
        $currency = $order->currency ?: 'CNY';
        [$invoiced, $reserved] = $this->invoiceCoverage($order);
        $requests = Money::settle((string) SalesInvoiceRequest::query()
            ->where('sales_order_id', $order->id)->where('currency', $currency)->where('status', self::PENDING)->sum('amount'));
        $pending = Money::settle(Money::add($requests, $reserved));
        return [
            'receivable_amount' => $receivable,
            'invoiced_amount' => $invoiced,
            'pending_amount' => $pending,
            'available_amount' => Money::maxZero(Money::sub(Money::sub($receivable, $invoiced), $pending)),
            'currency' => $currency,
        ];
    }

    public function forOrder(SalesOrder $order, object $user): array
    {
        $customers = SalesCustomer::query();
        app(CrmCustomerAccessService::class)->applyVisible($customers, $user);
        $customer = $order->customer_id ? $customers->find($order->customer_id) : null;
        $requests = SalesInvoiceRequest::query()->where('sales_order_id', $order->id)->latest('id')->get();
        $summary = $this->summary($order);
        return [
            'summary' => $summary, 'summary_by_currency' => [$summary],
            'can_request' => $this->requestBlocker($order) === null,
            'request_blocker' => $this->requestBlocker($order),
            'billing_defaults' => $this->billingDefaults($customer, $order),
            'tax_rates' => $this->settings->taxRates(),
            'receipt_accounts' => $this->receiptAccounts($order),
            'requests' => $requests->map(fn (SalesInvoiceRequest $row) => $this->payload($row))->values(),
        ];
    }

    public function create(SalesOrder $order, array $data, object $user): SalesInvoiceRequest
    {
        return DB::transaction(function () use ($order, $data, $user): SalesInvoiceRequest {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($order->id);
            app(SalesOrderVisibilityService::class)->assertWritable($order, $user);
            if ($blocker = $this->requestBlocker($order)) throw ValidationException::withMessages(['sales_order_id' => $blocker]);
            $this->rates->businessSnapshot($order->currency ?: 'CNY', today()->toDateString());
            $customer = null;
            if (!empty($data['save_to_customer'])) {
                $customer = SalesCustomer::query()->lockForUpdate()->findOrFail($order->customer_id);
                app(CrmCustomerAccessService::class)->assert($customer, $user, 'edit', '无权把开票资料保存到该客户档案，请取消保存到客户后再提交。');
            }
            $account = FinanceAccount::query()->whereKey($data['finance_account_id'] ?? null)->where('status', 'enabled')->lockForUpdate()->first();
            if (!$account) throw ValidationException::withMessages(['finance_account_id' => '请选择启用的资金账户。']);
            $amount = Money::settle((string) $data['amount']);
            $summary = $this->summary($order);
            if (Money::compare($amount, '0') <= 0) throw ValidationException::withMessages(['amount' => '开票金额必须大于 0。']);
            if (Money::compare($amount, $summary['available_amount']) > 0) {
                throw ValidationException::withMessages(['amount' => '开票金额超过可申请金额 '.$this->moneyText($summary['available_amount'], $summary['currency']).'（应收减去已开票和开票中的金额）。']);
            }
            $type = (string) $data['invoice_type'];
            if (trim((string) ($data['invoice_tax_no'] ?? '')) === '') throw ValidationException::withMessages(['invoice_tax_no' => '请填写纳税人识别号。']);
            if ($type === 'vat_special') {
                foreach (['invoice_address_phone' => '地址电话', 'invoice_bank_account' => '开户行及账号'] as $field => $label) {
                    if (trim((string) ($data[$field] ?? '')) === '') throw ValidationException::withMessages([$field => '开专票必须填写'.$label.'。']);
                }
            }
            $billing = [];
            $rates = $this->settings->taxRates();
            $rate = $data['tax_rate'] ?? max($rates);
            if (!is_numeric($rate) || !in_array((float) $rate, $rates)) {
                throw ValidationException::withMessages(['tax_rate' => '请从财务规则配置的可选税率中选择。']);
            }
            foreach (self::BILLING_FIELDS as $field) $billing[$field] = ($v = trim((string) ($data[$field] ?? ''))) === '' ? null : $v;
            $request = SalesInvoiceRequest::create([
                'request_no' => $this->numbers->next('sales_invoice_request', 'KP'),
                'sales_order_id' => $order->id, 'sales_order_no' => $order->sales_order_no,
                'customer_id' => $order->customer_id, 'customer_name' => $order->customer_name_snapshot ?: $order->customer_name,
                ...$billing,
                'finance_account_id' => $account->id,
                'finance_account_no_snapshot' => $account->account_no,
                'finance_account_name_snapshot' => $account->account_name,
                'amount' => $amount, 'tax_rate' => $rate, 'currency' => $summary['currency'],
                'remark' => $data['remark'] ?? null, 'status' => self::PENDING,
                'requested_by' => $user->legacy_id ?? null, 'requested_by_name' => $this->userName($user),
            ]);
            if ($customer) $customer->update($billing);
            return $request;
        }, 5);
    }

    public function withdraw(int $id, object $user, bool $any = false): SalesInvoiceRequest
    {
        return DB::transaction(function () use ($id, $user, $any): SalesInvoiceRequest {
            $request = SalesInvoiceRequest::query()->lockForUpdate()->findOrFail($id);
            if ($request->status !== self::PENDING) throw ValidationException::withMessages(['status' => '只有待开票的申请可以撤回。']);
            if (!$any && (int) $request->requested_by !== (int) ($user->legacy_id ?? 0)) {
                throw ValidationException::withMessages(['status' => '只能撤回自己提交的开票申请。']);
            }
            $request->update(['status' => self::WITHDRAWN, 'handled_by' => $user->legacy_id ?? null, 'handled_by_name' => $this->userName($user), 'handled_at' => now()]);
            return $request->fresh();
        }, 5);
    }

    public function reject(int $id, string $reason, object $user): SalesInvoiceRequest
    {
        return DB::transaction(function () use ($id, $reason, $user): SalesInvoiceRequest {
            $request = SalesInvoiceRequest::query()->lockForUpdate()->findOrFail($id);
            if ($request->status !== self::PENDING) throw ValidationException::withMessages(['status' => '只有待开票的申请可以驳回。']);
            if (trim($reason) === '') throw ValidationException::withMessages(['reason' => '请填写驳回原因。']);
            $request->update(['status' => self::REJECTED, 'handle_remark' => trim($reason), 'handled_by' => $user->legacy_id ?? null, 'handled_by_name' => $this->userName($user), 'handled_at' => now()]);
            return $request->fresh();
        }, 5);
    }

    /** 财务开票登记：生成已确认的销项发票并关联到订单。 */
    public function issue(int $id, array $data, ?UploadedFile $file, object $user): SalesInvoiceRequest
    {
        $operatorId = $user->legacy_id ?? null;
        $request = DB::transaction(function () use ($id, $data, $operatorId, $user): SalesInvoiceRequest {
            $request = SalesInvoiceRequest::query()->lockForUpdate()->findOrFail($id);
            if ($request->status !== self::PENDING) throw ValidationException::withMessages(['status' => '只有待开票的申请可以登记开票。']);
            if (trim((string) $request->invoice_tax_no) === '') throw ValidationException::withMessages(['invoice_tax_no' => '该申请缺少纳税人识别号，请驳回后补齐并重新申请。']);
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($request->sales_order_id);
            if ($order->order_status === 'cancelled') throw ValidationException::withMessages(['status' => '订单已取消，请驳回该申请。']);
            if ($request->currency !== ($order->currency ?: 'CNY') || (int) $request->customer_id !== (int) $order->customer_id) {
                throw ValidationException::withMessages(['currency' => '申请的客户或币种与当前订单不一致，请驳回后重新申请。']);
            }
            $amount = Money::settle((string) $request->amount);
            [$invoiced, $reserved] = $this->invoiceCoverage($order);
            $room = Money::sub($this->settlements->receivableAmount($order), Money::add($invoiced, $reserved));
            if (Money::compare($amount, $room) > 0) {
                throw ValidationException::withMessages(['amount' => '订单应收已变化，剩余可开票 '.$this->moneyText(Money::maxZero($room), $request->currency).'，请驳回后让销售重新申请。']);
            }
            $invoiceNo = trim((string) $data['invoice_no']);
            if (FinanceInvoice::query()->where('invoice_direction', FinanceConstants::INVOICE_SALES)->where('invoice_no', $invoiceNo)
                ->whereIn('status', [FinanceConstants::STATUS_DRAFT, FinanceConstants::STATUS_CONFIRMED])->exists()) {
                throw ValidationException::withMessages(['invoice_no' => '发票号码 '.$invoiceNo.' 已登记过。']);
            }
            // 销项登记直接生成已确认发票，必须经过与进项相同的限额。保留申请当时的有效税率。
            $this->invoices->assertAmountLimit($amount, $request->currency, $data['invoice_date']);
            $rate = (float) ($data['tax_rate'] ?? $request->tax_rate);
            if ($rate < 0 || $rate > 100 || ($rate !== (float) $request->tax_rate && !in_array($rate, $this->settings->taxRates()))) {
                throw ValidationException::withMessages(['tax_rate' => '请选择可选税率或保留原申请税率。']);
            }
            $amounts = $this->invoiceAmounts($amount, $rate, $data['gross_amounts'] ?? [$amount]);
            $party = $this->parties->resolve(FinanceConstants::PARTY_CUSTOMER, (int) $request->customer_id);
            $invoice = FinanceInvoice::create([
                'invoice_direction' => FinanceConstants::INVOICE_SALES,
                'document_no' => $this->numbers->next('finance_invoice', 'FI'),
                'invoice_no' => $invoiceNo, 'invoice_code' => $data['invoice_code'] ?? null,
                'invoice_type' => $request->invoice_type, ...$party,
                'invoice_date' => $data['invoice_date'], 'received_date' => $data['invoice_date'],
                'currency' => $request->currency,
                ...$amounts,
                'remark' => trim('开票申请 '.$request->request_no.'；抬头：'.$request->invoice_title.($request->invoice_tax_no ? '；税号：'.$request->invoice_tax_no : '')),
                'status' => FinanceConstants::STATUS_CONFIRMED,
                'created_by' => $operatorId, 'confirmed_by' => $operatorId, 'confirmed_at' => now(),
            ]);
            FinanceInvoiceAllocation::create([
                'invoice_id' => $invoice->id, 'source_business_type' => FinanceConstants::SOURCE_SALES_ORDER,
                'source_document_id' => $order->id, 'source_document_no' => $order->sales_order_no,
                'source_amount_snapshot' => $this->settlements->receivableAmount($order),
                'allocated_amount' => $amount, 'status' => FinanceConstants::ALLOCATION_ACTIVE,
                'idempotency_key' => 'SIR-'.$request->id,
            ]);
            FinanceOperationLog::create([
                'document_type' => 'finance_invoice', 'document_id' => $invoice->id, 'action' => 'issue_sales_invoice',
                'from_status' => null, 'to_status' => FinanceConstants::STATUS_CONFIRMED, 'operator_id' => $operatorId,
                'operator_name' => $this->userName($user), 'content' => '按开票申请 '.$request->request_no.' 登记销项发票，关联订单 '.$order->sales_order_no,
                'fact_snapshot' => ['document_no' => $invoice->document_no, 'amount_incl_tax' => $invoice->amount_incl_tax, 'currency' => $invoice->currency],
            ]);
            $request->update([
                'status' => self::ISSUED, 'finance_invoice_id' => $invoice->id, 'invoice_no' => $invoiceNo,
                'invoice_date' => $data['invoice_date'], 'tax_rate' => $rate, 'handle_remark' => $data['remark'] ?? null,
                'handled_by' => $operatorId, 'handled_by_name' => $this->userName($user), 'handled_at' => now(),
            ]);
            return $request->fresh();
        }, 5);
        if ($file) {
            try {
                $this->attachments->upload($file, 'finance_invoice', (int) $request->finance_invoice_id, 'invoice_scan', $operatorId);
            } catch (\Throwable $e) {
                report($e);
                $request->setAttribute('upload_failed', true);
            }
        }
        return $request;
    }

    private function invoiceAmounts(string $amount, float $rate, array $grossAmounts): array
    {
        $grossTotal = $netTotal = '0.00';
        $rateText = number_format($rate, 2, '.', '');
        $rows = [];
        foreach ($grossAmounts as $gross) {
            $gross = Money::settle((string) $gross);
            $net = Money::netFromGross($gross, $rateText);
            $grossTotal = bcadd($grossTotal, $gross, 2);
            $netTotal = bcadd($netTotal, $net, 2);
            $rows[] = ['tax_rate' => $rate, 'amount_basis' => 'gross', 'amount_incl_tax' => $gross,
                'amount_excl_tax' => $net, 'tax_amount' => bcsub($gross, $net, 2)];
        }
        if (bccomp($grossTotal, $amount, 2) !== 0) {
            throw ValidationException::withMessages(['gross_amounts' => '票面明细含税合计必须等于申请金额 '.$amount.'。']);
        }
        return ['amount_incl_tax' => $grossTotal, 'amount_excl_tax' => $netTotal,
            'tax_amount' => bcsub($grossTotal, $netTotal, 2), 'tax_detail' => $rows];
    }

    /** 已开票的申请补传发票文件（电子发票 PDF / 纸票扫描件）。 */
    public function uploadFile(int $id, UploadedFile $file, object $user): SalesInvoiceRequest
    {
        $request = SalesInvoiceRequest::query()->findOrFail($id);
        if ($request->status !== self::ISSUED || !$request->finance_invoice_id) {
            throw ValidationException::withMessages(['file' => '开票登记后才能上传发票文件。']);
        }
        $this->attachments->upload($file, 'finance_invoice', (int) $request->finance_invoice_id, 'invoice_scan', $user->legacy_id ?? null);
        return $request->fresh();
    }

    public function paginate(array $filters, int $perPage): array
    {
        $query = SalesInvoiceRequest::query()->latest('id');
        if (!empty($filters['status'])) $query->where('status', $filters['status']);
        if ($keyword = trim((string) ($filters['keyword'] ?? ''))) {
            $query->where(fn ($q) => $q->where('request_no', 'like', "%{$keyword}%")->orWhere('sales_order_no', 'like', "%{$keyword}%")
                ->orWhere('customer_name', 'like', "%{$keyword}%")->orWhere('invoice_title', 'like', "%{$keyword}%")->orWhere('invoice_no', 'like', "%{$keyword}%"));
        }
        if (!empty($filters['date_start'])) $query->whereDate('created_at', '>=', $filters['date_start']);
        if (!empty($filters['date_end'])) $query->whereDate('created_at', '<=', $filters['date_end']);
        $page = $query->paginate($perPage);
        $payload = $page->toArray();
        $payload['data'] = collect($page->items())->map(fn (SalesInvoiceRequest $row) => $this->payload($row))->values();
        // 保留待办数和本月开票的全局范围，货币金额只在同一币种内汇总。
        $groups = SalesInvoiceRequest::query()
            ->where('status', self::PENDING)
            ->orWhere(fn ($q) => $q->where('status', self::ISSUED)->whereBetween('handled_at', [now()->startOfMonth(), now()->endOfMonth()]))
            ->select('currency')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS pending_count', [self::PENDING])
            ->selectRaw('SUM(CASE WHEN status = ? THEN amount ELSE 0 END) AS pending_amount', [self::PENDING])
            ->selectRaw('SUM(CASE WHEN status = ? THEN amount ELSE 0 END) AS issued_month_amount', [self::ISSUED])
            ->groupBy('currency')->orderBy('currency')->get()->map(fn ($row) => [
                'currency' => $row->currency, 'pending_count' => (int) $row->pending_count,
                'pending_amount' => Money::settle((string) $row->pending_amount),
                'issued_month_amount' => Money::settle((string) $row->issued_month_amount),
            ]);
        $payload['summary_by_currency'] = $groups->all();
        $payload['summary'] = $groups->count() === 1 ? $groups->first() : [
            'pending_count' => $groups->sum('pending_count'),
            'pending_amount' => $groups->isEmpty() ? '0.00' : null,
            'issued_month_amount' => $groups->isEmpty() ? '0.00' : null,
        ];
        return $payload;
    }

    public function payload(SalesInvoiceRequest $row): array
    {
        $data = $row->toArray();
        $data['status_label'] = [self::PENDING => '待开票', self::ISSUED => '已开票', self::REJECTED => '已驳回', self::WITHDRAWN => '已撤回'][$row->status] ?? $row->status;
        $data['invoice_type_label'] = ['vat_normal' => '增值税普通发票', 'vat_special' => '增值税专用发票'][$row->invoice_type] ?? $row->invoice_type;
        $data['attachments'] = $row->finance_invoice_id
            ? FinanceAttachment::query()->where('document_type', 'finance_invoice')->where('document_id', $row->finance_invoice_id)->where('status', 'active')->get(['id', 'original_name', 'attachment_type'])->toArray()
            : [];
        return $data;
    }

    private function requestBlocker(SalesOrder $order): ?string
    {
        if ($order->isLegacyHistory()) return '旧系统历史订单不生成新系统开票申请。';
        if (!$order->customer_id) return '订单还没有绑定客户，不能申请开票。';
        if (!in_array($order->order_status, ['confirmed', 'closed'], true)) return '订单确认后才能申请开票。';
        return null;
    }

    private function billingDefaults(?SalesCustomer $customer, SalesOrder $order): array
    {
        $defaults = [];
        foreach (self::BILLING_FIELDS as $field) $defaults[$field] = $customer?->{$field};
        $defaults['invoice_type'] = null;
        $defaults['invoice_title'] = $defaults['invoice_title'] ?: ($customer?->customer_name ?: ($order->customer_name_snapshot ?: $order->customer_name));
        $defaults['has_saved'] = (bool) ($customer?->invoice_title);
        return $defaults;
    }

    public function accounts(array $filters): array
    {
        return FinanceAccount::query()->where('status', 'enabled')
            ->when(!empty($filters['ids']), fn ($q) => $q->whereIn('id', $filters['ids']))
            ->when(trim((string) ($filters['keyword'] ?? '')) !== '', function ($q) use ($filters) {
                $like = '%'.trim($filters['keyword']).'%';
                $q->where(fn ($w) => $w->where('account_no', 'like', $like)->orWhere('account_name', 'like', $like));
            })->orderBy('sort')->orderBy('id')
            ->paginate($filters['per_page'] ?? 10, ['id', 'account_no', 'account_name', 'currency'])->toArray();
    }

    private function receiptAccounts(SalesOrder $order): array
    {
        // 只认已确认且仍有效核销到本订单的收款，草稿、作废及撤销核销不参与默认选择。
        return FinanceAccount::query()->where('status', 'enabled')
            ->whereIn('id', DB::table('erp_finance_allocations as a')
                ->join('erp_finance_cash_documents as c', 'c.id', '=', 'a.cash_document_id')
                ->where('a.source_business_type', FinanceConstants::SOURCE_SALES_ORDER)->where('a.source_document_id', $order->id)
                ->where('a.status', FinanceConstants::ALLOCATION_ACTIVE)->where('a.allocated_amount', '>', 0)
                ->where('c.direction', FinanceConstants::DIRECTION_RECEIPT)->where('c.status', FinanceConstants::STATUS_CONFIRMED)
                ->select('c.finance_account_id'))
            ->orderBy('sort')->orderBy('id')->get(['id', 'account_no', 'account_name', 'currency'])->toArray();
    }

    /** 已确认蓝票与负向红票计入已开票，手工匹配的蓝票草稿只预占可申请额度。 */
    private function invoiceCoverage(SalesOrder $order): array
    {
        $row = FinanceInvoiceAllocation::query()->from('erp_finance_invoice_allocations as a')
            ->join('erp_finance_invoices as i', 'i.id', '=', 'a.invoice_id')
            ->where('a.source_business_type', FinanceConstants::SOURCE_SALES_ORDER)->where('a.source_document_id', $order->id)
            ->where('a.status', FinanceConstants::ALLOCATION_ACTIVE)
            ->where('i.invoice_direction', FinanceConstants::INVOICE_SALES)->where('i.currency', $order->currency ?: 'CNY')
            ->whereIn('i.status', [FinanceConstants::STATUS_DRAFT, FinanceConstants::STATUS_CONFIRMED, FinanceConstants::STATUS_RED])
            ->selectRaw('SUM(CASE WHEN i.status <> ? THEN a.allocated_amount ELSE 0 END) AS issued', [FinanceConstants::STATUS_DRAFT])
            ->selectRaw('SUM(CASE WHEN i.status = ? THEN a.allocated_amount ELSE 0 END) AS reserved', [FinanceConstants::STATUS_DRAFT])
            ->toBase()->first();
        return [Money::settle($row->issued ?? '0'), Money::settle($row->reserved ?? '0')];
    }

    private function userName(object $user): string
    {
        return (string) (($user->nickname ?? null) ?: ($user->username ?? '系统'));
    }

    private function moneyText(string $value, string $currency): string
    {
        return $currency.' '.number_format((float) $value, 2);
    }
}
