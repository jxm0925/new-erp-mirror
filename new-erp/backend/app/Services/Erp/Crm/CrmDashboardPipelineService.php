<?php

namespace App\Services\Erp\Crm;

use App\Models\Erp\CrmLead;
use App\Models\Erp\CrmOpportunity;
use App\Models\Erp\SalesCustomer;
use App\Models\Erp\SalesOrder;
use App\Services\Erp\SalesOrderVisibilityService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** 看板只读取真实阶段和计划事实；工作台的本人待办及正式办理入口保持独立。 */
final class CrmDashboardPipelineService
{
    public const FUNNEL = ['recorded' => '线索录入', 'contacted' => '初步跟进', 'confirmed' => '需求确认',
        'proposal' => '方案推进', 'negotiation' => '谈判确认', 'won' => '确认成交'];
    private ?array $funnelCatalog = null;
    private ?array $salesDepartments = null;
    private array $businessTemplates = [];
    private const KINDS = ['pipeline_stage', 'pipeline_stalled', 'pipeline_overdue_followup', 'pipeline_overdue_close',
        'pipeline_active', 'pipeline_lost', 'pipeline_won', 'pipeline_unknown_stage_age', 'cohort_stage', 'cohort_conversion',
        'contact_due', 'contact_completed', 'contact_overdue', 'contact_due_soon', 'contact_pending_accept',
        'contact_uncontacted', 'contact_unverified', 'contact_unknown_history', 'contact_sales', 'contact_records'];

    public function __construct(
        private readonly CrmDashboardScopeService $scope,
        private readonly CrmLeadApplicationService $leads,
        private readonly CrmOpportunityApplicationService $opportunities,
        private readonly CrmCustomerAccessService $customers,
        private readonly SalesOrderVisibilityService $orderVisibility,
        private readonly CrmStageTemplateService $templates,
    ) {}

    public function handles(string $kind): bool { return in_array($kind, self::KINDS, true); }

    public function pipeline(object $actor, array $filters): array
    {
        $base = $this->scope->opportunities($actor, $filters);
        [$stages, $dwell] = $this->currentStages($actor, $base, $filters);
        $summary = [];
        foreach (['active', 'stalled', 'overdue_followup', 'overdue_close', 'lost', 'won', 'unknown_stage_age'] as $key) {
            $kind = 'pipeline_'.$key;
            $summary[$key] = $this->metric($base ? $this->opportunityQuery($actor, $base, $kind, $filters)->count() : null, $kind);
        }
        $lost = $base ? $this->opportunityQuery($actor, $base, 'pipeline_lost', $filters)->selectRaw("NULLIF(TRIM(lost_reason), '') AS reason, COUNT(*) AS total")
            ->groupByRaw("NULLIF(TRIM(lost_reason), '')")->orderByDesc('total')->get()->map(fn ($row) => [
                'key' => $row->reason, 'name' => $row->reason ?? '未填写', 'count' => (int) $row->total,
                'query' => ['kind' => 'pipeline_lost'] + ($row->reason === null ? ['dimension_empty' => true] : ['lost_reason' => $row->reason]),
            ])->all() : [];
        return ['can' => $base !== null, 'current_stages' => $stages, 'stage_dwell' => $dwell,
            'summary' => $summary, 'lost_reasons' => $lost, 'stalled_days' => (int) ($filters['stalled_days'] ?? 30),
        ] + $this->cohortReport($actor, $filters);
    }

