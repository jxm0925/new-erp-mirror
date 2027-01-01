<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_attendance_comp_leave_logs';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_attendance_comp_leave_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_legacy_id` bigint unsigned NOT NULL,
  `user_name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `department_legacy_id` bigint unsigned DEFAULT NULL,
  `department_name` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `change_type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `change_days` decimal(6,2) NOT NULL,
  `balance_after` decimal(8,2) NOT NULL,
  `source_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `source_id` bigint unsigned DEFAULT NULL,
  `source_key` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `work_date` date DEFAULT NULL,
  `rule_id` bigint unsigned DEFAULT NULL,
  `expires_at` date DEFAULT NULL,
  `reason` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `operator_id` bigint unsigned DEFAULT NULL,
  `operator_name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_att_comp_source_key` (`source_key`),
  KEY `idx_att_comp_user_created` (`user_legacy_id`,`created_at`),
  KEY `idx_att_comp_department_created` (`department_legacy_id`,`created_at`),
  KEY `idx_att_comp_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
