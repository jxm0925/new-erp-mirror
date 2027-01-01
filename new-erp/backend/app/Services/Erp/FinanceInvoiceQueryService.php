<?php

namespace App\Services\Erp;

use App\Domain\Finance\FinanceConstants;
use App\Domain\Finance\Money;
use App\Models\Erp\FinanceInvoice;
use App\Models\Erp\FinanceInvoiceAllocation;
use App\Models\Erp\FinanceOperationLog;
use App\Models\Erp\PurchaseSettlementSource;
use App\Models\Erp\SalesInvoiceRequest;
use App\Models\Erp\SalesOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * Read model for the invoice register. Invoice matching is deliberately
 * separate from payment allocation: the former proves tax-document coverage,
 * the latter proves cash settlement.
 */
class FinanceInvoiceQueryService
{
    public function __construct(
        private readonly SalesFinanceSettlementService $settlements,
        private readonly FinanceExchangeRateService $rates,
    ) {}

    public function paginate(array $filters, int $perPage): array
    {
        $query = $this->baseQuery($filters);
        $groups = $this->summary(clone $query);
        $page = $this->withRedUsage($query)->latest('invoice_date')->latest('id')->paginate($perPage);
        $matched = $this->matchedTotals($page->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all());

        return [
            ...$page->toArray(),
            'data' => $this->withSalesLinks($page->getCollection()->map(fn (FinanceInvoice $invoice) => $this->payload($invoice, $matched[(int) $invoice->id] ?? '0.0000'))->values()->all()),
            'summary_by_currency' => $groups,
            'summary' => count($groups) === 1 ? $groups[0] : [
                'invoice_total_amount' => $groups ? null : '0.0000',
                'confirmed_amount' => $groups ? null : '0.0000',
                'unmatched_amount' => $groups ? null : '0.0000',
                'pending_red_amount' => $groups ? null : '0.0000',
            ],
        ];
    }

    /** 已确认红字和未完成的红字草稿都占用原票额度，列表与详情只在尚有剩余额度时允许新开。 */
    private function withRedUsage(Builder $query): Builder
    {
        return $query->withSum(['redInvoices as red_used_amount' => fn ($red) => $red
            ->whereIn('status', [FinanceConstants::STATUS_RED, FinanceConstants::STATUS_DRAFT])], 'amount_incl_tax');
    }

    /** 销项发票带出关联的销售订单和开票申请单号，便于在发票管理里直接追溯。 */
    private function withSalesLinks(array $rows): array
    {
        $ids = array_values(array_map(fn ($row) => (int) $row['id'], array_filter($rows, fn ($row) => ($row['invoice_direction'] ?? null) === FinanceConstants::INVOICE_SALES)));
        if ($ids === []) return $rows;
        $orders = FinanceInvoiceAllocation::query()->whereIn('invoice_id', $ids)
            ->where('source_business_type', FinanceConstants::SOURCE_SALES_ORDER)->where('status', FinanceConstants::ALLOCATION_ACTIVE)
            ->get(['invoice_id', 'source_document_id', 'source_document_no'])->groupBy('invoice_id');
        $requests = SalesInvoiceRequest::query()->whereIn('finance_invoice_id', $ids)->pluck('request_no', 'finance_invoice_id');
        foreach ($rows as &$row) {
            if (($row['invoice_direction'] ?? null) !== FinanceConstants::INVOICE_SALES) continue;
            $row['sales_orders'] = ($orders[(int) $row['id']] ?? collect())->unique('source_document_id')->map(fn ($a) => ['id' => (int) $a->source_document_id, 'no' => $a->source_document_no])->values()->all();
            $row['invoice_request_no'] = $requests[(int) $row['id']] ?? null;
        }
        return $rows;
    }

