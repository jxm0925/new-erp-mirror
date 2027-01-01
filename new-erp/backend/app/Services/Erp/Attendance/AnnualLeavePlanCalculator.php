<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\DingTalk\DingTalkConfigService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** 草稿和生效走同一套逐人计算。已生效的明细只能读取快照，不能随排班或工龄漂移。 */
final class AnnualLeavePlanCalculator
{
    public function __construct(
        private readonly ChinaStatutoryHolidayService $holidays,
        private readonly DingTalkConfigService $config,
        private readonly DingTalkAttendanceProfileService $profiles,
        private readonly AttendanceRuleService $attendance,
        private readonly AnnualLeaveBook $book,
    ) {}

    public function dayModes(string $from, string $to, array $choices): array
    {
        $start = CarbonImmutable::parse($from, 'UTC');
        $end = CarbonImmutable::parse($to, 'UTC');
        abort_if($start > $end || $start->diff($end)->days >= 45, 422, '放假起止日期须按先后顺序填写，含首尾共 1 至 45 天。');
        // 法定假查询只支持此区间，超出后返回空。不能把未能识别的法定假当作可扣年假日。
        abort_if($start->year < 1901 || $end->year > 2099, 422, '日期超出法定节假日日历支持范围。');
        $modes = [];
        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $date = $day->toDateString();
            if ($day->isSunday() || $this->holidays->lookup($date)) continue;
            $modes[$date] = $choices[$date] ?? 'welfare';
        }
        $invalid = array_diff_key($choices, $modes);
        if ($invalid) abort(422, array_key_first($invalid).' 不在可调整日期内，法定假和周日不能指定放假类型。');

