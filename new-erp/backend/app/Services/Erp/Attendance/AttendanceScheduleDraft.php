<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** 单次工具调用的工作副本。人员、日期类型、支援和版本只能从已授权的真实月历取得。 */
final class AttendanceScheduleDraft
{
    public const ROLES = ['primary' => '主值', 'secondary' => '副值', 'promo_sales' => '活动值班'];

    public readonly array $calendar;
    public readonly array $saved;
    public readonly array $members;
    public array $days;

    public function __construct(array $calendar)
    {
        // 查看范围可能比排班管理范围大。个人编辑不向模型发送同事姓名、请假或历史，
        // 也不把本人被其他部门借调的班次带入当前部门的保存载荷。
        $self = $calendar['editable_user_legacy_id'];
        if ($self) {
            $mine = static fn (array $row) => (int) $row['user_legacy_id'] === (int) $self;
            $calendar['staff'] = array_values(array_filter($calendar['staff'], $mine));
            $calendar['history_stats'] = array_values(array_filter($calendar['history_stats'], $mine));
            foreach ($calendar['history_stats'] as &$row) $row['newcomer_baseline'] = false;
            unset($row);
            $calendar['leave_conflicts'] = array_intersect_key($calendar['leave_conflicts'], [$self => true]);
            foreach ($calendar['days'] as &$day) {
                $day['schedules'] = array_values(array_filter($day['schedules'], static fn (array $row) =>
                    $mine($row) && (int) $row['department_legacy_id'] === $calendar['department_legacy_id']));
            }
            unset($day);
        }
        $calendar['stats'] = array_values(AttendanceScheduleAndLedgerService::scheduleStats($calendar['staff'], $calendar['days']));

        $this->calendar = $calendar;
        $this->members = array_column($calendar['staff'], null, 'user_legacy_id');
        $this->saved = array_column($calendar['days'], null, 'date');
        $this->days = $this->saved;
    }

    /** 页面回传的草案也属于不可信输入。先核对整份底稿，禁止用刷新后的版本悄悄覆盖别人的新修改。 */
    public function restore(?array $current, bool $referenceOnly = false, bool $versionsOnly = false): bool
    {
        if (($current['month'] ?? null) !== $this->calendar['month']) return false;

        $data = Validator::make(['days' => $current['days'] ?? null], AttendanceScheduleAndLedgerService::dayValidationRules())->validate();
        foreach ($data['days'] as $input) {
            $day = $this->day($input['date']);
            if ((int) $input['lock_version'] !== $day['lock_version']
                || (array_key_exists('rule_id', $input) && (int) $input['rule_id'] !== (int) $day['rule_id'])) {
                // 允许把有更新的旧月当作排新月的只读参考，但绝不能基于过期草案继续提交。
                if ($referenceOnly) return false;
                throw new HttpResponseException(response()->json([
                    'error_code' => 'attendance_version_conflict', 'message' => '排班或规则已变化，请刷新月历后重新排班。',
                ], 409));
            }
        }

        if ($versionsOnly) return true;
        foreach ($data['days'] as $input) {
            $date = $input['date'];
            if (!self::different($this->saved[$date]['schedules'], $input['schedules'])) continue;
            $this->replace($date, $input['schedules'], true);
        }

        return true;
    }

    private function day(string $date): array
    {
        if (!isset($this->days[$date])) {
            throw ValidationException::withMessages(['date' => $date.' 不在本次排班月份内。']);
        }

        return $this->days[$date];
    }

    public function apply(array $input): void
    {
        // 使用正式保存的字段格式和精度，模型无权提供版本、跨部门支援或结算快照。
        $rules = AttendanceScheduleAndLedgerService::dayValidationRules();
        unset($rules['days.*.lock_version'], $rules['days.*.rule_id']);
        $rules['days.*.schedules.*.duty_role'] = 'required|in:'.implode(',', array_keys(self::ROLES));
        $data = Validator::make($input, $rules)->validate();
        foreach ($data['days'] as $day) {
            $this->replace($day['date'], $day['schedules']);
        }
    }

    /** 单日按完整列表替换，跨部门支援只能由正式单日编辑器维护。 */
    public function replace(string $date, array $items, bool $restoring = false): void
    {
        $day = $this->day($date);
        $support = static fn (array $row) => $row['duty_role'] === 'promo_support';
        $rows = array_values(array_filter($this->saved[$date]['schedules'], $support));
        $submittedSupport = array_filter($items, $support);
        if ($submittedSupport && (!$restoring || self::different($rows, $submittedSupport))) {
            throw ValidationException::withMessages(['days' => $date.' 不可通过排班草案变更跨部门支援。']);
        }

        $roleCounts = array_count_values(array_column($items, 'duty_role'));
        foreach ($items as $item) {
            if ($support($item)) continue;
            $rows[] = $this->assigned($day['schedules'], $item, $roleCounts[$item['duty_role']]);
        }
        $this->checkDay($day, $rows);
        $this->days[$date]['schedules'] = $rows;
    }

