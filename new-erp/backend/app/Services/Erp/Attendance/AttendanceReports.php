<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

trait AttendanceReports
{
    private const REPORT_PERSON = ['user_legacy_id', 'user_name', 'department_legacy_id', 'department_name'];
    private const DAILY_ANOMALIES = ['attention', 'late', 'early_leave', 'missing', 'absent'];
    public const REPORT_STATUSES = [
        'normal' => '正常', 'exempt_normal' => '规则豁免正常', 'leave' => '请假',
        'duty_settled' => '值班已结算', 'attention' => '待核验', 'rest' => '休息',
        'late' => '迟到', 'early_leave' => '早退', 'missing' => '缺卡', 'absent' => '旷工',
    ];

    private function reportInput(array $filters, object $actor, string $permission = 'attendance.view'): array
    {
        $this->access->authorize($actor, $permission);
        $input = Validator::make($filters, [
            'department_legacy_id' => 'nullable|integer|min:1', 'user_legacy_id' => 'nullable|integer|min:1',
            'keyword' => 'nullable|string|max:100', 'page' => 'integer|min:1|max:1000000',
            'per_page' => 'integer|between:1,100', 'month' => 'nullable|date_format:Y-m',
            'date_from' => 'nullable|date_format:Y-m-d', 'date_to' => 'nullable|date_format:Y-m-d',
            'status' => ['nullable', Rule::in(array_keys(self::REPORT_STATUSES))],
            'duty_role' => 'nullable|in:primary,secondary,promo_sales,promo_support,next_morning_comp',
            'change_type' => 'nullable|in:duty_earn,next_morning_use,dingtalk_comp_deduct,manual_adjust,schedule_reversal,expire,annual_plan_duty_bonus,annual_plan_reversal',
        ])->validate();
        if (isset($input['date_from'], $input['date_to'])) {
            abort_if($input['date_from'] > $input['date_to'], 422, '开始日期不能晚于结束日期。');
        }
        $dept = isset($input['department_legacy_id']) ? (int) $input['department_legacy_id'] : null;
        $input['department_legacy_id'] = $dept;
        $input['permission'] = $permission;
        $input['keyword'] = trim($input['keyword'] ?? '');
        if ($dept !== null) $this->access->authorize($actor, $permission, $dept);

        if (isset($input['user_legacy_id'])) {
            $id = (int) $input['user_legacy_id'];
            // 人员调动后，原部门仍可查当时归属本部门的历史事实，按员工筛选也不得扩大范围。
            abort_unless($this->access->staff($actor, $dept, $permission)->where('user_legacy_id', $id)->exists()
                || $this->access->scope(DB::table('erp_attendance_daily_records'), $actor, $dept, $permission)->where('user_legacy_id', $id)->exists()
                || $this->access->scope(DB::table('erp_attendance_comp_leave_logs'), $actor, $dept, $permission)->where('user_legacy_id', $id)->exists(),
                403, '无权查看该员工考勤。');
        }

        return $input;
    }

    private function reportFilters(Builder $query, array $input, bool $dated = false, bool $searchApprovals = false,
        bool $searchDepartment = false): Builder
    {
        if (isset($input['user_legacy_id'])) $query->where('user_legacy_id', $input['user_legacy_id']);
        if ($input['keyword'] !== '') {
            $like = '%'.$input['keyword'].'%';
            $query->where(function (Builder $filter) use ($like, $searchApprovals, $searchDepartment) {
                $filter->where('user_name', 'like', $like);
                if ($searchDepartment) $filter->orWhere('department_name', 'like', $like);
                if ($searchApprovals) {
                    $filter->orWhereRaw("JSON_SEARCH(approvals_json, 'one', ?, NULL,
                        '$[*].dingtalk_instance_id', '$[*].dingtalk_business_id') IS NOT NULL", [$like]);
                }
            });
        }
        if ($dated) {
            if (isset($input['date_from'])) $query->where('work_date', '>=', $input['date_from']);
            if (isset($input['date_to'])) $query->where('work_date', '<=', $input['date_to']);
            if (isset($input['month'])) $query->whereBetween('work_date', $this->reportMonth($input));
        }

        return $query;
    }

