<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use App\Services\Erp\DingTalk\DingTalkConfigService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class AnnualLeavePlanService
{
    private const PLANS = 'erp_attendance_annual_leave_plans';
    private const ITEMS = 'erp_attendance_annual_leave_plan_items';
    private const VIEW = 'attendance.annual_leave.view';
    private const MANAGE = 'attendance.annual_leave.manage';
    private const OVERRIDE_FIELDS = ['manual_deduct_days', 'under_one_year_action', 'remark'];

    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly AnnualLeaveRuleService $rules,
        private readonly AnnualLeaveService $annual,
        private readonly AnnualLeavePlanCalculator $calculator,
        private readonly AttendanceLedgerService $ledger,
        private readonly AttendanceSyncAndEvaluateService $sync,
        private readonly DingTalkConfigService $config,
    ) {}

    public function listPlans(array $input, object $actor): array
    {
        $this->access->authorize($actor, self::VIEW);
        $data = Validator::make($input, [
            'year' => 'nullable|integer|between:1901,2099', 'status' => 'nullable|in:draft,committed',
            'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100',
        ])->validate();
        $page = DB::table(self::PLANS)
            ->when($data['year'] ?? null, fn (Builder $q, $year) => $q->where('leave_year', $year))
            ->when($data['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->orderByDesc('start_date')->orderByDesc('id')->paginate($data['per_page'] ?? 10, [
                'id', 'name', 'leave_year', 'start_date', 'end_date', 'status', 'respect_personal_rest_days',
                'business_version', 'created_at', 'committed_at', 'reverted_at', 'updated_at',
            ], 'page', $data['page'] ?? 1);

        return ['items' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(),
            'per_page' => $page->perPage()];
    }

    public function showPlan(int $planId, ?int $departmentLegacyId, object $actor): array
    {
        $this->access->authorize($actor, self::VIEW, $departmentLegacyId);

        // 读取主表和逐人明细必须属于同一快照，避免恰好碰到撤销时混用两个版本。
        return DB::transaction(function () use ($planId, $departmentLegacyId, $actor) {
            $plan = $this->plan($planId);
            if ($plan->status === 'committed') {
                // 冻结人员按当时的部门授权，不能用今天的部门重建历史名单。
                $saved = $this->access->scope($this->items($planId), $actor, $departmentLegacyId, self::VIEW)
                    ->orderBy('user_legacy_id')->get();
                $items = [];
                foreach ($saved as $item) {
                    $item->duty_dates_json = json_decode($item->duty_dates_json ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                    foreach ($item as $field => $value) {
                        if ($value !== null && ($field === 'work_years' || str_ends_with($field, '_days'))) $item->{$field} = (float) $value;
                    }
                    $item->is_overdraft = (bool) $item->is_overdraft;
                    $items[$item->user_legacy_id] = (array) $item;
                }
                $days = $this->calculator->days($plan, array_keys($items));
                $rules = json_decode($plan->rule_snapshot_json, true, flags: JSON_THROW_ON_ERROR);
                $detail = $this->metadata($plan);
            } else {
                $staff = $this->access->annualStaff($actor, $departmentLegacyId)->orderBy('user_legacy_id')->get();
                $ids = $staff->pluck('user_legacy_id')->all();
                $days = $this->calculator->days($plan, $ids);
                $rules = $this->rules->current();
                $detail = $this->calculator->calculate($plan, $staff, $days, $rules, $this->overrides($plan, $ids));
                $items = $detail['items'];
            }
            // summary_json 内部包含全员免扣日和人工调整标记，只从当前有权查看的行生成外部汇总。
            $missing = array_fill_keys($detail['missing_social_ids'] ?? [], true);
            foreach ($items as $uid => $row) {
                $items[$uid]['exempt_dates'] = $detail['exempt_dates'][$uid] ?? [];
                $items[$uid]['social_missing'] = isset($missing[$uid]);
                $items[$uid]['social_label'] = isset($missing[$uid]) ? '待补社保' : null;
            }
            $header = Arr::except((array) $plan, ['day_modes_json', 'summary_json', 'rule_snapshot_json']);
            $header['day_modes'] = json_decode($plan->day_modes_json, true, flags: JSON_THROW_ON_ERROR);

            return ['plan' => $header, 'days' => $days, 'items' => array_values($items),
                'summary' => $this->totals($items), 'rules' => $rules];
        });
    }

    public function createPlan(array $payload, object $actor): array
    {
        return $this->saveDraft(null, $payload, $actor);
    }

    public function updatePlan(int $planId, array $payload, object $actor): array
    {
        return $this->saveDraft($planId, $payload, $actor);
    }

    private function saveDraft(?int $planId, array $payload, object $actor): array
    {
        $this->rules->authorizeCompany($actor);
        $data = Validator::make($payload, [
            'name' => 'required|string|max:120', 'leave_year' => 'integer|between:1901,2099',
            'start_date' => 'required|date_format:Y-m-d', 'end_date' => 'required|date_format:Y-m-d',
            'respect_personal_rest_days' => 'boolean', 'day_modes' => 'array|max:45',
            'day_modes.*' => 'required|string|in:annual,makeup_offset,welfare',
            'expected_version' => 'integer|min:1',
        ] + $this->overrideRules())->validate();
        $modes = $this->calculator->dayModes($data['start_date'], $data['end_date'], $data['day_modes'] ?? []);
        $startYear = (int) substr($data['start_date'], 0, 4);
        $endYear = (int) substr($data['end_date'], 0, 4);
        abort_if($startYear !== $endYear && !isset($data['leave_year']), 422, '跨年统筹请明确选择扣减年度。');
        abort_if(isset($data['leave_year']) && !in_array((int) $data['leave_year'], [$startYear, $endYear], true),
            422, '扣减年度须在放假起止日期范围内。');

        return DB::transaction(function () use ($planId, $data, $modes, $actor) {
            $expected = isset($data['expected_version']) ? (int) $data['expected_version'] : null;
            $old = $planId === null ? null : $this->plan($planId, 'draft', $expected);
            $this->checkOverlap($data['start_date'], $data['end_date'], $planId);
            $operator = $this->access->actor($actor);
            $version = (int) ($old->business_version ?? 0) + 1;
            $values = [
                'name' => trim($data['name']), 'start_date' => $data['start_date'], 'end_date' => $data['end_date'],
                'leave_year' => (int) ($data['leave_year'] ?? substr($data['start_date'], 0, 4)),
                'respect_personal_rest_days' => $data['respect_personal_rest_days'] ?? $old->respect_personal_rest_days
                    ?? $this->rules->current()['respect_personal_rest_days'],
                'day_modes_json' => $this->json((object) $modes), 'business_version' => $version, 'updated_at' => now(),
            ];
            if ($old) {
                DB::table(self::PLANS)->where('id', $planId)->update($values);
            } else {
                $planId = DB::table(self::PLANS)->insertGetId($values + [
                    'created_at' => now(), 'created_by' => $operator['id'], 'created_by_name' => $operator['name'],
                ]);
            }
            if (!empty($data['overrides'])) {
                $this->persistOverrides($this->plan($planId, 'draft'), $data['overrides'], $actor);
            }
            $this->access->log($actor, $old ? 'annual_plan_update' : 'annual_plan_create', $planId, $values + [
                'overrides' => $data['overrides'] ?? [],
            ]);

            return ['id' => $planId, 'status' => 'draft', 'business_version' => $version];
        }, 3);
    }

    public function deleteDraftPlan(int $planId, object $actor): array
    {
        $this->rules->authorizeCompany($actor);

        return DB::transaction(function () use ($planId, $actor) {
            $plan = $this->plan($planId, 'draft');
            $this->items($planId)->delete();
            DB::table(self::PLANS)->where('id', $planId)->delete();
            // 已经撤销的批次也只删草稿与明细，原始账本及冲正记录保留。
            $this->access->log($actor, 'annual_plan_delete', $planId, (array) $plan);

            return ['id' => $planId, 'deleted' => true];
        });
    }

    public function saveItemOverride(int $planId, int $userLegacyId, array $payload, object $actor): array
    {
        $this->access->authorize($actor, self::MANAGE);
        $changes = Arr::only($payload, self::OVERRIDE_FIELDS);
        abort_unless($changes, 422, '请填写调整天数、处理方式或备注。');
        $data = Validator::make([
            'overrides' => [['user_legacy_id' => $userLegacyId] + $changes],
            'expected_version' => $payload['expected_version'] ?? null,
        ], ['expected_version' => 'nullable|integer|min:1'] + $this->overrideRules())->validate();

        return DB::transaction(function () use ($planId, $userLegacyId, $actor, $data) {
            $expected = isset($data['expected_version']) ? (int) $data['expected_version'] : null;
            $plan = $this->plan($planId, 'draft', $expected);
            $this->persistOverrides($plan, $data['overrides'], $actor);
            $version = (int) $plan->business_version + 1;
            DB::table(self::PLANS)->where('id', $planId)->update(['business_version' => $version, 'updated_at' => now()]);
            $this->access->log($actor, 'annual_plan_override', $planId, ['business_version' => $version] + $data['overrides'][0]);

            return ['id' => $planId, 'user_legacy_id' => $userLegacyId, 'business_version' => $version];
        }, 3);
    }

    private function overrideRules(): array
    {
        return [
            'overrides' => 'array|list',
            'overrides.*' => 'array:user_legacy_id,manual_deduct_days,under_one_year_action,remark',
            'overrides.*.user_legacy_id' => 'required|integer|min:1|distinct',
            'overrides.*.manual_deduct_days' => 'nullable|numeric|between:0,45|decimal:0,2',
            'overrides.*.under_one_year_action' => 'nullable|in:deduct_annual,personal_leave,no_leave,waive',
            'overrides.*.remark' => 'nullable|string|max:300',
        ];
    }

    private function persistOverrides(object $plan, array $changes, object $actor): void
    {
        $ids = array_map('intval', array_column($changes, 'user_legacy_id'));
        $this->ledger->lockUsers($ids);
        $staff = $this->access->annualStaff($actor, null, self::MANAGE)->whereIn('user_legacy_id', $ids)
            ->get()->keyBy('user_legacy_id');
        abort_if($staff->count() !== count($ids), 403, '调整名单含无权管理或已不在职的员工。');
        $overrides = $this->overrides($plan, $ids);
        $actions = array_fill_keys($this->metadata($plan)['action_override_ids'] ?? [], true);
        $rows = [];
        foreach ($changes as $change) {
            $uid = (int) $change['user_legacy_id'];
            $person = $staff[$uid];
            $override = Arr::only($change, self::OVERRIDE_FIELDS) + ($overrides[$uid] ?? []);
            if (isset($override['under_one_year_action'])) $actions[$uid] = true;
            else unset($actions[$uid]);
            $rows[] = [
                'plan_id' => $plan->id, 'user_legacy_id' => $uid, 'user_name' => $person->user_name,
                'department_legacy_id' => $person->department_legacy_id, 'department_name' => $person->department_name,
                'manual_deduct_days' => $override['manual_deduct_days'] ?? null,
                'under_one_year_action' => $override['under_one_year_action'] ?? 'deduct_annual',
                'remark' => $override['remark'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table(self::ITEMS)->upsert($chunk, ['plan_id', 'user_legacy_id'],
                ['user_name', 'department_legacy_id', 'department_name', ...self::OVERRIDE_FIELDS, 'updated_at']);
        }
        // 明细字段非空，缺省值与人工选择「扣年假」字面相同。单独记录显式选择者，
        // 以免只改了备注或撤销重算后，把上次自动判断当成人工指令，掩盖规则和工龄变化。
        DB::table(self::PLANS)->where('id', $plan->id)->update([
            'summary_json' => $this->json(['action_override_ids' => array_keys($actions)]),
        ]);
    }

    private function overrides(object $plan, array $ids): array
    {
        $actions = array_fill_keys($this->metadata($plan)['action_override_ids'] ?? [], true);
        $overrides = [];
        foreach ($this->items($plan->id)->whereIn('user_legacy_id', $ids)->get() as $row) {
            $uid = (int) $row->user_legacy_id;
            $overrides[$uid] = Arr::only((array) $row, self::OVERRIDE_FIELDS);
            if (!isset($actions[$uid])) unset($overrides[$uid]['under_one_year_action']);
        }

        return $overrides;
    }

    public function commitPlan(int $planId, array $payload, object $actor): array
    {
        $this->rules->authorizeCompany($actor);
        $version = $this->expectedVersion($payload);
        // 先在事务外取锁目标。事务内等齐员工锁后再创建一致性读视图，防止等待期间刚结算的账目不可见。
        $ids = $this->access->annualStaff($actor, null, self::MANAGE)->orderBy('user_legacy_id')->pluck('user_legacy_id')->all();

        return DB::transaction(function () use ($planId, $version, $actor, $ids) {
            $plan = $this->plan($planId, 'draft', $version);
            $this->config->lockCompanyCalendarForReading();
            $this->ledger->lockUsers($ids);
            $this->checkOverlap($plan->start_date, $plan->end_date, $planId);
            $rules = $this->rules->current(true);
            $this->rules->authorizeCompany($actor);
            $staff = $this->access->annualStaff($actor, null, self::MANAGE)->orderBy('user_legacy_id')->get();
            abort_if($staff->pluck('user_legacy_id')->all() !== $ids, 409, '员工名单已变化，请重新核对统筹。');
            $days = $this->calculator->days($plan, $ids, true);
            $overrides = $this->overrides($plan, $ids);
            $result = $this->calculator->calculate($plan, $staff, $days, $rules, $overrides, true);
            $items = $result['items'];
            abort_unless($items, 422, '放假期间没有可核算的在职员工。');
            // 社保待补只可按零试算，不能将未知工龄当成已核实的不足一年并自动转事假。
            $unresolved = [];
            foreach ($result['missing_social_ids'] as $uid) {
                if (!empty($result['charge_dates'][$uid]) && !isset($overrides[$uid]['under_one_year_action'])) {
                    $unresolved[] = $items[$uid]['user_name'];
                }
            }
            abort_if($unresolved, 422, '请补录社保或逐人明确放假处理方式：'.implode('、', $unresolved));
            $this->validateDeductions($items, $rules);
            $this->guardPaidLeave($plan, $items, $result['exempt_dates'], $days);

            // 当前版本下的全员明细与两个账本同事务落地。再次生效会使用新版本，旧冲正键永久保留。
            $this->items($planId)->delete();
            foreach (array_chunk($items, 200) as $chunk) {
                $rows = [];
                foreach ($chunk as $item) {
                    $item['duty_dates_json'] = $this->json($item['duty_dates_json']);
                    $rows[] = $item + ['created_at' => now(), 'updated_at' => now()];
                }
                DB::table(self::ITEMS)->insert($rows);
            }
            foreach ($items as $item) {
                if ($item['final_deduct_days'] > 0) {
                    $this->annual->postPlan((object) $item, $actor, $plan, $version, (float) $item['final_deduct_days'],
                        chargeDates: $result['charge_dates'][$item['user_legacy_id']] ?? []);
                }
                if ($item['duty_comp_credit_days'] > 0) {
                    $this->ledger->appendAnnualPlanCompCredit((object) $item, $actor, $plan, $version, (float) $item['duty_comp_credit_days']);
                }
            }
            $totals = $this->totals($items);
            $summary = $totals + ['exempt_dates' => (object) $result['exempt_dates'], 'missing_social_ids' => $result['missing_social_ids'],
                'action_override_ids' => $this->metadata($plan)['action_override_ids'] ?? []];
            $operator = $this->access->actor($actor);
            DB::table(self::PLANS)->where('id', $planId)->update([
                'business_version' => $version + 1, 'status' => 'committed', 'rule_snapshot_json' => $this->json($rules),
                'summary_json' => $this->json($summary), 'committed_at' => now(), 'committed_by' => $operator['id'],
                'committed_by_name' => $operator['name'], 'updated_at' => now(),
            ]);

            return $this->finish($planId, $actor, true, $totals);
        }, 3);
    }

    public function revertPlan(int $planId, array $payload, object $actor): array
    {
        $this->rules->authorizeCompany($actor);
        $version = $this->expectedVersion($payload);

        return DB::transaction(function () use ($planId, $version, $actor) {
            $plan = $this->plan($planId, 'committed', $version);
            $this->config->lockCompanyCalendarForReading();
            // 生效后调岗、离职者仍须冲回当时的实际收支。不能重新按花名册筛选或以现行规则估算。
            $items = $this->items($planId)->orderBy('user_legacy_id')->lockForUpdate()->get();
            $this->ledger->lockUsers($items->pluck('user_legacy_id')->all());
            $this->rules->authorizeCompany($actor);
            foreach ($items as $item) {
                if ($item->final_deduct_days > 0) {
                    $this->annual->postPlan($item, $actor, $plan, $version - 1, (float) $item->final_deduct_days, true);
                }
                if ($item->duty_comp_credit_days > 0) {
                    $this->ledger->reverseAnnualPlanCompCredit($item, $actor, $plan, $version - 1);
                }
            }
            $operator = $this->access->actor($actor);
            DB::table(self::PLANS)->where('id', $planId)->update([
                'business_version' => $version + 1, 'status' => 'draft', 'rule_snapshot_json' => null,
                'summary_json' => $this->json(['action_override_ids' => $this->metadata($plan)['action_override_ids'] ?? []]),
                'reverted_at' => now(), 'reverted_by' => $operator['id'], 'reverted_by_name' => $operator['name'], 'updated_at' => now(),
            ]);

            return $this->finish($planId, $actor, false, $this->totals($items->map(fn ($item) => (array) $item)->all()));
        }, 3);
    }

    private function finish(int $planId, object $actor, bool $committed, array $totals): array
    {
        // 先切换状态再判定，确保补休与考勤看到相同的生效区间。任一重算失败须连同账本一起回滚。
        $plan = $this->plan($planId);
        $this->ledger->reconcileAnnualPlan($plan, $actor, $committed);
        $count = $this->sync->recalculateAnnualPlan($plan->start_date, $plan->end_date, $actor);
        $result = [
            'id' => $planId, 'status' => $plan->status, 'business_version' => $plan->business_version,
            'summary' => $totals, 'recalculated_records' => $count,
        ];
        $this->access->log($actor, $committed ? 'annual_plan_commit' : 'annual_plan_revert', $planId, $result + [
            'name' => $plan->name, 'start_date' => $plan->start_date, 'end_date' => $plan->end_date,
            'day_modes' => json_decode($plan->day_modes_json, true, flags: JSON_THROW_ON_ERROR),
            'rules' => json_decode($plan->rule_snapshot_json ?? 'null', true, flags: JSON_THROW_ON_ERROR),
        ]);

        return $result;
    }

    private function validateDeductions(array $items, array $rules): void
    {
        foreach ($items as $item) {
            $name = $item['user_name'];
            $days = $item['final_deduct_days'];
            abort_if($days > $item['person_base_days'], 422, $name.' 的手工扣假不能超过本人适用的统一年假天数。');
            abort_if($days > 0 && $item['under_one_year_action'] !== 'deduct_annual', 422, $name.' 的扣假天数与处理方式冲突。');
            abort_if($item['is_overdraft'] && !$rules['allow_advance_overdraft'], 422, $name.' 年假不足，请先调整扣减或透支规则。');
        }
    }

    private function guardPaidLeave(object $plan, array $items, array $exempt, array $days): void
    {
        $charged = array_filter($items, static fn ($item) => $item['final_deduct_days'] > 0);
        if (!$charged) return;
        // 钉钉和统筹使用不同幂等键，同日已扣仍可能被重复发起。只核对真实入账审批，
        // 不把自动核销起算日前的审批当成已扣，也不自行把半天审批拆成整日金额。
        $entries = DB::table(AnnualLeaveBook::LOGS)
            ->whereIn('user_legacy_id', array_keys($charged))->where('change_type', 'dingtalk_leave')
            ->where('effective_date', '<=', $plan->end_date)
            ->where(fn (Builder $q) => $q->where('effective_date', '>=', $plan->start_date)
                ->orWhere('meta_json->end_time', '>', $plan->start_date.' 00:00:00'))
            ->lockForUpdate()->get(['source_id', 'user_legacy_id', 'effective_date', 'meta_json']);
        $annualDates = array_column(array_filter($days, static fn ($day) => $day['mode'] === 'annual'), 'date');
        foreach ($entries as $entry) {
            $uid = $entry->user_legacy_id;
            $item = $charged[$uid];
            $end = json_decode($entry->meta_json, true, flags: JSON_THROW_ON_ERROR)['end_time'] ?? null;
            $duties = array_column($item['duty_dates_json'], 'date');
            foreach (array_diff($annualDates, $duties, $exempt[$uid] ?? []) as $date) {
                if ($date < $entry->effective_date || ($date !== $entry->effective_date && $end <= $date.' 00:00:00')) continue;
                abort(422, "{$item['user_name']} {$date} 已通过钉钉审批 #{$entry->source_id} 扣除年假，请先核对该员工的统筹扣减。");
            }
        }
    }

    private function totals(array $items): array
    {
        $totals = ['staff_count' => count($items), 'overdraft_count' => count(array_filter($items, fn ($row) => $row['is_overdraft']))];
        foreach (['final_deduct_days', 'duty_annual_offset_days', 'duty_comp_credit_days', 'personal_leave_days'] as $field) {
            $totals[$field] = round(array_sum(array_column($items, $field)), 2);
        }

        return $totals;
    }

    private function plan(int $id, ?string $status = null, ?int $expected = null): object
    {
        $plan = DB::table(self::PLANS)->where('id', $id)->when($status, fn (Builder $q) => $q->lockForUpdate())->first();
        abort_unless($plan, 404, '放假统筹不存在。');
        if ($status !== null) abort_if($plan->status !== $status, 409, '当前放假统筹状态不允许此操作。');
        if ($expected !== null) abort_if((int) $plan->business_version !== $expected, 409, '放假统筹已变更，请刷新后重试。');

        return $plan;
    }

    private function checkOverlap(string $start, string $end, ?int $except): void
    {
        // 锁定读与员工锁共同防止两个重叠草稿同时生效。跨年计划也只按日期求交集，不能按账年筛掉。
        $other = DB::table(self::PLANS)->where('status', 'committed')->where('start_date', '<=', $end)
            ->where('end_date', '>=', $start)->when($except, fn (Builder $q) => $q->where('id', '<>', $except))
            ->lockForUpdate()->first();
        if ($other) abort(422, "与已生效的放假统筹「{$other->name}」重叠（{$other->start_date} 至 {$other->end_date}）。");
    }

    private function expectedVersion(array $payload): int
    {
        $data = Validator::make($payload, ['expected_version' => 'required|integer|min:1'])->validate();
        return (int) $data['expected_version'];
    }

    private function items(int $planId): Builder
    {
        return DB::table(self::ITEMS)->where('plan_id', $planId);
    }

    private function metadata(object $plan): array
    {
        return json_decode($plan->summary_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
    }

    private function json(array|object $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
