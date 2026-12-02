<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_shipment_pick_labor_sessions';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_shipment_pick_labor_sessions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `pick_task_id` bigint unsigned NOT NULL,
  `employee_legacy_id` bigint unsigned NOT NULL,
  `status` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `started_at` timestamp NOT NULL,
  `ended_at` timestamp NULL DEFAULT NULL,
  `actual_labor_minutes` decimal(12,2) NOT NULL DEFAULT '0.00',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `active_employee_legacy_id` bigint unsigned GENERATED ALWAYS AS ((case when (`status` = _utf8mb4'ACTIVE') then `employee_legacy_id` else NULL end)) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_pick_labor_one_active_employee_uq` (`active_employee_legacy_id`),
  KEY `erp_pick_labor_actor_idx` (`pick_task_id`,`employee_legacy_id`,`status`),
  KEY `erp_pick_labor_employee_status_idx` (`employee_legacy_id`,`status`,`started_at`),
  CONSTRAINT `erp_shipment_pick_labor_sessions_task_id_foreign` FOREIGN KEY (`pick_task_id`) REFERENCES `erp_shipment_pick_tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
