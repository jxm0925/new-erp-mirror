<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use Carbon\CarbonImmutable;

/** 首次同步、换班和部门规则重算共用一套日判定。只产出系统字段，不接收或生成任何人工核验字段。 */
final class AttendanceDailyEvaluator
{
    // 系统识别的晚到、早走和缺卡都仍属待核验，不可直接计为已认定的异常。
    public const PENDING_LABELS = [
        'late' => '晚于排班 · 待核验', 'early_leave' => '早于排班 · 待核验', 'missing' => '缺卡 · 待核验',
    ];

    public function __construct(
        private readonly AttendanceRuleService $rules,
        private readonly DingTalkAttendanceProfileService $profiles,
    ) {}

    public function evaluate(string $date, array $season, array $rule, array $schedules, ?object $morning,
        array $punches, array $sources, array $approvals, ?array $userProfile = null, ?array $annualPlan = null): array
    {
        $json = $rule['rule_json'];
        $frozen = isset($season['settled_duty_id']);
        if ($frozen) {
            // 同一已结算排班只认冻结时的个人依据。旧快照没有个人信息时，后续换组也不能追溯覆盖。
            $rest = $season['effective_rest_summary'] ?? [];
            $userProfile = [
                'rest_weekdays' => ($rest['source'] ?? null) === 'dingtalk_user' ? ($rest['rest_weekdays'] ?? null) : null,
                'is_exempt' => $season['dingtalk_exempt'] ?? false, 'exempt_reason' => $season['dingtalk_exempt_reason'] ?? null,
            ];
        } elseif ($userProfile !== null) {
            $userProfile = $this->profiles->effectiveProfileForDate($userProfile, $date, $season);
            $season = array_intersect_key($userProfile, array_flip(['work_start', 'work_end', 'lunch_hours'])) + $season;
        }
        $dayInfo = $this->rules->dayInfo($date, $json, $season, $userProfile);
        $duty = $schedules[0] ?? null;
        $regularDuty = in_array($duty?->duty_role, ['primary', 'secondary'], true);
        $planDuty = $regularDuty && ($annualPlan['mode'] ?? null) === 'annual' && empty($annualPlan['exempt']);
        // 统一年假日的主副值由统筹结算。不能再产生普通值班提前下班、次晨补休依据，
        // 也不能把统筹期间的零补休当成原排班永久快照，否则撤销后会漏掉正常次晨核销。
        $benefits = $this->rules->benefits($date, $json, $planDuty ? [] : $schedules, $season);
        $end = $this->rules->effectiveEnd($date, $benefits['early_leave_minutes'], $season);
        $start = $season['work_start'];
        $hours = (float) $season['standard_work_hours'];
        if ($morning) {
            $minutes = (int) round(abs((float) $morning->change_days) * $hours * 60);
            // 半天补休结束后还需扣除当天作息的午休时间。
            if ($minutes >= $hours * 30) $minutes += (int) round($season['lunch_hours'] * 60);
            $start = CarbonImmutable::parse($date.' '.$start)->addMinutes($minutes)->format('H:i');
        }

        $first = $last = null;
        $outside = 0;
        $signals = [];
        foreach ($punches as $punch) {
            $time = $punch['time'] ?? null;
            if (($punch['time_result'] ?? '') === 'NotSigned' || ($punch['location_result'] ?? '') === 'NotSigned') continue;
            if (!$time) continue;
            if (($punch['location_result'] ?? '') === 'Outside') $outside++;
            $type = $punch['check_type'] ?? '';
            $signals[$type][] = $punch['time_result'] ?? '';
            if ($type === 'OnDuty' && (!$first || $time < $first)) $first = $time;
            if ($type === 'OffDuty' && (!$last || $time > $last)) $last = $time;
        }

        $facts = $this->approvalFacts($date, $approvals, $season, $sources['leave'] ?? [], $start, $end);
        $overtime = [];
        foreach ($sources['overtime'] ?? [] as $item) {
            // 同一类别可能同时有旧列和别名列，不能将两个总数相加；同步阶段已排除单位不明的列。
            if (!empty($item['bucket']) && isset($item['hours'])) $overtime[$item['bucket']] ??= $item['hours'];
        }
        $planned = $annualPlan ? $this->planDecision($annualPlan, $regularDuty, $facts) : null;
        [$status, $label, $reason] = $planned ?? $this->decision($date, $dayInfo, $first, $last, $start, $end,
            $benefits['early_leave_minutes'], $duty, $morning, $facts, $signals, $hours, $sources['punches_synced'] ?? true, $userProfile);
        // 重判可能来自撤销，不能沿用上一次同步时的批次。保留来源但不虚构钉钉审批或请假时长。
        unset($sources['annual_plan']);
        if ($annualPlan !== null) {
            $sources['annual_plan'] = $annualPlan + ['applied' => $planned !== null];
        }
        $sources['standard_work_hours'] = $hours;
        $sources['schedule'] = $frozen ? $season : array_intersect_key($season, array_flip([
            'schedule_mode', 'season', 'rest_policy', 'rest_weekdays', 'alternate_base_date', 'statutory_holidays_enabled',
            'work_start', 'work_end', 'lunch_hours', 'standard_work_hours',
        ])) + [
            'holiday_name' => $dayInfo['holiday_name'], 'day_type_source' => $dayInfo['day_type_source'],
            'department_rest_mode' => $json['rest_schedule']['mode'] ?? 'inherit_company',
            'effective_rest_summary' => $this->rules->effectiveRestSummary($json, $season, $userProfile),
            'dingtalk_group_id' => $userProfile['group_id'] ?? null, 'dingtalk_group_name' => $userProfile['group_name'] ?? null,
            'dingtalk_exempt' => $userProfile['is_exempt'] ?? false, 'dingtalk_exempt_reason' => $userProfile['exempt_reason'] ?? null,
        ];
        // 已结算的主副值还可能在下次同步时核销次日上午。只冻结本次计算涉及的公司特例，
        // 包括转余额时命中的次日和顺延途中遇到的调班，避免复制整份跨年日历或用新设置重判。
        $until = $benefits['morning_date'] ?? ($duty ? CarbonImmutable::parse($date)->addDay()->toDateString() : $date);
        foreach ($frozen ? [] : ['company_holidays', 'company_rest_days', 'company_workdays'] as $key) {
            foreach ($season[$key] ?? [] as $entry) {
                $target = is_array($entry) ? $entry['date'] : $entry;
                if ($target >= $date && $target <= $until) $sources['schedule'][$key][] = $entry;
            }
        }
        if (!$frozen && !$planDuty && !empty($duty->comp_settled)) {
            $sources['schedule']['settled_duty_id'] = $duty->id;
            $sources['schedule']['next_morning_date'] = $benefits['morning_date'];
        }
        $sources['schedule_ids'] = array_column($schedules, 'id');
        $sources['morning_schedule_id'] = $morning?->source_id;
        $sources['rule_id'] = $rule['id'];
        $sources['rule_version'] = $rule['version_no'];
        $sources['morning_days'] = abs((float) ($morning->change_days ?? 0));

        return [
            'day_type' => $dayInfo['day_type'], 'season_code' => $season['season'],
            'base_work_start' => $season['work_start'], 'base_work_end' => $season['work_end'],
            'effective_work_start' => $start, 'effective_work_end' => $end,
            'first_check_in' => $first, 'last_check_out' => $last,
            'span_hours' => $first && $last && $last >= $first ? round((strtotime($last) - strtotime($first)) / 3600, 2) : null,
            'outside_count' => $outside, 'leave_hours' => $facts['leave_hours'], 'leave_days' => $facts['leave_days'],
            'overtime_workday_hours' => $overtime['workday'] ?? 0, 'overtime_rest_hours' => $overtime['rest'] ?? 0,
            'overtime_holiday_hours' => $overtime['holiday'] ?? 0, 'trip_hours' => $facts['trip_hours'], 'out_hours' => $facts['out_hours'],
            'duty_role' => $morning ? 'next_morning_comp' : $duty?->duty_role,
            'duty_schedule_id' => $morning?->source_id ?? $duty?->id,
            'duty_rule_id' => $morning?->rule_id ?? $rule['id'],
            'duty_rule_version' => $morning?->version_no ?? $rule['version_no'] ?: null,
            'status' => $status, 'status_label' => $label, 'exempt_reason' => $reason,
            'punches_json' => json_encode($punches, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'approvals_json' => json_encode($facts['items'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'raw_snapshot_json' => json_encode($sources, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ];
    }

    /** 只有通知区间的主副值优先于请假；非值班员工仍按当日真实审批判定，不能把半天请假扩大成全天统筹。 */
    private function planDecision(array $plan, bool $regularDuty, array $facts): ?array
    {
        if ($regularDuty) return ($plan['mode'] === 'annual' && $plan['exempt']) ? null : ['duty_settled', '放假期间值班', '按放假值班规则核算'];
        if ($facts['has_leave'] || $facts['leave_days'] > 0 || $facts['leave_hours'] > 0) return null;

        $name = $plan['name'];
        if ($plan['mode'] === 'welfare') return ['rest', '公司统一放假', $name];
        if ($plan['mode'] === 'makeup_offset') return ['rest', '调休抵冲放假', $name];
        if ($plan['mode'] !== 'annual' || $plan['exempt']) return null;

        return match ($plan['under_one_year_action']) {
            'deduct_annual' => $plan['manual_waiver'] ? ['rest', '放假特批免扣', $name]
                : ['leave', '统一年假', '放假统一安排年假（'.$name.'）'],
            'personal_leave' => ['leave', '事假 · 放假统筹', '工龄未满1年按事假处理（'.$name.'）'],
            'waive' => ['rest', '放假特批免扣', $name],
            'no_leave' => null,
        };
    }

    private function approvalFacts(string $date, array $approvals, array $season, array $leave, string $start, string $end): array
    {
        $hours = (float) $season['standard_work_hours'];
        $result = ['items' => [], 'trip_hours' => 0, 'out_hours' => 0, 'leave_hours' => 0, 'leave_days' => 0,
            'cover_in' => false, 'cover_out' => false, 'repaired' => false, 'has_leave' => false];
        foreach ($approvals as $row) {
            $type = $row->approval_type;
            $item = array_intersect_key((array) $row, array_flip(['id', 'dingtalk_business_id', 'dingtalk_instance_id',
                'approval_type', 'approval_type_label', 'sub_type', 'title', 'start_time', 'end_time', 'duration_value', 'duration_unit']));
            $item['leave_hours'] = $item['leave_days'] = 0;
            if ($type === 'repair') {
                // 只覆盖补卡对应的上班或下班边界，不能因补了一张上午卡把晚上的缺卡一并消除。
                $time = $row->start_time;
                $in = abs(strtotime($time) - strtotime($date.' '.$start)) <= abs(strtotime($time) - strtotime($date.' '.$end));
                $result[$in ? 'cover_in' : 'cover_out'] = true;
                $result['repaired'] = true;
            } elseif (in_array($type, ['leave', 'trip', 'out'], true)) {
                $payload = json_decode($row->payload_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $daily = $payload['daily'] ?? [];
                $piece = $daily[$date] ?? [];
                $begin = $piece['start'] ?? $row->start_time;
                $finish = $piece['end'] ?? $row->end_time;
                $unit = $row->duration_unit;
                $amount = $piece[$unit] ?? null;
                if (!$daily && substr($begin, 0, 10) === substr($finish, 0, 10)) $amount = $row->duration_value;
                // 旧模板只有起止时间且跨日时，只取当天落在工作时段内的部分，整单时长不能按每一天反复计入。
                if ($amount === null && !$daily && $finish > $begin) {
                    $from = max(strtotime($begin), strtotime($date.' '.$season['work_start']));
                    $to = min(strtotime($finish), strtotime($date.' '.$season['work_end']));
                    $amount = min($hours, max(0, ($to - $from) / 3600));
                    $unit = 'hour';
                }
                if (!$daily || $piece) {
                    foreach (['cover_in' => $start, 'cover_out' => $end] as $key => $line) {
                        $boundary = $date.' '.$line.':00';
                        if ($begin <= $boundary && $finish >= $boundary) $result[$key] = true;
                    }
                }
                if ($type === 'leave') {
                    // 跨日审批可能只覆盖其中几个工作日，不能因整单起止日期跨过某天就屏蔽那天的统筹。
                    if (!$daily || $piece) $result['has_leave'] = true;
                    if ($unit === 'day') $item['leave_days'] = (float) $amount;
                    if ($unit === 'hour') $item['leave_hours'] = (float) $amount;
                    $result['leave_days'] += $item['leave_days'];
                    $result['leave_hours'] += $item['leave_hours'];
                } else {
                    $result[$type.'_hours'] += $unit === 'day' ? (float) $amount * $hours : (float) $amount;
                }
            }
            $result['items'][] = $item;
        }
        // getleavestatus 与审批单表示同一次请假，优先采用钉钉按日拆分的实绩，缺少实绩时使用已通过的表单。
        $reported = [];
        foreach ($leave as $row) {
            $key = match ($row['duration_unit'] ?? '') {
                'percent_hour' => 'leave_hours', 'percent_day' => 'leave_days', default => null,
            };
            if (!$key || !is_numeric($row['duration_percent'] ?? null) || $row['duration_percent'] < 0) continue;
            $reported[$key] = ($reported[$key] ?? 0) + $row['duration_percent'] / 100;
        }
        if (array_sum($reported) > 0) {
            $result['leave_hours'] = $reported['leave_hours'] ?? 0;
            $result['leave_days'] = $reported['leave_days'] ?? 0;
        }

        return $result;
    }

    private function decision(string $date, array $dayInfo, ?string $first, ?string $last, string $start, string $end,
        int $early, ?object $duty, ?object $morning, array $facts, array $signals, float $hours, bool $punchesSynced,
        ?array $userProfile): array
    {
        if ($dayInfo['day_type'] !== 'workday') {
            $holiday = $dayInfo['day_type'] === 'holiday';
            if ($duty) return ['duty_settled', $holiday ? '节假日值班' : '休息日值班', '按值班排班核算补休'];
            if (!$holiday) return ['rest', '休息日', null];
            $prefix = $dayInfo['is_statutory_holiday'] ? '法定节假日' : '节假日';

            return ['rest', $dayInfo['holiday_name'] ? $prefix.' · '.$dayInfo['holiday_name'] : '节假日', null];
        }
        if ($facts['leave_days'] * $hours + $facts['leave_hours'] >= $hours) return ['leave', '全天请假', '已批准全天请假'];
        foreach (['trip_hours' => '出差', 'out_hours' => '外出'] as $key => $type) {
            if ($facts[$key] >= $hours) return ['exempt_normal', '全天'.$type.' · 正常', '已批准全天'.$type];
        }
        if (($userProfile['is_exempt'] ?? false) === true) {
            return ['exempt_normal', '免打卡 · 正常', ($userProfile['exempt_reason'] ?? null) ?: '钉钉考勤组设置为免打卡'];
        }
        // 仅同步审批或时长时没有打卡事实，不能报缺卡，也不能把未知状态计为正常出勤。
        if (!$punchesSynced) return ['attention', '打卡尚未同步 · 待核验', null];

        $now = now('Asia/Shanghai')->toDateTimeString();
        $in = $date.' '.$start.':00';
        $out = $date.' '.$end.':00';
        $late = $first && ($first > $in || (!$morning && array_intersect(['Late', 'SeriousLate', 'Absenteeism'], $signals['OnDuty'] ?? [])));
        $tooEarly = $last && ($last < $out || (!$early && array_intersect(['Early', 'Absenteeism'], $signals['OffDuty'] ?? [])));
        if (!$facts['cover_in'] && $late) return ['attention', self::PENDING_LABELS['late'], null];
        if (!$facts['cover_out'] && $tooEarly) return ['attention', self::PENDING_LABELS['early_leave'], null];
        if ((!$facts['cover_in'] && !$morning && !$first && $now >= $in)
            || (!$facts['cover_out'] && !$last && $now >= $out)) {
            return ['attention', self::PENDING_LABELS['missing'], null];
        }
        if ($morning) {
            // 补休当天可能另有值班，岗位要取核销流水对应的来源班次。
            $role = $morning->duty_role === 'secondary' ? '副值' : '主值';
            return ['exempt_normal', $role.'次日补休 · 正常', '值班补休，上午免打卡'];
        }
        if ($early > 0 && $last && $last >= $out) {
            $role = $duty?->duty_role === 'secondary' ? '副值' : '主值';
            return ['exempt_normal', $role.'提前下班 · 正常', $role.'有效下班时间为 '.$end];
        }
        if ($facts['cover_in'] || $facts['cover_out']) {
            return ['exempt_normal', '审批覆盖 · 正常', $facts['repaired'] ? '已批准补卡' : '已批准请假、出差或外出'];
        }

        return ['normal', $now < $out && !$last ? '未到下班时间' : '正常', null];
    }
}
