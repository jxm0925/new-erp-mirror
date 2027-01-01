<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\DingTalk\DingTalkConfigService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** 工具只读取授权部门的事实并试算，不提供保存规则或重算历史的执行入口。 */
final class AttendanceAiRuleTools
{
    private const DATE_LISTS = ['custom_holidays', 'custom_rest_days', 'custom_workdays'];

    public const CALENDAR_GUIDANCE = <<<'PROMPT'
        系统已按年内置中国纯法定节假日，默认启用，不含拼假、补班或顺延。按实际开关和部门月历判断，无需重复写入 custom_holidays。
        部门 rest_schedule.mode 可跟随公司 inherit_company，设 weekly 每周固定休息（rest_weekdays 用 1 到 7 表示周一到周日，双休为 [6,7]，无固定周休为 []），或设 single_double 大小周并指定双休基准周 alternate_base_date。
        临时调休用 custom_rest_days 指定休息、custom_workdays 指定上班，如元旦周六休周日上班。custom_holidays 只用于部门自定义节假日。改动的日期清单须整组传入，三类日期互斥。部门特殊日期优先于公司特殊日期，再依次看法定节假日和周休。
        工作日副值 workday_secondary 默认 0 人，可按需设置人数、补休及提前下班。指定日期人数用 custom_headcounts 按日期局部修改，如 {"2027-01-18":{"primary":2,"secondary":1}}，两项均须为 0 至 20 的整数。某日传 null 恢复当日默认人数，省略其他日期保持原值。只改人数不会改变日类型或删除已有班次。
        PROMPT;

    public const INPUT = [
        'current_rule_draft' => 'nullable|array:expected_version,effective_from,effective_confirmed,proposed_rule,enabled,recalculate_existing,change_summary|min:1',
        'current_rule_draft.expected_version' => 'required_with:current_rule_draft|integer|min:0',
        'current_rule_draft.effective_from' => 'nullable|date_format:Y-m-d',
        'current_rule_draft.effective_confirmed' => 'sometimes|boolean:strict',
        'current_rule_draft.proposed_rule' => 'required_with:current_rule_draft|array',
        'current_rule_draft.enabled' => 'sometimes|boolean:strict',
        'current_rule_draft.recalculate_existing' => 'sometimes|boolean:strict',
        'current_rule_draft.change_summary' => 'nullable|string|max:500',
    ];

    public function __construct(
        private readonly AttendanceRuleService $rules,
        private readonly DingTalkConfigService $config,
    ) {}

