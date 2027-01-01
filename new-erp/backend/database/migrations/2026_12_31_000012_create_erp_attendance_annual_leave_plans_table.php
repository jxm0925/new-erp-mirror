<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_attendance_annual_leave_plans';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_attendance_annual_leave_plans` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `leave_year` smallint unsigned NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
  `respect_personal_rest_days` tinyint(1) NOT NULL DEFAULT '1',
  `day_modes_json` json NOT NULL,
  `rule_snapshot_json` json DEFAULT NULL,
  `summary_json` json DEFAULT NULL,
  `business_version` int unsigned NOT NULL DEFAULT '1',
  `committed_at` timestamp NULL DEFAULT NULL,
  `committed_by` bigint unsigned DEFAULT NULL,
  `committed_by_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reverted_at` timestamp NULL DEFAULT NULL,
  `reverted_by` bigint unsigned DEFAULT NULL,
  `reverted_by_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `created_by_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_annual_plans_year_status` (`leave_year`,`status`),
  KEY `idx_annual_plans_dates` (`start_date`,`end_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
