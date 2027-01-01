<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\DingTalk\DingTalkConfigService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class AttendanceScheduleAndLedgerService
{
    use AttendanceReports;

    private const ROSTER = 'erp_attendance_duty_schedules';
    private const FIELDS = ['user_legacy_id', 'duty_role', 'campaign_name', 'override_comp_days', 'override_early_leave_minutes', 'remark'];

    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly AttendanceRuleService $rules,
        private readonly AttendanceLedgerService $ledger,
        private readonly AttendanceSyncAndEvaluateService $evaluation,
        private readonly DingTalkConfigService $config,
    ) {}

    public function getMonthlySchedule(int $departmentLegacyId, string $month, object $actor): array
    {
        $this->access->authorize($actor, 'attendance.view', $departmentLegacyId);
        $this->access->department($departmentLegacyId);
        Validator::make(compact('month'), ['month' => 'required|date_format:Y-m'])->validate();
        $start = CarbonImmutable::parse($month.'-01');
        $end = $start->endOfMonth();
        $from = $start->toDateString();
        $to = $end->toDateString();
        $historyStart = $start->subMonths(3);
        $window = ['from' => $historyStart->toDateString(), 'to' => $start->subDay()->toDateString(), 'months' => 3];
        $self = $this->access->dataScope($actor) === 'self';
        $manage = in_array($departmentLegacyId,
            array_column($this->access->visibleDepartments($actor, 'attendance.schedule.manage'), 'legacy_id'), true);
        $manageRule = in_array($departmentLegacyId,
            array_column($this->access->visibleDepartments($actor, 'attendance.rule.manage'), 'legacy_id'), true);
        $editorId = $manage && $this->access->rowScope($actor, 'attendance.schedule.manage') === 'self'
            ? (int) $actor->legacy_id : null;
        $staff = $this->access->staff($actor, $departmentLegacyId)->orderBy('user_legacy_id')
            ->get(['user_legacy_id', 'user_name', 'department_legacy_id', 'department_name'])
            ->map(fn ($row) => (array) $row)->all();
        // 乐观锁要涵盖未来及停用版本。先读版本再读日历，并发发版最多触发刷新，不能拿新锁覆盖旧页面。
        $companyVersion = $this->config->companyCalendarVersion();
        $this->rules->resetCalendarCache();
        $ruleVersion = (int) DB::table('erp_attendance_duty_rules')->where('department_legacy_id', $departmentLegacyId)
            ->max('version_no');
        $byDate = $this->rules->effectiveRuleCalendar($departmentLegacyId, $historyStart, $end);
        $history = $this->historyStats($departmentLegacyId, $staff, $window, $byDate);
        $query = DB::table(self::ROSTER)->whereBetween('duty_date', [$from, $to]);
        // 个人轮排只扣减他人已占名额，不扩大同事排班明细的可见范围。
        $otherCounts = $editorId
            ? $this->otherRoleCounts((clone $query)->where('department_legacy_id', $departmentLegacyId), $editorId)
            : collect();
        if ($self) {
            // 本人日历也应包含被其他部门借调的专项值班，但不返回其他同事或他部门规则。
            $query->where('user_legacy_id', $actor->legacy_id);
        } else {
            $query->where('department_legacy_id', $departmentLegacyId);
        }
        $rows = $query->orderBy('duty_date')->orderBy('id')->get();
        $this->refreshEstimates($rows, $departmentLegacyId, $byDate, $start, $end);
        $grouped = $rows->groupBy('duty_date');
        $localIds = array_column($staff, 'user_legacy_id');
        $leaves = $this->leaveIndex(array_merge($localIds, $rows->pluck('user_legacy_id')->all()), $from, $to);
        // 外部门支援只提示本次支援当天有无冲突，不能下载其整月请假日历。
        $conflicts = array_intersect_key($leaves, array_flip($localIds));
        $days = $rules = $summaries = [];
        $today = now('Asia/Shanghai')->toDateString();
        $summaryDate = min($to, max($from, $today));
        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $date = $day->toDateString();
            $rule = $byDate[$date];
            $summary = $summaries[$rule['version_no']] ??= $this->rules->effectiveRestSummary($rule['rule_json']);
            $rules[$rule['version_no']] = Arr::only($rule, ['id', 'version_no', 'effective_from', 'is_default_standard']);
            // 单日编辑器需要所选部门的规则参数。本人只读月历不下发规则明细。
            if (!$self || $manage) $rules[$rule['version_no']]['rule_json'] = $rule['rule_json'];
            $items = [];
            $version = 0;
            foreach ($grouped->get($date, []) as $row) {
                $id = $row->user_legacy_id;
                if (isset($leaves[$id][$date])) $conflicts[$id][$date] = true;
                if ((int) $row->department_legacy_id === $departmentLegacyId && (!$editorId || (int) $id === $editorId)) {
                    $version = max($version, (int) $row->lock_version);
                }
                $items[] = Arr::only((array) $row, [...self::FIELDS, 'id', 'department_legacy_id', 'user_name',
                    'user_department_name', 'rule_id', 'computed_comp_days', 'comp_settled', 'lock_version']);
            }
            $headcounts = $this->rules->roleHeadcounts($date, $rule['rule_json']);
            $others = $otherCounts->get($date, []);
            $days[] = ['date' => $date, 'lock_version' => $version, 'schedules' => $items,
                'role_headcounts' => $headcounts, 'other_role_counts' => $others,
                'has_custom_headcount' => isset($rule['rule_json']['custom_headcounts'][$date]),
                'occupied_roles' => $editorId ? $this->occupiedRoles($headcounts, $others) : [],
                'effective_rest_summary' => $summary, 'rule_id' => $rule['id']]
                + $this->rules->dayInfo($date, $rule['rule_json']);
        }

        return ['department_legacy_id' => $departmentLegacyId, 'month' => $month, 'staff' => $staff,
            'today' => $today, 'history_window' => $window, 'history_stats' => $history,
            'rule_expected_version' => $ruleVersion, 'can_manage_rule' => $manageRule,
            'can_manage_company_calendar' => $this->access->canManageCompanyCalendar($actor),
            'company_calendar_version' => $companyVersion,
            'effective_rest_summary' => $summaries[$byDate[$summaryDate]['version_no']],
            'can_manage' => $manage, 'editable_user_legacy_id' => $editorId,
            'days' => $days, 'rules' => array_values($rules), 'leave_conflicts' => $conflicts,
            'stats' => array_values(self::scheduleStats($staff, $days))];
    }

    /** 调休不改写未结算排班。月历读取时按最新日历估算，已入账的数额仍取原记录。 */
    private function refreshEstimates(Collection $rows, int $dept, array $byDate, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $pending = $rows->where('comp_settled', false);
        if ($pending->isEmpty()) return;
        $key = static fn ($row) => $row->user_legacy_id.'/'.$row->duty_date;
        $groups = $pending->groupBy($key);
        // 同人同日可能还在其他部门支援，按结算口径一起算。借调明细不合并到可见月历，也不返回外部门规则。
        $other = DB::table(self::ROSTER)->where('department_legacy_id', '<>', $dept)
            ->whereIn('user_legacy_id', $pending->pluck('user_legacy_id')->unique())
            ->whereIn('duty_date', $pending->pluck('duty_date')->unique())
            ->get(['id', 'user_legacy_id', 'department_legacy_id', 'duty_date', 'duty_role', 'override_comp_days', 'comp_settled'])
            ->groupBy($key);
        $calendars = [$dept => $byDate];
        foreach ($groups as $group => $visible) {
            $all = $visible->where('department_legacy_id', $dept)->concat($other->get($group, []));
            if ($all->isEmpty() || $all->contains('comp_settled', true)) continue;
            $date = $visible->first()->duty_date;
            $terms = [];
            foreach ($all as $row) {
                $id = (int) $row->department_legacy_id;
                $calendars[$id] ??= $this->rules->effectiveRuleCalendar($id, $start, $end);
                $terms[$id] = $calendars[$id][$date];
            }
            $rule = $this->ledger->allocationRule($all, $terms);
            $amounts = $this->rules->dutyAllocation($date, $rule, $all->all())['amounts'];
            foreach ($visible as $row) $row->computed_comp_days = $amounts[$row->id] ?? $row->computed_comp_days;
        }
    }

    private function otherRoleCounts(Builder $query, int $editorId): Collection
    {
        return $query->where('user_legacy_id', '<>', $editorId)->whereIn('duty_role', ['primary', 'secondary'])
            ->get(['duty_date', 'duty_role'])->groupBy('duty_date')
            ->map(static fn (Collection $rows) => $rows->countBy('duty_role')->all());
    }

    private function occupiedRoles(array $headcounts, array $others): array
    {
        // 按规则遍历才能覆盖零名额且尚无人排班的岗位。
        return array_keys(array_filter($headcounts, static fn ($limit, $role) =>
            ($others[$role] ?? 0) >= $limit, ARRAY_FILTER_USE_BOTH));
    }

    private function historyStats(int $department, array $staff, array $window, array $byDate): array
    {
        // 只统计本部门、当前可见在职成员的历史，不能把其他部门的借调算进本部门的轮转基数。
        $rows = DB::table(self::ROSTER)->where('department_legacy_id', $department)
            ->whereBetween('duty_date', [$window['from'], $window['to']])
            ->whereIn('user_legacy_id', array_column($staff, 'user_legacy_id'))
            ->orderBy('duty_date')->get(['duty_date', 'user_legacy_id', 'duty_role'])->groupBy('duty_date');
        $stats = self::scheduleStats($staff, []);
        foreach ($rows as $date => $items) {
            self::accumulateDay($stats, [
                'date' => $date, 'day_type' => $this->rules->dayType($date, $byDate[$date]['rule_json']),
                'schedules' => $items->all(),
            ]);
        }
        // 月历默认按全员展示标记，选定轮值名单后由规划器重算虚拟均值，真实次数始终不变。
        $hasHistory = array_sum(array_column($stats, 'total')) > 0;
        foreach ($stats as $id => $person) {
            $stats[$id]['newcomer_baseline'] = $hasHistory && $person['total'] === 0;
        }

        return array_values($stats);
    }

    private static function emptyStats(array $person): array
    {
        return Arr::only($person, ['user_legacy_id', 'user_name'])
            + ['primary' => 0, 'secondary' => 0, 'promo_sales' => 0, 'promo_support' => 0,
                'sunday' => 0, 'rest_day' => 0, 'total' => 0, 'last_dates' => []];
    }

    /** 月历、历史和未保存草案共用同一统计口径，按员工编号索引，保留本月可见的支援记录。 */
    public static function scheduleStats(array $staff, array $days): array
    {
        $stats = [];
        foreach ($staff as $person) {
            $stats[$person['user_legacy_id']] = self::emptyStats($person);
        }
        foreach ($days as $day) self::accumulateDay($stats, $day);

        return $stats;
    }

    public static function accumulateDay(array &$stats, array $day): void
    {
        if (!$day['schedules']) return;
        $date = $day['date'];
        $sunday = CarbonImmutable::parse($date)->isSunday();
        $counted = [];
        foreach ($day['schedules'] as $item) {
            $row = (array) $item;
            $id = $row['user_legacy_id'];
            $role = $row['duty_role'];
            $stats[$id] ??= self::emptyStats($row);
            $stats[$id][$role]++;
            $stats[$id]['total']++;
            $stats[$id]['last_dates'][$role] = max($date, $stats[$id]['last_dates'][$role] ?? '');
            // 同人兼任活动和普通值班时，角色和总班次分别记，周日及非工作日按人天各记一次。
            if (isset($counted[$id])) continue;
            if ($sunday) $stats[$id]['sunday']++;
            if ($day['day_type'] !== 'workday') $stats[$id]['rest_day']++;
            $counted[$id] = true;
        }
    }

    private function leaveIndex(array $ids, string $from, string $to, bool $lock = false): array
    {
        $index = [];
        $leaves = DB::table('erp_attendance_approval_records')->whereIn('user_legacy_id', array_unique($ids))
            ->where('approval_type', 'leave')->where('status', 'COMPLETED')->where('result', 'agree')
            ->where('start_time', '<=', $to.' 23:59:59')->where('end_time', '>', $from.' 00:00:00')
            ->when($lock, fn ($query) => $query->sharedLock())
            ->get(['user_legacy_id', 'start_time', 'end_time']);
        foreach ($leaves as $leave) {
            $start = max($from, substr($leave->start_time, 0, 10));
            $end = min($to, CarbonImmutable::parse($leave->end_time)->subSecond()->toDateString());
            for ($date = CarbonImmutable::parse($start); $date->toDateString() <= $end; $date = $date->addDay()) {
                $index[$leave->user_legacy_id][$date->toDateString()] = true;
            }
        }

        return $index;
    }

    public function saveDaySchedule(int $departmentLegacyId, string $date, array $payload, object $actor): array
    {
        return $this->saveMonthlySchedules($departmentLegacyId, substr($date, 0, 7), [
            'days' => [['date' => $date] + $payload],
            'ignore_leave_conflict' => $payload['ignore_leave_conflict'] ?? false,
        ], $actor)['days'][0];
    }

    public static function dayValidationRules(): array
    {
        return [
            'days' => 'required|array|list|max:31', 'days.*.date' => 'required|date_format:Y-m-d|distinct',
            'days.*' => 'array', 'days.*.schedules.*' => 'array',
            'days.*.rule_id' => 'sometimes|nullable|integer|min:1',
            'days.*.lock_version' => 'required|integer|min:0', 'days.*.schedules' => 'present|array|list|max:200',
            'days.*.schedules.*.user_legacy_id' => 'required|integer|min:1',
            'days.*.schedules.*.duty_role' => 'required|in:primary,secondary,promo_sales,promo_support',
            'days.*.schedules.*.campaign_name' => 'nullable|string|max:80',
            'days.*.schedules.*.override_comp_days' => 'nullable|numeric|decimal:0,2|between:0,5',
            'days.*.schedules.*.override_early_leave_minutes' => 'nullable|integer|between:0,240',
            'days.*.schedules.*.remark' => 'nullable|string|max:255',
        ];
    }

    public function saveMonthlySchedules(int $departmentLegacyId, string $month, array $payload, object $actor): array
    {
        $this->access->authorize($actor, 'attendance.schedule.manage', $departmentLegacyId);
        $data = Validator::make(['month' => $month] + $payload, [
            'month' => 'required|date_format:Y-m', 'ignore_leave_conflict' => 'sometimes|boolean',
        ] + self::dayValidationRules())->validate();
        $days = collect($data['days'])->keyBy('date')->sortKeys();
        $dates = $days->keys()->all();
        foreach ($dates as $date) abort_unless(str_starts_with($date, $month.'-'), 422, '排班日期不属于所选月份。');

        return DB::transaction(function () use ($actor, $departmentLegacyId, $data, $days, $dates) {
            // 与规则发布保持相同的加锁顺序，等待期间发生的调休须参与名额校验和结算。
            $this->config->lockCompanyCalendarForReading();
            $this->rules->resetCalendarCache();
            // 空日没有可锁的排班行。以部门行串行化规则和排班写入，按统一账号顺序加锁后才读审批和余量。
            $this->access->department($departmentLegacyId, true);
            $this->access->authorize($actor, 'attendance.schedule.manage', $departmentLegacyId);
            $query = DB::table(self::ROSTER)->where('department_legacy_id', $departmentLegacyId)->whereIn('duty_date', $dates);
            $submitted = $days->pluck('schedules')->flatten(1)->pluck('user_legacy_id');
            $selfId = $this->access->rowScope($actor, 'attendance.schedule.manage') === 'self' ? (int) $actor->legacy_id : null;
            $otherCounts = collect();
            if ($selfId) {
                // 提交的是本人可编辑的部分，空数组也只能清除本人。部门锁下另核对他人已占用的主副值。
                abort_if($submitted->diff([$selfId])->isNotEmpty(), 403, '只能调整本人的排班。');
                $otherCounts = $this->otherRoleCounts((clone $query)->sharedLock(), $selfId);
                $query->where('user_legacy_id', $selfId);
            }
            $ids = $submitted->merge($query->pluck('user_legacy_id'))->unique()->all();
            $this->ledger->lockUsers($ids);
            $old = $query->lockForUpdate()->get()->groupBy('duty_date');
            // 员工转岗后原部门可能仍有未来普通班。按人加锁后核对，避免双发补休或阻塞年假统筹。
            $otherRegular = DB::table(self::ROSTER)->where('department_legacy_id', '<>', $departmentLegacyId)
                ->whereIn('duty_date', $dates)->whereIn('user_legacy_id', $submitted->unique())
                ->whereIn('duty_role', ['primary', 'secondary'])->sharedLock()
                ->get(['duty_date', 'user_legacy_id'])->groupBy('duty_date');
            $people = $this->access->directory()->whereIn('user_legacy_id', $ids)->get()->keyBy('user_legacy_id');
            $leaves = $this->leaveIndex($ids, min($dates), max($dates), true);
            $rules = $this->rules->effectiveRuleCalendar($departmentLegacyId,
                CarbonImmutable::parse(min($dates)), CarbonImmutable::parse(max($dates)));
            $conflicts = [];
            foreach ($days as $date => $day) {
                $current = $old->get($date, collect());
                abort_if((int) $current->max('lock_version') !== (int) $day['lock_version'], 409, $date.' 排班已变更，请刷新核对。');
                // 人工审核期间可能新发布规则，空白日的排班版本仍为 0。按审核时的规则一并核对，避免按另一套补休标准保存。
                $effectiveRule = $rules[$date];
                if (array_key_exists('rule_id', $day)) {
                    abort_if((int) $day['rule_id'] !== (int) $effectiveRule['id'], 409, $date.' 值班规则已变更，请刷新核对。');
                }
                $occupied = $selfId ? $this->occupiedRoles(
                    $this->rules->roleHeadcounts($date, $effectiveRule['rule_json']), $otherCounts->get($date, [])
                ) : [];
                $regular = $otherRegular->get($date)?->keyBy('user_legacy_id')->all() ?? [];
                $promo = $roleCounts = [];
                foreach ($day['schedules'] as $item) {
                    $id = (int) $item['user_legacy_id'];
                    $person = $people->get($id);
                    abort_unless($person, 422, '排班人员已离职或不存在。');
                    $role = $item['duty_role'];
                    abort_if($role !== 'promo_support' && (int) $person->department_legacy_id !== $departmentLegacyId,
                        403, '仅大促支援可以选择其他部门员工。');
                    if (str_starts_with($role, 'promo_')) {
                        abort_if(isset($promo[$id]), 422, $date.' 同一人不能重复安排大促值班。');
                        $promo[$id] = true;
                    } else {
                        abort_if(isset($regular[$id]), 422, $date.' 同一人不能重复排班或兼任主副值。');
                        abort_if(in_array($role, $occupied, true), 409, $date.' 该班次名额已满。');
                        $roleCounts[$role] = ($roleCounts[$role] ?? 0) + 1;
                        abort_if($roleCounts[$role] > AttendanceRuleService::MAX_ROLE_HEADCOUNT, 422,
                            $date.' 每个普通岗位每天最多安排 '.AttendanceRuleService::MAX_ROLE_HEADCOUNT.' 人。');
                        $regular[$id] = true;
                    }
                    if (isset($leaves[$id][$date])) $conflicts[] = ['date' => $date, 'user_legacy_id' => $id,
                        'user_name' => $person->user_name, 'duty_role' => $role];
                }
            }
            if ($conflicts && empty($data['ignore_leave_conflict'])) {
                throw new HttpResponseException(response()->json(['message' => '排班与已批准请假冲突，请确认是否继续。',
                    'error_code' => 'leave_conflict', 'conflicts' => $conflicts], 409));
            }
            $result = [];
            foreach ($days as $date => $day) {
                $result[] = $this->replaceDay($departmentLegacyId, $date, $old->get($date, collect()), $day['schedules'], $people, $actor, selfId: $selfId);
            }
            $this->access->log($actor, 'save_duty_schedules', $departmentLegacyId,
                ['before' => $old, 'after' => $result, 'confirmed_conflicts' => $conflicts]);

            return ['days' => $result];
        }, 3);
    }

    /** 预览差异和实际冲正均只对比可写内容，并统一数据库小数与请求数值的类型。 */
    public static function editable(array $row): array
    {
        $data = Arr::only($row, self::FIELDS) + array_fill_keys(self::FIELDS, null);
        $data['user_legacy_id'] = (int) $data['user_legacy_id'];
        if ($data['override_comp_days'] !== null) $data['override_comp_days'] = (float) $data['override_comp_days'];
        if ($data['override_early_leave_minutes'] !== null) $data['override_early_leave_minutes'] = (int) $data['override_early_leave_minutes'];
        ksort($data);

        return $data;
    }

    private function replaceDay(int $dept, string $date, Collection $old, array $items, Collection $people, object $actor, bool $force = false, ?int $selfId = null): array
    {
        $operator = $this->access->actor($actor);
        $previous = $old->groupBy('user_legacy_id');
        $next = collect($items)->groupBy('user_legacy_id');
        $changed = false;
        $version = (int) $old->max('lock_version');
        $query = DB::table(self::ROSTER)->where('department_legacy_id', $dept)->where('duty_date', $date);
        foreach (array_unique([...$previous->keys()->all(), ...$next->keys()->all()]) as $user) {
            $before = $previous->get($user, collect());
            $after = $next->get($user, collect())->map(fn ($row) => self::editable($row))->sortBy('duty_role')->values();
            if (!$force && $before->map(fn ($row) => self::editable((array) $row))->sortBy('duty_role')->values()->all() === $after->all()) continue;
            // 换人会使冻结的免扣、补贴和实际主副值分属不同员工。先撤销统筹，再调整并重提。
            if (($before->whereIn('duty_role', ['primary', 'secondary'])->isNotEmpty()
                || $after->whereIn('duty_role', ['primary', 'secondary'])->isNotEmpty())
                && $this->ledger->annualDutyDay((int) $user, $date)) {
                abort(409, $date.' 的主副值已纳入生效的年假统筹，请先撤销统筹再调整。');
            }
            $changed = true;
            $person = $people->get($user);
            if (!$person || ($before->isNotEmpty() && $person->department_name !== $before->first()->user_department_name)) {
                // 回算离职或转岗人员时用当时的归属，不能把历史冲正或借调补休记给现部门。
                $source = DB::table('erp_attendance_comp_leave_logs')->where('source_type', 'schedule')
                    ->whereIn('source_id', $before->pluck('id'))->where('change_type', 'duty_earn')->first();
                $person = $source ?? DB::table('erp_attendance_daily_records')->where('user_legacy_id', $user)
                    ->where('work_date', $date)->first() ?? $person;
                abort_unless($person, 409, '原排班人员已离职且无归属快照，请先核对历史记录。');
            }
            $oldIds = $before->pluck('id')->all();
            $dates = $this->ledger->reverse((int) $user, $oldIds, $actor);
            // 替换整组可同时处理“主值改人”和“删除大促后主值恢复原额度”，避免沿用旧幂等键吞掉新入账。
            if ($oldIds) (clone $query)->whereIn('id', $oldIds)->delete();
            foreach ($after as $input) {
                $newId = DB::table(self::ROSTER)->insertGetId($input + [
                    'department_legacy_id' => $dept, 'duty_date' => $date, 'user_name' => $person->user_name,
                    'user_department_name' => $person->department_name ?? $person->user_department_name ?? null,
                    'created_by' => $operator['id'], 'created_by_name' => $operator['name'], 'created_at' => now(),
                    'updated_by' => $operator['id'], 'updated_by_name' => $operator['name'], 'updated_at' => now(),
                ]);
                $version = max($version, (int) $newId - 1);
            }
            $related = $this->ledger->settleGroup($person, $date, $actor);
            if ($date <= now()->toDateString()) {
                $this->ledger->expire($person, $actor);
                foreach (array_unique([$date, ...$related, ...$dates]) as $affected) {
                    $this->evaluation->recalculate((int) $user, $affected, $actor);
                }
            }
        }
        // 整日编辑与个人编辑共用部门日版本，撤空本人后其余班次也必须让旧整日草稿失效。
        if ($changed) {
            if ($selfId) $version = max($version, (int) (clone $query)->max('lock_version'));
            $query->update(['lock_version' => ++$version]);
        }
        if ($selfId) $query->where('user_legacy_id', $selfId);
        $rows = $query->orderBy('id')->get();

        return ['date' => $date, 'lock_version' => $rows->isEmpty() ? 0 : $version, 'schedules' => $rows->all()];
    }

    /** 只由带二次确认的规则保存事务调用，绝不改动生效日前的排班和日表。 */
    public function recalculateFrom(int $dept, string $date, object $actor, ?string $until = null, ?array $onlyDates = null): void
    {
        $this->access->authorize($actor, 'attendance.rule.manage', $dept);
        $roster = DB::table(self::ROSTER)->where('department_legacy_id', $dept)->where('duty_date', '>=', $date)
            ->when($until, fn ($q) => $q->where('duty_date', '<', $until));
        $daily = DB::table('erp_attendance_daily_records')->where('department_legacy_id', $dept)->where('work_date', '>=', $date)
            ->when($until, fn ($q) => $q->where('work_date', '<', $until));
        // 快速调休只重算指定日及换班实际牵涉的补休，不冲正两个调整日之间的其他排班。
        // 仍按整批员工统一加锁，避免两个多日调整在相反的人员顺序上彼此等待。
        if ($onlyDates !== null) {
            $roster->whereIn('duty_date', $onlyDates);
            $daily->whereIn('work_date', $onlyDates);
        }
        $this->recalculateRecords($roster, $daily, $actor, false);
    }

    /** 仅在公司日历写入事务中调用。只有已确认历史重算时才回看关联的已结算主副值。 */
    public function recalculateCompanyDates(array $dates, object $actor): void
    {
        abort_unless($this->access->canManageCompanyCalendar($actor), 403, '没有全公司考勤日历管理权限。');
        if (DB::transactionLevel() === 0) throw new \LogicException('公司日历重算须在日历保存事务内执行。');
        $linked = min($dates) < now('Asia/Shanghai')->toDateString() ? $this->affectedMorningSources($dates) : [];
        $this->recalculateRecords(
            DB::table(self::ROSTER)->where(fn (Builder $q) => $q->whereIn('duty_date', $dates)->orWhereIn('id', $linked)),
            DB::table('erp_attendance_daily_records')->whereIn('work_date', $dates),
            $actor, true
        );
    }

    /** 调整的是补休日时，主副值来源可能在上月。依据已核销流水或冻结目标日找出真正需要改期的来源。 */
    private function affectedMorningSources(array $dates): array
    {
        $from = min($dates);
        $previous = array_map(static fn ($date) => CarbonImmutable::parse($date)->subDay()->toDateString(), $dates);
        $uses = DB::table('erp_attendance_comp_leave_logs as used')->where('used.source_type', 'schedule')
            ->where('used.change_type', 'next_morning_use')->where('used.work_date', '>=', $from)
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('erp_attendance_comp_leave_logs as undo')
                ->whereRaw("undo.source_key = CONCAT('reversal:', used.id, ':next_morning_use')"))
            ->select(['used.source_id', 'used.work_date']);
        $rows = DB::table(self::ROSTER.' as s')
            ->join('erp_attendance_duty_rules as r', 'r.id', '=', 's.rule_id')
            ->leftJoinSub($uses, 'u', 'u.source_id', '=', 's.id')
            ->leftJoin('erp_attendance_daily_records as d', fn ($join) => $join
                ->on('d.user_legacy_id', '=', 's.user_legacy_id')->on('d.work_date', '=', 's.duty_date'))
            ->whereIn('s.duty_role', ['primary', 'secondary'])->where('s.comp_settled', true)->where('s.computed_comp_days', '>', 0)
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(r.rule_json, CONCAT('$.workday_', s.duty_role, '.comp_mode'))) = 'next_morning'")
            ->where('s.duty_date', '<', max($dates))->whereNotIn('s.duty_date', $dates)
            ->where(fn (Builder $q) => $q->whereNotNull('u.source_id')
                ->orWhereIn('s.duty_date', $previous) // 次日遇休转余额时，原本没有核销日。
                ->orWhereBetween('d.raw_snapshot_json->schedule->next_morning_date', [$from, '9999-12-31']))
            ->get(['s.id', 's.duty_date', 's.department_legacy_id', 's.duty_role', 's.override_comp_days',
                'r.rule_json', 'u.work_date as used_on', 'd.day_type',
                'd.raw_snapshot_json->schedule->next_morning_date as frozen_target']);
        $ids = [];
        foreach ($rows as $row) {
            if ($row->day_type !== null && $row->day_type !== 'workday') continue;
            $old = $row->used_on ?? $row->frozen_target;
            // 长跨度的离散选日只核算顺延路径经过目标日的班次。JSON null 在 MySQL 取出时可能是字符串。
            if ($this->rules->validDate($old)
                && !array_filter($dates, fn ($date) => $row->duty_date < $date && $date <= $old)) continue;
            $rule = json_decode($row->rule_json, true, flags: JSON_THROW_ON_ERROR);
            $next = $this->rules->benefits($row->duty_date, $rule, [$row])['morning_date'];
            // 改为休息日可能让旧核销顺延，恢复上班也可能把后续核销提前。不可冲正仅处在区间中间的其他排班。
            if ($old !== $next && (in_array($old, $dates, true) || in_array($next, $dates, true))) {
                $ids[] = $row->id;
            }
        }

        return $ids;
    }

    private function recalculateRecords(Builder $roster, Builder $daily, object $actor, bool $company): void
    {
        // 同人可能跨部门支援，先合并锁定整批员工，再分部门、日期替换排班，不能分部门反复取锁。
        $ids = $roster->pluck('user_legacy_id')->merge($daily->distinct()->pluck('user_legacy_id'))->unique()->all();
        if (!$ids) return;
        $this->ledger->lockUsers($ids);
        $people = $this->access->directory()->whereIn('user_legacy_id', $ids)->get()->keyBy('user_legacy_id');
        $days = $roster->orderBy('duty_date')->orderBy('department_legacy_id')->orderBy('id')
            ->lockForUpdate()->get()->groupBy(['duty_date', 'department_legacy_id']);
        foreach ($days as $day => $departments) {
            foreach ($departments as $dept => $rows) {
                // 公司调休不产生新的部门 rule_id，仍需强制冲回原账、重算补休并刷新结算快照。
                if (!$company) {
                    $rule = $this->rules->getEffectiveRule($dept, $day);
                    if ($rows->every(fn ($row) => $row->rule_id === $rule['id'])) continue;
                }
                $this->replaceDay($dept, $day, $rows, $rows->map(fn ($row) => (array) $row)->all(), $people, $actor, force: true);
            }
        }
        foreach ($daily->orderBy('user_legacy_id')->orderBy('work_date')->get(['user_legacy_id', 'work_date']) as $row) {
            $this->evaluation->recalculate((int) $row->user_legacy_id, $row->work_date, $actor);
        }
    }

    private function validateCompAdjustment(array $payload, object $actor): array
    {
        $this->access->authorize($actor, 'attendance.verify');
        $input = Validator::make($payload, [
            'department_legacy_id' => 'nullable|integer|min:1',
            'user_legacy_id' => 'required|integer|min:1', 'change_days' => 'required|numeric|decimal:0,2|between:-5,5|not_in:0',
            'reason' => 'required|string|max:500', 'expires_at' => 'nullable|date_format:Y-m-d|after_or_equal:today',
            'expected_balance' => 'sometimes|numeric|decimal:0,2',
            'expected_last_log_id' => 'sometimes|integer|min:0',
        ])->validate();
        abort_if((float) $input['change_days'] === 0.0 || trim($input['reason']) === '', 422, '请填写非零调整天数和原因。');
        abort_if($input['change_days'] < 0 && !empty($input['expires_at']), 422, '扣减补休不能指定到期日。');

        return $input;
    }

    private function adjustmentSnapshot(int $user): array
    {
        $last = DB::table('erp_attendance_comp_leave_logs')->where('user_legacy_id', $user)->max('id');

        return ['expected_last_log_id' => (int) $last, 'expected_balance' => $this->ledger->balances([$user])[$user]['balance']];
    }

    public function previewCompAdjustment(array $payload, object $actor): array
    {
        $input = $this->validateCompAdjustment($payload, $actor);
        $person = $this->adjustmentTarget($input, $actor);
        $input['department_legacy_id'] = $person->department_legacy_id;

        return [$person, $this->adjustmentSnapshot((int) $person->user_legacy_id) + $input];
    }

    private function adjustmentTarget(array $input, object $actor): object
    {
        $dept = isset($input['department_legacy_id']) ? (int) $input['department_legacy_id'] : null;
        $person = $this->access->staff($actor, $dept, 'attendance.verify')->where('user_legacy_id', $input['user_legacy_id'])->first();
        abort_unless($person, 403, '无权调整该员工的补休。');
        $this->access->authorize($actor, 'attendance.verify', $person->department_legacy_id);

        return $person;
    }

    public function adjustCompLeave(array $payload, object $actor): array
    {
        $input = $this->validateCompAdjustment($payload, $actor);

        return DB::transaction(function () use ($input, $actor) {
            $user = (int) $input['user_legacy_id'];
            $this->ledger->lockUsers([$user]);
            $person = $this->adjustmentTarget($input, $actor);
            // 人工调账没有业务来源幂等键。历史审核卡重复点击、跨日过期或新流水改变余额时，须在员工锁内拒绝旧预览。
            if (isset($input['expected_last_log_id']) || isset($input['expected_balance'])) {
                $current = $this->adjustmentSnapshot($user);
                abort_unless(isset($input['expected_last_log_id'], $input['expected_balance'])
                    && (int) $input['expected_last_log_id'] === $current['expected_last_log_id']
                    && (float) $input['expected_balance'] === (float) $current['expected_balance'],
                    409, '补休账本已变化，请刷新余额后重新生成调账草案。');
            }
            $id = $this->ledger->adjust($person, $actor, $input);
            $this->access->log($actor, 'adjust_comp_leave', $id, $input);

            return (array) DB::table('erp_attendance_comp_leave_logs')->find($id);
        });
    }
}
