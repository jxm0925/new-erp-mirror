<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_operation_notes';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_operation_notes` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `note_source` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scope_type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scope_id` bigint unsigned NOT NULL,
  `operation_key` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `operation_id` bigint unsigned DEFAULT NULL,
  `operation_name_snapshot` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sales_order_id` bigint unsigned DEFAULT NULL,
  `sales_order_line_id` bigint unsigned DEFAULT NULL,
  `work_order_id` bigint unsigned DEFAULT NULL,
  `shipment_id` bigint unsigned DEFAULT NULL,
  `content` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `previous_content` text COLLATE utf8mb4_unicode_ci,
  `change_reason` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_modified` tinyint(1) NOT NULL DEFAULT '0',
  `revision_count` int unsigned NOT NULL DEFAULT '1',
  `revision_history` json DEFAULT NULL,
  `created_by_legacy_id` bigint unsigned DEFAULT NULL,
  `created_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_by_legacy_id` bigint unsigned DEFAULT NULL,
  `updated_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_operation_notes_scope_unique` (`note_source`,`scope_type`,`scope_id`,`operation_key`),
  KEY `erp_operation_notes_order_line_idx` (`sales_order_id`,`sales_order_line_id`),
  KEY `erp_operation_notes_work_order_idx` (`work_order_id`),
  KEY `erp_operation_notes_shipment_idx` (`shipment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
