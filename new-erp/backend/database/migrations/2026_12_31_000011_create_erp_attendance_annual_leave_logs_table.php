<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_attendance_annual_leave_logs';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_attendance_annual_leave_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `leave_year` smallint unsigned NOT NULL,
  `user_legacy_id` bigint unsigned NOT NULL,
  `user_name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `department_legacy_id` bigint unsigned DEFAULT NULL,
  `department_name` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `change_type` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `change_days` decimal(8,2) NOT NULL,
  `balance_after` decimal(8,2) NOT NULL,
  `effective_date` date NOT NULL,
  `reason` varchar(300) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_type` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_id` bigint unsigned DEFAULT NULL,
  `source_key` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `meta_json` json DEFAULT NULL,
  `operator_id` bigint unsigned DEFAULT NULL,
  `operator_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_annual_logs_source_key` (`source_key`),
  KEY `idx_annual_logs_user_year` (`user_legacy_id`,`leave_year`,`id`),
  KEY `idx_annual_logs_dept_year` (`department_legacy_id`,`leave_year`),
  KEY `idx_annual_logs_type_date` (`change_type`,`effective_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
