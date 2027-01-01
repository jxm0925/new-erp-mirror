<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\Rule;

/** 只提供候选目标与业务参数的预检。没有执行入口，不调用保存、同步、核销或导出方法。 */
final class AttendanceAiActionTools
{
    private const SYNC_TYPES = ['punches' => '打卡', 'leave' => '请假', 'overtime' => '加班', 'approvals' => '审批'];
    private const VERIFY = 'attendance.verify';

    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly AttendanceAiQueryTools $queries,
        private readonly AttendanceScheduleAndLedgerService $reports,
        private readonly AttendanceSyncAndEvaluateService $sync,
    ) {}

    private function checkFields(array $args, array $fields): void
    {
        // 工作台把四类动作合并在同一套 schema。不能把“指定员工同步”之类的无效筛选静默丢弃后扩大成整部门操作。
        $allowed = ['department_legacy_id', 'department_name', ...$fields];
        abort_if(array_diff(array_keys($args), $allowed), 422, '本项操作不支持这些筛选或参数，请核对目标与操作类型。');
    }

    public function proposeVerifyDaily(array $args, object $actor, ?int $defaultDept = null): array
    {
        $dept = $this->queries->resolveVisibleDepartment($actor, $args, $defaultDept, self::VERIFY);
        $this->checkFields($args, ['items', 'record_id', 'status', 'reason']);
        $flat = Arr::only($args, ['record_id', 'status', 'reason']);
        abort_if($flat && array_key_exists('items', $args), 422, '请分别使用单条或批量核验格式。');
        $statuses = AttendanceScheduleAndLedgerService::REPORT_STATUSES;
        $input = Validator::make(['items' => $flat ? [$flat] : ($args['items'] ?? null)], [
            'items' => 'required|array|list|between:1,10',
            'items.*' => 'required|array:record_id,status,reason',
            'items.*.record_id' => 'required|integer:strict|min:1|distinct',
            'items.*.status' => ['required', 'string', Rule::in(array_keys($statuses))],
            'items.*.reason' => 'required|string|max:500',
        ])->validate();
        $ids = array_column($input['items'], 'record_id');
        // 先对整批记录做行级预检，再逐条展开日表。任一目标越界都不能返回其余人的部分审核稿。
        $visible = $this->access->scope(DB::table('erp_attendance_daily_records'), $actor, $dept, self::VERIFY)
            ->whereIn('id', $ids)->count();
        abort_unless($visible === count($ids), 403, '存在不可核验的考勤记录，请重新查询授权范围内的记录编号。');

        $items = $warnings = [];
        foreach ($input['items'] as $item) {
            $id = (int) $item['record_id'];
            $row = $this->queries->queryDailyDetail(['record_id' => $id], $actor);
            $this->access->authorize($actor, self::VERIFY, $row['department_legacy_id']);
            $approvals = [];
            foreach ($row['approvals'] as $approval) {
                if (!$approval) continue;
                $approvals[] = implode(' ', array_filter([
                    $approval['approval_type_label'], $approval['sub_type'], $approval['start_time'], $approval['end_time'],
                    $approval['result'] === 'agree' ? '已同意' : $approval['result'],
                ]));
            }
            $items[] = Arr::only($row, ['user_legacy_id', 'user_name', 'department_legacy_id', 'department_name', 'work_date']) + [
                'record_id' => $id, 'before_status' => $row['effective_status'], 'before_status_label' => $row['effective_status_label'],
                'after_status' => $item['status'], 'after_status_label' => $statuses[$item['status']],
                'reason' => trim($item['reason']), 'expected_verified_at' => $row['verified_at'],
                'punch_summary' => '签到 '.($row['first_check_in'] ?? '无').'，签退 '.($row['last_check_out'] ?? '无')
                    .'，外勤 '.$row['outside_count'].' 次',
                'approval_summary' => $approvals ? implode('；', $approvals) : '无关联审批',
            ];
            if ($row['verified_at']) $warnings[] = "{$row['user_name']} {$row['work_date']} 已核验过，本次将更新人工结论。";
        }
        $departments = array_unique(array_column($items, 'department_legacy_id'));
        $single = count($departments) === 1;

        return [
            'action_type' => 'verify_daily', 'title' => '考勤异常核验', 'summary' => '待核验 '.count($items).' 条考勤记录',
            'department_legacy_id' => $single ? $items[0]['department_legacy_id'] : null,
            'department_name' => $single ? $items[0]['department_name'] : null,
            'items' => $items, 'warnings' => $warnings,
        ];
    }

    public function proposeAdjustCompLeave(array $args, object $actor, ?int $defaultDept = null): array
    {
        $dept = $this->queries->resolveVisibleDepartment($actor, $args, $defaultDept, self::VERIFY);
        $this->checkFields($args, ['user_legacy_id', 'user_name', 'change_days', 'reason', 'expires_at']);
        $target = Validator::make($args, [
            'user_legacy_id' => 'nullable|required_without:user_name|integer:strict|min:1',
            'user_name' => 'nullable|required_without:user_legacy_id|string|max:80',
        ])->validate();
        $name = trim($target['user_name'] ?? '');
        $id = $target['user_legacy_id'] ?? null;
        if ($id === null) {
            $people = $this->access->staff($actor, $dept, self::VERIFY)->where('user_name', $name)
                ->limit(2)->pluck('user_legacy_id');
            abort_if($people->isEmpty(), 422, '授权范围内未找到该员工，请核实姓名或员工编号。');
            abort_if($people->count() !== 1, 422, '有重名员工，请询问具体部门或员工编号。');
            $id = $people->first();
        }
        [$person, $payload] = $this->reports->previewCompAdjustment([
            'department_legacy_id' => $dept, 'user_legacy_id' => (int) $id,
            'change_days' => $args['change_days'] ?? null, 'reason' => $args['reason'] ?? null,
            'expires_at' => $args['expires_at'] ?? null,
        ], $actor);
        abort_if($name !== '' && $person->user_name !== $name, 422, '姓名与员工编号不一致，请核实后再起草。');
        $payload['change_days'] = (float) $payload['change_days'];
        $payload['reason'] = trim($payload['reason']);
        $balance = $payload['expected_balance'];
        $projected = round($balance + $payload['change_days'], 2);

        return [
            'action_type' => 'adjust_comp_leave', 'title' => '补休人工调账',
            'summary' => "补休余额预计由 {$balance} 天变为 {$projected} 天",
            'department_legacy_id' => $person->department_legacy_id, 'department_name' => $person->department_name,
            'payload' => $payload, 'preview' => [
                'user_name' => $person->user_name, 'department_name' => $person->department_name,
                'current_balance' => $balance, 'projected_balance' => $projected,
            ],
        ];
    }

    public function proposeSyncDingTalk(array $args, object $actor, ?int $defaultDept = null): array
    {
        [$dept, $name, $scope] = $this->scope($args, $actor, $defaultDept, 'attendance.sync');
        $types = array_keys(self::SYNC_TYPES);
        $this->checkFields($args, ['date_from', 'date_to', 'options', ...$types]);
        $input = Validator::make($args, [
            'date_from' => 'nullable|date_format:Y-m-d', 'date_to' => 'nullable|date_format:Y-m-d',
            'options' => 'sometimes|array:'.implode(',', $types),
        ] + array_fill_keys($types, 'sometimes|boolean:strict'))->validate();
        $options = Arr::only($input, $types);
        if (isset($input['options'])) {
            abort_if($options, 422, '请勿同时使用两种同步类型参数格式。');
            $options = Validator::make($input['options'], array_fill_keys($types, 'sometimes|boolean:strict'))->validate();
        }
        $end = CarbonImmutable::parse($input['date_to'] ?? 'today', 'Asia/Shanghai');
        $from = $input['date_from'] ?? $end->subDays(6)->toDateString();
        $to = $end->toDateString();
        [$selected] = $this->sync->validateRange($from, $to, $dept, $actor, $options);
        $categories = array_values(array_intersect_key(self::SYNC_TYPES, array_filter($selected)));

        return [
            'action_type' => 'sync_dingtalk', 'title' => '钉钉考勤同步',
            'department_legacy_id' => $dept, 'department_name' => $name, 'summary' => "{$scope} · {$from} 至 {$to} · ".implode('、', $categories),
            'payload' => ['date_from' => $from, 'date_to' => $to, 'department_legacy_id' => $dept, 'options' => $selected],
            'preview' => ['scope_label' => $scope, 'date_range' => "{$from} 至 {$to}", 'categories' => $categories],
        ];
    }

    public function proposeExportMonthly(array $args, object $actor, ?int $defaultDept = null): array
    {
        [$dept, $name, $scope] = $this->scope($args, $actor, $defaultDept, 'attendance.export');
        $this->checkFields($args, ['month', 'keyword']);
        $input = Validator::make($args, ['month' => 'required|date_format:Y-m', 'keyword' => 'nullable|string|max:100'])->validate();
        $payload = ['month' => $input['month'], 'department_legacy_id' => $dept, 'keyword' => trim($input['keyword'] ?? '')];
        $count = $this->reports->monthlyExportCount($payload, $actor);

        return [
            'action_type' => 'export_monthly', 'title' => '下载考勤月报 CSV',
            'department_legacy_id' => $dept, 'department_name' => $name,
            'summary' => "{$scope} · {$input['month']} 月度考勤报表共 {$count} 人",
            'payload' => $payload, 'preview' => ['month' => $input['month'], 'scope_label' => $scope, 'record_count' => $count],
        ];
    }

    private function scope(array $args, object $actor, ?int $defaultDept, string $permission): array
    {
        $this->access->authorize($actor, $permission);
        // 未传部门沿用页面范围，显式 null 表示本操作的全部授权范围，个人权限不得标为全公司。
        $all = array_key_exists('department_legacy_id', $args) && $args['department_legacy_id'] === null
            && !isset($args['department_name']);
        $dept = $all ? null : $this->queries->resolveVisibleDepartment($actor, $args, $defaultDept, $permission);
        $name = $dept === null ? null : $this->access->department($dept)->name;
        $scope = $this->access->rowScope($actor, $permission);
        $label = $scope === 'self' ? ($name ? $name.' · 仅本人' : '仅本人')
            : ($name ?? ($scope === 'all' ? '全公司' : '全部授权部门'));

        return [$dept, $name, $label];
    }

    public function tools(array $capabilities, bool $includeDepartmentParam = true): array
    {
        $tools = [];
        $dept = $includeDepartmentParam ? AttendanceAiQueryTools::departmentParams() : [];
        if ($includeDepartmentParam) {
            $dept['department_legacy_id']['type'] = ['integer', 'null'];
            $dept['department_legacy_id']['description'] = '授权部门编号。仅同步或导出时明确传 null 表示本操作全部授权范围。';
        }
        $tool = static fn ($name, $description, $props, $required = []) => ['type' => 'function', 'function' => [
            'name' => $name, 'description' => $description, 'parameters' => [
                'type' => 'object', 'properties' => $dept + $props, 'required' => $required, 'additionalProperties' => false,
            ],
        ]];
        $date = ['type' => 'string', 'description' => 'YYYY-MM-DD'];
        if (!empty($capabilities[self::VERIFY])) {
            $entry = [
                'record_id' => ['type' => 'integer', 'minimum' => 1, 'description' => '必须使用每日查询返回的真实编号'],
                'status' => ['type' => 'string', 'enum' => array_keys(AttendanceScheduleAndLedgerService::REPORT_STATUSES)],
                'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500],
            ];
            $tools[] = $tool('propose_verify_daily', '起草 1–10 条人工核验。先查原记录，用户明确核验结果和说明后提交 items，不执行核验。', [
                'items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => [
                    'type' => 'object', 'properties' => $entry, 'required' => array_keys($entry), 'additionalProperties' => false,
                ]],
            ] + $entry);
            $tools[] = $tool('propose_adjust_comp_leave', '起草单人补休调账。员工编号或可唯一定位的姓名至少一个，原因必填，不执行入账。', [
                'user_legacy_id' => ['type' => 'integer', 'minimum' => 1],
                'user_name' => ['type' => 'string', 'maxLength' => 80],
                'change_days' => ['type' => 'number', 'minimum' => -5, 'maximum' => 5, 'multipleOf' => 0.01, 'description' => '非零，负数表示扣减'],
                'reason' => $entry['reason'], 'expires_at' => ['description' => '仅增加时可选，YYYY-MM-DD，不早于今天'] + $date,
            ], ['change_days', 'reason']);
        }
        if (!empty($capabilities['attendance.sync'])) {
            $tools[] = $tool('propose_sync_dingtalk', '起草钉钉考勤同步。默认近 7 天，最多 31 天，不含未来日期，四项默认全选。', [
                'date_from' => $date, 'date_to' => $date,
            ] + array_fill_keys(array_keys(self::SYNC_TYPES), ['type' => 'boolean', 'default' => true]));
        }
        if (!empty($capabilities['attendance.export'])) {
            $tools[] = $tool('propose_export_monthly', '预检授权范围内的月报人数并生成 CSV 下载卡片。', [
                'month' => ['type' => 'string', 'description' => 'YYYY-MM'], 'keyword' => ['type' => 'string', 'maxLength' => 100],
            ], ['month']);
        }

        return $tools;
    }
}
