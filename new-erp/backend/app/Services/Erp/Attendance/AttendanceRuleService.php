<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\DingTalk\DingTalkConfigService;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\ValidationException;

#[Scoped]
final class AttendanceRuleService
{
    public const MAX_ROLE_HEADCOUNT = 20;
    private const TABLE = 'erp_attendance_duty_rules';
    private const REST_SCHEDULE = ['mode' => 'inherit_company', 'rest_weekdays' => [], 'alternate_base_date' => null];
    private const OVERRIDES = ['rest_day' => 'custom_rest_days', 'workday' => 'custom_workdays', 'holiday' => 'custom_holidays'];

    private ?array $calendar = null;

    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly DingTalkConfigService $config,
        private readonly ChinaStatutoryHolidayService $statutory,
    ) {}

    public function template(bool $sales = true): array
    {
        return [
            'workday_primary' => [
                'headcount' => 1,
                'early_leave_minutes' => $sales ? 60 : 0, 'online_until' => '24:00',
                'comp_days' => $sales ? 0.5 : 0.0, 'comp_mode' => $sales ? 'next_morning' : 'ledger',
                'next_day_rest_policy' => 'defer_next_workday',
            ],
            'workday_secondary' => [
                'headcount' => 0, 'early_leave_minutes' => 0, 'comp_days' => 0.0,
                'comp_mode' => 'ledger', 'next_day_rest_policy' => 'defer_next_workday',
            ],
            'rest_day_primary' => ['headcount' => 1, 'comp_days' => $sales ? 1.5 : 0.0],
            'rest_day_secondary' => ['headcount' => 1, 'comp_days' => $sales ? 1.0 : 0.0],
            'promo' => ['sales_comp_days' => $sales ? 1.0 : 0.0, 'support_comp_days' => $sales ? 1.0 : 0.0, 'overlap_policy' => 'max'],
            'comp_leave' => ['min_unit_days' => 0.5, 'expire_days' => 90, 'auto_deduct_dingtalk_comp' => $sales],
            'rest_schedule' => self::REST_SCHEDULE,
            'custom_holidays' => [], 'custom_rest_days' => [], 'custom_workdays' => [], 'custom_headcounts' => [],
        ];
    }

    /** 正式保存严格拒绝未知字段。仅模型草案允许逐字段退回到已校验的原草案，并附带需要人工复核的提示。 */
    public function normalize(array $ruleJson, ?array $fallback = null, array &$warnings = []): array
    {
        $template = $this->template();
        // 旧客户端不提交工作日副值。仅补缺键，显式的 null 或非法值仍需进入校验。
        $ruleJson += [
            'workday_secondary' => $fallback['workday_secondary'] ?? $template['workday_secondary'],
            'custom_headcounts' => $fallback['custom_headcounts'] ?? [],
        ];
        $output = [];
        $unexpected = array_diff_key($ruleJson, $template);
        foreach ($template as $group => $fields) {
            if (!$fields || $group === 'rest_schedule') continue;
            $values = $ruleJson[$group] ?? null;
            if (is_array($values) && array_diff_key($values, $fields)) $unexpected[$group] = true;
            foreach ($fields as $field => $example) {
                $key = $group.'.'.$field;
                $value = is_array($values) ? ($values[$field] ?? null) : null;
                // 老版工作日副值只有提前分钟、补休天数和方式，缺少人数与遇休策略。
                if (is_array($values) && !array_key_exists($field, $values)
                    && ($field === 'headcount' || ($group === 'workday_secondary' && $field === 'next_day_rest_policy'
                        && !array_key_exists('headcount', $values)))) {
                    $value = $fallback[$group][$field] ?? $example;
                }
                $valid = match ($field) {
                    'headcount' => (is_int($value) || (is_string($value) && ctype_digit($value)))
                        && $value >= 0 && $value <= self::MAX_ROLE_HEADCOUNT,
                    'online_until' => is_string($value) && preg_match('/^(?:(?:[01]\d|2[0-3]):[0-5]\d|24:00)$/D', $value),
                    'comp_mode' => in_array($value, ['ledger', 'next_morning'], true),
                    'next_day_rest_policy' => in_array($value, ['defer_next_workday', 'to_ledger'], true),
                    'overlap_policy' => in_array($value, ['max', 'stack', 'override'], true),
                    'auto_deduct_dingtalk_comp' => is_bool($value),
                    'early_leave_minutes', 'expire_days' => (is_int($value) || (is_string($value) && ctype_digit($value)))
                        && $value >= 0 && $value <= ($field === 'expire_days' ? 730 : 240),
                    default => is_numeric($value) && preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $value)
                        && $value <= 5 && ($field !== 'min_unit_days' || $value > 0),
                };
                if (!$valid) {
                    if ($fallback === null) {
                        throw ValidationException::withMessages([$key => $field === 'headcount'
                            ? '每日排班人数必须为 0 至 '.self::MAX_ROLE_HEADCOUNT.' 的整数。'
                            : '请核对规则字段 '.$key.' 的类型、范围和精度。']);
                    }
                    $warnings[] = $key.' 缺失或不符合范围，已沿用原值。';
                    $value = $fallback[$group][$field] ?? $example;
                }
                $output[$group][$field] = is_int($example) ? (int) $value : (is_float($example) ? (float) $value : $value);
            }
        }
        if ($unexpected) {
            if ($fallback === null) throw ValidationException::withMessages(['rule_json' => '规则中包含未定义的配置项。']);
            $warnings[] = '已忽略不支持的规则字段。';
        }

        // 兼容旧版缺少的日历字段。显式提交 null 或错误类型仍走严格校验。
        $ruleJson += ['rest_schedule' => $fallback['rest_schedule'] ?? self::REST_SCHEDULE,
            'custom_rest_days' => $fallback['custom_rest_days'] ?? []];
        try {
            $output['rest_schedule'] = $this->normalizeRestSchedule($ruleJson['rest_schedule']);
        } catch (ValidationException $exception) {
            if ($fallback === null) throw $exception;
            $output['rest_schedule'] = $fallback['rest_schedule'] ?? self::REST_SCHEDULE;
            $warnings[] = '部门休息制度有误，已沿用原制度。';
        }

        $seen = [];
        foreach (self::OVERRIDES as $group) {
            $dates = array_key_exists($group, $ruleJson) ? $ruleJson[$group] : null;
            if (!is_array($dates) || !array_is_list($dates) || count($dates) > 730
                || array_filter($dates, fn ($date) => !$this->validDate($date))) {
                if ($fallback === null) throw ValidationException::withMessages([$group => '每类最多 730 个日期，格式为 YYYY-MM-DD。']);
                $warnings[] = '特殊日期格式有误，已沿用原日历。';
                $dates = $fallback[$group] ?? [];
            }
            $dates = array_values(array_unique($dates));
            sort($dates);
            $conflict = array_intersect($dates, $seen);
            if ($conflict) {
                $message = reset($conflict).' 不能同时设为部门休息日、调休上班日或节假日。';
                if ($fallback === null) throw ValidationException::withMessages([$group => $message]);
                $warnings[] = $message.'已保留原日历。';
                foreach (self::OVERRIDES as $field) $output[$field] = $fallback[$field] ?? [];
                break;
            }
            $seen = array_merge($seen, $dates);
            $output[$group] = $dates;
        }

        try {
            $output['custom_headcounts'] = $this->normalizeHeadcounts($ruleJson['custom_headcounts']);
        } catch (ValidationException $exception) {
            // 按整组回退，避免草案只保留模型返回的部分日期，丢失原本有效的指定人数。
            if ($fallback === null) throw $exception;
            $output['custom_headcounts'] = $fallback['custom_headcounts'] ?? [];
            $warnings[] = '指定日期人数有误，已沿用原设置。';
        }

        return $output;
    }

    private function normalizeHeadcounts(mixed $counts): array
    {
        if (!is_array($counts) || count($counts) > 730) {
            throw ValidationException::withMessages(['custom_headcounts' => '请按日期指定主副值人数，最多 730 天。']);
        }
        $result = [];
        foreach ($counts as $date => $row) {
            if (!$this->validDate($date) || !is_array($row) || count($row) !== 2
                || !is_int($row['primary'] ?? null) || !is_int($row['secondary'] ?? null)
                || min($row) < 0 || max($row) > self::MAX_ROLE_HEADCOUNT) {
                throw ValidationException::withMessages(['custom_headcounts' =>
                    '请使用有效日期 YYYY-MM-DD，并且只填写主值和副值人数（0 至 '.self::MAX_ROLE_HEADCOUNT.' 的整数）。']);
            }
            $result[$date] = ['primary' => $row['primary'], 'secondary' => $row['secondary']];
        }
        ksort($result);

        return $result;
    }

    private function normalizeRestSchedule(mixed $value): array
    {
        if (!is_array($value) || array_diff_key($value, self::REST_SCHEDULE)
            || !in_array($value['mode'] ?? null, ['inherit_company', 'weekly', 'single_double'], true)) {
            throw ValidationException::withMessages(['rest_schedule.mode' => '请选择跟随公司、每周固定休息日或大小周。']);
        }
        $mode = $value['mode'];
        $days = array_key_exists('rest_weekdays', $value) ? $value['rest_weekdays'] : ($mode === 'weekly' ? null : []);
        if (!is_array($days) || !array_is_list($days)
            || array_filter($days, static fn ($day) => !is_int($day) || $day < 1 || $day > 7)
            || count(array_unique($days)) > 6) {
            throw ValidationException::withMessages(['rest_schedule.rest_weekdays' => '请用周一至周日（整数 1 至 7）指定每周 0 至 6 个休息日。']);
        }
        $days = array_values(array_unique($days));
        sort($days);
        $base = $value['alternate_base_date'] ?? null;
        if (($mode === 'single_double' || $base !== null) && !$this->validDate($base)) {
            throw ValidationException::withMessages(['rest_schedule.alternate_base_date' => '请填写大小周的双休基准日期（YYYY-MM-DD）。']);
        }

        return ['mode' => $mode, 'rest_weekdays' => $mode === 'weekly' ? $days : [],
            'alternate_base_date' => $mode === 'single_double' ? $base : null];
    }

    public function validDate(mixed $date): bool
    {
        return is_string($date) && preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D', $date, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private function hydrate(object $row): array
    {
        $data = (array) $row;
        $data['rule_json'] = json_decode($row->rule_json, true, flags: JSON_THROW_ON_ERROR);
        $data['rule_json'] += ['rest_schedule' => self::REST_SCHEDULE, 'custom_rest_days' => []];
        foreach (['workday_primary', 'rest_day_primary', 'rest_day_secondary'] as $group) {
            $data['rule_json'][$group] = ($data['rule_json'][$group] ?? []) + ['headcount' => 1];
        }
        $data['rule_json']['workday_secondary'] = ($data['rule_json']['workday_secondary'] ?? [])
            + $this->template(false)['workday_secondary'];
        $counts = $data['rule_json']['custom_headcounts'] ?? [];
        ksort($counts);
        $data['rule_json']['custom_headcounts'] = array_map(static fn ($row) => [
            'primary' => (int) $row['primary'], 'secondary' => (int) $row['secondary'],
        ], $counts);
        $data['is_default_standard'] = false;
        $data['enabled'] = (bool) $row->enabled;
        $data['ai_assisted'] = (bool) $row->ai_assisted;

        return $data;
    }

    private function effectiveRules(string $date): Builder
    {
        abort_unless($this->validDate($date), 422, '生效日期格式有误。');

        return DB::table(self::TABLE)->where('enabled', true)->where('effective_from', '<=', $date);
    }

    public function countConfiguredDepartments(array $departmentIds, string $date): int
    {
        return $this->effectiveRules($date)->whereIn('department_legacy_id', $departmentIds)
            ->distinct()->count('department_legacy_id');
    }

    private function latestEnabledRule(int $departmentLegacyId, string $date): Builder
    {
        return $this->effectiveRules($date)->where('department_legacy_id', $departmentLegacyId)
            ->orderByDesc('effective_from')->orderByDesc('version_no');
    }

    public function getEffectiveRule(int $departmentLegacyId, string $date): array
    {
        $row = $this->latestEnabledRule($departmentLegacyId, $date)->first();

        return $row ? $this->hydrate($row) : $this->standard($departmentLegacyId);
    }

    /** 窗口首日可能沿用更早的版本，一次取齐首日有效版和之后的变更，避免每个排班日都查库。 */
    public function effectiveRuleCalendar(int $departmentLegacyId, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $from = $start->toDateString();
        $initial = $this->latestEnabledRule($departmentLegacyId, $from)->select('id')->limit(1);
        $rows = $this->effectiveRules($end->toDateString())->where('department_legacy_id', $departmentLegacyId)
            ->where(fn (Builder $query) => $query->where('effective_from', '>', $from)->orWhere('id', '=', $initial))
            ->orderBy('effective_from')->orderBy('version_no')->get();

        $active = $this->standard($departmentLegacyId);
        $calendar = [];
        $next = 0;
        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $date = $day->toDateString();
            // 同一天多次修订，取版本号最高的启用版，与单日读写的生效顺序一致。
            while (isset($rows[$next]) && $rows[$next]->effective_from <= $date) {
                $active = $this->hydrate($rows[$next++]);
            }
            $calendar[$date] = $active;
        }

        return $calendar;
    }

    private function standard(int $departmentLegacyId): array
    {
        return [
            'id' => null, 'department_legacy_id' => $departmentLegacyId, 'version_no' => 0, 'lock_version' => 0,
            'effective_from' => null, 'enabled' => false, 'rule_json' => [], 'is_default_standard' => true,
        ];
    }

    public function listDepartmentRules(int $departmentLegacyId, object $actor): array
    {
        $this->access->authorize($actor, 'attendance.rule.manage', $departmentLegacyId);
        $dept = $this->access->department($departmentLegacyId);
        $today = now('Asia/Shanghai')->toDateString();
        // 生效版本和乐观锁必须来自同一份查询结果，避免两个读取之间插入的版本被旧表单带着新锁覆盖。
        $versions = DB::table(self::TABLE)->where('department_legacy_id', $departmentLegacyId)
            ->orderByDesc('effective_from')->orderByDesc('version_no')->get();
        $active = $versions->first(fn ($row) => $row->enabled && $row->effective_from <= $today);
        $current = $active ? $this->hydrate($active) : $this->standard($departmentLegacyId);
        $future = $history = [];
        foreach ($versions as $row) {
            if ($row->id === $current['id']) continue;
            if ($row->enabled && $row->effective_from > $today && !isset($future[$row->effective_from])) {
                $future[$row->effective_from] = $this->hydrate($row);
            } else {
                $history[] = ['status' => $row->enabled ? 'superseded' : 'disabled'] + $this->hydrate($row);
            }
        }
        $latest = (int) $versions->max('version_no');
        // 关键词仅决定新建规则时的模板建议，不能扩大员工权限或替换已生效的部门规则。
        $suggestDuty = Str::contains($dept->name, $this->calendar()['duty_template_keywords']);

        return [
            'current' => $current, 'future' => array_reverse(array_values($future)), 'history' => $history,
            'effective_rest_summary' => $this->effectiveRestSummary($current['rule_json']),
            'expected_version' => $latest, 'lock_version' => $latest, 'template' => $this->template($suggestDuty),
            'recommendation' => $suggestDuty ? '建议按工作日、休息日的主副值及活动值班分别设置补休。' : '默认使用公司作息，按部门实际需要启用值班补休。',
        ];
    }

    public function saveRuleVersion(int $departmentLegacyId, array $payload, object $actor): array
    {
        $this->access->authorize($actor, 'attendance.rule.manage', $departmentLegacyId);
        $data = Validator::make($payload, [
            'effective_from' => 'required|date_format:Y-m-d', 'rule_json' => 'required|array',
            'expected_version' => 'required_without:lock_version|integer|min:0',
            'lock_version' => 'required_without:expected_version|integer|min:0',
            'enabled' => 'sometimes|boolean', 'ai_assisted' => 'sometimes|boolean',
            'confirm_history' => 'sometimes|boolean', 'recalculate_existing' => 'sometimes|boolean',
            'change_summary' => 'nullable|string|max:500',
        ])->validate();
        $from = $data['effective_from'];
        abort_unless($this->validDate($from), 422, '请填写正确的生效日期。');
        return $this->publishVersion($departmentLegacyId, $data, $actor, $this->normalize($data['rule_json']));
    }

    public function companyCalendarMonth(string $month, object $actor): array
    {
        abort_unless($this->access->canManageCompanyCalendar($actor), 403, '没有全公司考勤日历管理权限。');
        Validator::make(compact('month'), ['month' => 'required|date_format:Y-m'])->validate();
        abort_unless($this->validDate($month.'-01'), 422, '请选择有效月份。');
        // 公司范围不读任何具体部门的规则。版本和逐日信息须取自同一份作息，避免旧月历带回新版本。
        [$version, $config] = DB::transaction(fn () => [
            $this->config->lockCompanyCalendarForReading(), $this->config->scheduleConfig(),
        ]);
        $first = CarbonImmutable::parse($month.'-01');
        $days = [];
        for ($i = 0; $i < $first->daysInMonth; $i++) {
            $date = $first->addDays($i)->toDateString();
            $days[] = ['date' => $date] + $this->dayInfo($date, [], $config);
        }

        return [
            'month' => $month, 'today' => now('Asia/Shanghai')->toDateString(), 'expected_version' => $version,
            'effective_rest_summary' => $this->effectiveRestSummary([], $config), 'days' => $days,
        ];
    }

    private function validateDayOverrides(array $payload, bool $company): array
    {
        $data = Validator::make($payload, [
            'expected_version' => 'required|integer:strict|min:0',
            'changes' => 'required|array|list|min:1|max:62',
            'changes.*' => $company ? 'required|array:date,mode,name' : 'required|array:date,mode',
            'changes.*.date' => 'required|date_format:Y-m-d|distinct:strict',
            'changes.*.mode' => 'required|string|in:default,rest_day,workday,holiday',
            'reason' => 'nullable|string|max:200',
            'confirm_history' => 'sometimes|boolean:strict', 'recalculate_existing' => 'sometimes|boolean:strict',
        ] + ($company ? ['changes.*.name' => 'nullable|string|max:40'] : [
            'company_calendar_version' => 'sometimes|integer:strict|min:0',
        ]), [
            'changes.*.date.distinct' => '同一日期只能调整一次。', 'changes.*.date.date_format' => '请填写有效的调整日期。',
            'changes.*.mode.in' => '请选择恢复默认、调休休息、调休上班或节假日。', 'changes.max' => '一次最多调整 62 个日期。',
            'changes.*.name.max' => '公司放假名称最多 40 字。',
        ])->validate();
        $dates = array_column($data['changes'], 'date');
        foreach ($dates as $date) abort_unless($this->validDate($date), 422, '请填写正确的调整日期。');
        $data['effective_from'] = min($dates);

        return $data;
    }

    private function requireHistoryConfirmation(array $data): void
    {
        if ($data['effective_from'] < now('Asia/Shanghai')->toDateString()
            && !empty($data['recalculate_existing']) && empty($data['confirm_history'])) {
            throw new HttpResponseException(response()->json([
                'message' => '重算涉及历史考勤，请核实结薪范围后确认。', 'requires_confirmation' => true,
            ], 409));
        }
    }

    public function applyCompanyDayOverrides(array $payload, object $actor): array
    {
        abort_unless($this->access->canManageCompanyCalendar($actor), 403, '没有全公司考勤日历管理权限。');
        $data = $this->validateDayOverrides($payload, true);
        $this->requireHistoryConfirmation($data);
        $dates = array_column($data['changes'], 'date');
        sort($dates);
        $recalculate = $data['recalculate_existing'] ?? false;

        return DB::transaction(function () use ($data, $dates, $actor, $recalculate) {
            $warnings = [];
            $saved = $this->config->persistCompanyDateOverrides(
                $data['expected_version'], $data['changes'], $actor,
                function () use ($dates, &$warnings): void {
                    $warnings = $this->guardCompanyCalendarChanges($dates);
                }
            );
            // 同一请求的排班、补休服务共享作息缓存。重算必须先看到刚写入的日历，回滚后也不能保留临时配置。
            $this->resetCalendarCache();
            try {
                if ($recalculate) {
                    app(AttendanceScheduleAndLedgerService::class)->recalculateCompanyDates($dates, $actor);
                }
                $result = [
                    'expected_version' => $saved['business_version'], 'affected_dates' => $dates,
                    'recalculated' => $recalculate, 'warnings' => $warnings,
                ];
                $this->access->log($actor, 'apply_company_day_overrides', $saved['service_id'], $result + [
                    'before' => $saved['before'], 'after' => $saved['after'], 'reason' => $data['reason'] ?? null,
                ]);

                return $result + ['schedule_reference' => $this->config->scheduleReference()];
            } finally {
                $this->resetCalendarCache();
            }
        }, 3);
    }

    /** 在公司配置写锁内检查。稀疏选日可能相隔数年，只取各部门首日生效版与后续版本，不逐日查库。 */
    public function guardCompanyCalendarChanges(array $dates): array
    {
        if (!$dates) return [];
        sort($dates);
        $from = $dates[0];
        $initial = DB::table(self::TABLE.' as prior')->select('prior.id')
            ->whereColumn('prior.department_legacy_id', self::TABLE.'.department_legacy_id')
            ->where('prior.enabled', true)->where('prior.effective_from', '<=', $from)
            ->orderByDesc('prior.effective_from')->orderByDesc('prior.version_no')->limit(1);
        $versions = $this->effectiveRules(max($dates))
            ->where(fn (Builder $q) => $q->where('effective_from', '>', $from)->orWhere('id', '=', $initial))
            ->orderBy('effective_from')->orderBy('version_no')
            ->get(['department_legacy_id', 'effective_from', 'rule_json'])->groupBy('department_legacy_id');
        $departments = $versions->keys()->sort();
        $names = DB::table('erp_departments')->whereIn('legacy_id', $departments)->pluck('name', 'legacy_id');
        $warnings = [];
        foreach ($departments as $id) {
            $name = $names[$id] ?? '部门 #'.$id;
            $rows = $versions->get($id, []);
            $rule = [];
            $next = 0;
            foreach ($dates as $date) {
                // 同日多版取版本号最高的一版，只有当日有效的部门特例才能挡住公司设置。
                while (isset($rows[$next]) && $rows[$next]->effective_from <= $date) {
                    $rule = json_decode($rows[$next++]->rule_json, true, flags: JSON_THROW_ON_ERROR);
                }
                foreach (self::OVERRIDES as $field) {
                    if (in_array($date, $rule[$field] ?? [], true)) {
                        $warnings[] = "{$name}在 {$date} 存在部门单独调休设置，将继续优先于全公司设置。";
                        break;
                    }
                }
            }
        }

        return $warnings;
    }

    public function applyDayOverrides(int $departmentLegacyId, array $payload, object $actor): array
    {
        $this->access->authorize($actor, 'attendance.rule.manage', $departmentLegacyId);
        $data = $this->validateDayOverrides($payload, false);
        $labels = ['default' => '恢复默认', 'rest_day' => '调休休息', 'workday' => '调休上班', 'holiday' => '部门节假日'];
        $data['change_summary'] = $this->dayChangeSummary($data, $labels);

        return $this->publishVersion($departmentLegacyId, $data, $actor, action: 'apply_day_overrides');
    }

    public function applyDayHeadcounts(int $departmentLegacyId, array $payload, object $actor): array
    {
        $this->access->authorize($actor, 'attendance.rule.manage', $departmentLegacyId);
        $count = 'required_if:changes.*.mode,custom|nullable|integer:strict|between:0,'.self::MAX_ROLE_HEADCOUNT;
        $data = Validator::make($payload, [
            'expected_version' => 'required|integer:strict|min:0',
            'company_calendar_version' => 'sometimes|integer:strict|min:0',
            'changes' => 'required|array|list|min:1|max:62',
            'changes.*' => 'required|array:date,mode,primary,secondary',
            'changes.*.date' => 'required|date_format:Y-m-d|distinct:strict',
            'changes.*.mode' => 'required|string|in:custom,default',
            'changes.*.primary' => $count, 'changes.*.secondary' => $count,
            'reason' => 'nullable|string|max:200',
        ], [
            'changes.*.date.distinct' => '同一日期只能调整一次。', 'changes.*.date.date_format' => '请填写有效的调整日期。',
            'changes.*.mode.in' => '请选择指定主副值人数或恢复默认人数。', 'changes.max' => '一次最多调整 62 个日期。',
            'changes.*.primary.*' => '请填写 0 至 20 的整数作为主值人数。',
            'changes.*.secondary.*' => '请填写 0 至 20 的整数作为副值人数。',
        ])->validate();
        $dates = array_column($data['changes'], 'date');
        foreach ($dates as $date) abort_unless($this->validDate($date), 422, '请填写正确的调整日期。');
        $data['effective_from'] = min($dates);
        $data['recalculate_existing'] = false;
        $data['change_summary'] = $this->dayChangeSummary($data, ['custom' => '指定人数', 'default' => '恢复默认人数']);

        return $this->publishVersion($departmentLegacyId, $data, $actor, action: 'apply_day_headcounts');
    }

    private function dayChangeSummary(array $data, array $labels): string
    {
        $summary = implode('、', array_map(static fn ($row) => $row['date'].' '.($row['mode'] === 'custom'
            ? "设为 {$row['primary']}主/{$row['secondary']}副" : $labels[$row['mode']]), $data['changes']));
        $reason = trim($data['reason'] ?? '');
        $suffix = $reason === '' ? '' : '（'.$reason.'）';
        // 摘要列最多 500 字，长批次按类型汇总，完整逐日变更保留在操作日志中。
        if (mb_strlen($summary.$suffix) > 500) {
            $counts = array_count_values(array_column($data['changes'], 'mode'));
            $parts = [];
            foreach ($counts as $mode => $count) $parts[] = $labels[$mode].' '.$count.' 天';
            $summary = $data['effective_from'].' 至 '.max(array_column($data['changes'], 'date')).'，'.implode('、', $parts);
        }

        return $summary.$suffix;
    }

    /** 快捷入口只在取得部门锁后合并当日生效规则，避免覆盖并发修改的调休、人数或补休设置。 */
    private function publishVersion(
        int $departmentLegacyId, array $data, object $actor, ?array $rule = null, string $action = 'save_duty_rule',
    ): array {
        return DB::transaction(function () use ($departmentLegacyId, $actor, $data, $rule, $action) {
            $from = $data['effective_from'];
            $companyVersion = $this->config->lockCompanyCalendarForReading();
            abort_if(isset($data['company_calendar_version']) && $companyVersion !== $data['company_calendar_version'],
                409, '公司日历配置已变更，请刷新后重试。');
            $this->resetCalendarCache();
            // 在首个版本还不存在时也要互斥。锁部门后按最新创建的版本校验，未来生效的草案同样不能被覆盖。
            $dept = $this->access->department($departmentLegacyId, true);
            $this->access->authorize($actor, 'attendance.rule.manage', $departmentLegacyId);
            $latest = (int) DB::table(self::TABLE)->where('department_legacy_id', $departmentLegacyId)
                ->orderByDesc('version_no')->lockForUpdate()->value('version_no');
            abort_if((int) ($data['expected_version'] ?? $latest) !== $latest
                || (int) ($data['lock_version'] ?? $latest) !== $latest, 409, '部门规则已变化，请刷新核对后再保存。');

            $enabled = (bool) ($data['enabled'] ?? true);
            $next = DB::table(self::TABLE)->where('department_legacy_id', $departmentLegacyId)
                ->where('enabled', true)->where('effective_from', '>', $from)->min('effective_from');
            $dates = $summary = null;
            if ($rule === null) {
                $dates = array_column($data['changes'], 'date');
                // 日期之间有其他生效版本时，写入较早的区间无法覆盖后半批。整个请求须先拒绝，不能部分成功。
                abort_if($next && max($dates) >= $next, 422, $next.' 起有另一版部门规则，所选日期跨生效区间，请分次调整。');
                $active = $this->getEffectiveRule($departmentLegacyId, $from);
                $previous = $active['rule_json'];
                // 未配置过值班的部门不能通过快捷操作顺带引入推荐的值班补休。
                $rule = $active['is_default_standard'] ? $this->template(false) : $previous;
                if ($action === 'apply_day_headcounts') {
                    foreach ($data['changes'] as $change) {
                        $date = $change['date'];
                        if ($change['mode'] === 'default') {
                            unset($rule['custom_headcounts'][$date]);
                        } else {
                            $rule['custom_headcounts'][$date] = Arr::only($change, ['primary', 'secondary']);
                        }
                    }
                    $describe = fn ($date, $json) => $this->roleHeadcounts($date, $json)
                        + ['has_custom_headcount' => isset($json['custom_headcounts'][$date])];
                } else {
                    foreach (self::OVERRIDES as $key) $rule[$key] = array_values(array_diff($rule[$key], $dates));
                    foreach ($data['changes'] as $change) {
                        if ($change['mode'] !== 'default') $rule[self::OVERRIDES[$change['mode']]][] = $change['date'];
                    }
                    $describe = $this->dayInfo(...);
                }
                $rule = $this->normalize($rule);
                $summary = array_map(fn ($change) => [
                    'date' => $change['date'], 'mode' => $change['mode'],
                    'before' => $describe($change['date'], $previous),
                ] + $describe($change['date'], $rule), $data['changes']);
            }
            $roster = DB::table('erp_attendance_duty_schedules')->where('department_legacy_id', $departmentLegacyId)
                ->where('duty_date', '>=', $from)->when($next, fn ($q) => $q->where('duty_date', '<', $next))
                ->when($dates, fn ($q) => $q->whereIn('duty_date', $dates));
            $affected = $enabled ? $roster->count() : 0;
            $this->requireHistoryConfirmation($data);
            $recalculate = $enabled && !empty($data['recalculate_existing']);
            $name = $this->access->actor($actor)['name'];
            $id = DB::table(self::TABLE)->insertGetId([
                'department_legacy_id' => $departmentLegacyId, 'department_name' => $dept->name,
                'version_no' => $latest + 1, 'lock_version' => $latest + 1, 'effective_from' => $from,
                'status' => $enabled ? 'active' : 'disabled', 'enabled' => $enabled, 'ai_assisted' => (bool) ($data['ai_assisted'] ?? false),
                'rule_json' => json_encode($rule, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'change_summary' => $data['change_summary'] ?? null,
                'created_by' => $actor->legacy_id, 'created_by_name' => $name,
                'updated_by' => $actor->legacy_id, 'updated_by_name' => $name,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($recalculate) {
                // 重算在同一事务内完成，任何一条冲正或考勤重算失败时，版本号和流水也必须撤回。
                app(AttendanceScheduleAndLedgerService::class)->recalculateFrom($departmentLegacyId, $from, $actor, $next, $dates);
            }
            $extra = $dates ? ['affected_dates' => $summary, 'reason' => $data['reason'] ?? null] : [];
            $this->access->log($actor, $action, $id, $extra + [
                'department_legacy_id' => $departmentLegacyId, 'version_no' => $latest + 1,
                'effective_from' => $from, 'affected_schedule_count' => $affected, 'recalculated' => $recalculate,
                'enabled' => $enabled, 'ai_assisted' => (bool) ($data['ai_assisted'] ?? false),
            ]);

            return $this->hydrate(DB::table(self::TABLE)->find($id)) + $extra
                + ['affected_schedule_count' => $affected, 'expected_version' => $latest + 1];
        });
    }

    public function resetCalendarCache(): void
    {
        $this->calendar = null;
    }

    private function calendar(): array
    {
        return $this->calendar ??= $this->config->scheduleConfig();
    }

    public function standardWorkHours(): float
    {
        return (float) $this->calendar()['standard_work_hours'];
    }

    public function dayType(string $date, array $ruleJson, ?array $calendar = null): string
    {
        return $this->dayInfo($date, $ruleJson, $calendar)['day_type'];
    }

    /** 人数控制默认轮排和个人可用名额。部门临时增排仍按每条实际班次独立结算。 */
    public function roleHeadcounts(string $date, array $ruleJson, ?array $calendar = null): array
    {
        $custom = $ruleJson['custom_headcounts'][$date] ?? null;
        if ($custom !== null) {
            return ['primary' => (int) $custom['primary'], 'secondary' => (int) $custom['secondary']];
        }
        if ($this->dayType($date, $ruleJson, $calendar) === 'workday') {
            return [
                'primary' => (int) ($ruleJson['workday_primary']['headcount'] ?? 1),
                'secondary' => (int) ($ruleJson['workday_secondary']['headcount'] ?? 0),
            ];
        }

        return [
            'primary' => (int) ($ruleJson['rest_day_primary']['headcount'] ?? 1),
            'secondary' => (int) ($ruleJson['rest_day_secondary']['headcount'] ?? 1),
        ];
    }

    private function weeklyPolicy(array $ruleJson, array $calendar, ?array $userProfile = null): array
    {
        $personal = DingTalkAttendanceProfileService::weeklyPolicy($userProfile);
        if ($personal !== null) return $personal;

        $schedule = $ruleJson['rest_schedule'] ?? self::REST_SCHEDULE;
        $mode = $schedule['mode'] ?? 'inherit_company';
        $department = $mode !== 'inherit_company';
        $source = $department ? $schedule : $calendar;
        $policy = $department ? ($mode === 'weekly' ? 'custom_weekly' : $mode) : ($calendar['rest_policy'] ?? 'sunday_only');

        return [
            'source' => $department ? 'department' : 'company',
            'mode' => $department ? $mode : $policy, 'rest_policy' => $policy,
            'rest_weekdays' => match ($policy) {
                'custom_weekly' => $source['rest_weekdays'] ?? [], 'weekend' => [6, 7], default => [7],
            },
            'alternate_base_date' => $policy === 'single_double' ? ($source['alternate_base_date'] ?? null) : null,
        ];
    }

    public function effectiveRestSummary(array $ruleJson, ?array $calendar = null, ?array $userProfile = null): array
    {
        $calendar ??= $this->calendar();
        $policy = $this->weeklyPolicy($ruleJson, $calendar, $userProfile);
        if (!empty($userProfile['is_exempt'])) $policy['is_exempt'] = true;
        $label = $this->config->restPolicyLabel($policy);
        if ($policy['mode'] === 'weekly') {
            $label = match ($policy['rest_weekdays']) {
                [6, 7] => '周末双休', [7] => '周日单休', default => $label,
            };
        }

        return Arr::except($policy, 'rest_policy') + ['label' => $label,
            'statutory_holidays_enabled' => ($calendar['statutory_holidays_enabled'] ?? false) === true];
    }

    /** 展示、排班、补休和考勤共用此优先级。显式传入的旧结算快照缺少开关时绝不追溯启用法定日历。 */
    public function dayInfo(string $date, array $ruleJson, ?array $calendar = null, ?array $userProfile = null): array
    {
        $calendar ??= $this->calendar();
        $statutory = $this->statutory->lookup($date);
        $name = $short = null;
        if (in_array($date, $ruleJson['custom_workdays'] ?? [], true)) {
            $source = 'dept_workday';
        } elseif (in_array($date, $ruleJson['custom_rest_days'] ?? [], true)) {
            $source = 'dept_rest_day';
        } elseif (in_array($date, $ruleJson['custom_holidays'] ?? [], true)) {
            $source = 'dept_holiday';
            $name = $statutory['name'] ?? '部门节假日';
            $short = $statutory['short_name'] ?? $name;
        } elseif (in_array($date, $calendar['company_workdays'] ?? [], true)) {
            $source = 'company_workday';
        } elseif (in_array($date, $calendar['company_rest_days'] ?? [], true)) {
            $source = 'company_rest_day';
        } elseif ($entry = Arr::first($calendar['company_holidays'] ?? [], static fn ($row) => $row['date'] === $date)) {
            $source = 'company_holiday';
            $name = trim($entry['name'] ?? '') ?: '公司放假';
        } elseif (($calendar['statutory_holidays_enabled'] ?? false) === true && $statutory) {
            $source = 'statutory_holiday';
            $name = $statutory['name'];
            $short = $statutory['short_name'];
        } else {
            // 个人组只决定常规周休，不能覆盖部门或公司的调休、放假和法定日期。
            $policy = $this->weeklyPolicy($ruleJson, $calendar, $userProfile);
            $source = !$this->config->isRestDay($date, $policy) ? 'regular_workday' : match ($policy['source']) {
                'dingtalk_user' => 'user_weekly_rest', 'department' => 'dept_weekly_rest', default => 'company_weekly_rest',
            };
        }

        return [
            'day_type' => match ($source) {
                'dept_holiday', 'company_holiday', 'statutory_holiday' => 'holiday',
                'dept_rest_day', 'company_rest_day', 'user_weekly_rest', 'dept_weekly_rest', 'company_weekly_rest' => 'rest_day',
                default => 'workday',
            },
            'day_type_source' => $source, 'holiday_name' => $name, 'holiday_short_name' => $short ?? $name,
            'is_statutory_holiday' => $source === 'statutory_holiday',
            'statutory_holiday_name' => $statutory['name'] ?? null,
            'is_adjusted_workday' => in_array($source, ['dept_workday', 'company_workday'], true),
            'is_adjusted_rest' => in_array($source, ['dept_rest_day', 'company_rest_day'], true),
        ];
    }

    public function effectiveEnd(string $date, int $earlyLeaveMinutes, ?array $season = null): string
    {
        $season ??= $this->config->seasonForDate($date, $this->calendar());
        $end = CarbonImmutable::parse($date.' '.$season['work_end'])->subMinutes($earlyLeaveMinutes);
        return $end->toDateString() < $date ? $season['work_start'] : max($season['work_start'], $end->format('H:i'));
    }

    /** 未结算月历的预计额度与正式入账都按人日分配，不为月历预估额外查询次日上午的日历。 */
    public function dutyAllocation(string $date, array $ruleJson, array $schedules, ?array $calendar = null): array
    {
        $regular = $promo = [];
        $minutes = 0;
        $morning = $morningDepartment = $morningRole = null;
        $working = $this->dayType($date, $ruleJson, $calendar) === 'workday';
        foreach ($schedules as $row) {
            $id = $row->id;
            $role = $row->duty_role;
            if (in_array($role, ['promo_sales', 'promo_support'], true)) {
                $key = $role === 'promo_sales' ? 'sales_comp_days' : 'support_comp_days';
                $promo[$id] = (float) ($row->override_comp_days ?? $ruleJson['promo'][$key] ?? 0);
                continue;
            }
            $terms = $ruleJson[($working ? 'workday_' : 'rest_day_').$role] ?? [];
            $regular[$id] = (float) ($row->override_comp_days ?? $terms['comp_days'] ?? 0);
            if ($working) {
                $minutes = (int) ($row->override_early_leave_minutes ?? $terms['early_leave_minutes'] ?? 0);
                if (($terms['comp_mode'] ?? null) === 'next_morning') {
                    $morning = $id;
                    $morningRole = $role;
                    $morningDepartment = $row->department_legacy_id ?? null;
                }
            }
        }
        $amounts = $regular + $promo;
        if ($regular && $promo) {
            $policy = $ruleJson['promo']['overlap_policy'] ?? 'max';
            if ($policy === 'override') {
                $amounts = array_fill_keys(array_keys($regular), 0.0) + $promo;
            } elseif ($policy === 'max') {
                $best = array_search(max($amounts), $amounts, true);
                foreach ($amounts as $id => $value) if ($id !== $best) $amounts[$id] = 0.0;
            }
        }
        return compact('amounts', 'minutes', 'morning', 'morningDepartment', 'morningRole');
    }

    /** 合并撞期后只按实际获分配的主副值岗位扣次日上午，不能从大促奖励中扣。 */
    public function benefits(string $date, array $ruleJson, array $schedules, ?array $calendar = null): array
    {
        ['amounts' => $amounts, 'minutes' => $minutes, 'morning' => $morning,
            'morningDepartment' => $morningDepartment, 'morningRole' => $morningRole]
            = $this->dutyAllocation($date, $ruleJson, $schedules, $calendar);
        $morningDate = null;
        $morningDays = min(0.5, $amounts[$morning] ?? 0.0);
        if ($morningDays > 0 && isset($calendar['settled_duty_id']) && array_key_exists('next_morning_date', $calendar)) {
            // 跨版本顺延时，仅凭来源版本无法重建当时的目标日。null 表示当时已决定转余额。
            $morningDate = $calendar['next_morning_date'];
            if ($morningDate === null) $morningDays = 0.0;
        } elseif ($morningDays > 0) {
            // 实际排班按目标日期的生效日历顺延。试算没有真实部门行，旧快照也不得读取后来发布的版本。
            $live = $morningDepartment && ($calendar === null
                || (array_key_exists('statutory_holidays_enabled', $calendar) && !isset($calendar['settled_duty_id'])));
            $next = CarbonImmutable::parse($date)->addDay();
            $window = [];
            while (true) {
                $target = $next->toDateString();
                if ($live && !isset($window[$target])) {
                    $window = $this->effectiveRuleCalendar((int) $morningDepartment, $next, $next->addDays(30));
                }
                if ($this->dayType($target, $window[$target]['rule_json'] ?? $ruleJson, $calendar) === 'workday') break;
                if (($ruleJson['workday_'.$morningRole]['next_day_rest_policy'] ?? 'defer_next_workday') === 'to_ledger') {
                    $morningDays = 0.0;
                    break;
                }
                $next = $next->addDay();
            }
            if ($morningDays > 0) $morningDate = $next->toDateString();
        }

        return [
            'amounts' => $amounts, 'early_leave_minutes' => $minutes, 'morning_date' => $morningDate,
            'morning_days' => $morningDays, 'morning_schedule_id' => $morningDate ? $morning : null,
        ];
    }

    public function simulateRuleCases(
        int $departmentLegacyId, array $candidateRuleJson, ?array $currentRuleJson, string $effectiveFrom, object $actor,
    ): array {
        abort_unless($this->validDate($effectiveFrom), 422, '请填写正确的生效日期。');
        $candidate = $this->normalize($candidateRuleJson);
        $current = $currentRuleJson ? $this->normalize($currentRuleJson) : [];
        $diffs = [];
        foreach ($candidate as $group => $values) {
            // 日历是集合，按整份日期清单对比，删除原有日期也要显示。
            $whole = str_starts_with($group, 'custom_') || $group === 'rest_schedule';
            foreach ($whole ? [$group => $values] : Arr::dot([$group => $values]) as $key => $value) {
                $old = Arr::get($current, $key, $group === 'custom_headcounts' ? [] : null);
                if ($old !== $value) $diffs[] = ['field' => $key, 'before' => $old, 'after' => $value];
            }
        }
        $first = CarbonImmutable::parse($effectiveFrom);
        $work = $beforeRest = $rest = null;
        // 无周休或只上班一天的制度可能根本没有某个示例，不能无限查找下一次休息或连班。
        for ($i = 0; $i < 400 && (!$work || !$beforeRest || !$rest); $i++) {
            $date = $first->addDays($i);
            $ymd = $date->toDateString();
            // 试算必须覆盖工作日次日补休及顺延两条路径。双休周的周六已是休息日，不能拿它模拟工作日。
            $type = $this->dayType($ymd, $candidate);
            if ($type !== 'workday') {
                $rest ??= $ymd;
                continue;
            }
            if ($this->dayType($date->addDay()->toDateString(), $candidate) === 'workday') $work ??= $ymd;
            else $beforeRest ??= $ymd;
        }
        // 不设岗只展示人数差异，避免用留存的单人补休标准暗示该岗位仍会自动排班。
        $examples = [];
        if ($candidate['workday_primary']['headcount'] > 0) {
            $examples[] = ['工作日主值', $work, ['primary']];
            $examples[] = ['工作日主值遇休息日', $beforeRest, ['primary']];
        }
        if ($candidate['workday_secondary']['headcount'] > 0
            && $candidate['workday_secondary'] !== ($current['workday_secondary'] ?? null)) {
            $examples[] = ['工作日副值', $work ?? $beforeRest, ['secondary']];
        }
        if ($candidate['rest_day_primary']['headcount'] > 0) {
            $examples[] = ['休息日主值', $rest, ['primary']];
        }
        if ($candidate['rest_day_secondary']['headcount'] > 0
            && $candidate['rest_day_secondary'] !== ($current['rest_day_secondary'] ?? null)) {
            $examples[] = ['休息日副值', $rest, ['secondary']];
        }
        if ($candidate['promo'] !== ($current['promo'] ?? null)) {
            $examples[] = $candidate['rest_day_primary']['headcount'] > 0
                ? ['活动遇休息日主值', $rest, ['primary', 'promo_sales']]
                : ['休息日活动值班', $rest, ['promo_sales']];
            if ($candidate['promo']['support_comp_days'] !== ($current['promo']['support_comp_days'] ?? null)) {
                $examples[] = ['跨部门支援', $rest, ['promo_support']];
            }
        }
        // 试算仅使用规则管理范围内的在职人员。场景不生成排班，也不改变任何人的补休账本。
        $people = $this->access->staff($actor, $departmentLegacyId, 'attendance.rule.manage')
            ->orderBy('user_legacy_id')->limit(count($examples))->pluck('user_name')->all();
        $simulations = [];
        foreach ($examples as $index => [$title, $date, $roles]) {
            if ($date === null) continue;
            $name = $people ? $people[$index % count($people)] : '示例员工';
            $rows = [];
            foreach ($roles as $i => $role) $rows[] = (object) ['id' => $i + 1, 'duty_role' => $role];
            $simulations[] = [
                'title' => $title, 'date' => $date, 'user_name' => $name, 'roles' => $roles,
                'before' => $this->scenario($date, $current, $rows), 'after' => $this->scenario($date, $candidate, $rows),
            ];
        }

        return ['department_legacy_id' => $departmentLegacyId, 'effective_from' => $effectiveFrom, 'diffs' => $diffs,
            'effective_rest_summary' => $this->effectiveRestSummary($candidate),
            'simulations' => $simulations, 'uses_example_staff' => !$people];
    }

    private function scenario(string $date, array $rule, array $rows): array
    {
        $result = $this->benefits($date, $rule, $rows);
        $earned = round(array_sum($result['amounts']), 2);
        $info = $this->dayInfo($date, $rule);
        $working = $info['day_type'] === 'workday';

        return $info + [
            'effective_work_end' => $working ? $this->effectiveEnd($date, $result['early_leave_minutes']) : null,
            'early_leave_exempt' => $working && $result['early_leave_minutes'] > 0,
            'next_morning_exempt' => $result['morning_date'] === CarbonImmutable::parse($date)->addDay()->toDateString(),
            'morning_date' => $result['morning_date'], 'morning_days' => $result['morning_days'],
            'earned_days' => $earned, 'ledger_days' => round($earned - $result['morning_days'], 2),
        ];
    }
}
