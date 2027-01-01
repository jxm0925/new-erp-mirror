<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use Carbon\CarbonImmutable;

/** 纯核算。建账、日常查看、离职试算和结账均使用同一套含首尾日的折算。 */
final class AnnualLeaveCalculator
{
    private function months(?string $from, string $to): int
    {
        if (!$from || $from >= $to) return 0;
        $start = CarbonImmutable::parse($from, 'Asia/Shanghai');
        $end = CarbonImmutable::parse($to, 'Asia/Shanghai');
        $months = ($end->year - $start->year) * 12 + $end->month - $start->month;
        // 月末入职的周年日按目标月最后一天，不让 1 月 31 日加一个月跳到 3 月。
        return $months - (int) ($start->addMonthsNoOverflow($months) > $end);
    }

    public function entitlement(?object $profile, int $year, string $asOf, array $rules): array
    {
        $hire = $profile->hire_date ?? null;
        $resign = $profile->resign_date ?? null;
        $start = max("$year-01-01", $hire ?? "$year-01-01");
        $end = min("$year-12-31", $resign ?? "$year-12-31");
        $cutoff = min($end, $asOf);
        $base = $profile->social_security_months ?? null;
        $asAt = $profile->social_security_as_of ?? null;
        $months = $base === null ? null : (int) $base;
        if ($months !== null && $asAt && $rules['auto_increment_social_months']) {
            $months += $this->months(max($asAt, $hire ?? $asAt), $cutoff);
        }
        $tenure = $this->months($hire, $cutoff);
        $service = match ($rules['work_years_source']) {
            'company_tenure' => $tenure,
            'max_both' => max($months ?? 0, $tenure),
            'social_months' => $months ?? 0,
        };
        $missing = $base === null && $rules['work_years_source'] === 'social_months';
        $days = 0.0;
        $label = null;
        // 档位按完整月数比较，不能先把 119 个月四舍五入为 10 年再升档。
        foreach ($rules['tiers'] as $tier) {
            if ($service >= $tier['min_years'] * 12 && $service < $tier['max_years'] * 12) {
                $days = (float) $tier['days'];
                $label = $tier['label'];
                break;
            }
        }
        $denominator = $rules['denominator_mode'] === 'fixed_365' ? 365 : CarbonImmutable::create($year, 1, 1)->daysInYear;
        $from = CarbonImmutable::parse($start, 'Asia/Shanghai');
        $inclusive = static fn (string $date): int => $date < $start ? 0 :
            1 + (int) $from->diffInDays(CarbonImmutable::parse($date, 'Asia/Shanghai'));
        $prorate = static fn (int $elapsed): float => min($days, round($elapsed / $denominator * $days, $rules['decimals']));
        return [
            'year' => $year, 'as_of' => $cutoff, 'hire_date' => $hire, 'resign_date' => $resign,
            'business_version' => (int) ($profile->business_version ?? 0),
            'social_security_months' => $base, 'social_security_as_of' => $asAt,
            'effective_social_months' => $months, 'social_missing' => $missing,
            'social_label' => $base === null ? '待补社保' : $months.' 个月',
            'has_proof' => !empty($profile->social_security_proof_path),
            'work_years' => round($service / 12, 2), 'work_months' => $service,
            'tier_label' => $label, 'statutory_days' => $days, 'elapsed_days' => $inclusive($cutoff),
            'full_year_entitlement' => $prorate($inclusive($end)), 'accrued_today' => $prorate($inclusive($cutoff)),
        ];
    }

    public function summarize(?object $profile, int $year, string $asOf, array $rules, iterable $logs): array
    {
        $row = $this->entitlement($profile, $year, $asOf, $rules);
        $totals = array_fill_keys(['carryover_in', 'manual_adjust', 'used_daily', 'used_plan', 'resign_settled', 'year_cleared'], 0);
        $expires = null;
        $spent = [];
        $closed = $settled = false;
        foreach ($logs as $entry) {
            // 先用百分之一天作整数求和。撤销为正数，只抵原计划，不能再次算入已休。
            $amount = (int) round($entry->change_days * 100);
            switch ($entry->change_type) {
                case 'carryover_in':
                    $totals['carryover_in'] += $amount;
                    $expires = json_decode($entry->meta_json ?? '{}', true, flags: JSON_THROW_ON_ERROR)['expires_at'] ?? null;
                    break;
                case 'manual_adjust':
                    $totals['manual_adjust'] += $amount;
                    break;
                case 'init_baseline':
                case 'dingtalk_leave':
                    $totals['used_daily'] += max(0, -$amount);
                    $spent[$entry->effective_date] = ($spent[$entry->effective_date] ?? 0) + max(0, -$amount);
                    break;
                case 'holiday_plan':
                case 'holiday_plan_reversal':
                    $totals['used_plan'] -= $amount;
                    $meta = json_decode($entry->meta_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    // 按实际可扣日先后消耗顺延额度。撤销用原流水的日期序列，不能按撤销当天退假。
                    $remaining = abs($amount);
                    $sign = $amount > 0 ? -1 : 1;
                    foreach ($meta['charge_dates'] ?? [] as $date) {
                        $part = min(100, $remaining);
                        $spent[$date] = ($spent[$date] ?? 0) + $sign * $part;
                        $remaining -= $part;
                        if (!$remaining) break;
                    }
                    $spent[$entry->effective_date] = ($spent[$entry->effective_date] ?? 0) + $sign * $remaining;
                    break;
                case 'resign_settlement':
                case 'year_end_clear':
                    $meta = json_decode($entry->meta_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    // 结清后再改公司规则或补社保，不得让已结清的历史年份凭空恢复余额。
                    $row['full_year_entitlement'] = $meta['full_year_entitlement'] ?? $row['full_year_entitlement'];
                    if ($entry->change_type === 'resign_settlement') {
                        $settled = true;
                        $totals['resign_settled'] += $amount;
                    } else {
                        $closed = true;
                        $totals['year_cleared'] += $amount;
                    }
                    break;
            }
        }
        // 顺延到期只失效未使用的部分。截止日随结转流水冻结，不在读取时补写日志或追改历史金额。
        $expired = 0;
        if ($expires && $row['as_of'] > $expires) {
            $used = array_sum(array_filter($spent, static fn ($date) => $date <= $expires, ARRAY_FILTER_USE_KEY));
            $expired = max(0, $totals['carryover_in'] - max(0, $used));
        }
        $net = ($totals['carryover_in'] + $totals['manual_adjust'] - $totals['used_daily'] - $totals['used_plan'] - $expired) / 100;
        $totals = array_map(static fn ($value) => $value / 100, $totals);
        $precision = $rules['decimals'];
        $accrued = round($row['accrued_today'] + $net, $precision);
        return $row + $totals + [
            'carryover_expires_at' => $expires, 'carryover_expired' => $expired / 100,
            'full_year_remain' => round($row['full_year_entitlement'] + $net + $totals['resign_settled'] + $totals['year_cleared'], $precision),
            'accrued_remain' => $accrued, 'is_overdraft_today' => $row['statutory_days'] > 0 && $accrued < 0,
            'year_closed' => $closed, 'resign_completed' => $settled,
        ];
    }
}
