<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\CrmFollowup;
use App\Models\Erp\CrmLead;
use App\Models\Erp\CrmOpportunity;
use App\Models\Erp\SalesCustomer;
use App\Models\Erp\SalesOrder;
use App\Services\Erp\AuthContextService;
use App\Services\Erp\SalesOrderVisibilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 看板只收窄原模块范围；当前客户、商机和历史订单各用自己的归属。 */
final class CrmDashboardScopeService
{
    private array $abilityCache = [];
    private array $departmentCache = [];
    private array $businessDepartments = [];
    public function __construct(
        private readonly CrmCustomerAccessService $access,
        private readonly CrmLeadApplicationService $leadAccess,
        private readonly CrmOpportunityApplicationService $opportunityAccess,
        private readonly SalesOrderVisibilityService $orderAccess,
        private readonly CrmOrderAmountService $amounts,
        private readonly AuthContextService $auth,
        private readonly CrmAssignmentAccessService $assignments,
    ) {}

    public function abilities(object $actor): array
    {
        if (isset($this->abilityCache[$actor->legacy_id])) return $this->abilityCache[$actor->legacy_id];
        $orders = $this->access->can($actor, 'sales_order.view');
        return $this->abilityCache[$actor->legacy_id] = ['customers' => $this->access->can($actor, 'sales.customer'),
            'leads' => $this->access->can($actor, 'crm.lead.view'),
            'opportunities' => $this->access->can($actor, 'crm.opportunity.view'),
            'orders' => $orders, 'amounts' => $orders && $this->access->can($actor, 'sales_order.amount.view')];
    }

    public function customers(object $actor, array $filters = []): ?Builder
    {
        if (!$this->abilities($actor)['customers']) return null;
        $query = SalesCustomer::query();
        $this->access->applyVisible($query, $actor);
        $this->attribution($query, $filters, 'owner_legacy_id', 'owner_department_legacy_id');
        if (filled($filters['business_line'] ?? null)) $query->whereJsonContains('business_lines', $filters['business_line']);
        return $query;
    }

    public function leads(object $actor, array $filters = []): ?Builder
    {
        if (!$this->abilities($actor)['leads']) return null;
        $query = CrmLead::query();
        $this->leadAccess->applyVisible($query, $actor);
        $this->attribution($query, $filters, 'owner_legacy_id', 'department_legacy_id');
        if (filled($filters['business_line'] ?? null)) $query->whereJsonContains('customer_business_lines', $filters['business_line']);
        if (!empty($filters['currency'])) $query->where('currency', $filters['currency']);
        return $query;
    }

    public function opportunities(object $actor, array $filters = []): ?Builder
    {
        if (!$this->abilities($actor)['opportunities']) return null;
        $query = CrmOpportunity::query();
        $this->opportunityAccess->applyVisible($query, $actor);
        $this->attribution($query, $filters, 'owner_legacy_id', 'department_legacy_id');
        if (filled($filters['business_line'] ?? null)) $query->where('business_line', $filters['business_line']);
        if (!empty($filters['currency'])) $query->where('currency', $filters['currency']);
        return $query;
    }

    public function orders(object $actor, array $filters = []): ?Builder
    {
        if (!$this->abilities($actor)['orders']) return null;
        $query = SalesOrder::query();
        $this->orderAccess->apply($query, $actor, true);
        $this->amounts->applyEffective($query);
        $this->attribution($query, $filters, 'sales_user_legacy_id', 'sales_department_id');
        if (!empty($filters['currency'])) $query->where('currency', $filters['currency']);
        if (filled($filters['business_line'] ?? null)) {
            // 订单没有业务线快照，只取原权限下可见的关联商机，不猜客户当前业务线。
            $opportunities = $this->opportunities($actor, ['business_line' => $filters['business_line']]);
            $opportunities ? $query->whereIn('id', DB::table('erp_crm_opportunity_orders')->select('order_id')
                ->whereIn('opportunity_id', $opportunities->select('erp_crm_opportunities.id'))) : $query->whereRaw('1 = 0');
        }
        return $this->period($query, $filters, 'order_date');
    }

