<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_production_share_adjustments';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_production_share_adjustments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `sales_order_id` bigint unsigned NOT NULL,
  `source_type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_id` bigint unsigned NOT NULL,
  `version_no` int unsigned NOT NULL DEFAULT '1',
  `is_current` tinyint(1) NOT NULL DEFAULT '1',
  `current_key` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `owner_legacy_id` bigint unsigned DEFAULT NULL,
  `owner_share_ratio` decimal(9,8) DEFAULT NULL,
  `shares` json NOT NULL,
  `system_shares` json NOT NULL,
  `reason` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `adjusted_by_legacy_id` bigint unsigned NOT NULL,
  `adjusted_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp(6) NULL DEFAULT NULL,
  `updated_at` timestamp(6) NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_production_share_adjustments_current_key_unique` (`current_key`),
  UNIQUE KEY `erp_production_share_adjustments_version_unique` (`sales_order_id`,`source_type`,`source_id`,`version_no`),
  KEY `erp_production_share_adjustments_order_current_index` (`sales_order_id`,`is_current`),
  CONSTRAINT `erp_production_share_adjustments_sales_order_id_foreign` FOREIGN KEY (`sales_order_id`) REFERENCES `erp_sales_orders` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
