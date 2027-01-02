<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\AuthContextService;
use App\Services\Erp\DingTalk\{DingTalkClient, DingTalkConfigService};
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, Validator};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class DingTalkRuleSyncService
{
    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly AuthContextService $auth,
        private readonly DingTalkClient $client,
        private readonly DingTalkConfigService $config,
        private readonly DingTalkAttendanceGroupParser $parser,
        private readonly DingTalkAttendanceProfileService $profiles,
        private readonly AttendanceRuleService $rules,
        private readonly AttendanceLedgerService $ledger,
        private readonly AttendanceSyncAndEvaluateService $daily,
    ) {}

    private function authorize(object $actor): array
    {
        abort_unless($this->access->canManageCompanyCalendar($actor), 403, '需要全公司考勤规则管理权限才能同步钉钉考勤规则。');
        $version = $this->config->activeDomainVersions(['calendar']);
        abort_if($version === null, 422, '请先启用钉钉企业应用。');

        return $version;
    }

    public function preview(object $actor): array
    {
        return $this->plan($this->authorize($actor))['preview'];
    }

    private function people(): array
    {
        return $this->access->directory()->whereNotNull('dingtalk_userid')->orderBy('user_legacy_id')
            ->get(['user_legacy_id', 'user_name', 'department_legacy_id', 'department_name', 'dingtalk_userid'])->all();
    }

    private function members(DingTalkClient $client, array $group): array
    {
        try {
            return $client->listAttendanceGroupMembers($group['group_id']);
        } catch (HttpExceptionInterface $e) {
            if (!in_array($e->getStatusCode(), [403, 502], true) || !$group['owner_user_id']) throw $e;

            return $client->listAttendanceGroupMembers($group['group_id'], $group['owner_user_id']);
        }
    }

    private function fetchProfiles(DingTalkClient $client, array $people): array
    {
        $groups = $participating = $excluded = $departmentGroups = $warnings = [];
        $complete = true;
        foreach ($client->listAttendanceGroups() as $group) {
            $id = $group['group_id'];
            $groups[$id] = $this->parser->parse($group) + ['checked_count' => 0, 'exempt_count' => 0];
            if ($group['member_count'] === 0 || !$complete) continue;
            try {
                $members = $this->members($client, $group);
            } catch (HttpExceptionInterface $e) {
                if (!in_array($e->getStatusCode(), [403, 502], true)) throw $e;
                // 任一组读取失败后，已读组的排除名单也无法证明全局豁免。整批改用逐人确认。
                $complete = false;
                $warnings[] = '钉钉考勤组成员接口暂不可用，已改为逐人核对考勤组。';
                continue;
            }
            foreach ($members as $member) {
                if ($member['type'] !== '0') {
                    if ($member['atc_flag'] === '0') $departmentGroups[$id] = true;
                    continue;
                }
                $uid = $member['member_id'];
                if ($member['atc_flag'] === '0') $participating[$uid][$id] = true;
                else $excluded[$uid][$id] = true;
            }
        }
        ksort($groups);
        $users = [];
        foreach ($people as $person) {
            $uid = $person->dingtalk_userid;
            $matches = $participating[$uid] ?? [];
            $skip = $excluded[$uid] ?? [];
            $source = null;
            if ($complete && count($matches) === 1) {
                $id = array_key_first($matches);
            } elseif ($complete && !$matches && $skip && !array_diff_key($departmentGroups, $skip)) {
                // 排除名单仅对本组生效。其他组按部门纳入时仍须向钉钉核对个人归属。
                $id = null;
            } else {
                // 部门成员、未直接列名或存在多个打卡组时，以钉钉个人查询为准，网络失败不能当成免打卡。
                $id = $client->getUserAttendanceGroup($uid)['group_id'] ?? null;
            }
            if ($id) {
                abort_unless(isset($groups[$id]), 409, '钉钉考勤组发生变化，请重新拉取。');
                $groups[$id]['checked_count']++;
            } else {
                $source = $skip ? 'atc_flag' : 'no_group';
                foreach ($skip as $groupId => $_) $groups[$groupId]['exempt_count']++;
            }
            $group = $groups[$id] ?? null;
            $user = (int) $person->user_legacy_id;
            $users[$user] = [
                'user_legacy_id' => $user, 'dingtalk_userid' => $uid, 'group_id' => $id,
                'group_name' => $group['group_name'] ?? null, 'group_type' => $group['type'] ?? null,
                'is_exempt' => !$group, 'exempt_source' => $source,
                'exempt_reason' => match ($source) {
                    'atc_flag' => '钉钉考勤组设置为免打卡',
                    'no_group' => '钉钉免打卡（未纳入打卡名单）', default => null,
                },
                'rest_weekdays' => $group['rest_weekdays'] ?? null, 'rest_label' => $group['rest_label'] ?? '免打卡',
                'active_shift' => $group['active_shift'] ?? null, 'summer_shift' => $group['summer_shift'] ?? null,
                'winter_shift' => $group['winter_shift'] ?? null,
            ];
        }

        return [$groups, $users, $warnings];
    }

    private function companySchedule(array $groups, array $calendar, array &$warnings): array
    {
        $main = null;
        foreach ($groups as $group) {
            if (!$group['checked_count'] || $group['type'] !== 'FIXED' || $group['rest_weekdays'] === null) continue;
            if (!$main || ($group['member_count'] ?? $group['checked_count']) > ($main['member_count'] ?? $main['checked_count'])) {
                $main = $group;
            }
        }
        $current = Arr::only($calendar, ['schedule_mode', 'standard_work_hours', 'summer', 'winter', 'rest_policy',
            'rest_weekdays', 'alternate_base_date']) + ['rest_label' => $this->config->restPolicyLabel($calendar)];
        $proposed = $current;
        $diffs = [];
        if ($main) {
            $days = $main['rest_weekdays'];
            $proposed['rest_weekdays'] = $days;
            $proposed['rest_policy'] = match ($days) {
                [7] => 'sunday_only', [6, 7] => 'weekend', default => 'custom_weekly',
            };
            $proposed['alternate_base_date'] = null;
            $proposed['rest_label'] = $main['rest_label'];
            if ($current['rest_policy'] !== $proposed['rest_policy'] || $current['rest_weekdays'] !== $days) {
                $diffs[] = "每周休息日：{$current['rest_label']} → {$proposed['rest_label']}";
            }
            if ($main['summer_shift'] && $main['winter_shift']) {
                foreach (['summer' => '夏令时', 'winter' => '冬令时'] as $season => $name) {
                    foreach (['work_start' => '上班时间', 'work_end' => '下班时间', 'lunch_hours' => '午休时长'] as $field => $label) {
                        $before = $current[$season][$field];
                        $after = $main[$season.'_shift'][$field];
                        if ($before == $after) continue;
                        $proposed[$season][$field] = $after;
                        $unit = $field === 'lunch_hours' ? ' 小时' : '';
                        $diffs[] = "{$name}{$label}：{$before}{$unit} → {$after}{$unit}";
                    }
                }
                if ($calendar['schedule_mode'] !== 'seasonal') $warnings[] = '公司使用全年统一作息，同步冬夏时间不会切换作息模式。';
            } else {
                $warnings[] = '主考勤组未提供完整冬夏班次，保留公司原上下班时间。';
            }
        } else {
            $warnings[] = '未找到有绑定打卡人员且周休明确的固定班组，保留公司作息。';
        }

        return ['group_name' => $main['group_name'] ?? null, 'current' => $current, 'proposed' => $proposed,
            'has_changes' => (bool) $diffs, 'diffs' => $diffs];
    }

    private function department(array $staff, array $history, array $future, array $current, array $company): array
    {
        $checked = array_values(array_filter($staff, static fn ($row) => !$row['is_exempt']));
        $groupNames = array_values(array_unique(array_column($checked, 'group_name')));
        $mixed = count(array_unique(array_column($checked, 'group_id'))) > 1;
        $days = $checked[0]['rest_weekdays'] ?? null;
        $default = $this->rules->template(false)['rest_schedule'];
        $existing = $history ? reset($history) : $default;
        $target = $existing;
        $historyBefore = null;
        $futureOutOfSync = false;
        $note = '';
        if (!$checked) {
            $note = '全员免打卡，保留部门规则';
        } elseif ($days === null || array_filter($checked, static fn ($row) => $row['rest_weekdays'] !== $days)) {
            $note = '无统一固定周休，保留部门规则';
        } else {
            $inherit = $company['rest_policy'] !== 'single_double' && $days === $company['rest_weekdays'];
            $target = ['mode' => $inherit ? 'inherit_company' : 'weekly',
                'rest_weekdays' => $inherit ? [] : $days, 'alternate_base_date' => null];
            $futureOutOfSync = (bool) array_filter($future, static fn ($schedule) => $schedule != $target);
            if ($inherit && $existing != $target) $note = '恢复跟随公司';
            // 先同步今天、以后再勾选重算时，今天一致并不代表历史一致。
            // 按日期倒序找出最近一次切换为目标周休的日期，供预览和正式发布共同判断。
            foreach ($history as $date => $schedule) {
                if ($schedule != $target) break;
                $historyBefore = $date;
            }
            if ($historyBefore === array_key_last($history) && $target == $default) $historyBefore = null;
        }
        if ($mixed) $note = '该部门存在多个钉钉考勤组，同步个人规则后按各自考勤组判定。'.$note;
        $after = $this->rules->effectiveRestSummary(['rest_schedule' => $target], $company);

        return [
            'department_legacy_id' => $staff[0]['department_legacy_id'], 'department_name' => $staff[0]['department_name'],
            'bound_count' => count($staff), 'checked_count' => count($checked), 'exempt_count' => count($staff) - count($checked),
            'all_exempt' => !$checked, 'mixed' => $mixed, 'group_names' => $groupNames,
            'current_rest_schedule' => $existing,
            'current_rest_label' => $this->rules->effectiveRestSummary(['rest_schedule' => $existing], $current)['label'],
            'proposed_rest_label' => $after['label'], 'proposed_rest_schedule' => $target,
            'will_update' => $target != $existing || $futureOutOfSync, 'future_out_of_sync' => $futureOutOfSync,
            'future_only' => $futureOutOfSync && $target == $existing,
            'next_effective_from' => array_key_first($future), 'history_before' => $historyBefore, 'note' => $note,
        ];
    }

    private function dailyRange(): array
    {
        $row = DB::table('erp_attendance_daily_records')
            ->selectRaw('MIN(work_date) AS first_day, MAX(work_date) AS last_day, COUNT(*) AS total')->first();
        $start = $row->total ? max($row->first_day, CarbonImmutable::parse($row->last_day)->subDays(61)->toDateString()) : null;

        return ['from' => $row->first_day, 'to' => $row->last_day, 'total' => (int) $row->total,
            'default_from' => $start, 'default_to' => $row->last_day];
    }

    private function plan(array $version): array
    {
        $today = today(DingTalkClient::TIMEZONE)->toDateString();
        $people = $this->people();
        [$groups, $users, $warnings] = $this->fetchProfiles($this->client->forDomains($version), $people);
        $this->profiles->resetCache();
        $schedule = $this->companySchedule($groups, $this->config->scheduleConfig(), $warnings);
        $exempt = $rows = $byDept = [];
        foreach ($people as $person) {
            $profile = $users[$person->user_legacy_id];
            $row = Arr::except((array) $person, 'dingtalk_userid') + Arr::only($profile, [
                'group_id', 'group_name', 'group_type', 'is_exempt', 'exempt_reason', 'rest_label', 'rest_weekdays', 'active_shift',
            ]);
            $rows[] = $row;
            if ($row['is_exempt']) $exempt[] = Arr::only($row, ['user_legacy_id', 'user_name', 'department_name'])
                + ['reason' => $row['exempt_reason']];
            if ($person->department_legacy_id) $byDept[$person->department_legacy_id][] = $row;
        }
        ksort($byDept);
        $departments = $withoutCompany = [];
        $versions = DB::table('erp_attendance_duty_rules')->whereIn('department_legacy_id', array_keys($byDept))
            ->select(['department_legacy_id', 'version_no', 'enabled', 'effective_from'])
            ->selectRaw("JSON_EXTRACT(rule_json, '$.rest_schedule') AS rest_schedule")
            ->orderByDesc('effective_from')->orderByDesc('version_no')->get()->groupBy('department_legacy_id');
        foreach ($byDept as $id => $staff) {
            $history = $future = [];
            $extra = ['rule_expected_version' => 0];
            foreach ($versions->get($id, []) as $row) {
                $extra['rule_expected_version'] = max($extra['rule_expected_version'], (int) $row->version_no);
                if (!$row->enabled) continue;
                // 发版后同日旧版仍启用，只比较版本号最高的一条，避免下次同步重复发布。
                $rest = json_decode($row->rest_schedule ?? 'null', true, flags: JSON_THROW_ON_ERROR)
                    ?? $this->rules->template(false)['rest_schedule'];
                if ($row->effective_from > $today) {
                    $future[$row->effective_from] ??= $rest;
                } else {
                    $history[$row->effective_from] ??= $rest;
                }
            }
            ksort($future);
            $current = $schedule['current'];
            $departments[] = $this->department($staff, $history, $future, $current, $schedule['proposed']) + $extra;
            $withoutCompany[] = $this->department($staff, $history, $future, $current, $current) + $extra;
        }
        // 两种公司作息方案的待更新部门可能不同，弹窗按勾选项展示，提交后只提示实际发版的部门。
        $futureWarnings = [];
        $previewWarnings = $warnings = array_values(array_unique($warnings));
        foreach ($departments as $index => $dept) {
            $without = $withoutCompany[$index];
            if (!$dept['next_effective_from'] || (!$dept['will_update'] && !$without['will_update'])) continue;
            $message = "{$dept['department_name']}存在 {$dept['next_effective_from']} 起生效的已有规则，将同步更新其每周休息日并保留原有调休与值班配置。";
            $futureWarnings[$dept['department_legacy_id']] = $message;
            if ($schedule['has_changes'] ? $dept['will_update'] : $without['will_update']) $previewWarnings[] = $message;
        }
        $preview = [
            'company_version' => $version['calendar'], 'profiles_version' => $this->profiles->version(), 'synced_at' => $this->profiles->syncedAt(),
            'groups' => array_values($groups), 'company_schedule' => $schedule, 'departments' => $departments,
            'departments_without_company' => $withoutCompany, 'exempt_users' => $exempt, 'user_profiles' => $rows,
            'user_profiles_summary' => ['total_bound' => count($people), 'checked_count' => count($people) - count($exempt),
                'exempt_count' => count($exempt), 'distinct_groups' => count(array_filter(array_column($groups, 'checked_count')))],
            'existing_daily_range' => $this->dailyRange(), 'general_warnings' => $warnings, 'future_warnings' => $futureWarnings,
            'warnings' => $previewWarnings,
        ];
        // 预览不存草稿。确认时用实时结果比对，避免确认期间换绑、改班或部门发版后默默套用另一份方案。
        $preview['preview_token'] = hash('sha256', json_encode([$today, $version, $preview, $users], JSON_THROW_ON_ERROR));

        return compact('preview', 'groups', 'users', 'people');
    }

    private function options(array $payload): array
    {
        $fields = [
            'sync_company_schedule' => 'sometimes|boolean:strict', 'sync_department_rules' => 'sometimes|boolean:strict',
            'sync_user_profiles' => 'sometimes|boolean:strict', 'department_ids' => 'sometimes|array|list',
            'effective_from' => 'sometimes|date_format:Y-m-d',
            'recalculate_existing' => 'sometimes|boolean:strict', 'confirm_history' => 'sometimes|boolean:strict',
            'recalculate_from' => 'sometimes|date_format:Y-m-d', 'recalculate_to' => 'sometimes|date_format:Y-m-d',
            'expected_company_version' => 'sometimes|integer:strict|min:0', 'expected_profiles_version' => 'sometimes|integer:strict|min:0',
            'preview_token' => 'sometimes|string|size:64',
        ];
        abort_if(array_diff_key($payload, $fields), 422, '同步参数包含不支持的字段。');
        $fields['department_ids.*'] = 'required|integer:strict|min:1|distinct';
        $data = Validator::make($payload, $fields)->validate() + [
            'sync_company_schedule' => true, 'sync_department_rules' => true, 'sync_user_profiles' => true,
            'recalculate_existing' => false, 'confirm_history' => false,
        ];
        abort_unless($data['sync_company_schedule'] || $data['sync_department_rules'] || $data['sync_user_profiles']
            || $data['recalculate_existing'], 422, '请至少选择一项同步或重算内容。');
        $today = today(DingTalkClient::TIMEZONE)->toDateString();
        $data['effective_from'] ??= $today;
        abort_unless($this->rules->validDate($data['effective_from']), 422, '部门规则生效日期无效。');
        if ($data['recalculate_existing']) {
            $range = $this->dailyRange();
            abort_unless($range['total'], 422, '暂无已同步的考勤记录可重算。');
            $to = $data['recalculate_to'] ?? $range['to'];
            $from = $data['recalculate_from'] ?? max($range['from'], CarbonImmutable::parse($to)->subDays(61)->toDateString());
            abort_unless($this->rules->validDate($from) && $this->rules->validDate($to)
                && $range['from'] <= $from && $from <= $to && $to <= min($today, $range['to'])
                && $to <= CarbonImmutable::parse($from)->addDays(61)->toDateString(),
                422, '请在已同步的考勤范围内选择连续的 1 至 62 天。');
            $data['recalculate_from'] = $from;
            $data['recalculate_to'] = $to;
            $data['effective_from'] = min($today, $from);
            if ($data['effective_from'] < $today && !$data['confirm_history']) {
                throw new HttpResponseException(response()->json([
                    'message' => "将重算 {$from} 至 {$to} 的历史考勤，请核实结薪范围后确认。", 'requires_confirmation' => true,
                ], 409));
            }
        }

        return $data;
    }

    public function apply(array $payload, object $actor): array
    {
        $version = $this->authorize($actor);
        $data = $this->options($payload);
        abort_if(($data['expected_company_version'] ?? $version['calendar']) !== $version['calendar'], 409, '公司作息已变化，请重新拉取。');
        // 仅接收选项和版本号，远端数据始终在获得数据库写锁前重新获取。
        $plan = $this->plan($version);
        $preview = $plan['preview'];
        abort_if(isset($data['preview_token']) && $data['preview_token'] !== $preview['preview_token'],
            409, '钉钉分组、员工或 ERP 规则及考勤范围已变化，请重新拉取后核对。');
        abort_if(($data['expected_profiles_version'] ?? $preview['profiles_version']) !== $preview['profiles_version'],
            409, '个人钉钉考勤组已变化，请重新拉取。');
        $departments = $data['sync_company_schedule'] ? $preview['departments'] : $preview['departments_without_company'];
        abort_if(array_diff($data['department_ids'] ?? [], array_column($departments, 'department_legacy_id')),
            422, '所选部门不在本次同步范围内。');
        $company = $preview['company_schedule'];
        $patch = $data['sync_company_schedule'] && $company['has_changes'] ? $company['proposed'] : [];

        try {
            return DB::transaction(function () use ($data, $actor, $plan, $preview, $patch, $departments, $version) {
                $warnings = $preview['general_warnings'];
                $this->auth->clearCache();
                $saved = $this->config->persistSyncedSchedule($version, $patch, $actor,
                    function () use ($data, $patch, &$warnings) {
                        $dates = $patch ? DB::table('erp_attendance_duty_schedules')->where('duty_role', 'secondary')
                            ->distinct()->pluck('duty_date')->all() : [];
                        if ($data['recalculate_existing']) {
                            $dates = array_merge($dates, DB::table('erp_attendance_daily_records')
                                ->whereBetween('work_date', [$data['recalculate_from'], $data['recalculate_to']])
                                ->distinct()->pluck('work_date')->all());
                        }
                        $warnings = array_merge($warnings, $this->rules->guardCompanyCalendarChanges(array_unique($dates)));
                    });
                $this->rules->resetCalendarCache();
                // 解绑不依赖公司配置锁。按考勤同步相同顺序锁定员工和绑定，并重新核对整份在职花名册。
                $ids = array_keys($plan['users']);
                $this->ledger->lockUsers([...$ids, $actor->legacy_id]);
                $actor = DB::table('erp_legacy_admin_users')->where('legacy_id', $actor->legacy_id)->lockForUpdate()->first();
                $this->auth->clearCache();
                abort_unless($actor && $this->access->canManageCompanyCalendar($actor), 403, '当前账号已无全公司考勤规则管理权限。');
                $bindings = DB::table('erp_dingtalk_user_bindings')->whereIn('user_legacy_id', $ids)
                    ->orderBy('user_legacy_id')->sharedLock()->pluck('dingtalk_userid', 'user_legacy_id')->all();
                abort_if($bindings !== array_column($plan['people'], 'dingtalk_userid', 'user_legacy_id')
                    || $this->people() != $plan['people'], 409, '员工、归属部门或钉钉绑定已变更，请重新拉取。');
                $this->profiles->resetCache();
                abort_if($this->profiles->version() !== $preview['profiles_version'], 409, '个人钉钉考勤组已变化，请重新拉取。');
                if ($data['sync_user_profiles']) {
                    $this->profiles->saveProfiles($plan['groups'], $plan['users'], $actor, $preview['profiles_version']);
                }
                $updated = $data['sync_department_rules'] ? $this->publish($departments, $data, $actor) : [];
                $warnings = array_merge($warnings, array_intersect_key($preview['future_warnings'], $updated));
                $count = $data['recalculate_existing']
                    ? $this->daily->recalculateRange($data['recalculate_from'], $data['recalculate_to'], $actor) : 0;
                $result = [
                    'company_updated' => $saved['updated'], 'company_version' => $saved['calendar_version'],
                    'departments_updated' => count($updated), 'profiles_updated' => $data['sync_user_profiles'] ? count($ids) : 0,
                    'exempt_count' => count($preview['exempt_users']), 'recalculated_count' => $count,
                    'warnings' => array_values(array_unique($warnings)),
                ];
                $this->access->log($actor, 'sync_dingtalk_rules', $saved['service_id'], $result + [
                    'options' => Arr::except($data, 'preview_token'), 'department_versions' => $updated,
                    'before' => $saved['before'], 'after' => $saved['after'],
                ]);

                return $result;
            }, 3);
        } catch (QueryException) {
            // 查询异常可能附带整份账号映射和考勤快照，不能将原始 SQL 发送到客户端。
            abort(500, '保存钉钉考勤规则失败，本次操作已回滚，请重新拉取后再试。');
        } finally {
            $this->profiles->resetCache();
            $this->rules->resetCalendarCache();
        }
    }

    private function publish(array $departments, array $data, object $actor): array
    {
        $updated = [];
        foreach ($departments as $dept) {
            $id = $dept['department_legacy_id'];
            $from = $data['effective_from'];
            if (!$dept['will_update'] && (!$dept['history_before'] || $from >= $dept['history_before'])) continue;
            if (isset($data['department_ids']) && !in_array($id, $data['department_ids'], true)) continue;
            // 先取齐历史和未来生效日，再按日读取各自的有效版本，避免跨区间串用调休、值班和补休配置。
            $dates = DB::table('erp_attendance_duty_rules')->where('department_legacy_id', $id)
                ->where('enabled', true)->where('effective_from', '>', $from)
                ->distinct()->orderBy('effective_from')->pluck('effective_from')->all();
            $version = $dept['rule_expected_version'];
            foreach ([$from, ...$dates] as $date) {
                $effective = $this->rules->getEffectiveRule($id, $date);
                $rule = $effective['is_default_standard'] ? $this->rules->template(false) : $effective['rule_json'];
                if ($rule['rest_schedule'] == $dept['proposed_rest_schedule']) continue;
                $rule['rest_schedule'] = $dept['proposed_rest_schedule'];
                // 统一在最后重算日记录，不能触发常规发布中的补休冲正或改动已结算排班。
                $saved = $this->rules->saveRuleVersion($id, [
                    'expected_version' => $version, 'effective_from' => $date, 'rule_json' => $rule,
                    'recalculate_existing' => false, 'change_summary' => '同步钉钉考勤组周休：'.$dept['proposed_rest_label'],
                ], $actor);
                $version = $saved['expected_version'];
                $updated[$id][] = $version;
            }
        }

        return $updated;
    }
}
