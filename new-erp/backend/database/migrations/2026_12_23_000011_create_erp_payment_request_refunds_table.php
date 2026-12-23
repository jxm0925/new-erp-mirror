<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_payment_request_refunds';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_payment_request_refunds` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `payment_request_id` bigint unsigned NOT NULL,
  `refund_amount` decimal(18,2) NOT NULL,
  `refund_account_id` bigint unsigned DEFAULT NULL,
  `refund_account_name` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL,
  `refund_reason` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `refunded_at` timestamp NOT NULL,
  `operator_id` bigint unsigned DEFAULT NULL,
  `operator_name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_payment_request_refunds_request` (`payment_request_id`,`id`),
  CONSTRAINT `fk_payment_request_refunds_request` FOREIGN KEY (`payment_request_id`) REFERENCES `erp_payment_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