    public function followups(object $actor, array $filters = []): ?Builder
    {
        $subjectFilters = $filters;
        if (!empty($filters['contact_operator'])) unset($subjectFilters['sales_user_legacy_id'], $subjectFilters['sales_user_unassigned']);
        $customers = $this->customers($actor, $subjectFilters);
        $leads = $this->leads($actor, $subjectFilters);
        $opportunities = $this->opportunities($actor, $subjectFilters);
        if (!$customers && !$leads && !$opportunities) return null;
        $query = CrmFollowup::query()->where(function ($visible) use ($customers, $leads, $opportunities): void {
            $visible->whereRaw('1 = 0');
            if ($customers) $visible->orWhere(fn ($q) => $q->where('subject_type', 'customer')->whereIn('subject_id', $customers->select('erp_sales_customers.id')));
            if ($leads) $visible->orWhere(fn ($q) => $q->where('subject_type', 'lead')->whereIn('subject_id', $leads->select('erp_crm_leads.id')));
            if ($opportunities) $visible->orWhere(fn ($q) => $q->where('subject_type', 'opportunity')->whereIn('subject_id', $opportunities->select('erp_crm_opportunities.id')));
        });
        if (!empty($filters['contact_operator'])) {
            if (!empty($filters['sales_user_unassigned'])) $query->whereNull('operator_legacy_id');
            elseif (!empty($filters['sales_user_legacy_id'])) $query->where('operator_legacy_id', $filters['sales_user_legacy_id']);
        }
        return $query;
    }

    public function period(Builder $query, array $filters, string $column): Builder
    {
        $query = clone $query;
        $column = $query->qualifyColumn($column);
        if (!empty($filters['date_from'])) $query->where($column, '>=', $filters['date_from']);
        if (!empty($filters['date_to'])) $query->where($column, '<', Carbon::parse($filters['date_to'])->addDay()->toDateString());
        return $query;
    }

    public function departmentIds(int $id): array
    {
        if (isset($this->departmentCache[$id])) return $this->departmentCache[$id];
        $rows = DB::table('erp_departments')->get(['legacy_id', 'parent_legacy_id']);
        $ids = [$id];
        do {
            $before = count($ids);
            foreach ($rows as $row) if (in_array((int) $row->parent_legacy_id, $ids, true)) $ids[] = (int) $row->legacy_id;
            $ids = array_values(array_unique($ids));
        } while (count($ids) !== $before);
        return $this->departmentCache[$id] = $ids;
    }

    /** 业务线候选与筛选校验共用部门范围，历史值仍须有可见记录。 */
    public function assertFilters(object $actor, array $filters): void
    {
        foreach (['department_legacy_id', 'group_legacy_id'] as $field) {
            if (empty($filters[$field])) continue;
            $id = (int) $filters[$field];
            if (!DB::table('erp_departments')->where('legacy_id', $id)->whereNull('deleted_at')->where('status', 'normal')->exists()) {
                throw ValidationException::withMessages([$field => '部门或小组不存在。']);
            }
            if ($field === 'group_legacy_id' && !empty($filters['department_legacy_id'])
                && !in_array($id, $this->departmentIds((int) $filters['department_legacy_id']), true)) {
                throw ValidationException::withMessages([$field => '所选小组不属于该部门。']);
            }
            if ($this->auth->dataScope($actor) !== 'all') {
                $visible = $this->visibleDepartments($actor);
                abort_unless(in_array($id, $visible, true), 403, '所选部门或小组不在可见范围内。');
            }
        }
        if (!empty($filters['sales_user_legacy_id'])) {
            if (!empty($filters['sales_user_unassigned'])) throw ValidationException::withMessages(['sales_user_unassigned' => '不能同时选择销售人员和未归属销售。']);
            $id = (int) $filters['sales_user_legacy_id'];
            if (!DB::table('erp_legacy_admin_users')->where('legacy_id', $id)->exists()) throw ValidationException::withMessages(['sales_user_legacy_id' => '销售人员不存在。']);
            abort_unless($this->salesIds($actor)->where('sales_id', $id)->exists(), 403, '所选销售人员不在可见范围内。');
        }
        if (filled($filters['business_line'] ?? null) && !CrmBusinessLineOptions::enabledForDepartments($this->actorBusinessDepartmentIds($actor))
            ->where('name', $filters['business_line'])->exists()) {
            $line = $filters['business_line'];
            $customers = $this->customers($actor);
            $leads = $this->leads($actor);
            $opportunities = $this->opportunities($actor);
            $exists = ($customers && $customers->whereJsonContains('business_lines', $line)->exists())
                || ($leads && $leads->whereJsonContains('customer_business_lines', $line)->exists())
                || ($opportunities && $opportunities->where('business_line', $line)->exists());
            if (!$exists) throw ValidationException::withMessages(['business_line' => '所选业务线不存在或已不在当前可见范围内。']);
        }
        // 新启用币种可能尚无单据。停用或未登记的历史币种仍须从本人可见的业务记录取得。
        if (!empty($filters['currency']) && !in_array($filters['currency'], CrmCurrencyService::options()['currencies'], true)) {
            $exists = false;
            foreach ([$this->orders($actor), $this->opportunities($actor), $this->leads($actor)] as $query) {
                if ($query && $query->where('currency', $filters['currency'])->exists()) { $exists = true; break; }
            }
            if (!$exists) throw ValidationException::withMessages(['currency' => '所选币种不存在或已不在当前可见范围内。']);
        }
    }

