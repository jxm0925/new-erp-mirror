<?php

declare(strict_types=1);

namespace App\Services\Erp\Ai;

use App\Models\Erp\{CrmDailyReport, MfgLaborSession, MfgWorkOrder, MfgWorkOrderOperation, SalesOrder, SalesOrderLine, Sku};
use App\Services\Erp\{AuthContextService, BomExplosionEngine, MasterDataAccessService, SalesOrderVisibilityService};
use App\Services\Erp\Crm\{CrmAssignmentAccessService, CrmDailyFacts, CrmDailyReportService, CrmDashboardScopeService};
use App\Services\Erp\Manufacturing\{OrderProgressQueryService, TaskService, WorkOrderReadAccessService};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

/** 六项业务读取均显式投影字段；禁止调用会刷新状态、补档案或回写快照的列表服务。 */
final class AiErpReadTools
{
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

    public function salesOrders(array $args, object $actor): array
    {
        $query = SalesOrder::query();
        app(SalesOrderVisibilityService::class)->apply($query, $actor, true);
        $this->keyword($query, ['sales_order_no', 'customer_name'], trim($args['keyword'] ?? ''));
        $fields = ['id', 'sales_order_no', 'customer_name', 'order_date', 'required_delivery_date', 'order_status', 'shipment_status', 'fulfillment_status'];
        if ($this->can($actor, ['sales_order.amount.view'])) $fields = array_merge($fields, ['total_amount', 'final_receivable_amount', 'currency']);
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->limit($args['limit'] ?? 10)->get($fields);
        $items = [];
        foreach ($rows as $order) {
            $lines = SalesOrderLine::query()->where('sales_order_id', $order->id)->where('line_status', '!=', 'removed');
            $items[] = $order->toArray() + ['line_count' => (clone $lines)->count(),
                'lines' => $lines->orderBy('sort_order')->orderBy('id')->limit(10)->get([
                    'product_name', 'sku_name', 'item_name', 'order_qty', 'shipped_qty', 'cancelled_qty', 'unit_name_snapshot', 'line_status',
                ])->toArray()];
        }
        return ['items' => $items, 'total' => $total, 'truncated' => $total > count($items), 'note' => '每单至多展示十行；不同单位不合计数量。'];
    }

    public function customersAndFollowups(array $args, object $actor): array
    {
        $keyword = trim($args['keyword'] ?? '');
        $limit = $args['limit'] ?? 10;
        $customers = $this->scope->customers($actor);
        $opportunities = $this->scope->opportunities($actor);
        if ($customers) $this->keyword($customers, ['customer_name', 'customer_code'], $keyword);
        if ($opportunities) $this->keyword($opportunities, ['name', 'opportunity_no', 'customer_name'], $keyword);
        $customerRows = $customers ? (clone $customers)->orderByDesc('id')->limit($limit)->get(['id', 'customer_name', 'customer_code', 'owner_name', 'status']) : collect();
        $fields = ['id', 'opportunity_no', 'customer_id', 'customer_name', 'name', 'stage', 'stage_entered_at', 'status', 'owner_name', 'current_blocker', 'last_contact_at', 'next_contact_at'];
        if ($this->can($actor, ['sales_order.amount.view'])) $fields = array_merge($fields, ['expected_amount', 'currency']);
        $opportunityRows = $opportunities ? (clone $opportunities)->orderByDesc('updated_at')->limit($limit)->get($fields) : collect();
        $followups = $this->scope->followups($actor);
        if ($followups && $keyword !== '') {
            $followups->where(function ($q) use ($customers, $opportunities, $keyword): void {
                $q->where('content', 'like', '%'.addcslashes($keyword, '\\%_').'%');
                if ($customers) $q->orWhereIn('customer_id', (clone $customers)->select('id'));
                if ($opportunities) $q->orWhere(fn ($p) => $p->where('subject_type', 'opportunity')->whereIn('subject_id', (clone $opportunities)->select('id')));
            });
        }
        $followupRows = $followups ? $followups->orderByDesc('contacted_at')->limit($limit)->get(['id', 'subject_type', 'subject_id', 'customer_id', 'contacted_at', 'content', 'result', 'next_plan', 'operator_name']) : collect();
        $items = [];
        // 交错放入三类摘要，截断上下文时仍保留最近跟进，避免客户列表挤掉全部话术依据。
        for ($index = 0; $index < $limit; $index++) {
            foreach (['customer' => $customerRows, 'opportunity' => $opportunityRows, 'followup' => $followupRows] as $type => $rows) {
                if (isset($rows[$index])) $items[] = ['type' => $type] + $rows[$index]->toArray();
            }
        }
        return ['items' => $items, 'note' => '每类最多 '.$limit.' 条；跟进与关联主体均按当前权限过滤。'];
    }

