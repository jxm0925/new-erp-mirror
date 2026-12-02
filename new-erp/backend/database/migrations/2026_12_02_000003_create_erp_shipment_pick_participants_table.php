<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_shipment_pick_participants';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_shipment_pick_participants` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `pick_task_id` bigint unsigned NOT NULL,
  `employee_legacy_id` bigint unsigned NOT NULL,
  `employee_name_snapshot` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `role` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `selected_by_legacy_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_shipment_pick_participant_unique` (`pick_task_id`,`employee_legacy_id`),
  CONSTRAINT `erp_shipment_pick_participants_task_id_foreign` FOREIGN KEY (`pick_task_id`) REFERENCES `erp_shipment_pick_tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
