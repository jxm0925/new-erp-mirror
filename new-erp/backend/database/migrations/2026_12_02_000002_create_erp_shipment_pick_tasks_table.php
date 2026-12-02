<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_shipment_pick_tasks';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_shipment_pick_tasks` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shipment_id` bigint unsigned NOT NULL,
  `shipment_line_id` bigint unsigned NOT NULL,
  `sales_order_id` bigint unsigned DEFAULT NULL,
  `sales_order_line_id` bigint unsigned DEFAULT NULL,
  `item_id` bigint unsigned NOT NULL,
  `warehouse_id` bigint unsigned DEFAULT NULL,
  `source_location_id` bigint unsigned DEFAULT NULL,
  `staging_location_id` bigint unsigned DEFAULT NULL,
  `planned_base_qty` decimal(18,8) NOT NULL,
  `picked_base_qty` decimal(18,8) NOT NULL DEFAULT '0.00000000',
  `scanned_snapshot` json DEFAULT NULL,
  `status` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'READY',
  `owner_legacy_id` bigint unsigned DEFAULT NULL,
  `claimed_at` timestamp NULL DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `performance_mode` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none',
  `performance_rate_snapshot` decimal(12,8) DEFAULT NULL,
  `piece_rate_snapshot` decimal(12,4) DEFAULT NULL,
  `formula_code_snapshot` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `formula_params_snapshot` json DEFAULT NULL,
  `business_version` int unsigned NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_shipment_pick_tasks_line_unique` (`shipment_line_id`),
  KEY `erp_shipment_pick_tasks_shipment_idx` (`shipment_id`,`status`),
  KEY `erp_shipment_pick_tasks_order_idx` (`sales_order_id`),
  CONSTRAINT `erp_shipment_pick_tasks_shipment_id_foreign` FOREIGN KEY (`shipment_id`) REFERENCES `erp_sales_shipments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `erp_shipment_pick_tasks_shipment_line_id_foreign` FOREIGN KEY (`shipment_line_id`) REFERENCES `erp_sales_shipment_lines` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
