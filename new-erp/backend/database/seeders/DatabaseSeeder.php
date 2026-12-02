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
            ErpCrmStageTemplateSeeder::class,
            ErpRegionSeeder::class,
            ErpFinanceReferenceSeeder::class,
            ErpProductionCatalogSeeder::class,
            ErpApprovedProductionOperationSeeder::class,
            ErpSalesReferenceSeeder::class,
            ErpStandardUnitSeeder::class,
        ]);

        DB::afterCommit(function (): void {
            if (! $this->command) return;

            $this->command->newLine();
            $this->command->info('基础资料初始化完成。需要导入仓库物料和历史成交 SKU 时，在 backend 目录依次执行以下命令。');
            $this->command->line('1. 导入仓库物料、照片和存放库位。需配置阿里云 OSS，清点表已移动时用 ERP_WAREHOUSE_WORKBOOK 指定原文件。');
            $this->command->line('php artisan db:seed --class='.class_basename(ErpWarehouseWorkbookMaterialSeeder::class));
            $this->command->line('2. 物料导入成功后，再导入成交 SKU 和默认物料关联。图片使用 ASSET_URL 或 APP_URL 指向的后端地址。');
            if (blank(config('app.asset_url')) && config('app.url') === 'http://localhost') {
                $this->command->line('本机浏览器可在 PowerShell 中先设置以下图片地址。多人访问时请换成大家都能打开的后端地址。');
                $this->command->line("\$env:ASSET_URL = 'http://127.0.0.1:8011'");
            }
            $this->command->line('php artisan db:seed --class='.class_basename(ErpHistoricalSalesSkuSeeder::class));
        });
    }
}
