<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{CrmDailyReport, MfgLaborSession, MfgWorkOrder, MfgWorkOrderOperation, SalesOrder, Sku};
use App\Services\Erp\{AuthContextService, BomExplosionEngine, SalesOrderVisibilityService};
use App\Services\Erp\Attendance\{AttendanceAccessService, AttendanceAiQueryTools, AttendanceAiWorkbenchService, AttendanceRuleService, AttendanceScheduleAndLedgerService};
use App\Services\Erp\Crm\{CrmAssignmentAccessService, CrmDailyFacts, CrmDailyReportService, CrmDashboardScopeService};
use App\Services\Erp\DingTalk\DingTalkAttendanceService;
use App\Services\Erp\Manufacturing\{OrderProgressQueryService, TaskService};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** 业务读取均显式投影字段；禁止调用会刷新状态、补档案或回写快照的列表服务。 */
final class AiErpReadTools
{
    public const CRM_ENTITIES = ['customer', 'opportunity', 'followup'];
    public const MFG_ENTITIES = ['rework', 'labor'];
    private const BOM_PREVIEW_LIMIT = 200;

    public function __construct(private readonly AuthContextService $auth, private readonly CrmDashboardScopeService $scope) {}

    private function can(object $actor, array $codes): bool
    {
        return $this->auth->isSuperAdmin($actor) || (bool) array_intersect($codes, $this->auth->permissionCodes($actor));
    }

    private function keyword($query, array $fields, string $keyword): void
    {
        if ($keyword === '') return;
        $like = '%'.addcslashes($keyword, '\\%_').'%';
        $query->where(function ($q) use ($fields, $like): void {
            foreach ($fields as $field) $q->orWhere($field, 'like', $like);
        });
    }

    private function pagination(array $args): array
    {
        return [
            max(1, min(1000, (int) ($args['page'] ?? 1))),
            max(1, min(AiToolRegistry::ERP_MAX_LIMIT, (int) ($args['limit'] ?? AiToolRegistry::ERP_DEFAULT_LIMIT))),
        ];
    }

    private function pageInfo(int $page, int $limit, int|array $total): array
    {
        // 多类交错的工具按类独立翻页，最后一类读完才结束，不能用总和判断下一页。
        $hasMore = (is_array($total) ? max($total) : $total) > $page * $limit;
        $counts = is_array($total) ? ['total' => array_sum($total), 'totals' => $total] : ['total' => $total];
        return $counts + ['page' => $page, 'limit' => $limit, 'has_more' => $hasMore, 'truncated' => $hasMore];
    }

    public function dingtalkAttendance(array $args, object $actor): array
    {
        return app(DingTalkAttendanceService::class)->queryForActor($args, $actor);
    }

    public function attendanceWorkbench(string $code, array $args, object $actor, array $attendanceContext = []): array
    {
        // 上下文取自工作台已鉴权的消息，不能与模型传来的参数合并。
        return app(AttendanceAiWorkbenchService::class)->execute($code, $args, $actor, $attendanceContext);
    }

    public function attendanceRules(array $args, object $actor): array
    {
        $access = app(AttendanceAccessService::class);
        $access->authorize($actor, 'attendance.view');
        $departments = collect($access->visibleDepartments($actor));
        $dept = app(AttendanceAiQueryTools::class)->resolveVisibleDepartment($actor, $args);
        if ($dept !== null) $departments = $departments->where('legacy_id', $dept);
        $result = app(AttendanceScheduleAndLedgerService::class)->listCompLeaveLedger([
            'department_legacy_id' => $dept, 'page' => $args['page'] ?? 1, 'per_page' => $args['limit'] ?? 10,
            'keyword' => $args['keyword'] ?? '',
        ], $actor, true);
        $rules = app(AttendanceRuleService::class);
        $today = now('Asia/Shanghai')->toDateString();
        $records = [];
        foreach ($departments as $department) {
            $rule = $rules->getEffectiveRule((int) $department->legacy_id, $today);
            $records[] = ['department_name' => $department->name] + array_intersect_key($rule,
                array_flip(['version_no', 'effective_from', 'rule_json', 'is_default_standard']));
        }
        // 不向工作台传递员工编号、手机号、审批原文、调整事由或变更人信息。
        $items = [];
        foreach ($result['items'] as $row) {
            $row = (array) $row;
            $items[] = ['name' => mb_substr($row['user_name'], 0, 1).'**', 'department_name' => $row['department_name'],
                'balance_days' => $row['balance'], 'expiring_in_15_days' => $row['expiring_days']];
        }

        return $this->pageInfo($result['page'], $result['per_page'], $result['total']) + [
            'as_of' => $today, 'rules' => $records, 'items' => $items,
            'guidance' => '这里展示生效规则。调整时请按权限生成规则草案，用户审核并确认保存后才会生效。',
            'path' => '/hr/attendance',
        ];
    }

    public function personalKnowledge(array $args, object $actor): array
    {
        // 个人库需通过 AiAgentService 复核工作台权限，延迟解析以免形成 Registry 构造依赖环。
        return app(AiPersonalKnowledgeService::class)->searchForActor($args, $actor);
    }

