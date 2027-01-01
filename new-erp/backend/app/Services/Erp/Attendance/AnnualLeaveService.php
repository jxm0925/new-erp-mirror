<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, Validator};

final class AnnualLeaveService
{
    private const VIEW = 'attendance.annual_leave.view';
    private const MANAGE = 'attendance.annual_leave.manage';
    private const YEAR = 'integer|between:1900,9998';

    public function __construct(
        private readonly AttendanceAccessService $access,
        private readonly AnnualLeaveRuleService $rules,
        private readonly AttendanceRuleService $attendance,
        private readonly DingTalkAttendanceProfileService $groups,
        private readonly AttendanceLedgerService $comp,
        private readonly AnnualLeaveBook $book,
        private readonly AnnualLeaveCalculator $calculator,
    ) {}

    public function summary(object $staff, int $year, ?string $asOf = null): array
    {
        return $this->summaries([$staff], $year, $asOf)[$staff->user_legacy_id];
    }

    public function summaries(iterable $staff, int $year, ?string $asOf = null, bool $lock = false): array
    {
        return $this->book->summaries($staff, $year, $asOf, $lock);
    }

    private function filters(array $input, array $extra): array
    {
        $data = Validator::make($input, [
            'year' => self::YEAR, 'department_legacy_id' => 'nullable|integer|min:1',
            'keyword' => 'nullable|string|max:100', 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100',
        ] + $extra)->validate();
        $data['department_legacy_id'] = isset($data['department_legacy_id']) ? (int) $data['department_legacy_id'] : null;
        $data['year'] = (int) ($data['year'] ?? now('Asia/Shanghai')->year);
        $data['keyword'] = trim($data['keyword'] ?? '');
        return $data + ['page' => 1, 'per_page' => 10];
    }

    public function listLedger(array $input, object $actor): array
    {
        $data = $this->filters($input, ['filter' => 'nullable|in:all,eligible,under1,weekend,overdraft,noproof,missing_social']);
        $year = $data['year'];
        $staff = $this->access->annualStaff($actor, $data['department_legacy_id']);
        if ($data['keyword'] !== '') {
            $like = '%'.$data['keyword'].'%';
            $staff->where(fn ($q) => $q->where('user_name', 'like', $like)->orWhere('username', 'like', $like)
                ->orWhere('department_name', 'like', $like));
        }
        $rules = $this->rules->current();
        $today = min(now('Asia/Shanghai')->toDateString(), "$year-12-31");
        $stats = array_fill_keys(['all', 'eligible', 'under1', 'weekend', 'overdraft', 'noproof', 'missing_social'], 0);
        $stats += ['full_year_entitlement' => 0, 'full_year_remain' => 0, 'used_days' => 0];
        $filter = $data['filter'] ?? 'all';
        $page = (int) $data['page'];
        $perPage = (int) $data['per_page'];
        $offset = ($page - 1) * $perPage;
        $total = 0;
        $items = $terms = [];
        // 工龄、周休与透支依赖不同来源，先在授权范围内按员工分块算快筛人数，只取命中页的补休批次。
        foreach ($staff->orderBy('user_legacy_id')->lazyById(200, 'user_legacy_id')->chunk(200) as $people) {
            $rows = $this->book->summaries($people, $year, $today, false, $rules);
            foreach ($people as $person) {
                $id = (int) $person->user_legacy_id;
                $row = $rows[$id];
                if ($row['hire_date'] > "$year-12-31" || ($row['resign_date'] && $row['resign_date'] < "$year-01-01")) continue;
                $dept = (int) $person->department_legacy_id;
                $terms[$dept] ??= $dept ? $this->attendance->getEffectiveRule($dept, $today)['rule_json'] : [];
                $profile = $this->groups->forUser($id, $person->dingtalk_userid);
                $rest = $this->attendance->effectiveRestSummary($terms[$dept], null, $profile);
                $flags = [
                    'all' => true, 'eligible' => $row['statutory_days'] > 0,
                    'under1' => !$row['social_missing'] && $row['work_months'] < 12,
                    'weekend' => !array_diff([6, 7], $rest['rest_weekdays']),
                    'overdraft' => $row['is_overdraft_today'], 'noproof' => !$row['has_proof'],
                    'missing_social' => $row['social_missing'],
                ];
                foreach ($flags as $key => $match) $stats[$key] += (int) $match;
                $stats['full_year_entitlement'] += $row['full_year_entitlement'];
                $stats['full_year_remain'] += $row['full_year_remain'];
                $stats['used_days'] += $row['used_daily'] + $row['used_plan'];
                if (!$flags[$filter]) continue;
                if ($total++ < $offset || count($items) >= $perPage) continue;
                $items[] = Arr::except((array) $person, 'dingtalk_userid') + $row + [
                    'rest_mode' => $rest['mode'], 'rest_label' => $rest['label'],
                    'dingtalk_group_name' => $profile['group_name'] ?? null,
                ];
            }
        }
        $balances = $this->comp->balances(array_column($items, 'user_legacy_id'));
        foreach ($items as &$item) $item['comp_balance'] = $balances[$item['user_legacy_id']]['balance'];
        unset($item);
        $stats = array_map(static fn ($n) => is_float($n) ? round($n, 2) : $n, $stats);
        return compact('items', 'total', 'page', 'year', 'rules') + ['summary' => $stats, 'per_page' => $perPage];
    }