    /** 同岗多人只沿用本人特例。新旧均为单人时才可确定是直接换人，显式 null 仍表示清除。 */
    public function assigned(array $previous, array $input, int $sameRoleCount): array
    {
        $id = (int) $input['user_legacy_id'];
        $role = $input['duty_role'];
        if (!isset($this->members[$id])) {
            $message = $this->calendar['editable_user_legacy_id'] ? '只能调整本人排班。' : '人员编号 '.$id.' 不在本部门在职员工中，请核对。';
            throw ValidationException::withMessages(['user_legacy_id' => $message]);
        }
        $matches = array_column(array_filter($previous, static fn (array $row) => $row['duty_role'] === $role), null, 'user_legacy_id');
        $old = $matches[$id] ?? null;
        if (!$old && count($matches) === 1 && $sameRoleCount <= 1) $old = reset($matches);
        $fields = AttendanceScheduleAndLedgerService::editable($input + ($old ?? []));
        if ($old && AttendanceScheduleAndLedgerService::editable($old) === $fields) return $old;

        return $fields + ['user_name' => $this->members[$id]['user_name']];
    }

    private function checkDay(array $day, array $rows): void
    {
        $date = $day['date'];
        $regular = $roleCounts = $promo = [];
        foreach ($rows as $row) {
            $role = $row['duty_role'];
            $id = $row['user_legacy_id'];
            if (str_starts_with($role, 'promo_')) {
                if (isset($promo[$id])) {
                    throw ValidationException::withMessages(['days' => $date.' 同一人不能重复安排活动值班或支援。']);
                }
                $promo[$id] = true;
            } else {
                if (isset($regular[$id])) {
                    throw ValidationException::withMessages(['days' => $date.' 同一人不能重复排班或兼任主副值。']);
                }
                if (in_array($role, $day['occupied_roles'], true)) {
                    throw ValidationException::withMessages(['days' => $date.' '.self::ROLES[$role].'名额已满。']);
                }
                $roleCounts[$role] = ($roleCounts[$role] ?? 0) + 1;
                if ($roleCounts[$role] > AttendanceRuleService::MAX_ROLE_HEADCOUNT) {
                    throw ValidationException::withMessages(['days' => $date.' 每个普通岗位每天最多安排 '.AttendanceRuleService::MAX_ROLE_HEADCOUNT.' 人。']);
                }
                $regular[$id] = true;
            }
        }
    }

    public static function different(array $before, array $after): bool
    {
        // 与正式保存做相同的强类型比较，不让记录顺序、姓名、结算快照和 decimal 字符串制造变动。
        $canonical = static function (array $rows): array {
            $fields = array_map([AttendanceScheduleAndLedgerService::class, 'editable'], $rows);
            sort($fields);
            return $fields;
        };

        return $canonical($before) !== $canonical($after);
    }

    /** 人数为月历只读信息，模型只需提交日期和可编辑班次，支援无需重复转录。 */
    public function toolDays(): array
    {
        $days = [];
        foreach ($this->days as $day) {
            $items = [];
            foreach ($day['schedules'] as $row) {
                if ($row['duty_role'] === 'promo_support') continue;
                $items[] = array_filter(AttendanceScheduleAndLedgerService::editable($row), static fn ($value) => $value !== null);
            }
            $days[] = [
                'date' => $day['date'], 'schedules' => $items,
                'role_headcounts' => $day['role_headcounts'],
                'has_custom_headcount' => (bool) ($day['has_custom_headcount'] ?? false),
            ];
        }

        return $days;
    }

    /** 正式保存按员工整组冲正，单独调整他人的班次不会触发原已结算员工的冲正。 */
    private function settledGroupChanged(array $before, array $after): bool
    {
        $groups = collect($before)->groupBy('user_legacy_id');
        $newGroups = collect($after)->groupBy('user_legacy_id');
        foreach ($groups as $id => $rows) {
            if ($rows->contains('comp_settled', true) && self::different($rows->all(), $newGroups->get($id)?->all() ?? [])) {
                return true;
            }
        }

        return false;
    }

    public function review(string $summary): array
    {
        $changed = $locked = $warnings = $days = [];
        $standard = 0;
        foreach ($this->days as $date => $day) {
            $old = $this->saved[$date]['schedules'];
            $day['changed'] = self::different($old, $day['schedules']);
            $day['locked'] = $date < $this->calendar['today'] && !$day['changed'];
            $days[] = $day;
            if ($day['locked']) $locked[] = $date;
            if (!$day['changed']) continue;
            $changed[] = $date;
            if (!$day['rule_id']) $standard++;
            if ($this->settledGroupChanged($old, $day['schedules'])) {
                $warnings[] = $date.' 已结算，保存后将自动冲正原值班人补休并重算。';
            }
            foreach ($day['schedules'] as $item) {
                if (isset($this->calendar['leave_conflicts'][$item['user_legacy_id']][$date])) {
                    $warnings[] = $date.' '.$item['user_name'].' 与已批准的请假冲突，请核对。';
                }
            }
        }
        if ($standard) $warnings[] = '变动日期中有 '.$standard.' 天仅适用公司作息，请核对补休规则。';

        $stats = AttendanceScheduleAndLedgerService::scheduleStats($this->members, $days);
        $saved = array_column($this->calendar['stats'], null, 'user_legacy_id');
        $history = array_column($this->calendar['history_stats'], null, 'user_legacy_id');
        foreach ($stats as $id => &$row) {
            $row['saved'] = $saved[$id] ?? null;
            $row['history'] = $history[$id] ?? null;
            $row['newcomer_baseline'] = $history[$id]['newcomer_baseline'] ?? false;
        }
        unset($row);

        return [
            'department_legacy_id' => $this->calendar['department_legacy_id'], 'month' => $this->calendar['month'],
            'days' => $days, 'stats' => array_values($stats), 'history_window' => $this->calendar['history_window'],
            'changed_dates' => $changed, 'locked_dates' => $locked, 'summary' => $summary,
            'warnings' => array_values(array_unique($warnings)), 'calendar' => $this->calendar,
        ];
    }
}