    private function reportPage(Builder $query, array $input): array
    {
        $page = $query->paginate((int) ($input['per_page'] ?? 10), ['*'], 'page', (int) ($input['page'] ?? 1));

        return ['items' => $page->items(), 'total' => $page->total(),
            'page' => $page->currentPage(), 'per_page' => $page->perPage()];
    }

    private function reportMonth(array $input): array
    {
        $month = $input['month'] ?? now('Asia/Shanghai')->format('Y-m');
        $first = CarbonImmutable::parse($month.'-01', 'Asia/Shanghai');

        return [$first->toDateString(), $first->endOfMonth()->toDateString()];
    }

    /** 逐条异常追查按姓名检索并附正式状态分布。页面原有的审批号搜索、按状态精确筛选保持不变。 */
    public function listDaily(array $filters, object $actor, bool $traceExceptions = false): array
    {
        $input = $this->reportInput($filters, $actor);
        $query = $this->access->scope(DB::table('erp_attendance_daily_records'), $actor, $input['department_legacy_id']);
        $this->reportFilters($query, $input, dated: true, searchApprovals: !$traceExceptions);
        if (isset($input['status'])) {
            $query->where(function (Builder $filter) use ($input, $traceExceptions) {
                $filter->whereRaw('COALESCE(manual_status, status) = ?', [$input['status']]);
                // 助手追查异常时同时给出尚待人工核验的线索，但实际计数始终按正式状态分列。
                $pending = AttendanceDailyEvaluator::PENDING_LABELS[$input['status']] ?? null;
                if ($traceExceptions && $pending) {
                    $filter->orWhere(fn (Builder $q) => $q->whereNull('manual_status')
                        ->where('status', 'attention')->where('status_label', $pending));
                }
            });
        }
        if (isset($input['duty_role'])) $query->where('duty_role', $input['duty_role']);
        if ($traceExceptions) {
            if (isset($filters['needs_verify'])) {
                $query->whereRaw('COALESCE(manual_status, status) '.($filters['needs_verify'] ? '=' : '<>').' ?', ['attention']);
            }
            $counts = (clone $query)->selectRaw('COALESCE(manual_status, status) AS effective_status, COUNT(*) AS amount')
                ->groupBy('effective_status')->pluck('amount', 'effective_status')->all();
        }
        $this->dailyProjection($query)->orderByDesc('work_date')->orderBy('user_legacy_id');
        $page = $this->reportPage($query, $input);
        $page['items'] = array_map($this->dailyRow(...), $page['items']);
        if ($traceExceptions) $page['status_counts'] = $counts + array_fill_keys(array_keys(self::REPORT_STATUSES), 0);

        return $page;
    }

    private function dailyProjection(Builder $query): Builder
    {
        return $query->select([
            'id', ...self::REPORT_PERSON, 'work_date', 'day_type', 'season_code', 'base_work_start', 'base_work_end',
            'effective_work_start', 'effective_work_end', 'first_check_in', 'last_check_out', 'span_hours', 'outside_count',
            'leave_hours', 'leave_days', 'overtime_workday_hours', 'overtime_rest_hours', 'overtime_holiday_hours',
            'trip_hours', 'out_hours', 'duty_role', 'duty_schedule_id', 'duty_rule_id', 'duty_rule_version',
            'status', 'status_label', 'exempt_reason', 'approvals_json', 'manual_status', 'manual_remark',
            'verified_by', 'verified_by_name', 'verified_at', 'synced_at',
        ])->selectRaw("JSON_EXTRACT(raw_snapshot_json, '$.schedule') AS schedule_snapshot");
    }

