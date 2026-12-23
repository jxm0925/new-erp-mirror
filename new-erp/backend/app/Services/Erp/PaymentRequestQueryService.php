<?php

declare(strict_types=1);

namespace App\Services\Erp;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class PaymentRequestQueryService
{
    private const INVOICE = "status IN ('paid','partial_refund') AND invoice_type <> '无需开票' AND invoice_status <> '已收票'";
    private const VIEWS = [
        'pending_pay' => "status = 'pending_pay'", 'need_fix' => "status = 'need_fix'",
        'dingtalk' => "source_type = 'dingtalk'", 'invoice' => self::INVOICE,
        'refund' => 'refunded_amount > 0', 'rejected' => "status = 'rejected'", 'withdrawn' => "status = 'withdrawn'",
    ];

    public function __construct(
        private readonly PaymentRequestAccess $access,
        private readonly PaymentRequestAttachmentService $files,
        private readonly PaymentPhoneBookService $phones,
    ) {}

    public function meta(array $input, object $user, int $size): array
    {
        $params = Validator::make($input, [
            'supplier_keyword' => 'nullable|string|max:120', 'phone_keyword' => 'nullable|string|max:120',
            'supplier_page' => 'sometimes|integer|min:1', 'phone_page' => 'sometimes|integer|min:1',
            'account_page' => 'sometimes|integer|min:1', 'account_keyword' => 'nullable|string|max:120',
        ])->validate();
        $suppliers = DB::table('erp_suppliers')->where('status', 'enabled')->where('approval_status', 'approved');
        if (($key = $params['supplier_keyword'] ?? '') !== '') {
            $suppliers->where(fn (Builder $q) => $q->where('supplier_name', 'like', "%$key%")
                ->orWhere('supplier_code', 'like', "%$key%")->orWhere('short_name', 'like', "%$key%"));
        }
        $permissions = $this->access->permissions($user);
        $columns = ['id', 'supplier_code', 'supplier_name', 'short_name'];
        // 银行资料只在有供应商主档查看权限时带出，普通申请人只能搜索简要信息。
        $codes = app(AuthContextService::class)->permissionCodes($user);
        if (in_array('master.supplier.view', $codes, true)) {
            array_push($columns, 'bank_name', 'bank_account');
        }
        $accounts = DB::table('erp_finance_accounts')->where('status', 'enabled')->orderBy('sort')->orderBy('id');
        if (($key = $params['account_keyword'] ?? '') !== '') {
            $accounts->where(fn (Builder $q) => $q->where('account_no', 'like', "%$key%")->orWhere('account_name', 'like', "%$key%"));
        }
        $pages = [
            'accounts' => $accounts->paginate($size, ['id', 'account_no', 'account_name', 'account_type', 'bank_name', 'currency'], 'account_page'),
            'suppliers' => $suppliers->orderBy('id')->paginate($size, $columns, 'supplier_page'),
            'phone_book' => $this->phones->query($params['phone_keyword'] ?? null, 'enabled')
                ->paginate($size, ['id', 'phone_number', 'owner_name', 'usage_label', 'carrier', 'default_amount'], 'phone_page'),
        ];
        $result = [
            'channels' => PaymentRequestForm::CHANNELS + ['dingtalk' => '钉钉报销'],
            'default_payment_entity' => PaymentRequestForm::ENTITIES[0], 'payment_entities' => PaymentRequestForm::ENTITIES,
            'expense_categories' => PaymentRequestForm::CATEGORIES,
            'invoice_types' => PaymentRequestForm::INVOICE_TYPES, 'invoice_statuses' => PaymentRequestForm::INVOICE_STATES,
            'my_payee' => $permissions['create'] ? $this->files->myPayee((int) $user->legacy_id) : null,
            'permissions' => $permissions, 'attachment_limits' => PaymentRequestAttachmentService::LIMITS,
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
        $visible = $this->access->visible($user);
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
            $query->where(function (Builder $q) use ($keyword) {
                foreach (['request_no', 'title', 'applicant_name', 'department_name', 'related_label', 'platform_name',
                    'payment_entity', 'invoice_entity', 'invoice_no', 'dingtalk_business_id', 'payload_json'] as $column) {
                    $q->orWhere($column, 'like', "%$keyword%");
                }
            });
        }
        $summary = $this->summary(clone $query);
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
        $this->warnings($page->items(), $visible);
        foreach ($page->items() as $row) {
            // 渠道口令和银行卡只在详情/工作台返回。
            unset($row->payload_json, $row->duplicate_fingerprint);
        }

        return $page->toArray() + ['summary' => $summary];
    }

    private function summary(Builder $query): object
    {
        // KPI 不受当前页和所选标签影响。实付可能小于申请额，净额按实付扣实际退款。
        $columns = ['COUNT(*) AS total'];
        foreach (self::VIEWS + ['paid' => "status IN ('paid','partial_refund')", 'urgent' => "status = 'pending_pay' AND is_urgent = 1"] as $key => $where) {
            $amount = $key === 'refund' ? 'refunded_amount' : 'COALESCE(paid_amount, amount) - refunded_amount';
            $columns[] = "COUNT(CASE WHEN $where THEN 1 END) AS {$key}_count";
            $columns[] = "COALESCE(SUM(CASE WHEN $where THEN $amount ELSE 0 END), 0) AS {$key}_amount";
        }

        return $query->selectRaw(implode(', ', $columns))->first();
    }

    public function detail(int $id, object $user): object
    {
        return DB::transaction(function () use ($id, $user) {
            $visible = $this->access->visible($user);
            $row = (clone $visible)->find($id);
            abort_unless($row, 403, '申请不存在或无权查看。');
            $this->warnings([$row], $visible);
            $row->payload_json = json_decode($row->payload_json ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            unset($row->duplicate_fingerprint);
            $row->attachments = $this->files->grouped($id);
            $row->logs = DB::table('erp_payment_request_logs')->where('payment_request_id', $id)->orderBy('id')->get();
            $proof = [];
            foreach ($row->logs as $log) {
                $log->meta_json = json_decode($log->meta_json ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                if (isset($log->meta_json['refund_id'])) {
                    $proof[$log->meta_json['refund_id']] = $log->meta_json['refund_proof_ids'];
                }
            }
            $row->refunds = DB::table('erp_payment_request_refunds')->where('payment_request_id', $id)->orderBy('id')->get();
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
                })->select(['id', 'request_no', 'channel', 'platform_name', 'amount', 'paid_amount', 'status', 'applicant_name', 'created_at'])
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
