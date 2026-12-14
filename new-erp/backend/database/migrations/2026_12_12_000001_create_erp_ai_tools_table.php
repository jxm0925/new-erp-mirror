<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_ai_tools';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_ai_tools` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(600) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `source_type` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL,
  `connector_id` bigint unsigned DEFAULT NULL,
  `remote_tool_name` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `security_level` varchar(8) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'L2',
  `required_permissions_json` json DEFAULT NULL,
  `parameters_schema_json` json DEFAULT NULL,
  `config_json` json DEFAULT NULL,
  `encrypted_secrets` longtext COLLATE utf8mb4_unicode_ci,
  `secret_masks_json` json DEFAULT NULL,
  `allow_external_mcp` tinyint(1) NOT NULL DEFAULT '0',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `sort_order` int unsigned NOT NULL DEFAULT '100',
  `business_version` int unsigned NOT NULL DEFAULT '1',
  `created_by_legacy_id` bigint unsigned DEFAULT NULL,
  `created_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_by_legacy_id` bigint unsigned DEFAULT NULL,
  `updated_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_ai_tools_code_unique` (`code`),
  KEY `erp_ai_tools_source_enabled_idx` (`source_type`,`enabled`),
  KEY `erp_ai_tools_connector_idx` (`connector_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