    public function dailyReports(array $args, object $actor): array
    {
        $to = Carbon::parse($args['date_to'] ?? today()->toDateString())->startOfDay();
        $from = Carbon::parse($args['date_from'] ?? $to->copy()->subDays(6)->toDateString())->startOfDay();
        abort_if($from->gt($to) || $to->isFuture() || $from->diffInDays($to) > 90, 422, '日报查询截止日期不能晚于今天，跨度最多九十天。');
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
        $rows = $query->orderByDesc('report_date')->orderByDesc('id')->limit($args['limit'] ?? 10)->get(['id', 'scope_id', 'report_date', 'author_name']);
        $items = [];
        foreach ($rows as $row) {
            if (!$facts->canInspectSales($actor, (int) $row->scope_id)) continue;
            // 原日报读取会重新校验历史项目的当前可见性，不能直接把 body 快照发给模型。
            $daily = app(CrmDailyReportService::class)->sales($actor, (string) $row->report_date, (int) $row->scope_id);
            $body = $daily['body'];
            $items[] = ['id' => $row->id, 'date' => $row->report_date, 'author' => $row->author_name, 'confirmed' => $daily['confirmed'],
                'targets' => $body['base'], 'review' => $body['review_detail'], 'department_help' => array_slice($body['department_help'], 0, 6),
                'customers' => array_map(fn ($r) => array_intersect_key($r, array_flip(['customer_name', 'nine_step', 'stage', 'today_action', 'today_result', 'max_blocker', 'reason', 'tmr_must_action', 'help_request'])), array_slice($body['pool_others'], 0, 6)),
                'help' => collect($daily['coordination'])->take(6)->map(fn ($r) => array_intersect_key((array) $r, array_flip(['help_status', 'help_request', 'manager_note', 'help_due'])))->all()];
        }
        return ['items' => $items, 'date_from' => $from->toDateString(), 'date_to' => $to->toDateString(), 'note' => '已保存的个人作战表，按本人、团队或全司权限汇总；每份只取前六项客户与求助。'];
    }

