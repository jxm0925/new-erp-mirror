<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** 三个只读排班工具。模型决定目标月份和调整意图，服务端负责真实事实、计算与提交前校验。 */
final class AttendanceSchedulePlanner
{
    public const DAY_MARKERS = ['holiday_name', 'is_statutory_holiday', 'is_adjusted_workday', 'is_adjusted_rest'];

    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly AttendanceScheduleAndLedgerService $schedules,
    ) {}

    private function draft(int $department, mixed $month, object $actor, bool $readOnly = false): AttendanceScheduleDraft
    {
        $this->access->authorize($actor, $readOnly ? 'attendance.view' : 'attendance.schedule.manage', $department);
        $today = CarbonImmutable::now('Asia/Shanghai')->startOfMonth();
        if (!is_string($month) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)
            || $month < $today->subMonths(24)->format('Y-m') || $month > $today->addMonths(24)->format('Y-m')) {
            throw ValidationException::withMessages(['month' => '请提供本月前后 24 个月内的年月，格式为 YYYY-MM。']);
        }
        $calendar = $this->schedules->getMonthlySchedule($department, $month, $actor);
        abort_unless($readOnly || $calendar['can_manage'], 403, '当前部门没有排班管理权限。');
        // 只读本人没有编辑人标记，仍须限制上月末尾及统计，避免通过历史窗口读到同事的班次。
        if ($readOnly && $this->access->dataScope($actor) === 'self') {
            $calendar['editable_user_legacy_id'] = (int) $actor->legacy_id;
        }

        return new AttendanceScheduleDraft($calendar);
    }

    public function inspect(int $departmentLegacyId, string $month, object $actor, ?array $currentDraft = null): array
    {
        $draft = $this->draft($departmentLegacyId, $month, $actor, readOnly: true);
        $calendar = $draft->calendar;
        if (!$calendar['can_manage']) $currentDraft = null;
        $staff = $leaves = $days = $rules = [];
        foreach ($draft->members as $id => $member) {
            $person = Arr::only($member, ['user_legacy_id', 'user_name']);
            $staff[] = $person;
            $dates = array_keys($calendar['leave_conflicts'][$id] ?? []);
            if ($dates) {
                sort($dates);
                $leaves[] = $person + ['dates' => $dates];
            }
        }
        foreach ($draft->saved as $date => $day) {
            $days[] = [
                'date' => $date, 'weekday' => '周'.['日', '一', '二', '三', '四', '五', '六'][CarbonImmutable::parse($date)->dayOfWeek],
                'day_type' => $day['day_type'], 'occupied_roles' => $day['occupied_roles'],
                'role_headcounts' => $day['role_headcounts'],
                'has_custom_headcount' => (bool) ($day['has_custom_headcount'] ?? false),
                'existing_schedules' => array_map(static fn (array $row) =>
                    AttendanceScheduleAndLedgerService::editable($row)
                    + ['user_name' => $row['user_name'], 'comp_settled' => (bool) $row['comp_settled']], $day['schedules']),
            ] + array_filter(Arr::only($day, self::DAY_MARKERS), static fn ($value) => $value !== null && $value !== false);
        }
        foreach ($calendar['rules'] as $rule) {
            // 日类型已包含调休和节假日。人数覆盖独立于日类型，保留具体日期方便核对来源。
            $rules[] = Arr::only($rule, ['version_no', 'effective_from', 'is_default_standard'])
                + Arr::only($rule['rule_json'] ?? [], ['workday_primary', 'workday_secondary', 'rest_day_primary',
                    'rest_day_secondary', 'custom_headcounts', 'promo', 'comp_leave', 'rest_schedule']);
        }
        $self = $calendar['editable_user_legacy_id'];
        $result = [
            'department_name' => $this->access->department($departmentLegacyId)->name,
            'month' => $month, 'today' => $calendar['today'], 'self_only' => (bool) $self,
            'editable_user_legacy_id' => $self, 'staff' => $staff, 'days' => $days,
            'approved_leaves' => $leaves, 'history_window' => $calendar['history_window'],
            'history_stats' => $calendar['history_stats'],
            'previous_month_tail' => $this->previousMonthTail($departmentLegacyId, $month, $self),
            'effective_rules' => $rules, 'effective_rest_summary' => $calendar['effective_rest_summary'],
        ];
        if ($draft->restore($currentDraft, referenceOnly: true)) {
            $result['current_draft_days'] = $draft->toolDays();
        } elseif (($currentDraft['month'] ?? null) === $month) {
            $result['warning'] = '该月未保存的草案已过期，当前展示的是最新已保存排班。';
        }

        return $result;
    }

    private function previousMonthTail(int $department, string $month, ?int $self): array
    {
        $start = CarbonImmutable::parse($month.'-01');
        $rows = DB::table('erp_attendance_duty_schedules')->where('department_legacy_id', $department)
            ->when($self, static fn ($query) => $query->where('user_legacy_id', $self))
            ->whereBetween('duty_date', [$start->subDays(5)->toDateString(), $start->subDay()->toDateString()])
            ->orderBy('duty_date')->orderBy('id')
            ->get(['duty_date', 'user_legacy_id', 'user_name', 'duty_role', 'campaign_name', 'remark'])
            ->groupBy('duty_date');

        $days = [];
        for ($i = 5; $i > 0; $i--) {
            $date = $start->subDays($i)->toDateString();
            $days[] = ['date' => $date, 'schedules' => $rows->get($date, collect())
                ->map(static fn ($row) => Arr::except((array) $row, ['duty_date']))->all()];
        }

        return $days;
    }

    public function submit(int $departmentLegacyId, array $args, object $actor, ?array $currentDraft): array
    {
        $draft = $this->draft($departmentLegacyId, $args['month'] ?? null, $actor);
        $data = Validator::make($args, [
            'mode' => 'required|in:full,patch', 'summary' => 'required|string',
        ])->validate();
        // patch 叠加上次未保存的修改；full 以正式月历为底。模型漏掉的日期不能被默认为清空，
        // 清空某日必须明确传该日 schedules: []，因此排本月时无需重新转录历史日期。
        $draft->restore($currentDraft, versionsOnly: $data['mode'] === 'full');
        $draft->apply($args);

        return $draft->review(trim($data['summary']));
    }

    /** 规则刚保存时只重做审核稿，不调用模型，不保存排班。人工仍须核对新的日类型和变动日。 */
    public function reviewAfterRule(int $dept, array $payload, object $actor): array
    {
        $this->access->authorize($actor, 'attendance.rule.manage', $dept);
        $draft = $this->draft($dept, $payload['month'] ?? null, $actor);
        $data = Validator::make($payload, [
            'saved_rule_id' => 'required|integer|min:1',
            'days.*.rule_id' => 'present|nullable|integer|min:1',
            'days.*.day_type' => 'required|in:workday,rest_day,holiday',
        ] + AttendanceScheduleAndLedgerService::dayValidationRules())->validate();
        $originals = [];
        if (isset($payload['original_days'])) {
            $original = Validator::make(['days' => $payload['original_days']],
                AttendanceScheduleAndLedgerService::dayValidationRules())->validate();
            $originals = array_column($original['days'], null, 'date');
        }
        $warnings = [];
        foreach ($data['days'] as &$day) {
            $date = $day['date'];
            $latest = $draft->saved[$date] ?? null;
            abort_unless($latest, 422, '排班日期不属于所选月份。');
            // 仅允许切到本次保存的版本。其他人的规则和排班变化交给 restore 拒绝，绝不盲换整月锁。
            if ((int) $latest['rule_id'] !== (int) $data['saved_rule_id']) continue;
            // 历史重算会重建同一批排班并推进日锁。只在原始日历所有可编辑字段与重算后仍完全一致时重新试算，
            // 包括人员、岗位、活动、备注及特例。新草案仍须人工审核，正式写入时会再次检查锁。
            $original = $originals[$date] ?? null;
            if ($original && (int) $original['lock_version'] === (int) $day['lock_version']
                && (int) ($original['rule_id'] ?? null) === (int) $day['rule_id']
                && !AttendanceScheduleDraft::different($original['schedules'], $latest['schedules'])) {
                $day['lock_version'] = $latest['lock_version'];
            }
            $day['rule_id'] = $latest['rule_id'];
            if ($day['day_type'] !== $latest['day_type']) {
                $warnings[] = $date.' 的日类型已变化，请核对主副值安排。';
            }
        }
        unset($day);
        $draft->restore(['month' => $draft->calendar['month'], 'days' => $data['days']]);
        $review = $draft->review('已按最新生效日历重新核对原草案，请审核后再保存。');
        $review['warnings'] = [...$warnings, ...$review['warnings']];

        return $review;
    }

    public function compute(int $departmentLegacyId, array $args, object $actor): array
    {
        $draft = $this->draft($departmentLegacyId, $args['month'] ?? null, $actor);
        $input = $this->validateOptions($draft, $args);
        $people = $this->rotation($draft, $input);
        $bases = $this->bases($people, $draft->calendar['history_stats']);
        $unavailable = $draft->calendar['leave_conflicts'];
        $dates = array_combine(range(1, count($draft->days)), array_keys($draft->days));
        foreach ($input['unavailable'] ?? [] as $entry) {
            foreach ($entry['days'] as $n) $unavailable[$entry['user_legacy_id']][$dates[$n]] = true;
        }
        $campaigns = [];
        foreach ($input['campaigns'] ?? [] as $campaign) {
            for ($n = $campaign['start_day']; $n <= $campaign['end_day']; $n++) {
                if (isset($campaigns[$n]) && $campaigns[$n] !== $campaign['name']) {
                    throw ValidationException::withMessages(['campaigns' => $n.' 日有多个活动，请明确各自值班人员后直接提交该日草案。']);
                }
                $campaigns[$n] = $campaign['name'];
            }
        }

        $locked = $open = [];
        $days = $draft->days;
        $pinned = array_column($input['pinned_days'] ?? [], null, 'day');
        foreach ($dates as $n => $date) {
            if (($input['lock_past_days'] ?? true) && $date < $draft->calendar['today']) {
                $locked[] = $date;
                continue;
            }
            [$open[$date], $days[$date]['schedules']] = $this->prepareDay(
                $days[$date], $input, $pinned[$n] ?? [], $campaigns[$n] ?? null, $people, $unavailable
            );
        }
        $warnings = $this->balance($draft, $days, $people, $bases, $open, $unavailable, isset($input['start_after_user_id']));
        $stats = AttendanceScheduleAndLedgerService::scheduleStats($draft->members, $draft->days);
        foreach ($stats as $id => &$row) {
            $row['newcomer_baseline'] = $bases[$id]['newcomer_baseline'] ?? false;
        }
        unset($row);

        return [
            'month' => $draft->calendar['month'], 'days' => $draft->toolDays(), 'stats' => array_values($stats),
            'history_window' => $draft->calendar['history_window'], 'locked_dates' => $locked, 'warnings' => $warnings,
        ];
    }

    private function validateOptions(AttendanceScheduleDraft $draft, array $args): array
    {
        $user = ['integer', Rule::in(array_keys($draft->members))];
        $day = 'required|integer|between:1,'.count($draft->days);

        $count = 'sometimes|required|integer:strict|between:0,'.AttendanceRuleService::MAX_ROLE_HEADCOUNT;
        $pinnedList = 'sometimes|array|list|max:'.AttendanceRuleService::MAX_ROLE_HEADCOUNT;
        $input = Validator::make($args, [
            'workday_primary_count' => $count, 'workday_secondary_count' => $count,
            'rest_day_primary_count' => $count, 'rest_day_secondary_count' => $count,
            'user_legacy_ids' => 'sometimes|array|list', 'user_legacy_ids.*' => ['distinct', ...$user],
            'exclude_user_ids' => 'sometimes|array|list', 'exclude_user_ids.*' => $user,
            'start_after_user_id' => ['nullable', ...$user], 'lock_past_days' => 'sometimes|boolean',
            'unavailable' => 'sometimes|array|list', 'unavailable.*.user_legacy_id' => ['required', ...$user],
            'unavailable.*.days' => 'required|array|list', 'unavailable.*.days.*' => $day,
            'campaigns' => 'sometimes|array|list', 'campaigns.*.name' => 'required|string|max:80',
            'campaigns.*.start_day' => $day, 'campaigns.*.end_day' => $day.'|gte:campaigns.*.start_day',
            'pinned_days' => 'sometimes|array|list', 'pinned_days.*.day' => $day.'|distinct',
            'pinned_days.*.primary_user_id' => ['nullable', ...$user],
            'pinned_days.*.secondary_user_id' => ['nullable', ...$user],
            'pinned_days.*.primary_user_ids' => $pinnedList,
            'pinned_days.*.primary_user_ids.*' => ['required', ...$user],
            'pinned_days.*.secondary_user_ids' => $pinnedList,
            'pinned_days.*.secondary_user_ids.*' => ['required', ...$user],
            'pinned_days.*.promo_sales_user_ids' => 'sometimes|array|list',
            'pinned_days.*.promo_sales_user_ids.*' => $user, 'pinned_days.*.campaign_name' => 'nullable|string|max:80',
        ], [
            '*.in' => '请核对人员编号，必须是当前可排班的本部门在职员工。',
            'campaigns.*.end_day.gte' => '活动结束日期不能早于开始日期。',
        ], [
            'workday_primary_count' => '工作日主值人数',
            'workday_secondary_count' => '工作日副值人数',
            'rest_day_primary_count' => '休息日主值人数',
            'rest_day_secondary_count' => '休息日副值人数',
            'pinned_days.*.primary_user_ids' => '指定主值人员',
            'pinned_days.*.secondary_user_ids' => '指定副值人员',
            'pinned_days.*.primary_user_ids.*' => '主值员工编号',
            'pinned_days.*.secondary_user_ids.*' => '副值员工编号',
        ])->validate();

        // 模型工具的参数不经过 HTTP 空串转换，非必填的 array 规则可能跳过空串。空列表合法，空串不合法。
        if (!is_array($input['pinned_days'] ?? [])) {
            throw ValidationException::withMessages(['pinned_days' => '指定日期必须是列表。']);
        }
        foreach ($input['pinned_days'] ?? [] as $index => $pins) {
            if (Arr::hasAny($pins, ['primary_user_id', 'secondary_user_id'])
                && Arr::hasAny($pins, ['primary_user_ids', 'secondary_user_ids'])) {
                throw ValidationException::withMessages([
                    'pinned_days' => $pins['day'].' 日指定主副值请统一使用单人字段或多人数组，不能同时传入。',
                ]);
            }
            foreach (['primary', 'secondary', 'promo_sales'] as $role) {
                $key = $role.'_user_ids';
                if (!is_array($pins[$key] ?? [])) {
                    throw ValidationException::withMessages(['pinned_days' => $pins['day'].' 日指定'.AttendanceScheduleDraft::ROLES[$role].'人员必须是列表。']);
                }
                if ($role === 'promo_sales') continue;
                $single = $pins[$role.'_user_id'] ?? null;
                $pins[$key] = array_map('intval', $pins[$key] ?? ($single === null ? [] : [$single]));
                $input['pinned_days'][$index][$key] = $pins[$key];
            }
            // Laravel 通配符 distinct 会把不同日期的同一员工也判重。这里只对当日普通班次去重。
            $ids = [...$pins['primary_user_ids'], ...$pins['secondary_user_ids']];
            if (count(array_unique($ids)) !== count($ids)) {
                throw ValidationException::withMessages(['pinned_days' => $pins['day'].' 日同一人不能重复排班或兼任主副值。']);
            }
        }

        return $input;
    }

    private function rotation(AttendanceScheduleDraft $draft, array $input): array
    {
        $ids = !empty($input['user_legacy_ids']) ? array_map('intval', $input['user_legacy_ids']) : array_keys($draft->members);
        if (isset($input['start_after_user_id'])) {
            // 先在指定顺序中寻找上次轮到的人，转动起点后再排除本月不参加的员工。
            $after = (int) $input['start_after_user_id'];
            $index = array_search($after, $ids, true);
            if ($index === false) {
                // 指定名单已经去掉上月末值班人时，按真实花名册顺序找下一位在名单内的员工。
                $directory = array_keys($draft->members);
                $offset = array_search($after, $directory, true) + 1;
                $following = array_intersect([...array_slice($directory, $offset), ...$directory], $ids);
                $offset = array_search(reset($following), $ids, true);
            } else {
                $offset = $index + 1;
            }
            $ids = [...array_slice($ids, $offset), ...array_slice($ids, 0, $offset)];
        }
        $people = [];
        foreach (array_diff($ids, $input['exclude_user_ids'] ?? []) as $id) $people[$id] = $draft->members[$id];
        if (!$people) throw ValidationException::withMessages(['user_legacy_ids' => '当前没有可参与轮值的在职员工。']);

        return $people;
    }

    /** 新人只在排序时借用参排老员工的浮点均值，不把均值记入历史或本月实绩。 */
    private function bases(array $people, array $history): array
    {
        $selected = array_intersect_key(array_column($history, null, 'user_legacy_id'), $people);
        $experienced = array_filter($selected, static fn ($person) => $person['total'] > 0);
        $averages = [];
        foreach (['primary', 'secondary', 'sunday', 'rest_day', 'promo_sales', 'promo_support', 'total'] as $key) {
            $averages[$key] = $experienced ? array_sum(array_column($experienced, $key)) / count($experienced) : 0;
        }
        foreach ($selected as $id => &$person) {
            $person['newcomer_baseline'] = $experienced && !isset($experienced[$id]);
            if ($person['newcomer_baseline']) $person = $averages + $person;
        }
        unset($person);

        return $selected;
    }

    /** 先放入用户指定的班次和保留的活动，余额在整月固定安排的基础上拉平。 */
    private function prepareDay(
        array $day, array $input, array $pins, ?string $campaign, array $people, array $unavailable
    ): array {
        $date = $day['date'];
        $workday = $day['day_type'] === 'workday';
        $targets = [
            'primary' => $input[$workday ? 'workday_primary_count' : 'rest_day_primary_count'] ?? $day['role_headcounts']['primary'],
            'secondary' => $input[$workday ? 'workday_secondary_count' : 'rest_day_secondary_count'] ?? $day['role_headcounts']['secondary'],
        ];
        $open = $items = [];
        foreach ($targets as $role => $target) {
            $ids = $pins[$role.'_user_ids'] ?? [];
            foreach ($ids as $id) {
                $items[] = ['user_legacy_id' => $id, 'duty_role' => $role];
            }
            // 临时覆盖只改变本次自动补位数，不能绕过个人编辑的实际名额限制。
            $otherCount = $day['other_role_counts'][$role] ?? 0;
            $open[$role] = in_array($role, $day['occupied_roles'], true)
                ? 0 : max(0, $target - count($ids) - $otherCount);
        }
        $campaign = $pins['campaign_name'] ?? $campaign;
        if (isset($pins['promo_sales_user_ids'])) {
            foreach ($pins['promo_sales_user_ids'] as $id) {
                $item = ['user_legacy_id' => $id, 'duty_role' => 'promo_sales'];
                if ($campaign !== null) $item['campaign_name'] = $campaign;
                $items[] = $item;
            }
        } elseif ($campaign !== null) {
            $open['promo_sales'] = $campaign;
        }
        foreach ($items as $item) {
            $id = $item['user_legacy_id'];
            if (!isset($people[$id]) || isset($unavailable[$id][$date])) {
                throw ValidationException::withMessages([
                    'pinned_days' => $date.' 指定人员未参排、请假或不可排，请核对并调整代班人。',
                ]);
            }
        }
        // 保留未要求重排的活动和所有支援，参与整月统计与当日避让。
        $keepSales = !isset($pins['promo_sales_user_ids']) && $campaign === null;
        foreach ($day['schedules'] as $row) {
            if ($row['duty_role'] === 'promo_support' || ($keepSales && $row['duty_role'] === 'promo_sales')) $items[] = $row;
        }

        return [$open, $items];
    }

    private function balance(
        AttendanceScheduleDraft $draft, array $days, array $people, array $bases, array $open, array $unavailable, bool $startAfter
    ): array {
        $warnings = [];
        $stats = AttendanceScheduleAndLedgerService::scheduleStats($people, $days);
        // 近三个月真实最后值班日已覆盖上月月末。锁定日和指定日计入整月次数，
        // 但仅当按日期推进到当日时才更新最后值班日，避免未来的指定班次盖掉昨天。
        $last = array_map(static fn ($row) => $row['last_dates'], $bases);
        $positions = array_flip(array_keys($people));
        $cursor = 0;
        foreach ($days as $date => $day) {
            $when = CarbonImmutable::parse($date);
            $yesterday = $when->subDay()->toDateString();
            $tomorrow = $days[$when->addDay()->toDateString()]['schedules'] ?? [];
            $nextPrimaryIds = collect($tomorrow)->where('duty_role', 'primary')->pluck('user_legacy_id')->flip()->all();
            $regular = $promo = [];
            foreach ($day['schedules'] as $row) {
                if (str_starts_with($row['duty_role'], 'promo_')) $promo[$row['user_legacy_id']] = true;
                else $regular[$row['user_legacy_id']] = true;
            }

            foreach ($this->openSlots($open[$date] ?? []) as $role => $campaign) {
                $best = $bestRank = null;
                foreach ($positions as $id => $position) {
                    if (isset($unavailable[$id][$date])) continue;
                    if ($role === 'promo_sales' ? isset($promo[$id]) : isset($regular[$id])) continue;
                    $base = $bases[$id];
                    $current = $stats[$id];
                    $lastDate = $last[$id][$role] ?? '';
                    $distance = ($position - $cursor + count($people)) % count($people);
                    $rank = [
                        $role === 'primary' && ($lastDate === $yesterday || isset($nextPrimaryIds[$id])),
                        $role === 'primary' && $startAfter ? $distance : 0,
                        isset($regular[$id]) || isset($promo[$id]),
                        $when->isSunday() ? $base['sunday'] + $current['sunday'] : 0,
                        $day['day_type'] !== 'workday' ? $base['rest_day'] + $current['rest_day'] : 0,
                        $base[$role] + $current[$role], $base['total'] + $current['total'],
                        $role === 'primary' ? $distance : 0, $lastDate,
                    ];
                    if ($best === null || $rank < $bestRank) {
                        $best = $id;
                        $bestRank = $rank;
                    }
                }
                if ($best === null) {
                    $warnings[] = $date.' 缺少可排的'.AttendanceScheduleDraft::ROLES[$role].'人员。';
                    continue;
                }
                if ($bestRank[0]) $warnings[] = $date.' 仅有连续主值人员可选，请核对。';
                $item = ['user_legacy_id' => $best, 'duty_role' => $role];
                if ($campaign !== null) $item['campaign_name'] = $campaign;
                $day['schedules'][] = $item;
                $stats[$best][$role]++;
                $stats[$best]['total']++;
                if (!isset($regular[$best]) && !isset($promo[$best])) {
                    if ($when->isSunday()) $stats[$best]['sunday']++;
                    if ($day['day_type'] !== 'workday') $stats[$best]['rest_day']++;
                }
                if ($role === 'promo_sales') $promo[$best] = true;
                else $regular[$best] = true;
            }
            if (isset($open[$date])) {
                // 必须等固定人选和自动补位全部确定后再匹配原特例。先匹配单个指定人会把原主值的备注复制给新增主值。
                $draft->replace($date, array_filter($day['schedules'], static fn ($row) => $row['duty_role'] !== 'promo_support'));
            }
            foreach ($day['schedules'] as $row) {
                $id = $row['user_legacy_id'];
                $last[$id][$row['duty_role']] = $date;
                if ($row['duty_role'] === 'primary' && isset($open[$date], $positions[$id])) {
                    $cursor = ($positions[$id] + 1) % count($people);
                    $startAfter = false;
                }
            }
        }

        return array_values(array_unique($warnings));
    }

    private function openSlots(array $open): iterable
    {
        foreach ($open as $role => $value) {
            if ($role === 'promo_sales') {
                yield $role => $value;
                continue;
            }
            for ($i = 0; $i < $value; $i++) yield $role => null;
        }
    }
}