    /**
     * 部门与币种取所有可见记录。只有历史业务线受所选币种限制（客户没有币种）。
     * 合并投影后每张业务表只扫描一次；树状展示补出的祖先不参与业务线授权。
     */
    public function metadataOptions(object $actor, array $filters): array
    {
        $all = $this->auth->dataScope($actor) === 'all';
        $departments = $currencies = $history = [];
        foreach ([
            [$this->orders($actor), 'sales_department_id', null],
            [$this->opportunities($actor), 'department_legacy_id', 'business_line'],
            [$this->leads($actor), 'department_legacy_id', 'customer_business_lines'],
            [$this->customers($actor), 'owner_department_legacy_id', 'business_lines'],
        ] as [$query, $department, $field]) {
            if (!$query) continue;
            $hasCurrency = $field !== 'business_lines';
            $query->select([]);
            if (!$all) $query->addSelect("$department AS department_id");
            if ($hasCurrency) $query->addSelect('currency');
            if ($field) {
                $valid = $field === 'business_line' ? "$field IS NOT NULL" : "JSON_LENGTH($field) > 0";
                $currency = $hasCurrency && !empty($filters['currency']);
                if ($currency) $valid .= ' AND currency = ?';
                if ($all && !$hasCurrency) $query->whereRaw($valid);
                $query->selectRaw("IF($valid, CAST($field AS BINARY), NULL) AS line_value", $currency ? [$filters['currency']] : []);
            }
            foreach ($query->distinct()->toBase()->get() as $row) {
                if (!$all && $row->department_id) $departments[] = (int) $row->department_id;
                if ($hasCurrency) $currencies[] = $row->currency;
                if (!isset($row->line_value)) continue;
                $names = $field === 'business_line' ? [$row->line_value] : json_decode($row->line_value);
                if (is_array($names)) array_push($history, ...$names);
            }
        }
        $id = (int) $actor->legacy_id;
        $this->businessDepartments[$id] = $all ? null : CrmDepartmentScope::activeForUser($id, array_unique($departments));
        return ['currencies' => array_values(array_unique($currencies)),
            'business_lines' => CrmBusinessLineOptions::withHistory($history, $this->businessDepartments[$id])];
    }

    public function salesIds(object $actor, array $filters = [], bool $includeCustomers = true): \Illuminate\Database\Query\Builder
    {
        $parts = [];
        foreach ([[$includeCustomers ? $this->customers($actor, $filters) : null, 'owner_legacy_id'], [$this->leads($actor, $filters), 'owner_legacy_id'],
            [$this->opportunities($actor, $filters), 'owner_legacy_id'], [$this->orders($actor, $filters), 'sales_user_legacy_id']] as [$query, $field]) {
            if (!$query) continue;
            // 带可见范围、币种等条件时按负责人单列索引顺序去重会对每条记录随机回表。
            $column = $query->qualifyColumn($field);
            if ($query->getQuery()->wheres) $column = "CAST($column AS UNSIGNED)";
            $parts[] = $query->selectRaw($column.' AS sales_id')->distinct()->toBase();
        }
        $users = DB::table('erp_legacy_admin_users as u')->selectRaw('u.legacy_id AS sales_id')
            ->whereNull('u.deleted_at')->whereIn(DB::raw('LOWER(TRIM(u.status))'), ['normal', 'active'])
            ->whereExists(fn ($staff) => $staff->from('erp_business_staff as s')->whereColumn('s.user_legacy_id', 'u.legacy_id')
                ->where('s.staff_type', 'sales')->where('s.status', 'enabled')
                ->where(fn ($q) => $q->whereNull('s.effective_from')->orWhere('s.effective_from', '<=', today()->toDateString()))
                ->where(fn ($q) => $q->whereNull('s.effective_to')->orWhere('s.effective_to', '>=', today()->toDateString())));
        if ($this->auth->dataScope($actor) !== 'all') $users->whereIn('u.legacy_id', $this->auth->dataScope($actor) === 'department'
            ? $this->auth->departmentUserIds($actor) : [(int) $actor->legacy_id]);
        if (!empty($filters['sales_user_legacy_id'])) $users->where('u.legacy_id', $filters['sales_user_legacy_id']);
        if (!empty($filters['sales_user_unassigned'])) $users->whereRaw('1 = 0');
        foreach (['department_legacy_id', 'group_legacy_id'] as $field) if (!empty($filters[$field])) {
            $ids = $this->departmentIds((int) $filters[$field]);
            $users->whereExists(fn ($s) => $s->from('erp_business_staff as filter_staff')->whereColumn('filter_staff.user_legacy_id', 'u.legacy_id')
                ->where('filter_staff.staff_type', 'sales')->whereIn('filter_staff.department_legacy_id', $ids));
        }
        $parts[] = $users;
        $union = array_shift($parts);
        foreach ($parts as $part) $union->union($part);
        // 各来源先压缩为少量负责人，UNION 已跨来源去重，保留一个未归属的 NULL 组。
        return DB::query()->fromSub($union, 'dashboard_sales')->select('sales_id');
    }

