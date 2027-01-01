<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_attendance_approval_records';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_attendance_approval_records` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `dingtalk_instance_id` varchar(128) COLLATE utf8mb4_bin NOT NULL,
  `dingtalk_business_id` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dingtalk_process_code` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `approval_type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `approval_type_label` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sub_type` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_legacy_id` bigint unsigned DEFAULT NULL,
  `user_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `department_legacy_id` bigint unsigned DEFAULT NULL,
  `department_name` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dingtalk_userid` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `start_time` timestamp NULL DEFAULT NULL,
  `end_time` timestamp NULL DEFAULT NULL,
  `duration_value` decimal(8,2) DEFAULT NULL,
  `duration_unit` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'COMPLETED',
  `result` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'agree',
  `create_time` timestamp NULL DEFAULT NULL,
  `finish_time` timestamp NULL DEFAULT NULL,
  `payload_json` json DEFAULT NULL,
  `comp_deducted` tinyint(1) NOT NULL DEFAULT '0',
  `synced_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_att_approval_instance` (`dingtalk_instance_id`),
  KEY `idx_att_approval_user_range` (`user_legacy_id`,`start_time`,`end_time`),
  KEY `idx_att_approval_type_finish` (`approval_type`,`finish_time`),
  KEY `idx_att_approval_department_start` (`department_legacy_id`,`start_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
