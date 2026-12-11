<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_ai_sessions';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_ai_sessions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `session_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_legacy_id` bigint unsigned NOT NULL,
  `user_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `agent_id` bigint unsigned DEFAULT NULL,
  `agent_code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'general',
  `agent_name_snapshot` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `security_level` varchar(8) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'L2',
  `title` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '新对话',
  `context_ref_type` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `context_ref_id` bigint unsigned DEFAULT NULL,
  `context_label` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `message_count` int unsigned NOT NULL DEFAULT '0',
  `is_archived` tinyint(1) NOT NULL DEFAULT '0',
  `archive_oss_key` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `archived_at` timestamp NULL DEFAULT NULL,
  `last_message_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_ai_sessions_no_unique` (`session_no`),
  KEY `erp_ai_sessions_user_last_idx` (`user_legacy_id`,`deleted_at`,`last_message_at`),
  KEY `erp_ai_sessions_security_user_idx` (`security_level`,`user_legacy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
