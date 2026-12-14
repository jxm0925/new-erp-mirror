<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_ai_access_tokens';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_ai_access_tokens` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_prefix` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_legacy_id` bigint unsigned NOT NULL,
  `user_name_snapshot` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `channels_json` json NOT NULL,
  `max_security_level` varchar(8) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'L1',
  `allowed_tools_json` json NOT NULL,
  `rate_limit_per_min` int unsigned NOT NULL DEFAULT '30',
  `ip_whitelist_json` json DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `last_used_ip` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `revoked_at` timestamp NULL DEFAULT NULL,
  `revoked_by_legacy_id` bigint unsigned DEFAULT NULL,
  `revoked_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `business_version` int unsigned NOT NULL DEFAULT '1',
  `created_by_legacy_id` bigint unsigned DEFAULT NULL,
  `created_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_by_legacy_id` bigint unsigned DEFAULT NULL,
  `updated_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_ai_access_tokens_hash_unique` (`token_hash`),
  KEY `erp_ai_access_tokens_user_revoked_idx` (`user_legacy_id`,`revoked_at`),
  KEY `erp_ai_access_tokens_expires_idx` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
