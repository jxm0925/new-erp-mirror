<?php

declare(strict_types=1);

namespace App\Services\Erp\Attendance;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{DB, Validator};

/** 配置行只保存规则，不存余额。业务凭证引用版本并冻结当时实际使用的参数。 */
final class AnnualLeaveRuleService
{
    private const IDENTITY = ['service_code' => 'attendance_annual_leave_rules', 'category' => 'attendance_annual_leave'];

    private const DEFAULTS = [
        'tiers' => [
            ['min_years' => 0, 'max_years' => 1, 'days' => 0, 'label' => '工龄不满 1 年'],
            ['min_years' => 1, 'max_years' => 10, 'days' => 5, 'label' => '满 1 年不满 10 年'],
            ['min_years' => 10, 'max_years' => 20, 'days' => 10, 'label' => '满 10 年不满 20 年'],
            ['min_years' => 20, 'max_years' => 999, 'days' => 15, 'label' => '满 20 年及以上'],
        ],
        'work_years_source' => 'social_months',
        'auto_increment_social_months' => true,
        'denominator_mode' => 'actual_year_days',
        'decimals' => 2,
        'allow_advance_overdraft' => true,
        'under_one_year_default' => 'personal_leave',
        'respect_personal_rest_days' => true,
        'duty_scheme' => 'scheme_a',
        'scheme_a_primary_extra_comp' => 0.5,
        'scheme_a_secondary_extra_comp' => 0.0,
        'scheme_b_primary_offset' => 1.5,
        'scheme_b_secondary_offset' => 1.0,
        'scheme_b_excess_to_comp' => true,
        'carryover_mode' => 'clear_year_end',
        'carryover_until' => '03-31',
        'carryover_cap_days' => 5.0,
        'dingtalk_auto_deduct' => true,
        'dingtalk_auto_deduct_from' => '2027-01-01',
        'hours_per_day' => 8.0,
    ];

    public function __construct(private readonly AttendanceAccessService $access) {}

    private function config(): Builder
    {
        return DB::table('erp_third_party_services')->where(self::IDENTITY);
    }

    public function authorizeCompany(object $actor): void
    {
        $this->access->authorize($actor, 'attendance.annual_leave.manage');
        abort_unless($this->access->rowScope($actor, 'attendance.annual_leave.manage') === 'all',
            403, '仅可管理全公司年假的人员能执行此操作。');
    }

    public function current(bool $lock = false): array
    {
        $row = $this->config()->when($lock, fn ($q) => $q->sharedLock())->first();
        return $this->snapshot($row);
    }

    private function snapshot(?object $row): array
    {
        $data = json_decode($row->config_json ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        return ['business_version' => (int) ($row->business_version ?? 0)] + $data + self::DEFAULTS;
    }

    public function show(object $actor): array
    {
        $this->access->authorize($actor, 'attendance.annual_leave.view');
        return $this->current();
    }

    public function save(array $payload, object $actor): array
    {
        $this->authorizeCompany($actor);
        $version = Validator::make($payload, ['expected_version' => 'required|integer|min:0'])->validate();
        $changes = $payload['rules'] ?? $payload;
        abort_unless(is_array($changes), 422, '年假规则格式不正确。');
        unset($changes['expected_version'], $changes['business_version']);
        abort_if(!$changes || array_diff_key($changes, self::DEFAULTS), 422, '缺少规则或包含未知规则。');

        return DB::transaction(function () use ($actor, $version, $changes) {
            // 唯一编码串行化两个首次保存请求。只有成功插入者的外部版本为 0，防止后来者覆盖。
            $created = DB::table('erp_third_party_services')->insertOrIgnore(self::IDENTITY + [
                'provider_name' => '考勤年假规则', 'enabled' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $row = $this->config()->lockForUpdate()->first();
            abort_unless($row, 409, '年假规则编码已被其他配置占用。');
            $before = $this->snapshot($created ? null : $row);
            $v = $before['business_version'];
            abort_unless($v === (int) $version['expected_version'], 409, '年假规则已更新，请刷新后重试。');
            $data = $this->validated($changes + array_intersect_key($before, self::DEFAULTS));
            $operator = $this->access->actor($actor);
            $this->config()->where('id', $row->id)->update([
                'config_json' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'business_version' => $v + 1, 'updated_at' => now(),
                'updated_by_legacy_id' => $operator['id'], 'updated_by_name' => $operator['name'],
            ]);
            $after = ['business_version' => $v + 1] + $data;
            $this->access->log($actor, 'save_annual_leave_rules', $row->id, ['before' => $before, 'after' => $after]);
            return $after;
        }, 3);
    }

    private function validated(array $data): array
    {
        $rules = [
            'tiers' => 'required|array|list|min:1|max:100',
            'tiers.*' => 'required|array:min_years,max_years,days,label',
            'tiers.*.min_years' => 'required|integer|between:0,998',
            'tiers.*.max_years' => 'required|integer|between:1,999',
            'tiers.*.days' => 'required|numeric|between:0,366|decimal:0,2',
            'tiers.*.label' => 'required|string|max:100',
            'work_years_source' => 'required|in:social_months,company_tenure,max_both',
            'denominator_mode' => 'required|in:actual_year_days,fixed_365',
            'decimals' => 'required|integer|in:1,2',
            'under_one_year_default' => 'required|in:personal_leave,no_leave',
            'duty_scheme' => 'required|in:scheme_a,scheme_b,scheme_c',
            'carryover_mode' => 'required|in:clear_year_end,extend_until,unlimited',
            'carryover_until' => 'required|date_format:m-d',
            'carryover_cap_days' => 'required|numeric|between:0,9999|decimal:0,2',
            'dingtalk_auto_deduct_from' => 'required|date_format:Y-m-d',
            'hours_per_day' => 'required|numeric|gt:0|max:24|decimal:0,2',
        ];
        foreach (self::DEFAULTS as $key => $default) {
            $rules[$key] ??= is_bool($default) ? 'required|boolean' : 'required|numeric|between:0,100|decimal:0,2';
        }
        $data = Validator::make($data, $rules)->validate();
        // 未覆盖的工龄和相互重叠的档位都会使同一员工因数组顺序不同而少算或多算。
        $lower = 0;
        foreach ($data['tiers'] as &$tier) {
            $tier['min_years'] = (int) $tier['min_years'];
            $tier['max_years'] = (int) $tier['max_years'];
            $tier['days'] = (float) $tier['days'];
            abort_if($tier['min_years'] !== $lower || $tier['max_years'] <= $lower, 422, '工龄档位须从 0 开始，连续且不得重叠。');
            $lower = $tier['max_years'];
        }
        unset($tier);
        abort_if($lower !== 999, 422, '最后一档上限须为 999，覆盖其余工龄。');
        foreach (self::DEFAULTS as $key => $default) {
            if (is_bool($default)) $data[$key] = (bool) $data[$key];
            if (is_float($default)) $data[$key] = (float) $data[$key];
        }
        $data['decimals'] = (int) $data['decimals'];
        return $data;
    }
}
