<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_attendance_daily_records';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_attendance_daily_records` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_legacy_id` bigint unsigned NOT NULL,
  `user_name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `department_legacy_id` bigint unsigned DEFAULT NULL,
  `department_name` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dingtalk_userid` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `work_date` date NOT NULL,
  `day_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'workday',
  `season_code` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `base_work_start` varchar(8) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `base_work_end` varchar(8) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `effective_work_start` varchar(8) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `effective_work_end` varchar(8) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `first_check_in` timestamp NULL DEFAULT NULL,
  `last_check_out` timestamp NULL DEFAULT NULL,
  `span_hours` decimal(6,2) DEFAULT NULL,
  `outside_count` smallint unsigned NOT NULL DEFAULT '0',
  `leave_hours` decimal(6,2) NOT NULL DEFAULT '0.00',
  `leave_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `overtime_workday_hours` decimal(6,2) NOT NULL DEFAULT '0.00',
  `overtime_rest_hours` decimal(6,2) NOT NULL DEFAULT '0.00',
  `overtime_holiday_hours` decimal(6,2) NOT NULL DEFAULT '0.00',
  `trip_hours` decimal(6,2) NOT NULL DEFAULT '0.00',
  `out_hours` decimal(6,2) NOT NULL DEFAULT '0.00',
  `duty_role` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `duty_schedule_id` bigint unsigned DEFAULT NULL,
  `duty_rule_id` bigint unsigned DEFAULT NULL,
  `duty_rule_version` int unsigned DEFAULT NULL,
  `status` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'normal',
  `status_label` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '正常',
  `exempt_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `punches_json` json DEFAULT NULL,
  `approvals_json` json DEFAULT NULL,
  `raw_snapshot_json` json DEFAULT NULL,
  `manual_status` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `manual_remark` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `verified_by` bigint unsigned DEFAULT NULL,
  `verified_by_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `verified_at` timestamp NULL DEFAULT NULL,
  `synced_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_att_daily_user_date` (`user_legacy_id`,`work_date`),
  KEY `idx_att_daily_date_department` (`work_date`,`department_legacy_id`),
  KEY `idx_att_daily_department_date_status` (`department_legacy_id`,`work_date`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
