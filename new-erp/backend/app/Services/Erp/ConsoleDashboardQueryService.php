<?php

namespace App\Services\Erp;

use App\Domain\Finance\Money;
use App\Models\Erp\{Bom, Item, MfgWorkOrder, PurchaseOrder, PurchasePlan, PurchaseReceipt, PurchaseRequest, SalesOrder, Sku};
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Module-wide operational facts; personal approval assignments remain in approvals/tasks. */
class ConsoleDashboardQueryService
{
    public const TODO_TYPES = [
        'requests' => ['erp_purchase_requests', 'request_no', 'created_by', 'created_at', '采购需求', '待确认', '去确认', '新增采购需求待确认'],
        'plans' => ['erp_purchase_plans', 'plan_no', 'created_by', 'updated_at', '采购计划', '待审核', '去审核', '采购计划等待审核'],
        'orders' => ['erp_purchase_orders', 'purchase_order_no', null, 'updated_at', '采购订单', '待审核', '查看审核', '采购订单等待审核'],
        'receipts' => ['erp_purchase_receipts', 'receipt_no', null, 'updated_at', '采购到货', '待过账', '去过账', '物料等待库存过账'],
        'adjustments' => ['erp_inventory_adjustments', 'adjustment_no', 'submitted_by', 'submitted_at', '库存调整', '待处理', '去处理', '库存调整等待确认过账'],
        'boms' => ['erp_boms', 'bom_no', 'updated_by', 'submitted_at', 'BOM', '待处理', '查看BOM', 'BOM等待审核或启用'],
        'approvals' => ['erp_approval_tasks', 'business_no', 'initiator_name', 'submitted_at', '审核任务', '待审核', '去审核', '审核任务等待处理'],
        'cash' => ['erp_finance_cash_documents', 'document_no', 'operator_name_snapshot', 'created_at', '资金单', '待确认', '去确认', '资金单草稿等待确认'],
    ];

    public function dashboard(array $filters, array $codes, bool $super = false, ?object $user = null): array
    {
        // One read snapshot prevents a concurrent submit/post from producing
        // mismatched counts and rows in this response. No business writes occur.
        return DB::transaction(fn () => $this->projection($filters, $codes, $super, $user));
    }

    private function projection(array $filters, array $codes, bool $super, ?object $user): array
    {
        $can = fn (string $code): bool => $super || in_array($code, $codes, true);
        $now = CarbonImmutable::now(config('app.timezone'));
        $queries = $this->todoQueries($can, $super ? null : $user, $codes, $super);
        $counts = array_map(fn ($q) => $q?->count(), $queries);
        $todo = $this->todos($queries, $filters);
        $canViewRelations = $can('master.sku_item_relation.view') || $can('master.sku_item_relation') || $can('sku_item_relation.view');
        $master = $this->master($can, $canViewRelations);
        $purchase = $this->purchase($can, $now, $counts);
        $inventory = $this->inventory($can, $now, $counts);
        $bom = $this->bom($can, $now, $counts);
        $finance = $this->finance($can, $now);
        return [
            'as_of' => $now->toIso8601String(), 'timezone' => $now->timezoneName,
            'counts' => $counts, 'total_todo' => array_sum($counts), 'todos' => $todo,
            'master' => $master, 'purchase' => $purchase, 'inventory' => $inventory, 'bom' => $bom, 'finance' => $finance,
            'sales' => $can('sales_order.view') && $user ? $this->sales($user) : null,
            'production' => $can('production.work_order.view') ? $this->production() : null,
            'warnings' => $this->warnings($can, $master), 'warning_available' => $canViewRelations || $can('purchase.quality.view') || $can('inventory.alert.view'),
            'recent' => $this->recent($can),
            'trends' => [
                'purchase' => $can('purchase.order.view') ? $this->trend(PurchaseOrder::query()->where('audit_status', 'approved')->where('purchase_status', '<>', 'cancelled')->toBase(), 'created_at', $now) : null,
                'inventory' => $can('inventory.transaction.view') ? $this->trend(DB::table('erp_inventory_transactions')->where('posting_status', 'posted'), 'posted_at', $now) : null,
            ],
        ];
    }

