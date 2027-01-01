<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\SalesCustomer;
use App\Services\Erp\ErpUserProjectionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 当前结构、期间事实和订单金额分别取数，所有名单复用这里的查询。 */
final class CrmDashboardQueryService
{
    public const DIMENSIONS = ['industry' => '行业', 'purchase_scale' => '采购力', 'customer_level' => '客户等级',
        'region' => '地区', 'business_line' => '业务线', 'customer_pool' => '客户池', 'customer_tag' => '客户标签',
        'custom_tag' => '个人标签', 'first_source' => '首次来源', 'inquiry_source' => '本次咨询来源', 'entry_method' => '录入方式'];
    private const CUSTOMER_FIELDS = ['industry' => 'industry', 'purchase_scale' => 'purchasing_power',
        'customer_level' => 'customer_grade', 'region' => 'province', 'business_line' => 'business_lines', 'first_source' => 'first_source'];
    private const LEAD_FIELDS = ['customer_pool' => 'customer_pool', 'customer_tag' => 'customer_tags',
        'custom_tag' => 'custom_tags', 'inquiry_source' => 'source_channel', 'entry_method' => 'entry_method'];

    public function __construct(
        private readonly CrmDashboardScopeService $scope,
        private readonly CrmOrderAmountQueryService $orderAmounts,
        private readonly CrmCustomerAccessService $customers,
        private readonly CrmOpportunityApplicationService $opportunities,
        private readonly CrmFollowupApplicationService $followups,
        private readonly ErpUserProjectionService $users,
    ) {}

    public function metadata(object $actor, array $filters): array
    {
        $options = $this->scope->metadataOptions($actor, $filters);
        $finance = CrmCurrencyService::options();
        $departmentIds = $this->scope->visibleDepartments($actor);
        $departments = DB::table('erp_departments')
            ->whereIn('legacy_id', $departmentIds)
            ->whereNull('deleted_at')
            ->where('status', 'normal')
            ->orderBy('sort')
            ->orderBy('legacy_id')
            ->get(['legacy_id as id', 'parent_legacy_id as parent_id', 'name'])
            ->all();
        return app(CrmStageTemplateService::class)->stageCatalogPayload() + ['departments' => $departments, 'business_lines' => $options['business_lines'],
            'base_currency' => $finance['base_currency'],
            'currencies' => array_values(array_unique(array_merge($finance['currencies'], array_filter($options['currencies'], 'filled')))),
            'dimensions' => collect(self::DIMENSIONS)->map(fn ($label, $value) => compact('value', 'label'))->values()->all(),
            'defaults' => ['date_from' => $filters['date_from'], 'date_to' => $filters['date_to'], 'per_page' => 10],
            'abilities' => $this->scope->abilities($actor), 'metadata' => $this->basis()];
    }

    public function salesOptions(object $actor, array $filters): array
    {
        $query = DB::table('erp_legacy_admin_users as u')->whereIn('u.legacy_id', $this->scope->salesIds($actor, $filters)->whereNotNull('sales_id'));
        if (!empty($filters['ids'])) $query->whereIn('u.legacy_id', $filters['ids']);
        if ($keyword = trim((string) ($filters['keyword'] ?? ''))) $query->where(fn ($q) => $q->where('u.nickname', 'like', "%{$keyword}%")->orWhere('u.username', 'like', "%{$keyword}%"));
        return $query->orderBy('u.legacy_id')->paginate((int) ($filters['per_page'] ?? 10), ['u.legacy_id as id', DB::raw("COALESCE(NULLIF(u.nickname, ''), u.username) AS name")], 'page', (int) ($filters['page'] ?? 1))->toArray();
    }

    public function overview(object $actor, array $filters): array
    {
        $opportunities = $this->scope->opportunities($actor, $filters);
        $ranking = $this->salesPage($actor, array_replace($filters, ['per_page' => 5, 'page' => 1]), false, true);
        $metrics = [
            'customers' => $ranking['customer_count'],
            'new_customers' => $ranking['new_customer_count'],
            'first_contacts' => $ranking['first_contacts'],
            'open_opportunities' => $opportunities ? (clone $opportunities)->where('status', 'open')->count() : null,
            'won_customers' => $ranking['won_customers'],
            'contacted_customers' => $ranking['contacted_customers'],
        ];
        $drilldowns = [];
        foreach (array_keys($metrics) as $kind) $drilldowns[$kind] = ['kind' => $kind];
        return ['metrics' => $metrics, 'metric_drilldowns' => $drilldowns,
            'expected_amounts' => $this->expected($opportunities),
            'money_summary' => $ranking['money_summary'],
            'sales_ranking' => $ranking['data'],
            'abilities' => $this->scope->abilities($actor), 'metadata' => $this->basis()];
    }

