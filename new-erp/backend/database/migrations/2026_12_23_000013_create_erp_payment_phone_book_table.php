<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_payment_phone_book';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_payment_phone_book` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `phone_number` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `owner_name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `usage_label` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `carrier` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `default_amount` decimal(12,2) NOT NULL DEFAULT '100.00',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'enabled',
  `sort` int unsigned NOT NULL DEFAULT '0',
  `remark` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `updated_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_phone_book_number` (`phone_number`),
  KEY `idx_payment_phone_book_status` (`status`,`sort`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
