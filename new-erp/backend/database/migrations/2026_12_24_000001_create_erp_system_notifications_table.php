<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_system_notifications';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_system_notifications` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `event_group_key` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dedup_key` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `recipient_user_id` bigint unsigned NOT NULL,
  `category` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `level` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'warning',
  `title` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `content` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `business_type` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `business_id` bigint unsigned DEFAULT NULL,
  `business_no` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `target_route` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `action_label` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `extra_payload` json DEFAULT NULL,
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'unread',
  `notified_at` timestamp NOT NULL,
  `read_at` timestamp NULL DEFAULT NULL,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_dedup_key` (`dedup_key`),
  KEY `idx_recipient_status_time` (`recipient_user_id`,`status`,`notified_at`),
  KEY `idx_recipient_category_time` (`recipient_user_id`,`category`,`notified_at`),
  KEY `idx_event_group` (`event_group_key`),
  KEY `idx_business_category_status` (`business_type`,`business_id`,`category`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