    /** 阶段与币种一次分组，模板增多也不能逐阶段重新扫描商机。 */
    private function currentStages(object $actor, ?Builder $base, array $filters): array
    {
        $display = $this->displayTemplate($actor, $filters);
        $templates = $display ? [$display['code'] => $display] : $this->actorTemplates($actor);
        // 仅为适用模板补零。实际聚合到的停用模板或历史阶段由下方 keyFor 补回。
        $definitions = array_filter($this->catalog()['native_stages'], fn ($stage) => isset($templates[$stage['template_code']]));
        $groups = [];
        foreach ($definitions as $stage) if ($stage['scope'] === 'opportunity') $groups[$stage['key']] = ['name' => $stage['label'], 'count' => 0,
            'amounts' => [], 'known' => 0, 'days' => 0, 'max' => null];
        if ($base) {
            $source = (clone $base)->where('status', 'open')->select(['id', 'stage', 'department_legacy_id', 'currency', 'expected_amount', 'stage_entered_at']);
            $classified = $this->classifiedStages($source->toBase(), 'opportunity', now()->toDateTimeString());
            $keyFor = function ($row) use (&$groups): string {
                $stage = $this->catalog()['native_stages'][(int) $row->stage_code - 1] ?? null;
                $key = $stage['key'] ?? (string) $row->stage;
                $groups[$key] ??= ['name' => $stage['label'] ?? ($key === '' ? '阶段未填写' : '未知阶段（'.$key.'）'), 'count' => 0,
                    'amounts' => [], 'known' => 0, 'days' => 0, 'max' => null];
                return $key;
            };
            $rows = DB::query()->fromSub(clone $classified, 's')->select(['stage_code', 'stage'])
                ->selectRaw('COUNT(*) AS total, SUM(IF(stage_entered_at <= ?, 1, 0)) AS known_count,
                    SUM(IF(stage_entered_at <= ?, TIMESTAMPDIFF(DAY, stage_entered_at, ?), 0)) AS total_days,
                    MAX(IF(stage_entered_at <= ?, TIMESTAMPDIFF(DAY, stage_entered_at, ?), NULL)) AS max_days', [now(), now(), now(), now(), now()])
                ->groupBy('stage_code', 'stage')->get();
            foreach ($rows as $row) {
                $key = $keyFor($row);
                $groups[$key]['count'] += (int) $row->total;
                $groups[$key]['known'] += (int) $row->known_count;
                $groups[$key]['days'] += (int) $row->total_days;
                if ($row->max_days !== null) $groups[$key]['max'] = max($groups[$key]['max'] ?? 0, (int) $row->max_days);
            }
            $amounts = DB::query()->fromSub($classified, 's')->select(['stage_code', 'stage', 'currency'])
                ->selectRaw('SUM(expected_amount) AS known_amount, COUNT(expected_amount) AS known_count, SUM(expected_amount IS NULL) AS unknown_count')
                ->groupBy('stage_code', 'stage', 'currency')->orderBy('currency')->get();
            foreach ($amounts as $row) {
                $key = $keyFor($row);
                $money = &$groups[$key]['amounts'][$row->currency ?? ''];
                $money ??= ['currency' => $row->currency, 'known_amount' => 0, 'known_count' => 0, 'unknown_count' => 0];
                $money['known_amount'] += (float) $row->known_amount;
                $money['known_count'] += (int) $row->known_count;
                $money['unknown_count'] += (int) $row->unknown_count;
                unset($money);
            }
        }
        $stages = $dwell = [];
        foreach ($groups as $key => $group) {
            $common = ['key' => $key, 'name' => $group['name'], 'count' => $base ? $group['count'] : null,
                'query' => ['kind' => 'pipeline_stage', 'stage' => $key]];
            $stages[] = $common + ['can' => $base !== null, 'amounts' => array_values($group['amounts'])];
            $dwell[] = $common + ['known_age_count' => $base ? $group['known'] : null,
                'unknown_age_count' => $base ? $group['count'] - $group['known'] : null,
                'average_days' => $group['known'] ? round($group['days'] / $group['known'], 1) : null, 'max_days' => $group['max']];
        }
        return [$stages, $dwell];
    }

    public function followups(object $actor, array $filters): array
    {
        $can = $this->canContact($actor, $filters);
        $leads = $this->scope->leads($actor, $filters);
        $queue = $leads?->toBase()->whereIn('status', ['pending_acceptance', 'active', 'pending_review'])
            ->selectRaw("SUM(status = 'pending_acceptance') AS pending_accept,
                SUM(status = 'active' AND first_contact_at IS NULL) AS uncontacted, SUM(status = 'pending_review') AS unverified")->first();
        $report = $this->planReport($actor, $filters);
        $summary = [];
        foreach (['due', 'completed', 'overdue', 'due_soon', 'pending_accept', 'uncontacted', 'unverified', 'unknown_history'] as $key) {
            $isQueue = in_array($key, ['pending_accept', 'uncontacted', 'unverified'], true);
            $count = $isQueue ? ($queue ? (int) $queue->{$key} : null) : ($can ? (int) ($report['totals']->{$key} ?? 0) : null);
            $summary[$key] = $this->metric($count, 'contact_'.$key);
        }
        return ['can' => $can, 'summary' => $summary, 'trend' => $report['trend'],
            'sales' => $report['sales']->toArray(), 'completed_by_operator' => $report['operators'],
            'observed_on' => $this->observedOn($filters)->toDateString(),
            'completion_attribution' => '计划按对象负责销售归属，完成按后续实际联系记录的操作者标注'];
    }

    /** 到期/完成按观察日计算；逾期、即将到期和缺少历史的计划始终反映当前值。 */
    private function planReport(object $actor, array $filters): array
    {
        $now = now();
        $historical = !$this->observedOn($filters)->isToday();
        $cutoff = $historical ? $this->cutoff($filters) : $now->toDateTimeString();
        $facts = $this->plans($actor, $filters, $now->toDateTimeString());
        $pending = "is_active = 1 AND completed_at IS NULL AND (target_type = 'customer' OR current_planned_at = planned_at)";
        $facts->select('owner_legacy_id', 'owner_name', 'planned_at', 'completed_at', 'completed_by_legacy_id', 'completed_by_name')
            ->selectRaw("IF($pending AND planned_at < ?, 1, 0) AS is_overdue,
                IF($pending AND planned_at >= ? AND planned_at < ?, 1, 0) AS is_soon, evidence != 'history' AS is_unknown",
                [$now, $now, $now->copy()->addDays(7)]);
        if ($historical) {
            $due = $this->plans($actor, $filters, $cutoff, true)->where('evidence', 'history')
                ->select('owner_legacy_id', 'owner_name', 'planned_at', 'completed_at', 'completed_by_legacy_id', 'completed_by_name')
                ->selectRaw('0 AS is_overdue, 0 AS is_soon, 0 AS is_unknown, 1 AS is_due');
            $facts->selectRaw('0 AS is_due')->unionAll($due);
        } else {
            $facts->selectRaw("evidence = 'history' AND planned_at < ? AND planned_at >= ? AND planned_at < ? AS is_due",
                [$cutoff, $filters['date_from'], Carbon::parse($filters['date_to'])->addDay()]);
        }

        // 同一批计划一次按总数、日期、销售和完成人汇总，保留 MySQL 的姓名比较规则与 MAX 取值。
        $buckets = DB::query()->selectRaw('1 AS bucket');
        foreach ([2, 3, 4] as $bucket) $buckets->unionAll(DB::query()->selectRaw("$bucket AS bucket"));
        $rows = DB::query()->fromSub($facts, 'facts')->crossJoinSub($buckets, 'buckets')
            ->whereRaw('bucket = 1 OR (bucket = 2 AND is_due) OR (bucket = 3 AND (is_due OR is_overdue))
                OR (bucket = 4 AND is_due AND completed_at IS NOT NULL)')
            ->selectRaw('bucket, IF(bucket = 2, DATE(planned_at), NULL) AS planned_day,
                IF(bucket = 3, owner_legacy_id, NULL) AS sales_id, MAX(owner_name) AS sales_name,
                IF(bucket = 4, completed_by_legacy_id, NULL) AS operator_id, IF(bucket = 4, completed_by_name, NULL) AS operator_name,
                SUM(is_due) AS due, SUM(is_due AND completed_at IS NOT NULL) AS completed, SUM(is_overdue) AS overdue,
                SUM(is_soon) AS due_soon, SUM(is_unknown) AS unknown_history')
            ->groupBy('bucket', 'planned_day', 'sales_id', 'operator_id', 'operator_name')
            ->orderBy('planned_day')->orderByRaw('sales_id IS NULL')->orderBy('sales_id')->orderByDesc('completed')->get();
        $totals = null;
        $trend = $sales = $operators = [];
        foreach ($rows as $row) {
            if ($row->bucket == 1) $totals = $row;
            elseif ($row->bucket == 2) $trend[] = ['date' => $row->planned_day, 'due_count' => (int) $row->due, 'completed_count' => (int) $row->completed];
            elseif ($row->bucket == 3) $sales[] = [
                'sales_user_legacy_id' => $row->sales_id === null ? null : (int) $row->sales_id, 'sales_user_name' => $row->sales_name,
                'due_count' => (int) $row->due, 'completed_count' => (int) $row->completed, 'overdue_count' => (int) $row->overdue,
                'query' => ['kind' => 'contact_due'] + ($row->sales_id === null ? ['sales_user_unassigned' => true] : ['sales_user_legacy_id' => (int) $row->sales_id]),
            ];
            else $operators[] = ['operator_legacy_id' => $row->operator_id === null ? null : (int) $row->operator_id,
                'operator_name' => $row->operator_name, 'count' => (int) $row->completed];
        }
        $page = (int) ($filters['page'] ?? 1);
        $perPage = $this->perPage($filters);
        $sales = new LengthAwarePaginator(array_slice($sales, ($page - 1) * $perPage, $perPage), count($sales),
            $perPage, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
        return compact('totals', 'trend', 'sales', 'operators');
    }

    public function drilldown(object $actor, array $filters): LengthAwarePaginator
    {
        $kind = $filters['kind'] ?? '';
        abort_unless($this->handles($kind), 422, '请选择有效的经营统计名单。');
        if ($kind === 'contact_sales') return $this->planReport($actor, $filters)['sales'];
        if (in_array($kind, ['cohort_stage', 'cohort_conversion'], true)) {
            abort_unless($this->scope->leads($actor, $filters), 403, '没有查看线索的权限。');
            $stage = (string) ($filters['stage'] ?? 'recorded');
            $definition = $this->stageForQuery($actor, $stage, $filters);
            abort_unless($definition, 422, '请选择有效的推进阶段。');
            $facts = $kind === 'cohort_stage' ? $this->cohortFacts($actor, $filters)->where('reached_'.$definition['alias'], 1)
                : $this->conversionQuery($actor, $filters, $filters['conversion_bucket'] ?? 'total');
            return $facts->orderBy('target_id')->paginate($this->perPage($filters))
                ->through(fn ($row) => $this->presentTarget($row, $actor, $kind));
        }
        if (str_starts_with($kind, 'pipeline_')) {
            $base = $this->scope->opportunities($actor, $filters);
            abort_unless($base, 403, '没有查看商机的权限。');
            return $this->opportunityQuery($actor, $base, $kind, $filters)->orderBy('stage_entered_at')->orderBy('id')
                ->paginate($this->perPage($filters))->through(fn ($row) => $this->presentOpportunity($row, $actor));
        }
        abort_unless($this->canContact($actor, $filters), 403, '没有查看跟进对象的权限。');
        if (in_array($kind, ['contact_pending_accept', 'contact_uncontacted', 'contact_unverified'], true)) {
            abort_unless($this->scope->leads($actor, $filters), 403, '没有查看线索的权限。');
        }
        $query = $this->contactQuery($actor, $filters, $kind);
        return $query->orderBy('planned_at')->orderBy('target_type')->orderBy('target_id')->orderBy('plan_id')
            ->paginate($this->perPage($filters))->through(fn ($row) => $this->presentTarget($row, $actor, $kind));
    }

    /** 一次按同一批线索分组，销售列表不能逐人重复扫描。 */
    public function funnelsBySales(object $actor, array $filters): array
    {
        return $this->funnelGroups($actor, $filters)->get()->mapWithKeys(fn ($row) => [
            $row->owner_legacy_id ?? '' => $this->presentFunnelGroup($row, $filters),
        ])->all();
    }

    public function overdueBySales(object $actor, array $filters): array
    {
        if (!$this->canContact($actor, $filters)) return [];
        return $this->contactQuery($actor, $filters, 'contact_overdue')->selectRaw('owner_legacy_id, COUNT(*) AS total')
            ->groupBy('owner_legacy_id')->get()->mapWithKeys(fn ($row) => [$row->owner_legacy_id ?? '' => (int) $row->total])->all();
    }

    /** 同一批线索只算一次阶段与转化；ROLLUP 的总计和未归属销售须用 GROUPING 区分。 */
    private function cohortReport(object $actor, array $filters): array
    {
        $can = $this->scope->abilities($actor)['leads'];
        $page = (int) ($filters['page'] ?? 1);
        $perPage = $this->perPage($filters);
        $summary = null;
        $sales = [];
        if ($can) {
            $groups = $this->aggregateFunnel($this->cohortFacts($actor, $filters))
                ->selectRaw('owner_legacy_id, MAX(owner_name) AS owner_name, GROUPING(owner_legacy_id) AS is_total,
                    SUM(reached_won AND first_won_at >= recorded_at AND first_won_at <= DATE_ADD(recorded_at, INTERVAL 30 DAY)) AS within_30,
                    SUM(reached_won AND first_won_at > DATE_ADD(recorded_at, INTERVAL 30 DAY)) AS over_30,
                    SUM(reached_won AND is_new_inquiry = 1) AS new_count, SUM(reached_won AND is_new_inquiry = 0) AS old_count,
                    SUM(reached_won AND is_new_inquiry IS NULL) AS source_unknown')
                ->groupByRaw('owner_legacy_id WITH ROLLUP');
            $numbered = DB::query()->fromSub($groups, 'cohort_groups')->selectRaw('cohort_groups.*, COUNT(*) OVER () - 1 AS sales_total,
                ROW_NUMBER() OVER (ORDER BY is_total, owner_legacy_id IS NULL, owner_legacy_id) AS sales_row');
            $rows = DB::query()->fromSub($numbered, 'cohort_page')->where('is_total', 1)
                ->orWhereBetween('sales_row', [($page - 1) * $perPage + 1, $page * $perPage])->orderBy('sales_row')->get();
            foreach ($rows as $row) {
                if ($row->is_total) $summary = $row;
                else $sales[] = $this->presentFunnelGroup($row, $filters);
            }
        }
        $salesPage = new LengthAwarePaginator($sales, (int) ($summary->sales_total ?? 0), $perPage,
            $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
        return ['funnel' => $this->funnel($actor, $filters, $can, $summary), 'sales_funnels' => $salesPage->toArray(),
            'conversion' => $this->conversion($can, $summary)];
    }

    private function funnelGroups(object $actor, array $filters): QueryBuilder
    {
        return $this->aggregateFunnel($this->cohortFacts($actor, $filters))
            ->addSelect('owner_legacy_id')->selectRaw('MAX(owner_name) AS owner_name')->groupBy('owner_legacy_id');
    }

    private function aggregateFunnel(QueryBuilder $query): QueryBuilder
    {
        $query->selectRaw('COUNT(*) AS cohort_count, SUM(reached_won) AS won_count');
        foreach ($this->catalog()['stages'] as $stage) {
            $alias = $stage['alias'];
            $query->selectRaw("SUM(reached_{$alias}) AS reached_{$alias}, SUM(unknown_{$alias}) AS unknown_{$alias}");
        }
        return $query;
    }

    private function presentFunnelGroup(object $row, array $filters): array
    {
        $template = $this->templates->resolveForDepartment($this->salesDepartment($row->owner_legacy_id));
        return ['can' => true, 'cohort_from' => $filters['cohort_from'] ?? $filters['date_from'] ?? null,
            'cohort_to' => $filters['cohort_to'] ?? $filters['date_to'] ?? null, 'observed_on' => $this->observedOn($filters)->toDateString(),
            'sales_user_legacy_id' => $row->owner_legacy_id === null ? null : (int) $row->owner_legacy_id,
            'sales_user_name' => $row->owner_name, 'cohort_count' => (int) $row->cohort_count, 'won_count' => (int) $row->won_count,
            'stage_template' => ['code' => $template['code'], 'name' => $template['name']],
            'stages' => $this->funnelStages($row, $this->templateStages($template)), 'query' => ['kind' => 'cohort_stage'] + ($row->owner_legacy_id === null
                ? ['sales_user_unassigned' => true] : ['sales_user_legacy_id' => (int) $row->owner_legacy_id])];
    }

    private function funnel(object $actor, array $filters, bool $can, ?object $row): array
    {
        $template = $this->displayTemplate($actor, $filters);
        return ['can' => $can, 'cohort_from' => $filters['cohort_from'] ?? $filters['date_from'] ?? null,
            'cohort_to' => $filters['cohort_to'] ?? $filters['date_to'] ?? null, 'observed_on' => $this->observedOn($filters)->toDateString(),
            'cohort_count' => $can ? (int) ($row->cohort_count ?? 0) : null, 'won_count' => $can ? (int) ($row->won_count ?? 0) : null,
            'stage_template' => $template ? ['code' => $template['code'], 'name' => $template['name']] : null,
            'stages' => $this->funnelStages($row ?? ($can ? (object) [] : null), $template ? $this->templateStages($template) : $this->catalog()['milestones']),
            'evidence' => '按同批线索及关联商机当前有效阶段累计；历史截至无法确定的阶段保留未知'];
    }

    private function funnelStages(?object $row, array $definitions): array
    {
        $stages = [];
        $previous = null;
        foreach ($definitions as $stage) {
            $count = $row ? (int) ($row->{'reached_'.$stage['alias']} ?? 0) : null;
            $unknown = $row ? (int) ($row->{'unknown_'.$stage['alias']} ?? 0) : null;
            $stages[] = ['key' => $stage['key'], 'name' => $stage['label'], 'milestone' => $stage['milestone'],
                'count' => $count, 'unknown_count' => $unknown,
                'step_rate' => $previous > 0 && $count !== null && !$unknown ? round($count / $previous * 100, 1) : null,
                'query' => ['kind' => 'cohort_stage', 'stage' => $stage['key']]];
            $previous = $unknown ? null : $count;
        }
        return $stages;
    }

    /** 配置 key/中文只作绑定值，别名只用受控序号，不能拼入 SQL 标识符。 */
    private function catalog(): array
    {
        if ($this->funnelCatalog !== null) return $this->funnelCatalog;
        $stages = [];
        // 停用只影响新选项，不能改变既有记录的阶段含义；九步法旧键永久保留只读解释。
        $templates = $this->templates->templates();
        $legacyStages = [];
        foreach (CrmNineStepCatalog::LEAD as $index => $label) $legacyStages[] = ['key' => ['step_1_self', 'step_2_discover', 'step_3_confirm'][$index],
            'label' => $label, 'scope' => 'lead', 'milestone' => $index === 2 ? 'confirmed' : 'contacted'];
        foreach (CrmNineStepCatalog::OPPORTUNITY as $key => $label) $legacyStages[] = ['key' => $key, 'label' => $label, 'scope' => 'opportunity',
            'milestone' => match ($key) { 'step_4_solution', 'step_5_value' => 'proposal', 'step_8_closing' => 'won', default => 'negotiation' }];
        $legacyStages[] = ['key' => 'step_9_advocacy', 'label' => CrmNineStepCatalog::CUSTOMER, 'scope' => 'customer', 'milestone' => 'won'];
        $templates[] = ['code' => '__legacy_nine_step', 'stages' => $legacyStages];
        foreach ($templates as $templateIndex => $template) foreach ($template['stages'] as $rank => $stage) {
            $stages[] = $stage + ['template_index' => $templateIndex, 'template_code' => $template['code'],
                'rank' => $rank + 1, 'code' => count($stages) + 1, 'alias' => 's'.count($stages),
                'values' => $this->stageAliases($stage)];
        }
        $milestones = [];
        foreach (self::FUNNEL as $key => $label) $milestones[] = ['key' => $key, 'label' => $label,
            'milestone' => $key, 'scope' => 'milestone', 'alias' => 'm'.count($milestones)];
        return $this->funnelCatalog = ['templates' => $templates, 'stages' => array_merge($stages, $milestones),
            'native_stages' => $stages, 'milestones' => $milestones];
    }

    private function templateStages(array $template): array
    {
        return array_values(array_filter($this->catalog()['native_stages'], fn ($stage) => $stage['template_code'] === $template['code']));
    }

    private function displayTemplate(object $actor, array $filters): ?array
    {
        $department = $filters['department_legacy_id'] ?? $filters['group_legacy_id'] ?? null;
        if ($department) return $this->templates->resolveForDepartment((int) $department);
        if (!empty($filters['sales_user_legacy_id'])) return $this->templates->resolveForDepartment($this->salesDepartment($filters['sales_user_legacy_id']));
        $templates = $this->actorTemplates($actor);
        return count($templates) === 1 ? reset($templates) : null;
    }

    private function actorTemplates(object $actor): array
    {
        $userId = (int) $actor->legacy_id;
        if (isset($this->businessTemplates[$userId])) return $this->businessTemplates[$userId];
        $ids = $this->scope->actorBusinessDepartmentIds($actor) ?? $this->scope->visibleDepartments($actor);
        $templates = [];
        foreach ($ids as $id) {
            $template = $this->templates->resolveForDepartment($id);
            $templates[$template['code']] = $template;
        }
        return $this->businessTemplates[$userId] = $templates;
    }

    private function salesDepartment(?int $userId): ?int
    {
        if ($userId === null) return null;
        if ($this->salesDepartments === null) {
            // 与 CrmSalesStaffService::departmentOf 同一优先级，批量读取而非逐销售查询。
            $this->salesDepartments = DB::table('erp_business_staff')->where('staff_type', 'sales')->pluck('department_legacy_id', 'user_legacy_id')->all();
            foreach (DB::table('erp_department_users')->orderBy('id')->get(['user_legacy_id', 'department_legacy_id']) as $member) {
                if (empty($this->salesDepartments[$member->user_legacy_id])) $this->salesDepartments[$member->user_legacy_id] = $member->department_legacy_id;
            }
        }
        return empty($this->salesDepartments[$userId]) ? null : (int) $this->salesDepartments[$userId];
    }

    private function stageForQuery(object $actor, string $key, array $filters): ?array
    {
        $template = $this->displayTemplate($actor, $filters);
        $definitions = $template ? $this->templateStages($template) : $this->catalog()['milestones'];
        foreach (array_merge($definitions, $this->catalog()['stages']) as $stage) {
            if ($stage['key'] === $key || in_array($key, $stage['values'] ?? [], true)) return $stage;
        }
        return null;
    }

    private function stageAliases(array $stage): array
    {
        $values = [$stage['key'], $stage['label']];
        foreach (CrmNineStepCatalog::LEAD as $index => $name) {
            $key = ['step_1_self', 'step_2_discover', 'step_3_confirm'][$index];
            if ($stage['key'] === $key) $values = array_merge($values, [$name, 'step_'.($index + 1)], $index === 0 ? ['0'] : ($index === 2 ? ['1'] : []));
        }
        if (isset(CrmNineStepCatalog::OPPORTUNITY[$stage['key']])) {
            $values[] = CrmNineStepCatalog::OPPORTUNITY[$stage['key']];
            $values[] = array_search($stage['key'], CrmNineStepCatalog::LEGACY, true);
            $values[] = (string) (array_search($stage['key'], array_keys(CrmNineStepCatalog::OPPORTUNITY), true) + 2);
        }
        if ($stage['key'] === 'step_9_advocacy') $values[] = CrmNineStepCatalog::CUSTOMER;
        if ($stage['scope'] === 'opportunity' && $stage['milestone'] === 'won') $values[] = 'won';
        return array_values(array_unique(array_filter($values, fn ($value) => $value !== false && $value !== null && $value !== '')));
    }

    private function classifiedStages(QueryBuilder $source, string $scope, string $cutoff): QueryBuilder
    {
        $templates = $this->catalog()['templates'];
        $defaultIndex = array_search($this->templates->defaultTemplate()['code'], array_column($templates, 'code'), true);
        $departmentCase = 'CASE WHEN 1 = 0 THEN 0';
        $bindings = [];
        foreach ($this->templates->stageCatalogPayload()['stage_template_departments'] as $department) {
            $index = array_search($this->templates->resolveForDepartment((int) $department['legacy_id'])['code'], array_column($templates, 'code'), true);
            $departmentCase .= ' WHEN raw_stage.department_legacy_id = ? THEN '.(int) $index;
            $bindings[] = $department['legacy_id'];
        }
        $departmentCase .= ' ELSE '.(int) $defaultIndex.' END';
        $typed = DB::query()->fromSub($source, 'raw_stage')->select('raw_stage.*')->selectRaw($departmentCase.' AS template_index', $bindings);
        $case = 'CASE WHEN 1 = 0 THEN 0';
        $bindings = [];
        $definitions = array_values(array_filter($this->catalog()['native_stages'], fn ($stage) => $stage['scope'] === $scope));
        // 先按记录部门解释同名阶段，再兼容转交前或历史九步法原值，避免调部门后误丢数据。
        foreach ([true, false] as $native) foreach ($definitions as $stage) {
            $case .= ' WHEN '.($native ? 'typed.template_index = '.$stage['template_index'].' AND ' : '').'TRIM(typed.stage) IN ('.implode(',', array_fill(0, count($stage['values']), '?')).') THEN '.$stage['code'];
            array_push($bindings, ...$stage['values']);
        }
        if ($scope === 'lead') foreach ($templates as $index => $template) {
            $first = array_values(array_filter($definitions, fn ($stage) => $stage['template_index'] === $index))[0] ?? null;
            if (!$first) continue;
            $case .= " WHEN typed.template_index = {$index} AND NULLIF(TRIM(typed.stage), '') IS NULL AND COALESCE(typed.confirmed_at, typed.accepted_at) < ? THEN ".$first['code'];
            $bindings[] = $cutoff;
        }
        $case .= ' ELSE 0 END';
        return DB::query()->fromSub($typed, 'typed')->select('typed.*')->selectRaw($case.' AS stage_code', $bindings);
    }

    private function reachedExpression(string $source, array $target): string
    {
        if ($target['scope'] === 'milestone' && $target['milestone'] === 'recorded') return '1';
        if ($target['scope'] === 'lead' && $target['milestone'] === 'recorded' && $target['rank'] === 1) return '1';
        $milestones = array_keys(self::FUNNEL);
        $codes = [];
        foreach ($this->catalog()['native_stages'] as $native) {
            if ($target['scope'] === 'customer' && $native['scope'] !== 'customer') continue;
            $reached = $target['scope'] !== 'milestone' && $native['template_index'] === $target['template_index']
                ? $native['rank'] >= $target['rank']
                : array_search($native['milestone'], $milestones, true) >= array_search($target['milestone'], $milestones, true);
            if ($reached) $codes[] = $native['code'];
        }
        return $codes ? $source.'.stage_code IN ('.implode(',', $codes).')' : '0';
    }

    private function cohortFacts(object $actor, array $filters): QueryBuilder
    {
        $cutoff = $this->cutoff($filters);
        $current = $this->observedOn($filters)->isToday();
        $leads = $this->scope->leads($actor, $filters) ?? CrmLead::query()->whereRaw('1 = 0');
        $leads = $this->scope->period($leads, ['date_from' => $filters['cohort_from'] ?? $filters['date_from'] ?? null,
            'date_to' => $filters['cohort_to'] ?? $filters['date_to'] ?? null], 'created_at')
            ->where('status', '!=', 'draft')->where('created_at', '<', $cutoff);
        $leadIds = (clone $leads)->select('erp_crm_leads.id');
        $leads->select(['id', 'customer_id', 'owner_legacy_id', 'owner_name', 'department_legacy_id', 'status', 'confirmed_at', 'accepted_at', 'created_at', 'is_new_inquiry'])
            ->selectRaw('nine_step_stage AS stage')->selectRaw($current ? '1 AS stage_known' : 'IF(updated_at < ?, 1, 0) AS stage_known', $current ? [] : [$cutoff]);
        $leadFacts = $this->classifiedStages($leads->toBase(), 'lead', $cutoff);
        // 只按线索限定批次，关联商机仍与原权限相交；转交不能丢掉同批线索。
        $opportunities = $this->scope->opportunities($actor, []) ?? CrmOpportunity::query()->whereRaw('1 = 0');
        $opportunities->whereIn('source_lead_id', $leadIds)->where('status', '!=', 'draft')->where('created_at', '<', $cutoff)
            ->select(['id', 'source_lead_id', 'department_legacy_id', 'stage', 'status', 'won_at'])
            ->selectRaw($current ? '1 AS stage_known' : 'IF(COALESCE(stage_entered_at, updated_at) < ? AND (lost_at IS NULL OR lost_at < ?) AND (won_at IS NULL OR won_at < ?), 1, 0) AS stage_known', $current ? [] : [$cutoff, $cutoff, $cutoff]);
        $opps = $this->classifiedStages($opportunities->toBase(), 'opportunity', $cutoff);
        $progress = DB::query()->fromSub(clone $opps, 'o')->select('source_lead_id')
            ->selectRaw("MAX(IF(o.stage_known = 0 OR (o.status IN ('open', 'won') AND o.stage_code = 0), 1, 0)) AS stage_unknown")
            ->selectRaw('MAX(IF(o.won_at < ?, 1, 0)) AS reached_won, MIN(IF(o.won_at < ?, o.won_at, NULL)) AS first_won_at', [$cutoff, $cutoff]);
        foreach ($this->catalog()['stages'] as $stage) $progress->selectRaw("MAX(IF(o.status IN ('open', 'won') AND o.stage_known = 1 AND ".$this->reachedExpression('o', $stage).", 1, 0)) AS reached_".$stage['alias']);
        $progress->groupBy('source_lead_id');
        $orderWins = DB::table('erp_crm_opportunity_orders as link')->joinSub(clone $opps, 'o', 'o.id', '=', 'link.opportunity_id')
            ->whereNotNull('link.first_effective_at')->where('link.first_effective_at', '<', $cutoff)
            ->selectRaw('o.source_lead_id, MIN(link.first_effective_at) AS first_won_at')->groupBy('o.source_lead_id');
        if ($this->scope->abilities($actor)['orders']) {
            // 首次生效是成交事实，取消订单不能抹掉；仍复用订单原读取权限。
            $orders = SalesOrder::query();
            $this->orderVisibility->apply($orders, $actor, true);
            $orderWins->whereIn('link.order_id', $orders->select('erp_sales_orders.id')->toBase());
        } else $orderWins->whereRaw('1 = 0');
        $customers = $this->scope->customers($actor, []) ?? SalesCustomer::query()->whereRaw('1 = 0');
        $customers->select(['id'])->selectRaw('owner_department_legacy_id AS department_legacy_id, lifecycle_stage AS stage')
            ->selectRaw($current ? '1 AS stage_known' : 'IF(updated_at < ?, 1, 0) AS stage_known', $current ? [] : [$cutoff]);
        $customerFacts = $this->classifiedStages($customers->toBase(), 'customer', $cutoff);
        $won = '(COALESCE(p.reached_won, 0) = 1 OR w.first_won_at IS NOT NULL)';
        $facts = DB::query()->fromSub($leadFacts, 'l')->leftJoinSub($progress, 'p', 'p.source_lead_id', '=', 'l.id')
            ->leftJoinSub($orderWins, 'w', 'w.source_lead_id', '=', 'l.id')->leftJoinSub($customerFacts, 'c', 'c.id', '=', 'l.customer_id')
            ->selectRaw("'lead' AS target_type, l.id AS target_id, l.owner_legacy_id, l.owner_name, l.created_at AS recorded_at,
                l.is_new_inquiry, COALESCE(LEAST(p.first_won_at, w.first_won_at), p.first_won_at, w.first_won_at) AS first_won_at,
                IF({$won}, 1, 0) AS reached_won");
        foreach ($this->catalog()['stages'] as $stage) {
            $alias = $stage['alias'];
            if ($stage['scope'] === 'milestone' && $stage['key'] === 'recorded'
                || $stage['scope'] === 'lead' && $stage['milestone'] === 'recorded' && $stage['rank'] === 1) {
                $reach = '1'; $unknown = '0';
            } elseif ($stage['scope'] === 'customer') {
                // 客户维护是独立真实阶段，成交只能到成交层，不能把所有赢单抬到客户第九步。
                $reach = "IF({$won} AND c.stage_known = 1 AND ".$this->reachedExpression('c', $stage).', 1, 0)';
                $unknown = "IF({$won} AND (c.id IS NULL OR c.stage_known = 0 OR c.stage_code = 0), 1, 0)";
            } else {
                $leadReach = $this->reachedExpression('l', $stage);
                $reach = "IF({$won}, 1, IF(p.source_lead_id IS NOT NULL, p.reached_{$alias}, IF(l.status != 'converted' AND l.stage_known = 1 AND {$leadReach}, 1, 0)))";
                $unknown = "IF(p.source_lead_id IS NOT NULL, p.stage_unknown, IF(l.status = 'converted' OR l.stage_known = 0 OR l.stage_code = 0, 1, 0))";
            }
            $facts->selectRaw("{$reach} AS reached_{$alias}, IF(({$reach}) = 0, {$unknown}, 0) AS unknown_{$alias}");
        }
        return DB::query()->fromSub($facts, 'cohort_facts');
    }

    private function conversion(bool $can, ?object $summary): array
    {
        $rows = [];
        foreach (['total' => '累计成交线索', 'within_30' => '30天内成交', 'over_30' => '超过30天成交',
            'new' => '新咨询成交', 'old' => '老咨询成交', 'source_unknown' => '咨询类型未填写'] as $key => $name) {
            $field = match ($key) { 'total' => 'won_count', 'new' => 'new_count', 'old' => 'old_count', default => $key };
            $rows[] = ['key' => $key, 'name' => $name, 'count' => $can ? (int) ($summary->{$field} ?? 0) : null,
                'query' => ['kind' => 'cohort_conversion', 'conversion_bucket' => $key]];
        }
        return ['can' => $can, 'groups' => $rows, 'source_basis' => 'is_new_inquiry',
            'duration_basis' => '线索录入到首次实际成交的时间，30天内包含第30天，不表示首次购买',
            'amount_basis' => '成交、已收、尾款仅使用统一订单金额统计，不与线索预计金额相加'];
    }

    private function conversionQuery(object $actor, array $filters, string $bucket): QueryBuilder
    {
        abort_unless(in_array($bucket, ['total', 'within_30', 'over_30', 'new', 'old', 'source_unknown'], true), 422, '请选择有效的转化分类。');
        $query = $this->cohortFacts($actor, $filters)->where('reached_won', 1);
        if ($bucket === 'within_30') $query->whereRaw('first_won_at >= recorded_at AND first_won_at <= DATE_ADD(recorded_at, INTERVAL 30 DAY)');
        elseif ($bucket === 'over_30') $query->whereRaw('first_won_at > DATE_ADD(recorded_at, INTERVAL 30 DAY)');
        elseif ($bucket === 'new') $query->where('is_new_inquiry', 1);
        elseif ($bucket === 'old') $query->where('is_new_inquiry', 0);
        elseif ($bucket === 'source_unknown') $query->whereNull('is_new_inquiry');
        return $query;
    }

    private function opportunityQuery(object $actor, Builder $base, string $kind, array $filters): Builder
    {
        $query = clone $base;
        if ($kind === 'pipeline_lost') {
            $query = $this->scope->period($query, $filters, 'lost_at')->where('status', 'lost')->whereNotNull('lost_at')->where('lost_at', '<=', now());
            if (!empty($filters['dimension_empty'])) $query->where(fn ($q) => $q->whereNull('lost_reason')->orWhereRaw("TRIM(lost_reason) = ''"));
            elseif (array_key_exists('lost_reason', $filters)) $query->whereRaw('TRIM(lost_reason) = ?', [$filters['lost_reason']]);
            return $query;
        }
        if ($kind === 'pipeline_won') return $this->scope->period($query, $filters, 'won_at')->whereNotNull('won_at')->where('won_at', '<=', now());
        $query->where('status', 'open');
        if ($kind === 'pipeline_stage') {
            $key = (string) ($filters['stage'] ?? 'step_4_solution');
            $definition = $this->stageForQuery($actor, $key, $filters);
            if ($definition && $definition['scope'] === 'opportunity') {
                $codes = array_column(array_filter($this->catalog()['native_stages'], fn ($stage) => $stage['key'] === $definition['key']), 'code');
                $source = (clone $base)->select(['id', 'stage', 'department_legacy_id'])->toBase();
                $query->whereIn('id', DB::query()->fromSub($this->classifiedStages($source, 'opportunity', now()->toDateTimeString()), 'matched_stage')->select('id')->whereIn('stage_code', $codes));
            } else $query->where('stage', $key);
        }
        elseif ($kind === 'pipeline_stalled') $query->where('stage_entered_at', '<=', now()->subDays((int) ($filters['stalled_days'] ?? 30)));
        elseif ($kind === 'pipeline_overdue_followup') $query->whereNotNull('next_contact_at')->where('next_contact_at', '<', now());
        elseif ($kind === 'pipeline_overdue_close') $query->whereNotNull('expected_close_date')->where('expected_close_date', '<', today()->toDateString());
        elseif ($kind === 'pipeline_unknown_stage_age') $query->where(fn ($q) => $q->whereNull('stage_entered_at')->orWhere('stage_entered_at', '>', now()));
        return $query;
    }

    private function expectedAmounts(Builder $query): array
    {
        return (clone $query)->selectRaw('currency, SUM(expected_amount) AS known_amount, COUNT(expected_amount) AS known_count, SUM(expected_amount IS NULL) AS unknown_count')
            ->groupBy('currency')->orderBy('currency')->get()->map(fn ($row) => [
                'currency' => $row->currency, 'known_amount' => $row->known_amount, 'known_count' => (int) $row->known_count,
                'unknown_count' => (int) $row->unknown_count,
            ])->all();
    }

    private function canContact(object $actor, array $filters): bool
    {
        return $this->scope->leads($actor, $filters) !== null || $this->scope->opportunities($actor, $filters) !== null || $this->scope->customers($actor, $filters) !== null;
    }

    /** 归属来自原对象；客户汇总的 next_contact_at 不能产生独立的当前计划。 */
    private function subjectQueries(object $actor, array $filters, ?string $currentCutoff = null): array
    {
        $parts = [];
        foreach (['lead' => $this->scope->leads($actor, $filters), 'opportunity' => $this->scope->opportunities($actor, $filters),
            'customer' => $currentCutoff ? null : $this->scope->customers($actor, $filters)] as $type => $query) {
            if (!$query) continue;
            $table = $query->getModel()->getTable();
            $id = $table.'.id';
            $customerId = $type === 'customer' ? $id : $table.'.customer_id';
            $title = match ($type) { 'lead' => 'demand_summary', 'opportunity' => 'name', default => 'customer_name' };
            $active = match ($type) { 'lead' => "status = 'active'", 'opportunity' => "status = 'open'", default => "status NOT IN ('disabled', 'blacklisted')" };
            if ($currentCutoff) {
                $query->whereNotNull('next_contact_at')->whereRaw($active)->where('created_at', '<', $currentCutoff);
            } elseif ($type === 'lead') $query->where('status', '!=', 'draft');
            $parts[$type] = $query->selectRaw("? AS target_type, {$id} AS target_id, {$customerId} AS customer_id,
                {$table}.customer_name, {$table}.{$title} AS title, {$table}.owner_legacy_id, {$table}.owner_name,
                {$table}.".($type === 'customer' ? 'owner_department_legacy_id' : 'department_legacy_id')." AS department_legacy_id, {$table}.created_at AS target_created_at, {$table}.status,
                ".($type === 'customer' ? 'NULL' : $table.'.next_plan')." AS next_plan,
                IF({$active}, 1, 0) AS is_active, ".($type === 'customer' ? 'NULL' : $table.'.next_contact_at')." AS current_planned_at", [$type])->toBase();
        }
        return $parts;
    }

    private function subjects(object $actor, array $filters, ?string $currentCutoff = null): QueryBuilder
    {
        $parts = $this->subjectQueries($actor, $filters, $currentCutoff);
        if (!$parts) return DB::query()->from('erp_crm_leads')->whereRaw('1 = 0')->selectRaw("'lead' AS target_type, id AS target_id, customer_id, customer_name, demand_summary AS title,
            owner_legacy_id, owner_name, department_legacy_id, created_at AS target_created_at, status, next_plan, 0 AS is_active, next_contact_at AS current_planned_at");
        $union = array_shift($parts);
        foreach ($parts as $part) $union->unionAll($part);
        return DB::query()->fromSub($union, 'visible_subjects');
    }

    private function plans(object $actor, array $filters, string $cutoff, bool $dueOnly = false): QueryBuilder
    {
        $parts = [];
        $pending = DB::table('erp_crm_followups as p')->whereNotNull('p.next_contact_at')
            ->where(fn ($query) => $query->where('p.followup_schedule_mode', 'scheduled')->orWhereNull('p.followup_schedule_mode'))
            ->where('p.contacted_at', '<', $cutoff);
        if ($dueOnly) {
            $pending->where('p.next_contact_at', '<', $cutoff);
            $this->period($pending, $filters, 'p.next_contact_at');
        }
        // 空计划走 next_contact_at 索引即可排除历史分支。存在计划时按类型关联原权限查询，不先合并所有对象。
        if ($pending->exists()) {
            foreach ($this->subjectQueries($actor, $filters) as $type => $subjects) {
                $parts[] = (clone $pending)->where('p.subject_type', $type)
                    ->joinSub($subjects, 's', 's.target_id', '=', 'p.subject_id')
                    ->leftJoin('erp_crm_followups as done', fn ($join) => $join->whereRaw('done.id = (
                        SELECT f.id FROM erp_crm_followups AS f
                        WHERE f.subject_type = p.subject_type AND f.subject_id = p.subject_id AND f.contacted_at < ?
                        AND (f.contacted_at > p.contacted_at OR (f.contacted_at = p.contacted_at AND f.id > p.id))
                        ORDER BY f.contacted_at, f.id LIMIT 1)', [$cutoff]))
                    ->selectRaw("s.*, p.id AS plan_id, p.next_contact_at AS planned_at, p.contacted_at AS planned_from_at,
                        p.next_plan AS planned_action, IF(EXISTS(SELECT 1 FROM erp_crm_followups AS revised
                            WHERE revised.subject_type = p.subject_type AND revised.subject_id = p.subject_id
                            AND revised.version > 1 AND revised.updated_at >= ?), 'history_changed', 'history') AS evidence,
                        done.contacted_at AS completed_at, done.operator_legacy_id AS completed_by_legacy_id, done.operator_name AS completed_by_name", [$cutoff]);
            }
        }
        // 对象编辑产生的计划缺少历史版本，只进当前队列。最新跟进已记录同一计划时不得重复计入。
        if (!$dueOnly || !$parts) {
            $current = DB::query()->fromSub($this->subjects($actor, $filters, $cutoff), 's')
                ->whereRaw('NOT (s.current_planned_at <=> (SELECT latest.next_contact_at FROM erp_crm_followups AS latest
                    WHERE latest.subject_type = s.target_type AND latest.subject_id = s.target_id
                    ORDER BY latest.contacted_at DESC, latest.id DESC LIMIT 1))')
                ->selectRaw("s.*, 0 AS plan_id, s.current_planned_at AS planned_at, NULL AS planned_from_at, s.next_plan AS planned_action, 'current_only' AS evidence,
                    NULL AS completed_at, NULL AS completed_by_legacy_id, NULL AS completed_by_name");
            if ($dueOnly) $current->whereRaw('1 = 0');
            $parts[] = $current;
        }
        $union = array_shift($parts);
        foreach ($parts as $part) $union->unionAll($part);
        return DB::query()->fromSub($union, 'contact_plans');
    }

    private function contactQuery(object $actor, array $filters, string $kind): QueryBuilder
    {
        if (in_array($kind, ['contact_pending_accept', 'contact_uncontacted', 'contact_unverified'], true)) {
            $leads = $this->scope->leads($actor, $filters) ?? CrmLead::query()->whereRaw('1 = 0');
            if ($kind === 'contact_pending_accept') $leads->where('status', 'pending_acceptance');
            elseif ($kind === 'contact_unverified') $leads->where('status', 'pending_review');
            else $leads->where('status', 'active')->whereNull('first_contact_at');
            return DB::query()->fromSub($leads->selectRaw("'lead' AS target_type, id AS target_id, customer_id, customer_name, demand_summary AS title,
                owner_legacy_id, owner_name, next_contact_at AS planned_at, next_plan, 0 AS plan_id")->toBase(), 'lead_queue');
        }
        if ($kind === 'contact_records') {
            $records = DB::query()->fromSub($this->subjects($actor, $filters), 's')->join('erp_crm_followups as f', function ($join) {
                $join->on('f.subject_type', '=', 's.target_type')->on('f.subject_id', '=', 's.target_id');
            })->where('f.contacted_at', '<', $this->cutoff($filters));
            $this->period($records, $filters, 'f.contacted_at');
            return DB::query()->fromSub($records->selectRaw('s.*, f.id AS plan_id, f.contacted_at AS planned_at,
                f.contacted_at AS contacted_at, f.operator_legacy_id, f.operator_name, f.method, f.result, f.content, f.next_plan AS recorded_plan'), 'actual_contacts');
        }
        $planFilters = $filters;
        if (in_array($kind, ['contact_overdue', 'contact_due_soon', 'contact_unknown_history'], true)) unset($planFilters['observed_on']);
        $plans = $this->plans($actor, $planFilters, $this->cutoff($planFilters), in_array($kind, ['contact_due', 'contact_completed'], true));
        if (in_array($kind, ['contact_due', 'contact_completed'], true)) {
            $plans->where('evidence', 'history')->where('planned_at', '<', $this->cutoff($filters));
            $this->period($plans, $filters, 'planned_at');
            if ($kind === 'contact_completed') $plans->whereNotNull('completed_at');
        } elseif ($kind === 'contact_unknown_history') $plans->where('evidence', '!=', 'history');
        elseif (in_array($kind, ['contact_overdue', 'contact_due_soon'], true)) {
            // 主对象编辑可以改期或清除计划，旧跟进中的计划仍留历史，不能继续冒充当前待办。
            $plans->where('is_active', 1)->whereNull('completed_at')
                ->where(fn ($q) => $q->where('target_type', 'customer')->orWhereColumn('current_planned_at', 'planned_at'));
            if ($kind === 'contact_overdue') $plans->where('planned_at', '<', now());
            else $plans->where('planned_at', '>=', now())->where('planned_at', '<', now()->addDays(7));
        }
        return $plans;
    }

    private function presentOpportunity(CrmOpportunity $opportunity, object $actor): array
    {
        $allowed = $this->opportunities->abilities($opportunity, $actor);
        $stageEnd = $opportunity->lost_at ?? $opportunity->won_at ?? now();
        return $opportunity->only(['opportunity_no', 'stage', 'status', 'stage_entered_at', 'expected_amount', 'currency', 'expected_close_date', 'last_contact_at', 'next_contact_at', 'next_plan', 'lost_reason', 'won_at']) + [
            'target_type' => 'opportunity', 'target_id' => (int) $opportunity->id, 'customer_id' => (int) $opportunity->customer_id,
            'customer_name' => $opportunity->customer_name, 'title' => $opportunity->name, 'owner_legacy_id' => (int) $opportunity->owner_legacy_id,
            'owner_name' => $opportunity->owner_name, 'stage_label' => $this->stageForQuery($actor, $opportunity->stage, ['department_legacy_id' => $opportunity->department_legacy_id])['label'] ?? $opportunity->stage,
            'stage_days' => $opportunity->stage_entered_at && $opportunity->stage_entered_at->lte($stageEnd) ? (int) $opportunity->stage_entered_at->diffInDays($stageEnd) : null,
            'delegated' => $this->opportunities->delegated($opportunity, $actor),
            'delegated_owner' => $this->opportunities->delegated($opportunity, $actor) ? ['id' => (int) $opportunity->owner_legacy_id, 'name' => $opportunity->owner_name] : null,
            'allowed' => $allowed, 'action' => !empty($allowed['follow']) ? 'followup' : 'view']
            + $this->overdueFields($opportunity->next_contact_at, $opportunity->status === 'open');
    }

    private function presentTarget(object $row, object $actor, string $kind): array
    {
        $data = (array) $row;
        $type = $row->target_type;
        $id = (int) $row->target_id;
        if ($type === 'lead') {
            $target = $this->leads->visible($id, $actor);
            $allowed = $this->leads->abilities($target, $actor);
            $allowed['view'] = true;
            if ($kind === 'contact_unverified') $allowed['verify'] = (bool) (app(CrmDuplicateReviewApplicationService::class)->forLead($target, $actor)['can_resolve'] ?? false);
            if (isset($allowed['verify'])) $allowed['review'] = $allowed['verify'];
            $data += $target->only(['customer_id', 'customer_name', 'owner_legacy_id', 'owner_name', 'lead_no', 'status', 'next_plan']);
            if ($target->status === 'converted') {
                // 线索钻取不能直接带出商机回写的当前安排。下方历史计划仍按原记录的 planned_action 展示。
                $data['next_plan'] = $data['recorded_plan'] ?? null;
                $data['current_planned_at'] = null;
            }
            $data['delegated'] = $this->leads->delegated($target, $actor);
            $data['delegated_owner'] = $data['delegated'] ? ['id' => (int) ($target->pending_user_legacy_id ?: $target->owner_legacy_id),
                'name' => $target->pending_user_name ?: $target->owner_name] : null;
            $data['title'] = $data['title'] ?? $target->demand_summary ?? $target->lead_no;
        } elseif ($type === 'opportunity') {
            $target = $this->opportunities->visible($id, $actor);
            $allowed = $this->opportunities->abilities($target, $actor);
            $data['delegated'] = $this->opportunities->delegated($target, $actor);
            $data['delegated_owner'] = $data['delegated'] ? ['id' => (int) $target->owner_legacy_id, 'name' => $target->owner_name] : null;
        } else {
            $target = SalesCustomer::query()->findOrFail($id);
            abort_unless($this->customers->relation($target, $actor) !== null, 403, '无权查看该客户。');
            $allowed = $this->customers->abilities($target, $actor);
            $allowed['follow'] = $allowed['follow'] && $this->customers->can($actor, 'crm.lead.follow');
        }
        $action = match ($kind) { 'contact_pending_accept' => 'receive', 'contact_unverified' => 'verify', 'contact_records' => 'view', default => 'followup' };
        $ability = $action === 'receive' ? 'accept' : ($action === 'followup' ? 'follow' : $action);
        $data['target_id'] = $id;
        unset($data['recorded_plan']);
        if ($kind === 'contact_records') $data['followup_id'] = (int) $row->plan_id;
        if (property_exists($row, 'planned_action')) {
            $data['next_plan'] = $row->planned_action;
            $plannedAt = $row->planned_at ? Carbon::parse($row->planned_at) : null;
            $currentPlan = $type === 'customer' || ($row->current_planned_at ?? null) === $row->planned_at;
            $data += $this->overdueFields($plannedAt, !$row->completed_at && (bool) ($row->is_active ?? true) && $currentPlan);
        }
        $data['allowed'] = $allowed;
        $data['action'] = !empty($allowed[$ability]) ? $action : 'view';
        return $data;
    }

    private function overdueFields(?Carbon $plannedAt, bool $pending): array
    {
        $overdue = $pending && $plannedAt && $plannedAt->isPast();
        $days = $overdue ? max(0, (int) $plannedAt->diffInDays(now())) : 0;
        return ['is_overdue' => $overdue, 'overdue_days' => $overdue ? $days : null,
            'overdue_less_than_day' => $overdue && $days === 0,
            'overdue_label' => $overdue ? ($days === 0 ? '不足1天' : $days.'天') : null];
    }

    private function metric(?int $count, string $kind): array { return ['count' => $count, 'can' => $count !== null, 'query' => ['kind' => $kind]]; }
    private function perPage(array $filters): int { return max(1, min(100, (int) ($filters['per_page'] ?? 10))); }
    private function observedOn(array $filters): Carbon { return isset($filters['observed_on']) ? Carbon::parse($filters['observed_on'])->startOfDay()->min(today()) : today(); }
    private function cutoff(array $filters): string { return $this->observedOn($filters)->isToday() ? now()->toDateTimeString() : $this->observedOn($filters)->addDay()->toDateTimeString(); }
    private function period(QueryBuilder $query, array $filters, string $column): void
    {
        if (!empty($filters['date_from'])) $query->where($column, '>=', $filters['date_from'].' 00:00:00');
        if (!empty($filters['date_to'])) $query->where($column, '<', Carbon::parse($filters['date_to'])->addDay()->toDateTimeString());
    }
}
