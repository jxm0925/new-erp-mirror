<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_dingtalk_user_bindings';

    public const ESTABLISHED_EXTENSION = true;

    public function up(): void
    {
        $this->createEstablishedExtension();
    }

    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_dingtalk_user_bindings` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_legacy_id` bigint unsigned NOT NULL,
  `dingtalk_userid` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `dingtalk_unionid` varchar(128) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dingtalk_name` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `dingtalk_mobile` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dingtalk_dept_names` json DEFAULT NULL,
  `bind_source` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'manual',
  `bound_by_legacy_id` bigint unsigned DEFAULT NULL,
  `bound_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `bound_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_dingtalk_user_bindings_user_legacy_id_unique` (`user_legacy_id`),
  UNIQUE KEY `erp_dingtalk_user_bindings_dingtalk_userid_unique` (`dingtalk_userid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const DECLARED_CHECKS = [];
};