    public function personalMemory(object $actor): array
    {
        // 身份只能来自工作台登录人或鉴权后的令牌绑定人，工具不接受查询他人的参数。
        return app(AiPersonalMemoryService::class)->enabledProfile($actor);
    }

    // 采购备注可能手填报价。检索与展示共用这一层过滤，避免通过关键词命中数反推已隐藏的备注。
    private const PURCHASE_MONEY_TEXT = '单价|总价|报价|采购价|进价|价格|含税|未税|税额|税率|税费|运费|折扣|折让|金额|货款|费用|成本|利润|毛利'
        .'|price|amount|freight|discount|tax|cost|profit|margin|[¥￥$€£]|[0-9０-９]\s*(万?元|块钱|人民币|美元|欧元|美金|RMB|CNY|USD|EUR)|(RMB|CNY|USD|EUR)\s*[0-9０-９]';

    private function purchaseRow(object $row): array
    {
        return array_map(static fn ($value) => is_string($value) && preg_match('/'.self::PURCHASE_MONEY_TEXT.'/iu', $value) !== 0
            ? '[已隐藏]' : $value, (array) $row);
    }

    /** 只列出非金额履约字段，不能加载带有报价的模型或转换快照。表名和列名均从固定映射派生。 */
    private function purchaseProjection(string $type): array
    {
        return match ($type) {
            'orders' => ['order', 'd.purchase_order_no', 'd.purchase_status',
                ['d.source_no', 's.supplier_name', 'd.expected_arrival_date', 'd.audit_status', 'd.receipt_status', 'd.total_qty'],
                ['l.spec_model', 'l.purchase_unit_name_snapshot', 'l.purchase_qty', 'l.received_qty', 'l.remaining_qty', 'l.expected_arrival_date', 'l.line_status']],
            'requests' => ['request', 'd.request_no', 'd.request_status',
                ['d.source_type', 'd.source_no', 'd.required_date', 'd.priority', 'd.requester'],
                ['l.spec_model', 'l.request_qty', 'l.converted_qty', 'l.remaining_qty', 'l.expected_date', 'l.priority', 'l.line_status']],
            'plans' => ['plan', 'd.plan_no', 'd.plan_status',
                ['d.audit_status', 'd.order_status', 'd.total_qty'],
                ['l.spec_model', 'l.plan_qty', 'l.allocated_qty', 'l.remaining_qty', 'l.ordered_qty', 'l.expected_arrival_date', 'l.status', 'l.line_status']],
            'receipts' => ['receipt', 'd.receipt_no', 'd.receipt_status',
                ['o.purchase_order_no', 's.supplier_name', 'd.confirm_status', 'd.stock_post_status', 'd.fulfillment_status',
                    'd.total_receipt_qty', 'd.total_qualified_qty', 'd.total_unqualified_qty'],
                [DB::raw("COALESCE(NULLIF(i.spec, ''), i.model) as spec_model"), 'l.purchase_unit_name_snapshot', 'l.receipt_qty',
                    'l.qualified_qty', 'l.unqualified_qty', 'l.expected_arrival_date', 'l.inventory_posting_status']],
            default => abort(422, '采购单据类型无效。'),
        };
    }