    public function tools(array $suggestionsSchema): array
    {
        $object = static fn (array $properties, array $required = []) => [
            'type' => 'object', 'properties' => $properties ?: (object) [], 'required' => $required,
            'additionalProperties' => false,
        ];
        $tool = static fn (string $name, string $description, array $parameters) => [
            'type' => 'function', 'function' => compact('name', 'description', 'parameters'),
        ];
        $days = ['type' => 'number', 'minimum' => 0, 'maximum' => 5, 'multipleOf' => 0.01];
        $headcount = ['type' => 'integer', 'minimum' => 0, 'maximum' => AttendanceRuleService::MAX_ROLE_HEADCOUNT,
            'description' => '每日排班人数，0 表示不排该岗位'];
        $dates = ['type' => 'array', 'items' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'maxItems' => 730, 'description' => '传完整日期清单，空数组表示清空。三类日期不可重叠。'];
        $workday = [
            'headcount' => $headcount,
            'early_leave_minutes' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 240],
            'comp_days' => $days,
            'comp_mode' => ['type' => 'string', 'enum' => ['next_morning', 'ledger']],
            'next_day_rest_policy' => ['type' => 'string', 'enum' => ['defer_next_workday', 'to_ledger']],
        ];
        $rule = $object([
            'workday_primary' => $object($workday + [
                'online_until' => ['type' => 'string', 'description' => 'HH:mm，最晚 24:00'],
            ]),
            'workday_secondary' => $object($workday),
            'rest_day_primary' => $object(['headcount' => $headcount, 'comp_days' => $days]),
            'rest_day_secondary' => $object(['headcount' => $headcount, 'comp_days' => $days]),
            'promo' => $object([
                'sales_comp_days' => $days, 'support_comp_days' => $days,
                'overlap_policy' => ['type' => 'string', 'enum' => ['max', 'stack', 'override']],
            ]),
            'comp_leave' => $object([
                'min_unit_days' => ['minimum' => 0.01] + $days,
                'expire_days' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 730, 'description' => '0 表示不过期'],
                'auto_deduct_dingtalk_comp' => ['type' => 'boolean'],
            ]),
            'rest_schedule' => $object([
                'mode' => ['type' => 'string', 'enum' => ['inherit_company', 'weekly', 'single_double']],
                'rest_weekdays' => ['type' => 'array', 'maxItems' => 6, 'uniqueItems' => true,
                    'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 7],
                    'description' => 'weekly 模式，周一为 1、周日为 7，空数组为无固定周休。'],
                'alternate_base_date' => ['type' => ['string', 'null'], 'description' => '大小周必填双休周内任一天 YYYY-MM-DD。'],
            ]),
            'custom_holidays' => $dates, 'custom_rest_days' => $dates, 'custom_workdays' => $dates,
            'custom_headcounts' => [
                'type' => 'object', 'description' => '按 YYYY-MM-DD 日期键修改人数，传 null 恢复该日默认。最多保留 730 天。',
                'additionalProperties' => ['type' => ['object', 'null']]
                    + $object(['primary' => $headcount, 'secondary' => $headcount], ['primary', 'secondary']),
            ],
        ]);

        return [
            $tool('inspect_department_rules', '查看当前规则、未来版本、公司作息、推荐模板及未保存的规则草案。', $object([])),
            $tool('submit_rule_draft', '生成规则审核稿和试算，不保存。仅传需要修改的字段或完整规则，指定日期人数按日期合并。', $object([
                'effective_from' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD，用户没说时传 null'],
                'effective_confirmed' => ['type' => 'boolean', 'description' => '仅在用户明确生效日时为 true，不能把试算日当成生效日'],
                'proposed_rule' => $rule, 'change_summary' => ['type' => 'string', 'maxLength' => 500],
                'enabled' => ['type' => 'boolean', 'description' => '未启用的新版本不改变现行规则'],
                'recalculate_existing' => ['type' => 'boolean', 'description' => '仅用户明确要求时才建议重算已有记录'],
                'memory_suggestions' => $suggestionsSchema,
            ], ['effective_from', 'effective_confirmed', 'proposed_rule', 'change_summary'])),
        ];
    }

    public function inspect(int $dept, object $actor, ?array $base): array
    {
        $versions = $this->rules->listDepartmentRules($dept, $actor);
        $company = $this->config->scheduleReference();
        $facts = [
            'ok' => true, 'current' => $this->current($versions),
            'future' => array_map(static fn ($row) => Arr::only($row, ['version_no', 'effective_from', 'change_summary']), $versions['future']),
            'history_count' => count($versions['history']), 'expected_version' => $versions['expected_version'],
            'schedule_reference' => $company, 'template' => $versions['template'],
            'statutory_holidays_enabled' => $company['statutory_holidays_enabled'],
            'effective_rest_summary' => $this->rules->effectiveRestSummary($versions['current']['rule_json'], $company),
            'recommendation' => $versions['recommendation'], 'current_rule_draft' => null,
        ];
        if ($base === null) return $facts;
        if ((int) $base['expected_version'] !== $versions['expected_version']) {
            return $facts + ['draft_expired' => true, 'warning' => '原草案已过期，请提醒用户刷新后按最新规则重新调整。'];
        }
        // 同轮提交后再查询时，只回传可编辑内容，不发送试算人员等与修改无关的资料。
        $draft = Arr::only($base, ['expected_version', 'effective_from', 'effective_confirmed', 'enabled', 'recalculate_existing', 'change_summary']);
        if (empty($draft['effective_confirmed'])) $draft['effective_from'] = null;
        $draft['proposed_rule'] = $this->draftRule($versions, $base);
        $facts['current_rule_draft'] = $draft;

        return $facts;
    }

    public function submit(int $dept, object $actor, array $args, ?array $base, ?int $inspectedVersion): array
    {
        // 生成过程中他人也可能新增未来版本。重读并核对客户端及本轮查询的锁，不能以生效版本号替代最新版本号。
        $versions = $this->rules->listDepartmentRules($dept, $actor);
        $expected = $versions['expected_version'];
        if (($base !== null && (int) $base['expected_version'] !== $expected)
            || ($inspectedVersion !== null && $inspectedVersion !== $expected)) {
            throw new HttpResponseException(response()->json(['error_code' => 'attendance_version_conflict', 'scope' => 'rule',
                'message' => '部门规则已变化，请刷新后继续调整。'], 409));
        }
        Validator::make(['draft' => $args], [
            'draft' => 'array:effective_from,effective_confirmed,proposed_rule,change_summary,enabled,recalculate_existing,memory_suggestions',
            'draft.effective_from' => 'present|nullable|date_format:Y-m-d',
            'draft.effective_confirmed' => 'required|boolean:strict',
            'draft.proposed_rule' => 'present|array',
            'draft.change_summary' => 'required|string|max:500',
            'draft.enabled' => 'sometimes|boolean:strict',
            'draft.recalculate_existing' => 'sometimes|boolean:strict',
        ])->validate();

        $confirmed = $args['effective_confirmed'];
        $date = $args['effective_from'] ?? (!empty($base['effective_confirmed']) ? $base['effective_from'] ?? null : null);
        if (($confirmed || $date !== null) && !$this->rules->validDate($date)) {
            throw ValidationException::withMessages(['effective_from' => '生效日应为 YYYY-MM-DD。用户未指定时请传 null，effective_confirmed 设为 false。']);
        }
        // 未确认时仅用表单参考日或今天演算。再次查询工具时隐藏试算日，避免下一轮误把系统默认值当作用户确认。
        $effectiveFrom = $date ?? $base['effective_from'] ?? now('Asia/Shanghai')->toDateString();
        // 快速调休也会建立未来版本。以目标日而非今天为基准合并，避免只改周休时抹掉已保存的调休或补休标准。
        $versions['current'] = $this->rules->getEffectiveRule($dept, $effectiveFrom);
        $current = $this->current($versions);
        // 追问生效日后可能切换版本。只带入草案实际修改过的日期，避免旧值覆盖目标版本的同日新人数。
        if (is_array($base['proposed_rule']['custom_headcounts'] ?? null)
            && $this->rules->validDate($base['effective_from'] ?? null) && $base['effective_from'] !== $effectiveFrom) {
            $previous = $this->rules->getEffectiveRule($dept, $base['effective_from']);
            if ($previous['id'] !== $current['id']) {
                $changes = $base['proposed_rule']['custom_headcounts'];
                foreach ($previous['rule_json']['custom_headcounts'] ?? [] as $day => $old) {
                    if (!array_key_exists($day, $changes)) $changes[$day] = null;
                    elseif ($changes[$day] === $old) unset($changes[$day]);
                }
                $base['proposed_rule']['custom_headcounts'] = $this->mergeHeadcounts(
                    $current['rule_json']['custom_headcounts'] ?? [], $changes
                );
            }
        }
        $patch = $args['proposed_rule'];
        $calendarOnly = $patch && !array_diff(array_keys($patch), ['rest_schedule', 'custom_headcounts', ...self::DATE_LISTS]);
        $initial = $calendarOnly && !$current['rule_json'] && $base === null
            ? $this->rules->template(false) : $this->draftRule($versions, $base);
        $candidate = $this->mergeRule($initial, $patch);
        $preview = $this->rules->simulateRuleCases($dept, $candidate, $current['rule_json'], $effectiveFrom, $actor);
        $enabled = $args['enabled'] ?? $base['enabled'] ?? true;
        $warnings = [];
        if (!$enabled) $warnings[] = '保存为未启用版本，不会改变现行规则。';
        if (!$preview['diffs']) $warnings[] = '与生效日原规则相比没有参数变更。';
        foreach ($versions['future'] as $future) {
            if ($enabled && $confirmed && $future['effective_from'] === $effectiveFrom) {
                $warnings[] = "该日已有待生效版本 v{$future['version_no']}，新版本将替代它。";
            }
        }

        return $preview + [
            'current' => $current, 'expected_version' => $expected, 'proposed_version' => $expected + 1,
            'comparison_label' => '生效日原规则',
            'effective_confirmed' => $confirmed, 'proposed_effective_from' => $effectiveFrom,
            'proposed_rule' => $candidate, 'change_summary' => trim($args['change_summary']), 'enabled' => $enabled,
            'recalculate_existing' => $enabled && ($args['recalculate_existing'] ?? $base['recalculate_existing'] ?? false),
            'ready_to_apply' => $confirmed && (bool) $preview['diffs'], 'ai_assisted' => true, 'warnings' => $warnings,
        ];
    }

    public function summary(array $draft): array
    {
        $summary = Arr::only($draft, ['proposed_version', 'effective_confirmed', 'change_summary', 'enabled',
            'recalculate_existing', 'ready_to_apply', 'warnings', 'effective_rest_summary']);
        $summary['effective_from'] = $draft['effective_confirmed'] ? $draft['effective_from'] : null;
        if (!$draft['effective_confirmed']) $summary['hint'] = '生效日尚未经用户确认，请在回复中询问生效日期。';

        return ['ok' => true, 'saved' => false, 'changed_count' => count($draft['diffs'])] + $summary;
    }

    private function current(array $versions): array
    {
        return Arr::only($versions['current'], ['id', 'version_no', 'enabled', 'rule_json', 'effective_from', 'is_default_standard']);
    }

    private function draftRule(array $versions, ?array $base): array
    {
        $initial = $versions['current']['rule_json'] ?: $versions['template'];
        // 上一轮返回完整快照。若直接叠加到生效版，已恢复默认的日期会在下一轮被重新加回来。
        if (isset($base['proposed_rule']['custom_headcounts'])) $initial['custom_headcounts'] = [];

        return $this->mergeRule($initial, $base['proposed_rule'] ?? []);
    }

    /** 两种模型入口共用逐日补丁。非法日期即便传 null 也留给 normalize 严格拒绝或整组回退。 */
    public function mergeHeadcounts(array $current, array $changes): array
    {
        foreach ($changes as $date => $counts) {
            if ($counts === null && $this->rules->validDate($date)) {
                unset($current[$date]);
            } else {
                $current[$date] = $counts;
            }
        }

        return $current;
    }

    private function mergeRule(array $rule, array $patch): array
    {
        foreach ($patch as $group => $fields) {
            if ($group === 'rest_schedule' && (!is_array($fields) || array_is_list($fields))) {
                throw ValidationException::withMessages(['rest_schedule' => '请指定要调整的部门周休模式、休息星期或大小周基准日。']);
            }
            // 仅配置分组合并字段。日期清单须整组替换，否则删除日期或清空数组时会残留原值。
            if ($group === 'custom_headcounts' && is_array($fields)) {
                $fields = $this->mergeHeadcounts($rule[$group] ?? [], $fields);
            } elseif (!in_array($group, self::DATE_LISTS, true) && is_array($fields) && isset($rule[$group])) {
                $fields = array_replace($rule[$group], $fields);
            }
            $rule[$group] = $fields;
        }

        // 使用正式保存的严格校验，让模型更正错误，不允许 normalize 的宽松模式回填无效字段。
        return $this->rules->normalize($rule);
    }
}