    private function customerCounts(Builder $customers, array $filters): QueryBuilder
    {
        return (clone $customers)->toBase()->selectRaw('COUNT(*) AS customer_count,
            SUM(created_at >= ? AND created_at < ?) AS new_customer_count',
            [$filters['date_from'], Carbon::parse($filters['date_to'])->addDay()->toDateString()]);
    }

    public function sales(object $actor, array $filters): array
    {
        return $this->salesPage($actor, $filters, true);
    }

    private function salesPage(object $actor, array $filters, bool $summary, bool $rank = false): array
    {
        $customers = $this->scope->customers($actor, $filters);
        $orders = $this->scope->orders($actor, $filters);
        $people = $this->scope->salesIds($actor, $filters, includeCustomers: false);
        $contacts = null;
        if ($customers) {
            // 客户的销售 ID、总数、当期新增和近七天首次联系共用一次扫描。
            // 其余来源补回零客户销售；按 sales_id 再聚合保留未归属的 NULL 组。
            // 负责人是无符号整数。按同类型表达式分组，避免 MySQL 为满足分组顺序沿单列
            // owner 索引遍历并逐个回表读取时间和状态。NULL 仍是独立的未归属组。
            $counts = $this->customerCounts($customers, $filters)->selectRaw('CAST(owner_legacy_id AS UNSIGNED) AS sales_id')->groupBy('sales_id');
            $people->select([DB::raw('0 AS customer_count, 0 AS new_customer_count'), 'sales_id']);
            if ($rank) {
                $counts->selectRaw('SUM(first_contact_at >= ? AND first_contact_at < ?) AS first_contacts',
                    [today()->subDays(6), today()->addDay()]);
                $people->selectRaw('0 AS first_contacts');
                // 当期订单和实际联系先分别按客户去重，再和同一份可见客户求交。不能直接
                // 联接两张事实表，否则多笔成交与多次联系会互相放大，重复计算客户数。
                $followups = $this->scope->followups($actor, $filters);
                $contacts = $followups ? $this->scope->period($followups, $filters, 'contacted_at') : null;
                foreach (['won' => $orders, 'contacted' => $contacts] as $kind => $facts) {
                    if (!$facts) continue;
                    $ids = (clone $facts)->whereNotNull('customer_id')->select("customer_id AS {$kind}_id")->distinct();
                    $counts->leftJoinSub($ids->toBase(), "period_{$kind}", "{$kind}_id", '=', 'erp_sales_customers.id')
                        ->selectRaw("COUNT({$kind}_id) AS {$kind}_count");
                    $people->selectRaw("0 AS {$kind}_count");
                }
            }
            $people = DB::query()->fromSub($counts->unionAll($people), 'dashboard_sales')->groupBy('sales_id')
                ->selectRaw('sales_id, MAX(customer_count) AS customer_count, MAX(new_customer_count) AS new_customer_count,
                    SUM(MAX(customer_count)) OVER () AS customers_total, SUM(MAX(new_customer_count)) OVER () AS new_total');
            if ($rank) {
                $people->selectRaw('SUM(MAX(first_contacts)) OVER () AS contacts_total')->orderByDesc('customer_count');
                if ($orders) $people->selectRaw('SUM(MAX(won_count)) OVER () AS won_total');
                if ($contacts) $people->selectRaw('SUM(MAX(contacted_count)) OVER () AS contacted_total');
            }
        }
        $page = $this->windowPage($people->orderByRaw('dashboard_sales.sales_id IS NULL')->orderBy('dashboard_sales.sales_id'), $filters);
        $ids = $page->getCollection()->pluck('sales_id')->all();
        $names = $this->users->many($ids);
        $opportunities = $this->scope->opportunities($actor, $filters);
        $opportunityStats = $opportunities && $ids
            ? $this->opportunityStats($this->whereValues((clone $opportunities)->toBase(), 'owner_legacy_id', $ids), 'owner_legacy_id') : [];
        $money = $orders ? $this->orderAmounts->salesSummaries($orders, $actor, $ids) : [];
        $pipeline = app(CrmDashboardPipelineService::class);
        $funnels = $rank ? [] : $pipeline->funnelsBySales($actor, $filters);
        $overdue = $pipeline->overdueBySales($actor, $filters);
        $abilities = $this->scope->abilities($actor);
        $canContact = $abilities['customers'] || $abilities['leads'] || $abilities['opportunities'];
        $first = $page->getCollection()->first();
        $page->through(function ($person) use ($customers, $opportunities, $opportunityStats, $money, $names, $funnels, $overdue, $canContact): array {
            $id = $person->sales_id === null ? null : (int) $person->sales_id;
            $stats = $opportunityStats[$id ?? ''] ?? [];
            return ['sales_user_legacy_id' => $id, 'sales_user_name' => $names[$id]['display_name'] ?? null,
                'customer_count' => $customers ? (int) $person->customer_count : null,
                'new_customer_count' => $customers ? (int) $person->new_customer_count : null,
                'opportunity_count' => $opportunities ? ($stats['count'] ?? 0) : null,
                'open_opportunity_count' => $opportunities ? ($stats['open'] ?? 0) : null,
                'expected_amounts' => $opportunities ? ($stats['expected'] ?? []) : null,
                'money_summary' => $money['groups'][$id ?? ''] ?? null,
                'funnel' => $funnels[$id ?? ''] ?? null,
                'overdue_followup_count' => $canContact ? (int) ($overdue[$id ?? ''] ?? 0) : null,
                'drilldown' => ['kind' => 'customers'] + ($id ? ['sales_user_legacy_id' => $id] : ['sales_user_unassigned' => true])];
        });
        if ($rank) {
            return ['data' => $page->items(), 'customer_count' => $customers ? (int) ($first->customers_total ?? 0) : null,
                'new_customer_count' => $customers ? (int) ($first->new_total ?? 0) : null,
                'first_contacts' => $customers ? (int) ($first->contacts_total ?? 0) : null,
                'won_customers' => $customers && $orders ? (int) ($first->won_total ?? 0) : null,
                'contacted_customers' => $customers && $contacts ? (int) ($first->contacted_total ?? 0) : null,
                'money_summary' => $money['total'] ?? null];
        }
        $result = $page->toArray() + ['abilities' => $abilities, 'metadata' => $this->basis()];
        if ($summary) {
            $fallback = !$first && $customers ? $this->customerCounts($customers, $filters)->first() : null;
            $result['summary'] = ['customer_count' => $customers ? (int) ($first->customers_total ?? $fallback->customer_count ?? 0) : null,
                'new_customer_count' => $customers ? (int) ($first->new_total ?? $fallback->new_customer_count ?? 0) : null,
                'open_opportunity_count' => $opportunities ? (clone $opportunities)->where('status', 'open')->count() : null,
                'expected_amounts' => $this->expected($opportunities), 'overdue_followup_count' => $canContact ? array_sum($overdue) : null,
                'money_summary' => $money['total'] ?? null];
        }
        return $result;
    }

    /** 默认页用窗口总数，只有越界空页需要回查总数。计算总数的输入已经按负责人或维度去重。 */
    private function windowPage(QueryBuilder $query, array $filters): LengthAwarePaginator
    {
        $perPage = (int) ($filters['per_page'] ?? 10);
        $page = (int) ($filters['page'] ?? 1);
        $rows = (clone $query)->selectRaw('COUNT(*) OVER () AS page_total')->forPage($page, $perPage)->get();
        $total = $rows->first()->page_total ?? ($page > 1 ? $query->getCountForPagination() : 0);
        return new LengthAwarePaginator($rows, (int) $total, $perPage, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
    }

    private function whereValues(Builder|QueryBuilder $query, string $field, array $values): Builder|QueryBuilder
    {
        return $query->where(function ($q) use ($field, $values) {
            $q->whereIn($field, array_values(array_filter($values, fn ($value) => $value !== null)));
            if (in_array(null, $values, true)) $q->orWhereNull($field);
        });
    }

    /** 销售总商机含所有状态，预计金额只统计进行中商机，某币种有未知金额则整组金额为 null。 */
    private function opportunityStats(QueryBuilder $query, string $field): array
    {
        $rows = $query->selectRaw("$field AS group_id, currency, COUNT(*) AS total,
            SUM(status = 'open') AS open_count, SUM(status = 'open' AND expected_amount IS NULL) AS unknown_count,
            SUM(IF(status = 'open', expected_amount, NULL)) AS amount")
            ->groupBy($field, 'currency')->orderBy('currency')->get();
        $result = [];
        foreach ($rows as $row) {
            $id = $row->group_id ?? '';
            $result[$id] ??= ['count' => 0, 'open' => 0, 'expected' => []];
            $result[$id]['count'] += (int) $row->total;
            $result[$id]['open'] += (int) $row->open_count;
            if ($row->open_count) $result[$id]['expected'][] = ['currency' => $row->currency,
                'amount' => $row->unknown_count ? null : $row->amount, 'unknown_count' => (int) $row->unknown_count];
        }
        return $result;
    }

    public function dimensions(object $actor, array $filters): array
    {
        if (!empty($filters['cross_sales'])) return $this->crossDimensions($actor, $filters);
        $dimension = $filters['dimension'] ?? 'industry';
        $members = $this->memberships($actor, $filters, $dimension);
        abort_unless($members, 403, '没有查看该客户统计的原模块权限。');
        $scalar = isset(self::CUSTOMER_FIELDS[$dimension]) && $dimension !== 'business_line';
        $unattributed = $this->withoutAttribution($filters);
        $eligible = $this->memberships($actor, $unattributed, $dimension);
        $orders = $this->scope->orders($actor, $filters);
        $opportunities = $this->scope->opportunities($actor, $filters)?->where('status', 'open');

        // 标量每个客户恰好一行，可以直接在客户表分组；多值维度仍由 memberships 按客户和分组去重。
        if ($scalar) {
            $field = self::CUSTOMER_FIELDS[$dimension];
            $groups = $this->scope->customers($actor, $filters)->toBase()
                ->selectRaw("NULLIF($field, '') AS dimension_value, COUNT(*) AS customer_count");
        } else {
            $groups = (clone $members)->selectRaw('dimension_value, COUNT(*) AS customer_count');
        }
        $groups->groupBy('dimension_value');
        if ($unattributed !== $filters) {
            // 按销售/部门过滤时，当期订单和商机的归属可能与客户当前归属不同，补回只有成交或商机的组。
            foreach ([$orders, $opportunities] as $source) {
                if (!$source) continue;
                $ids = (clone $source)->select('customer_id')->whereNotNull('customer_id')->distinct()->toBase();
                $groups->unionAll((clone $eligible)->whereIn('customer_id', $ids)->selectRaw('dimension_value, 0 AS customer_count')->distinct());
            }
            $groups = DB::query()->fromSub($groups, 'dimension_groups')->selectRaw('dimension_value, MAX(customer_count) AS customer_count')
                ->groupBy('dimension_value');
        }
        if ($scalar) $groups->selectRaw('SUM('.($unattributed === $filters ? 'COUNT(*)' : 'MAX(customer_count)').') OVER () AS customers_total');
        $page = $this->windowPage($groups->orderByRaw('dimension_value IS NULL')->orderBy('dimension_value'), $filters);
        // 总览的两张分布图只读客户数。先按完整明细相同的权限、归属及补组规则分页，
        // 再跳过逐单金额、商机和跨页总计，保证翻页与点击图表下钻仍对应同一组客户。
        $distributionOnly = !empty($filters['distribution_only']);
        $values = $page->getCollection()->pluck('dimension_value')->all();
        $customerTotal = $page->getCollection()->first()->customers_total ?? null;
        $stats = $money = [];
        if ($values && !$distributionOnly) {
            $matches = $this->dimensionMatches(clone $eligible, $values);
            if ($opportunities) {
                if ($dimension === 'customer_pool') {
                    // 客户可在多个池，但一笔商机只归其自身池或来源线索池，与下钻使用同一回退顺序。
                    $pool = $this->opportunityPool();
                    $rows = (clone $opportunities)->selectRaw("customer_id, status, currency, expected_amount, $pool AS dimension_value")->toBase();
                    $grouped = $this->dimensionMatches(DB::query()->fromSub($rows, 'pool_opportunities'), $values);
                    $stats = $this->opportunityStats(DB::query()->fromSub($grouped, 'pool_groups'), 'dashboard_group');
                } else {
                    $grouped = (clone $opportunities)->toBase()->joinSub(clone $matches, 'm', 'm.customer_id', '=', 'erp_crm_opportunities.customer_id');
                    $stats = $this->opportunityStats($grouped, 'dashboard_group');
                }
            }
            if ($orders && $this->scope->abilities($actor)['amounts']) {
                $groupsByCustomer = DB::query()->fromSub($matches, 'm')->select('customer_id AS member_customer_id');
                if ($scalar) $groupsByCustomer->selectRaw('JSON_ARRAY(dashboard_group) AS dashboard_groups');
                else $groupsByCustomer->selectRaw('JSON_ARRAYAGG(dashboard_group) AS dashboard_groups')->groupBy('customer_id');
                $pageOrders = (clone $orders)->joinSub($groupsByCustomer, 'g', 'g.member_customer_id', '=', 'erp_sales_orders.customer_id')
                    ->select(['erp_sales_orders.*', 'g.dashboard_groups']);
                $money = $this->orderAmounts->dashboardSummaries($pageOrders, $actor, array_keys($values), 'dashboard_groups');
            }
        }
        $page->through(function ($group, $key) use ($dimension, $opportunities, $stats, $money, $distributionOnly): array {
            $drilldown = ['kind' => 'dimension_customers', 'dimension' => $dimension, 'value' => $group->dimension_value,
                'value_is_null' => $group->dimension_value === null];
            $row = ['value' => $group->dimension_value, 'label' => $group->dimension_value ?? '未填写',
                'customer_count' => (int) $group->customer_count, 'drilldown' => $drilldown];
            if ($distributionOnly) return $row;
            return $row + ['money_summary' => $money[$key] ?? null,
                'open_opportunity_count' => $opportunities ? ($stats[$key]['open'] ?? 0) : null,
                'expected_amounts' => $opportunities ? ($stats[$key]['expected'] ?? []) : null,
                'opportunity_drilldown' => array_replace($drilldown, ['kind' => 'dimension_opportunities'])];
        });
        if ($distributionOnly) return $page->toArray();
        return $page->toArray() + ['summary' => $this->dimensionSummary($actor, $filters, $dimension, $members, $customerTotal),
            'abilities' => $this->scope->abilities($actor), 'metadata' => $this->basis() + ['dimension_attribution' => 'current_customer_attributes', 'multi_value_groups_are_not_additive' => true]];
    }

    /** 让 MySQL 按原字段的排序规则关联本页组号，避免 PHP 字符串比较漏掉大小写或重音等价的值。 */
    private function dimensionMatches(QueryBuilder $query, array $values): QueryBuilder
    {
        $case = 'CASE';
        foreach (array_keys($values) as $id) $case .= " WHEN dimension_value <=> ? THEN $id";
        return $this->whereValues($query, 'dimension_value', $values)->select('*')->selectRaw($case.' END AS dashboard_group', $values);
    }

    public function sources(object $actor, array $filters): array
    {
        return $this->dimensions($actor, array_replace($filters, ['dimension' => $filters['dimension'] ?? 'first_source']));
    }

    private function crossDimensions(object $actor, array $filters): array
    {
        $dimension = $filters['dimension'] ?? 'industry';
        $members = $this->memberships($actor, $filters, $dimension);
        abort_unless($members, 403, '没有查看该客户统计的原模块权限。');
        $columns = (clone $members)->select('dimension_value')->groupBy('dimension_value')->orderByRaw('dimension_value IS NULL')->orderBy('dimension_value')
            ->paginate((int) ($filters['dimension_per_page'] ?? 10), ['dimension_value'], 'dimension_page', (int) ($filters['dimension_page'] ?? 1));
        $page = $this->scope->salesIds($actor, $filters)->orderByRaw('sales_id IS NULL')->orderBy('sales_id')
            ->paginate((int) ($filters['per_page'] ?? 10), ['*'], 'page', (int) ($filters['page'] ?? 1));
        $ids = $page->getCollection()->pluck('sales_id');
        $names = $this->users->many($ids->all());
        $pageMembers = (clone $members)->where(function ($q) use ($ids): void {
            $q->whereIn('sales_id', $ids->filter(fn ($id) => $id !== null)->all());
            if ($ids->contains(null)) $q->orWhereNull('sales_id');
        });
        $totals = (clone $pageMembers)->select('sales_id')->selectRaw('COUNT(DISTINCT customer_id) AS total')->groupBy('sales_id')->get()->keyBy(fn ($row) => $row->sales_id ?? '');
        $values = $columns->getCollection()->pluck('dimension_value');
        $cells = $pageMembers->where(function ($q) use ($values): void {
            $q->whereIn('dimension_value', $values->filter(fn ($value) => $value !== null)->all());
            if ($values->contains(null)) $q->orWhereNull('dimension_value');
        })->select(['sales_id', 'dimension_value'])->selectRaw('COUNT(DISTINCT customer_id) AS total')->groupBy('sales_id', 'dimension_value')->get();
        $counts = [];
        foreach ($cells as $cell) $counts[$cell->sales_id ?? ''][json_encode($cell->dimension_value)] = (int) $cell->total;
        $columnRows = $values->map(fn ($value) => ['value' => $value, 'label' => $value ?? '未填写'])->all();
        $page->through(function ($person) use ($dimension, $columnRows, $names, $totals, $counts): array {
            $id = $person->sales_id === null ? null : (int) $person->sales_id;
            $sales = $id === null ? ['sales_user_unassigned' => true] : ['sales_user_legacy_id' => $id];
            return ['sales_user_legacy_id' => $id, 'sales_user_name' => $names[$id]['display_name'] ?? null,
                'customer_count' => (int) ($totals[$id ?? '']->total ?? 0),
                'drilldown' => ['kind' => 'dimension_all_customers', 'dimension' => $dimension] + $sales,
                'cells' => array_map(fn ($column) => $column + ['customer_count' => $counts[$id ?? ''][json_encode($column['value'])] ?? 0,
                    'drilldown' => ['kind' => 'dimension_customers', 'dimension' => $dimension, 'value' => $column['value'],
                        'value_is_null' => $column['value'] === null, 'cross_sales' => true] + $sales], $columnRows)];
        });
        return $page->toArray() + ['columns' => $columnRows, 'dimension_pagination' => [
            'current_page' => $columns->currentPage(), 'per_page' => $columns->perPage(), 'total' => $columns->total(), 'last_page' => $columns->lastPage()],
            'summary' => $this->dimensionSummary($actor, $filters, $dimension, $members),
            'abilities' => $this->scope->abilities($actor), 'metadata' => $this->basis() + ['multi_value_groups_are_not_additive' => true]];
    }

    public function income(object $actor, array $filters): array
    {
        return $this->salesPage($actor, $filters, true);
    }

    public function orders(object $actor, array $filters): array
    {
        $query = $this->scope->orders($actor, $filters);
        abort_unless($query, 403, '没有查看销售订单的权限。');
        if (!empty($filters['customer_id'])) {
            $customers = $this->scope->customers($actor, $this->withoutAttribution($filters));
            abort_unless($customers && $customers->whereKey($filters['customer_id'])->exists(), 403, '没有查看该客户的权限。');
            $query->where('customer_id', $filters['customer_id']);
        }
        if ($keyword = trim((string) ($filters['keyword'] ?? ''))) $query->where(fn ($q) => $q->where('sales_order_no', 'like', "%{$keyword}%")->orWhere('customer_name', 'like', "%{$keyword}%"));
        return $this->orderAmounts->scopedOrders($query, $filters, $actor) + ['metadata' => $this->basis()];
    }

    public function drilldown(object $actor, array $filters): array
    {
        $kind = $filters['kind'];
        if (app(CrmDashboardPipelineService::class)->handles($kind)) {
            $page = app(CrmDashboardPipelineService::class)->drilldown($actor, $filters);
            return is_array($page) ? $page : $page->toArray();
        }
        if ($kind === 'orders') return $this->orders($actor, $filters);
        if (in_array($kind, ['dimension_all_customers', 'dimension_all_opportunities', 'dimension_all_orders'], true)) {
            abort_unless(isset($filters['dimension']), 422, '请选择有效的统计维度。');
            $members = $this->memberships($actor, $kind === 'dimension_all_customers' ? $filters : $this->withoutAttribution($filters), $filters['dimension']);
            abort_unless($members, 403, '没有查看该客户统计的原模块权限。');
            if ($kind === 'dimension_all_orders') {
                $query = $this->scope->orders($actor, $filters);
                abort_unless($query, 403, '没有查看销售订单的权限。');
                return $this->orderAmounts->scopedOrders($query->whereIn('customer_id', $members->select('customer_id')), $filters, $actor) + ['metadata' => $this->basis()];
            }
            $query = $kind === 'dimension_all_opportunities'
                ? $this->scope->opportunities($actor, $filters)?->where('status', 'open')->whereIn('customer_id', $members->select('customer_id'))
                : $this->scope->customers($actor, $filters)->whereIn('id', $members->select('customer_id'));
        } elseif (in_array($kind, ['dimension_customers', 'dimension_orders', 'dimension_opportunities'], true)) {
            abort_unless(isset($filters['dimension']) && (array_key_exists('value', $filters) || !empty($filters['value_is_null'])), 422, '请选择有效的统计分组。');
            $value = !empty($filters['value_is_null']) ? null : $filters['value'];
            $members = $this->memberships($actor, $filters, $filters['dimension']);
            abort_unless($members, 403, '没有查看该客户统计的原模块权限。');
            $matched = $this->matchValue($members, $value);
            $available = $this->memberships($actor, $this->withoutAttribution($filters), $filters['dimension']);
            if (!$available || !$this->matchValue($available, $value)->exists()) throw ValidationException::withMessages(['value' => '该分组不存在或已不在当前可见范围内。']);
            if ($kind === 'dimension_orders') {
                $query = $this->dimensionOrders($actor, $filters, $filters['dimension'], $value);
                abort_unless($query, 403, '没有查看销售订单的权限。');
                return $this->orderAmounts->scopedOrders($query, $filters, $actor) + ['metadata' => $this->basis()];
            }
            if ($kind === 'dimension_opportunities') {
                $query = $this->dimensionOpportunities($actor, $filters, $filters['dimension'], $value);
            } else {
                $query = $this->scope->customers($actor, $filters)->whereIn('id', $matched->select('customer_id'));
            }
        } elseif ($kind === 'followup_records') {
            $query = $this->scope->followups($actor, $filters);
            if ($query) $query = $this->scope->period($query, $filters, 'contacted_at')->orderByDesc($query->qualifyColumn('created_at'));
        } else {
            abort_unless(in_array($kind, ['customers', 'new_customers', 'first_contacts', 'won_customers', 'contacted_customers', 'opportunities', 'open_opportunities'], true), 422, '统计名单类型无效。');
            $query = $this->metricQuery($actor, $filters, $kind);
        }
        abort_unless($query, 403, '没有查看该名单的原模块权限。');
        if ($keyword = trim((string) ($filters['keyword'] ?? ''))) {
            $field = $kind === 'followup_records' ? 'content' : ($query->getModel() instanceof SalesCustomer ? 'customer_name' : 'name');
            $query->where($field, 'like', "%{$keyword}%");
        }
        $page = $query->orderByDesc($query->qualifyColumn('id'))->paginate((int) ($filters['per_page'] ?? 10));
        $page->through(function ($item) use ($actor, $kind): array {
            if ($item instanceof SalesCustomer) return $item->only(['id', 'customer_code', 'customer_name', 'owner_name', 'owner_legacy_id', 'industry', 'purchasing_power', 'customer_grade', 'first_contact_at', 'last_contact_at', 'next_contact_at', 'province', 'city', 'district'])
                + ['target_type' => 'customer', 'target_id' => $item->id, 'allowed' => $this->customers->abilities($item, $actor)];
            if ($kind === 'followup_records') return $this->followups->present($item, $actor) + ['target_type' => $item->subject_type, 'target_id' => $item->subject_id, 'allowed' => ['view' => true]];
            return $this->opportunities->present($item, $actor) + ['target_type' => 'opportunity', 'target_id' => $item->id, 'allowed' => $this->opportunities->abilities($item, $actor)];
        });
        return $page->toArray() + ['metadata' => $this->basis()];
    }

    private function metricQuery(object $actor, array $filters, string $kind): ?Builder
    {
        if (in_array($kind, ['opportunities', 'open_opportunities'], true)) {
            $query = $this->scope->opportunities($actor, $filters);
            return $kind === 'open_opportunities' ? $query?->where('status', 'open') : $query;
        }
        $query = $this->scope->customers($actor, $filters);
        if (!$query) return null;
        if ($kind === 'new_customers') return $this->scope->period($query, $filters, 'created_at');
        if ($kind === 'first_contacts') return $this->scope->period($query, array_replace($filters,
            ['date_from' => today()->subDays(6)->toDateString(), 'date_to' => today()->toDateString()]), 'first_contact_at');
        if ($kind === 'won_customers') {
            $orders = $this->scope->orders($actor, $filters);
            return $orders ? $query->whereIn('id', $orders->select('customer_id')->whereNotNull('customer_id')) : null;
        }
        if ($kind === 'contacted_customers') {
            $followups = $this->scope->followups($actor, $filters);
            return $followups ? $query->whereIn('id', $this->scope->period($followups, $filters, 'contacted_at')->select('customer_id')->whereNotNull('customer_id')) : null;
        }
        return $query;
    }

    private function memberships(object $actor, array $filters, string $dimension): ?QueryBuilder
    {
        abort_unless(isset(self::DIMENSIONS[$dimension]), 422, '统计维度无效。');
        $customers = $this->scope->customers($actor, $filters);
        if (!$customers) return null;
        if ($dimension === 'customer_pool') return $this->poolMemberships($actor, $filters, $customers);
        $field = self::CUSTOMER_FIELDS[$dimension] ?? null;
        if ($field && $dimension !== 'business_line') {
            $rows = $customers->toBase()->selectRaw("id AS customer_id, owner_legacy_id AS sales_id, NULLIF($field, '') AS dimension_value");
            return DB::query()->fromSub($rows, 'dimension_members');
        }
        $customerFields = ['id', 'owner_legacy_id'];
        if ($field) $customerFields[] = $field;
        $query = DB::query()->fromSub($customers->select($customerFields)->toBase(), 'c');
        $source = 'c';
        if (!$field) {
            $field = self::LEAD_FIELDS[$dimension];
            $leads = $this->scope->leads($actor, $this->withoutAttribution($filters));
            if (!$leads) return null;
            if ($dimension === 'custom_tag') $leads->where('created_by_legacy_id', $actor->legacy_id);
            $query->joinSub($leads->select(['customer_id', $field])->toBase(), 'l', 'l.customer_id', '=', 'c.id');
            $source = 'l';
        }
        if (in_array($dimension, ['business_line', 'customer_tag', 'custom_tag'], true)) {
            $column = "$source.$field";
            $json = "JSON_TABLE(IF(JSON_TYPE($column) = 'ARRAY', $column, JSON_ARRAY()), '$[*]' COLUMNS (dimension_value VARCHAR(250) PATH '$')) AS dimension_values";
            $query->leftJoin(DB::raw($json), DB::raw('1'), '=', DB::raw('1'));
            $value = 'dimension_values.dimension_value';
        } else $value = "$source.$field";
        return DB::query()->fromSub($query->selectRaw("c.id AS customer_id, c.owner_legacy_id AS sales_id, NULLIF($value, '') AS dimension_value")->distinct(), 'dimension_members');
    }

    private function opportunityPool(): string
    {
        $pools = app(CrmCustomerPoolService::class);
        return 'COALESCE('.$pools->sqlName('erp_crm_opportunities.customer_pool').', (SELECT '.$pools->sqlName('l.customer_pool').' FROM erp_crm_leads l WHERE l.id = erp_crm_opportunities.source_lead_id))';
    }

    private function dimensionOrders(object $actor, array $filters, string $dimension, mixed $value): ?Builder
    {
        $orders = $this->scope->orders($actor, $filters);
        $members = $this->memberships($actor, $this->withoutAttribution($filters), $dimension);
        return $orders && $members ? $orders->whereIn('customer_id', $this->matchValue($members, $value)->select('customer_id')) : null;
    }

    private function dimensionOpportunities(object $actor, array $filters, string $dimension, mixed $value): ?Builder
    {
        $opportunities = $this->scope->opportunities($actor, $filters);
        if ($dimension === 'customer_pool' && $opportunities) {
            $pool = $this->opportunityPool();
            $opportunities->where('status', 'open');
            return $value === null ? $opportunities->whereRaw("($pool) IS NULL") : $opportunities->whereRaw("($pool) = ?", [$value]);
        }
        $members = $this->memberships($actor, $this->withoutAttribution($filters), $dimension);
        return $opportunities && $members ? $opportunities->where('status', 'open')->whereIn('customer_id', $this->matchValue($members, $value)->select('customer_id')) : null;
    }

    private function poolMemberships(object $actor, array $filters, Builder $customers): QueryBuilder
    {
        $parts = [(clone $customers)->whereNotNull('customer_pool')->where('customer_pool', '!=', '')->selectRaw('id as customer_id, customer_pool as raw_pool')->toBase()];
        $sources = $this->withoutAttribution($filters);
        $leads = $this->scope->leads($actor, $sources);
        if ($leads) $parts[] = $leads->where('status', '!=', 'converted')->whereNotNull('customer_pool')->where('customer_pool', '!=', '')->selectRaw('customer_id, customer_pool as raw_pool')->toBase();
        $opps = $this->scope->opportunities($actor, $sources);
        if ($opps) {
            $rawPool = "COALESCE(NULLIF(customer_pool, ''), (SELECT l.customer_pool FROM erp_crm_leads l WHERE l.id = erp_crm_opportunities.source_lead_id))";
            $parts[] = $opps->where('status', 'open')->whereRaw("NULLIF(($rawPool), '') IS NOT NULL")->selectRaw("customer_id, $rawPool as raw_pool")->toBase();
        }
        $union = array_shift($parts);
        foreach ($parts as $part) $union->unionAll($part);
        $pool = app(CrmCustomerPoolService::class)->sqlName('p.raw_pool');
        $rows = DB::query()->fromSub($customers->select(['id', 'owner_legacy_id'])->toBase(), 'c')
            ->leftJoinSub($union, 'p', 'p.customer_id', '=', 'c.id')
            ->selectRaw("c.id as customer_id, c.owner_legacy_id as sales_id, $pool as dimension_value")->distinct();
        return DB::query()->fromSub($rows, 'dimension_members');
    }

    private function dimensionSummary(object $actor, array $filters, string $dimension, QueryBuilder $members, ?int $customerTotal = null): array
    {
        $eligible = $this->memberships($actor, $this->withoutAttribution($filters), $dimension);
        $orders = $this->scope->orders($actor, $filters);
        $opportunities = $this->scope->opportunities($actor, $filters);
        if ($orders && $eligible) $orders->whereIn('customer_id', (clone $eligible)->select('customer_id'));
        if ($opportunities && $eligible) $opportunities->whereIn('customer_id', (clone $eligible)->select('customer_id'));
        return ['customer_count' => $customerTotal ?? (clone $members)->distinct()->count('customer_id'),
            'open_opportunity_count' => $opportunities ? (clone $opportunities)->where('status', 'open')->count() : null,
            'expected_amounts' => $this->expected($opportunities),
            'drilldowns' => ['customers' => ['kind' => 'dimension_all_customers', 'dimension' => $dimension],
                'opportunities' => ['kind' => 'dimension_all_opportunities', 'dimension' => $dimension],
                'orders' => ['kind' => 'dimension_all_orders', 'dimension' => $dimension]],
            'money_summary' => $orders ? $this->orderAmounts->summaryForQuery($orders, $actor) : null];
    }

    private function matchValue(QueryBuilder $query, mixed $value): QueryBuilder
    {
        return $value === null ? $query->whereNull('dimension_value') : $query->where('dimension_value', $value);
    }

    private function expected(?Builder $query): ?array
    {
        if (!$query) return null;
        return (clone $query)->where('status', 'open')->select('currency')
            ->selectRaw('CASE WHEN COUNT(*) = COUNT(expected_amount) THEN SUM(expected_amount) ELSE NULL END AS amount, SUM(expected_amount IS NULL) AS unknown_count')
            ->groupBy('currency')->orderBy('currency')->get()->map(fn ($row) => ['currency' => $row->currency, 'amount' => $row->amount, 'unknown_count' => (int) $row->unknown_count])->all();
    }

    private function withoutAttribution(array $filters): array
    {
        unset($filters['department_legacy_id'], $filters['group_legacy_id'], $filters['sales_user_legacy_id'], $filters['sales_user_unassigned']);
        return $filters;
    }

    private function basis(): array
    {
        return ['amount_basis' => 'current_facts_for_orders_selected_by_order_date', 'amount_as_of' => now()->toIso8601String(),
            'amount_observed_on' => today()->toDateString(),
            'historical_snapshot' => false, 'customer_attribution' => 'current_owner', 'opportunity_attribution' => 'current_owner',
            'order_attribution' => 'original_sales_user_and_department', 'business_line_basis' => 'orders_via_visible_linked_opportunities',
            'structure_basis' => 'current_facts', 'period_basis' => 'new_customers_first_contacts_actual_contacts_and_order_date'];
    }
}
