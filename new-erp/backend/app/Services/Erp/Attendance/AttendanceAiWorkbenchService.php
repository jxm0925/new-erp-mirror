<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\Ai\{AiErpReadTools, AiToolOutput};
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/** 两个对话入口共用同一套参数和预检。上下文由调用方沿当前分支传递，不能从模型入参构造审核卡。 */
final class AttendanceAiWorkbenchService
{
    private const FUNCTIONS = [
        'erp.attendance.daily' => 'query_attendance_daily',
        'erp.attendance.monthly' => 'query_attendance_monthly',
        'erp.attendance.approvals' => 'query_attendance_approvals',
        'erp.attendance.comp_leave' => 'query_attendance_comp_leave',
        'erp.attendance.schedules' => 'inspect_department_schedule',
        'erp.attendance.compute_schedule' => 'compute_balanced_draft',
        'erp.attendance.draft_schedule' => 'submit_schedule_draft',
        'erp.attendance.draft_rule' => 'submit_rule_draft',
        'erp.attendance.suggest_memory' => 'suggest_department_memories',
    ];
    private array $schemas = [];

    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly AttendanceAiQueryTools $queries,
        private readonly AttendanceAiActionTools $actions,
        private readonly AttendanceAiRuleTools $rules,
        private readonly AttendanceAiScheduleAgentService $schedules,
        private readonly AttendanceAiMemoryService $memories,
        private readonly AttendanceAiReviewService $reviews,
        private readonly AiToolOutput $safety,
    ) {}

    /** 月历只读复用现有查看范围。计算和改动排班才需要对应部门的管理权。 */
    public function tools(array $capabilities): array
    {
        $scopes = array_keys(array_filter(AttendanceAiReviewService::MANAGE, fn ($code) => $capabilities[$code] ?? false));
        $suggestions = $this->memories->suggestionsSchema($scopes);
        $tools = [...$this->queries->tools(), ...$this->actions->tools($capabilities)];
        $schedule = $this->schedules->tools($suggestions);
        if (empty($capabilities['attendance.schedule.manage'])) $schedule = [$schedule[0]];
        if (!empty($capabilities['attendance.rule.manage'])) $schedule = [...$schedule, ...$this->rules->tools($suggestions)];
        if ($scopes) $schedule[] = $this->memories->tool($suggestions);
        foreach ($schedule as $tool) {
            $parameters = $tool['function']['parameters'];
            $parameters['properties'] = AttendanceAiQueryTools::departmentParams() + (array) $parameters['properties'];
            $tool['function']['parameters'] = $parameters;
            $tools[] = $tool;
        }

        return $tools;
    }

    /** 工作台目录描述全部可选参数，不持有任何人的授权。实际调用仍逐项按人、部门和记录重验。 */
    public function parameters(string $code): array
    {
        if (!$this->schemas) {
            $all = [...AttendanceAiReviewService::ACTIONS, ...AttendanceAiReviewService::MANAGE];
            foreach ($this->tools(array_fill_keys(array_values($all), true)) as $tool) {
                $this->schemas[$tool['function']['name']] = $tool['function']['parameters'];
            }
        }
        $schemas = $this->schemas;
        $object = static fn (array $properties, array $required = []) => [
            'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false,
        ];
        if ($code === 'erp.attendance.rules') {
            return $object(AttendanceAiQueryTools::departmentParams() + [
                'inspect' => ['type' => 'boolean', 'description' => '调整规则前传 true，核对一个目标部门的现行、未来版本、模板与未保存草案'],
                'keyword' => ['type' => 'string', 'maxLength' => 80],
                'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10],
            ]);
        }
        if ($code === 'erp.attendance.draft_action') {
            $properties = ['action_type' => ['type' => 'string', 'enum' => array_keys(AttendanceAiReviewService::ACTIONS),
                'description' => '核验传 items，调账传员工、change_days、reason，同步传日期和类别，导出传 month。']];
            foreach (AttendanceAiReviewService::ACTIONS as $action => $_) {
                $properties += $schemas['propose_'.$action]['properties'];
            }

            return $object($properties, ['action_type']);
        }
        $schema = $schemas[self::FUNCTIONS[$code]];
        if ($code === 'erp.attendance.daily') {
            $schema['properties'] += $schemas['query_attendance_daily_detail']['properties'];
        }
        if ($code === 'erp.attendance.suggest_memory') {
            $schema['properties'] += $schema['properties']['memory_suggestions']['items']['properties'];
            unset($schema['required']);
        }
        return $schema;
    }

    public function execute(string $code, array $args, object $actor, array $context = []): array
    {
        $this->access->authorize($actor, 'attendance.view');
        if ($code === 'erp.attendance.rules' && empty($args['inspect'])) {
            $filters = Validator::make($args, [
                'keyword' => 'nullable|string|max:80', 'limit' => 'integer:strict|between:1,50', 'page' => 'integer:strict|between:1,1000000',
            ])->validate();
            $filters += Arr::only($args, array_keys(AttendanceAiQueryTools::departmentParams()));
            return app(AiErpReadTools::class)->attendanceRules($filters, $actor);
        }
        $name = match ($code) {
            'erp.attendance.daily' => isset($args['record_id']) ? 'query_attendance_daily_detail' : 'query_attendance_daily',
            'erp.attendance.rules' => 'inspect_department_rules',
            'erp.attendance.draft_action' => 'propose_'.$this->actionType($args),
            default => self::FUNCTIONS[$code] ?? abort(403, '未授权的考勤工具。'),
        };
        unset($args['action_type'], $args['inspect']);
        if ($name === 'suggest_department_memories' && isset($args['scope'])) {
            abort_if(isset($args['memory_suggestions']), 422, '请只使用一种习惯建议格式。');
            $args['memory_suggestions'] = [Arr::only($args, ['scope', 'content', 'reason'])];
        }

        $result = $this->invoke($name, $args, $actor, null, $context);
        // 整月查询和计算需要让模型知道逐日归属，但无须重复传空字段、整份月历或版本快照。
        foreach (['days' => 'roster', 'current_draft_days' => 'draft_roster'] as $key => $label) {
            if (!isset($result[$key])) continue;
            foreach ($result[$key] as $day) {
                $entries = array_map(static fn ($row) => array_filter($row, static fn ($value) => $value !== null),
                    $day['existing_schedules'] ?? $day['schedules'] ?? []);
                $result[$label][$day['date']] = Arr::only($day, [
                    'weekday', 'day_type', 'role_headcounts', 'has_custom_headcount', 'occupied_roles', ...AttendanceSchedulePlanner::DAY_MARKERS,
                ]) + ['schedules' => $entries];
            }
            unset($result[$key]);
        }
        unset($result['calendar']);
        return $result;
    }

    private function actionType(array $args): string
    {
        $type = $args['action_type'] ?? null;
        abort_unless(is_string($type) && isset(AttendanceAiReviewService::ACTIONS[$type]), 422, '请明确考勤操作类别。');
        return $type;
    }

    public function invoke(string $name, array $args, object $actor, ?int $defaultDept, array $context): array
    {
        $query = match ($name) {
            'query_attendance_daily' => $this->queries->queryDaily($args, $actor, $defaultDept),
            'query_attendance_daily_detail' => $this->queries->queryDailyDetail($args, $actor),
            'query_attendance_monthly' => $this->queries->queryMonthly($args, $actor, $defaultDept),
            'query_attendance_comp_leave' => $this->queries->queryCompLeave($args, $actor, $defaultDept),
            'query_attendance_approvals' => $this->queries->queryApprovals($args, $actor, $defaultDept),
            default => null,
        };
        if ($query !== null) return $query;
        if (str_starts_with($name, 'propose_')) {
            $type = substr($name, 8);
            $permission = AttendanceAiReviewService::ACTIONS[$type] ?? abort(403, '未授权的考勤操作。');
            $this->access->authorize($actor, $permission);
            $draft = match ($type) {
                'verify_daily' => $this->actions->proposeVerifyDaily($args, $actor, $defaultDept),
                'adjust_comp_leave' => $this->actions->proposeAdjustCompLeave($args, $actor, $defaultDept),
                'sync_dingtalk' => $this->actions->proposeSyncDingTalk($args, $actor, $defaultDept),
                'export_monthly' => $this->actions->proposeExportMonthly($args, $actor, $defaultDept),
            };
            if (in_array($type, ['sync_dingtalk', 'export_monthly'], true)) {
                $draft['_scope_key'] = $this->reviews->scopeKey($actor, $permission);
            }
            return $this->withCard(['ok' => true, 'saved' => false] + Arr::only($draft, ['action_type', 'title', 'summary', 'warnings']),
                ['action_drafts' => [$draft]]);
        }

        $permission = match ($name) {
            'inspect_department_rules', 'submit_rule_draft' => 'attendance.rule.manage',
            'compute_balanced_draft', 'submit_schedule_draft' => 'attendance.schedule.manage',
            'inspect_department_schedule' => 'attendance.view',
            'suggest_department_memories' => $this->memoryPermission($args['memory_suggestions'] ?? null),
            default => abort(403, '未授权的考勤工具。'),
        };
        $dept = $this->queries->resolveVisibleDepartment($actor, $args, $defaultDept, $permission);
        abort_unless($dept, 422, '请明确目标部门后再查询或生成草案。');
        $this->access->authorize($actor, $permission, $dept);
        $target = ['department_legacy_id' => $dept, 'department_name' => $this->access->department($dept)->name];
        $args = Arr::except($args, array_keys(AttendanceAiQueryTools::departmentParams()));
        $ruleBase = $context['rule_draft'] ?? null;
        if (($ruleBase['department_legacy_id'] ?? null) !== $dept) $ruleBase = null;
        $scheduleBase = $context['schedule_draft'] ?? null;
        if (($scheduleBase['department_legacy_id'] ?? null) !== $dept) $scheduleBase = null;
        $part = [];
        if ($name === 'inspect_department_rules') {
            return $target + $this->rules->inspect($dept, $actor, $ruleBase);
        } elseif ($name === 'submit_rule_draft') {
            $draft = $this->rules->submit($dept, $actor, $args, $ruleBase, $context['rule_versions'][$dept] ?? null);
            $part['rule_draft'] = $target + $draft + ['self_only' => $this->access->rowScope($actor, $permission) === 'self'];
            $result = $this->rules->summary($draft);
        } elseif ($name === 'suggest_department_memories') {
            $result = ['ok' => true, 'saved' => false];
        } else {
            $draft = null;
            $steps = [];
            $result = $this->schedules->invoke($name, $args, $dept, $actor, $scheduleBase, $draft, $steps);
            if ($name === 'inspect_department_schedule') {
                $managed = [];
                foreach (AttendanceAiReviewService::MANAGE as $scope => $perm) {
                    if (in_array($dept, array_column($this->access->visibleDepartments($actor, $perm), 'legacy_id'), true)) $managed[] = $scope;
                }
                if ($managed) {
                    $result['department_memories'] = array_map(static fn ($item) => Arr::only($item, ['scope', 'content']),
                        $this->memories->list($dept, $actor, count($managed) === 1 ? $managed[0] : null));
                }
            }
            if (!$draft) return $target + $result;
            $part['schedule_draft'] = $target + $draft + ['self_only' => !empty($draft['calendar']['editable_user_legacy_id'])];
        }

        if (!empty($args['memory_suggestions']) || $name === 'suggest_department_memories') {
            $suggestions = $args['memory_suggestions'] ?? [];
            $this->memoryPermission($suggestions);
            foreach ($suggestions as $item) $this->access->authorize($actor, AttendanceAiReviewService::MANAGE[$item['scope']], $dept);
            $items = $this->memories->suggestions($dept, $suggestions, $actor);
            if ($name === 'suggest_department_memories') abort_unless($items, 422, '请核对习惯是否重复、过长或包含敏感信息。');
            $part['memory_suggestions'] = array_map(static fn ($item) => $target + $item, $items);
            $result['suggestions_count'] = count($items);
        }
        return $this->withCard($target + $result + ['saved' => false], $part);
    }

    private function memoryPermission(mixed $items): string
    {
        Validator::make(['items' => $items], [
            'items' => 'required|array|list|between:1,2', 'items.*.scope' => 'required|in:rule,schedule',
            'items.*.content' => 'required|string|max:160', 'items.*.reason' => 'sometimes|string|max:160',
        ])->validate();
        return AttendanceAiReviewService::MANAGE[$items[0]['scope']];
    }

    private function withCard(array $summary, array $part): array
    {
        // 审核对象将原样送往正式接口，检测到敏感凭据时直接拒绝，不能替换成脱敏占位符后继续保存。
        $json = json_encode($part, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        abort_if($this->safety->containsSecret($json) || AiToolOutput::containsCredentialValue($json), 422, '草案含敏感内容，请核对后重试。');
        return $summary + ['_attendance_card' => $this->reviews->merge([], $part)];
    }
}
