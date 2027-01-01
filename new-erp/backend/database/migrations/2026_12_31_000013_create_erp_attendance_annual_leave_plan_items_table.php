<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_attendance_annual_leave_plan_items';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_attendance_annual_leave_plan_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `plan_id` bigint unsigned NOT NULL,
  `user_legacy_id` bigint unsigned NOT NULL,
  `user_name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `department_legacy_id` bigint unsigned DEFAULT NULL,
  `department_name` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rest_mode` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'sunday_only',
  `rest_label` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `work_years` decimal(6,2) NOT NULL DEFAULT '0.00',
  `statutory_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `company_annual_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `personal_rest_exempt_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `person_base_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `duty_primary_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `duty_secondary_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `duty_dates_json` json DEFAULT NULL,
  `duty_annual_offset_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `duty_comp_credit_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `auto_deduct_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `manual_deduct_days` decimal(6,2) DEFAULT NULL,
  `final_deduct_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `under_one_year_action` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'deduct_annual',
  `personal_leave_days` decimal(6,2) NOT NULL DEFAULT '0.00',
  `is_overdraft` tinyint(1) NOT NULL DEFAULT '0',
  `remark` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_annual_plan_item_user` (`plan_id`,`user_legacy_id`),
  KEY `idx_annual_plan_items_user` (`user_legacy_id`),
  CONSTRAINT `fk_annual_plan_items_plan` FOREIGN KEY (`plan_id`) REFERENCES `erp_attendance_annual_leave_plans` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