        return $modes;
    }

    /** 已生效的日历也展示当前排班。必须先按人员权限裁剪，不能通过班次列表看到其他员工的姓名。 */
    public function days(object $plan, array $userIds, bool $lock = false): array
    {
        $modes = json_decode($plan->day_modes_json, true, flags: JSON_THROW_ON_ERROR);
        $calendar = $this->config->scheduleConfig();
        $schedules = DB::table('erp_attendance_duty_schedules')
            ->whereIn('user_legacy_id', $userIds)->whereBetween('duty_date', [$plan->start_date, $plan->end_date])
            ->orderBy('user_legacy_id')->orderBy('duty_date')->orderBy('id')
            ->when($lock, fn (Builder $q) => $q->lockForUpdate())
            ->get(['id', 'duty_date', 'duty_role', 'user_legacy_id', 'user_name'])->groupBy('duty_date');
        $days = [];
        $end = CarbonImmutable::parse($plan->end_date, 'UTC');
        for ($day = CarbonImmutable::parse($plan->start_date, 'UTC'); $day <= $end; $day = $day->addDay()) {
            $date = $day->toDateString();
            $holiday = $this->holidays->lookup($date);
            $company = $this->attendance->dayInfo($date, [], $calendar);
            $duties = [];
            foreach ($schedules->get($date, []) as $schedule) {
                $duties[] = [
                    'schedule_id' => (int) $schedule->id, 'role' => $schedule->duty_role,
                    'user_legacy_id' => (int) $schedule->user_legacy_id, 'user_name' => $schedule->user_name,
                ];
            }
            $days[] = [
                'date' => $date, 'weekday' => $day->dayOfWeekIso,
                'mode' => $holiday ? 'statutory' : ($day->isSunday() ? 'sunday' : ($modes[$date] ?? 'welfare')),
                'locked' => $holiday !== null || $day->isSunday(), 'statutory_name' => $holiday['name'] ?? null,
                'company_day_type' => $company['day_type'], 'company_day_source' => $company['day_type_source'],
                'company_holiday_name' => $company['holiday_name'], 'duty_schedules' => $duties,
            ];
        }

        return $days;
    }

    public function calculate(object $plan, Collection $staff, array $days, array $rules, array $overrides, bool $lock = false): array
    {
        $summaries = $this->book->summaries($staff, (int) $plan->leave_year, $plan->end_date, $lock, $rules);
        $calendar = $this->config->scheduleConfig();
        $start = CarbonImmutable::parse($plan->start_date, 'Asia/Shanghai');
        $end = CarbonImmutable::parse($plan->end_date, 'Asia/Shanghai');
        $annualDays = array_filter($days, static fn ($day) => $day['mode'] === 'annual');
        $dutyIndex = [];
        foreach ($annualDays as $day) {
            foreach ($day['duty_schedules'] as $duty) {
                if (!in_array($duty['role'], ['primary', 'secondary'], true)) continue;
                $uid = $duty['user_legacy_id'];
                $date = $day['date'];
                // 同人同日只能享受一次主副值待遇。跨部门的重复排班必须回到原排班处理，不能随意取第一笔。
                abort_if(isset($dutyIndex[$uid][$date]), 422, $date.' '.$duty['user_name'].' 存在重复主副值排班，请先调整。');
                $dutyIndex[$uid][$date] = ['schedule_id' => $duty['schedule_id'], 'date' => $date, 'role' => $duty['role']];
            }
        }
        $departmentRules = $items = $exempt = $missing = $chargeDates = [];
        foreach ($staff as $person) {
            $uid = (int) $person->user_legacy_id;
            $facts = $summaries[$uid];
            if (($facts['hire_date'] && $facts['hire_date'] > $plan->end_date)
                || ($facts['resign_date'] && $facts['resign_date'] < $plan->start_date)) continue;
            if ($facts['social_missing']) $missing[] = $uid;

            // 同一部门整段日期只加载一次规则版本，个人周休仍以当下有效的钉钉绑定为准。
            $dept = (int) $person->department_legacy_id;
            $departmentRules[$dept] ??= $this->attendance->effectiveRuleCalendar($dept, $start, $end);
            $profile = $this->profiles->forUser($uid, $person->dingtalk_userid);
            $rest = $this->attendance->effectiveRestSummary($departmentRules[$dept][$plan->start_date]['rule_json'], $calendar, $profile);
            $base = $restDays = 0;
            $applicable = [];
            foreach ($days as $day) {
                $date = $day['date'];
                if (($facts['hire_date'] && $date < $facts['hire_date']) || ($facts['resign_date'] && $date > $facts['resign_date'])) {
                    $exempt[$uid][] = $date;
                    continue;
                }
                if ($day['mode'] !== 'annual') continue;
                if ($plan->respect_personal_rest_days
                    && $this->personalRest($date, $departmentRules[$dept][$date]['rule_json'], $calendar, $profile)) {
                    $restDays++;
                    $exempt[$uid][] = $date;
                    continue;
                }
                $base++;
                // 个人周休的主副值留给普通补休账本，不能再计入统筹补贴或冻结值班明细。
                $duty = $dutyIndex[$uid][$date] ?? null;
                if ($duty) $applicable[] = $duty;
                else $chargeDates[$uid][] = $date;
            }

            [$offset, $credit] = $this->benefits($rules, $base, $applicable);
            $override = $overrides[$uid] ?? [];
            $action = $override['under_one_year_action'] ?? ($facts['statutory_days'] > 0 ? 'deduct_annual' : $rules['under_one_year_default']);
            $manual = isset($override['manual_deduct_days']) ? (float) $override['manual_deduct_days'] : null;
            $auto = $action === 'deduct_annual' ? round(max(0, $base - $offset), $rules['decimals']) : 0;
            $final = $manual ?? $auto;
            $primary = $this->primaryCount($applicable);
            $items[$uid] = [
                'plan_id' => (int) $plan->id, 'user_legacy_id' => $uid, 'user_name' => $person->user_name,
                'department_legacy_id' => $person->department_legacy_id, 'department_name' => $person->department_name,
                'rest_mode' => $rest['mode'] === 'weekly' ? match ($rest['rest_weekdays']) {
                    [6, 7] => 'weekend', [7] => 'sunday_only', default => 'weekly',
                } : $rest['mode'],
                'rest_label' => $rest['label'], 'work_years' => $facts['work_years'], 'statutory_days' => $facts['statutory_days'],
                'company_annual_days' => count($annualDays), 'personal_rest_exempt_days' => $restDays,
                'person_base_days' => $base, 'duty_primary_days' => $primary,
                'duty_secondary_days' => count($applicable) - $primary, 'duty_dates_json' => $applicable,
                'duty_annual_offset_days' => $offset, 'duty_comp_credit_days' => $credit,
                'auto_deduct_days' => $auto, 'manual_deduct_days' => $manual, 'final_deduct_days' => $final,
                'under_one_year_action' => $action,
                'personal_leave_days' => $action === 'personal_leave' ? max(0, $base - count($applicable)) : 0,
                'is_overdraft' => $final > max(0, $facts['accrued_remain']), 'remark' => $override['remark'] ?? null,
            ];
        }

        return ['items' => $items, 'exempt_dates' => $exempt, 'missing_social_ids' => $missing, 'charge_dates' => $chargeDates];
    }

    private function personalRest(string $date, array $rule, array $calendar, ?array $profile): bool
    {
        // 统筹通常覆盖整段公司放假日。公司放假标记不能吞掉区间内个人本来的周休；
        // 显式调为上班的日期则仍按部门、公司日历优先级处理。
        $info = $this->attendance->dayInfo($date, $rule, $calendar, $profile);
        if ($info['is_adjusted_workday']) return false;
        $rest = $this->attendance->effectiveRestSummary($rule, $calendar, $profile);

        return $this->config->isRestDay($date, [
            'rest_policy' => $rest['mode'] === 'weekly' ? 'custom_weekly' : $rest['mode'],
            'rest_weekdays' => $rest['rest_weekdays'], 'alternate_base_date' => $rest['alternate_base_date'],
        ]);
    }

    private function primaryCount(array $duties): int
    {
        return count(array_filter($duties, static fn ($duty) => $duty['role'] === 'primary'));
    }

    private function benefits(array $rules, int $base, array $applicable): array
    {
        $offset = count($applicable);
        $credit = 0;
        if ($rules['duty_scheme'] === 'scheme_a') {
            $primary = $this->primaryCount($applicable);
            $credit = $primary * $rules['scheme_a_primary_extra_comp']
                + (count($applicable) - $primary) * $rules['scheme_a_secondary_extra_comp'];
        } elseif ($rules['duty_scheme'] === 'scheme_b') {
            $primary = $this->primaryCount($applicable);
            $raw = round($primary * $rules['scheme_b_primary_offset']
                + (count($applicable) - $primary) * $rules['scheme_b_secondary_offset'], $rules['decimals']);
            $offset = min($base, $raw);
            if ($rules['scheme_b_excess_to_comp']) $credit = $raw - $offset;
        }

        return [$offset, round($credit, $rules['decimals'])];
    }
}
