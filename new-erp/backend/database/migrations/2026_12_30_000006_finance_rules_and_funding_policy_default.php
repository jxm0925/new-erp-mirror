<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const POLICIES = 'erp_sales_funding_policies';

    public function up(): void
    {
        if (!Schema::hasColumn(self::POLICIES, 'is_default')) {
            Schema::table(self::POLICIES, function (Blueprint $table) {
                $table->boolean('is_default')->default(false)->after('status');
            });
        }

        // 字典编码上限为 40。账户、收付款草稿和手续费事实必须都能无损保存同一编码。
        // DDL 可能在登记前中断，只扩展原来的 30 位字段，不缩短已有字段。
        foreach ([
            ['erp_finance_accounts', 'account_type', 'NOT NULL'],
            ['erp_finance_cash_documents', 'platform_fee_type', 'DEFAULT NULL'],
            ['erp_finance_platform_fees', 'fee_type', "NOT NULL DEFAULT 'platform'"],
        ] as [$table, $column, $attributes]) {
            if (Schema::getColumnType($table, $column, true) === 'varchar(30)') {
                DB::statement("ALTER TABLE `$table` MODIFY `$column` varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci $attributes");
            }
        }

        if (DB::connection()->pretending()) return;
        DB::transaction(function () {
            $active = DB::table(self::POLICIES)->where('status', 'enabled')->orderBy('id')->lockForUpdate()->get();
            if ($active->isNotEmpty() && !$active->contains('is_default', 1)) {
                $default = $active->firstWhere('policy_code', 'FULL_PREPAY') ?? $active->first();
                DB::table(self::POLICIES)->where('is_default', true)->update(['is_default' => false]);
                DB::table(self::POLICIES)->where('id', $default->id)->update(['is_default' => true]);
            }

            $now = now();
            foreach ($this->defaults() as $key => $value) {
                $identity = ['setting_group' => 'finance_rules', 'setting_key' => $key];
                if (DB::table('erp_system_settings')->where($identity)->lockForUpdate()->first()) continue;
                DB::table('erp_system_settings')->insert($identity + [
                    'setting_value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
    }

    private function defaults(): array
    {
        return [
            'invoice_amount_limit' => ['enabled' => true, 'max_amount_base_currency' => '1000000.00'],
            'tax_rates' => [0, 1, 3, 6, 9, 13],
            'default_purchase_tax_rate' => 13,
            'finance_account_types' => [
                ['code' => 'bank', 'label' => '银行账户', 'enabled' => true, 'is_system' => true, 'sort_order' => 10],
                ['code' => 'cash', 'label' => '现金账户', 'enabled' => true, 'is_system' => true, 'sort_order' => 20],
                ['code' => 'platform', 'label' => '线上平台账户', 'enabled' => true, 'is_system' => true, 'sort_order' => 30],
                ['code' => 'other', 'label' => '其他账户', 'enabled' => true, 'is_system' => true, 'sort_order' => 40],
            ],
            'finance_fee_types' => [
                ['code' => 'platform', 'label' => '平台手续费', 'enabled' => true, 'is_system' => true, 'sort_order' => 10],
                ['code' => 'bank', 'label' => '银行手续费', 'enabled' => true, 'is_system' => true, 'sort_order' => 20],
                ['code' => 'other', 'label' => '其他手续费', 'enabled' => true, 'is_system' => true, 'sort_order' => 30],
            ],
            'payment_request_ledger_posting' => ['enabled' => false, 'default_checked' => true, 'allow_dingtalk_auto_post' => false],
        ];
    }

    public function down(): void
    {
        throw new RuntimeException('财务规则及默认付款条件已参与单据处理，不能自动移除配置或缩短类型编码。');
    }
};
