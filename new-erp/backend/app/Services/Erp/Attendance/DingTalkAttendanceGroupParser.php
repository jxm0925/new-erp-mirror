<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\DingTalk\DingTalkConfigService;
use Illuminate\Support\Arr;

/** 钉钉班次没有 ERP 的换季日。只提取确定的时间，排班制、跨日或缺失时段不推算。 */
final class DingTalkAttendanceGroupParser
{
    public function __construct(private readonly DingTalkConfigService $config) {}

    public function parse(array $group): array
    {
        $week = $group['work_day_list'];
        $days = null;
        $counts = [];
        if ($group['type'] === 'FIXED' && is_array($week) && array_is_list($week) && count($week) === 7) {
            $rest = [];
            foreach ($week as $index => $id) {
                if (in_array($id, ['0', 0, ''], true)) {
                    // 钉钉从周日开始，只有下标 0 要换成 ISO 的 7。
                    $rest[] = $index ?: 7;
                } elseif (filter_var($id, FILTER_VALIDATE_INT) > 0) {
                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                } else {
                    $counts = [];
                    break;
                }
            }
            if ($counts) {
                sort($rest);
                $days = $rest;
                arsort($counts);
            }
        }

        $activeId = array_key_first($counts) ?? $group['default_class_id'];
        $active = $summer = $winter = null;
        foreach ($group['selected_class'] as $class) {
            $shift = $this->shift($class);
            if (!$shift) continue;
            $current = $shift['class_id'] === $activeId;
            if ($current) $active = $shift;
            if ((!$summer || $current) && str_contains($shift['name'], '夏')) $summer = $shift;
            if ((!$winter || $current) && preg_match('/[秋冬]/u', $shift['name'])) $winter = $shift;
        }

        return Arr::only($group, ['group_id', 'group_name', 'type', 'member_count', 'is_default']) + [
            'rest_weekdays' => $days, 'rest_label' => match ($days) {
                null => '无固定周休规则', [7] => '周日单休', [6, 7] => '周末双休',
                default => $this->config->restPolicyLabel(['rest_policy' => 'custom_weekly', 'rest_weekdays' => $days]),
            },
            'active_shift' => $active, 'summer_shift' => $summer, 'winter_shift' => $winter,
        ];
    }

    private function time(mixed $time): ?string
    {
        if (is_array($time)) {
            if (!empty($time['across'])) return null;
            $time = $time['check_time'] ?? $time['checkTime'] ?? null;
        }

        return is_string($time) && preg_match('/(?:^|[T ])((?:[01]\d|2[0-3]):[0-5]\d)(?::[0-5]\d)?$/D', $time, $m)
            ? $m[1] : null;
    }

    private function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3);
    }

    private function shift(array $class): ?array
    {
        $id = (int) ($class['class_id'] ?? 0);
        $start = $end = null;
        foreach ($class['sections'][0]['times'] ?? [] as $time) {
            if (($time['check_type'] ?? '') === 'OnDuty') $start = $this->time($time);
            if (($time['check_type'] ?? '') === 'OffDuty') $end = $this->time($time);
        }
        if ($id <= 0 || !$start || !$end || $end <= $start) return null;
        $setting = $class['setting'] ?? [];
        // 同一段午休可能同时出现在新旧两套字段里，不能重复扣除。
        $breaks = $setting['rest_time_list'] ?? [];
        if (!$breaks && (isset($setting['rest_begin_time']) || isset($setting['rest_end_time']))) {
            $breaks = [$setting];
        }
        $minutes = 0;
        foreach ($breaks as $break) {
            $from = $this->time($break['left'] ?? $break['rest_begin_time'] ?? null);
            $to = $this->time($break['right'] ?? $break['rest_end_time'] ?? null);
            if (!$from || !$to || $from < $start || $to > $end || $to <= $from) return null;
            $minutes += $this->minutes($to) - $this->minutes($from);
        }
        $worked = $this->minutes($end) - $this->minutes($start) - $minutes;
        if ($worked <= 0) return null;

        return [
            'class_id' => $id, 'name' => trim((string) ($class['class_name'] ?? '')),
            'work_start' => $start, 'work_end' => $end,
            'lunch_hours' => round($minutes / 60, 2), 'standard_work_hours' => round($worked / 60, 2),
        ];
    }
}
