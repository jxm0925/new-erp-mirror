<?php

declare(strict_types=1);

namespace Database\Seeders;

use Database\Seeders\Support\RunsSafeSeed;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class ErpCrmSourceChannelSeeder extends Seeder
{
    use RunsSafeSeed;

    private function seed(): void
    {
        self::insertDefaults();
    }

    /** 迁移登记前已由扩展表入口预检。和安装 Seeder 共用补缺规则，保留人工改名、停用及部门配置。 */
    public static function insertDefaults(): void
    {
        // 空库迁移早于正式部门初始化。提前插入公司级渠道后，补缺规则会保留错误归属。
        if (! DB::table('erp_departments')->exists()) {
            return;
        }

        $salesB = ErpCrmStageTemplateSeeder::departmentScope('内贸销售B端');
        foreach ([
            ['SC001', '线上平台', null, true, 10],
            ['SC002', '线下咨询', $salesB, false, 20],
            ['SC003', '客户介绍', $salesB, false, 30],
            ['SC004', '展会活动', $salesB, false, 40],
            ['SC005', '主动开发', $salesB, false, 50],
            ['SC006', '其他', null, false, 60],
        ] as [$code, $name, $departmentIds, $requiresPlatformIdentity, $sort]) {
            $channels = DB::table('erp_crm_source_channels');
            if ($channels->where('code', $code)->orWhere('name', $name)->lockForUpdate()->exists()) {
                continue;
            }
            DB::table('erp_crm_source_channels')->insert([
                'code' => $code, 'name' => $name, 'department_legacy_ids' => $departmentIds,
                'requires_platform_identity' => $requiresPlatformIdentity, 'sort_order' => $sort, 'status' => 'enabled',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
