<?php

namespace Database\Seeders;

use Database\Seeders\Support\SeedSafety;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        SeedSafety::assertSchema();

        // 基础资料仍整体提交，任一项失败都回滚本阶段。
        DB::transaction(function (): void {
            $this->call([
                ErpRbacSeeder::class,
                ErpOfficialUsersSeeder::class,
                ErpAnnualLeaveBaselineSeeder::class,
                ErpApprovalConfigurationSeeder::class,
                // 已批准的分类及供应商基础资料依赖编号规则。
                ErpDocumentNumberRuleSeeder::class,
                ErpApprovedMasterDataSeeder::class,
                ErpApprovedWarehouseSeeder::class,
                ErpApprovedSalesReferenceSeeder::class,
                ErpBusinessLineSeeder::class,
                ErpCrmCustomerPoolSeeder::class,
                ErpCrmSourceChannelSeeder::class,
                ErpCrmStageTemplateSeeder::class,
                ErpRegionSeeder::class,
                ErpFinanceReferenceSeeder::class,
                ErpProductionCatalogSeeder::class,
                ErpApprovedProductionOperationSeeder::class,
                ErpSalesReferenceSeeder::class,
                ErpStandardUnitSeeder::class,
                ErpPackagingWoodMaterialSeeder::class,
                ErpWeldingMaterialSeeder::class,
            ]);
        });

        // 主档按依赖顺序独立提交，避免外层事务干扰各自的死锁重试和提交后回调。
        $this->call([
            ErpWarehouseWorkbookMaterialSeeder::class,
            ErpHistoricalSalesSkuSeeder::class,
            ErpFinishedGoodsSkuActivationSeeder::class,
            ErpStandardProductBomSeeder::class,
        ]);

        $this->command?->info('基础资料、仓库物料、商品/SKU、成品激活及标品 BOM 已全部初始化完成。');
    }
}
