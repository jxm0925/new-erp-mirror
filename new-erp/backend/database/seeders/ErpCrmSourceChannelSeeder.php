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
        $names = ['SC001' => '线上平台', 'SC002' => '线下咨询', 'SC003' => '客户介绍',
            'SC004' => '展会活动', 'SC005' => '主动开发', 'SC006' => '其他'];
        foreach ($names as $code => $name) {
            $channels = DB::table('erp_crm_source_channels');
            if ($channels->where('code', $code)->orWhere('name', $name)->lockForUpdate()->exists()) {
                continue;
            }
            DB::table('erp_crm_source_channels')->insert([
                'code' => $code, 'name' => $name, 'department_legacy_ids' => null,
                'requires_platform_identity' => $code === 'SC001', 'sort_order' => (int) substr($code, 2) * 10,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