    public function listDailyMatrix(array $filters, object $actor): array
    {
        $input = $this->reportInput($filters, $actor);
        $options = Validator::make($filters, ['only_anomaly' => 'sometimes|boolean'])->validate();
        $today = CarbonImmutable::today('Asia/Shanghai');
        $start = isset($input['date_from']) ? CarbonImmutable::parse($input['date_from'], 'Asia/Shanghai') : null;
        $end = isset($input['date_to']) ? CarbonImmutable::parse($input['date_to'], 'Asia/Shanghai') : ($start?->addDays(6) ?? $today);
        $start ??= $end->subDays(6);
        abort_if($end > $start->addDays(30), 422, '矩阵视图单次最多查看 31 天，请缩短日期范围或切换到明细列表。');

        $dept = $input['department_legacy_id'];
        $visible = $this->access->scope(DB::table('erp_attendance_daily_records'), $actor, $dept)
            ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()]);
        if (isset($input['user_legacy_id'])) $visible->where('user_legacy_id', $input['user_legacy_id']);

        // 关键词和状态只决定员工是否入选，不能截断其余日期或改变最新归属、异常数。
        $records = clone $visible;
        if ($input['keyword'] !== '') {
            $matches = $this->reportFilters(clone $visible, $input, searchApprovals: true, searchDepartment: true);
            $records->whereIn('user_legacy_id', $matches->select('user_legacy_id'));
        }
        if (isset($input['status']) || isset($input['duty_role'])) {
            $matches = clone $visible;
            if (isset($input['status'])) $matches->whereRaw('COALESCE(manual_status, status) = ?', [$input['status']]);
            if (isset($input['duty_role'])) $matches->where('duty_role', $input['duty_role']);
            $records->whereIn('user_legacy_id', $matches->select('user_legacy_id'));
        }

        $anomalyEmployees = (clone $records)->whereIn(DB::raw('COALESCE(manual_status, status)'), self::DAILY_ANOMALIES)
            ->distinct()->count('user_legacy_id');
        $marks = implode(',', array_fill(0, count(self::DAILY_ANOMALIES), '?'));
        $ranked = $records->select(self::REPORT_PERSON)
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY user_legacy_id ORDER BY work_date DESC, id DESC) AS rn')
            ->selectRaw("SUM(CASE WHEN COALESCE(manual_status, status) IN ($marks) THEN 1 ELSE 0 END)
                OVER (PARTITION BY user_legacy_id) AS anomaly_count", self::DAILY_ANOMALIES);
        $people = DB::query()->fromSub($ranked, 'ranked')->where('rn', 1)
            ->orderByDesc('anomaly_count')->orderBy('department_legacy_id')->orderBy('user_legacy_id');
        if ($options['only_anomaly'] ?? false) $people->where('anomaly_count', '>', 0);
        $page = $this->reportPage($people, $input);

        // 即使已按人分页，也必须从相同的授权范围读格子，避免调岗员工其他部门的记录泄出。
        $cells = [];
        if ($page['items']) {
            $visible->whereIn('user_legacy_id', array_column($page['items'], 'user_legacy_id'));
            foreach ($this->dailyProjection($visible)->orderBy('work_date')->get() as $row) {
                $cells[$row->user_legacy_id][$row->work_date] = $this->dailyRow($row);
            }
        }
        $page['items'] = array_map(fn ($person) => $this->matrixEmployee($person, $cells[$person->user_legacy_id] ?? []),
            $page['items']);

        $rules = $dept === null ? [] : $this->rules->effectiveRuleCalendar($dept, $start, $end);
        $dates = [];
        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $date = $day->toDateString();
            $dates[] = ['date' => $date, 'weekday' => $day->dayOfWeekIso, 'is_today' => $day->equalTo($today)]
                + $this->rules->dayInfo($date, $rules[$date]['rule_json'] ?? []);
        }

        return ['date_from' => $start->toDateString(), 'date_to' => $end->toDateString(), 'dates' => $dates,
            'anomaly_employee_count' => $anomalyEmployees] + $page;
    }

    private function matrixEmployee(object $person, array $cells): array
    {
        // 其余小计不参与分页，只遍历本页已取出的日记录。值班是额外身份，正常值班也计入正常。
        $summary = ['anomaly_count' => (int) $person->anomaly_count, 'normal_count' => 0, 'leave_count' => 0,
            'duty_count' => 0, 'rest_count' => 0];
        foreach ($cells as $cell) {
            $status = $cell['effective_status'];
            $duty = $status === 'duty_settled' || ($cell['day_type'] === 'workday' && $cell['duty_role']);
            if ($duty) $summary['duty_count']++;
            $away = $status === 'exempt_normal' && !$cell['manual_status'] && !$cell['dingtalk_exempt'] && !$duty
                && ($cell['trip_hours'] > 0 || $cell['out_hours'] > 0);
            if ($status === 'rest') $summary['rest_count']++;
            elseif ($status === 'leave' || $away) $summary['leave_count']++;
            elseif (in_array($status, ['normal', 'exempt_normal', 'duty_settled'], true)) $summary['normal_count']++;
        }

        $latest = end($cells);
        $rest = $latest['effective_rest_summary']['label'] ?? null;
        if (!$rest && !empty($latest['rest_policy'])) $rest = $this->config->restPolicyLabel($latest);

        return array_intersect_key((array) $person, array_flip(self::REPORT_PERSON)) + [
            'dingtalk_group_name' => $latest['dingtalk_group_name'] ?? $latest['effective_rest_summary']['group_name'] ?? null,
            'dingtalk_exempt' => $latest['dingtalk_exempt'] ?? false, 'rest_summary_label' => $rest,
            'summary' => $summary, 'cells' => $cells ?: (object) [],
        ];
    }

    private function dailyRow(object $row): array
    {
        $data = (array) $row;
        // 只投影日判定的作息字段。历史行没有排休快照时保留空值，不能拿今天的设置解释当时的工作日。
        $schedule = isset($row->schedule_snapshot)
            ? json_decode($row->schedule_snapshot, true, flags: JSON_THROW_ON_ERROR)
            : (json_decode($row->raw_snapshot_json ?? '{}', true, flags: JSON_THROW_ON_ERROR)['schedule'] ?? []);
        $data['schedule_mode'] = $schedule['schedule_mode'] ?? match ($row->season_code) {
            'standard', 'all_year' => 'all_year', 'summer', 'winter' => 'seasonal', default => null,
        };
        $data['rest_policy'] = $schedule['rest_policy'] ?? null;
        $data['alternate_base_date'] = $schedule['alternate_base_date'] ?? null;
        $data['holiday_name'] = $schedule['holiday_name'] ?? null;
        $data['day_type_source'] = $schedule['day_type_source'] ?? null;
        $data['dingtalk_group_name'] = $schedule['dingtalk_group_name'] ?? null;
        $data['dingtalk_exempt'] = ($schedule['dingtalk_exempt'] ?? false) === true;
        $data['rest_weekdays'] = $schedule['rest_weekdays'] ?? null;
        $data['effective_rest_summary'] = is_array($schedule['effective_rest_summary'] ?? null)
            ? array_intersect_key($schedule['effective_rest_summary'], array_flip([
                'source', 'mode', 'rest_weekdays', 'alternate_base_date', 'label', 'statutory_holidays_enabled', 'group_name', 'is_exempt',
            ])) : null;
        $data['effective_status'] = $row->manual_status ?? $row->status;
        $data['effective_status_label'] = self::REPORT_STATUSES[$row->manual_status] ?? $row->status_label;
        $data['deviation'] = $this->dailyDeviation($data);
        $data['approvals'] = json_decode($row->approvals_json ?: '[]', true, flags: JSON_THROW_ON_ERROR);
        unset($data['dingtalk_userid'], $data['approvals_json'], $data['raw_snapshot_json'], $data['punches_json'], $data['schedule_snapshot']);

        return $data;
    }

    private function dailyDeviation(array $row): ?array
    {
        $status = $row['effective_status'];
        if (!in_array($status, self::DAILY_ANOMALIES, true)) return null;

        // 人工结论优先，只有未覆盖的系统待核验记录才按判定原文细分，不能从分钟数倒推考勤结论。
        $label = $row['manual_status'] === null ? $row['status_label'] : null;
        $first = $row['first_check_in'];
        $last = $row['last_check_out'];
        $morning = $row['duty_role'] === 'next_morning_comp';
        $late = $early = null;
        if ($label === '打卡尚未同步 · 待核验') {
            [$kind, $short] = ['unsynced', '未同步打卡'];
        } else {
            // 打卡保留完整日期（可能次日签退），只给排班线补考勤日。偏离不足一分钟也向上取整。
            if ($first && $row['effective_work_start']) {
                $start = CarbonImmutable::parse($row['work_date'].' '.$row['effective_work_start'], 'Asia/Shanghai');
                $seconds = CarbonImmutable::parse($first, 'Asia/Shanghai')->getTimestamp() - $start->getTimestamp();
                if ($seconds > 0) $late = (int) max(1, ceil($seconds / 60));
            }
            if ($last && $row['effective_work_end']) {
                $end = CarbonImmutable::parse($row['work_date'].' '.$row['effective_work_end'], 'Asia/Shanghai');
                $seconds = $end->getTimestamp() - CarbonImmutable::parse($last, 'Asia/Shanghai')->getTimestamp();
                if ($seconds > 0) $early = (int) max(1, ceil($seconds / 60));
            }
            [$kind, $short] = match (true) {
                $status === 'absent' => ['absent', '旷工'],
                $status === 'missing', $label === AttendanceDailyEvaluator::PENDING_LABELS['missing'] => match (true) {
                    !$first && !$last && !$morning => ['absent_punches', '全天缺卡'],
                    !$first && !$morning => ['miss_in', '缺上班卡'],
                    !$last => ['miss_out', '缺下班卡'],
                    default => ['missing', '缺卡'],
                },
                $status === 'late', $label === AttendanceDailyEvaluator::PENDING_LABELS['late']
                    => ['late', $late ? "迟到 {$late}分" : '迟到'],
                $status === 'early_leave', $label === AttendanceDailyEvaluator::PENDING_LABELS['early_leave']
                    => ['early_leave', $early ? "早退 {$early}分" : '早退'],
                default => ['attention', $row['effective_status_label']],
            };
        }

        return ['kind' => $kind, 'late_minutes' => $late, 'early_minutes' => $early, 'short_label' => $short,
            'severity' => in_array($kind, ['absent', 'absent_punches'], true) ? 'danger' : 'warn'];
    }

    private function dailyForActor(int $id, object $actor, string $permission = 'attendance.view', bool $lock = false): object
    {
        $query = $this->access->scope(DB::table('erp_attendance_daily_records'), $actor, null, $permission)->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if (!$row) {
            abort_if(DB::table('erp_attendance_daily_records')->where('id', $id)->exists(), 403, '无权访问该考勤记录。');
            abort(404, '考勤记录不存在。');
        }

        return $row;
    }

    public function dailyDetail(int $id, object $actor): array
    {
        $row = $this->dailyForActor($id, $actor);
        $data = $this->dailyRow($row);
        $data['punches'] = json_decode($row->punches_json ?: '[]', true, flags: JSON_THROW_ON_ERROR);
        // 仅展开当日命中的审批。审批号不能代替员工和部门范围校验，跨部门支援也不展开借调方的完整规则。
        $approvalIds = array_column($data['approvals'], 'id');
        $data['approvals'] = $this->access->scope(DB::table('erp_attendance_approval_records'), $actor)
            ->where('user_legacy_id', $row->user_legacy_id)->whereIn('id', $approvalIds)
            ->orderBy('start_time')->get()->map(function ($approval) {
                $payload = json_decode($approval->payload_json ?: '{}', true, flags: JSON_THROW_ON_ERROR);
                unset($approval->payload_json, $approval->dingtalk_userid);

                return (array) $approval + [
                    'form_fields' => $payload['form_fields'] ?? [], 'approval_flow' => $payload['approval_flow'] ?? [],
                ];
            })->all();
        $rule = $row->duty_rule_id ? DB::table('erp_attendance_duty_rules')
            ->where('department_legacy_id', $row->department_legacy_id)->where('id', $row->duty_rule_id)
            ->first(['id', 'version_no', 'effective_from', 'rule_json']) : null;
        if ($rule) {
            if (in_array($row->department_legacy_id,
                array_column($this->access->visibleDepartments($actor, 'attendance.rule.manage'), 'legacy_id'), true)) {
                $rule->rule_json = json_decode($rule->rule_json, true, flags: JSON_THROW_ON_ERROR);
            } else {
                unset($rule->rule_json);
            }
        }
        $data['rule'] = $rule;
        $data['verifications'] = DB::table('erp_operation_logs')
            ->where('module', 'attendance')->where('action', 'verify_daily')->where('target_id', $id)
            ->orderByDesc('id')->get(['operator_name', 'created_at', 'new_snapshot'])
            ->map(fn ($log) => [
                'operator_name' => $log->operator_name, 'created_at' => $log->created_at,
                'verification' => json_decode($log->new_snapshot ?: '{}', true, flags: JSON_THROW_ON_ERROR),
            ])->all();

        return $data;
    }

    public function verifyDaily(int $id, array $payload, object $actor): array
    {
        $this->access->authorize($actor, 'attendance.verify');

        return DB::transaction(function () use ($id, $payload, $actor) {
            $row = $this->dailyForActor($id, $actor, 'attendance.verify', true);
            $this->access->authorize($actor, 'attendance.verify', $row->department_legacy_id);
            $input = Validator::make($payload, [
                'manual_status' => ['nullable', 'required_without:manual_remark', Rule::in(array_keys(self::REPORT_STATUSES))],
                'manual_remark' => 'nullable|required_without:manual_status|string|max:500',
                'expected_verified_at' => 'nullable|date_format:Y-m-d H:i:s',
            ])->validate();
            abort_if(array_key_exists('expected_verified_at', $input) && $input['expected_verified_at'] !== $row->verified_at,
                409, '该考勤已被他人核验，请刷新后核对。');
            $operator = $this->access->actor($actor);
            // 只保存明确提交的覆盖状态或备注。单独补备注既不能默判为正常，也不能删除既有核验结论。
            $manual = array_intersect_key($input, ['manual_status' => true, 'manual_remark' => true]);
            $now = now();
            DB::table('erp_attendance_daily_records')->where('id', $id)->update($manual + [
                'verified_by' => $operator['id'], 'verified_by_name' => $operator['name'],
                'verified_at' => $now, 'updated_at' => $now,
            ]);
            $this->access->log($actor, 'verify_daily', $id, $manual + [
                'work_date' => $row->work_date, 'user_legacy_id' => $row->user_legacy_id, 'system_status' => $row->status,
                'previous_status' => $row->manual_status, 'previous_remark' => $row->manual_remark,
            ]);

            return $this->dailyDetail($id, $actor);
        });
    }

    public function listCompLeaveLedger(array $filters, object $actor, bool $summary = true): array
    {
        $permission = $summary && !empty($filters['for_adjustment']) ? 'attendance.verify' : 'attendance.view';
        $input = $this->reportInput($filters, $actor, $permission);
        $dept = $input['department_legacy_id'];
        $expiring = null;
        if (isset($filters['expiring_within_days'])) {
            Validator::make($filters, ['expiring_within_days' => 'integer|between:1,90'])->validate();
            $expiring = $this->expiringCredits($actor, $input, (int) $filters['expiring_within_days']);
        }
        if ($summary) {
            $staff = $this->access->staff($actor, $dept, $permission)->select(self::REPORT_PERSON)->orderBy('user_legacy_id');
            if ($expiring !== null) $staff->whereIn('user_legacy_id', array_keys($expiring['people']));
            $page = $this->reportPage($this->reportFilters($staff, $input), $input);
            $balances = $expiring['people'] ?? $this->ledger->balances(array_column($page['items'], 'user_legacy_id'));
            $page['items'] = array_map(fn ($person) => (array) $person + $balances[$person->user_legacy_id], $page['items']);

            return $page;
        }

        $query = $this->access->scope(DB::table('erp_attendance_comp_leave_logs'), $actor, $dept);
        $this->reportFilters($query, $input, dated: true);
        if ($expiring !== null) $query->whereIn('id', array_keys($expiring['logs']));
        if (isset($input['change_type'])) $query->where('change_type', $input['change_type']);
        $query->select('erp_attendance_comp_leave_logs.*')
            ->selectSub(DB::table('erp_attendance_duty_rules')->select('version_no')
                ->whereColumn('id', 'erp_attendance_comp_leave_logs.rule_id'), 'rule_version');

        $page = $this->reportPage($query->orderByDesc('created_at')->orderByDesc('id'), $input);
        foreach ($page['items'] as $log) {
            $log->change_type_label = match ($log->change_type) {
                'annual_plan_duty_bonus' => '放假主值补贴',
                'annual_plan_reversal' => '放假统筹撤销冲回',
                'duty_earn' => '值班补休入账', 'next_morning_use' => '次日上午补休',
                'dingtalk_comp_deduct' => '钉钉调休核销', 'manual_adjust' => '手工调整',
                'schedule_reversal' => '排班冲正', 'expire' => '补休到期',
                default => $log->change_type,
            };
        }
        if ($expiring !== null) {
            foreach ($page['items'] as $log) $log->expiring_days = $expiring['logs'][$log->id];
        }

        return $page;
    }

    /** 先按权限取临期入账，重放每位员工的实际核销后再分页，避免将当页小计误当成命中总数。 */
    private function expiringCredits(object $actor, array $input, int $within): array
    {
        $today = CarbonImmutable::today('Asia/Shanghai');
        $candidates = $this->access->scope(DB::table('erp_attendance_comp_leave_logs'), $actor,
            $input['department_legacy_id'], $input['permission'])
            ->whereBetween('expires_at', [$today->toDateString(), $today->addDays($within)->toDateString()])
            ->where('change_days', '>', 0);
        $people = $logs = [];
        (clone $candidates)->select('user_legacy_id')->distinct()->chunkById(100, function ($rows) use (
            $candidates, $within, &$people, &$logs
        ) {
            $ids = $rows->pluck('user_legacy_id')->all();
            $balances = $this->ledger->balances($ids, null, $within);
            foreach ((clone $candidates)->whereIn('user_legacy_id', $ids)->get(['id', 'user_legacy_id', 'expires_at']) as $log) {
                $user = $log->user_legacy_id;
                $amount = $balances[$user]['expiring_lots'][$log->id] ?? 0;
                if (!$amount) continue;
                $logs[$log->id] = $amount;
                $people[$user] ??= ['balance' => $balances[$user]['balance'], 'expiring_days' => 0, 'next_expiry' => $log->expires_at];
                $people[$user]['expiring_days'] = round($people[$user]['expiring_days'] + $amount, 2);
                $people[$user]['next_expiry'] = min($people[$user]['next_expiry'], $log->expires_at);
            }
        }, 'user_legacy_id');

        return compact('people', 'logs');
    }

    private function monthlySource(string $table, array $input, object $actor): Builder
    {
        // 已通过的未来调休会先占可用余额，算薪月报则只汇总截至今天实际发生的流水。
        return $this->access->scope(DB::table($table), $actor, $input['department_legacy_id'], $input['permission'])
            ->where('work_date', '<=', now('Asia/Shanghai')->toDateString())
            ->whereBetween('work_date', $this->reportMonth($input));
    }

    private function monthlyPeople(array $input, object $actor): Builder
    {
        // 月报从实际发生的日表和流水取人。按当月最后一个可见快照展示归属，离职员工的历史仍可核对。
        $fields = [...self::REPORT_PERSON, 'work_date', 'id'];
        $records = $this->monthlySource('erp_attendance_daily_records', $input, $actor)
            ->select($fields)->selectRaw('0 AS sequence_no')
            ->unionAll($this->monthlySource('erp_attendance_comp_leave_logs', $input, $actor)
                ->select($fields)->selectRaw('1 AS sequence_no'));
        $ranked = DB::query()->fromSub($records, 'facts')->select(self::REPORT_PERSON)
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY user_legacy_id ORDER BY work_date DESC, sequence_no, id DESC) AS rn');
        $people = DB::query()->fromSub($ranked, 'ranked')->select(self::REPORT_PERSON)
            ->where('rn', 1)->orderBy('user_legacy_id');

        return $this->reportFilters($people, $input);
    }

    private function monthlyRows(array $people, array $input, object $actor): array
    {
        if (!$people) return [];
        [$from, $to] = $this->reportMonth($input);
        $ids = array_column($people, 'user_legacy_id');
        $days = $this->monthlySource('erp_attendance_daily_records', $input, $actor)
            ->whereIn('user_legacy_id', $ids)->select([
                'user_legacy_id', 'work_date', 'day_type', 'status', 'manual_status', 'approvals_json', 'leave_hours',
                'effective_work_end', 'last_check_out', 'synced_at',
                'leave_days', 'overtime_workday_hours', 'overtime_rest_hours', 'overtime_holiday_hours', 'trip_hours', 'out_hours',
            ])->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(raw_snapshot_json, '$.standard_work_hours')) AS standard_work_hours,
                JSON_UNQUOTE(JSON_EXTRACT(raw_snapshot_json, '$.punches_synced')) AS punches_synced,
                JSON_UNQUOTE(JSON_EXTRACT(raw_snapshot_json, '$.schedule.dingtalk_exempt')) AS dingtalk_exempt")
            ->get()->groupBy('user_legacy_id');
        $logs = $this->monthlySource('erp_attendance_comp_leave_logs', $input, $actor)
            ->whereIn('user_legacy_id', $ids)->get(['user_legacy_id', 'work_date', 'change_type', 'source_key', 'change_days'])
            ->groupBy('user_legacy_id');

        // 一人同日可能既主值又参加大促，不能只统计日表的单个 duty_role。跨部门支援按当天可见员工计次，
        // 不带出借调部门排班详情，也不因调岗混入该员工在其他部门任职期间的排班。
        $visibleDates = [];
        foreach ([$days, $logs] as $groups) {
            foreach ($groups as $id => $rows) {
                foreach ($rows as $row) $visibleDates[$id][$row->work_date] = true;
            }
        }
        $counts = [];
        $duties = DB::table('erp_attendance_duty_schedules')->whereIn('user_legacy_id', $ids)
            ->whereBetween('duty_date', [$from, min($to, now('Asia/Shanghai')->toDateString())])
            ->get(['user_legacy_id', 'duty_date', 'duty_role']);
        foreach ($duties as $duty) {
            $id = $duty->user_legacy_id;
            $role = $duty->duty_role;
            if (isset($visibleDates[$id][$duty->duty_date])) $counts[$id][$role] = ($counts[$id][$role] ?? 0) + 1;
        }
        $balances = $this->ledger->balances($ids, min($to, now('Asia/Shanghai')->toDateString()));
        $rows = [];
        foreach ($people as $person) {
            $id = $person->user_legacy_id;
            $rows[] = AttendanceMonthlyReport::aggregate(substr($from, 0, 7), $person,
                $days[$id] ?? [], $logs[$id] ?? [], $counts[$id] ?? [], $balances[$id]['balance']);
        }

        return $rows;
    }

    public function monthlySummary(array $filters, object $actor): array
    {
        $input = $this->reportInput($filters, $actor);
        $page = $this->reportPage($this->monthlyPeople($input, $actor), $input);
        $page['items'] = $this->monthlyRows($page['items'], $input, $actor);

        return $page;
    }

    /** 导出权限可能小于查看权限，预览人数和正式下载必须从同一份授权查询得到。 */
    public function monthlyExportCount(array $filters, object $actor): int
    {
        $input = $this->reportInput($filters, $actor, 'attendance.export');

        return $this->monthlyPeople($input, $actor)->count();
    }

    public function exportMonthlyCsv(array $filters, object $actor): StreamedResponse
    {
        $input = $this->reportInput($filters, $actor, 'attendance.export');
        $people = $this->monthlyPeople($input, $actor);
        $month = substr($this->reportMonth($input)[0], 0, 7);

        return response()->streamDownload(function () use ($people, $input, $actor) {
            $out = fopen('php://output', 'wb');
            try {
                fwrite($out, "\xEF\xBB\xBF");
                AttendanceMonthlyReport::writeCsv($out);
                // 导出只按权限和筛选条件取数，不能把页面当前页当成整月报表。
                $people->chunkById(100, function ($chunk) use ($out, $input, $actor) {
                    foreach ($this->monthlyRows($chunk->all(), $input, $actor) as $row) {
                        AttendanceMonthlyReport::writeCsv($out, $row);
                    }
                }, 'user_legacy_id');
            } finally {
                fclose($out);
            }
        }, 'attendance-'.$month.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store',
        ]);
    }
}
