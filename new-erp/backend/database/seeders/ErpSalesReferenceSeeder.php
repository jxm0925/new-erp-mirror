<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Database\Seeders\Support\RunsSafeSeed;
use Database\Seeders\Support\SeedSafety;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ErpSalesReferenceSeeder extends Seeder
{
    use RunsSafeSeed;

    private function seed(): void
    {
        if (!DB::table('erp_sales_channels')->where('channel_code', 'OFFLINE_DIRECT')->exists()
            && DB::table('erp_sales_channels')->where('is_default', true)->exists()) {
            throw new \RuntimeException('已有默认销售渠道，不能自动补入第二个默认渠道；请通过渠道维护明确配置。');
        }

        if (!Schema::hasColumn('erp_sales_funding_policies', 'is_default')) {
            throw new \RuntimeException('请先执行付款条件默认标记迁移。');
        }

        // 内置编码仅用于幂等补缺。新渠道继承启用中的默认条款，不能重置管理员已选的账期策略。
        $this->upsert('erp_sales_funding_policies', ['policy_code' => 'FULL_PREPAY'], [
            'policy_name' => '全额预付',
            'policy_type' => 'full_prepay',
            'production_threshold_type' => 'ratio',
            'production_threshold_value' => 1,
            'shipment_requires_full_payment' => true,
            'status' => 'enabled',
        ]);

        $this->upsert('erp_sales_funding_policies', ['policy_code' => 'CONTRACT_INSTALLMENT'], [
            'policy_name' => '合同分次收款',
            'policy_type' => 'installment_contract',
            'production_threshold_type' => 'ratio',
            'production_threshold_value' => 0.3,
            'shipment_requires_full_payment' => true,
            'status' => 'enabled',
        ]);

        $default = DB::table('erp_sales_funding_policies')->where('status', 'enabled')
            ->orderByDesc('is_default')->orderBy('id')->lockForUpdate()->first();
        if (!$default) throw new \RuntimeException('没有启用中的付款条件，请先通过付款条件维护明确配置。');
        if (!$default->is_default) {
            DB::table('erp_sales_funding_policies')->where('id', $default->id)->update(['is_default' => true]);
        }

        // 合同渠道仍沿用其专属分期条款，只在新建渠道时校验，避免改变已有人工配置。
        if (!DB::table('erp_sales_channels')->where('channel_code', 'OFFLINE_CONTRACT')->exists()
            && !DB::table('erp_sales_funding_policies')->where('policy_code', 'CONTRACT_INSTALLMENT')
                ->where('policy_type', 'installment_contract')->where('status', 'enabled')->exists()) {
            throw new \RuntimeException('新合同渠道引用的付款条件类型或状态冲突，请先核对合同分次收款。');
        }

        if (Schema::hasTable('erp_sales_channels')) {
            $this->upsert('erp_sales_channels', ['channel_code' => 'OFFLINE_DIRECT'], [
                'channel_name' => '线下直营',
                'channel_type' => 'offline_direct',
                'transaction_mode' => 'cash_sale',
                'default_funding_policy_code' => $default->policy_code,
                'requires_external_order_no' => false,
                'is_default' => true,
                'status' => 'enabled',
                'sort' => 10,
            ]);

            $this->upsert('erp_sales_channels', ['channel_code' => 'OFFLINE_CONTRACT'], [
                'channel_name' => '线下合同',
                'channel_type' => 'offline_direct',
                'transaction_mode' => 'contract',
                'default_funding_policy_code' => 'CONTRACT_INSTALLMENT',
                'requires_external_order_no' => false,
                'is_default' => false,
                'status' => 'enabled',
                'sort' => 20,
            ]);

            $this->upsert('erp_sales_channels', ['channel_code' => 'ONLINE_PLATFORM'], [
                'channel_name' => '线上平台',
                'channel_type' => 'online_platform',
                'transaction_mode' => 'online_prepay',
                'default_funding_policy_code' => $default->policy_code,
                'requires_external_order_no' => true,
                'is_default' => false,
                'status' => 'enabled',
                'sort' => 30,
            ]);
        }
    }

    private function upsert(string $table, array $key, array $values): void
    {
        SeedSafety::insertMissing($table, $key, $values);
    }
}
