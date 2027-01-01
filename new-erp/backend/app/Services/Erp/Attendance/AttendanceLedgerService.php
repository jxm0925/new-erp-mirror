<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** 调用方在同一事务内先锁员工，再锁排班/审批。没有流水的员工也有可锁的稳定主记录。 */
final class AttendanceLedgerService
{
    private const LOGS = 'erp_attendance_comp_leave_logs';
    private const SCHEDULES = 'erp_attendance_duty_schedules';

    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly AttendanceRuleService $rules,
    ) {}

    public function lockUsers(array $ids): void
    {
        DB::table('erp_legacy_admin_users')->whereIn('legacy_id', array_unique($ids))
            ->orderBy('legacy_id')->lockForUpdate()->pluck('legacy_id');
    }

    /** 同步入口。只回看尚未结算或尚未核销的来源，长假顺延不能依赖“昨天”或固定七天窗口。 */
    public function settleDay(object $staff, string $date, object $actor): void
    {
        $today = now()->toDateString();
        $user = (int) $staff->user_legacy_id;
        $pending = DB::table(self::SCHEDULES.' as s')->leftJoin('erp_attendance_duty_rules as r', 'r.id', '=', 's.rule_id')
            ->leftJoin('erp_attendance_daily_records as d', fn ($join) => $join
                ->on('d.user_legacy_id', '=', 's.user_legacy_id')->on('d.work_date', '=', 's.duty_date'))
            ->where('s.user_legacy_id', $user)->where('s.duty_date', '<=', $date)
            ->where(function ($q) {
                $q->where('comp_settled', false)->orWhere(function ($q) {
                    $q->whereIn('s.duty_role', ['primary', 'secondary'])->where('computed_comp_days', '>', 0)
                        ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(r.rule_json, CONCAT('$.workday_', s.duty_role, '.comp_mode'))) = 'next_morning'")
                        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from(self::LOGS.' as used')
                            ->whereColumn('used.user_legacy_id', 's.user_legacy_id')
                            ->where('used.change_type', 'next_morning_use')->whereColumn('used.source_id', 's.id')
                            ->whereNotExists(fn ($undo) => $undo->selectRaw('1')->from(self::LOGS.' as undo')
                                ->whereRaw("undo.source_key = CONCAT('reversal:', used.id, ':next_morning_use')")));
                });
            })->orderBy('s.duty_date')->orderBy('s.comp_settled')
            ->select(['s.id', 's.duty_date', 's.duty_role', 's.comp_settled', 'r.rule_json', 'd.day_type', 'd.duty_schedule_id'])
            ->selectRaw("JSON_EXTRACT(d.raw_snapshot_json, '$.schedule') AS schedule_snapshot")->get();
        foreach ($pending->unique('duty_date') as $item) {
            $snapshot = null;
            if ($item->comp_settled) {
                // 已结算来源只补核销，换排休制度不能把原休息日值班改判为工作日值班。
                if ($item->duty_schedule_id === $item->id && $item->day_type !== 'workday') continue;
                $saved = json_decode($item->schedule_snapshot ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                if (($saved['settled_duty_id'] ?? $item->duty_schedule_id) === $item->id) $snapshot = $saved;
                // 已冻结的目标日可能来自更晚生效的部门调休，不能再用来源版本判断次日是否上班。
                if ($snapshot !== null && array_key_exists('next_morning_date', $snapshot)) {
                    if ($snapshot['next_morning_date'] === null || $snapshot['next_morning_date'] > $today) continue;
                    $this->settleGroup($staff, $item->duty_date, $actor, true, $snapshot);
                    continue;
                }
                $json = json_decode($item->rule_json, true, flags: JSON_THROW_ON_ERROR);
                if ($this->rules->dayType($item->duty_date, $json, $snapshot) !== 'workday') continue;
                if (($json['workday_'.$item->duty_role]['next_day_rest_policy'] ?? 'defer_next_workday') === 'to_ledger'
                    && $this->rules->dayType(CarbonImmutable::parse($item->duty_date)->addDay()->toDateString(), $json, $snapshot) !== 'workday') continue;
            }
            $this->settleGroup($staff, $item->duty_date, $actor, true, $snapshot);
        }
        if ($date === $today || $pending->isNotEmpty()) $this->expire($staff, $actor);
    }

    /** 借调按活动部门的额度和撞期策略，常规值班仍按主副值所在部门的作息。 */
    public function allocationRule(iterable $rows, array $terms): array
    {
        $regular = $promo = null;
        foreach ($rows as $row) {
            $rule = $terms[$row->department_legacy_id]['rule_json'];
            if (str_starts_with($row->duty_role, 'promo_')) {
                abort_if($promo !== null, 409, '该员工当天已有大促排班，请核对后调整。');
                $promo = $rule['promo'] ?? ['overlap_policy' => 'max'];
            } else {
                $regular = $rule;
            }
        }
        $calendar = $regular ?? [];
        if ($promo !== null) $calendar['promo'] = $promo;

        return $calendar;
    }

    /** 按人日合并，只更新派生结算字段，不改借调双方的人员和排班设置。 */
    public function settleGroup(object $staff, string $date, object $actor, bool $syncOnly = false, ?array $snapshot = null): array
    {
        $rows = DB::table(self::SCHEDULES)->where('duty_date', $date)
            ->where('user_legacy_id', $staff->user_legacy_id)->orderBy('id')->lockForUpdate()->get();
        if ($rows->isEmpty()) return [];
        $today = now()->toDateString();
        $terms = $dates = [];
        // 仅接管冻结明细中的统一年假日。先移除主副值再算大促撞期，否则 max 策略可能吞掉独立的大促收入。
        $regular = $rows->whereIn('duty_role', ['primary', 'secondary']);
        if ($regular->isNotEmpty() && $this->annualDutyDay((int) $staff->user_legacy_id, $date)) {
            foreach ($regular as $duty) {
                if ($duty->comp_settled && (float) $duty->computed_comp_days > 0) {
                    abort(409, $staff->user_name.' '.$date.' 已结算普通值班补休，请先核对原流水，避免重复发放。');
                }
                if (!$duty->comp_settled) {
                    $rule = $this->rules->getEffectiveRule((int) $duty->department_legacy_id, $date);
                    DB::table(self::SCHEDULES)->where('id', $duty->id)->update([
                        'computed_comp_days' => 0, 'rule_id' => $rule['id'], 'comp_settled' => 1,
                        'comp_settled_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            $rows = $rows->whereNotIn('duty_role', ['primary', 'secondary']);
            if ($rows->isEmpty()) return [];
        }
        foreach ($rows as $row) {
            $dept = $row->department_legacy_id;
            if (!isset($terms[$dept])) {
                if ($row->comp_settled) {
                    // 未经历史重算确认时沿用结算快照，即使新版本回填了更早的生效日。
                    $json = $row->rule_id ? DB::table('erp_attendance_duty_rules')->where('id', $row->rule_id)->value('rule_json') : null;
                    $terms[$dept] = ['id' => $row->rule_id, 'rule_json' => json_decode($json ?? '{}', true, flags: JSON_THROW_ON_ERROR)];
                } else {
                    $terms[$dept] = $this->rules->getEffectiveRule((int) $dept, $date);
                }
            }
        }
        $calendar = $this->allocationRule($rows, $terms);
        $calc = $this->rules->benefits($date, $calendar, $rows->all(), $snapshot);
        foreach ($rows as $row) {
            $rule = $terms[$row->department_legacy_id];
            $ruleId = $rule['id'];
            $amount = $calc['amounts'][$row->id];
            if ($row->comp_settled && (float) $row->computed_comp_days !== $amount) {
                // 无历史快照也不能由自动同步冲正已入账额度。只有明确的排班调整或规则重算能触发冲正。
                if ($syncOnly) continue;
                // 跨部门新增或撤销大促时，原主值排班仍在，只冲回受撞期影响的派生收支。
                $dates = array_merge($dates, $this->reverse((int) $staff->user_legacy_id, [$row->id], $actor));
                $row->comp_settled = false;
            }
            $suffix = '';
            if ($date < $today && $amount > 0) {
                $revision = DB::table(self::LOGS)->where('user_legacy_id', $staff->user_legacy_id)
                    ->where('source_type', 'schedule')->where('source_id', $row->id)->where('change_type', 'schedule_reversal')
                    ->orderByDesc('id')->lockForUpdate()->value('id');
                if ($revision) $suffix = ':after:'.$revision;
            }
            if (!$row->comp_settled) {
                $update = ['computed_comp_days' => $amount, 'rule_id' => $ruleId, 'updated_at' => now()];
                if ($date < $today) {
                    if ($amount > 0) {
                        $days = (int) ($rule['rule_json']['comp_leave']['expire_days'] ?? 0);
                        $expires = $days ? CarbonImmutable::parse($date)->addDays($days)->toDateString() : null;
                        // 顺延到长假后的上午不能先过期再核销，否则值班反而产生负余额。
                        $expiry = $expires && $row->id === $calc['morning_schedule_id']
                            ? max($expires, $calc['morning_date']) : $expires;
                        $this->append($staff, $actor, 'duty_earn', $amount, $date, '值班补休入账',
                            'schedule', $row->id, "schedule:{$row->id}:earn".$suffix, $ruleId, $expiry);
                    }
                    $update += ['comp_settled' => 1, 'comp_settled_at' => now()];
                }
                DB::table(self::SCHEDULES)->where('id', $row->id)->update($update);
            }
            if ($row->id === $calc['morning_schedule_id'] && $calc['morning_date'] <= $today) {
                $this->append($staff, $actor, 'next_morning_use', -$calc['morning_days'], $calc['morning_date'],
                    '值班后上午补休', 'schedule', $row->id, "schedule:{$row->id}:morning".$suffix, $ruleId);
                $dates[] = $calc['morning_date'];
            }
        }

        return $dates;
    }

    /** 编辑后新排班有新主键；旧流水及其幂等键永久保留，每笔原始收支各自冲回一次。 */
    public function reverse(int $userId, array $ids, object $actor): array
    {
        if (!$ids) return [];
        $dates = [];
        $entries = DB::table(self::LOGS.' as entry')->where('user_legacy_id', $userId)
            ->where('source_type', 'schedule')->whereIn('source_id', $ids)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from(self::LOGS.' as undo')
                ->whereRaw("undo.source_key = CONCAT('reversal:', entry.id, ':', entry.change_type)"))
            ->whereIn('change_type', ['duty_earn', 'next_morning_use'])->orderByDesc('id')->lockForUpdate()->get();
        foreach ($entries as $entry) {
            $this->append($entry, $actor, 'schedule_reversal', -(float) $entry->change_days, $entry->work_date,
                '排班调整，冲回原流水 #'.$entry->id, 'schedule', $entry->source_id,
                "reversal:{$entry->id}:{$entry->change_type}", $entry->rule_id);
            $dates[] = $entry->work_date;
        }

        return $dates;
    }

    /** 冻结后不能只换排班而沿用旧人的免扣和补贴。使用当前读，防止等锁前的旧快照漏掉刚生效的统筹。 */
    public function annualDutyDay(int $uid, string $date): bool
    {
        $row = DB::table('erp_attendance_annual_leave_plans as p')
            ->join('erp_attendance_annual_leave_plan_items as i', 'i.plan_id', '=', 'p.id')
            ->where('i.user_legacy_id', $uid)->where('p.status', 'committed')
            ->where('p.start_date', '<=', $date)->where('p.end_date', '>=', $date)
            ->sharedLock()->first(['p.day_modes_json', 'p.summary_json']);
        if (!$row || (json_decode($row->day_modes_json, true, flags: JSON_THROW_ON_ERROR)[$date] ?? null) !== 'annual') return false;
        $summary = json_decode($row->summary_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);

        return !in_array($date, $summary['exempt_dates'][$uid] ?? [], true);
    }

    /** 批次状态切换后立即处理已排班的人日，不等下一次打卡同步；撤销时释放统筹占用的零额结算标记。 */
    public function reconcileAnnualPlan(object $plan, object $actor, bool $committed): void
    {
        $this->guardPlanPosting($actor);
        $modes = json_decode($plan->day_modes_json, true, flags: JSON_THROW_ON_ERROR);
        $dates = array_keys($modes, 'annual', true);
        if (!$dates) return;
        $exempt = json_decode($plan->summary_json ?? '{}', true, flags: JSON_THROW_ON_ERROR)['exempt_dates'] ?? [];
        $people = DB::table('erp_attendance_annual_leave_plan_items')->where('plan_id', $plan->id)
            ->get()->keyBy('user_legacy_id');
        // 撤销时主表已回到草稿，免扣日期随汇总清除。只释放原逐人快照接管的排班，
        // 避免重置普通周休值班或生效后另行调整的排班。
        $claimed = [];
        if (!$committed) {
            foreach ($people as $uid => $person) {
                foreach (json_decode($person->duty_dates_json ?? '[]', true, flags: JSON_THROW_ON_ERROR) as $hit) {
                    $claimed[$uid][$hit['schedule_id']] = true;
                }
            }
        }
        $duties = DB::table(self::SCHEDULES)->whereIn('user_legacy_id', $people->keys())
            ->whereIn('duty_date', $dates)->whereIn('duty_role', ['primary', 'secondary'])
            ->orderBy('user_legacy_id')->orderBy('duty_date')->lockForUpdate()->get();
        foreach ($duties as $duty) {
            $uid = $duty->user_legacy_id;
            if (in_array($duty->duty_date, $exempt[$uid] ?? [], true)) continue;
            if (!$committed && !isset($claimed[$uid][$duty->id])) continue;
            $person = $people[$uid];
            if (!$committed) {
                DB::table(self::SCHEDULES)->where('id', $duty->id)->update([
                    'comp_settled' => 0, 'comp_settled_at' => null, 'updated_at' => now(),
                ]);
            }
            $affected = $this->settleGroup($person, $duty->duty_date, $actor);
            $this->expire($person, $actor);
            // 次晨补休可能跨月或顺延到放假区间外，区间内的日记录由统筹服务统一重判。
            foreach (array_unique($affected) as $day) {
                if ($day < $plan->start_date || $day > $plan->end_date) {
                    app(AttendanceSyncAndEvaluateService::class)->recalculate((int) $person->user_legacy_id, $day, $actor);
                }
            }
        }
    }

    private function guardPlanPosting(object $actor): void
    {
        if (!DB::transactionLevel()) throw new \LogicException('统筹补休须在计划事务内记账。');
        $this->access->authorize($actor, 'attendance.annual_leave.manage');
        abort_unless($this->access->rowScope($actor, 'attendance.annual_leave.manage') === 'all', 403, '需要全公司年假管理权限。');
    }

    public function appendAnnualPlanCompCredit(object $staff, object $actor, object $plan, int $version, float $days): int
    {
        $this->guardPlanPosting($actor);
        abort_unless($days > 0 && $days <= 9999.99 && $plan->status === 'draft' && (int) $plan->business_version === $version,
            409, '统筹补休金额或版本无效。');
        $date = $plan->end_date;
        $rule = $this->rules->getEffectiveRule((int) $staff->department_legacy_id, $date);
        $valid = (int) ($rule['rule_json']['comp_leave']['expire_days'] ?? 90);
        $expires = $valid > 0 ? CarbonImmutable::parse($date)->addDays($valid)->toDateString() : null;
        $key = "annual_plan:{$plan->id}:v{$version}:user:{$staff->user_legacy_id}:comp";
        return $this->append($staff, $actor, 'annual_plan_duty_bonus', $days, $date, '放假主值补贴 · '.$plan->name,
            'annual_plan', (int) $plan->id, $key, $rule['id'], $expires);
    }

    public function reverseAnnualPlanCompCredit(object $staff, object $actor, object $plan, int $version): void
    {
        $this->guardPlanPosting($actor);
        $key = "annual_plan:{$plan->id}:v{$version}:user:{$staff->user_legacy_id}:comp";
        $original = DB::table(self::LOGS)->where('source_key', $key)->where('change_type', 'annual_plan_duty_bonus')
            ->where('source_type', 'annual_plan')->where('source_id', $plan->id)->where('user_legacy_id', $staff->user_legacy_id)
            ->lockForUpdate()->first();
        abort_unless($original && $plan->status === 'committed' && (int) $plan->business_version === $version + 1
            && (float) $original->change_days === (float) $staff->duty_comp_credit_days, 409, '统筹原补休与冻结明细不一致。');
        // 原流水 ID 来自完整来源键，不能只按 plan_id 冲正，否则重新生效后会错误冲掉往次版本。
        $this->append($original, $actor, 'annual_plan_reversal', -(float) $original->change_days, $original->work_date,
            '放假统筹撤销冲回 · '.$plan->name, 'annual_plan', (int) $plan->id,
            "reversal:{$original->id}:annual_plan_duty_bonus", $original->rule_id);
        $this->expire($staff, $actor);
    }

    public function deductApproval(object $approval, object $actor): void
    {
        if (!$approval->department_legacy_id || !$approval->user_legacy_id || !$approval->start_time
            || $approval->approval_type !== 'leave' || $approval->sub_type !== '调休'
            || $approval->status !== 'COMPLETED' || $approval->result !== 'agree' || $approval->comp_deducted) return;

        $date = substr((string) $approval->start_time, 0, 10);
        $rule = $this->rules->getEffectiveRule((int) $approval->department_legacy_id, $date);
        if (empty($rule['rule_json']['comp_leave']['auto_deduct_dingtalk_comp'])) return;
        $amount = match ($approval->duration_unit) {
            'day' => (float) $approval->duration_value,
            // 只在首次核销时折算。已核销单据仍以上方 comp_deducted 和原流水为准，不因调整标准工时重扣。
            'hour' => round($approval->duration_value / $this->rules->standardWorkHours(), 2),
            default => 0,
        };
        if ($amount <= 0) return;
        $this->append($approval, $actor, 'dingtalk_comp_deduct', -$amount, $date, '钉钉调休审批通过',
            'approval', $approval->id, "approval:{$approval->id}:deduct", $rule['id']);
        DB::table('erp_attendance_approval_records')->where('id', $approval->id)->update(['comp_deducted' => 1]);
        $this->expire($approval, $actor);
    }

    public function adjust(object $staff, object $actor, array $input): int
    {
        $this->expire($staff, $actor);

        return $this->append($staff, $actor, 'manual_adjust', (float) $input['change_days'], now()->toDateString(),
            trim($input['reason']), 'manual', null, null, null, $input['expires_at'] ?? null);
    }

    private function append(object $staff, object $actor, string $type, float $change, string $date, string $reason,
        string $source, ?int $id, ?string $key, ?int $ruleId, ?string $expires = null): int
    {
        $user = $staff->user_legacy_id;
        if ($key !== null && ($existing = DB::table(self::LOGS)->where('source_key', $key)->lockForUpdate()->value('id'))) {
            return (int) $existing;
        }
        $last = DB::table(self::LOGS)->where('user_legacy_id', $user)->orderByDesc('id')->lockForUpdate()->value('balance_after');
        $operator = $this->access->actor($actor);

        return DB::table(self::LOGS)->insertGetId([
            'user_legacy_id' => $user, 'user_name' => $staff->user_name, 'department_legacy_id' => $staff->department_legacy_id,
            'department_name' => $staff->department_name, 'change_type' => $type, 'change_days' => $change,
            'balance_after' => round((float) $last + $change, 2), 'work_date' => $date, 'reason' => $reason,
            'source_type' => $source, 'source_id' => $id, 'source_key' => $key, 'rule_id' => $ruleId, 'expires_at' => $expires,
            'operator_id' => $operator['id'], 'operator_name' => $operator['name'], 'created_at' => now(),
        ]);
    }

    public function balances(array $userIds, ?string $asOf = null, ?int $expiringWithinDays = null): array
    {
        $entries = DB::table(self::LOGS)->whereIn('user_legacy_id', $userIds)
            ->when($asOf, fn ($q) => $q->where('work_date', '<=', $asOf))
            ->orderBy('work_date')->orderBy('id')->get()->groupBy('user_legacy_id');
        $result = [];
        foreach ($userIds as $id) {
            $state = $this->replay($entries->get($id, collect()), $asOf ?? now()->toDateString(), $expiringWithinDays);
            $result[$id] = ['balance' => $state['balance'], 'expiring_days' => $state['expiring_days']];
            if ($expiringWithinDays !== null) $result[$id]['expiring_lots'] = $state['expiring_lots'];
        }

        return $result;
    }

    /** 以百分之一天为单位重放，先消耗临近到期的批次。排班冲正需剔除原批次，不能误扣另一笔未过期余额。 */
    private function replay(iterable $entries, string $asOf, ?int $expiringWithinDays = null): array
    {
        $cancelled = $lots = $credits = $expiring = [];
        $used = $expired = $posted = $balance = $soon = 0;
        foreach ($entries as $row) {
            if (in_array($row->change_type, ['schedule_reversal', 'annual_plan_reversal'], true)) {
                $cancelled[explode(':', $row->source_key)[1]] = true;
            }
        }
        foreach ($entries as $row) {
            $value = (int) round($row->change_days * 100);
            $balance += $value;
            if ($row->change_type === 'expire') $posted -= $value;
            if (isset($cancelled[$row->id]) || in_array($row->change_type, ['expire', 'schedule_reversal', 'annual_plan_reversal'], true)) continue;
            $date = min($asOf, $row->work_date);
            foreach ($lots as $expiry => $available) {
                if ($expiry >= $date) break;
                $expired += $available;
                unset($lots[$expiry]);
            }
            if ($value > 0) {
                $offset = min($used, $value);
                $used -= $offset;
                $expiry = $row->expires_at ?? '9999-12-31';
                $lots[$expiry] = ($lots[$expiry] ?? 0) + $value - $offset;
                if ($expiringWithinDays !== null && $row->expires_at) $credits[$expiry][$row->id] = $value - $offset;
                ksort($lots);
            } else {
                $used -= $value;
                foreach ($lots as $expiry => $available) {
                    $taken = min($used, $available);
                    $lots[$expiry] -= $taken;
                    $used -= $taken;
                    if (!$lots[$expiry]) unset($lots[$expiry]);
                    if (!$used) break;
                }
            }
        }
        $threshold = CarbonImmutable::parse($asOf)->addDays($expiringWithinDays ?? 15)->toDateString();
        foreach ($lots as $expiry => $available) {
            if ($expiry < $asOf) $expired += $available;
            elseif ($expiry <= $threshold) {
                $soon += $available;
                // 同一天到期的批次先入先用，余额从最后入账的一笔倒推。已冲正、已核销的流水不能触发预警。
                foreach (array_reverse($credits[$expiry] ?? [], true) as $id => $credit) {
                    if (!$available) break;
                    $remaining = min($available, $credit);
                    if ($remaining > 0) $expiring[$id] = $remaining / 100;
                    $available -= $remaining;
                }
            }
        }
        $due = $expired - $posted;

        return ['balance' => ($balance - $due) / 100, 'expiring_days' => $soon / 100,
            'expiring_lots' => $expiring, 'due' => $due / 100];
    }

    public function expire(object $staff, object $actor): void
    {
        $date = now()->toDateString();
        $entries = DB::table(self::LOGS)->where('user_legacy_id', $staff->user_legacy_id)
            ->orderBy('work_date')->orderBy('id')->lockForUpdate()->get();
        $due = $this->replay($entries, $date)['due'];
        if (!$due) return;
        // 回填的历史请假或调班可能改变已经过期的剩余量。仅追加差额，保留历次扣减和修正。
        $this->append($staff, $actor, 'expire', -$due, $date, $due > 0 ? '未使用补休到期' : '历史变更修正到期余额',
            'manual', null, 'expire:'.$staff->user_legacy_id.':'.$entries->max('id'), null);
    }
}
