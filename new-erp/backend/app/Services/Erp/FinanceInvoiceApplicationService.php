<?php

namespace App\Services\Erp;

use App\Domain\Finance\FinanceConstants;
use App\Domain\Finance\Money;
use App\Models\Erp\FinanceInvoice;
use App\Models\Erp\FinanceInvoiceAllocation;
use App\Models\Erp\FinanceAttachment;
use App\Models\Erp\FinanceOperationLog;
use App\Models\Erp\SalesInvoiceRequest;
use App\Models\Erp\SalesOrder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** 蓝票按同币种来源分摊，红票沿原匹配记录冲回，金额限额统一按本位币检查。 */
class FinanceInvoiceApplicationService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly FinancePartyResolver $parties,
        private readonly FinanceBusinessSourceResolver $sources,
        private readonly PurchaseSettlementSourceApplicationService $purchaseSettlementSources,
        private readonly SystemSettingService $settings,
        private readonly FinanceExchangeRateService $rates,
    ) {}

    public function assertAmountLimit(string $gross, string $currency, string $date): void
    {
        // 确认时重新读取，防止旧草稿绕过已下调的限额。红冲按票面绝对值做同一比较。
        // 限额开关只控制金额上限，不能跳过币种启用状态和开票当日业务汇率校验。
        $snapshot = $this->rates->businessSnapshot($currency, $date);
        $base = $snapshot['target_currency'];
        $absolute = Money::compare($gross, '0') < 0 ? Money::negate($gross) : $gross;
        if ($snapshot['source_currency'] !== $base) {
            $absolute = $this->rates->convert($absolute, $snapshot['rate']);
        }
        $limit = $this->settings->invoiceAmountLimit();
        if (!$limit['enabled']) return;
        $max = $limit['max_amount_base_currency'];
        if (Money::compare($absolute, $max) > 0) {
            throw ValidationException::withMessages(['amount_incl_tax' =>
                "发票含税金额超过单张限额 {$base} {$max}，请拆分开票或联系管理员在后台「财务规则配置」调整限额。"]);
        }
    }

    public function create(array $data, ?int $operatorId): FinanceInvoice
    {
        return DB::transaction(function () use ($data, $operatorId): FinanceInvoice {
            $direction = (string) $data['invoice_direction'];
            $this->assertPartyDirection($direction, (string) $data['party_type']);
            $currency = strtoupper(trim($data['currency'] ?? $this->rates->baseCurrency()->currency_code));
            $party = $this->parties->resolve((string) $data['party_type'], (int) $data['party_id']);
            $facts = $this->invoiceTaxFacts($data);
            $this->assertAmountLimit($facts['amount_incl_tax'], $currency, $data['invoice_date'] ?? today()->toDateString());
            $excl = $facts['amount_excl_tax'];
            $tax = $facts['tax_amount'];
            $incl = $facts['amount_incl_tax'];
            $number = $this->numbers->reservedNumber($data['reservation_token'], 'finance_invoice', $operatorId, $data['creation_session_id'] ?? null);
            $invoice = FinanceInvoice::create([
                'invoice_direction' => $direction, 'document_no' => $number,
                'invoice_no' => $data['invoice_no'] ?? null, 'invoice_code' => $data['invoice_code'] ?? null,
                'invoice_type' => $data['invoice_type'] ?? null, ...$party,
                'invoice_date' => $data['invoice_date'] ?? null, 'received_date' => $data['received_date'] ?? null,
                'currency' => $currency,
                'amount_excl_tax' => $excl, 'tax_amount' => $tax, 'amount_incl_tax' => $incl,
                'tax_detail' => $facts['tax_detail'], 'remark' => $data['remark'] ?? null,
                'status' => FinanceConstants::STATUS_DRAFT,
                'created_by' => $operatorId,
            ]);
            $this->numbers->consume($data['reservation_token'], 'finance_invoice', $number, $operatorId, 'finance_invoice', $invoice->id);
            $this->log($invoice, 'create', null, FinanceConstants::STATUS_DRAFT, $operatorId, '登记发票草稿');
            return $invoice;
        }, 5);
    }

    public function createRedInvoice(int $originalInvoiceId, array $data, int $operatorId): FinanceInvoice
    {
        return $this->saveRedInvoice($originalInvoiceId, $data, $operatorId, true);
    }

    public function createRedInvoiceDraft(int $originalInvoiceId, array $data, int $operatorId): FinanceInvoice
    {
        return $this->saveRedInvoice($originalInvoiceId, $data, $operatorId, false);
    }

    private function saveRedInvoice(int $originalInvoiceId, array $data, int $operatorId, bool $confirm): FinanceInvoice
    {
        return DB::transaction(function () use ($originalInvoiceId, $data, $operatorId, $confirm): FinanceInvoice {
            // 先锁原票，再锁红票。原票串行化同一额度的新增、续存和确认，续存不能再次取号。
            $original = $this->lockOriginalInvoice($originalInvoiceId);
            $draft = null;
            if (isset($data['draft_id'])) {
                if ($confirm) {
                    throw ValidationException::withMessages(['draft_id' => '已有红冲草稿请通过草稿确认入口办理。']);
                }
                $draft = $this->lockRedDraft($original, (int) $data['draft_id'], $data['draft_token']);
            }
            $facts = $this->redInvoiceFacts($original, $data);
            $this->validateRedAmounts($original, [...$data, ...$facts], $draft?->id);
            $attributes = [
                'invoice_no' => $data['invoice_no'] ?? null, 'invoice_code' => $data['invoice_code'] ?? null,
                'invoice_type' => $data['invoice_type'], 'invoice_date' => $data['red_date'], 'received_date' => $data['red_date'],
                ...$facts, 'remark' => $data['remark'] ?? null,
                'red_reason' => trim((string) $data['red_reason']), 'red_date' => $data['red_date'],
                'red_scope' => $data['red_scope'], 'red_match_handling' => 'preserve_match_history',
            ];
            if ($draft) {
                $draft->update($attributes);
                $this->log($draft, 'update_red_draft', FinanceConstants::STATUS_DRAFT, FinanceConstants::STATUS_DRAFT, $operatorId, '修改红字发票草稿');
                return $draft->fresh();
            }

            $number = $this->numbers->reservedNumber($data['reservation_token'], 'finance_invoice', $operatorId, $data['creation_session_id'] ?? null);
            $red = FinanceInvoice::create([
                ...$attributes, 'invoice_direction' => $original->invoice_direction, 'document_no' => $number,
                'party_type' => $original->party_type, 'party_id' => $original->party_id,
                'party_name_snapshot' => $original->party_name_snapshot, 'currency' => $original->currency,
                'red_invoice_of_id' => $original->id, 'created_by' => $operatorId,
                'status' => $confirm ? FinanceConstants::STATUS_RED : FinanceConstants::STATUS_DRAFT,
                'confirmed_by' => $confirm ? $operatorId : null, 'confirmed_at' => $confirm ? now() : null,
            ]);
            $this->numbers->consume($data['reservation_token'], 'finance_invoice', $number, $operatorId, 'finance_invoice', $red->id);
            if ($confirm) {
                $this->recordRedConfirmation($original, $red, $operatorId, false);
            } else {
                $this->log($red, 'create_red_draft', null, FinanceConstants::STATUS_DRAFT, $operatorId, '保存红字发票草稿，尚未产生结算或会计影响。');
            }
            return $red->fresh();
        }, 5);
    }

    public function confirmRedInvoiceDraft(int $redInvoiceId, int $operatorId, ?string $draftToken = null): FinanceInvoice
    {
        $originalId = FinanceInvoice::query()->whereKey($redInvoiceId)->value('red_invoice_of_id');
        if (!$originalId) {
            throw ValidationException::withMessages(['status' => '仅红字发票草稿可以确认红冲。']);
        }
        return DB::transaction(function () use ($originalId, $redInvoiceId, $operatorId, $draftToken): FinanceInvoice {
            $original = $this->lockOriginalInvoice((int) $originalId);
            $red = $this->lockRedDraft($original, $redInvoiceId, $draftToken);
            $this->validateRedAmounts($original, $red->toArray(), $red->id);
            $red->update(['status' => FinanceConstants::STATUS_RED, 'confirmed_by' => $operatorId, 'confirmed_at' => now()]);
            $this->recordRedConfirmation($original, $red, $operatorId, true);
            return $red->fresh();
        }, 5);
    }

    private function lockOriginalInvoice(int $id): FinanceInvoice
    {
        $original = FinanceInvoice::query()->lockForUpdate()->findOrFail($id);
        $this->assertPartyDirection($original->invoice_direction, $original->party_type);
        if ($original->status !== FinanceConstants::STATUS_CONFIRMED || $original->red_invoice_of_id !== null) {
            throw ValidationException::withMessages(['original_invoice_id' => '仅已确认的进项或销项蓝票可以开具红字发票。']);
        }
        return $original;
    }

    private function lockRedDraft(FinanceInvoice $original, int $id, ?string $token): FinanceInvoice
    {
        $draft = $original->redInvoices()->where('status', FinanceConstants::STATUS_DRAFT)->lockForUpdate()->find($id);
        if (!$draft || $draft->invoice_direction !== $original->invoice_direction || $draft->currency !== $original->currency
            || $draft->party_type !== $original->party_type || (int) $draft->party_id !== (int) $original->party_id) {
            throw ValidationException::withMessages(['draft_id' => '红冲草稿状态或归属与原蓝票不符，请重新核对。']);
        }
        if ($token !== null && !hash_equals($draft->redDraftToken(), $token)) {
            abort(409, '红冲草稿已变更，请刷新后核对再操作。');
        }
        // 历史误匹配必须先按原链路撤销，不能把正向占用混入本次负向冲减。
        if ($draft->allocations()->where('status', FinanceConstants::ALLOCATION_ACTIVE)->lockForUpdate()->first()) {
            throw ValidationException::withMessages(['allocations' => '红冲草稿存在正向匹配，请先撤销匹配再办理红冲。']);
        }
        return $draft;
    }

    private function recordRedConfirmation(FinanceInvoice $original, FinanceInvoice $red, int $operatorId, bool $fromDraft): void
    {
        $this->applyRedMatchFacts($original, $red, $operatorId);
        $this->log($red, $fromDraft ? 'confirm_red_invoice' : 'create_red_invoice', $fromDraft ? FinanceConstants::STATUS_DRAFT : null,
            FinanceConstants::STATUS_RED, $operatorId, '确认红字发票，保留原匹配历史并以负向匹配冲减当前覆盖金额。');
        $this->log($original, 'red_invoice_issued', FinanceConstants::STATUS_CONFIRMED, FinanceConstants::STATUS_CONFIRMED, $operatorId, '已关联红字发票 '.$red->document_no.'，原蓝票事实不可修改。');
    }

    public function updateDraft(int $invoiceId, array $data, ?int $operatorId): FinanceInvoice
    {
        return DB::transaction(function () use ($invoiceId, $data, $operatorId): FinanceInvoice {
            $invoice = FinanceInvoice::query()->lockForUpdate()->findOrFail($invoiceId);
            $this->assertRegularInvoice($invoice);
            if ($invoice->status !== FinanceConstants::STATUS_DRAFT) {
                throw ValidationException::withMessages(['status' => '仅草稿发票可以修改。']);
            }
            $direction = (string) ($data['invoice_direction'] ?? $invoice->invoice_direction);
            $this->assertPartyDirection($direction, $data['party_type'] ?? $invoice->party_type);
            $currency = strtoupper(trim($data['currency'] ?? $invoice->currency));
            $partyChanged = (int) ($data['party_id'] ?? $invoice->party_id) !== (int) $invoice->party_id
                || ($data['party_type'] ?? $invoice->party_type) !== $invoice->party_type;
            if (($partyChanged || $direction !== $invoice->invoice_direction)
                && $invoice->allocations()->where('status', FinanceConstants::ALLOCATION_ACTIVE)->lockForUpdate()->first()) {
                throw ValidationException::withMessages($partyChanged
                    ? ['party_id' => '该发票草稿已有匹配记录，请先撤销匹配后再更换往来单位。']
                    : ['invoice_direction' => '该发票草稿已有匹配记录，请先撤销匹配后再更换发票方向。']);
            }
            // 匹配历史没有独立币种列。即使已撤销，也不能用新币种重解释原记录金额。
            if ($currency !== $invoice->currency && $invoice->allocations()->exists()) {
                throw ValidationException::withMessages(['currency' => '已有匹配历史的发票不能更换币种，请另建草稿。']);
            }
            $party = isset($data['party_id']) || isset($data['party_type'])
                ? $this->parties->resolve((string) ($data['party_type'] ?? $invoice->party_type), (int) ($data['party_id'] ?? $invoice->party_id))
                : [];
            $facts = $this->invoiceTaxFacts($data);
            $this->assertAmountLimit($facts['amount_incl_tax'], $currency, $data['invoice_date'] ?? $invoice->invoice_date?->toDateString() ?? today()->toDateString());
            $excl = $facts['amount_excl_tax'];
            $tax = $facts['tax_amount'];
            $incl = $facts['amount_incl_tax'];
            $invoice->fill([
                'currency' => $currency,
                'invoice_direction' => $direction, 'invoice_no' => $data['invoice_no'] ?? $invoice->invoice_no,
                'invoice_code' => $data['invoice_code'] ?? $invoice->invoice_code,
                'invoice_type' => $data['invoice_type'] ?? $invoice->invoice_type,
                'invoice_date' => $data['invoice_date'] ?? $invoice->invoice_date,
                'received_date' => $data['received_date'] ?? $invoice->received_date,
                'amount_excl_tax' => $excl, 'tax_amount' => $tax, 'amount_incl_tax' => $incl,
                'tax_detail' => $facts['tax_detail'], 'remark' => $data['remark'] ?? $invoice->remark,
                ...$party,
            ]);
            $invoice->save();
            $this->log($invoice, 'update_draft', FinanceConstants::STATUS_DRAFT, FinanceConstants::STATUS_DRAFT, $operatorId, '修改发票草稿');
            return $invoice->fresh();
        }, 5);
    }

    public function allocate(int $invoiceId, array $rows, ?int $operatorId = null): array
    {
        try {
            return DB::transaction(function () use ($invoiceId, $rows, $operatorId): array {
                $invoice = FinanceInvoice::query()->lockForUpdate()->findOrFail($invoiceId);
                $this->assertRegularInvoice($invoice);
                if ($rows === []) {
                    throw ValidationException::withMessages(['items' => '请至少选择一条新的结算来源并填写匹配金额。']);
                }
                if ($invoice->status !== FinanceConstants::STATUS_DRAFT) {
                    throw ValidationException::withMessages(['status' => '只有草稿发票可以分摊业务来源。']);
                }
                $this->assertCentDraft($invoice);
                $this->assertAmountLimit((string) $invoice->amount_incl_tax, $invoice->currency, $invoice->invoice_date?->toDateString() ?? today()->toDateString());
                $allocated = $this->activeTotalForInvoice($invoice->id);
                $remaining = Money::sub((string) $invoice->amount_incl_tax, $allocated);
                $created = [];
                foreach ($rows as $row) {
                    $source = $this->resolveInvoiceSource($invoice, (string) $row['source_business_type'], (int) $row['source_document_id']);
                    $amount = Money::settle((string) $row['allocated_amount']);
                    $sourceRemaining = $this->remainingForSource($source);
                    if (Money::compare($amount, '0') <= 0 || Money::compare($amount, $remaining) > 0 || Money::compare($amount, $sourceRemaining) > 0) {
                        throw ValidationException::withMessages(['allocated_amount' => '发票分摊金额无效或超过可开票余额。']);
                    }
                    $created[] = FinanceInvoiceAllocation::create([
                        'invoice_id' => $invoice->id, 'source_business_type' => $source['type'],
                        'source_document_id' => $source['id'], 'source_document_no' => $source['no'],
                        'source_amount_snapshot' => $source['amount'], 'allocated_amount' => $amount,
                        'status' => FinanceConstants::ALLOCATION_ACTIVE,
                        'idempotency_key' => $row['idempotency_key'] ?? ('INV-MATCH-'.$invoice->id.'-'.$source['id'].'-'.Str::uuid()),
                    ]);
                    $remaining = Money::sub($remaining, $amount);
                    if ($source['type'] === FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE) {
                        $this->purchaseSettlementSources->refresh((int) $source['id']);
                    }
                }
                $this->log($invoice, 'match', $invoice->status, $invoice->status, $operatorId, '完成发票匹配');
                return ['allocations' => $created, 'remaining_amount' => $remaining];
            }, 5);
        } catch (QueryException $exception) {
            if (str_contains(strtolower($exception->getMessage()), 'duplicate')) {
                throw ValidationException::withMessages(['idempotency_key' => '该发票分摊请求已经处理，不能重复提交。']);
            }
            throw $exception;
        }
    }

    /**
     * Append a new matching batch to a draft invoice.
     *
     * A saved match is an accounting trace, not a form snapshot: later matching
     * must never overwrite an earlier allocation. Reversal is handled by the
     * dedicated reversal action so the history remains auditable.
     */
    public function saveMatches(int $invoiceId, array $rows, ?int $operatorId): array
    {
        return $this->allocate($invoiceId, $rows, $operatorId);
    }

    public function confirm(int $invoiceId, ?int $operatorId): FinanceInvoice
    {
        return DB::transaction(function () use ($invoiceId, $operatorId): FinanceInvoice {
            $invoice = FinanceInvoice::query()->lockForUpdate()->findOrFail($invoiceId);
            $this->assertRegularInvoice($invoice);
            if ($invoice->status !== FinanceConstants::STATUS_DRAFT) throw ValidationException::withMessages(['status' => '只有草稿发票可以确认。']);
            $this->assertAmountLimit((string) $invoice->amount_incl_tax, $invoice->currency, $invoice->invoice_date?->toDateString() ?? today()->toDateString());
            $this->assertCentDraft($invoice);
            $matches = $invoice->allocations()->where('status', FinanceConstants::ALLOCATION_ACTIVE)
                ->orderBy('source_business_type')->orderBy('source_document_id')->orderBy('id')->lockForUpdate()->get();
            $total = $matches->reduce(fn (string $sum, $row) => Money::add($sum, (string) $row->allocated_amount), '0.0000');
            if ($matches->isEmpty() || Money::compare($total, (string) $invoice->amount_incl_tax) !== 0) {
                throw ValidationException::withMessages(['allocations' => '发票必须完整分摊到业务来源后才能确认。']);
            }
            if ($invoice->invoice_direction === FinanceConstants::INVOICE_PURCHASE && !FinanceAttachment::query()
                ->where('document_type', 'finance_invoice')->where('document_id', $invoice->id)
                ->where('attachment_type', 'invoice_scan')->where('status', 'active')->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['attachments' => '采购进项发票确认前必须上传发票扫描件。']);
            }
            // 旧草稿可能带着其他单位的匹配。按来源顺序重新锁定同一业务事实，不能只核对合计。
            $sourceIds = [];
            foreach ($matches->unique(fn ($row) => $row->source_business_type.':'.$row->source_document_id) as $match) {
                $source = $this->resolveInvoiceSource($invoice, $match->source_business_type, (int) $match->source_document_id, true);
                if (Money::compare($this->remainingForSource($source), '0') < 0) {
                    throw ValidationException::withMessages(['allocated_amount' => '业务来源可开票余额已变化，请重新核对匹配。']);
                }
                if ($source['type'] === FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE) $sourceIds[] = $source['id'];
            }
            $invoice->update(['status' => FinanceConstants::STATUS_CONFIRMED, 'confirmed_by' => $operatorId, 'confirmed_at' => now()]);
            foreach ($sourceIds as $sourceId) {
                $this->purchaseSettlementSources->refresh($sourceId, $operatorId);
            }
            $this->log($invoice, 'confirm', FinanceConstants::STATUS_DRAFT, FinanceConstants::STATUS_CONFIRMED, $operatorId, '确认发票');
            return $invoice->fresh();
        }, 5);
    }

    public function reverseAllocation(int $allocationId, string $reason, ?int $operatorId = null): FinanceInvoiceAllocation
    {
        return DB::transaction(function () use ($allocationId, $reason, $operatorId): FinanceInvoiceAllocation {
            $invoiceId = FinanceInvoiceAllocation::query()->findOrFail($allocationId)->invoice_id;
            $invoice = FinanceInvoice::query()->lockForUpdate()->findOrFail($invoiceId);
            $allocation = $invoice->allocations()->lockForUpdate()->findOrFail($allocationId);
            if ($invoice->status !== FinanceConstants::STATUS_DRAFT || $allocation->status !== FinanceConstants::ALLOCATION_ACTIVE) {
                throw ValidationException::withMessages(['status' => '只有草稿发票的有效分摊可以撤销。']);
            }
            if (trim($reason) === '') throw ValidationException::withMessages(['reason' => '撤销原因必填。']);
            $allocation->update(['status' => FinanceConstants::ALLOCATION_REVERSED]);
            $reversal = FinanceInvoiceAllocation::create([
                'invoice_id' => $allocation->invoice_id, 'source_business_type' => $allocation->source_business_type,
                'source_document_id' => $allocation->source_document_id, 'source_document_no' => $allocation->source_document_no,
                'source_amount_snapshot' => $allocation->source_amount_snapshot,
                'allocated_amount' => Money::negate((string) $allocation->allocated_amount),
                'status' => FinanceConstants::ALLOCATION_REVERSAL, 'reversal_of_id' => $allocation->id,
                'idempotency_key' => 'INV-REV-'.$allocation->id,
            ]);
            if ($allocation->source_business_type === FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE) {
                $this->purchaseSettlementSources->refresh((int) $allocation->source_document_id);
            }
            $this->log($invoice, 'reverse_match', $invoice->status, $invoice->status, $operatorId, '撤销发票匹配：'.$reason);
            return $reversal;
        }, 5);
    }

    private function assertPartyDirection(string $direction, string $partyType): void
    {
        if (!(($direction === FinanceConstants::INVOICE_SALES && $partyType === FinanceConstants::PARTY_CUSTOMER)
            || ($direction === FinanceConstants::INVOICE_PURCHASE && $partyType === FinanceConstants::PARTY_SUPPLIER))) {
            throw ValidationException::withMessages(['party_type' => '进项发票必须选择供应商，销项发票必须选择客户。']);
        }
    }

    private function assertRegularInvoice(FinanceInvoice $invoice): void
    {
        if ($invoice->red_invoice_of_id !== null) {
            throw ValidationException::withMessages(['red_invoice_of_id' => $invoice->status === FinanceConstants::STATUS_DRAFT
                ? '该单据为红冲草稿，请通过红冲流程处理。' : '该单据为红冲发票，请通过红冲流程处理。']);
        }
    }

    private function resolveInvoiceSource(FinanceInvoice $invoice, string $type, int $id, bool $confirming = false): array
    {
        $expectedType = match ($invoice->invoice_direction) {
            FinanceConstants::INVOICE_SALES => FinanceConstants::SOURCE_SALES_ORDER,
            FinanceConstants::INVOICE_PURCHASE => FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE,
            default => null,
        };
        if ($type !== $expectedType) {
            throw ValidationException::withMessages(['source_business_type' => '发票方向与业务来源不一致。']);
        }
        try {
            $source = $this->sources->resolve($type, $id, $confirming ? 'invoice_confirmation' : 'invoice');
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages(['source_document_id' => '匹配的业务来源已不存在，请撤销匹配后重新选择。']);
        }
        if ($source['type'] !== $expectedType || $source['partyType'] !== $invoice->party_type
            || $source['partyId'] !== (int) $invoice->party_id || $source['currency'] !== $invoice->currency) {
            throw ValidationException::withMessages(['source_document_id' => '发票与业务来源的往来单位、方向或币种不一致，请重新核对匹配。']);
        }
        if ($type === FinanceConstants::SOURCE_SALES_ORDER && !SalesOrder::whereKey($id)->whereIn('order_status', ['confirmed', 'closed'])->exists()) {
            throw ValidationException::withMessages(['source_document_id' => '仅已确认或已关闭的销售订单可开票。']);
        }
        return $source;
    }

    /**
     * Tax details are the source of truth for an invoice amount.  Header
     * figures are accepted only as a cross-check so callers cannot submit an
     * empty or unrelated tax-detail list.
     */
    private function invoiceTaxFacts(array $data): array
    {
        $rows = $data['tax_detail'] ?? [];
        if (!is_array($rows) || $rows === []) {
            throw ValidationException::withMessages(['tax_detail' => '请至少填写一条税率明细。']);
        }

        $excl = '0.0000';
        $tax = '0.0000';
        $scale = 2;
        $normalizedRows = [];
        foreach ($rows as $index => $row) {
            $rate = (float) ($row['tax_rate'] ?? -1);
            $rawExcl = trim((string) ($row['amount_excl_tax'] ?? ''));
            $rawTax = trim((string) ($row['tax_amount'] ?? ''));
            if (!preg_match('/^\d+(\.\d{1,4})?$/', $rawExcl) || !preg_match('/^\d+(\.\d{1,4})?$/', $rawTax)) {
                throw ValidationException::withMessages(["tax_detail.$index" => '税率明细中的未税金额和税额必须为有效金额。']);
            }
            $lineExcl = Money::normalize($rawExcl, $scale);
            $lineTax = Money::normalize($rawTax, $scale);
            if ($rate < 0 || $rate > 100 || Money::compare($lineExcl, '0') < 0 || Money::compare($lineTax, '0') < 0) {
                throw ValidationException::withMessages(["tax_detail.$index" => '税率明细金额无效。']);
            }
            $basis = $row['amount_basis'] ?? 'net';
            $lineIncl = Money::settle(Money::add($lineExcl, $lineTax));
            $rateText = number_format($rate, 8, '.', '');
            if ($basis === 'gross' || isset($row['amount_incl_tax'])) {
                if (!isset($row['amount_incl_tax']) || Money::compare(Money::settle((string) $row['amount_incl_tax']), $lineIncl) !== 0) {
                    throw ValidationException::withMessages(["tax_detail.$index.amount_incl_tax" => '本行未税金额加税额必须等于录入的含税金额。']);
                }
            }
            if ($basis === 'gross') {
                if (Money::netFromGross($lineIncl, $rateText) !== $lineExcl) {
                    throw ValidationException::withMessages(["tax_detail.$index.amount_excl_tax" => '本行未税金额与含税金额和税率不符。']);
                }
            } else {
                $calculatedTax = Money::settle(bcdiv(bcmul($lineExcl, $rateText, 10), '100', 12));
                if ($lineTax !== $calculatedTax) {
                    throw ValidationException::withMessages(["tax_detail.$index.tax_amount" => "本行按未税金额和税率计算的税额应为 {$calculatedTax}。"]);
                }
            }
            $excl = Money::add($excl, $lineExcl);
            $tax = Money::add($tax, $lineTax);
            $normalizedRows[] = ['tax_rate' => $rate, 'amount_basis' => $basis, 'amount_incl_tax' => $lineIncl, 'amount_excl_tax' => $lineExcl, 'tax_amount' => $lineTax];
        }

        $excl = Money::normalize($excl, $scale);
        $tax = Money::normalize($tax, $scale);
        $incl = Money::normalize(Money::add($excl, $tax), $scale);
        foreach (['amount_excl_tax' => $excl, 'tax_amount' => $tax, 'amount_incl_tax' => $incl] as $key => $value) {
            if (array_key_exists($key, $data) && Money::compare(Money::normalize((string) $data[$key], $scale), $value) !== 0) {
                throw ValidationException::withMessages([$key => '发票金额必须由税率明细汇总生成，不能与明细不一致。']);
            }
        }
        if (Money::compare($incl, '0') <= 0) {
            throw ValidationException::withMessages(['tax_detail' => '税率明细的价税合计必须大于 0。']);
        }

        return ['amount_excl_tax' => $excl, 'tax_amount' => $tax, 'amount_incl_tax' => $incl, 'tax_detail' => $normalizedRows];
    }

    private function activeTotalForInvoice(int $invoiceId): string
    {
        return Money::normalize((string) FinanceInvoiceAllocation::query()->where('invoice_id', $invoiceId)->where('status', FinanceConstants::ALLOCATION_ACTIVE)->sum('allocated_amount'));
    }

    private function assertCentDraft(FinanceInvoice $invoice): void
    {
        foreach (['amount_excl_tax', 'tax_amount', 'amount_incl_tax'] as $field) {
            if (Money::compare((string) $invoice->$field, Money::normalize((string) $invoice->$field, 2)) !== 0) {
                throw ValidationException::withMessages(['amount_incl_tax' => '该草稿仍有分以下金额，请返回编辑页核对税率明细并保存草稿后重新匹配。']);
            }
        }
        if ($invoice->allocations()->where('status', FinanceConstants::ALLOCATION_ACTIVE)
            ->whereRaw('allocated_amount <> ROUND(allocated_amount, 2)')->exists()) {
            throw ValidationException::withMessages(['allocations' => '该草稿含原四位小数的匹配记录，请到发票详情撤销这些匹配，再重新匹配。']);
        }
    }

    private function validateRedAmounts(FinanceInvoice $original, array $data, ?int $excludeId = null): void
    {
        if (($data['currency'] ?? $original->currency) !== $original->currency
            || ($data['invoice_direction'] ?? $original->invoice_direction) !== $original->invoice_direction) {
            throw ValidationException::withMessages(['currency' => '红字发票必须与原蓝票方向及币种一致。']);
        }
        $this->assertAmountLimit((string) $data['amount_incl_tax'], $original->currency, (string) $data['red_date']);
        if (!in_array((string) ($data['red_scope'] ?? ''), ['full', 'partial'], true) || trim((string) ($data['red_reason'] ?? '')) === '') {
            throw ValidationException::withMessages(['red_scope' => '请选择红冲方式并填写红冲原因。']);
        }
        $redRows = FinanceInvoice::query()->where('red_invoice_of_id', $original->id)
            ->whereIn('status', [FinanceConstants::STATUS_RED, FinanceConstants::STATUS_DRAFT])
            ->when($excludeId, fn ($q) => $q->whereKeyNot($excludeId))->lockForUpdate();
        $reversed = $redRows->selectRaw('SUM(amount_incl_tax) AS gross, SUM(amount_excl_tax) AS net, SUM(tax_amount) AS tax')->first();
        $remaining = Money::sub((string) $original->amount_incl_tax, (string) ($reversed->gross ?? '0'));
        $remainingExcl = Money::sub((string) $original->amount_excl_tax, (string) ($reversed->net ?? '0'));
        $remainingTax = Money::sub((string) $original->tax_amount, (string) ($reversed->tax ?? '0'));
        $excl = Money::normalize((string) $data['amount_excl_tax']); $tax = Money::normalize((string) $data['tax_amount']); $incl = Money::normalize((string) $data['amount_incl_tax']);
        if (Money::compare($remaining, '0') <= 0 || Money::compare($excl, '0') < 0 || Money::compare($tax, '0') < 0 || Money::compare($incl, '0') <= 0
            || Money::compare($excl, $remainingExcl) > 0 || Money::compare($tax, $remainingTax) > 0
            || Money::compare(Money::add($excl, $tax), $incl) !== 0 || Money::compare($incl, $remaining) > 0
            || ((string) $data['red_scope'] === 'full' && Money::compare($incl, $remaining) !== 0)) {
            throw ValidationException::withMessages(['amount_incl_tax' => '请核对可红冲的未税金额和税额，全额红冲须冲完两项余额。']);
        }
    }

    private function redInvoiceFacts(FinanceInvoice $original, array $data): array
    {
        $scale = 2;
        // 历史蓝票的分以下金额仍按原精度红冲，不能舍掉已经确认的财务事实。
        foreach (['amount_excl_tax', 'tax_amount', 'amount_incl_tax'] as $field) {
            if (Money::compare((string) $original->$field, Money::normalize((string) $original->$field, 2)) !== 0) $scale = 4;
        }
        if ($scale === 2 && $original->redInvoices()->whereIn('status', [FinanceConstants::STATUS_RED, FinanceConstants::STATUS_DRAFT])
            ->whereRaw('(amount_excl_tax <> ROUND(amount_excl_tax, 2) OR tax_amount <> ROUND(tax_amount, 2) OR amount_incl_tax <> ROUND(amount_incl_tax, 2))')->exists()) $scale = 4;
        $facts = [];
        foreach (['amount_excl_tax', 'tax_amount', 'amount_incl_tax'] as $field) $facts[$field] = Money::normalize((string) $data[$field], $scale);
        $facts['tax_detail'] = isset($data['tax_detail']) ? array_map(function (array $row) use ($scale): array {
            foreach (['amount_excl_tax', 'tax_amount'] as $field) {
                if (isset($row[$field])) $row[$field] = Money::normalize((string) $row[$field], $scale);
            }
            return $row;
        }, $data['tax_detail']) : null;
        return $facts;
    }

    private function applyRedMatchFacts(FinanceInvoice $original, FinanceInvoice $red, ?int $operatorId): void
    {
        $toReverse = (string) $red->amount_incl_tax;
        $sourceIds = [];
        $reversed = [];
        $prior = FinanceInvoiceAllocation::query()->whereHas('invoice', fn ($q) => $q
            ->where('red_invoice_of_id', $original->id)->where('status', FinanceConstants::STATUS_RED))
            ->where('status', FinanceConstants::ALLOCATION_ACTIVE)
            ->selectRaw('source_business_type, source_document_id, SUM(allocated_amount) AS total')
            ->groupBy('source_business_type', 'source_document_id')->lockForUpdate()->get();
        foreach ($prior as $row) {
            $reversed[$row->source_business_type][$row->source_document_id] = Money::negate((string) $row->total);
        }

        $allocations = FinanceInvoiceAllocation::query()->where('invoice_id', $original->id)
            ->where('status', FinanceConstants::ALLOCATION_ACTIVE)->orderBy('id')->lockForUpdate()->get();
        foreach ($allocations as $allocation) {
            if (Money::compare($toReverse, '0') <= 0) break;
            $type = $allocation->source_business_type;
            $id = $allocation->source_document_id;
            $used = $reversed[$type][$id] ?? '0';
            $positive = Money::maxZero((string) $allocation->allocated_amount);
            // 历次红冲按原匹配顺序占用同一来源，下一次只能冲其剩余金额。
            $remaining = Money::sub($positive, $used);
            $reversed[$type][$id] = Money::maxZero(Money::sub($used, $positive));
            if (Money::compare($remaining, '0') <= 0) continue;

            $part = Money::compare($remaining, $toReverse) > 0 ? $toReverse : $remaining;
            FinanceInvoiceAllocation::create([
                'invoice_id' => $red->id, 'source_business_type' => $type, 'source_document_id' => $id,
                'source_document_no' => $allocation->source_document_no, 'source_amount_snapshot' => $allocation->source_amount_snapshot,
                'allocated_amount' => Money::negate($part), 'status' => FinanceConstants::ALLOCATION_ACTIVE,
                'idempotency_key' => 'INV-RED-'.$red->id.'-SRC-'.$allocation->id,
            ]);
            $toReverse = Money::sub($toReverse, $part);
            if ($type === FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE) $sourceIds[(int) $id] = true;
        }
        if (Money::compare($toReverse, '0') > 0) {
            throw ValidationException::withMessages(['allocations' => '原蓝票的有效匹配不足以完成本次红冲，请先核对原票及历史红冲记录。']);
        }
        foreach (array_keys($sourceIds) as $sourceId) $this->purchaseSettlementSources->refresh((int) $sourceId, $operatorId);
    }

    private function remainingForSource(array $source): string
    {
        // resolve 已锁定来源。销项既可按申请开票，也可手工匹配，两个入口必须扣除对方已占用的额度。
        $used = FinanceInvoiceAllocation::query()->where('source_business_type', $source['type'])->where('source_document_id', $source['id'])
            ->where('status', FinanceConstants::ALLOCATION_ACTIVE)->whereHas('invoice', fn ($q) => $q->where('currency', $source['currency'])
                ->whereIn('status', [FinanceConstants::STATUS_DRAFT, FinanceConstants::STATUS_CONFIRMED, FinanceConstants::STATUS_RED]))
            ->lockForUpdate()->sum('allocated_amount');
        $remaining = Money::sub($source['amount'], Money::settle((string) $used));
        if ($source['type'] === FinanceConstants::SOURCE_SALES_ORDER) {
            $pending = SalesInvoiceRequest::query()->where('sales_order_id', $source['id'])->where('currency', $source['currency'])
                ->where('status', SalesInvoiceRequestService::PENDING)->lockForUpdate()->sum('amount');
            $remaining = Money::sub($remaining, (string) $pending);
        }
        return $remaining;
    }

    private function log(FinanceInvoice $invoice, string $action, ?string $from, ?string $to, ?int $operatorId, string $content): void
    {
        FinanceOperationLog::create([
            'document_type' => 'finance_invoice', 'document_id' => $invoice->id, 'action' => $action,
            'from_status' => $from, 'to_status' => $to, 'operator_id' => $operatorId,
            'operator_name' => $operatorId ? '操作人#'.$operatorId : '系统', 'content' => $content,
            'fact_snapshot' => ['document_no' => $invoice->document_no, 'amount_incl_tax' => $invoice->amount_incl_tax, 'currency' => $invoice->currency],
        ]);
    }
}