    /** 只取同一往来单位、同币种来源。草稿预占和已确认红冲均参与计算，收付款核销不参与。 */
    public function matchingSources(int $invoiceId, int $partyId, array $filters, int $perPage): array
    {
        $invoice = FinanceInvoice::query()->findOrFail($invoiceId);
        $sales = $invoice->invoice_direction === FinanceConstants::INVOICE_SALES;
        $type = $sales ? FinanceConstants::SOURCE_SALES_ORDER : FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE;
        $partyType = $sales ? FinanceConstants::PARTY_CUSTOMER : FinanceConstants::PARTY_SUPPLIER;
        if (!in_array($invoice->invoice_direction, [FinanceConstants::INVOICE_PURCHASE, FinanceConstants::INVOICE_SALES], true)
            || $invoice->party_type !== $partyType || (int) $invoice->party_id !== $partyId
            || $invoice->status !== FinanceConstants::STATUS_DRAFT || $invoice->red_invoice_of_id !== null) {
            throw ValidationException::withMessages(['invoice_id' => '仅同一往来单位的蓝字发票草稿可以匹配来源。']);
        }
        $this->rates->assertEnabledCurrency($invoice->currency);
        $matches = FinanceInvoiceAllocation::query()->from('erp_finance_invoice_allocations as a')
            ->join('erp_finance_invoices as i', 'i.id', '=', 'a.invoice_id')
            ->where('a.source_business_type', $type)->where('a.status', FinanceConstants::ALLOCATION_ACTIVE)
            ->where('i.currency', $invoice->currency)
            ->whereIn('i.status', [FinanceConstants::STATUS_CONFIRMED, FinanceConstants::STATUS_RED, FinanceConstants::STATUS_DRAFT])
            ->groupBy('a.source_document_id')->select('a.source_document_id')
            ->selectRaw('SUM(CASE WHEN i.status <> ? THEN a.allocated_amount ELSE 0 END) AS official', [FinanceConstants::STATUS_DRAFT])
            ->selectRaw('SUM(CASE WHEN i.status = ? THEN a.allocated_amount ELSE 0 END) AS reserved', [FinanceConstants::STATUS_DRAFT])
            ->selectRaw('SUM(CASE WHEN i.id = ? THEN a.allocated_amount ELSE 0 END) AS current_matched', [$invoiceId]);

        if ($sales) {
            $pending = SalesInvoiceRequest::query()->where('currency', $invoice->currency)
                ->where('status', SalesInvoiceRequestService::PENDING)->selectRaw('sales_order_id, SUM(amount) AS pending')->groupBy('sales_order_id');
            $query = SalesOrder::query()->from('erp_sales_orders as src')
                ->where('src.customer_id', $partyId)->where('src.order_source', '<>', 'legacy')
                ->whereIn('src.order_status', ['confirmed', 'closed'])
                ->leftJoinSub($pending, 'requests', 'requests.sales_order_id', '=', 'src.id')
                ->select('src.id', 'src.order_date', 'src.sales_order_no', 'src.funding_policy_snapshot', 'src.total_amount',
                    'src.final_receivable_amount', 'src.short_closed_at', 'requests.pending');
            $number = 'src.sales_order_no';
            $date = 'src.order_date';
        } else {
            $query = PurchaseSettlementSource::query()->from('erp_purchase_settlement_sources as src')
                ->where('src.supplier_id', $partyId)
                ->leftJoin('erp_purchase_receipts as r', 'r.id', '=', 'src.source_receipt_id')
                ->when($filters['purchase_order_no'] ?? null, fn ($q, $v) => $q->where('src.purchase_order_no_snapshot', 'like', '%'.trim($v).'%'))
                ->select('src.id', 'src.business_date', 'src.source_document_no', 'src.eligible_amount', 'src.ap_offset_amount',
                    'src.purchase_order_no_snapshot', 'r.receipt_no');
            $number = 'src.source_document_no';
            $date = 'src.business_date';
        }
        $query->leftJoinSub($matches, 'm', 'm.source_document_id', '=', 'src.id')
            ->where('src.currency', $invoice->currency)
            ->when($filters['settlement_source_no'] ?? null, fn ($q, $v) => $q->where($number, 'like', '%'.trim($v).'%'))
            ->when($filters['business_date_start'] ?? null, fn ($q, $v) => $q->whereDate($date, '>=', $v))
            ->when($filters['business_date_end'] ?? null, fn ($q, $v) => $q->whereDate($date, '<=', $v))
            ->addSelect('m.official', 'm.reserved', 'm.current_matched')->latest($date)->latest('src.id');

        // 销售应收优先取冻结快照。复用领域计算，逐行累计筛选汇总，仅保留当前分页的记录。
        $summary = ['currency' => $invoice->currency, 'payable_amount' => '0.0000', 'invoiced_amount' => '0.0000', 'available_amount' => '0.0000'];
        $page = LengthAwarePaginator::resolveCurrentPage();
        $offset = ($page - 1) * $perPage;
        $total = 0;
        $rows = [];
        foreach ($query->cursor() as $source) {
            $gross = $sales ? $this->settlements->receivableAmount($source)
                : Money::sub(Money::settle((string) $source->eligible_amount), Money::settle((string) $source->ap_offset_amount));
            $official = Money::settle((string) ($source->official ?? '0'));
            $draft = Money::settle((string) ($source->reserved ?? '0'));
            $reserved = Money::add($draft, (string) ($source->pending ?? '0'));
            $available = Money::settle(Money::sub(Money::sub($gross, $official), $reserved));
            if (Money::compare($available, '0') <= 0) continue;
            $summary['payable_amount'] = Money::add($summary['payable_amount'], $gross);
            $summary['invoiced_amount'] = Money::add($summary['invoiced_amount'], $official);
            $summary['available_amount'] = Money::add($summary['available_amount'], $available);
            if ($total++ < $offset || count($rows) >= $perPage) continue;
            $rows[] = [
                'id' => $source->id, 'source_business_type' => $type, 'currency' => $invoice->currency,
                'settlement_source_no' => $sales ? $source->sales_order_no : $source->source_document_no,
                'purchase_order_no' => $source->purchase_order_no_snapshot, 'receipt_no' => $source->receipt_no,
                'business_date' => ($sales ? $source->order_date : $source->business_date)?->toDateString(),
                'current_payable_amount' => Money::settle($gross), 'invoiced_amount' => $official,
                'current_invoice_matched_amount' => Money::settle((string) ($source->current_matched ?? '0')),
                'available_amount' => $available, 'reserved_by_draft_amount' => $draft,
            ];
        }
        $result = new LengthAwarePaginator($rows, $total, $perPage, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
        return [...$result->toArray(), 'summary' => $summary, 'summary_by_currency' => [$summary]];
    }

    /**
     * Detail screen read model. History is deliberately paginated so a long
     * lived invoice cannot cause the browser to fetch every allocation/log.
     */
    public function detail(int $invoiceId, int $matchPerPage, int $matchPage, int $logPerPage, int $logPage): array
    {
        $invoice = $this->withRedUsage(FinanceInvoice::query())->findOrFail($invoiceId);
        $matched = $this->matchedTotals([$invoice->id])[$invoice->id] ?? '0.0000';
        $matches = FinanceInvoiceAllocation::query()
            ->where('invoice_id', $invoice->id)
            ->latest('id')
            ->paginate($matchPerPage, ['*'], 'match_page', $matchPage);

        $sourceIds = $matches->getCollection()
            ->where('source_business_type', FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE)
            ->pluck('source_document_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $sources = PurchaseSettlementSource::query()->with('receipt:id,receipt_no')
            ->whereIn('id', $sourceIds)->get()->keyBy('id');

        $salesIds = $matches->getCollection()->where('source_business_type', FinanceConstants::SOURCE_SALES_ORDER)->pluck('source_document_id');
        $salesOrders = SalesOrder::query()->whereIn('id', $salesIds)->get(['id', 'order_date'])->keyBy('id');

        $logs = FinanceOperationLog::query()
            ->where('document_type', 'finance_invoice')
            ->where('document_id', $invoice->id)
            ->latest('id')
            ->paginate($logPerPage, ['*'], 'log_page', $logPage);

        return [
            'invoice' => $this->payload($invoice, $matched),
            'attachments' => $invoice->attachments()->where('status', 'active')->latest('id')->get()->map(fn ($attachment) => [
                'id' => $attachment->id,
                'attachment_type' => $attachment->attachment_type,
                'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'file_size' => (int) $attachment->file_size,
                'uploaded_at' => $attachment->uploaded_at?->format('Y-m-d H:i:s'),
            ])->values(),
            'match_history' => [
                ...$matches->toArray(),
                'data' => $matches->getCollection()->map(function (FinanceInvoiceAllocation $allocation) use ($sources, $salesOrders): array {
                    $id = (int) $allocation->source_document_id;
                    $source = $allocation->source_business_type === FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE ? $sources->get($id) : null;
                    $order = $allocation->source_business_type === FinanceConstants::SOURCE_SALES_ORDER ? $salesOrders->get($id) : null;
                    return [
                        'id' => $allocation->id,
                        'source_business_type' => $allocation->source_business_type,
                        'source_business_type_label' => match ($allocation->source_business_type) {
                            FinanceConstants::SOURCE_PURCHASE_SETTLEMENT_SOURCE => '采购结算单',
                            FinanceConstants::SOURCE_SALES_ORDER => '销售订单',
                            FinanceConstants::SOURCE_SALES_ORDER_REFUND => '销售退款',
                            FinanceConstants::SOURCE_PURCHASE_RECEIPT => '采购到货单',
                            FinanceConstants::SOURCE_PURCHASE_RETURN_AP_OFFSET => '采购退货抵扣',
                            FinanceConstants::SOURCE_PURCHASE_RETURN_SUPPLIER_REFUND => '采购退款',
                            FinanceConstants::SOURCE_PURCHASE_EXCHANGE => '采购换货',
                            default => $allocation->source_business_type,
                        },
                        'source_document_no' => $allocation->source_document_no,
                        'purchase_order_no' => $source?->purchase_order_no_snapshot,
                        'receipt_no' => $source?->receipt?->receipt_no,
                        'business_date' => $source?->business_date?->toDateString() ?? $order?->order_date?->toDateString(),
                        'source_amount_snapshot' => Money::normalize((string) $allocation->source_amount_snapshot),
                        'allocated_amount' => Money::normalize((string) $allocation->allocated_amount),
                        'tax_amount' => null,
                        'status' => $allocation->status,
                        'created_at' => $allocation->created_at?->format('Y-m-d H:i:s'),
                    ];
                })->values(),
            ],
            'operation_logs' => [
                ...$logs->toArray(),
                'data' => $logs->getCollection()->map(fn (FinanceOperationLog $log) => [
                    'id' => $log->id,
                    'action' => $log->action,
                    'operator_name' => $log->operator_name ?: '系统',
                    'content' => $log->content,
                    'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
                ])->values(),
            ],
        ];
    }

    /** Read-only source of truth for the red-invoice page. */
    public function redPreview(int $invoiceId, ?int $draftId = null): array
    {
        $invoice = FinanceInvoice::query()->findOrFail($invoiceId);
        if (!in_array($invoice->invoice_direction, [FinanceConstants::INVOICE_PURCHASE, FinanceConstants::INVOICE_SALES], true)
            || $invoice->status !== FinanceConstants::STATUS_CONFIRMED
            || $invoice->red_invoice_of_id !== null) {
            throw ValidationException::withMessages(['invoice_id' => '仅已确认的进项或销项蓝票可开具红字发票。']);
        }
        $this->rates->assertEnabledCurrency($invoice->currency);
        $draft = null;
        if ($draftId !== null) {
            $draft = $invoice->redInvoices()->where('status', FinanceConstants::STATUS_DRAFT)->find($draftId);
            if (!$draft || $draft->currency !== $invoice->currency || $draft->invoice_direction !== $invoice->invoice_direction
                || $draft->party_type !== $invoice->party_type || (int) $draft->party_id !== (int) $invoice->party_id) {
                throw ValidationException::withMessages(['draft_id' => '红冲草稿不存在、已确认或不属于当前蓝票。']);
            }
        }
        // 其他草稿预占可红冲额度，但尚未入账。继续当前草稿时不能再减去自身金额。
        $used = $invoice->redInvoices()->whereIn('status', [FinanceConstants::STATUS_RED, FinanceConstants::STATUS_DRAFT])
            ->when($draftId, fn ($q) => $q->whereKeyNot($draftId))
            ->selectRaw('SUM(amount_incl_tax) AS gross, SUM(amount_excl_tax) AS net, SUM(tax_amount) AS tax')
            ->selectRaw('SUM(CASE WHEN status = ? THEN amount_incl_tax ELSE 0 END) AS confirmed_gross', [FinanceConstants::STATUS_RED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN amount_excl_tax ELSE 0 END) AS confirmed_net', [FinanceConstants::STATUS_RED])
            ->first();

        return [
            'invoice' => $this->payload($invoice->setAttribute('red_used_amount', $used->gross), $this->matchedTotals([$invoice->id])[$invoice->id] ?? '0.0000'),
            'draft' => $draft ? $this->redDraftPayload($draft) : null,
            'red_total_amount' => Money::normalize((string) ($used->confirmed_gross ?? '0')),
            'red_total_excl_tax' => Money::normalize((string) ($used->confirmed_net ?? '0')),
            'red_reserved_amount' => Money::sub((string) ($used->gross ?? '0'), (string) ($used->confirmed_gross ?? '0')),
            'red_remaining_amount' => Money::maxZero(Money::sub((string) $invoice->amount_incl_tax, (string) ($used->gross ?? '0'))),
            'red_remaining_excl_tax' => Money::maxZero(Money::sub((string) $invoice->amount_excl_tax, (string) ($used->net ?? '0'))),
            'red_remaining_tax_amount' => Money::maxZero(Money::sub((string) $invoice->tax_amount, (string) ($used->tax ?? '0'))),
        ];
    }

    public function redDraftPayload(FinanceInvoice $draft): array
    {
        return [
            ...$draft->toArray(),
            'draft_token' => $draft->redDraftToken(),
            'logs' => $draft->logs()->latest('id')->limit(10)->get(['id', 'action', 'operator_name', 'content', 'created_at']),
        ];
    }

    private function baseQuery(array $filters): Builder
    {
        $query = FinanceInvoice::query()
            ->when($filters['currency'] ?? null, fn ($q, $v) => $q->where('currency', $v))
            ->when($filters['invoice_direction'] ?? null, fn (Builder $q, string $value) => $q->where('invoice_direction', $value))
            ->when($filters['supplier_keyword'] ?? null, function (Builder $q, string $value): void {
                $q->where('party_name_snapshot', 'like', '%'.trim($value).'%');
            })
            ->when($filters['invoice_no'] ?? null, fn (Builder $q, string $value) => $q->where('invoice_no', 'like', '%'.trim($value).'%'))
            ->when($filters['invoice_code'] ?? null, fn (Builder $q, string $value) => $q->where('invoice_code', 'like', '%'.trim($value).'%'))
            ->when($filters['status'] ?? null, function (Builder $q, string $value) {
                if ($value === 'pending_red') {
                    $q->where(fn ($rows) => $rows->where('status', 'pending_red')->orWhere(fn ($red) => $red
                        ->where('status', FinanceConstants::STATUS_DRAFT)->whereNotNull('red_invoice_of_id')));
                } else {
                    $q->where('status', $value);
                }
            })
            ->when($filters['invoice_date_start'] ?? null, fn (Builder $q, string $value) => $q->whereDate('invoice_date', '>=', $value))
            ->when($filters['invoice_date_end'] ?? null, fn (Builder $q, string $value) => $q->whereDate('invoice_date', '<=', $value))
            ->when($filters['received_date_start'] ?? null, fn (Builder $q, string $value) => $q->whereDate('received_date', '>=', $value))
            ->when($filters['received_date_end'] ?? null, fn (Builder $q, string $value) => $q->whereDate('received_date', '<=', $value));

        $match = $filters['match_status'] ?? null;
        if (in_array($match, ['pending', 'unmatched', 'partial', 'matched'], true)) {
            $query->whereNull('red_invoice_of_id')->where('status', '!=', FinanceConstants::STATUS_RED);
            $allocated = '(select COALESCE(sum(allocated_amount), 0) from erp_finance_invoice_allocations where invoice_id = erp_finance_invoices.id and status = ?)';
            $active = [FinanceConstants::ALLOCATION_ACTIVE];
            // “待匹配”按剩余金额筛选。“未匹配”和“部分匹配”还要区分是否已有有效分摊。
            if ($match === 'pending') $query->where('status', '!=', FinanceConstants::STATUS_VOIDED);
            if ($match === 'unmatched') $query->whereRaw("$allocated <= 0", $active);
            if ($match === 'partial') $query->whereRaw("$allocated > 0", $active);
            $query->whereRaw("amount_incl_tax - $allocated ".($match === 'matched' ? '<= 0' : '> 0'), $active);
        }

        return $query;
    }

    private function summary(Builder $query): array
    {
        // 先对每张发票的有效匹配求和，再按币种分组，避免一票多行引起票面金额重复累计。
        $matches = FinanceInvoiceAllocation::query()->where('status', FinanceConstants::ALLOCATION_ACTIVE)
            ->selectRaw('invoice_id, SUM(allocated_amount) AS matched')->groupBy('invoice_id');
        return $query->leftJoinSub($matches, 'm', 'm.invoice_id', '=', 'erp_finance_invoices.id')
            ->select('currency')
            ->selectRaw("SUM(CASE WHEN status = 'draft' AND red_invoice_of_id IS NOT NULL THEN 0
                WHEN status = 'red' THEN -amount_incl_tax ELSE amount_incl_tax END) AS invoice_total_amount")
            ->selectRaw("SUM(CASE WHEN status = 'confirmed' THEN amount_incl_tax ELSE 0 END) AS confirmed_amount")
            ->selectRaw("SUM(CASE WHEN status NOT IN ('red', 'voided') AND red_invoice_of_id IS NULL
                THEN GREATEST(0, amount_incl_tax - COALESCE(m.matched, 0)) ELSE 0 END) AS unmatched_amount")
            ->selectRaw("SUM(CASE WHEN status = 'pending_red' OR (status = 'draft' AND red_invoice_of_id IS NOT NULL)
                THEN amount_incl_tax ELSE 0 END) AS pending_red_amount")
            ->groupBy('currency')->orderBy('currency')->get()->toArray();
    }

    private function payload(FinanceInvoice $invoice, string $matched): array
    {
        $amount = Money::normalize((string) $invoice->amount_incl_tax);
        $isRed = $invoice->status === FinanceConstants::STATUS_RED || $invoice->red_invoice_of_id !== null;
        $unmatched = $isRed ? '0.0000' : Money::maxZero(Money::sub($amount, $matched));
        return [
            ...$invoice->toArray(),
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'received_date' => $invoice->received_date?->toDateString(),
            'matched_amount' => $matched,
            'red_remaining_amount' => !$isRed && $invoice->status === FinanceConstants::STATUS_CONFIRMED
                ? Money::maxZero(Money::sub($amount, (string) ($invoice->red_used_amount ?? '0'))) : '0.0000',
            'unmatched_amount' => $unmatched,
            'match_status' => $isRed ? 'red' : (Money::compare($matched, '0') <= 0 ? 'unmatched' : (Money::compare($unmatched, '0') <= 0 ? 'matched' : 'partial')),
        ];
    }

    /** @return array<int, string> */
    private function matchedTotals(array $invoiceIds): array
    {
        if ($invoiceIds === []) return [];
        return FinanceInvoiceAllocation::query()->whereIn('invoice_id', $invoiceIds)
            ->where('status', FinanceConstants::ALLOCATION_ACTIVE)
            ->selectRaw('invoice_id, SUM(allocated_amount) as total')
            ->groupBy('invoice_id')->pluck('total', 'invoice_id')
            ->map(fn ($amount) => Money::normalize((string) $amount))->all();
    }
}
