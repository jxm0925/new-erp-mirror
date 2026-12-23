<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_payment_requests';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_payment_requests` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `request_no` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'erp',
  `dingtalk_instance_id` varchar(128) COLLATE utf8mb4_bin DEFAULT NULL,
  `dingtalk_business_id` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dingtalk_process_code` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dingtalk_template_name` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `channel` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `platform_name` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expense_category` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payment_entity` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL,
  `invoice_entity` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL,
  `invoice_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `invoice_status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `invoice_no` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `invoice_remark` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `invoice_updated_by` bigint unsigned DEFAULT NULL,
  `invoice_updated_at` timestamp NULL DEFAULT NULL,
  `amount` decimal(18,2) NOT NULL,
  `paid_amount` decimal(18,2) DEFAULT NULL,
  `refunded_amount` decimal(18,2) NOT NULL DEFAULT '0.00',
  `currency` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'CNY',
  `status` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending_pay',
  `is_urgent` tinyint(1) NOT NULL DEFAULT '0',
  `urgent_deadline` timestamp NULL DEFAULT NULL,
  `urgent_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `need_receipt` tinyint(1) NOT NULL DEFAULT '1',
  `related_type` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `related_id` bigint unsigned DEFAULT NULL,
  `related_label` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `payload_json` json DEFAULT NULL,
  `duplicate_fingerprint` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `applicant_id` bigint unsigned NOT NULL,
  `applicant_name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `department_name` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pay_account_id` bigint unsigned DEFAULT NULL,
  `pay_account_name` varchar(160) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `paid_by` bigint unsigned DEFAULT NULL,
  `paid_by_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `paid_at` timestamp NULL DEFAULT NULL,
  `pay_remark` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `return_reason` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reject_reason` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rejected_by` bigint unsigned DEFAULT NULL,
  `rejected_by_name` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rejected_at` timestamp NULL DEFAULT NULL,
  `withdrawn_at` timestamp NULL DEFAULT NULL,
  `lock_version` int unsigned NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_request_no` (`request_no`),
  UNIQUE KEY `uq_payment_request_dingtalk_instance` (`dingtalk_instance_id`),
  KEY `idx_payment_request_queue` (`status`,`is_urgent`,`id`),
  KEY `idx_payment_request_channel` (`channel`,`status`),
  KEY `idx_payment_request_applicant` (`applicant_id`,`status`),
  KEY `idx_payment_request_source` (`source_type`),
  KEY `idx_payment_request_invoice` (`invoice_status`),
  KEY `idx_payment_request_duplicate` (`duplicate_fingerprint`,`created_at`),
  KEY `idx_payment_request_channel_amount` (`channel`,`amount`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
