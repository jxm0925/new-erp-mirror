<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class PaymentRequestQueryService
{
    private const INVOICE = "status IN ('paid','partial_refund') AND invoice_type <> '无需开票' AND invoice_status <> '已收票'";
    private const VIEWS = [
        'pending_approval' => "status = 'pending_approval'",
        'pending_pay' => "status = 'pending_pay'", 'need_fix' => "status = 'need_fix'",
        'dingtalk' => "source_type = 'dingtalk'", 'invoice' => self::INVOICE,
        'refund' => 'refunded_amount > 0', 'rejected' => "status = 'rejected'", 'withdrawn' => "status = 'withdrawn'",
    ];

    public function __construct(
        private readonly PaymentRequestAccess $access,
        private readonly PaymentRequestAttachmentService $files,
        private readonly PaymentPhoneBookService $phones,
        private readonly SystemSettingService $settings,
    ) {}

    public function meta(array $input, object $user, int $size): array
    {
        $params = Validator::make($input, [
            'supplier_keyword' => 'nullable|string|max:120', 'phone_keyword' => 'nullable|string|max:120',
            'supplier_page' => 'sometimes|integer|min:1', 'phone_page' => 'sometimes|integer|min:1',
            'account_page' => 'sometimes|integer|min:1', 'account_keyword' => 'nullable|string|max:120',
            'account_currency' => 'nullable|string|max:10',
        ])->validate();
        $permissions = $this->access->permissions($user);
        $currencies = DB::table('erp_finance_currencies')->where('status', 'enabled')->orderBy('sort')->orderBy('id')
            ->get(['currency_code', 'currency_name', 'symbol', 'is_base']);
        $base = $currencies->where('is_base', 1);
        abort_unless($base->count() === 1, 422, '系统必须且只能维护一个启用的本位币。');
        $result = [
            'currencies' => $currencies->all(), 'base_currency' => $base->first()->currency_code,
            'ledger_posting' => $permissions['view'] ? $this->settings->paymentRequestLedgerPosting() : null,
            'channels' => PaymentRequestForm::CHANNELS + ['dingtalk' => '钉钉报销'],
            'default_payment_entity' => $this->settings->defaultEntity(), 'payment_entities' => $this->settings->entityNames(),
            'expense_categories' => $this->settings->expenseCategories(),
            'default_expense_category' => $this->settings->expenseCategories()[0],
            'invoice_types' => PaymentRequestForm::INVOICE_TYPES, 'invoice_statuses' => PaymentRequestForm::INVOICE_STATES,
            'my_payee' => $permissions['create'] ? $this->files->myPayee((int) $user->legacy_id) : null,
            'permissions' => $permissions, 'attachment_limits' => PaymentRequestAttachmentService::LIMITS,
        ];
        if (!$permissions['view']) {
            // 审批只读入口只需列表筛选项，不向其提供全公司的付款账户、供应商资料或号码簿。
            foreach (['accounts', 'suppliers', 'phone_book'] as $key) {
                $result[$key] = [];
                $result['pagination'][$key] = ['page' => 1, 'per_page' => $size, 'total' => 0];
            }

            return $result;
        }

        $suppliers = DB::table('erp_suppliers')->where('status', 'enabled')->where('approval_status', 'approved');
        if (($key = $params['supplier_keyword'] ?? '') !== '') {
            $suppliers->where(fn (Builder $q) => $q->where('supplier_name', 'like', "%$key%")
                ->orWhere('supplier_code', 'like', "%$key%")->orWhere('short_name', 'like', "%$key%"));
        }
        $columns = ['id', 'supplier_code', 'supplier_name', 'short_name'];
        // 银行资料只在有供应商主档查看权限时带出，普通申请人只能搜索简要信息。
        $codes = app(AuthContextService::class)->permissionCodes($user);
        if (in_array('master.supplier.view', $codes, true)) {
            array_push($columns, 'bank_name', 'bank_account');
        }
        $accounts = DB::table('erp_finance_accounts')->where('status', 'enabled')->orderBy('sort')->orderBy('id');
        if (isset($params['account_currency'])) {
            $accounts->where('currency', $params['account_currency']);
        }
        if (($key = $params['account_keyword'] ?? '') !== '') {
            $accounts->where(fn (Builder $q) => $q->where('account_no', 'like', "%$key%")->orWhere('account_name', 'like', "%$key%"));
        }
        $pages = [
            'accounts' => $accounts->paginate($size, ['id', 'account_no', 'account_name', 'account_type', 'bank_name', 'currency'], 'account_page'),
            'suppliers' => $suppliers->orderBy('id')->paginate($size, $columns, 'supplier_page'),
            'phone_book' => $this->phones->query($params['phone_keyword'] ?? null, 'enabled')
                ->paginate($size, ['id', 'phone_number', 'owner_name', 'usage_label', 'carrier', 'default_amount'], 'phone_page'),
        ];
        foreach ($pages as $key => $page) {
            $result[$key] = $page->items();
            $result['pagination'][$key] = ['page' => $page->currentPage(), 'per_page' => $size, 'total' => $page->total()];
        }

        return $result;
    }

    public function listing(array $input, object $user, int $size): array
    {
        $params = Validator::make($input, [
            'view' => ['nullable', Rule::in(['all', ...array_keys(self::VIEWS)])],
            'channel' => ['nullable', Rule::in([...array_keys(PaymentRequestForm::CHANNELS), 'dingtalk'])],
            'payment_entity' => 'nullable|string|max:160', 'expense_category' => 'nullable|string|max:80',
            'keyword' => 'nullable|string|max:120', 'mine_only' => 'sometimes|boolean', 'page' => 'sometimes|integer|min:1',
        ])->validate();
        $visible = $this->access->visible($user, true);
        $hasFinanceView = $this->access->permissions($user)['view'];
        $query = clone $visible;
        if (!empty($params['mine_only'])) {
            $query->where('applicant_id', $user->legacy_id);
        }
        foreach (['channel', 'payment_entity', 'expense_category'] as $key) {
            if (isset($params[$key])) {
                $query->where($key, $params[$key]);
            }
        }
        if (($keyword = $params['keyword'] ?? '') !== '') {
            $query->where(function (Builder $q) use ($keyword, $hasFinanceView) {
                foreach (['request_no', 'title', 'applicant_name', 'department_name', 'related_label', 'platform_name',
                    'payment_entity', 'invoice_entity', 'invoice_no', 'dingtalk_business_id'] as $column) {
                    $q->orWhere($column, 'like', "%$keyword%");
                }
                // 即使不返回渠道原文，命中条数和汇总金额也能反推出卡号、口令等信息。
                if ($hasFinanceView) {
                    $q->orWhere('payload_json', 'like', "%$keyword%");
                }
            });
        }
        [$summary, $byCurrency] = $this->summary(clone $query);
        $view = $params['view'] ?? 'all';
        if ($view !== 'all') {
            $query->whereRaw(self::VIEWS[$view]);
        }
        if ($view === 'pending_pay') {
            $query->orderByDesc('is_urgent');
        } elseif ($view === 'all') {
            $query->orderByRaw("(status = 'pending_pay' AND is_urgent = 1) DESC");
        }
        $page = $query->orderByDesc('id')->paginate($size);
        $this->prepareRows($page->items(), $visible, $hasFinanceView);
        foreach ($page->items() as $row) {
            // 渠道口令和银行卡只在详情/工作台返回。
            unset($row->payload_json);
        }

        return $page->toArray() + ['summary' => $summary, 'summary_by_currency' => $byCurrency];
    }

    private function summary(Builder $query): array
    {
        // KPI 不受当前页和所选标签影响。实付可能小于申请额，净额按实付扣实际退款。
        $columns = ['COUNT(*) AS total'];
        $summary = ['total' => 0];
        foreach (self::VIEWS + ['paid' => "status IN ('paid','partial_refund')", 'urgent' => "status = 'pending_pay' AND is_urgent = 1"] as $key => $where) {
            $summary[$key.'_count'] = 0;
            $summary[$key.'_amount'] = '0.00';
            $amount = $key === 'refund' ? 'refunded_amount' : 'COALESCE(paid_amount, amount) - refunded_amount';
            $columns[] = "COUNT(CASE WHEN $where THEN 1 END) AS {$key}_count";
            // 钉钉页签计数包含审批中、驳回和撤回，净支出只认实际付款，不能回退到未付的申请金额。
            if ($key === 'dingtalk') {
                $where .= " AND status IN ('paid','partial_refund')";
                $amount = 'paid_amount - refunded_amount';
            }
            $columns[] = "COALESCE(SUM(CASE WHEN $where THEN $amount ELSE 0 END), 0) AS {$key}_amount";
        }

        $groups = $query->select('currency')->selectRaw(implode(', ', $columns))->groupBy('currency')->orderBy('currency')->get();
        // 跨币种只合计笔数。保留单币种时的旧接口金额，多币种由客户端逐组展示。
        if ($groups->isNotEmpty()) {
            foreach (array_keys($summary) as $key) {
                $summary[$key] = str_ends_with($key, '_amount')
                    ? ($groups->count() === 1 ? $groups->first()->$key : null)
                    : $groups->sum($key);
            }
        }

        return [(object) $summary, $groups->all()];
    }

    public function detail(int $id, object $user): object
    {
        return DB::transaction(function () use ($id, $user) {
            $visible = $this->access->visible($user, true);
            $hasFinanceView = $this->access->permissions($user)['view'];
            $row = (clone $visible)->find($id);
            abort_unless($row, 403, '申请不存在或无权查看。');
            $this->prepareRows([$row], $visible, $hasFinanceView);
            $row->attachments = $this->files->grouped($id);
            $row->logs = DB::table('erp_payment_request_logs')->where('payment_request_id', $id)->orderBy('id')->get();
            $refunds = DB::table('erp_payment_request_refunds')->where('payment_request_id', $id)->orderBy('id');
            $proof = [];
            foreach ($row->logs as $log) {
                $log->meta_json = json_decode($log->meta_json ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                if (!$hasFinanceView) {
                    $this->redactApprovalLog($log);
                } elseif (isset($log->meta_json['refund_id'])) {
                    $proof[$log->meta_json['refund_id']] = $log->meta_json['refund_proof_ids'];
                }
            }
            if (!$hasFinanceView) {
                $row->payload_json = [];
                $row->previous_pending_id = null;
                $row->next_pending_id = null;
                foreach ($row->attachments as $type => $files) {
                    $row->attachments[$type] = array_map(fn ($file) => Arr::only($file, ['id', 'original_name', 'attachment_type']), $files);
                }
                $row->refunds = $refunds->get(['id', 'refund_amount', 'refund_reason', 'refunded_at', 'operator_name']);
                foreach ($row->refunds as $refund) {
                    $refund->refund_account_id = null;
                    $refund->refund_account_name = null;
                    $refund->ledger_movement_id = null;
                    $refund->post_to_ledger = false;
                    $refund->refund_proof_ids = [];
                }

                return $row;
            }

            $row->payload_json = json_decode($row->payload_json ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            $row->refunds = $refunds->get();
            foreach ($row->refunds as $refund) {
                $refund->refund_proof_ids = $proof[$refund->id] ?? [];
            }
            $queue = (clone $visible)->where('status', 'pending_pay');
            // 与列表采用相同的加急优先、同级倒序，跨页定位不受页长影响。
            $row->previous_pending_id = (clone $queue)->whereRaw('(is_urgent, id) > (?, ?)', [$row->is_urgent, $id])
                ->orderBy('is_urgent')->orderBy('id')->value('id');
            $row->next_pending_id = (clone $queue)->whereRaw('(is_urgent, id) < (?, ?)', [$row->is_urgent, $id])
                ->orderByDesc('is_urgent')->orderByDesc('id')->value('id');

            return $row;
        });
    }

    private function prepareRows(array $rows, Builder $visible, bool $hasFinanceView): void
    {
        if ($hasFinanceView) {
            $this->warnings($rows, $visible);
        }
        $tasks = ApprovalTaskSummary::forBusinessIds('PAYMENT_REQUEST', array_column($rows, 'id'));
        foreach ($rows as $row) {
            unset($row->duplicate_fingerprint);
            if (!$hasFinanceView) {
                $row->pay_account_id = null;
                $row->pay_account_name = null;
                $row->base_paid_amount = null;
                $row->exchange_rate_id = null;
                $row->business_exchange_rate = null;
                $row->exchange_rate_date = null;
                $row->ledger_movement_id = null;
                $row->post_to_ledger = false;
                $row->paid_by = null;
                $row->paid_by_name = null;
                $row->pay_remark = null;
                $row->duplicate_warnings = [];
            }
            foreach ($tasks[$row->id] as $key => $value) {
                $row->$key = $value;
            }
        }
    }

    private function redactApprovalLog(object $log): void
    {
        // 付款日志保存了完整变更快照，不能把将来新增的渠道字段或凭证引用默认开放给审批人。
        $meta = (array) $log->meta_json;
        $log->meta_json = array_filter(Arr::only($meta, ['approval_task_id', 'task_no', 'lock_version', 'auto_completed']), 'is_scalar');
        foreach (['before', 'after'] as $key) {
            if (is_array($meta[$key] ?? null)) {
                $log->meta_json[$key] = array_filter(Arr::only($meta[$key], [
                    'invoice_entity', 'invoice_type', 'invoice_status', 'invoice_no', 'invoice_remark',
                ]), fn ($value) => $value === null || is_string($value));
            }
        }
        if ($log->action === 'pay') {
            $log->operator_id = null;
            $log->operator_name = null;
        }
        if (in_array($log->action, ['pay', 'refund'], true)) {
            // 日志正文可能含任意账户信息和流水号，审批视角只返回动作本身。
            $log->content = $log->action === 'pay' ? '确认付款' : '登记退款';
        }
    }

    private function warnings(array $rows, Builder $visible): void
    {
        // 每笔仅取最近 10 条摘要；合并成一次查询，避免加载全公司近七日的付款信息。
        $base = (clone $visible)->whereNotIn('status', ['withdrawn', 'rejected'])->where('created_at', '>=', now()->subDays(7));
        $union = null;
        foreach ($rows as $row) {
            $row->duplicate_warnings = [];
            if (in_array($row->status, ['withdrawn', 'rejected'], true)) {
                continue;
            }
            $part = (clone $base)->where('id', '<>', $row->id)->where('channel', $row->channel)
                ->where('currency', $row->currency)
                ->where(function (Builder $match) use ($row) {
                    $match->where('amount', $row->amount);
                    if ($row->duplicate_fingerprint) {
                        $match->orWhere('duplicate_fingerprint', $row->duplicate_fingerprint);
                    }
                    if ($row->channel === 'phone') {
                        // 两批号码只有部分重合也要提醒，不依赖 MySQL 8.0.17 才有的 JSON_OVERLAPS。
                        $phones = json_decode($row->payload_json, true, 512, JSON_THROW_ON_ERROR)['phones'];
                        foreach ($phones as $phone) {
                            $match->orWhereJsonContains('payload_json->phones', ['phone_number' => $phone['phone_number']]);
                        }
                    }
                })->select(['id', 'request_no', 'channel', 'platform_name', 'currency', 'amount', 'paid_amount', 'status', 'applicant_name', 'created_at'])
                ->selectRaw('? AS target_id', [$row->id])->orderByDesc('id')->limit(10);
            $union = $union ? $union->unionAll($part) : $part;
        }
        if (!$union) return;
        $warnings = $union->get()->groupBy('target_id');
        foreach ($rows as $row) {
            $row->duplicate_warnings = $warnings->get($row->id, collect())->map(function ($item) {
                unset($item->target_id);
                return $item;
            })->values()->all();
        }
    }
}
