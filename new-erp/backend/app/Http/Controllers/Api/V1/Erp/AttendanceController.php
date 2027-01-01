<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Services\Erp\Ai\{AiGatewayService, AiModelAccessPolicyService};
use App\Services\Erp\Attendance\{
    AttendanceAccessService, AttendanceAiAssistantService, AttendanceAiGuideService, AttendanceAiMemoryService, AttendanceRuleService,
    AttendanceScheduleAndLedgerService, AttendanceSchedulePlanner, AttendanceSyncAndEvaluateService,
    DingTalkAttendanceProfileService, DingTalkRuleSyncService
};
use App\Services\Erp\DingTalk\DingTalkConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly AttendanceRuleService $rules,
        private readonly AttendanceScheduleAndLedgerService $records,
    ) {}

    private function department(Request $request, bool $required = true): ?int
    {
        $data = $request->validate(['department_legacy_id' => ($required ? 'required' : 'nullable').'|integer|min:1']);

        return isset($data['department_legacy_id']) ? (int) $data['department_legacy_id'] : null;
    }

    public function meta(
        Request $request, DingTalkConfigService $config, AiGatewayService $gateway, AiModelAccessPolicyService $policy,
        DingTalkAttendanceProfileService $profiles,
    ): array {
        $actor = $request->user();
        $dept = $this->department($request, false);
        $this->access->authorize($actor, 'attendance.view', $dept);
        $scope = $this->access->dataScope($actor);
        $departments = $this->access->visibleDepartments($actor);
        $permissions = $this->access->permissions($actor);
        $actions = [];
        foreach ($permissions as $code => $allowed) {
            if (!$allowed || $code === 'attendance.view') continue;
            $actionScope = $this->access->dataScope($actor, $code);
            $targets = !str_starts_with($code, 'attendance.annual_leave.') && ($actionScope === $scope || $actionScope === 'all')
                ? $departments : $this->access->visibleDepartments($actor, $code);
            $actions[$code] = ['scope' => $this->access->rowScope($actor, $code),
                'department_ids' => array_column($targets, 'legacy_id')];
        }
        // 未指定部门时仅单部门负责人和个人视图定位到一个部门，汇总视图不能借用操作人的归属部门。
        if ($dept === null && $scope === 'department' && count($departments) === 1) {
            $dept = (int) $departments[0]->legacy_id;
        } elseif ($dept === null && $scope === 'self') {
            $dept = $this->access->staff($actor)->value('department_legacy_id');
        }
        if ($dept !== null) $this->access->department($dept);
        $today = now('Asia/Shanghai')->toDateString();
        $rule = $dept !== null ? $this->rules->getEffectiveRule($dept, $today) : null;
        $configured = $dept === null && $scope !== 'self'
            ? $this->rules->countConfiguredDepartments(array_column($departments, 'legacy_id'), $today)
            : (int) ($rule['enabled'] ?? false);
        $staff = $this->access->overviewStaff($actor, $dept);
        // 汇总页按真实可见人员选择初始排班部门。空部门仍保留，供查询历史记录。
        $staffDepartments = $dept === null
            ? (clone $staff)->whereNotNull('department_legacy_id')->distinct()->pluck('department_legacy_id')->all()
            : [];
        $unbound = (clone $staff)->whereNull('dingtalk_userid')
            ->get(['user_legacy_id', 'user_name', 'department_legacy_id', 'department_name']);
        $lastSync = $this->access->scope(DB::table('erp_attendance_daily_records'), $actor, $dept)
            ->whereIn('user_legacy_id', $staff->select('user_legacy_id'))->max('synced_at');
        $models = $gateway->runtimeStatusForUser($actor, $policy)['models'];

        return ['data' => [
            'ai_models' => array_map(static fn ($model) => Arr::only($model,
                ['service_code', 'model_name', 'label', 'supports_vision']), $models),
            'permissions' => $permissions, 'data_scope' => $scope, 'action_scopes' => $actions,
            'can_manage_company_calendar' => $this->access->canManageCompanyCalendar($actor),
            'dingtalk_rules_synced_at' => $profiles->syncedAt(),
            'company_calendar_version' => $config->companyCalendarVersion(),
            'user_legacy_id' => (int) $actor->legacy_id, 'staff_department_ids' => $staffDepartments,
            'department_legacy_id' => $dept, 'departments' => $departments, 'department_tree' => $this->tree($departments),
            'configured_rule_dept_count' => $configured,
            'current_rule' => $rule ? Arr::only($rule, ['id', 'version_no', 'effective_from', 'enabled', 'is_default_standard']) : null,
            'unbound_count' => $unbound->count(), 'unbound_staff' => $unbound, 'last_synced_at' => $lastSync,
            'schedule_reference' => $config->scheduleReference(),
            'effective_rest_summary' => $this->rules->effectiveRestSummary($rule['rule_json'] ?? []),
            'today_day_info' => ['date' => $today] + $this->rules->dayInfo($today, $rule['rule_json'] ?? []),
            'dingtalk_enabled' => $config->activeVersion() !== null, 'scheduled_time' => '08:05', 'scheduled_days' => 7,
        ]];
    }

    private function tree(array $departments): array
    {
        $nodes = [];
        foreach ($departments as $row) $nodes[$row->legacy_id] = (object) ((array) $row + ['children' => []]);
        $roots = [];
        foreach ($nodes as $node) {
            $parent = $nodes[$node->parent_legacy_id] ?? null;
            if ($parent) $parent->children[] = $node;
            else $roots[] = $node;
        }

        return $roots;
    }

    public function holidays(Request $request, DingTalkConfigService $config): array
    {
        $this->access->authorize($request->user(), 'attendance.view');
        $data = $request->validate(['year' => 'sometimes|integer|between:1901,2099']);

        return ['data' => $config->holidays((int) ($data['year'] ?? now('Asia/Shanghai')->year))];
    }

    public function daily(Request $request): array
    {
        return ['data' => $this->records->listDaily($request->all(), $request->user())];
    }

    public function dailyMatrix(Request $request): array
    {
        return ['data' => $this->records->listDailyMatrix($request->all(), $request->user())];
    }

    public function detail(Request $request, int $id): array
    {
        return ['data' => $this->records->dailyDetail($id, $request->user())];
    }

    public function verify(Request $request, int $id): array
    {
        return ['data' => $this->records->verifyDaily($id, $request->all(), $request->user())];
    }

    public function monthly(Request $request): array
    {
        return ['data' => $this->records->monthlySummary($request->all(), $request->user())];
    }

    public function export(Request $request): StreamedResponse
    {
        return $this->records->exportMonthlyCsv($request->all(), $request->user());
    }

    public function sync(Request $request, AttendanceSyncAndEvaluateService $sync): array
    {
        return ['data' => $sync->syncRange(...$this->syncParameters($request))];
    }

    private function syncParameters(Request $request): array
    {
        $this->access->authorize($request->user(), 'attendance.sync');
        $data = $request->validate(['date_from' => 'required|date_format:Y-m-d', 'date_to' => 'required|date_format:Y-m-d',
            'options' => 'sometimes|array:punches,leave,overtime,approvals,user_legacy_ids']);
        $options = $data['options'] ?? $request->only('punches', 'leave', 'overtime', 'approvals', 'user_legacy_ids');

        return [$data['date_from'], $data['date_to'], $this->department($request, false), $request->user(), $options];
    }

    public function syncStream(Request $request, AttendanceSyncAndEvaluateService $sync): StreamedResponse|JsonResponse
    {
        // 即便客户端只接受 SSE，权限和参数错误也必须在发送 200 前返回 JSON。
        try {
            $params = $this->syncParameters($request);
            $sync->validateRange(...$params);
        } catch (ValidationException $e) {
            return response()->json(['message' => '请检查同步日期、部门和同步内容。', 'errors' => $e->errors()], 422);
        } catch (HttpExceptionInterface $e) {
            if (!in_array($e->getStatusCode(), [401, 403, 422], true)) throw $e;
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        }

        return new StreamedResponse(static function () use ($params, $sync): void {
            @set_time_limit(0);
            @ini_set('zlib.output_compression', '0');
            $oldIgnore = ignore_user_abort(true);
            $send = static function (string $event, array $payload): void {
                if (connection_aborted()) return;
                try {
                    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
                    echo "event: {$event}\ndata: {$json}\n\n";
                    @flush();
                } catch (Throwable) {
                    // 浏览器断开或输出失败不决定事务成败，尤其不能让已提交的同步被误报为写入失败。
                }
            };
            $fallback = '考勤同步未完成，请核对最近同步时间后重试。';
            try {
                while (ob_get_level() > 0) { if (!@ob_end_flush()) break; }
                $stages = [];
                $onProgress = static function (array $progress) use ($send, &$stages): void {
                    $stages = $progress['stages'];
                    $send('progress', $progress);
                };
                $summary = $sync->syncRange(...$params, onProgress: $onProgress);
                $send('done', ['percent' => 100, 'summary' => $summary, 'stages' => $stages]);
            } catch (HttpExceptionInterface $e) {
                // 流内异常可能来自上游或写库，不能直接回显异常文本、请求体和审批原文。
                $status = $e->getStatusCode();
                $message = match ($status) {
                    403 => '无法读取同步范围内的数据，请核对考勤权限和钉钉应用授权。',
                    409 => '同步期间配置、员工绑定或历史归属发生冲突，请核对后重试。',
                    422 => '请核对同步范围、钉钉配置和员工绑定后重试。',
                    502 => '钉钉数据读取失败，请检查应用配置或稍后重试。',
                    default => $fallback,
                };
                $send('error', compact('status', 'message'));
            } catch (Throwable) {
                $send('error', ['status' => 500, 'message' => $fallback]);
            } finally {
                ignore_user_abort((bool) $oldIgnore);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'private, no-store, no-transform',
            'X-Accel-Buffering' => 'no', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function previewDingTalkRules(Request $request, DingTalkRuleSyncService $sync): array
    {
        return ['data' => $sync->preview($request->user())];
    }

    public function applyDingTalkRules(Request $request, DingTalkRuleSyncService $sync): array
    {
        return ['data' => $sync->apply($request->all(), $request->user())];
    }

    public function rules(Request $request): array
    {
        return ['data' => $this->rules->listDepartmentRules($this->department($request), $request->user())];
    }

    public function simulate(Request $request): array
    {
        $dept = $this->department($request);
        $this->access->authorize($request->user(), 'attendance.rule.manage', $dept);
        $this->access->department($dept);
        $data = $request->validate(['effective_from' => 'required|date_format:Y-m-d', 'rule_json' => 'required|array']);
        $before = $this->rules->getEffectiveRule($dept, $data['effective_from']);

        return ['data' => $this->rules->simulateRuleCases($dept, $data['rule_json'], $before['rule_json'], $data['effective_from'], $request->user())];
    }

    public function dayOverrides(Request $request): array
    {
        return ['data' => $this->rules->applyDayOverrides($this->department($request), $request->all(), $request->user())];
    }

    public function dayHeadcounts(Request $request): array
    {
        return ['data' => $this->rules->applyDayHeadcounts($this->department($request), $request->all(), $request->user())];
    }

    public function companyCalendar(Request $request): array
    {
        $month = $request->query('month');

        return ['data' => $this->rules->companyCalendarMonth(is_string($month) ? $month : '', $request->user())];
    }

    public function companyDayOverrides(Request $request): array
    {
        return ['data' => $this->rules->applyCompanyDayOverrides($request->all(), $request->user())];
    }

    public function saveRule(Request $request): array
    {
        return ['data' => $this->rules->saveRuleVersion($this->department($request), $request->all(), $request->user())];
    }

    public function aiChat(Request $request, AttendanceAiAssistantService $assistant): array
    {
        $data = $this->aiPayload($request, departmentRequired: false);
        $dept = isset($data['department_legacy_id']) ? (int) $data['department_legacy_id'] : null;

        return ['data' => $assistant->chat($dept, $data, $request->user())];
    }

    public function guideRule(Request $request, AttendanceAiGuideService $ai): array
    {
        $data = $this->aiPayload($request);

        return ['data' => $ai->guideRuleStep((int) $data['department_legacy_id'], $data, $request->user())];
    }

    public function aiMemories(Request $request, AttendanceAiMemoryService $memories): array
    {
        $data = $request->validate(['scope' => 'nullable|in:schedule,rule']);

        return ['data' => $memories->list($this->department($request), $request->user(), $data['scope'] ?? null)];
    }

    public function addAiMemory(Request $request, AttendanceAiMemoryService $memories): array
    {
        return ['data' => $memories->add($this->department($request), $request->only('scope', 'content'), $request->user())];
    }

    public function removeAiMemory(Request $request, string $id, AttendanceAiMemoryService $memories): array
    {
        return ['data' => $memories->remove($this->department($request), $id, $request->user())];
    }

    private function aiPayload(Request $request, bool $departmentRequired = true): array
    {
        $data = $request->input();
        // 不合并表单外层的部门和排班参数，确保鉴权对象与实际解读的 JSON 始终一致。
        if (str_starts_with(strtolower((string) $request->header('Content-Type')), 'multipart/form-data')) {
            $form = $request->validate([
                'payload' => 'required|string',
                'images' => 'sometimes|array|list|max:3',
                'images.*' => 'bail|required|file|max:8192|mimes:jpg,jpeg,png,webp',
            ], [
                'images.max' => '每轮最多上传 3 张图片。',
                'images.*.max' => '每张图片不得超过 8 MB。',
                'images.*.mimes' => '仅支持 JPG、JPEG、PNG 和 WebP 图片。',
            ]);
            $data = json_decode($form['payload'], true, 32);
            abort_unless(is_array($data) && !array_is_list($data), 422, '请在 payload 中提供有效的 JSON 对象。');
        }
        // 图片只允许来自 PHP 上传文件，禁止通过 JSON 或嵌套 options 注入链接、路径、data_url。
        $files = $request->allFiles();
        abort_if(isset($data['images']) || isset($data['options']['images']) || array_diff(array_keys($files), ['images']),
            422, '请使用 images[] 上传图片文件。');
        Validator::make($data, [
            'department_legacy_id' => ($departmentRequired ? 'required' : 'nullable').'|integer|min:1',
        ])->validate();
        $data['images'] = $files['images'] ?? [];

        return $data;
    }

    public function schedules(Request $request): array
    {
        $data = $request->validate(['month' => 'required|date_format:Y-m']);

        return ['data' => $this->records->getMonthlySchedule($this->department($request), $data['month'], $request->user())];
    }

    public function reviewSchedule(Request $request, AttendanceSchedulePlanner $planner): array
    {
        return ['data' => $planner->reviewAfterRule($this->department($request), $request->all(), $request->user())];
    }

    public function saveDay(Request $request): array
    {
        $this->access->authorize($request->user(), 'attendance.schedule.manage');
        $data = $request->validate(['date' => 'required|date_format:Y-m-d']);

        return ['data' => $this->records->saveDaySchedule($this->department($request), $data['date'], $request->all(), $request->user())];
    }

    public function saveBatch(Request $request): array
    {
        $this->access->authorize($request->user(), 'attendance.schedule.manage');
        $data = $request->validate(['month' => 'required|date_format:Y-m']);

        return ['data' => $this->records->saveMonthlySchedules($this->department($request), $data['month'], $request->all(), $request->user())];
    }

    public function suggestSchedule(Request $request, AttendanceAiGuideService $ai): array
    {
        $data = $this->aiPayload($request);
        Validator::make($data, ['month' => 'nullable|date_format:Y-m', 'options' => 'sometimes|array'])->validate();
        // 兼容原调用方的 options 信封。部门、参考月份和上传文件始终取经过校验的外层值。
        $options = Arr::except($data, 'options') + ($data['options'] ?? []);

        return ['data' => $ai->suggestMonthlySchedule((int) $data['department_legacy_id'], $data['month'] ?? null, $options, $request->user())];
    }

    public function balances(Request $request): array
    {
        return ['data' => $this->records->listCompLeaveLedger($request->all(), $request->user())];
    }

    public function logs(Request $request): array
    {
        return ['data' => $this->records->listCompLeaveLedger($request->all(), $request->user(), false)];
    }

    public function adjust(Request $request): array
    {
        return ['data' => $this->records->adjustCompLeave($request->all(), $request->user())];
    }

    public function candidates(Request $request): array
    {
        return ['data' => $this->access->staffCandidates($request->all(), $request->user())];
    }
}
