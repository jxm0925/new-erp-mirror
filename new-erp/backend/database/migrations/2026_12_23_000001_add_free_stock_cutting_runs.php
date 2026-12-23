<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    // 保留已部署的迁移名及原升级路径。后续扩展会严格比对这份明细表定义，
    // 旧库的主表增量仍由下方 up 处理，新库主表初始定义已含该增量。
    public const TABLE = 'erp_mfg_cutting_run_inputs';
    public const ESTABLISHED_EXTENSION = true;
    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_mfg_cutting_run_inputs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `cutting_run_id` bigint unsigned NOT NULL,
  `client_command_id` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `item_id` bigint unsigned NOT NULL,
  `item_code` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `item_name` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL,
  `spec` varchar(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `model` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `material_grade` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `unit_name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `qty` decimal(18,4) NOT NULL,
  `picks` json NOT NULL,
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `cost_amount` decimal(18,4) NOT NULL DEFAULT '0.0000',
  `inventory_transaction_id` bigint unsigned DEFAULT NULL,
  `reversal_transaction_id` bigint unsigned DEFAULT NULL,
  `operator_legacy_id` bigint unsigned NOT NULL,
  `operator_name` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `revoked_by_legacy_id` bigint unsigned DEFAULT NULL,
  `revoked_at` timestamp NULL DEFAULT NULL,
  `remark` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mfg_cut_run_input_command_uq` (`cutting_run_id`,`client_command_id`),
  UNIQUE KEY `erp_mfg_cutting_run_inputs_inventory_transaction_id_unique` (`inventory_transaction_id`),
  UNIQUE KEY `erp_mfg_cutting_run_inputs_reversal_transaction_id_unique` (`reversal_transaction_id`),
  KEY `erp_mfg_cutting_run_inputs_item_id_foreign` (`item_id`),
  CONSTRAINT `erp_mfg_cutting_run_inputs_cutting_run_id_foreign` FOREIGN KEY (`cutting_run_id`) REFERENCES `erp_mfg_cutting_runs` (`id`),
  CONSTRAINT `erp_mfg_cutting_run_inputs_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `erp_items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public function up(): void
    {
        // 同一条 ALTER 保留原 BOM 外键和所有历史批次。MySQL 的 DDL 会单独提交，
        // 若后续建明细表失败，重试时不重复改动父表。
        if (!Schema::hasColumn('erp_mfg_cutting_runs', 'mode')) {
            DB::statement(<<<'SQL'
                ALTER TABLE erp_mfg_cutting_runs
                    MODIFY bom_id BIGINT UNSIGNED NULL,
                    ADD mode VARCHAR(24) NOT NULL DEFAULT 'bom',
                    ADD output_qty DECIMAL(18,4) NOT NULL DEFAULT 0,
                    ADD output_unit_name VARCHAR(30) NULL,
                    ADD output_warehouse_id BIGINT UNSIGNED NULL,
                    ADD output_location_id BIGINT UNSIGNED NULL,
                    ADD inventory_receipt_transaction_id BIGINT UNSIGNED NULL
                SQL);
        }
        if (!Schema::hasColumns('erp_mfg_cutting_runs', ['output_qty', 'output_unit_name', 'output_warehouse_id',
            'output_location_id', 'inventory_receipt_transaction_id'])) {
            throw new RuntimeException('集中开料主表字段不完整，请核对已有结构。');
        }

        Schema::create('erp_mfg_cutting_run_inputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cutting_run_id')->constrained('erp_mfg_cutting_runs');
            $table->string('client_command_id', 120)->collation('utf8mb4_bin');
            $table->unique(['cutting_run_id', 'client_command_id'], 'mfg_cut_run_input_command_uq');
            $table->foreignId('item_id')->constrained('erp_items');
            $table->string('item_code', 80);
            $table->string('item_name', 160);
            $table->string('spec')->nullable();
            $table->string('model', 100)->nullable();
            $table->string('material_grade', 80)->nullable();
            $table->string('unit_name', 80);
            $table->decimal('qty', 18, 4);
            $table->json('picks');
            $table->string('status', 20)->default('active');
            $table->decimal('cost_amount', 18, 4)->default(0);
            $table->unsignedBigInteger('inventory_transaction_id')->nullable()->unique();
            $table->unsignedBigInteger('reversal_transaction_id')->nullable()->unique();
            $table->unsignedBigInteger('operator_legacy_id');
            $table->string('operator_name', 120);
            $table->unsignedBigInteger('revoked_by_legacy_id')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('remark', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('集中开料已关联库存流水，禁止自动删除历史实耗或收紧 BOM 约束。');
    }
};