    public function listLogs(array $input, object $actor): array
    {
        $data = $this->filters($input, [
            'user_legacy_id' => 'nullable|integer|min:1',
            'change_type' => 'nullable|in:init_baseline,dingtalk_leave,holiday_plan,holiday_plan_reversal,manual_adjust,resign_settlement,year_end_clear,carryover_in',
        ]);
        $query = $this->access->scope(DB::table(AnnualLeaveBook::LOGS), $actor, $data['department_legacy_id'], self::VIEW)
            ->where('leave_year', $data['year']);
        foreach (['user_legacy_id', 'change_type'] as $key) {
            if (isset($data[$key])) $query->where($key, $data[$key]);
        }
        if ($data['keyword'] !== '') {
            $like = '%'.$data['keyword'].'%';
            $query->where(fn ($q) => $q->where('user_name', 'like', $like)->orWhere('department_name', 'like', $like)
                ->orWhere('reason', 'like', $like));
        }
        $page = $query->orderByDesc('id')->paginate((int) $data['per_page'], ['*'], 'page', (int) $data['page']);
        foreach ($page->items() as $entry) $entry->meta_json = json_decode($entry->meta_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        return ['items' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()];
    }

    private function target(int $id, object $actor): object
    {
        $staff = $this->access->annualStaff($actor, null, self::MANAGE)->where('user_legacy_id', $id)->first();
        abort_unless($staff, 403, '员工不在年假管理范围内。');
        return $staff;
    }

    public function manualAdjust(array $payload, object $actor): array
    {
        $data = Validator::make($payload, [
            'year' => self::YEAR, 'user_legacy_id' => 'required|integer|min:1',
            'change_days' => 'required|numeric|between:-30,30|decimal:0,2|not_in:0',
            'reason' => 'required|string|max:300', 'request_id' => 'nullable|string|max:64|alpha_dash:ascii',
        ])->validate();
        $uid = (int) $data['user_legacy_id'];
        $change = (float) $data['change_days'];
        abort_if(abs($change) < 0.01, 422, '调账天数绝对值须在 0.01 至 30 天之间。');
        $this->target($uid, $actor);
        return DB::transaction(function () use ($uid, $actor, $data, $change) {
            $this->comp->lockUsers([$uid]);
            $staff = $this->target($uid, $actor);
            $today = now('Asia/Shanghai');
            $year = (int) ($data['year'] ?? $today->year);
            $date = max("$year-01-01", min("$year-12-31", $today->toDateString()));
            // 同一员工可以有两笔相同的合法调账。只以调用方的业务请求号去重，不按金额或原因猜测。
            $key = isset($data['request_id']) ? "annual_adjust:{$actor->legacy_id}:{$data['request_id']}" : null;
            $old = $key ? $this->book->existing($key) : null;
            if ($old) abort_if($old->reason !== trim($data['reason']), 409, '调账请求号已被使用。');
            $id = $this->book->append($staff, $actor, $year, 'manual_adjust', $change, $date, trim($data['reason']), 'manual', null, $key);
            if (!$old) $this->access->log($actor, 'annual_leave_adjust', $id, $data);
            return ['id' => $id, 'summary' => $this->summaries([$staff], $year, null, true)[$uid]];
        }, 3);
    }

    /** 批次与版本形成唯一来源。冲正要对原流水核对员工和金额，不能按重算出来的草稿扣数退回。 */
    public function postPlan(object $staff, object $actor, object $plan, int $version, float $days,
        bool $reverse = false, array $chargeDates = []): int
    {
        $this->rules->authorizeCompany($actor);
        $key = "holiday_plan:{$plan->id}:v{$version}:user:{$staff->user_legacy_id}:deduct";
        if ($reverse) {
            $original = $this->book->existing($key);
            abort_unless($original && $original->change_type === 'holiday_plan' && (float) $original->change_days === -$days,
                409, '年假原始扣减与冻结明细不一致，无法冲回。');
            $staff = $original;
            $meta = json_decode($original->meta_json, true, flags: JSON_THROW_ON_ERROR);
            $date = $original->effective_date;
        } else {
            // 公司通知首日可能是福利假。冻结实际可扣日期，避免跨顺延期的整批年假都被记到首日。
            $date = $chargeDates[0] ?? $plan->start_date;
            $meta = ['plan_version' => $version, 'charge_dates' => $chargeDates];
        }
        return $this->book->append($staff, $actor, (int) $plan->leave_year,
            $reverse ? 'holiday_plan_reversal' : 'holiday_plan', $reverse ? $days : -$days,
            $date, ($reverse ? '撤销放假统筹 · ' : '放假统筹 · ').$plan->name,
            'holiday_plan', (int) $plan->id, $reverse ? $key.':reverse' : $key, $meta);
    }

    /** 钉钉同步按已有同步权限和员工范围执行，不给操作者附加全公司年假管理权。 */
    public function deductDingTalkApproval(object $approval, object $actor): void
    {
        if (!$approval->user_legacy_id || !$approval->start_time || $approval->approval_type !== 'leave'
            || $approval->sub_type !== '年假' || $approval->status !== 'COMPLETED' || $approval->result !== 'agree') return;
        $date = substr($approval->start_time, 0, 10);
        $rules = $this->rules->current(true);
        if (!$rules['dingtalk_auto_deduct'] || $date < $rules['dingtalk_auto_deduct_from']) return;
        $key = "dingtalk_approval:{$approval->id}:deduct";
        // 已扣单据不能随折算工时的调整重新计价。员工锁和审批锁由同步事务统一获取。
        if ($this->book->existing($key)) return;
        $days = round(match ($approval->duration_unit) {
            'day' => (float) $approval->duration_value,
            'hour' => (float) $approval->duration_value / $rules['hours_per_day'],
            default => 0.0,
        }, $rules['decimals']);
        if ($days <= 0) return;
        $year = (int) substr($date, 0, 4);
        $uid = (int) $approval->user_legacy_id;
        $this->checkApprovalOverlap($approval, $date);
        $summary = $this->book->summaries([$approval], $year, $date, true, $rules)[$uid];
        abort_if($summary['statutory_days'] <= 0,
            409, $approval->user_name.'工龄不满 1 年（无年假），请核对钉钉年假审批。');
        abort_if(!$rules['allow_advance_overdraft'] && $days > $summary['accrued_remain'],
            409, $approval->user_name.'的已攒年假不足，请核对年假审批。');
        $this->book->append($approval, $actor, $year, 'dingtalk_leave', -$days, $date,
            '钉钉年假审批通过', 'approval', (int) $approval->id, $key, [
                'duration_unit' => $approval->duration_unit, 'duration_value' => $approval->duration_value,
                'hours_per_day' => $rules['hours_per_day'], 'start_time' => $approval->start_time, 'end_time' => $approval->end_time,
            ], $summary);
    }

    private function checkApprovalOverlap(object $approval, string $from): void
    {
        // 一张跨日审批只有整单时长，既不能整笔再扣，也不能凭重叠天数推断半天和小时数。
        $end = $approval->end_time ?? $approval->start_time;
        $plans = DB::table('erp_attendance_annual_leave_plans as p')
            ->join('erp_attendance_annual_leave_plan_items as i', 'i.plan_id', '=', 'p.id')
            ->where('p.status', 'committed')->where('i.user_legacy_id', $approval->user_legacy_id)
            ->where('i.final_deduct_days', '>', 0)->where('p.end_date', '>=', $from)
            ->where('p.start_date', '<=', substr($end, 0, 10))
            ->get(['p.name', 'p.day_modes_json', 'p.summary_json', 'i.duty_dates_json']);
        foreach ($plans as $plan) {
            $dates = array_keys(json_decode($plan->day_modes_json, true, flags: JSON_THROW_ON_ERROR), 'annual', true);
            $duties = json_decode($plan->duty_dates_json ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $summary = json_decode($plan->summary_json, true, flags: JSON_THROW_ON_ERROR);
            foreach (array_diff($dates, array_column($duties, 'date'), $summary['exempt_dates'][$approval->user_legacy_id] ?? []) as $date) {
                if ($date < $from || ($date !== $from && $end <= $date.' 00:00:00')) continue;
                abort(409, "{$approval->user_name} {$date} 的年假审批与已扣假统筹「{$plan->name}」重叠，请核对后再同步。");
            }
        }
    }

    public function previewResignSettlement(int $userLegacyId, string $resignDate, int $year, object $actor): array
    {
        $staff = $this->target($userLegacyId, $actor);
        return $this->resignQuote($staff, $resignDate, $year, false);
    }

    private function resignQuote(object $staff, string $date, int $year, bool $lock): array
    {
        abort_unless($this->attendance->validDate($date) && (int) substr($date, 0, 4) === $year, 422, '离职日期须属于所选年度。');
        $id = $staff->user_legacy_id;
        $profile = DB::table(AnnualLeaveBook::PROFILES)->where('user_legacy_id', $id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first() ?? new \stdClass();
        abort_if(($profile->hire_date ?? null) > $date, 422, '离职日期不能早于入职日期。');
        $profile->resign_date = $date;
        $logs = DB::table(AnnualLeaveBook::LOGS)->where('user_legacy_id', $id)->where('leave_year', $year)
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $summary = $this->calculator->summarize($profile, $year, $date, $this->rules->current($lock), $logs);
        // 离职结算会冻结余额。后续批次再撤销就会与已结清金额矛盾，先列出所有在离职之后的已记账事实。
        $conflicts = DB::table('erp_attendance_annual_leave_plans as p')
            ->join('erp_attendance_annual_leave_plan_items as i', 'i.plan_id', '=', 'p.id')
            ->where('p.status', 'committed')->where('p.end_date', '>', $date)->where('i.user_legacy_id', $id)
            ->where(fn ($q) => $q->where('i.final_deduct_days', '>', 0)->orWhere('i.duty_comp_credit_days', '>', 0))
            ->get(['p.name', 'p.end_date'])->map(fn ($p) => $p->name.'（截至'.$p->end_date.'）')->all();
        $later = DB::table(AnnualLeaveBook::LOGS)->where('user_legacy_id', $id)->where('change_type', 'dingtalk_leave')
            ->where(fn ($q) => $q->where('effective_date', '>', $date)
                ->orWhere('meta_json->end_time', '>', CarbonImmutable::parse($date)->addDay()->toDateString().' 00:00:00'))
            ->pluck('source_id');
        foreach ($later as $sourceId) $conflicts[] = '钉钉年假审批 #'.$sourceId;
        $amount = $summary['full_year_remain'];
        return $summary + ['user_legacy_id' => $id, 'user_name' => $staff->user_name,
            'conflicts' => $conflicts,
            'settlement_days' => $amount, 'settlement_label' => $amount < 0 ? '工资扣回' : ($amount > 0 ? '未休结清' : '无需补扣'),
            'comp_balance' => $this->comp->balances([$id])[$id]['balance'], 'last_log_id' => (int) $logs->last()?->id];
    }

    public function commitResignSettlement(int $userLegacyId, array $payload, object $actor): array
    {
        $this->target($userLegacyId, $actor);
        $data = Validator::make($payload, [
            'resign_date' => 'required|date_format:Y-m-d', 'year' => self::YEAR,
            'expected_version' => 'integer|min:0', 'last_log_id' => 'integer|min:0',
            'settlement_days' => 'nullable|numeric|decimal:0,2|between:-999999.99,999999.99',
            'reason' => 'nullable|string|max:300',
        ])->validate();
        return DB::transaction(function () use ($userLegacyId, $actor, $data) {
            $this->comp->lockUsers([$userLegacyId]);
            $staff = $this->target($userLegacyId, $actor);
            $date = $data['resign_date'];
            $year = (int) ($data['year'] ?? substr($date, 0, 4));
            $key = "resign:{$year}:user:{$userLegacyId}";
            // 同年度只能结清一次。请求重放先找原单，否则再算会把已结余额 0 当成本次应结金额。
            if ($old = $this->book->existing($key)) {
                abort_if($old->effective_date !== $date || (isset($data['settlement_days'])
                    && (float) $data['settlement_days'] !== -(float) $old->change_days), 409, '离职结算已入账，不能重复修改。');
                return ['id' => $old->id, 'settlement_days' => -(float) $old->change_days, 'already_settled' => true];
            }
            abort_if(DB::table(AnnualLeaveBook::LOGS)->where('user_legacy_id', $userLegacyId)
                ->where('change_type', 'resign_settlement')->lockForUpdate()->exists(), 409, '该员工已有离职结算。');
            $quote = $this->resignQuote($staff, $date, $year, true);
            abort_if($quote['conflicts'], 409, '有已入账的假期跨过离职日期，请先核对：'.implode('、', $quote['conflicts']));
            abort_if((isset($data['expected_version']) && (int) $data['expected_version'] !== $quote['business_version'])
                || (isset($data['last_log_id']) && (int) $data['last_log_id'] !== $quote['last_log_id']), 409, '档案或年假流水已变化，请重新试算。');
            $days = (float) ($data['settlement_days'] ?? $quote['settlement_days']);
            $operator = $this->access->actor($actor);
            $values = ['resign_date' => $date, 'business_version' => $quote['business_version'] + 1,
                'updated_by' => $operator['id'], 'updated_by_name' => $operator['name'], 'updated_at' => now()];
            if ($quote['business_version']) {
                DB::table(AnnualLeaveBook::PROFILES)->where('user_legacy_id', $userLegacyId)->update($values);
            } else {
                DB::table(AnnualLeaveBook::PROFILES)->insert($values + ['user_legacy_id' => $userLegacyId, 'created_at' => now()]);
            }
            // 正数是员工应获结清，账本记负数冲销。只登记年假依据，不生成工资扣款，也不抵补休。
            $id = $this->book->append($staff, $actor, $year, 'resign_settlement', -$days, $date,
                $data['reason'] ?? '离职年假结算', 'resign', $userLegacyId, $key, [
                    'full_year_entitlement' => $quote['full_year_entitlement'], 'suggested_days' => $quote['settlement_days'],
                    'confirmed_days' => $days, 'profile_version' => $values['business_version'],
                ], $quote);
            $result = ['id' => $id, 'user_legacy_id' => $userLegacyId, 'resign_date' => $date,
                'settlement_days' => $days, 'comp_balance' => $quote['comp_balance'], 'balance_after' => round($quote['settlement_days'] - $days, 2)];
            $this->access->log($actor, 'annual_leave_resign', $id, $result);
            return $result;
        }, 3);
    }

    public function previewYearEndClose(int $year, object $actor): array
    {
        $this->rules->authorizeCompany($actor);
        return $this->closeQuote($year, $actor, false);
    }

    private function closeQuote(int $year, object $actor, bool $lock, array $exempt = []): array
    {
        abort_if($year < 1900 || $year > 9998, 422, '结账年份不正确。');
        $people = $this->access->annualStaff($actor, null, self::MANAGE)->orderBy('user_legacy_id')
            ->get(['user_legacy_id', 'user_name', 'department_legacy_id', 'department_name']);
        if ($lock) $this->comp->lockUsers($people->pluck('user_legacy_id')->all());
        abort_if(array_diff($exempt, $people->pluck('user_legacy_id')->all()), 422, '豁免名单中有无效员工。');
        $rules = $this->rules->current($lock);
        $summaries = $this->book->summaries($people, $year, "$year-12-31", $lock, $rules);
        $items = [];
        foreach ($people as $staff) {
            $uid = $staff->user_legacy_id;
            $summary = $summaries[$uid];
            if ($summary['hire_date'] > "$year-12-31" || ($summary['resign_date'] && $summary['resign_date'] < "$year-01-01")) continue;
            // 负数是待核透支，清理未休额度不能同时把欠账抹掉。豁免人员保留原账，不生成次年双份余额。
            $clear = max(0, $summary['full_year_remain']);
            $skip = match (true) {
                $summary['year_closed'] => '已年结', $summary['resign_completed'] => '已离职结算',
                in_array($uid, $exempt, true) => '个人豁免', $clear <= 0 => '无正余额', default => null,
            };
            if ($skip) $clear = 0;
            $carry = match ($rules['carryover_mode']) {
                'clear_year_end' => 0, 'extend_until' => min($clear, $rules['carryover_cap_days']), 'unlimited' => $clear,
            };
            $items[] = (array) $staff + Arr::only($summary, [
                'full_year_remain', 'full_year_entitlement', 'year_closed', 'resign_completed',
            ]) + [
                'clear_days' => $clear, 'carryover_days' => $carry, 'skip_reason' => $skip,
                'expires_at' => $rules['carryover_mode'] === 'extend_until' ? ($year + 1).'-'.$rules['carryover_until'] : null,
            ];
        }
        return compact('items', 'year', 'rules') + ['clear_days' => round(array_sum(array_column($items, 'clear_days')), 2),
            'carryover_days' => round(array_sum(array_column($items, 'carryover_days')), 2)];
    }

    public function executeYearEndClose(int $year, array $payload, object $actor): array
    {
        $this->rules->authorizeCompany($actor);
        $today = CarbonImmutable::today('Asia/Shanghai');
        abort_if($year > $today->year || ($year === $today->year && !$today->isSameDay($today->endOfYear())),
            422, '该年度尚未结束，只能试算，不能提前结账。');
        $data = Validator::make($payload, [
            'exempt_user_ids' => 'array|list', 'exempt_user_ids.*' => 'integer|distinct|min:1',
            'expected_version' => 'integer|min:0',
        ])->validate();
        return DB::transaction(function () use ($year, $actor, $data) {
            $exempt = array_map('intval', $data['exempt_user_ids'] ?? []);
            $quote = $this->closeQuote($year, $actor, true, $exempt);
            abort_if(isset($data['expected_version']) && (int) $data['expected_version'] !== $quote['rules']['business_version'],
                409, '年假规则已更新，请重新试算。');
            $count = 0;
            $end = CarbonImmutable::create($year, 1, 1, 0, 0, 0, 'Asia/Shanghai')->endOfYear();
            foreach ($quote['items'] as $item) {
                if ($item['skip_reason']) continue;
                $staff = (object) $item;
                $key = "year_close:{$year}:user:{$staff->user_legacy_id}";
                // 跨年两笔在同一员工锁和同一事务内，次年已结清等异常须整批回滚，不能只扣旧年。
                $id = $this->book->append($staff, $actor, $year, 'year_end_clear', -$item['clear_days'],
                    $end->toDateString(), '年末结清未休年假', 'year_close', null, $key.':clear', [
                        'full_year_entitlement' => $item['full_year_entitlement'], 'carryover_days' => $item['carryover_days'],
                        'carryover_mode' => $quote['rules']['carryover_mode'],
                    ], $item);
                if ($item['carryover_days'] > 0) {
                    $this->book->append($staff, $actor, $year + 1, 'carryover_in', $item['carryover_days'],
                        $end->addDay()->toDateString(), '上年年假顺延', 'year_close', $id, $key.':carry', ['expires_at' => $item['expires_at']]);
                }
                $count++;
            }
            if ($count) $this->access->log($actor, 'annual_leave_year_close', $year, [
                'count' => $count, 'exempt_user_ids' => $exempt, 'rules' => $quote['rules'],
                'clear_days' => $quote['clear_days'], 'carryover_days' => $quote['carryover_days'],
            ]);
            return $quote + ['posted_count' => $count];
        }, 3);
    }
}