    public function orderProgress(array $args, object $actor): array
    {
        $progress = app(OrderProgressQueryService::class);
        $scope = $args['scope'] ?? 'sales';
        if (empty($args['order_id'])) {
            // 公共车间进度原本向登录员工开放；默认只看未完工订单，避免最新已完工订单淹没在制风险。
            $active = MfgWorkOrder::query()->whereIn('status', ['planned', 'released', 'in_progress']);
            if ($scope === 'stock') {
                $query = $active->where('source_type', 'stock')->whereNotExists(fn ($q) => $q->from('erp_mfg_work_order_links as l')
                    ->selectRaw('1')->whereColumn('l.child_work_order_id', 'erp_mfg_work_orders.id'));
                $this->keyword($query, ['work_order_no', 'product_name', 'sku_name', 'item_name'], trim($args['keyword'] ?? ''));
            } else {
                $query = SalesOrder::query()->where('order_status', 'confirmed')->whereIn('id', $active->where('source_type', 'sales_order')->select('sales_order_id'));
                $keyword = trim($args['keyword'] ?? '');
                if ($keyword !== '') {
                    $like = '%'.addcslashes($keyword, '\\%_').'%';
                    $query->where(fn ($q) => $q->where('sales_order_no', 'like', $like)->orWhere('customer_name', 'like', $like)
                        ->orWhereHas('lines', fn ($line) => $line->where('product_name', 'like', $like)->orWhere('sku_name', 'like', $like)->orWhere('item_name', 'like', $like)));
                }
            }
            $total = (clone $query)->count();
            $items = [];
            foreach ($query->orderByDesc('id')->limit($args['limit'] ?? 10)->pluck('id') as $orderId) {
                $detail = $this->orderProgress(['order_id' => (int) $orderId, 'scope' => $scope], $actor);
                $items[] = ['id' => $orderId, 'scope' => $scope, 'order_no' => $detail['order_no'],
                    'work_orders' => array_slice($detail['items'], 0, 3), 'tree_truncated' => $detail['truncated'] || count($detail['items']) > 3];
            }
            return ['items' => $items, 'total' => $total, 'truncated' => $total > count($items),
                'note' => '未完工公共生产订单；每单先展示三张主子工单，传入 order_id 可继续读取，子工单通过 parent_id 关联。'];
        }
        $detail = $progress->show((int) $args['order_id'], null, $scope, $actor);
        $current = [];
        $ids = [];
        $collect = function (array $nodes) use (&$collect, &$ids): void {
            foreach ($nodes as $node) { $ids[] = (int) $node['id']; $collect($node['children'] ?? []); }
        };
        foreach ($detail['lines'] ?? [] as $line) $collect($line['work_orders'] ?? []);
        if ($ids) $current = $progress->currentOperations(collect($ids));
        $dueDates = MfgWorkOrder::query()->whereIn('id', $ids)->pluck('planned_finish_date', 'id');
        $reminders = [];
        // 工具仅查询有限工序的缺件提醒，不调用 TaskQueryService 的超时停表等写入逻辑。
        foreach (MfgWorkOrderOperation::query()->whereIn('work_order_id', $ids)->where('execution_context', 'production')
            ->where('status', '!=', 'done')->orderBy('sequence')->limit(30)->get(['id', 'work_order_id', 'operation_name']) as $op) {
            $missing = app(TaskService::class)->childOrderReminders((int) $op->id);
            if ($missing) $reminders[] = ['work_order_id' => $op->work_order_id, 'operation' => $op->operation_name, 'reminders' => $missing];
        }
        $items = [];
        $flatten = function (array $nodes, ?int $parent = null) use (&$flatten, &$items, $current, $reminders, $dueDates): void {
            foreach ($nodes as $node) {
                if (count($items) >= 15) return;
                $items[] = ['id' => $node['id'], 'parent_id' => $parent, 'work_order_no' => $node['work_order_no'], 'name' => $node['name'],
                    'status' => $node['status_label'], 'planned' => $node['planned_text'], 'planned_finish_date' => $dueDates[$node['id']] ?? null,
                    'progress' => $node['operation_progress'],
                    'unit_count' => count($node['units'] ?? []), 'units' => array_slice($node['units'] ?? [], 0, 5), 'current' => $current[$node['id']] ?? [],
                    'child_reminders' => array_slice(array_values(array_filter($reminders, fn ($r) => (int) $r['work_order_id'] === (int) $node['id'])), 0, 3)];
                $flatten($node['children'] ?? [], (int) $node['id']);
            }
        };
        foreach ($detail['lines'] ?? [] as $line) $flatten($line['work_orders'] ?? []);
        return ['items' => $items, 'order_no' => $detail['order_no'], 'truncated' => count($ids) > count($items), 'note' => '每张工单至多五条设备明细、合计至多三十道未完成工序缺件提醒。'];
    }