    private function todoQueries(callable $can, ?object $actor, array $codes, bool $super): array
    {
        // A draft's default audit_status=pending is not a submitted approval.
        // The same builders feed counts and paginated details to prevent drift.
        // 待办只统计“当前账号能处理”的事项：需要对应的执行/审核权限，草稿只算自己的。
        $actorId = $actor?->legacy_id;
        $actorName = $actor ? ($actor->nickname ?: $actor->username) : null;
        $cashDirections = array_keys(array_filter(['payment' => $can('finance.payment.confirm'), 'receipt' => $can('finance.receipt.confirm')]));
        return [
            'requests' => $can('purchase.request.view') && $can('purchase.request.submit') ? PurchaseRequest::query()->where('request_status', 'draft')
                ->when($actorName, fn ($query) => $query->where(fn ($own) => $own->where('created_by', $actorName)->orWhereNull('created_by')))->toBase() : null,
            'plans' => $can('purchase.plan.view') && $can('purchase.plan.approve') ? PurchasePlan::query()->where('plan_status', 'submitted')->where('audit_status', 'pending')->toBase() : null,
            // 采购订单在审核中心审批：普通账号只把“派给自己、且不是自己提交”的订单算作待办，
            // 否则提交人会在控制台看到一条自己无法处理的待审核。超级管理员仍看全部。
            'orders' => $can('purchase.order.view') && ($can('approval.task.decide') || $can('purchase.order.approve')) ? PurchaseOrder::query()->where('purchase_status', 'submitted')->where('audit_status', 'pending')
                ->when($actorId, fn ($query) => $query->whereExists(fn ($task) => $task->selectRaw('1')->from('erp_approval_tasks as t')
                    ->join('erp_approval_node_assignees as a', 'a.approval_task_id', '=', 't.id')
                    // 退回后的来源节点及未来节点也有冻结的待审人，只有活动节点应计入待办。
                    ->join('erp_approval_task_nodes as n', 'n.id', '=', 'a.approval_task_node_id')
                    ->where('n.node_status', 'PENDING')
                    ->whereColumn('t.business_id', 'erp_purchase_orders.id')
                    ->where('t.business_object_code', 'PURCHASE_ORDER')->where('t.task_status', 'PENDING')
                    ->where('a.user_id', $actorId)->where('a.status', 'PENDING')
                    // 流程允许提交人自审时，自己提交的订单也算待办。
                    ->where(fn ($q) => $q->whereNull('t.initiator_id')->orWhere('t.initiator_id', '<>', $actorId)
                        ->orWhereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.flow_snapshot, '$.definition.allow_self_approval')), 'false') IN ('true', '1')"))))
                ->toBase() : null,
            'receipts' => $can('inventory.post.view') && $can('inventory.post.execute') ? PurchaseReceipt::query()->where('stock_post_status', 'pending')->where('receipt_status', 'confirmed')->where('confirm_status', 'confirmed')
                ->whereHas('items', fn ($q) => $q->where('is_stock_item_snapshot', true)->where('final_stockable_base_qty', '>', 0))->toBase() : null,
            'adjustments' => $can('inventory.adjustment.view') && $can('inventory.adjustment.confirm') ? DB::table('erp_inventory_adjustments')->where('adjustment_status', 'submitted') : null,
            'boms' => $can('bom.manage.view') ? Bom::query()->where(fn ($q) => $q->where(fn ($q) => $q->where('audit_status', 'pending')->whereNotNull('submitted_at'))
                ->orWhere(fn ($q) => $q->where('audit_status', 'approved')->whereNotIn('status', ['active', 'enabled', 'published', 'archived'])))->toBase() : null,
            // 审核中心里派给我的其他业务审核（采购订单已有单独卡片，这里不重复计算）。
            'approvals' => $can('approval.task.view') && ($super || $actor) ? app(ApprovalTaskApplicationService::class)
                ->actionableQuery($actor ?: (object) ['legacy_id' => 0], $codes, $super)->where('business_object_code', '<>', 'PURCHASE_ORDER')->toBase() : null,
            // 未确认的收付款草稿：有确认权限的财务人员处理。
            'cash' => $can('finance.view') && $cashDirections ? DB::table('erp_finance_cash_documents')->where('status', 'draft')->whereIn('direction', $cashDirections) : null,
        ];
    }

