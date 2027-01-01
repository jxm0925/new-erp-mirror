<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_attendance_duty_schedules';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_attendance_duty_schedules` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `department_legacy_id` bigint unsigned NOT NULL,
  `duty_date` date NOT NULL,
  `user_legacy_id` bigint unsigned NOT NULL,
  `user_name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_department_name` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `duty_role` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `campaign_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `override_comp_days` decimal(6,2) DEFAULT NULL,
  `override_early_leave_minutes` smallint unsigned DEFAULT NULL,
  `rule_id` bigint unsigned DEFAULT NULL,
  `computed_comp_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `comp_settled` tinyint(1) NOT NULL DEFAULT '0',
  `comp_settled_at` timestamp NULL DEFAULT NULL,
  `remark` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_by_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_by` bigint unsigned DEFAULT NULL,
  `updated_by_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `lock_version` int unsigned NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_att_schedule_department_date_user_role` (`department_legacy_id`,`duty_date`,`user_legacy_id`,`duty_role`),
  KEY `idx_att_schedule_user_date` (`user_legacy_id`,`duty_date`),
  KEY `idx_att_schedule_department_date` (`department_legacy_id`,`duty_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
