<?php

declare(strict_types=1);

use Database\Seeders\ErpDocumentNumberRuleSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->pretending()) return;

        $legacy = DB::table('erp_rbac_permissions')->where('type', 'menu')->whereRaw("TRIM(remark) <> ''");
        $hasGroup = Schema::hasColumn('erp_rbac_permissions', 'group_name');
        if ($hasGroup) $legacy->whereNull('group_name');
        if ((clone $legacy)->whereRaw('CHAR_LENGTH(remark) > 120')->exists()) {
            throw new RuntimeException('已有菜单分组超过 120 字，请先核对原备注，避免截断。');
        }

        // MySQL DDL 会隐式提交，重入只补缺列或扩宽旧定义，不收窄已有岗位编码。
        if (!$hasGroup) {
            Schema::table('erp_rbac_permissions', function (Blueprint $table) {
                $table->string('group_name', 120)->nullable()->after('icon');
            });
        }
        if (Schema::getColumnType('erp_business_staff', 'staff_type', true) === 'varchar(30)') {
            Schema::table('erp_business_staff', function (Blueprint $table) {
                $table->string('staff_type', 40)->charset('utf8mb4')->collation('utf8mb4_unicode_ci')->change();
            });
        }

        DB::transaction(function () use ($legacy) {
            $legacy->whereNull('group_name')->update(['group_name' => DB::raw('remark')]);
            foreach ([
                ['auth', 'sso_role_mapping', '单点登录组名与角色映射', config('sso.role_mapping')],
                ['org', 'business_staff_types', '业务员岗位类型', config('business_staff.types')],
            ] as [$group, $key, $description, $value]) {
                $identity = ['setting_group' => $group, 'setting_key' => $key];
                if (DB::table('erp_system_settings')->where($identity)->lockForUpdate()->exists()) continue;
                if (!$value) throw new RuntimeException("缺少 {$key} 初始配置，请刷新配置缓存。");
                DB::table('erp_system_settings')->insert($identity + [
                    'description' => $description,
                    'setting_value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            ErpDocumentNumberRuleSeeder::insertMissing();
        }, 3);
    }

    public function down(): void
    {
        throw new RuntimeException('导航分组、岗位与编号规则可能已在使用，禁止自动删除或缩短编码。');
    }
};
