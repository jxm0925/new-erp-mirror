<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

/** 页面与导出共用同一套折算。按实际工作日快照和流水归属日计入当月。 */
final class AttendanceMonthlyReport
{
    private const HOURS = [
        'overtime_workday_hours', 'overtime_rest_hours', 'overtime_holiday_hours', 'trip_hours', 'out_hours',
    ];

    private const COLUMNS = [
        'month' => '月份', 'user_legacy_id' => '员工编号', 'user_name' => '员工', 'department_name' => '部门',
        'recorded_days' => '已同步天数', 'expected_days' => '应出勤(天)', 'actual_days' => '实出勤(天)',
        'leave_hours' => '请假合计(小时)', 'leave_days' => '请假折合(天)',
        'personal_leave_hours' => '事假(小时)', 'sick_leave_hours' => '病假(小时)',
        'annual_leave_hours' => '年假(小时)', 'comp_leave_hours' => '调休(小时)', 'other_leave_hours' => '其他请假(小时)',
        'overtime_workday_hours' => '工作日加班(小时)', 'overtime_rest_hours' => '休息日加班(小时)',
        'overtime_holiday_hours' => '节假日加班(小时)', 'trip_hours' => '出差(小时)', 'out_hours' => '外出(小时)',
        'primary_count' => '主值次数', 'secondary_count' => '副值次数', 'promo_count' => '大促次数',
        'comp_earned_days' => '值班新增(天)', 'comp_used_days' => '已休补休(天)',
        'comp_adjusted_days' => '手工调整(天)', 'comp_expired_days' => '过期(天)', 'comp_balance_days' => '结余补休(天)',
        'attention_count' => '待核异常',
    ];

