<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\AuthContextService;
use App\Services\Erp\DingTalk\{DingTalkBindingService, DingTalkClient, DingTalkConfigService, DingTalkDateTime, DingTalkPaymentFlow};
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{DB, Validator};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class AttendanceSyncAndEvaluateService
{
    private const DAILY = 'erp_attendance_daily_records';
    private const APPROVALS = 'erp_attendance_approval_records';
    private const STAGES = [
        'prepare' => ['准备同步名单', 5],
        'punches' => ['拉取打卡与外勤', 25],
        'leave' => ['拉取请假时长', 10],
        'overtime' => ['拉取加班时长', 22],
        'approvals' => ['拉取考勤审批单', 23],
        'persist' => ['核算考勤并保存', 15],
    ];

    public function __construct(
        private readonly AuthContextService $auth,
        private readonly AttendanceAccessService $access,
        private readonly AttendanceRuleService $rules,
        private readonly AttendanceLedgerService $ledger,
        private readonly AnnualLeaveService $annualLeave,
        private readonly AttendanceDailyEvaluator $evaluator,
        private readonly DingTalkAttendanceProfileService $profiles,
        private readonly DingTalkConfigService $config,
        private readonly DingTalkClient $client,
        private readonly DingTalkBindingService $bindings,
    ) {}

    /** 预检包含指定员工的数据范围，绝不初始化网络客户端、拉单或结算。 */
    public function validateRange(string $dateFrom, string $dateTo, ?int $departmentLegacyId, object $actor, array $options): array
    {
        $range = $this->rangeOptions($dateFrom, $dateTo, $departmentLegacyId, $actor, $options);
        if ($range[1]) $this->people($actor, $departmentLegacyId, $range[1]);

        return $range;
    }

    private function rangeOptions(string $dateFrom, string $dateTo, ?int $departmentLegacyId, object $actor, array $options): array
    {
        $this->access->authorize($actor, 'attendance.sync', $departmentLegacyId);
        abort_unless($this->rules->validDate($dateFrom) && $this->rules->validDate($dateTo)
            && $dateFrom <= $dateTo && $dateTo <= today(DingTalkClient::TIMEZONE)->toDateString()
            && $dateTo <= CarbonImmutable::parse($dateFrom)->addDays(30)->toDateString(),
            422, '同步日期须在今天及以前，起止日期按顺序且最多包含 31 天。');
        $input = Validator::make($options, [
            'punches' => 'sometimes|boolean', 'leave' => 'sometimes|boolean', 'overtime' => 'sometimes|boolean',
            'approvals' => 'sometimes|boolean', 'user_legacy_ids' => 'sometimes|array|list|min:1',
            'user_legacy_ids.*' => 'required|integer|min:1|distinct',
        ])->validate();
        $selected = array_replace(array_fill_keys(['punches', 'leave', 'overtime', 'approvals'], true), $input);
        unset($selected['user_legacy_ids']);
        abort_unless(array_filter($selected), 422, '请至少选择一种同步内容。');
        $version = $this->config->activeVersion();
        abort_if($version === null, 422, '请先配置并启用钉钉企业应用。');

        return [$selected, $input['user_legacy_ids'] ?? [], $version];
    }

    /** 每次同步独立计权。事务可能因死锁重试，已显示的百分比不能倒退，100% 只由提交后的 done 发出。 */
    private function progressReporter(array $selected, ?callable $onProgress): Closure
    {
        if (!$onProgress) return static function (): void {};
        $stages = $offsets = [];
        $total = $percent = 0;
        foreach (self::STAGES as $key => [$label, $weight]) {
            $enabled = $selected[$key] ?? true;
            $stages[$key] = ['key' => $key, 'label' => $label, 'status' => $enabled ? 'waiting' : 'skipped',
                'detail' => $enabled ? '' : '未勾选'];
            $offsets[$key] = $total;
            if ($enabled) $total += $weight;
        }

        return static function (string $key, string $detail, string $status = 'running', float $fraction = 0)
            use (&$stages, &$percent, $offsets, $total, $onProgress): void {
            if ($key === 'persist' && $status === 'skipped') {
                // 名单为空时没有任何来源请求，不把等待中的阶段误标为已完成。
                foreach ($stages as $id => $stage) {
                    if ($stage['status'] === 'waiting') $stages[$id]['status'] = 'skipped';
                }
            }
            $stages[$key]['status'] = $status;
            $stages[$key]['detail'] = $detail;
            $weight = $offsets[$key] + self::STAGES[$key][1] * ($status === 'running' ? $fraction : 1);
            $percent = max(1, $percent, min(99, (int) floor(100 * $weight / $total)));
            try {
                $onProgress(['stage' => $key, 'detail' => $detail, 'percent' => $percent, 'stages' => array_values($stages)]);
            } catch (Throwable) {
                // 进度仅供观察，即使在事务内也不能让输出异常触发回滚或重试。
            }
        };
    }

    public function syncRange(string $dateFrom, string $dateTo, ?int $departmentLegacyId, object $actor,
        array $options = [], ?callable $onProgress = null): array
    {
        [$selected, $staffIds, $version] = $this->rangeOptions($dateFrom, $dateTo, $departmentLegacyId, $actor, $options);
        $progress = $this->progressReporter($selected, $onProgress);
        $progress('prepare', '正在核对可同步员工与钉钉绑定');
        $people = $this->people($actor, $departmentLegacyId, $staffIds);
        $settings = $this->config->scheduleConfig();
        $employeeCount = count($people);
        $progress('prepare', "已绑定 {$employeeCount} 人", 'completed');
        $summary = [
            'date_from' => $dateFrom, 'date_to' => $dateTo, 'department_legacy_id' => $departmentLegacyId,
            'scheduled' => ($options['scheduled'] ?? false) === true,
            'employee_count' => $employeeCount, 'daily_count' => 0, 'approval_count' => 0,
            'approval_counts' => array_fill_keys(array_keys(AttendanceApprovalParser::TYPES), 0),
            'approval_range_note' => '审批按发起时间同步，考勤按实际业务日期关联已通过的审批。',
            'sources' => $selected, 'warnings' => [],
        ];
        if (!$people) {
            $summary['warnings'][] = '可见范围内没有已绑定钉钉的在职员工。';
            $progress('persist', '无已绑定员工，无需写入', 'skipped');

            return $summary;
        }

        // 网络调用、退避均在加锁前完成。写入前再核对配置版本、审批发起人及账号映射，防止换绑期间串人。
        $client = $this->client->forVersion($version);
        $days = $this->fetchDays($client, $people, $dateFrom, $dateTo, $summary, $progress);
        $approvals = $selected['approvals']
            ? $this->fetchApprovals($client, $people, $dateFrom, $dateTo, $settings['attendance_process_codes'], $summary, $progress)
            : [];
        // 只勾选了未配置或不可用的来源时，不能把空跑当作同步成功，尤其不能刷新日表时间或触发补休核销。
        if (!array_filter($summary['sources'])) {
            $progress('persist', '所选来源均不可用，未写入', 'skipped');
            return $summary;
        }
        $directory = [];
        if ($approvals) {
            $progress('approvals', '正在匹配审批人信息', 'running', 1);
            try {
                $directory = array_column($client->fetchDirectoryUsers(), 'name', 'userid');
            } catch (HttpExceptionInterface $e) {
                if (!in_array($e->getStatusCode(), [403, 502], true)) throw $e;
                $summary['warnings'][] = '钉钉通讯录暂不可用，审批人优先显示已绑定的员工姓名。';
            }
        }
        if ($summary['sources']['approvals']) {
            $progress('approvals', '已拉取 '.count($approvals).' 张', 'completed');
        }

        try {
            $result = DB::transaction(function () use ($actor, $staffIds, $departmentLegacyId, $people, $version, $settings, $days,
                $dateFrom, $dateTo, $approvals, $directory, $summary, $employeeCount, $progress): array {
                $progress('persist', '正在复核同步范围与员工绑定');
                $locked = DB::table('erp_third_party_services')->where('service_code', DingTalkConfigService::CODE_DINGTALK)
                    ->where('category', DingTalkConfigService::CATEGORY_OA)->where('enabled', true)->lockForUpdate()->value('business_version');
                abort_unless((int) $locked === $version, 409, '钉钉配置已变更，请重新同步。');
                // 同步规则与同步打卡共用企业应用锁。网络请求期间可能单独刷新了个人画像。
                $this->profiles->resetCache();
                $ids = array_column($people, 'user_legacy_id');
                $this->ledger->lockUsers([...$ids, $actor->legacy_id]);
                // 解绑只持有绑定行锁，不依赖应用锁。显式锁定并核对绑定，防止检查后到提交前被绑定到另一个账号。
                $bindings = DB::table('erp_dingtalk_user_bindings')->whereIn('user_legacy_id', $ids)
                    ->orderBy('user_legacy_id')->sharedLock()->pluck('dingtalk_userid', 'user_legacy_id');
                foreach ($people as $staff) {
                    abort_if($bindings->get($staff->user_legacy_id) !== $staff->dingtalk_userid, 409, '钉钉绑定已变化，请重新同步。');
                }
                $actor = DB::table('erp_legacy_admin_users')->where('legacy_id', $actor->legacy_id)->first();
                abort_unless($actor, 403, '当前账号已不可用。');
                $this->auth->clearCache();
                $this->access->authorize($actor, 'attendance.sync', $departmentLegacyId);
                abort_if($this->people($actor, $departmentLegacyId, $staffIds) != $people, 409, '部门、在职员工或钉钉绑定已变化，请重新同步。');
                if ($approvals) $progress('persist', '正在保存 '.count($approvals).' 张审批单');
                $this->saveApprovals($approvals, $directory, $summary);
                // 审批按发起时间抓取，按休假业务日关联。调休继续认 comp_deducted，年假另用流水唯一键，
                // 不能互借核销标志，否则重拉审批可能漏扣或重复扣。两本账都在员工锁内与审批一起提交。
                if ($summary['sources']['approvals'] && isset($summary['approval_counts']['leave'])) {
                    $byId = collect($people)->keyBy('user_legacy_id');
                    $pending = DB::table(self::APPROVALS)->whereIn('user_legacy_id', $ids)
                        ->where('approval_type', 'leave')
                        ->where(fn ($q) => $q->where('sub_type', '年假')
                            ->orWhere(fn ($comp) => $comp->where('sub_type', '调休')->where('comp_deducted', 0)))
                        ->where('status', 'COMPLETED')->where('result', 'agree')->whereNotNull('start_time')
                        ->where(function ($q) use ($dateFrom, $dateTo, $approvals) {
                            $q->whereBetween('start_time', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59'])
                                ->orWhereIn('dingtalk_instance_id', array_keys($approvals));
                        })->orderBy('id')->lockForUpdate()->get();
                    foreach ($pending as $approval) {
                        $owner = $byId->get($approval->user_legacy_id);
                        if ($owner->department_legacy_id === $approval->department_legacy_id && $owner->dingtalk_userid === $approval->dingtalk_userid) {
                            if ($approval->sub_type === '年假') {
                                $this->annualLeave->deductDingTalkApproval($approval, $actor);
                            } else {
                                $this->ledger->deductApproval($approval, $actor);
                            }
                        }
                    }
                }
                $effectiveRules = [];
                $plans = $this->annualPlanWindow($ids, $dateFrom, $dateTo);
                $completed = 0;
                foreach ($people as $userKey => $staff) {
                    $id = (int) $staff->user_legacy_id;
                    $oldDays = DB::table(self::DAILY)->where('user_legacy_id', $id)->whereBetween('work_date', [$dateFrom, $dateTo])
                        ->lockForUpdate()->get()->keyBy('work_date');
                    // 已转岗员工旧部门的人工核验与打卡事实不可随当前档案移动，也不允许新主管覆盖历史内容。
                    foreach ($oldDays as $previous) {
                        abort_if($previous->department_legacy_id != $staff->department_legacy_id
                            || ($previous->dingtalk_userid && $previous->dingtalk_userid !== $staff->dingtalk_userid),
                            409, '同步区间包含归属部门或钉钉绑定不同的历史记录，请先核对员工档案。');
                    }
                    // settleDay 会结算截至指定日的全部待处理来源，含跨月顺延。逐日调用会重复扫描历史流水。
                    $this->ledger->settleDay($staff, $dateTo, $actor);
                    $window = $this->dailyWindow($staff, $dateFrom, $dateTo, $plans[$id] ?? []);
                    $records = [];
                    for ($cursor = CarbonImmutable::parse($dateFrom); $cursor->toDateString() <= $dateTo; $cursor = $cursor->addDay()) {
                        $date = $cursor->toDateString();
                        $previous = $oldDays->get($date);
                        $raw = json_decode($previous->raw_snapshot_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                        $punches = json_decode($previous->punches_json ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                        $fresh = $days[$userKey][$date] ?? [];
                        foreach (['leave', 'overtime'] as $source) {
                            if ($summary['sources'][$source]) $raw[$source] = $fresh[$source] ?? [];
                        }
                        if ($summary['sources']['punches']) $punches = $fresh['punches'] ?? [];
                        if (!$previous && !$summary['sources']['punches'] && empty($window['approved'][$date])
                            && empty($fresh['leave']) && !array_sum(array_column($fresh['overtime'] ?? [], 'hours'))) continue;
                        $raw['punches_synced'] = $summary['sources']['punches'] || ($raw['punches_synced'] ?? $previous !== null);
                        $records[] = $this->daily($staff, $date, $punches, $raw, $settings, $window, $effectiveRules, $staff->dingtalk_userid) + [
                            'user_legacy_id' => $id, 'user_name' => $staff->user_name,
                            'department_legacy_id' => $staff->department_legacy_id, 'department_name' => $staff->department_name,
                            'dingtalk_userid' => $staff->dingtalk_userid, 'work_date' => $date, 'created_at' => now(),
                            'synced_at' => now(), 'updated_at' => now(),
                        ];
                    }
                    // 不使用 replace。更新字段严格来自系统计算，不能清除 manual_status、manual_remark、verified_*。
                    if ($records) {
                        $updates = array_diff(array_keys($records[0]), ['user_legacy_id', 'work_date', 'created_at']);
                        DB::table(self::DAILY)->upsert($records, ['user_legacy_id', 'work_date'], $updates);
                        $summary['daily_count'] += count($records);
                    }
                    $completed++;
                    $progress('persist', "核算员工考勤 {$completed}/{$employeeCount} 人", 'running', $completed / $employeeCount);
                }
                $this->access->log($actor, 'sync_dingtalk', $departmentLegacyId ?? 0, $summary);

                return $summary;
            }, 3);
            $progress('persist', "已核算 {$employeeCount} 人", 'completed');

            return $result;
        } catch (QueryException) {
            // SQL 异常含审批事由、地址等绑定参数，不将其传递给客户端或异常日志。
            abort(500, '考勤同步写入失败，已撤销本次写入，请核对钉钉配置和员工档案。');
        }
    }

    private function people(object $actor, ?int $dept, array $staffIds): array
    {
        $query = $this->access->staff($actor, $dept, 'attendance.sync')->orderBy('user_legacy_id');
        if ($staffIds) $query->whereIn('user_legacy_id', $staffIds);
        $employees = $query->get();
        abort_if($staffIds && $employees->count() !== count($staffIds), 403, '存在不在可同步范围内的员工。');

        return $employees->filter(fn ($person) => filled($person->dingtalk_userid))->keyBy('dingtalk_userid')->all();
    }

    private function fetchDays(DingTalkClient $client, array $people, string $from, string $to, array &$summary, Closure $progress): array
    {
        $ids = array_map('strval', array_keys($people));
        $days = [];
        if ($summary['sources']['punches']) {
            $progress('punches', '正在拉取打卡与外勤记录');
            $batchProgress = static function (int $done, int $total, string $window) use ($progress): void {
                $progress('punches', "{$window} · 已拉取 {$done}/{$total} 批", 'running', $done / $total);
            };
            $punches = $client->listAttendanceResults($ids, $from, $to, $batchProgress);
            foreach ($punches as $row) {
                $user = (string) ($row['userId'] ?? '');
                $date = substr(DingTalkDateTime::parse($row['workDate'] ?? null) ?? '', 0, 10);
                if (!isset($people[$user]) || $date < $from || $date > $to) continue;
                $time = $row['timeResult'] ?? '';
                $location = $row['locationResult'] ?? '';
                $days[$user][$date]['punches'][] = [
                    'record_id' => $row['recordId'] ?? null, 'check_type' => $row['checkType'] ?? '',
                    // 缺卡占位行可能带打卡时间，不能将其误识为准时上下班。
                    'time' => $time === 'NotSigned' || $location === 'NotSigned' ? null : DingTalkDateTime::parse($row['userCheckTime'] ?? null),
                    'time_result' => $time, 'location_result' => $location, 'base_check_time' => DingTalkDateTime::parse($row['baseCheckTime'] ?? null),
                    'outside_address' => $location === 'Outside' ? ($row['userAddress'] ?? null) : null,
                ];
            }
            $progress('punches', '已拉取 '.count($punches).' 条', 'completed');
            unset($punches);
        }
        foreach (['leave', 'overtime'] as $source) {
            if (!$summary['sources'][$source]) continue;
            $progress($source, $source === 'leave' ? '正在拉取请假时长' : '正在读取加班报表列');
            $batchProgress = static function (int $done, int $total) use ($source, $progress): void {
                $detail = $source === 'leave' ? "拉取请假时长 {$done}/{$total} 批" : "拉取加班时长 {$done}/{$total} 人次";
                $progress($source, $detail, 'running', $done / $total);
            };
            $data = $source === 'leave' ? $client->listLeaveStatus($ids, $from, $to, $batchProgress)
                : $client->listOvertime($ids, $from, $to, $batchProgress);
            if (!$data['available']) {
                $summary['warnings'][] = $data['warning'];
                $summary['sources'][$source] = false;
                $progress($source, '未能完整读取，保留原记录', 'skipped');
                continue;
            }
            foreach ($data['records'] as $row) {
                $user = $row['userid'] ?? '';
                if ($source === 'leave') {
                    $start = DingTalkDateTime::parse($row['start_time'] ?? null);
                    $date = substr($start ?? '', 0, 10);
                    $entry = ['start_time' => $start, 'end_time' => DingTalkDateTime::parse($row['end_time'] ?? null),
                        'duration_unit' => $row['duration_unit'] ?? null, 'duration_percent' => $row['duration_percent'] ?? null];
                } else {
                    $date = $row['date'];
                    $entry = $row;
                    unset($entry['userid']);
                }
                if (isset($people[$user]) && $date >= $from && $date <= $to) $days[$user][$date][$source][] = $entry;
            }
            $progress($source, '已拉取 '.count($data['records']).' 条', 'completed');
        }

        return $days;
    }

    private function fetchApprovals(DingTalkClient $client, array $people, string $from, string $to, array $codes,
        array &$summary, Closure $progress): array
    {
        $start = CarbonImmutable::parse($from, DingTalkClient::TIMEZONE)->getTimestampMs();
        $end = min(now()->getTimestampMs(), CarbonImmutable::parse($to, DingTalkClient::TIMEZONE)->addDay()->getTimestampMs() - 1);
        $rows = $skipped = $configured = [];
        foreach (AttendanceApprovalParser::TYPES as $type => $label) {
            $code = trim($codes[$type] ?? '');
            if ($code === '') {
                unset($summary['approval_counts'][$type]);
                $skipped[] = $label;
            } else {
                $configured[$type] = $code;
            }
        }
        $batches = array_chunk(array_map('strval', array_keys($people)), 10);
        $typeCount = count($configured);
        $index = 0;
        foreach ($configured as $type => $code) {
            $label = AttendanceApprovalParser::TYPES[$type];
            $name = $label.'审批';
            // 各类型平分审批权重，先按人员批次查清单（20%），再按去重后的实际张数拉详情（80%）。
            $instances = [];
            $progress('approvals', "{$name}：正在拉取清单", 'running', $index / $typeCount);
            foreach ($batches as $batchIndex => $batch) {
                foreach ($client->listProcessInstanceIds($code, $start, $end, $batch) as $instanceId) {
                    // 同一实例可能跨批次返回。保留清单来源，详情发起人必须属于返回该单的某一批。
                    if (!isset($rows[$instanceId])) $instances[$instanceId][] = $batchIndex;
                }
                $done = $batchIndex + 1;
                $total = count($batches);
                $progress('approvals', "{$name}：拉取清单 {$done}/{$total} 批", 'running',
                    ($index + 0.2 * $done / $total) / $typeCount);
            }
            $total = count($instances);
            $done = 0;
            foreach ($instances as $instanceId => $sourceBatches) {
                $instanceId = (string) $instanceId;
                $detail = $client->getProcessInstance($instanceId);
                $done++;
                $progress('approvals', "{$name}：拉取详情 {$done}/{$total} 张", 'running',
                    ($index + 0.2 + 0.8 * $done / $total) / $typeCount);
                $user = (string) ($detail['originatorUserId'] ?? '');
                if (!isset($people[$user]) || ($detail['status'] ?? '') !== 'COMPLETED') continue;
                if (!array_filter($sourceBatches, static fn ($i) => in_array($user, $batches[$i], true))) continue;
                $row = AttendanceApprovalParser::parse($type, $code, $instanceId, $detail, $people[$user]);
                if (!$row['start_time'] || !$row['end_time'] || $row['end_time'] < $row['start_time']) {
                    $summary['warnings'][] = $label.'审批起止时间不完整，未参与考勤判定。';
                    $row['start_time'] = $row['end_time'] = null;
                }
                $rows[$instanceId] = $row;
            }
            $index++;
            if (!$total) $progress('approvals', "{$name}：无待拉取单据", 'running', $index / $typeCount);
        }
        if ($skipped) {
            $summary['warnings'][] = implode('、', $skipped).'未配置审批流程码，本次已跳过。';
            if (!$configured) {
                $summary['sources']['approvals'] = false;
                $progress('approvals', '未配置审批流程码', 'skipped');
            }
        }
        $summary['warnings'] = array_values(array_unique($summary['warnings']));

        return $rows;
    }

    private function saveApprovals(array $rows, array $directory, array &$summary): void
    {
        if (!$rows) return;
        $participants = [];
        foreach ($rows as $row) {
            foreach (DingTalkPaymentFlow::participantIds($row['payload_json']['approval_flow']) as $uid) $participants[$uid] = true;
        }
        $users = $this->bindings->staffQuery()->whereIn('b.dingtalk_userid', array_map('strval', array_keys($participants)))
            ->get(['b.dingtalk_userid', 'u.legacy_id', 'u.nickname', 'u.username'])->keyBy('dingtalk_userid');
        $existing = DB::table(self::APPROVALS)->whereIn('dingtalk_instance_id', array_keys($rows))->lockForUpdate()
            ->get()->keyBy('dingtalk_instance_id');
        $charged = DB::table(AnnualLeaveBook::LOGS)->where('source_type', 'approval')->where('change_type', 'dingtalk_leave')
            ->whereIn('source_id', $existing->pluck('id'))->sharedLock()->pluck('source_id')->flip();
        $batch = [];
        foreach ($rows as $id => $row) {
            $old = $existing->get($id);
            abort_if($old && ($old->user_legacy_id != $row['user_legacy_id'] || $old->department_legacy_id != $row['department_legacy_id']
                || $old->dingtalk_userid !== $row['dingtalk_userid'] || $old->approval_type !== $row['approval_type']),
                409, '审批实例已关联其他员工、部门或审批类型，请核对后重试。');
            // 钉钉实例号跨两本账唯一。若上游将已核销的调休改报年假，直接 upsert 会让同一张单再扣另一种假。
            if ($old && ($charged->has($old->id) || ($old->comp_deducted && $row['sub_type'] === '年假'))) {
                foreach (['sub_type', 'start_time', 'end_time', 'duration_unit', 'status', 'result'] as $field) {
                    abort_if($old->$field !== $row[$field], 409, '已核销请假审批 #'.$old->id.' 的类别、时段或状态已变化，请先核对原流水。');
                }
                abort_if((float) $old->duration_value !== (float) $row['duration_value'], 409,
                    '已核销年假审批 #'.$old->id.' 的时长已变化，请先核对原流水。');
            }
            $payload = $row['payload_json'];
            $payload['approval_flow'] = DingTalkPaymentFlow::resolve($payload['approval_flow'], $directory, $users);
            $row['payload_json'] = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $batch[] = $row + ['created_at' => now(), 'updated_at' => now(), 'synced_at' => now()];
            $summary['approval_counts'][$row['approval_type']]++;
        }
        $summary['approval_count'] = count($batch);
        // comp_deducted 由流水服务在同事务内维护；重复同步不能把已核销的标记重置为 0。
        $updates = array_diff(array_keys($batch[0]), ['dingtalk_instance_id', 'created_at']);
        foreach (array_chunk($batch, 100) as $items) DB::table(self::APPROVALS)->upsert($items, ['dingtalk_instance_id'], $updates);
    }

    /** 仅由已鉴权的排班/规则事务调用。重算不伪造打卡、不改变上次同步时间，也不重复结算。 */
    public function recalculate(int $userId, string $date, object $actor): void
    {
        $row = DB::table(self::DAILY)->where('user_legacy_id', $userId)->where('work_date', $date)->lockForUpdate()->first();
        if (!$row) return;
        $binding = DB::table('erp_dingtalk_user_bindings')->where('user_legacy_id', $userId)->sharedLock()->value('dingtalk_userid');
        $effectiveRules = [];
        $this->recalculateRow($row, $binding, $this->config->scheduleConfig(), $this->dailyWindow($row, $date, $date), $effectiveRules);
    }

    /** 钉钉规则同步只重判已有日记录。严禁在这里触发排班重结算、冲正或补休流水写入。 */
    public function recalculateRange(string $from, string $to, object $actor, ?array $departmentIds = null): int
    {
        abort_unless($this->access->canManageCompanyCalendar($actor), 403, '需要全公司考勤规则管理权限才能重算考勤。');

        return $this->recalculateExisting($from, $to, $departmentIds, false);
    }

    /** 生效和撤销对称重判。已结算值班也要换回正确的日结论，但不能借此重发补休或改写核验。 */
    public function recalculateAnnualPlan(string $from, string $to, object $actor): int
    {
        $permission = 'attendance.annual_leave.manage';
        $this->access->authorize($actor, $permission);
        abort_unless($this->access->rowScope($actor, $permission) === 'all', 403, '需要全公司年假管理权限才能重判放假统筹。');

        return $this->recalculateExisting($from, $to, null, true);
    }

    private function recalculateExisting(string $from, string $to, ?array $departmentIds, bool $annualPlan): int
    {
        if (DB::transactionLevel() === 0) throw new \LogicException('考勤重算须在同步事务内执行。');
        abort_unless($this->rules->validDate($from) && $this->rules->validDate($to) && $from <= $to
            && $to <= CarbonImmutable::parse($from)->addDays(61)->toDateString(), 422, '重算区间须为连续的 1 至 62 天。');
        $query = DB::table(self::DAILY)->whereBetween('work_date', [$from, $to]);
        if ($departmentIds !== null) $query->whereIn('department_legacy_id', $departmentIds);
        $ids = (clone $query)->distinct()->orderBy('user_legacy_id')->pluck('user_legacy_id')->all();
        if (!$ids) return 0;

        $this->ledger->lockUsers($ids);
        $bindings = DB::table('erp_dingtalk_user_bindings')->whereIn('user_legacy_id', $ids)
            ->orderBy('user_legacy_id')->sharedLock()->pluck('dingtalk_userid', 'user_legacy_id');
        $settings = $this->config->scheduleConfig();
        $effectiveRules = [];
        $plans = $this->annualPlanWindow($ids, $from, $to);
        $count = 0;
        foreach ($ids as $id) {
            $days = (clone $query)->where('user_legacy_id', $id)->orderBy('work_date')->lockForUpdate()->get();
            // 转岗前后按当日记录的部门分别取审批与生效规则，不能按当前花名册重写历史归属。
            foreach ($days->groupBy('department_legacy_id') as $dept => $records) {
                $window = $this->dailyWindow($records->first(), $from, $to, $plans[$id] ?? []);
                $effectiveRules[(int) $dept] ??= $this->rules->effectiveRuleCalendar((int) $dept,
                    CarbonImmutable::parse($from), CarbonImmutable::parse($to));
                foreach ($records as $row) {
                    if (!$annualPlan && $window['schedules']->get($row->work_date)?->contains('comp_settled', true)) continue;
                    $this->recalculateRow($row, $bindings->get($id), $settings, $window, $effectiveRules, $annualPlan);
                    $count++;
                }
            }
        }

        return $count;
    }

    private function recalculateRow(object $row, ?string $binding, array $settings, array $window, array &$effectiveRules,
        bool $annualPlan = false): void
    {
        $record = $this->daily($row, $row->work_date, json_decode($row->punches_json ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            json_decode($row->raw_snapshot_json ?? '{}', true, flags: JSON_THROW_ON_ERROR), $settings, $window, $effectiveRules, $binding);
        if ($annualPlan) {
            // 区间重判只允许保存结论及其排班依据。不能因补登假期重写原打卡、钉钉实绩或人工核验时间。
            $record = array_intersect_key($record, array_flip([
                'day_type', 'season_code', 'base_work_start', 'base_work_end', 'effective_work_start', 'effective_work_end',
                'duty_role', 'duty_schedule_id', 'duty_rule_id', 'duty_rule_version',
                'status', 'status_label', 'exempt_reason', 'raw_snapshot_json',
            ]));
        }
        DB::table(self::DAILY)->where('id', $row->id)->update($record + ['updated_at' => now()]);
    }

    /** 整个同步或重判区间只查一次生效批次。只使用该员工的冻结明细，不能按现部门或现周休追溯扣假。 */
    private function annualPlanWindow(array $ids, string $from, string $to): array
    {
        $rows = DB::table('erp_attendance_annual_leave_plans as p')
            ->join('erp_attendance_annual_leave_plan_items as i', 'i.plan_id', '=', 'p.id')
            ->where('p.status', 'committed')->where('p.start_date', '<=', $to)->where('p.end_date', '>=', $from)
            ->whereIn('i.user_legacy_id', $ids)
            ->select(['p.id', 'p.business_version', 'p.name', 'p.start_date', 'p.end_date', 'p.day_modes_json',
                'i.user_legacy_id', 'i.under_one_year_action', 'i.manual_deduct_days'])
            ->selectRaw("JSON_EXTRACT(p.summary_json, CONCAT('$.exempt_dates.\"', i.user_legacy_id, '\"')) AS exempt_dates")
            ->get();
        $plans = $modes = [];
        foreach ($rows as $row) {
            $modes[$row->id] ??= json_decode($row->day_modes_json, true, flags: JSON_THROW_ON_ERROR);
            $exempt = json_decode($row->exempt_dates ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $last = min($to, $row->end_date);
            for ($day = CarbonImmutable::parse(max($from, $row->start_date)); $day->toDateString() <= $last; $day = $day->addDay()) {
                $date = $day->toDateString();
                // 法定假和周日没有自选模式，仍属于通知区间，需要识别当日主副值。
                $plans[$row->user_legacy_id][$date] = [
                    'plan_id' => $row->id, 'business_version' => $row->business_version, 'name' => $row->name,
                    'mode' => $modes[$row->id][$date] ?? null, 'under_one_year_action' => $row->under_one_year_action,
                    'exempt' => in_array($date, $exempt, true),
                    'manual_waiver' => $row->manual_deduct_days !== null && (float) $row->manual_deduct_days === 0.0,
                ];
            }
        }

        return $plans;
    }

    private function dailyWindow(object $staff, string $from, string $to, ?array $plans = null): array
    {
        $id = (int) $staff->user_legacy_id;
        $plans ??= $this->annualPlanWindow([$id], $from, $to)[$id] ?? [];
        $schedules = DB::table('erp_attendance_duty_schedules as s')
            ->leftJoin('erp_attendance_duty_rules as r', 'r.id', '=', 's.rule_id')
            ->where('s.user_legacy_id', $id)->whereBetween('s.duty_date', [$from, $to])
            ->orderByRaw("CASE WHEN s.duty_role IN ('primary','secondary') THEN 0 ELSE 1 END")->orderBy('s.id')
            ->get(['s.*', 'r.version_no', 'r.rule_json'])->groupBy('duty_date');
        // 取实际补休日流水。被换班冲正的原排班已退出排班表，不能继续免卡；顺延跨月、跨节假日同样有效。
        $morning = DB::table('erp_attendance_comp_leave_logs as l')
            ->join('erp_attendance_duty_schedules as s', 's.id', '=', 'l.source_id')
            ->leftJoin('erp_attendance_duty_rules as r', 'r.id', '=', 'l.rule_id')
            ->where('l.user_legacy_id', $id)->where('s.user_legacy_id', $id)->whereBetween('l.work_date', [$from, $to])
            ->where('l.change_type', 'next_morning_use')->where('l.source_type', 'schedule')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('erp_attendance_comp_leave_logs as undo')
                ->whereRaw("undo.source_key = CONCAT('reversal:', l.id, ':next_morning_use')"))
            ->orderBy('l.id')->get(['l.work_date', 'l.source_id', 'l.rule_id', 'l.change_days', 's.duty_role', 'r.version_no'])
            ->keyBy('work_date');
        $approved = [];
        $rows = DB::table(self::APPROVALS)->where('user_legacy_id', $id)
            ->where('department_legacy_id', $staff->department_legacy_id)
            ->where('status', 'COMPLETED')->where('result', 'agree')
            ->where('start_time', '<=', $to.' 23:59:59')->where('end_time', '>=', $from.' 00:00:00')
            ->orderBy('start_time')->orderBy('id')->get();
        foreach ($rows as $row) {
            $first = max($from, substr($row->start_time, 0, 10));
            $last = CarbonImmutable::parse($row->end_time);
            if ($row->end_time > $row->start_time) $last = $last->subSecond();
            $end = min($to, $last->toDateString());
            for ($day = CarbonImmutable::parse($first); $day->toDateString() <= $end; $day = $day->addDay()) {
                $approved[$day->toDateString()][] = $row;
            }
        }

        return compact('schedules', 'morning', 'approved', 'plans');
    }

    private function daily(object $staff, string $date, array $punches, array $raw, array $settings, array $window,
        array &$effectiveRules, ?string $binding): array
    {
        $schedules = $window['schedules']->get($date)?->all() ?? [];
        $duty = $schedules[0] ?? null;
        $department = (int) ($duty->department_legacy_id ?? $staff->department_legacy_id);
        // 已结算排班绑定源规则。原来没有启用规则同样是有效快照，不能在下轮同步改用后来补录的版本。
        if ($duty?->comp_settled) {
            $rule = ['id' => $duty->rule_id, 'version_no' => $duty->version_no ?? 0,
                'rule_json' => json_decode($duty->rule_json ?? '{}', true, flags: JSON_THROW_ON_ERROR)];
        } else {
            $rule = $effectiveRules[$department][$date] ??= $this->rules->getEffectiveRule($department, $date);
        }

        // 换班会产生新主键。仅同一已结算排班沿用原作息，防止同步时与已入账的补休依据不一致。
        $season = $duty?->comp_settled && ($raw['schedule']['settled_duty_id'] ?? null) === $duty->id
            ? $raw['schedule'] : $this->config->seasonForDate($date, $settings);
        // 历史日记录的钉钉账号和当前有效绑定必须同时与画像匹配，解绑或换绑后都不能串用。
        $profile = $binding !== null && $binding === ($staff->dingtalk_userid ?? null)
            ? $this->profiles->forUser((int) $staff->user_legacy_id, $binding) : null;
        return $this->evaluator->evaluate($date, $season, $rule,
            $schedules, $window['morning']->get($date), $punches, $raw, $window['approved'][$date] ?? [], $profile,
            $window['plans'][$date] ?? null);
    }
}