    /** null 表示全公司，空数组表示没有有效业务部门。展示用祖先不能引入额外的推进模板。 */
    public function actorBusinessDepartmentIds(object $actor): ?array
    {
        $userId = (int) $actor->legacy_id;
        if (array_key_exists($userId, $this->businessDepartments)) return $this->businessDepartments[$userId];
        if ($this->auth->dataScope($actor) === 'all') return $this->businessDepartments[$userId] = null;

        $ids = [];
        foreach ([[$this->customers($actor), 'owner_department_legacy_id'], [$this->leads($actor), 'department_legacy_id'],
            [$this->opportunities($actor), 'department_legacy_id'], [$this->orders($actor), 'sales_department_id']] as [$query, $field]) {
            if ($query) $ids = array_merge($ids, $query->selectRaw("CAST($field AS UNSIGNED) AS department_id")->distinct()->toBase()->pluck('department_id')->all());
        }
        return $this->businessDepartments[$userId] = CrmDepartmentScope::activeForUser($userId, array_unique(array_filter($ids)));
    }

    public function visibleDepartments(object $actor): array
    {
        $ids = $this->actorBusinessDepartmentIds($actor);
        if ($ids === null) {
            return DB::table('erp_departments')
                ->whereNull('deleted_at')
                ->where('status', 'normal')
                ->orderBy('legacy_id')
                ->pluck('legacy_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }
        // 跨部门运营在首条线索录入前也要能筛选授权部门。只补部门选项，不改变业务线、
        // 默认漏斗模板和各模块的数据范围。渠道受限时仍仅按可见记录补充部门。
        if ($this->abilities($actor)['leads'] && $this->access->can($actor, 'crm.lead.assign')) {
            $grant = $this->assignments->activeGrant($actor);
            if ($grant && !$grant->channels && in_array('assign', $grant->actions, true)
                && $this->assignments->activeAccount((int) $actor->legacy_id)) {
                $ids = array_values(array_unique([...$ids, ...$this->assignments->expandDepartments($grant->department_ids)]));
            }
        }
        $rows = DB::table('erp_departments')
            ->whereNull('deleted_at')
            ->where('status', 'normal')
            ->get(['legacy_id', 'parent_legacy_id']);
        $activeIds = $rows->pluck('legacy_id')->map(fn ($id) => (int) $id)->all();
        // 祖先只作为层级筛选入口，结果仍与每种对象的原权限相交；已停用或软删除部门不再暴露到筛选项。
        do {
            $before = count($ids);
            foreach ($rows as $row) {
                if (in_array((int) $row->legacy_id, $ids, true) && $row->parent_legacy_id && in_array((int) $row->parent_legacy_id, $activeIds, true)) {
                    $ids[] = (int) $row->parent_legacy_id;
                }
            }
            $ids = array_values(array_unique($ids));
        } while (count($ids) !== $before);
        return $ids;
    }

    private function attribution(Builder $query, array $filters, string $owner, string $department): void
    {
        if (!empty($filters['sales_user_unassigned'])) $query->whereNull($owner);
        elseif (!empty($filters['sales_user_legacy_id'])) $query->where($owner, (int) $filters['sales_user_legacy_id']);
        foreach (['department_legacy_id', 'group_legacy_id'] as $field) if (!empty($filters[$field])) {
            $query->whereIn($department, $this->departmentIds((int) $filters[$field]));
        }
    }
}
