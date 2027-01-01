<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\Ai\AiToolOutput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\Rule;

/** 考勤页和工作台共用的查询边界。只接受工具公开的筛选项，不透传模型提交的权限、原始快照或内部过滤器。 */
final class AttendanceAiQueryTools
{
    private const STATUS_ALIASES = ['missing_punch' => 'missing', 'exempt' => 'exempt_normal', 'pending_verify' => 'attention'];
    private const APPROVAL_ALIASES = ['business_trip' => 'trip', 'punch_fix' => 'repair'];
    private const APPROVAL_FIELDS = [
        'id', 'dingtalk_business_id', 'approval_type', 'approval_type_label', 'sub_type', 'title', 'reason',
        'user_legacy_id', 'user_name', 'department_legacy_id', 'department_name', 'start_time', 'end_time',
        'duration_value', 'duration_unit', 'status', 'result', 'create_time', 'finish_time', 'comp_deducted',
    ];
    private const PAGE = ['page' => 'sometimes|integer:strict|between:1,1000000', 'keyword' => 'nullable|string|max:100'];
    private const DATES = ['date_from' => 'nullable|date_format:Y-m-d', 'date_to' => 'nullable|date_format:Y-m-d'];

    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly AttendanceScheduleAndLedgerService $reports,
        private readonly AiToolOutput $safety,
    ) {}

    public function resolveVisibleDepartment(object $actor, array $args, ?int $defaultDept = null, string $permission = 'attendance.view'): ?int
    {
        $this->access->authorize($actor, $permission);
        $input = Validator::make($args, [
            'department_legacy_id' => 'nullable|integer:strict|min:1', 'department_name' => 'nullable|string|max:120',
        ])->validate();
        if (isset($input['department_legacy_id'])) {
            $id = (int) $input['department_legacy_id'];
            $this->access->authorize($actor, $permission, $id);

            return $id;
        }
        $name = trim($input['department_name'] ?? '');
        if ($name === '' && $defaultDept !== null) {
            $this->access->authorize($actor, $permission, $defaultDept);

            return $defaultDept;
        }
        $visible = $this->access->visibleDepartments($actor, $permission);
        if ($name === '') return count($visible) === 1 ? (int) $visible[0]->legacy_id : null;

        $matches = array_filter($visible, static fn ($d) => $d->name === $name);
        if (!$matches) $matches = array_filter($visible, static fn ($d) => mb_stripos($d->name, $name) !== false);
        abort_unless($matches, 422, '可见范围内找不到该部门，请询问准确的部门名称或编号。');
        if (count($matches) > 1) {
            $labels = array_map(static fn ($d) => $d->name.'（'.$d->legacy_id.'）', $matches);
            abort(422, '匹配到多个部门，请询问具体部门：'.implode('、', $labels));
        }

        return (int) reset($matches)->legacy_id;
    }

    public function queryDaily(array $args, object $actor, ?int $defaultDept = null): array
    {
        $dept = $this->resolveVisibleDepartment($actor, $args, $defaultDept);
        $filters = Validator::make($args, self::DATES + self::PAGE + [
            'per_page' => 'sometimes|integer:strict|between:1,30', 'needs_verify' => 'sometimes|boolean:strict',
            'status' => ['nullable', 'string', Rule::in(array_keys(AttendanceScheduleAndLedgerService::REPORT_STATUSES + self::STATUS_ALIASES))],
        ])->validate();
        $filters['department_legacy_id'] = $dept;
        if (isset($filters['status'])) $filters['status'] = self::STATUS_ALIASES[$filters['status']] ?? $filters['status'];
        $to = CarbonImmutable::parse($filters['date_to'] ?? 'today', 'Asia/Shanghai');
        $filters['date_from'] ??= $to->subDays(6)->toDateString();
        $filters['date_to'] = $to->toDateString();
        abort_if($filters['date_from'] < $to->subDays(61)->toDateString(), 422, '每日明细一次最多查询 62 个自然日。');

        $page = $this->reports->listDaily($filters, $actor, traceExceptions: true);
        $page['items'] = array_map(static function (array $row) {
            $item = Arr::only($row, [
                'user_legacy_id', 'user_name', 'department_legacy_id', 'department_name', 'work_date', 'day_type',
                'holiday_name', 'day_type_source',
                'effective_status', 'effective_status_label', 'manual_remark', 'exempt_reason', 'duty_role',
                'effective_work_start', 'effective_work_end', 'first_check_in', 'last_check_out', 'outside_count',
                'leave_hours', 'leave_days', 'trip_hours', 'out_hours', 'overtime_workday_hours', 'overtime_rest_hours',
                'overtime_holiday_hours', 'synced_at', 'verified_at',
            ]);

            return ['record_id' => $row['id'], 'approval_count' => count($row['approvals'])] + $item;
        }, $page['items']);

        return $this->safe($page + Arr::only($filters, ['date_from', 'date_to', 'department_legacy_id', 'status']) + [
            'needs_verify_count' => $page['status_counts']['attention'],
            'status_note' => '迟到、早退、缺卡追查包含对应的待核验线索。attention 只表示待核验，须与已认定结果分开回答。',
        ]);
    }

    public function queryDailyDetail(array $args, object $actor): array
    {
        $this->access->authorize($actor, 'attendance.view');
        $input = Validator::make($args, ['record_id' => 'required|integer:strict|min:1'])->validate();
        $row = $this->reports->dailyDetail((int) $input['record_id'], $actor);
        if (isset($args['department_legacy_id']) || isset($args['department_name'])) {
            $dept = $this->resolveVisibleDepartment($actor, $args);
            abort_if($dept !== null && $dept !== $row['department_legacy_id'], 422, '考勤记录与指定部门不一致，请核实编号。');
        }
        $row['record_id'] = $row['id'];
        $row['punches'] = array_map(static fn ($p) => Arr::only($p, [
            'check_type', 'time', 'base_check_time', 'time_result', 'location_result', 'outside_address',
        ]), $row['punches']);
        $row['approvals'] = array_map(function (array $approval) {
            $fields = [];
            foreach ($approval['form_fields'] as $field) {
                // 名值对一起过滤，避免只删掉“密码”字段名却留下内容。附件、企业标识、审批人钉钉号均不送模型。
                $name = (string) ($field['name'] ?? '');
                if ($this->safety->containsSecret($name) || preg_match('/证件|身份证|银行|卡号|附件|手机|电话/u', $name)) continue;
                $fields[] = Arr::only($field, ['name', 'value']);
            }
            $flow = array_map(static fn ($step) => Arr::only($step, [
                'step_no', 'operator_name', 'action_label', 'result_label', 'operated_at', 'remark',
            ]), $approval['approval_flow']);

            return Arr::only($approval, self::APPROVAL_FIELDS) + ['form_fields' => $fields, 'approval_flow' => $flow];
        }, $row['approvals']);
        $row['verifications'] = array_map(static fn ($log) => Arr::only($log, ['operator_name', 'created_at']) + [
            'verification' => Arr::only($log['verification'], [
                'manual_status', 'manual_remark', 'system_status', 'previous_status', 'previous_remark',
            ]),
        ], $row['verifications']);
        // 部门转移后只关联同一员工同一归属日的可见流水，不能由单条日表越权查看全历史调账。
        $row['comp_leave'] = $this->access->scope(DB::table('erp_attendance_comp_leave_logs'), $actor)
            ->where('user_legacy_id', $row['user_legacy_id'])->where('department_legacy_id', $row['department_legacy_id'])
            ->where('work_date', $row['work_date'])->orderBy('id')
            ->get(['id', 'change_type', 'change_days', 'balance_after', 'expires_at', 'reason', 'created_at'])->all();

        return $this->safe($row);
    }

    public function queryMonthly(array $args, object $actor, ?int $defaultDept = null): array
    {
        $dept = $this->resolveVisibleDepartment($actor, $args, $defaultDept);
        $filters = Validator::make($args, self::PAGE + [
            'month' => 'nullable|date_format:Y-m', 'per_page' => 'sometimes|integer:strict|between:1,50',
        ])->validate();
        $filters['department_legacy_id'] = $dept;
        $filters['month'] ??= now('Asia/Shanghai')->format('Y-m');
        $page = $this->reports->monthlySummary($filters, $actor);
        $unbound = $this->access->overviewStaff($actor, $dept)->whereNull('dingtalk_userid');
        $keyword = trim($filters['keyword'] ?? '');
        if ($keyword !== '') $unbound->where('user_name', 'like', "%$keyword%");
        $total = $unbound->count();

        return $this->safe($page + [
            'month' => $filters['month'], 'department_legacy_id' => $dept, 'unbound_count' => $total,
            'unbound_staff' => $unbound->orderBy('user_legacy_id')->limit(50)
                ->get(['user_legacy_id', 'user_name', 'department_legacy_id', 'department_name'])->all(),
            'unbound_truncated' => $total > 50,
        ]);
    }

    public function queryCompLeave(array $args, object $actor, ?int $defaultDept = null): array
    {
        $dept = $this->resolveVisibleDepartment($actor, $args, $defaultDept);
        $filters = Validator::make($args, self::PAGE + [
            'mode' => 'sometimes|in:summary,logs', 'per_page' => 'sometimes|integer:strict|between:1,30',
            'expiring_within_days' => 'nullable|integer:strict|between:1,90',
        ])->validate();
        $filters['department_legacy_id'] = $dept;
        $mode = $filters['mode'] ?? 'summary';
        $page = $this->reports->listCompLeaveLedger($filters, $actor, $mode === 'summary');
        if ($mode === 'logs') {
            $page['items'] = array_map(static fn ($log) => Arr::except((array) $log, [
                'source_key', 'operator_id',
            ]), $page['items']);
        }

        return $this->safe($page + ['mode' => $mode, 'department_legacy_id' => $dept,
            'expiry_filter_applied' => isset($filters['expiring_within_days']),
            'expiring_within_days' => $filters['expiring_within_days'] ?? ($mode === 'summary' ? 15 : null)]);
    }

    public function queryApprovals(array $args, object $actor, ?int $defaultDept = null): array
    {
        $dept = $this->resolveVisibleDepartment($actor, $args, $defaultDept);
        $input = Validator::make($args, self::DATES + [
            'keyword' => 'nullable|string|max:100', 'limit' => 'sometimes|integer:strict|between:1,50',
            'approval_type' => ['nullable', 'string', Rule::in(array_keys(AttendanceApprovalParser::TYPES + self::APPROVAL_ALIASES))],
        ])->validate();
        $from = $input['date_from'] ?? null;
        $to = $input['date_to'] ?? null;
        abort_if($from && $to && $from > $to, 422, '审批开始日期不能晚于结束日期。');
        $query = $this->access->scope(DB::table('erp_attendance_approval_records'), $actor, $dept)
            ->whereIn('user_legacy_id', $this->access->staff($actor, $dept)->select('user_legacy_id'));
        // 按业务时段相交取数，跨月请假不能只按发起日查询。没有业务时间的审批回退到发起时间。
        if ($from) $query->whereRaw('COALESCE(end_time, start_time, create_time) >= ?', [$from.' 00:00:00']);
        if ($to) $query->whereRaw('COALESCE(start_time, end_time, create_time) <= ?', [$to.' 23:59:59']);
        if (isset($input['approval_type'])) {
            $query->where('approval_type', self::APPROVAL_ALIASES[$input['approval_type']] ?? $input['approval_type']);
        }
        $keyword = trim($input['keyword'] ?? '');
        if ($keyword !== '') $query->where('user_name', 'like', "%$keyword%");
        $limit = (int) ($input['limit'] ?? 20);
        $total = $query->count();

        return $this->safe([
            'date_from' => $from, 'date_to' => $to, 'department_legacy_id' => $dept,
            'total' => $total, 'limit' => $limit, 'truncated' => $total > $limit,
            'items' => $query->orderByDesc('start_time')->orderByDesc('id')->limit($limit)->get(self::APPROVAL_FIELDS)->all(),
        ]);
    }

    private function safe(array $data): array
    {
        if (isset($data['page'], $data['per_page'], $data['total'])) {
            $data['has_more'] = $data['page'] * $data['per_page'] < $data['total'];
        }
        // 统一转成纯数组再交给工作台脱敏器，否则嵌套对象（审批、流水、规则）可能绕过按键过滤。
        $clean = $this->safety->sanitize($this->safety->sanitizeSecretsOnly($data));
        array_walk_recursive($clean, function (&$value) {
            if (!is_string($value)) return;
            if ($this->safety->containsSecret($value) || AiToolOutput::containsCredentialValue($value)) {
                $value = '[已隐藏]';
                return;
            }
            $value = preg_replace('/(?<!\d)(?:(?:\+?86[- ]?)?1[3-9]\d{9}|\d{17}[\dXx])(?!\d)|未知成员\([^)]+\)/u', '***', $value);
        });

        return $clean;
    }

    public static function departmentParams(): array
    {
        return [
            'department_legacy_id' => ['type' => 'integer', 'minimum' => 1, 'description' => '仅填已知的授权部门编号，优先于名称'],
            'department_name' => ['type' => 'string', 'maxLength' => 120, 'description' => '可见部门的准确或唯一包含名称'],
        ];
    }

    public function tools(bool $includeDepartmentParam = true): array
    {
        $dept = $includeDepartmentParam ? self::departmentParams() : [];
        $date = ['type' => 'string', 'description' => 'YYYY-MM-DD'];
        $dates = ['date_from' => $date, 'date_to' => $date];
        $filters = $dept + ['keyword' => ['type' => 'string', 'description' => '员工姓名']];
        $page = static fn (int $max) => $filters + [
            'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => $max, 'default' => 10],
        ];
        $tool = static fn ($name, $description, $properties, $required = []) => ['type' => 'function', 'function' => [
            'name' => $name, 'description' => $description, 'parameters' => [
                'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false,
            ],
        ]];

        return [
            $tool('query_attendance_daily', '每日考勤与全量状态计数，默认近 7 天，最多 62 天。待核验线索不能直接认定为迟到、早退或缺卡。', $page(30) + $dates + [
                'status' => ['type' => 'string', 'enum' => array_keys(AttendanceScheduleAndLedgerService::REPORT_STATUSES + self::STATUS_ALIASES)],
                'needs_verify' => ['type' => 'boolean', 'description' => 'true 只看待核验，false 排除待核验'],
            ]),
            $tool('query_attendance_daily_detail', '按每日记录编号查当天打卡、外勤地址、审批、值班规则、补休和核验历史。', [
                'record_id' => ['type' => 'integer', 'minimum' => 1],
            ], ['record_id']),
            $tool('query_attendance_monthly', '按月汇总考勤、工时、值班与补休，附当前可见未绑定钉钉人员摘要。', $page(50) + [
                'month' => ['type' => 'string', 'description' => 'YYYY-MM，默认当月'],
            ]),
            $tool('query_attendance_comp_leave', '查补休余额或流水，可筛选指定天数内尚未使用的临期额度。', $page(30) + [
                'mode' => ['type' => 'string', 'enum' => ['summary', 'logs'], 'default' => 'summary'],
                'expiring_within_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90],
            ]),
            $tool('query_attendance_approvals', '查与日期区间相交的审批及结果，含请假、加班、出差、外出、补卡。', $filters + $dates + [
                'approval_type' => ['type' => 'string', 'enum' => array_keys(AttendanceApprovalParser::TYPES + self::APPROVAL_ALIASES)],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20],
            ]),
        ];
    }
}
