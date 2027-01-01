<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_employee_hr_profiles';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_employee_hr_profiles` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_legacy_id` bigint unsigned NOT NULL,
  `hire_date` date DEFAULT NULL,
  `resign_date` date DEFAULT NULL,
  `social_security_months` smallint unsigned DEFAULT NULL,
  `social_security_as_of` date DEFAULT NULL,
  `social_security_proof_disk` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `social_security_proof_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `social_security_proof_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `social_security_proof_mime` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `social_security_proof_size` int unsigned DEFAULT NULL,
  `hr_remark` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `business_version` int unsigned NOT NULL DEFAULT '1',
  `updated_by` bigint unsigned DEFAULT NULL,
  `updated_by_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_hr_profiles_user` (`user_legacy_id`),
  KEY `idx_hr_profiles_hire_date` (`hire_date`),
  KEY `idx_hr_profiles_resign_date` (`resign_date`),
  CONSTRAINT `fk_hr_profiles_user` FOREIGN KEY (`user_legacy_id`) REFERENCES `erp_legacy_admin_users` (`legacy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
