<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_ai_data_sources';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_ai_data_sources` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `table_name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `allowed_fields_json` json NOT NULL,
  `field_labels_json` json DEFAULT NULL,
  `amount_fields_json` json DEFAULT NULL,
  `required_permissions_json` json NOT NULL,
  `owner_column` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `soft_delete_column` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `default_order_column` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'id',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `business_version` int unsigned NOT NULL DEFAULT '1',
  `created_by_legacy_id` bigint unsigned DEFAULT NULL,
  `created_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_by_legacy_id` bigint unsigned DEFAULT NULL,
  `updated_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_ai_data_sources_code_unique` (`code`),
  UNIQUE KEY `erp_ai_data_sources_table_name_unique` (`table_name`),
  KEY `erp_ai_data_sources_enabled_index` (`enabled`),
  KEY `erp_ai_data_sources_deleted_at_index` (`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
