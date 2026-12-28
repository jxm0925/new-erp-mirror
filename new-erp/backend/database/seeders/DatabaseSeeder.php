<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Database\Seeders\Support\RunsSafeSeed;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    use RunsSafeSeed;

    /** 正式初始化使用已确认的基础资料，CRM 测试单据及其客户不随安装创建。 */
    private function seed(): void
    {
        $this->call([
            ErpRbacSeeder::class,
            ErpOfficialUsersSeeder::class,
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

        DB::afterCommit(function (): void {
            if (! $this->command) return;

            $this->command->newLine();
            $this->command->info('基础资料初始化完成。需要导入仓库物料、销售 SKU 和标品 BOM 时，在 backend 目录依次执行以下命令。');
            $this->command->line('1. 导入仓库物料和存放库位，图片直接使用清单中的 OSS 地址。');
            $this->command->line('php artisan db:seed --class='.class_basename(ErpWarehouseWorkbookMaterialSeeder::class));
            $this->command->line('2. 物料导入成功后，再导入成交 SKU 和默认物料关联。成品图片直接使用旧 ERP 原图网址。');
            $this->command->line('已导入旧版销售资料时，重跑下列命令会把物料 SKU 归到对应大类商品，并清理归并后无引用的旧种子商品。');
            $this->command->line('php artisan db:seed --class='.class_basename(ErpHistoricalSalesSkuSeeder::class));
            $this->command->line('3. 补齐成品物料及默认关系，启用销售 SKU。');
            $this->command->line('php artisan db:seed --class='.class_basename(ErpFinishedGoodsSkuActivationSeeder::class));
            $this->command->line('4. 补齐标品物料并导入 26.12 月标品 BOM，保留已有 V1.0。');
            $this->command->line('php artisan db:seed --class='.class_basename(ErpStandardProductBomSeeder::class));
        });
    }
}