    private function todos(array $queries, array $filters): array
    {
        $union = null;
        foreach ($queries as $type => $query) {
            if (!$query || (!empty($filters['type']) && $filters['type'] !== $type)) continue;
            if (($filters['priority'] ?? '') === 'high') {
                if (!in_array($type, ['requests', 'approvals'], true)) continue;
                $query = $type === 'approvals' ? (clone $query)->where('risk_level', 'high') : (clone $query)->whereIn('priority', ['high', 'urgent']);
            }
            [$table, $no, $owner, $time] = self::TODO_TYPES[$type];
            $q = (clone $query)->select("{$table}.id", "{$table}.{$no} as no")
                ->selectRaw('? AS kind', [$type])->selectRaw("COALESCE({$table}.{$time}, {$table}.created_at) AS happened_at");
            $owner ? $q->selectRaw("{$table}.{$owner} AS owner") : $q->selectRaw('NULL AS owner');
            if ($type === 'requests') $q->addSelect("{$table}.priority as priority_value");
            elseif ($type === 'approvals') $q->selectRaw("CASE {$table}.risk_level WHEN 'high' THEN 'high' WHEN 'low' THEN 'low' ELSE 'normal' END AS priority_value");
            else $q->selectRaw('NULL AS priority_value');
            // 摘要与路由提示：审核任务用任务主题，资金单写明对手和金额。
            if ($type === 'approvals') $q->selectRaw("{$table}.subject AS subject, NULL AS hint");
            elseif ($type === 'cash') $q->selectRaw("CONCAT(CASE {$table}.direction WHEN 'payment' THEN '付款给 ' ELSE '收款自 ' END, COALESCE({$table}.party_name_snapshot, ''), ' ', {$table}.currency, ' ', FORMAT({$table}.amount, 2)) AS subject, {$table}.direction AS hint");
            else $q->selectRaw('NULL AS subject, NULL AS hint');
            if (in_array($type, ['plans', 'orders', 'receipts'], true)) {
                $target = ['plans' => 'purchase_plan', 'orders' => 'purchase_order', 'receipts' => 'purchase_receipt'][$type];
                $action = $type === 'receipts' ? 'confirm' : 'submit';
                $log = DB::table('erp_purchase_logs')->whereColumn('target_id', "{$table}.id")->where('target_type', $target)->where('action', $action)->orderByDesc('id')->limit(1);
                $q->selectSub((clone $log)->select('created_at'), 'state_time')->selectSub((clone $log)->select('operator'), 'state_owner');
            } else $q->selectRaw('NULL AS state_time, NULL AS state_owner');
            $type === 'receipts'
                ? $q->selectSub(DB::table('erp_purchase_receipt_items')->whereColumn('receipt_id', "{$table}.id")->selectRaw('COUNT(DISTINCT item_id)'), 'item_count')
                : $q->selectRaw('0 AS item_count');
            $union ? $union->unionAll($q) : $union = $q;
        }
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 10);
        if (!$union) return ['data' => [], 'total' => 0, 'current_page' => $page, 'per_page' => $perPage];
        $result = DB::query()->fromSub($union, 'todos')->orderByRaw('COALESCE(state_time, happened_at) ASC')->orderBy('kind')->orderBy('id')->paginate($perPage, ['*'], 'page', $page);
        $result->setCollection($result->getCollection()->map(function ($r) {
            [, , , , $type, $status, $action, $summary] = self::TODO_TYPES[$r->kind];
            $priority = match ($r->priority_value) { 'urgent' => '紧急', 'high' => '高', 'normal' => '中', 'low' => '低', default => '未设置' };
            $to = match ($r->kind) {
                'receipts' => ['path' => '/inventory/posting', 'query' => ['keyword' => $r->no, 'receipt_id' => $r->id]],
                'adjustments' => ['path' => '/inventory/adjustments', 'query' => ['adjustment_no' => $r->no]],
                'boms' => ['path' => '/bom/boms', 'query' => ['view_id' => $r->id]],
                'approvals' => ['path' => "/approvals/tasks/{$r->id}"],
                'cash' => ['path' => ($r->hint === 'receipt' ? '/finance/receipts/' : '/finance/payments/').$r->id],
                default => ['path' => "/purchase/{$r->kind}/{$r->id}/detail"],
            };
            return ['id' => "{$r->kind}-{$r->id}", 'kind' => $r->kind, 'type' => $type, 'no' => $r->no,
                'priority' => $priority, 'statusText' => $status, 'action' => $action, 'to' => $to,
                'summary' => $r->kind === 'receipts' ? "{$r->item_count}种物料等待库存过账" : ($r->subject ?: $summary),
                'owner' => $this->actor($r->state_owner ?: $r->owner), 'time' => $this->iso($r->state_time ?: $r->happened_at)];
        }));
        return $result->toArray();
    }

    private function master(callable $can, bool $relation): array
    {
        $physical = Sku::query()->where('order_line_type', 'physical');
        $primary = fn ($q) => $q->where('status', 'active')->where('is_primary', true);
        $normal = (clone $physical)->has('itemRelations', '=', 1, 'and', $primary)
            ->whereHas('itemRelations', fn ($q) => $primary($q)->whereHas('item', fn ($i) => $i->where('status', 'enabled')));
        $physicalCount = $relation ? $physical->count() : null;
        $configured = $relation ? $normal->count() : null;
        return [
            'products' => $can('master.product.view') ? DB::table('erp_products')->count() : null,
            'skus' => $can('master.sku.view') ? Sku::query()->count() : null,
            'items' => $can('master.item.view') ? Item::query()->count() : null,
            'disabled_items' => $can('master.item.view') ? Item::query()->whereIn('status', ['disabled', 'inactive'])->count() : null,
            'physical_skus' => $physicalCount, 'configured_skus' => $configured,
            'missing_skus' => $relation ? (clone $physical)->whereDoesntHave('itemRelations', $primary)->count() : null,
            'abnormal_skus' => $relation ? $physicalCount - $configured : null,
            'relation_rate' => $relation ? ($physicalCount ? round($configured / $physicalCount * 100, 1).'%' : '0%') : null,
        ];
    }

    private function sales(object $actor): array
    {
        $orders = SalesOrder::query();
        // 与销售订单列表一致，非管理员的统计仅含本人、部门或授权共享与代班范围内的订单。
        app(SalesOrderVisibilityService::class)->apply($orders, $actor, true);
        $counts = $orders->toBase()->selectRaw('order_status, COUNT(*) AS total')->groupBy('order_status')->pluck('total', 'order_status');
        return [
            'total' => $counts->sum(), 'draft' => (int) $counts->get('draft'),
            'confirmed' => (int) $counts->get('confirmed'), 'closed' => (int) $counts->get('closed'),
            'cancelled' => (int) $counts->get('cancelled'),
        ];
    }

    private function production(): array
    {
        // 与工单列表“全部”一致，不把已取消计入工单总数，暂停单单列。
        $counts = MfgWorkOrder::query()->where('status', '<>', 'cancelled')->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')->pluck('total', 'status');
        return [
            'total' => $counts->sum(), 'planned' => (int) $counts->get('planned'),
            'released' => (int) $counts->get('released'), 'in_progress' => (int) $counts->get('in_progress'),
            'paused' => (int) $counts->get('paused'), 'completed' => (int) $counts->get('completed'),
            'closed' => (int) $counts->get('closed'),
        ];
    }

    private function purchase(callable $can, CarbonImmutable $now, array $counts): array
    {
        $period = fn ($q) => $q->where('created_at', '>=', $now->startOfMonth())->where('created_at', '<', $now->startOfMonth()->addMonth());
        $orders = $can('purchase.order.view');
        $money = $orders ? $period(PurchaseOrder::query())->where('audit_status', 'approved')->where('purchase_status', '<>', 'cancelled')
            ->select('currency')->selectRaw('SUM(total_amount) AS amount')->groupBy('currency')->get()
            ->map(fn ($r) => ['currency' => $r->currency, 'amount' => Money::normalize((string) $r->amount)])->all() : null;
        return [
            'requests_month' => $can('purchase.request.view') ? $period(PurchaseRequest::query())->count() : null,
            'orders_month' => $orders ? $period(PurchaseOrder::query())->count() : null,
            'awaiting_delivery' => $orders ? PurchaseOrder::query()->where('audit_status', 'approved')->whereNotIn('purchase_status', ['draft', 'submitted', 'closed', 'cancelled'])->whereIn('receipt_status', ['not_received', 'partial'])->count() : null,
            'receipts_to_post' => $counts['receipts'], 'approved_amounts_month' => $money,
            'summary_by_currency' => $money,
            'defects' => $can('purchase.quality.view') ? DB::table('erp_purchase_defect_handlings')->whereNotIn('handling_status', ['completed', 'cancelled'])->count() : null,
        ];
    }

    /** 财务岗位的控制台概览：应付未付、未收票、本月收付款与待确认资金单；无权限的指标返回 null 由前端隐藏。 */
    private function finance(callable $can, CarbonImmutable $now): array
    {
        $payables = $can('finance.payable.view') ? app(PurchasePayableQueryService::class)->payables([], 1)['summary_by_currency'] : null;
        $metric = fn (string $field) => $payables === null ? null : array_map(
            fn (array $row) => ['currency' => $row['currency'], 'amount' => $row[$field]], $payables
        );
        $cash = $can('finance.view');
        $month = fn (string $direction) => DB::table('erp_finance_cash_documents')->where('direction', $direction)->where('status', 'confirmed')
            ->where('business_date', '>=', $now->startOfMonth()->toDateString())->where('business_date', '<', $now->startOfMonth()->addMonth()->toDateString())
            ->select('currency')->selectRaw('SUM(amount) AS amount')->groupBy('currency')->get()
            ->map(fn ($r) => ['currency' => $r->currency, 'amount' => Money::normalize((string) $r->amount)])->all();
        return [
            'summary_by_currency' => $payables,
            'unpaid_payable' => $metric('unpaid_amount'),
            'unreceived_invoice' => $metric('unreceived_invoice_amount'),
            'payments_month' => $cash ? $month('payment') : null,
            'receipts_month' => $cash ? $month('receipt') : null,
            'draft_cash_documents' => $cash ? DB::table('erp_finance_cash_documents')->where('status', 'draft')->count() : null,
        ];
    }

    private function inventory(callable $can, CarbonImmutable $now, array $counts): array
    {
        $balances = $can('inventory.balance.view');
        $units = $balances ? DB::table('erp_inventory_balances as b')->leftJoin('erp_units as u', 'u.id', '=', 'b.unit_id')
            ->select('b.unit_id', 'u.unit_name')->selectRaw('SUM(b.quantity_on_hand) AS quantity')->groupBy('b.unit_id', 'u.unit_name')->get()->all() : null;
        $today = DB::table('erp_inventory_transactions')->where('posting_status', 'posted')->where('posted_at', '>=', $now->startOfDay())->where('posted_at', '<', $now->startOfDay()->addDay());
        return [
            'stock_items' => $balances ? DB::table('erp_inventory_balances')->where('quantity_on_hand', '>', 0)->distinct()->count('item_id') : null,
            'quantity_by_unit' => $units,
            'today_in' => $can('inventory.transaction.view') ? (clone $today)->whereIn('transaction_type', ['purchase_receipt_posting', 'purchase_receipt_quality_release', 'opening_inbound'])->count() : null,
            'today_transactions' => $can('inventory.transaction.view') ? $today->count() : null,
            'adjustments' => $counts['adjustments'],
            'alerts' => $can('inventory.alert.view') ? DB::table('erp_inventory_alerts')->where('is_active', true)->count() : null,
        ];
    }

    private function bom(callable $can, CarbonImmutable $now, array $counts): ?array
    {
        if (!$can('bom.manage.view')) return null;
        $eligible = fn () => app(BomMatcher::class)->eligibleQuery($now->toDateString());
        // Match the same output Item and exact Product/SKU or Item-only scope
        // accepted by BomMatcher. A valid Item-only default also serves its SKU.
        $needsDefault = Sku::query()->where('is_need_bom', true)->where('status', 'enabled')
            ->whereDoesntHave('itemRelations', function ($relations) use ($eligible) {
                $relations->where('status', 'active')->where('is_primary', true)->whereHas('item', fn ($q) => $q->where('status', 'enabled'))
                    ->whereExists($eligible()->where('is_default', true)->whereColumn('output_item_id', 'erp_sku_item_relations.item_id')
                        ->where(fn ($q) => $q->where(fn ($q) => $q->whereColumn('product_id', 'erp_skus.product_id')->whereColumn('sku_id', 'erp_skus.id'))
                            ->orWhere(fn ($q) => $q->whereNull('product_id')->whereNull('sku_id')))->toBase());
            });
        return [
            'total' => Bom::query()->count(), 'active' => $eligible()->count(),
            'pending' => Bom::query()->where('audit_status', 'pending')->whereNotNull('submitted_at')->count(),
            'defaults' => $eligible()->where('is_default', true)->count(),
            'expiring' => $eligible()->whereBetween('expire_date', [$now->toDateString(), $now->addDays(7)->toDateString()])->count(),
            'missing_defaults' => $can('master.sku.view') ? $needsDefault->count() : null,
        ];
    }

    private function warnings(callable $can, array $master): array
    {
        $rows = [];
        // Waiting is already represented as a todo. Without an SLA there is no
        // factual basis for declaring the first waiting receipt "serious".
        if (($master['abnormal_skus'] ?? 0) > 0) $rows[] = ['id' => 'sku-relation', 'level' => '提醒', 'module' => '主数据', 'title' => 'SKU默认物料关系异常', 'object' => $master['abnormal_skus'].'个实物SKU', 'desc' => '缺少、重复或停用的默认物料关系需核对。', 'time' => null, 'action' => '去关联', 'to' => '/master/sku-item-relations'];
        if ($can('purchase.quality.view')) {
            $count = DB::table('erp_purchase_defect_handlings')->whereNotIn('handling_status', ['completed', 'cancelled'])->count();
            if ($count) $rows[] = ['id' => 'defects', 'level' => '警告', 'module' => '采购', 'title' => '不合格到货待处理', 'object' => $count.'项处理单', 'desc' => '存在尚未完成的不合格品处理。', 'time' => null, 'action' => '去处理', 'to' => '/purchase/defects'];
        }
        if ($can('inventory.alert.view')) {
            $count = DB::table('erp_inventory_alerts')->where('is_active', true)->count();
            if ($count) $rows[] = ['id' => 'inventory-alerts', 'level' => '警告', 'module' => '库存', 'title' => '库存预警', 'object' => $count.'项有效预警', 'desc' => '依据正式库存预警规则触发。', 'time' => null, 'action' => '查看预警', 'to' => '/inventory/alerts'];
        }
        return $rows;
    }

    private function trend(Builder $query, string $field, CarbonImmutable $now): array
    {
        $daily = $query->where($field, '>=', $now->startOfDay()->subDays(29))->where($field, '<', $now->startOfDay()->addDay())
            ->selectRaw("DATE({$field}) AS day, COUNT(*) AS count")->groupByRaw("DATE({$field})")->pluck('count', 'day');
        $rows = [];
        for ($i = 29; $i >= 0; $i--) {
            $day = $now->subDays($i)->toDateString();
            $rows[] = ['date' => $day, 'count' => (int) ($daily[$day] ?? 0)];
        }
        return $rows;
    }

    private function recent(callable $can): array
    {
        $rows = collect();
        foreach (['purchase_request' => ['purchase.request.view', 'erp_purchase_requests', 'request_no'], 'purchase_plan' => ['purchase.plan.view', 'erp_purchase_plans', 'plan_no'],
            'purchase_order' => ['purchase.order.view', 'erp_purchase_orders', 'purchase_order_no'], 'purchase_receipt' => ['purchase.receipt.view', 'erp_purchase_receipts', 'receipt_no']] as $type => [$permission, $table, $no]) {
            if (!$can($permission)) continue;
            $q = DB::table('erp_purchase_logs as l')->join("{$table} as d", 'd.id', '=', 'l.target_id')->where('l.target_type', $type);
            if ($type === 'purchase_request') $q->whereNull('d.deleted_at');
            $rows = $rows->concat($q->orderByDesc('l.created_at')->orderByDesc('l.id')->limit(10)->get(['l.created_at as time', 'l.operator', 'l.content', "d.{$no} as object"])->map(fn ($r) => [...(array) $r, 'module' => '采购']));
        }
        if ($can('bom.manage.view')) $rows = $rows->concat(DB::table('erp_bom_logs as l')->join('erp_boms as b', 'b.id', '=', 'l.bom_id')->orderByDesc('l.created_at')->orderByDesc('l.id')->limit(10)
            ->get(['l.created_at as time', 'l.created_by as operator', 'l.message as content', 'b.bom_no as object'])->map(fn ($r) => [...(array) $r, 'module' => 'BOM']));
        if ($can('inventory.transaction.view')) $rows = $rows->concat(DB::table('erp_inventory_transactions')->where('posting_status', 'posted')->whereNotNull('posted_at')->orderByDesc('posted_at')->orderByDesc('id')->limit(10)
            ->get(['posted_at as time', 'posted_by as operator', 'transaction_no as object'])->map(fn ($r) => [...(array) $r, 'content' => '库存事务已过账', 'module' => '库存']));
        if ($can('finance.view')) {
            // 确认资金单的人可能不同于草稿经办人。优先使用确认时的姓名快照，缺失时按确认人 ID 解析。
            $confirmation = DB::table('erp_finance_operation_logs')->select('operator_name')
                ->where('document_type', 'cash_document')->whereColumn('document_id', 'd.id')
                ->where('action', 'confirm')->orderByDesc('id')->limit(1);
            $rows = $rows->concat(DB::table('erp_finance_cash_documents as d')->where('status', 'confirmed')
                ->whereNotNull('confirmed_at')->orderByDesc('confirmed_at')->orderByDesc('id')->limit(10)
                ->select(['confirmed_at as time', 'confirmed_by', 'document_no as object', 'direction', 'party_name_snapshot', 'currency', 'amount'])
                ->selectSub($confirmation, 'confirmed_name')->get()
                ->map(fn ($r) => ['time' => $r->time, 'operator' => trim((string) $r->confirmed_name) ?: $r->confirmed_by, 'object' => $r->object, 'module' => '财务',
                    'content' => ($r->direction === 'payment' ? '付款给 ' : '收款自 ').$r->party_name_snapshot.' '.$r->currency.' '.number_format((float) $r->amount, 2).' 已确认']));
        }
        return $rows->sortByDesc('time')->take(10)->map(fn ($r) => [...$r, 'time' => $this->iso($r['time']), 'operator' => $this->actor($r['operator'], '系统')])->values()->all();
    }

    private function actor(string|int|null $value, string $fallback = '未记录'): string
    {
        $value = trim((string) $value);
        if (!$value || $value === '未记录') return $fallback;
        if (!ctype_digit((string) $value)) {
            // 部分采购日志记录的是登录账号，统一显示为姓名。
            $user = DB::table('erp_legacy_admin_users')->where('username', (string) $value)->first(['nickname']);
            return $user && $user->nickname ? $user->nickname : (string) $value;
        }
        $user = DB::table('erp_legacy_admin_users')->where('legacy_id', (int) $value)->first(['nickname', 'username']);
        return $user ? ($user->nickname ?: $user->username ?: $fallback) : $fallback;
    }

    private function iso(?string $time): ?string
    {
        return $time ? CarbonImmutable::parse($time, config('app.timezone'))->toIso8601String() : null;
    }
}