    public function reworkAndLabor(array $args, object $actor): array
    {
        app(WorkOrderReadAccessService::class)->assertView($actor, true);
        $from = today()->subDays(($args['days'] ?? 7) - 1);
        $limit = $args['limit'] ?? 10;
        $hotspots = DB::table('erp_mfg_unit_reports as r')->join('erp_mfg_work_order_operations as o', 'o.id', '=', 'r.work_order_operation_id')
            ->where('r.result', 'failed')->where('r.created_at', '>=', $from)->where('r.created_at', '<=', now())
            ->groupBy('o.operation_name', 'r.reason', 'r.reason_tags')->orderByDesc('failed_count')->limit($limit)
            ->selectRaw('o.operation_name, r.reason, r.reason_tags, COUNT(*) as failed_count')->get();
        $rework = $hotspots->map(fn ($r) => ['type' => 'rework', 'reason_tags' => json_decode($r->reason_tags ?? '[]', true)] + (array) $r)->all();
        $labor = [];
        $orders = MfgWorkOrder::query()->whereIn('status', ['released', 'in_progress'])->orderByDesc('id')->limit($limit)
            ->get(['id', 'work_order_no', 'planned_qty', 'product_name', 'item_name']);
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
        return ['items' => $items, 'from' => $from->toDateString(), 'note' => '返工按期间统计；工时为所列在制工单累计人分钟，进行中计时按原自动停表上限估算，缺标准不当作零。'];
    }

    public function productsSkusBoms(array $args, object $actor): array
    {
        // 复用原主数据选择器权限；使用已认证的服务端身份，不带 token，避免读取工具更新认证令牌。
        $request = Request::create('/');
        $request->setUserResolver(fn () => (object) ['source_user_id' => (int) $actor->legacy_id]);
        app(MasterDataAccessService::class)->authorizeRead($request, 'products');
        app(MasterDataAccessService::class)->authorizeRead($request, 'skus');
        $query = Sku::query()->join('erp_products as p', 'p.id', '=', 'erp_skus.product_id')->where('erp_skus.status', 'enabled')->where('p.status', 'enabled');
        $this->keyword($query, ['erp_skus.sku_name', 'erp_skus.sku_code', 'erp_skus.spec_text', 'p.product_name', 'p.model'], trim($args['keyword'] ?? ''));
        $rows = $query->orderBy('erp_skus.id')->limit($args['limit'] ?? 10)->get([
            'erp_skus.id', 'erp_skus.product_id', 'erp_skus.sku_code', 'erp_skus.sku_name', 'erp_skus.spec_text', 'erp_skus.sale_price', 'p.product_name', 'p.model',
        ]);
        $bomAllowed = $this->can($actor, ['bom.manage', 'bom.manage.view', 'bom.expand']);
        $items = [];
        foreach ($rows as $sku) {
            $item = $sku->getAttributes();
            if ($bomAllowed) {
                $outputId = DB::table('erp_sku_item_relations')->where('sku_id', $sku->id)->where('status', 'active')->where('is_primary', true)->value('item_id');
                // 多 SKU 共用产出时仍由原选版服务校验适用范围与唯一默认，不能随意取最新一份 BOM。
                $selection = $outputId ? app(BomExplosionEngine::class)->select((int) $sku->product_id, (int) $sku->id, (int) $outputId) : null;
                $bom = ($selection['status'] ?? '') === 'matched' && $selection['bom']->is_default ? $selection['bom'] : null;
                if ($bom) $item['bom'] = $bom->only(['id', 'bom_no', 'version']) + ['materials' => DB::table('erp_bom_items as bi')->join('erp_items as i', 'i.id', '=', 'bi.component_item_id')
                    ->where('bi.bom_id', $bom->id)->whereNull('bi.deleted_at')->orderBy('bi.line_no')->limit(15)
                    ->get(['bi.component_item_name', 'i.spec', 'i.model', 'bi.qty'])->map(fn ($r) => (array) $r)->all()];
            }
            $items[] = $item;
        }
        return ['items' => $items, 'bom_visible' => $bomAllowed, 'note' => '售价仅为对外销售参考价；每份默认 BOM 至多十五项材料，未配置的型号参数不得推测。'];
    }
}
