<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use Illuminate\Support\Facades\DB;

/** 所有年假事实都走同一个只追加入口，人员锁由所属业务事务持有。 */
final class AnnualLeaveBook
{
    public const LOGS = 'erp_attendance_annual_leave_logs';
    public const PROFILES = 'erp_employee_hr_profiles';

    public function __construct(
        private readonly AnnualLeaveCalculator $calculator,
        private readonly AnnualLeaveRuleService $rules,
        private readonly AttendanceAccessService $access,
    ) {}

    public function summaries(iterable $staff, int $year, ?string $asOf = null, bool $lock = false, ?array $rules = null): array
    {
        $ids = collect($staff)->pluck('user_legacy_id')->unique()->sort()->values()->all();
        if (!$ids) return [];
        $asOf ??= now('Asia/Shanghai')->toDateString();
        $rules ??= $this->rules->current($lock);
        // 事务可能在等员工锁之前已创建一致性快照。所有记账读必须是当前读，尤其是当年尚无流水的情况。
        $profiles = DB::table(self::PROFILES)->whereIn('user_legacy_id', $ids)->orderBy('user_legacy_id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('user_legacy_id');
        $logs = DB::table(self::LOGS)->whereIn('user_legacy_id', $ids)->where('leave_year', $year)
            ->orderBy('user_legacy_id')->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['user_legacy_id', 'change_type', 'change_days', 'effective_date', 'meta_json'])->groupBy('user_legacy_id');
        $result = [];
        foreach ($ids as $id) {
            $result[$id] = $this->calculator->summarize($profiles->get($id), $year, $asOf, $rules, $logs->get($id, []));
        }
        return $result;
    }

    public function existing(string $key): ?object
    {
        return DB::table(self::LOGS)->where('source_key', $key)->lockForUpdate()->first();
    }

    public function append(object $staff, ?object $actor, int $year, string $type, float $change, string $date,
        string $reason, string $source, ?int $sourceId, ?string $key, array $meta = [], ?array $summary = null): int
    {
        if (DB::transactionLevel() === 0) throw new \LogicException('年假记账必须与业务操作在同一事务内。');
        $uid = (int) $staff->user_legacy_id;
        if ($key && ($old = $this->existing($key))) {
            abort_if((int) $old->user_legacy_id !== $uid || (int) $old->leave_year !== $year
                || $old->change_type !== $type || (float) $old->change_days !== round($change, 2),
                409, '年假来源已入账且内容不同，请核对原流水。');
            return (int) $old->id;
        }
        $rules = $this->rules->current(true);
        $summary ??= $this->summaries([$staff], $year, null, true, $rules)[$uid];
        abort_if($summary['year_closed'] || $summary['resign_completed'], 409, $staff->user_name.'的年假已结清，请先核对结算记录。');
        $operator = $actor ? $this->access->actor($actor) : ['id' => null, 'name' => null];
        return DB::table(self::LOGS)->insertGetId([
            'leave_year' => $year, 'user_legacy_id' => $uid, 'user_name' => $staff->user_name,
            'department_legacy_id' => $staff->department_legacy_id, 'department_name' => $staff->department_name,
            'change_type' => $type, 'change_days' => round($change, 2),
            'balance_after' => round($summary['full_year_remain'] + $change, $rules['decimals']),
            'effective_date' => $date, 'reason' => $reason, 'source_type' => $source,
            'source_id' => $sourceId, 'source_key' => $key,
            'meta_json' => json_encode($meta + ['rule_version' => $rules['business_version']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'operator_id' => $operator['id'], 'operator_name' => $operator['name'], 'created_at' => now(),
        ]);
    }
}