    public static function aggregate(
        string $month,
        object $person,
        iterable $days,
        iterable $logs,
        array $duties,
        float $balance,
    ): array {
        $row = (array) $person + [
            'month' => $month, 'recorded_days' => 0, 'expected_days' => 0, 'actual_days' => 0,
            'leave_hours' => 0, 'leave_days' => 0, 'attention_count' => 0,
            'primary_count' => $duties['primary'] ?? 0, 'secondary_count' => $duties['secondary'] ?? 0,
            'promo_count' => ($duties['promo_sales'] ?? 0) + ($duties['promo_support'] ?? 0),
            'comp_earned_days' => 0, 'comp_used_days' => 0, 'comp_adjusted_days' => 0,
            'comp_expired_days' => 0, 'comp_balance_days' => $balance,
        ] + array_fill_keys(self::HOURS, 0);
        $morning = [];
        foreach ($logs as $log) {
            // 换班冲正可能同时撤销入账和次日上午核销，按原流水类别抵销，不能把负向冲正算成员工已休。
            $type = $log->change_type === 'schedule_reversal'
                ? (explode(':', (string) $log->source_key, 3)[2] ?? '') : $log->change_type;
            $change = (float) $log->change_days;
            switch ($type) {
                case 'duty_earn':
                case 'annual_plan_duty_bonus':
                case 'annual_plan_reversal':
                    $row['comp_earned_days'] += $change;
                    break;
                case 'next_morning_use':
                    $morning[$log->work_date] = ($morning[$log->work_date] ?? 0) - $change;
                    $row['comp_used_days'] -= $change;
                    break;
                case 'dingtalk_comp_deduct':
                    $row['comp_used_days'] -= $change;
                    break;
                case 'manual_adjust':
                    $row['comp_adjusted_days'] += $change;
                    break;
                case 'expire':
                    $row['comp_expired_days'] -= $change;
                    break;
            }
        }

        $breakdown = ['事假' => 0, '病假' => 0, '年假' => 0, '调休' => 0];
        foreach ($days as $day) {
            $row['recorded_days']++;
            foreach (self::HOURS as $field) $row[$field] += (float) $day->$field;
            $status = $day->manual_status ?? $day->status;
            if ($status === 'attention') $row['attention_count']++;

            // 钉钉按小时和按天的记录分列存储。使用原日标准工时，后续调整作息不应重算往月出勤。
            $standard = (float) $day->standard_work_hours;
            if ($standard <= 0) $standard = 8.0;
            $leaveHours = (float) $day->leave_hours + $standard * (float) $day->leave_days;
            $leaveDays = $leaveHours / $standard;
            $row['leave_hours'] += $leaveHours;
            $row['leave_days'] += $leaveDays;
            if ($leaveHours > 0) {
                self::splitLeave($breakdown, $day->approvals_json, $standard, $leaveHours);
            }
            // 尚未同步、待核或纯休息日值班均不直接计为实出勤。钉钉调休已在请假里，只有次日上午还需单扣。
            if ($day->day_type !== 'workday') continue;
            $row['expected_days']++;
            // 免打卡按当天快照认定。普通早班同步仍需等签退，避免把主值次日补休等其他豁免预记为完整出勤。
            $exempt = $status === 'exempt_normal' && in_array($day->dingtalk_exempt ?? null, ['true', true], true);
            if (!$exempt && !$day->manual_status && !$day->last_check_out
                && ($day->punches_synced === 'false' || $day->synced_at < $day->work_date.' '.$day->effective_work_end)
                && max((float) $day->trip_hours, (float) $day->out_hours) < $standard) continue;
            if (in_array($status, ['normal', 'exempt_normal', 'duty_settled'], true)
                || ($status === 'leave' && $leaveDays > 0)) {
                $row['actual_days'] += max(0, 1 - $leaveDays - max(0, $morning[$day->work_date] ?? 0));
            }
        }

        $row['leave_breakdown_hours'] = array_map(fn ($hours) => round($hours, 2), $breakdown);
        $row['personal_leave_hours'] = $breakdown['事假'];
        $row['sick_leave_hours'] = $breakdown['病假'];
        $row['annual_leave_hours'] = $breakdown['年假'];
        $row['comp_leave_hours'] = $breakdown['调休'];
        $row['other_leave_hours'] = max(0, $row['leave_hours']
            - $breakdown['事假'] - $breakdown['病假'] - $breakdown['年假'] - $breakdown['调休']);

        return array_map(fn ($value) => is_float($value) ? round($value, 2) : $value, $row);
    }

    private static function splitLeave(array &$breakdown, ?string $json, float $standard, float $hours): void
    {
        $parts = [];
        foreach (json_decode($json ?: '[]', true, flags: JSON_THROW_ON_ERROR) as $item) {
            if (($item['approval_type'] ?? null) !== 'leave') continue;
            $name = trim((string) ($item['sub_type'] ?? '')) ?: '未分类';
            $parts[$name] = ($parts[$name] ?? 0) + (float) ($item['leave_hours'] ?? 0)
                + (float) ($item['leave_days'] ?? 0) * $standard;
        }
        // 只用逐日分摊，不重复计算跨日审批单上的整单时长。若快照缺少分项或多单合计与当日事实不符，留待核对。
        if (round(array_sum($parts), 2) !== round($hours, 2)) {
            $parts = ['未分类' => $hours];
        }
        foreach ($parts as $name => $value) {
            $breakdown[$name] = ($breakdown[$name] ?? 0) + $value;
        }
    }

    public static function writeCsv($out, ?array $row = null): void
    {
        $cells = [];
        foreach (self::COLUMNS as $field => $title) {
            $value = $row === null ? $title : ($row[$field] ?? '');
            // Excel 会忽略开头空白和控制符。文本转义后再由 fputcsv 处理引号、逗号与换行，保留真实负数的数值类型。
            if (is_string($value) && preg_match('/^[\p{Z}\p{C}\s]*[=+\-@]/u', $value)) $value = "'".$value;
            $cells[] = $value;
        }
        fputcsv($out, $cells, ',', '"', '', "\r\n");
    }
}
