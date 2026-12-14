<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_ai_connectors';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_ai_connectors` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `protocol` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'mcp_http',
  `endpoint_url` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `auth_type` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'bearer',
  `auth_header_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `encrypted_secrets` longtext COLLATE utf8mb4_unicode_ci,
  `secret_mask` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `timeout_sec` smallint unsigned NOT NULL DEFAULT '15',
  `allow_private_network` tinyint(1) NOT NULL DEFAULT '0',
  `discovered_tools_json` json DEFAULT NULL,
  `enabled_tools_json` json DEFAULT NULL,
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'disabled',
  `last_checked_at` timestamp NULL DEFAULT NULL,
  `last_check_ok` tinyint(1) DEFAULT NULL,
  `last_check_message` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `business_version` int unsigned NOT NULL DEFAULT '1',
  `created_by_legacy_id` bigint unsigned DEFAULT NULL,
  `created_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_by_legacy_id` bigint unsigned DEFAULT NULL,
  `updated_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_ai_connectors_code_unique` (`code`),
  KEY `erp_ai_connectors_status_protocol_idx` (`status`,`protocol`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
