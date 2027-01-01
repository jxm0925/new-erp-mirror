<?php

namespace Database\Seeders;

use App\Services\Erp\Crm\CrmDepartmentScope;
use Database\Seeders\Support\RunsSafeSeed;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ErpCrmCustomerPoolSeeder extends Seeder
{
    use RunsSafeSeed;

    private function seed(): void
    {
        $salesC = ErpCrmStageTemplateSeeder::departmentScope('内贸销售C端');
        $defaults = ['NEW_FAST_4H' => 'lead', 'PUSH_48H' => 'opportunity', 'DELIVERY_TRACK' => 'customer'];
        $rows = [
            ['OTHERS', '其他', 'lead', ['lead', 'opportunity', 'customer'], []],
            ['NEW_FAST_4H', '新线索4小时快转池', 'lead', ['lead'], ['新线索快转池']],
            ['WEEKLY_PUSH', '本周推进池', 'lead', ['lead', 'opportunity'], ['本周跟进池']],
            ['MONTHLY_NURTURE', '本月培育池', 'lead', ['lead', 'opportunity'], ['本月跟进池']],
            ['WATCH_LIST', '观察池', 'lead', ['lead', 'opportunity'], []],
            ['OLD_LEAD_WAKE', '老线索唤醒池', 'lead', ['lead'], ['老线索补位池', '老客户唤醒池']],
            ['CLOSE_TODAY', '今日成交池', 'opportunity', ['opportunity', 'lead'], []],
            ['CLOSE_TOMORROW', '明日成交池', 'opportunity', ['opportunity', 'lead'], []],
            ['PUSH_48H', '48小时推进池', 'opportunity', ['opportunity', 'lead'], []],
            ['BACKUP_POOL', '补位客户池', 'opportunity', ['opportunity', 'lead'], ['补位池']],
            ['DELIVERY_TRACK', '交付跟踪/发货池', 'customer', ['customer', 'opportunity'], ['发货池']],
            ['REPEAT_REFERRAL', '老客户转介绍/复购池', 'customer', ['customer', 'opportunity'], ['老客户转介绍/复购']],
            ['AFTERSALES_UPSELL', '售后转机会池', 'customer', ['customer', 'opportunity'], ['售后转机会']],
        ];
        foreach ($rows as $index => [$code, $name, $group, $scopes, $aliases]) {
            $existing = DB::table('erp_crm_customer_pools')->where('pool_code', $code)->orWhere('pool_name', $name)
                ->lockForUpdate()->first();
            $scope = $defaults[$code] ?? null;
            $departments = $code === 'OTHERS' ? null : $salesC;
            // NULL 表示尚未初始化，[] 表示人工撤销。仅补同部门仍无默认池的范围，不能挤掉已配置的新默认。
            if ($existing && (!$scope || $existing->pool_code !== $code || $existing->default_scopes !== null
                || $existing->status !== 'enabled' || !in_array($scope, json_decode($existing->applicable_scopes, true, flags: JSON_THROW_ON_ERROR), true))) {
                continue;
            }
            $ids = CrmDepartmentScope::ids($existing ? $existing->department_legacy_ids : $departments);
            $hasDefault = $scope && DB::table('erp_crm_customer_pools')->where('status', 'enabled')
                ->whereJsonContains('default_scopes', $scope)->lockForUpdate()->pluck('department_legacy_ids')
                ->contains(fn ($value) => CrmDepartmentScope::ids($value) === $ids);
            $defaultScopes = $scope && !$hasDefault ? json_encode([$scope], JSON_THROW_ON_ERROR) : null;
            if ($existing) {
                if ($defaultScopes !== null) {
                    DB::table('erp_crm_customer_pools')->where('id', $existing->id)->update(['default_scopes' => $defaultScopes]);
                }
                continue;
            }
            DB::table('erp_crm_customer_pools')->insert([
                'pool_code' => $code, 'pool_name' => $name, 'group_code' => $group,
                'applicable_scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
                'default_scopes' => $defaultScopes,
                'department_legacy_ids' => $departments,
                'legacy_aliases' => json_encode($aliases, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'sort_order' => $index * 10, 'status' => 'enabled', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