    public function purchaseDocuments(array $args, object $actor): array
    {
        // 采购按 Registry 实时授权，不额外限定员工所属部门。管理类型只用于筛选单据。
        [$page, $limit] = $this->pagination($args);
        $type = $args['doc_type'] ?? 'orders';
        [$kind, $number, $status, $fields, $lineFields] = $this->purchaseProjection($type);
        $date = "d.{$kind}_date";
        $foreign = "l.{$kind}_id";
        $query = DB::table("erp_purchase_{$kind}s as d");
        $lines = DB::table("erp_purchase_{$kind}_items as l");
        $item = $type === 'requests' ? 'l' : 'i';
        if ($type === 'requests') $query->whereNull('d.deleted_at');
        else $lines->leftJoin('erp_items as i', 'i.id', '=', 'l.item_id');
        if (in_array($type, ['orders', 'receipts'], true)) $query->leftJoin('erp_suppliers as s', 's.id', '=', 'd.supplier_id');
        if ($type === 'receipts') $query->leftJoin('erp_purchase_orders as o', 'o.id', '=', 'd.order_id');

        if (isset($args['management_scope'])) $query->where('d.management_scope', $args['management_scope']);
        if (filled($args['status'] ?? null)) {
            $query->where(function ($q) use ($type, $status, $args): void {
                $q->where($status, $args['status']);
                if ($type === 'orders') $q->orWhere('d.receipt_status', $args['status']);
            });
        }
        $note = '每单至多展示 100 行物料明细，不同单位不合计数量。';
        if (isset($args['date_from']) || isset($args['date_to'])) {
            $from = isset($args['date_from']) ? Carbon::parse($args['date_from']) : Carbon::parse($args['date_to'])->subDays(365);
            $to = isset($args['date_to']) ? Carbon::parse($args['date_to']) : $from->copy()->addDays(365);
            abort_if($from->gt($to) || $from->diffInDays($to) > 365, 422, '采购查询起止日期须顺序正确，跨度最多 365 天。');
            $query->whereBetween($date, [$from->toDateString(), $to->toDateString()]);
            $note .= '查询日期为 '.$from->toDateString().' 至 '.$to->toDateString().'。';
        }
        $keyword = trim($args['keyword'] ?? '');
        if ($keyword !== '') {
            // 用 EXISTS 匹配明细，避免一单多物料或多供应商导致单据重复、总数错误或只显示命中的一行。
            $like = '%'.addcslashes($keyword, '\\%_').'%';
            $matches = (clone $lines)->selectRaw('1')->whereColumn($foreign, 'd.id');
            $lineSearch = ["$item.item_name", "$item.item_code"];
            if ($type === 'plans') {
                $matches->leftJoin('erp_purchase_requests as r', fn ($join) => $join->on('r.id', '=', 'l.request_id')->whereNull('r.deleted_at'))
                    ->leftJoin('erp_purchase_plan_supplier_splits as split', 'split.plan_item_id', '=', 'l.id')
                    ->leftJoin('erp_suppliers as supplier', 'supplier.id', '=', DB::raw('COALESCE(split.supplier_id, l.supplier_id)'));
                array_push($lineSearch, 'r.request_no', 'r.source_no', 'supplier.supplier_name');
            }
            $this->keyword($matches, $lineSearch, $keyword);
            $query->where(function ($q) use ($number, $fields, $like, $matches): void {
                $q->where($number, 'like', $like);
                foreach (array_intersect($fields, ['d.source_no', 's.supplier_name', 'o.purchase_order_no']) as $field) {
                    $q->orWhere($field, 'like', $like);
                }
                $q->orWhere(fn ($r) => $r->where('d.remark', 'like', $like)->whereRaw('d.remark NOT REGEXP ?', [self::PURCHASE_MONEY_TEXT]))
                    ->orWhereExists($matches);
            });
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc($date)->orderByDesc('d.id')->forPage($page, $limit)
            ->get(['d.id', $number, 'd.management_scope', $date, $status, ...$fields, 'd.remark']);
        $items = [];
        // 分批按单据分区取前 100 行，既不能按整页共用上限，也不逐单访问数据库。
        foreach ($rows->chunk(50) as $batch) {
            $details = (clone $lines)->whereIn($foreign, $batch->pluck('id'))->orderBy('l.id')->groupLimit(100, $foreign)
                ->get(["$foreign as document_id", "$item.item_code", "$item.item_name", ...$lineFields]);
            $byDocument = [];
            foreach ($details as $detail) {
                $id = $detail->document_id;
                unset($detail->document_id);
                $byDocument[$id][] = $this->purchaseRow($detail);
            }
            foreach ($batch as $row) $items[] = $this->purchaseRow($row) + ['lines' => $byDocument[$row->id] ?? []];
        }
        return $this->pageInfo($page, $limit, $total) + ['doc_type' => $type, 'items' => $items, 'note' => $note];
    }

    public function canReadAmounts(object $actor, ?array $permCodes): bool
    {
        // 本次调用的授权上限与实时账号权限取交集，工具自定义开放或超管身份都不能代替金额权限。
        $permission = 'sales_order.amount.view';
        return ($permCodes === null || in_array($permission, $permCodes, true))
            && in_array($permission, $this->auth->permissionCodes($actor), true);
    }

    private function visibleSalesOrders(object $actor): Builder
    {
        $query = SalesOrder::query();
        // AI 的本人范围不扩展到代建、共享或代班订单，销售订单与生产进度共用这一约束。
        if ($this->auth->dataScope($actor) === 'self') return $query->where('sales_user_legacy_id', $actor->legacy_id);
        app(SalesOrderVisibilityService::class)->apply($query, $actor, true);
        return $query;
    }

    public function salesOrders(array $args, object $actor, ?array $permCodes = null): array
    {
        [$page, $limit] = $this->pagination($args);
        $query = $this->visibleSalesOrders($actor);
        $this->keyword($query, ['sales_order_no', 'customer_name'], trim($args['keyword'] ?? ''));
        $fields = ['id', 'sales_order_no', 'customer_name', 'order_date', 'required_delivery_date', 'order_status', 'shipment_status', 'fulfillment_status'];
        if ($this->canReadAmounts($actor, $permCodes)) $fields = array_merge($fields, ['total_amount', 'final_receivable_amount', 'currency']);
        $total = (clone $query)->count();
        $rows = $query->select($fields)->withCount(['lines as line_count'])->orderByDesc('id')->forPage($page, $limit)->get();
        $items = [];
        // 外层最多 500 单，分批预加载避免逐单查询或同时驻留五万行模型。关联本身已排除移除行。
        foreach ($rows->chunk(50) as $batch) {
            $batch->load(['lines' => fn ($lines) => $lines->orderBy('sort_order')->orderBy('id')->limit(100)->select([
                'sales_order_id', 'product_name', 'sku_name', 'item_name', 'order_qty', 'shipped_qty', 'cancelled_qty', 'unit_name_snapshot', 'line_status',
            ])]);
            foreach ($batch as $order) {
                $items[] = $order->attributesToArray() + ['lines' => $order->lines->makeHidden('sales_order_id')->toArray()];
                $order->unsetRelation('lines');
            }
        }
        return $this->pageInfo($page, $limit, $total) + ['items' => $items, 'note' => '每单至多展示 100 行；不同单位不合计数量。'];
    }

    /** 模型按每类取一页，卡片按交错后的总行数翻页。整轮跳过，余下不足一轮的行在合并后跳过。 */
    private function categoryOffset(array $totals, int $page, int $limit, bool $tablePage): array
    {
        $skip = ($page - 1) * $limit;
        if (!$tablePage) return [$skip, 0];
        sort($totals);
        $offset = 0;
        $active = count($totals);
        foreach ($totals as $count) {
            $block = ($count - $offset) * $active;
            if ($skip < $block) return [$offset + intdiv($skip, $active), $skip % $active];
            $skip -= $block;
            $offset = $count;
            $active--;
        }
        return [$offset, 0];
    }

    private function categoryPage(array $items, array $totals, int $page, int $limit, bool $tablePage, int $skip, ?string $entity): array
    {
        if ($entity !== null) return $this->pageInfo($page, $limit, array_sum($totals)) + ['items' => $items];
        if (!$tablePage) return $this->pageInfo($page, $limit, $totals) + ['items' => $items];
        return $this->pageInfo($page, $limit, array_sum($totals))
            + ['totals' => $totals, 'items' => array_slice($items, $skip, $limit)];
    }

    public function customersAndFollowups(array $args, object $actor, bool $tablePage = false, ?array $permCodes = null): array
    {
        $entity = $args['entity'] ?? null;
        abort_if($entity !== null && !in_array($entity, self::CRM_ENTITIES, true), 422, '客户、商机或跟进类别无效。');
        $keyword = trim($args['keyword'] ?? '');
        [$page, $limit] = $this->pagination($args);
        // 先按归属收窄看板范围，再搜索、计数和翻页。本人名下的客户也可能有其他员工的跟进。
        $filters = $this->auth->dataScope($actor) === 'self' ? ['sales_user_legacy_id' => (int) $actor->legacy_id] : [];
        $customers = $entity === 'opportunity' ? null : $this->scope->customers($actor, $filters);
        $opportunities = $entity === 'customer' ? null : $this->scope->opportunities($actor, $filters);
        $followups = $entity === null || $entity === 'followup' ? $this->scope->followups($actor, $filters) : null;
        if ($followups) {
            if ($filters) $followups->where('operator_legacy_id', $actor->legacy_id);
            // 跟进可见不代表关联客户可见。复制各自未加关键词的可见范围，只读该条跟进关联的名称，
            // 避免内容命中但名称被关键词过滤，也不能用历史快照绕过当前数据范围。
            $followups->select(['id', 'subject_type', 'subject_id', 'customer_id', 'contacted_at', 'content', 'result', 'next_plan', 'operator_name']);
            if ($customers) $followups->selectSub((clone $customers)->select('customer_name')
                ->whereColumn('erp_sales_customers.id', 'erp_crm_followups.customer_id'), 'customer_name');
            if ($opportunities) $followups->selectSub((clone $opportunities)->select('name')
                ->where('erp_crm_followups.subject_type', 'opportunity')
                ->whereColumn('erp_crm_opportunities.id', 'erp_crm_followups.subject_id'), 'opportunity_name');
        }
        if ($customers) $this->keyword($customers, ['customer_name', 'customer_code'], $keyword);
        if ($opportunities) $this->keyword($opportunities, ['name', 'opportunity_no', 'customer_name'], $keyword);
        if ($followups && $keyword !== '') {
            $followups->where(function ($q) use ($customers, $opportunities, $keyword): void {
                $q->where('content', 'like', '%'.addcslashes($keyword, '\\%_').'%');
                if ($customers) $q->orWhereIn('customer_id', (clone $customers)->select('id'));
                if ($opportunities) $q->orWhere(fn ($p) => $p->where('subject_type', 'opportunity')->whereIn('subject_id', (clone $opportunities)->select('id')));
            });
        }
        // 跟进页仅保留上面的关联子查询，不执行其他两类的计数和列表查询。
        if ($entity === 'followup') $customers = $opportunities = null;
        $fields = ['id', 'opportunity_no', 'customer_id', 'customer_name', 'name', 'stage', 'stage_entered_at', 'status', 'owner_name', 'current_blocker', 'last_contact_at', 'next_contact_at'];
        if ($opportunities && $this->canReadAmounts($actor, $permCodes)) $fields = array_merge($fields, ['expected_amount', 'currency']);
        $totals = [
            'customers' => $customers ? (clone $customers)->count() : 0,
            'opportunities' => $opportunities ? (clone $opportunities)->count() : 0,
            'followups' => $followups ? (clone $followups)->count() : 0,
        ];
        [$offset, $skip] = $this->categoryOffset($totals, $page, $limit, $tablePage);
        $customerRows = $customers ? $customers->orderByDesc('id')->offset($offset)->limit($limit)->get(['id', 'customer_name', 'customer_code', 'owner_name', 'status']) : collect();
        $opportunityRows = $opportunities ? $opportunities->orderByDesc('updated_at')->orderByDesc('id')->offset($offset)->limit($limit)->get($fields) : collect();
        $followupRows = $followups ? $followups->orderByDesc('contacted_at')->orderByDesc('id')->offset($offset)->limit($limit)->get() : collect();
        foreach ($followupRows as $row) {
            $row->customer_name ??= null;
            $row->opportunity_name ??= null;
            $row->subject_label = match ($row->subject_type) {
                'customer' => '客户', 'opportunity' => '商机', 'lead' => '线索', default => '跟进对象',
            };
        }
        $items = [];
        // 交错放入三类摘要，截断上下文时仍保留最近跟进，避免客户列表挤掉全部话术依据。
        for ($index = 0; $index < $limit; $index++) {
            foreach (['customer' => $customerRows, 'opportunity' => $opportunityRows, 'followup' => $followupRows] as $type => $rows) {
                if (isset($rows[$index])) $items[] = ['type' => $type] + $rows[$index]->toArray();
            }
        }
        $items = AiPagedTableService::withCrmLabels($items);
        return $this->categoryPage($items, $totals, $page, $limit, $tablePage, $skip, $entity)
            + ['note' => ($tablePage || $entity !== null ? '' : '每类每页最多 '.$limit.' 条。').'跟进与关联主体均按当前权限过滤。'];
    }

    public function dailyReports(array $args, object $actor): array
    {
        [$page, $limit] = $this->pagination($args);
        $to = Carbon::parse($args['date_to'] ?? today()->toDateString())->startOfDay();
        $from = Carbon::parse($args['date_from'] ?? $to->copy()->subDays(6)->toDateString())->startOfDay();
        abort_if($from->gt($to) || $to->isFuture() || $from->diffInDays($to) > 365, 422, '日报查询截止日期不能晚于今天，跨度最多 365 天。');
        $facts = app(CrmDailyFacts::class);
        $query = CrmDailyReport::query()->where('kind', 'sales')->whereBetween('report_date', [$from->toDateString(), $to->toDateString()]);
        if (!$this->auth->isSuperAdmin($actor)) {
            // 看板范围再与日报主管权限相交：能看某客户，不代表能看该客户负责人的整份日报。
            $query->whereIn('scope_id', $this->scope->salesIds($actor));
            $departments = [];
            if ($this->can($actor, ['crm.team.view']) && $this->auth->dataScope($actor) !== 'self') {
                $departments = app(CrmAssignmentAccessService::class)->expandDepartments(DB::table('erp_department_users')
                    ->where('user_legacy_id', $actor->legacy_id)->pluck('department_legacy_id')->all());
            }
            // AI 日报按本期约定进一步收窄：普通销售只看本人，主管只看本人及所属团队，超管才看全司。
            $query->where(fn ($q) => $q->where('scope_id', $actor->legacy_id)->orWhereIn('department_id', $departments));
        }
        // 历史日报的部门与销售当前归属可能不同。先按现有规则校验作者，避免泄露不可见日报数或留下空页。
        $visible = (clone $query)->distinct()->pluck('scope_id')->filter(fn ($id) => $facts->canInspectSales($actor, (int) $id));
        $query->whereIn('scope_id', $visible);
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('report_date')->orderByDesc('id')->forPage($page, $limit)->get(['id', 'scope_id', 'report_date', 'author_name']);
        $items = [];
        foreach ($rows as $row) {
            // 原日报读取会重新校验历史项目的当前可见性，不能直接把 body 快照发给模型。
            $daily = app(CrmDailyReportService::class)->sales($actor, (string) $row->report_date, (int) $row->scope_id);
            $body = $daily['body'];
            $items[] = ['id' => $row->id, 'date' => $row->report_date, 'author' => $row->author_name, 'confirmed' => $daily['confirmed'],
                'targets' => $body['base'], 'review' => $body['review_detail'], 'department_help' => $body['department_help'],
                'customers' => array_map(fn ($r) => array_intersect_key($r, array_flip(['customer_name', 'nine_step', 'stage', 'today_action', 'today_result', 'max_blocker', 'reason', 'tmr_must_action', 'help_request'])), $body['pool_others']),
                'help' => collect($daily['coordination'])->map(fn ($r) => array_intersect_key((array) $r, array_flip(['help_status', 'help_request', 'manager_note', 'help_due'])))->all()];
        }
        return $this->pageInfo($page, $limit, $total) + ['items' => $items, 'date_from' => $from->toDateString(),
            'date_to' => $to->toDateString(), 'note' => '已保存的个人作战表，按本人、团队或全司权限汇总。'];
    }

    public function orderProgress(array $args, object $actor): array
    {
        [$page, $limit] = $this->pagination($args);
        $scope = $args['scope'] ?? 'sales';
        // 车间、技术、履约和仓储岗位沿用公共生产进度。销售与主管按销售订单范围，
        // 不能通过备货工单入口直接读取别人的子工单，也不能用 order_id 绕过列表。
        $workshop = $this->auth->dataScope($actor) === 'all' || array_intersect(
            ['production_manager', 'production_operator', 'technology_user', 'fulfillment_manager', 'warehouse_manager'],
            $this->auth->roleCodes($actor),
        );
        $orders = $workshop ? SalesOrder::query() : $this->visibleSalesOrders($actor);
        if (!$workshop && ($scope === 'stock' || (!empty($args['order_id']) && !$orders->whereKey((int) $args['order_id'])->exists()))) {
            return $this->pageInfo($page, $limit, 0) + ['items' => [], 'note' => '未找到当前销售订单范围内的生产进度。'];
        }
        if (empty($args['order_id'])) {
            // 默认只看未完工订单，避免最新已完工订单淹没在制风险。
            $active = MfgWorkOrder::query()->whereIn('status', ['planned', 'released', 'in_progress']);
            if ($scope === 'stock') {
                $query = $active->where('source_type', 'stock')->whereNotExists(fn ($q) => $q->from('erp_mfg_work_order_links as l')
                    ->selectRaw('1')->whereColumn('l.child_work_order_id', 'erp_mfg_work_orders.id'));
                $this->keyword($query, ['work_order_no', 'product_name', 'sku_name', 'item_name'], trim($args['keyword'] ?? ''));
            } else {
                $query = $orders->where('order_status', 'confirmed')->whereIn('id', $active->where('source_type', 'sales_order')->select('sales_order_id'));
                $keyword = trim($args['keyword'] ?? '');
                if ($keyword !== '') {
                    $like = '%'.addcslashes($keyword, '\\%_').'%';
                    $query->where(fn ($q) => $q->where('sales_order_no', 'like', $like)->orWhere('customer_name', 'like', $like)
                        ->orWhereHas('lines', fn ($line) => $line->where('product_name', 'like', $like)->orWhere('sku_name', 'like', $like)->orWhere('item_name', 'like', $like)));
                }
            }
            $total = (clone $query)->count();
            $items = [];
            foreach ($query->orderByDesc('id')->forPage($page, $limit)->pluck('id') as $orderId) {
                $detail = $this->orderProgressDetail((int) $orderId, $scope, $actor, 1, 20);
                $items[] = ['id' => $orderId, 'scope' => $scope, 'order_no' => $detail['order_no'],
                    'work_orders' => $detail['items'], 'tree_truncated' => $detail['has_more']];
            }
            return $this->pageInfo($page, $limit, $total) + ['items' => $items,
                'note' => '当前可见的未完工生产订单；每单先展示 20 张主子工单，传入 order_id 可继续读取，子工单通过 parent_id 关联。'];
        }
        return $this->orderProgressDetail((int) $args['order_id'], $scope, $actor, $page, $limit);
    }

    private function orderProgressDetail(int $orderId, string $scope, object $actor, int $page, int $limit): array
    {
        $progress = app(OrderProgressQueryService::class);
        $detail = $progress->show($orderId, null, $scope, $actor);
        // 单订单按工单树的先序顺序分页，用实际每页上限算偏移，跨页的子工单仍携带原 parent_id。
        $limit = min(200, $limit);
        $offset = ($page - 1) * $limit;
        $total = 0;
        $items = [];
        $flatten = function (array $nodes, ?int $parent = null) use (&$flatten, &$items, &$total, $offset, $limit): void {
            foreach ($nodes as $node) {
                if ($total >= $offset && count($items) < $limit) {
                    $items[] = ['id' => $node['id'], 'parent_id' => $parent, 'work_order_no' => $node['work_order_no'], 'name' => $node['name'],
                        'status' => $node['status_label'], 'planned' => $node['planned_text'], 'progress' => $node['operation_progress'],
                        'unit_count' => count($node['units'] ?? []), 'units' => array_slice($node['units'] ?? [], 0, 100)];
                }
                $total++;
                $flatten($node['children'] ?? [], (int) $node['id']);
            }
        };
        foreach ($detail['lines'] ?? [] as $line) $flatten($line['work_orders'] ?? []);
        $ids = array_column($items, 'id');
        $current = $ids ? $progress->currentOperations(collect($ids)) : [];
        $dueDates = MfgWorkOrder::query()->whereIn('id', $ids)->pluck('planned_finish_date', 'id');
        $reminders = [];
        // 工具仅查询有限工序的缺件提醒，不调用 TaskQueryService 的超时停表等写入逻辑。
        foreach (MfgWorkOrderOperation::query()->whereIn('work_order_id', $ids)->where('execution_context', 'production')
            ->where('status', '!=', 'done')->orderBy('sequence')->orderBy('id')->limit(200)->get(['id', 'work_order_id', 'operation_name']) as $op) {
            $missing = app(TaskService::class)->childOrderReminders((int) $op->id);
            if ($missing) $reminders[$op->work_order_id][] = ['work_order_id' => $op->work_order_id, 'operation' => $op->operation_name, 'reminders' => $missing];
        }
        foreach ($items as $index => $item) {
            $id = $item['id'];
            $items[$index] += ['planned_finish_date' => $dueDates[$id] ?? null,
                'current' => $current[$id] ?? [], 'child_reminders' => $reminders[$id] ?? []];
        }
        return $this->pageInfo($page, $limit, $total) + ['items' => $items, 'order_no' => $detail['order_no'],
            'note' => '每页至多 200 张工单，每张工单至多 100 条设备明细，每页至多查询 200 道未完成工序的缺件提醒。'];
    }

    public function reworkAndLabor(array $args, object $actor, bool $tablePage = false): array
    {
        // 注册表已按岗位或菜单权限复核。生产技术也能读工时摘要，不要求能进入完整工单。
        $entity = $args['entity'] ?? null;
        abort_if($entity !== null && !in_array($entity, self::MFG_ENTITIES, true), 422, '返工或工时类别无效。');
        [$page, $limit] = $this->pagination($args);
        $days = max(1, min(365, (int) ($args['days'] ?? 7)));
        $from = today()->subDays($days - 1);
        $hotspots = $entity === 'labor' ? null : DB::table('erp_mfg_unit_reports as r')->join('erp_mfg_work_order_operations as o', 'o.id', '=', 'r.work_order_operation_id')
            ->where('r.result', 'failed')->where('r.created_at', '>=', $from)->where('r.created_at', '<=', now())
            ->groupBy('o.operation_name', 'r.reason', 'r.reason_tags')
            ->selectRaw('o.operation_name, r.reason, r.reason_tags, COUNT(*) as failed_count');
        $orders = $entity === 'rework' ? null : MfgWorkOrder::query()->whereIn('status', ['released', 'in_progress']);
        // 热点统计的是分组数，同一失败次数的不同组用组内首条报工 ID 稳定排序。
        $totals = ['rework' => $hotspots?->getCountForPagination() ?? 0, 'labor' => $orders ? (clone $orders)->count() : 0];
        [$offset, $skip] = $this->categoryOffset($totals, $page, $limit, $tablePage);
        $rework = $hotspots?->orderByDesc('failed_count')->orderByRaw('MIN(r.id)')->offset($offset)->limit($limit)->get()
            ->map(fn ($r) => ['type' => 'rework', 'reason_tags' => json_decode($r->reason_tags ?? '[]', true)] + (array) $r)->all() ?? [];
        $labor = [];
        $orders = $orders?->orderByDesc('id')->offset($offset)->limit($limit)
            ->get(['id', 'work_order_no', 'planned_qty', 'product_name', 'item_name']) ?? [];
        foreach ($orders as $order) {
            $ops = MfgWorkOrderOperation::query()->where('work_order_id', $order->id)->where('execution_context', 'production')
                ->get(['id', 'setup_standard_minutes', 'unit_standard_minutes']);
            $unknown = $ops->filter(fn ($op) => $op->setup_standard_minutes === null || $op->unit_standard_minutes === null)->count();
            $standard = $ops->sum(fn ($op) => (float) $op->setup_standard_minutes + (float) $op->unit_standard_minutes * (float) $order->planned_qty);
            $sessions = MfgLaborSession::query()->where('work_order_id', $order->id)->whereIn('work_order_operation_id', $ops->modelKeys());
            $settled = (float) (clone $sessions)->where('status', '!=', 'active')->sum('labor_minutes');
            // 集中开料的计时经正式分摊进入工单，沿用原工时统计口径，不能只算本道直接计时。
            $cutting = (float) DB::table('erp_mfg_cutting_run_allocations as a')->join('erp_mfg_cutting_runs as r', 'r.id', '=', 'a.cutting_run_id')
                ->where('a.work_order_id', $order->id)->whereIn('a.work_order_operation_id', $ops->modelKeys())->where('r.status', 'finished')->sum('a.labor_minutes');
            $active = 0.0;
            foreach ((clone $sessions)->where('status', 'active')->get() as $session) {
                if (!$session->started_at) continue;
                $end = min(now()->getTimestamp(), TaskService::sessionDeadline($session)->getTimestamp());
                $active += max(0, $end - $session->started_at->getTimestamp()) / 60;
            }
            $labor[] = ['type' => 'labor', 'work_order_no' => $order->work_order_no, 'name' => $order->product_name ?: $order->item_name,
                'standard_minutes' => $unknown || $ops->isEmpty() ? null : round($standard, 2), 'missing_standard_operations' => $unknown,
                'recorded_minutes' => round($settled, 2), 'allocated_cutting_minutes' => round($cutting, 2),
                'running_minutes' => round($active, 2), 'actual_minutes' => round($settled + $cutting + $active, 2)];
        }
        $items = [];
        for ($index = 0; $index < max(count($rework), count($labor)); $index++) {
            if (isset($rework[$index])) $items[] = $rework[$index];
            if (isset($labor[$index])) $items[] = $labor[$index];
        }
        return $this->categoryPage($items, $totals, $page, $limit, $tablePage, $skip, $entity) + ['from' => $from->toDateString(),
            'note' => '返工按期间统计；工时为所列在制工单累计人分钟，进行中计时按原自动停表上限估算，缺标准不当作零。'];
    }

    public function productsSkusBoms(array $args, object $actor): array
    {
        [$page, $limit] = $this->pagination($args);
        // SKU 摘要统一按注册表授权，不要求采购等岗位能进入主数据页。BOM 组成另行鉴权，
        // 无权时在查 ID 前返回相同结果，既不泄露 BOM 是否存在，也不阻断 SKU 查询。
        $bomAllowed = $this->can($actor, ['bom.manage', 'bom.manage.view', 'bom.expand']);
        $keyword = trim($args['keyword'] ?? '');
        abort_if(isset($args['bom_id'], $args['spec_keyword']), 422, 'BOM 物料明细不支持 SKU 规格筛选。');
        if (isset($args['bom_id']) && !$bomAllowed) {
            return $this->pageInfo($page, $limit, 0) + ['items' => [], 'mode' => 'bom_materials', 'bom_visible' => false,
                'note' => '当前账号可查询商品和 SKU，未开通 BOM 明细阅读权限。'];
        }
        if (isset($args['bom_id'])) return $this->bomMaterials((int) $args['bom_id'], $keyword, $page, $limit);

        $query = Sku::query()->join('erp_products as p', 'p.id', '=', 'erp_skus.product_id')->where('erp_skus.status', 'enabled')->where('p.status', 'enabled');
        $this->keyword($query, ['erp_skus.sku_name', 'erp_skus.sku_code', 'erp_skus.spec_text', 'p.product_name', 'p.model'], $keyword);
        $this->keyword($query, ['erp_skus.spec_text'], trim($args['spec_keyword'] ?? ''));
        $total = (clone $query)->count();
        $rows = $query->orderBy('erp_skus.id')->forPage($page, $limit)->get([
            'erp_skus.id', 'erp_skus.product_id', 'erp_skus.sku_code', 'erp_skus.sku_name', 'erp_skus.spec_text', 'erp_skus.sale_price', 'p.product_name', 'p.model',
        ]);
        $items = [];
        foreach ($rows as $sku) {
            $item = $sku->getAttributes();
            if ($bomAllowed) {
                $outputId = DB::table('erp_sku_item_relations')->where('sku_id', $sku->id)->where('status', 'active')->where('is_primary', true)->value('item_id');
                // 多 SKU 共用产出时仍由原选版服务校验适用范围与唯一默认，不能随意取最新一份 BOM。
                $selection = $outputId ? app(BomExplosionEngine::class)->select((int) $sku->product_id, (int) $sku->id, (int) $outputId) : null;
                $bom = ($selection['status'] ?? '') === 'matched' && $selection['bom']->is_default ? $selection['bom'] : null;
                if ($bom) {
                    // 选版已加载全部未删行，先统计再取预览，不能用预览长度代替组成项数。
                    $materialCount = $bom->items->count();
                    $item['bom'] = $bom->only(['id', 'bom_no', 'version']) + [
                        'material_count' => $materialCount,
                        'materials_truncated' => $materialCount > self::BOM_PREVIEW_LIMIT,
                        'materials' => $bom->items->sortBy([['line_no', 'asc'], ['id', 'asc']])
                            ->take(self::BOM_PREVIEW_LIMIT)->values()->map(fn ($line) => [
                                'component_item_name' => $line->component_item_name, 'spec' => $line->componentItem?->spec,
                                'model' => $line->componentItem?->model, 'qty' => $line->qty,
                            ])->all(),
                    ];
                }
            }
            $items[] = $item;
        }
        return $this->pageInfo($page, $limit, $total) + ['items' => $items, 'bom_visible' => $bomAllowed,
            'note' => '售价仅为对外销售参考价，未配置的型号参数不得推测。每份默认 BOM 预览最多 200 项，超过 200 项或需完整明细时，将 bom.id 作为 bom_id 传入，分页读取全部物料。'];
    }

    private function bomMaterials(int $bomId, string $keyword, int $page, int $limit): array
    {
        // 每次翻页都重新校验原版本的有效期和默认状态，换版后不能悄悄改读另一份 BOM。
        $bom = app(BomExplosionEngine::class)->eligibleQuery()->whereKey($bomId)->where('is_default', true)
            ->first(['id', 'bom_no', 'version']);
        abort_unless($bom, 422, '未找到已启用且在有效期内的默认 BOM。');

        $query = DB::table('erp_bom_items as bi')
            ->leftJoin('erp_items as i', 'i.id', '=', 'bi.component_item_id')
            ->leftJoin('erp_units as u', 'u.id', '=', 'bi.unit_id')
            ->where('bi.bom_id', $bomId)->whereNull('bi.deleted_at');
        $this->keyword($query, ['bi.component_item_code', 'bi.component_item_name', 'i.item_code', 'i.item_name', 'i.spec', 'i.model'], $keyword);
        $total = (clone $query)->count();
        $items = $query->orderBy('bi.line_no')->orderBy('bi.id')->forPage($page, $limit)->get([
            'bi.line_no', 'bi.component_item_code as item_code', 'bi.component_item_name', 'i.model', 'i.spec', 'bi.qty', 'u.unit_name',
        ])->map(fn ($row) => (array) $row)->all();

        return $this->pageInfo($page, $limit, $total) + [
            'mode' => 'bom_materials', 'bom' => $bom->only(['id', 'bom_no', 'version']), 'items' => $items,
            'note' => '仅列出该默认 BOM 的直接组成物料。若有 pagination_hint，减小 limit 从第一页重读。否则在 has_more 为 true 时递增 page 继续读取。',
        ];
    }
}
