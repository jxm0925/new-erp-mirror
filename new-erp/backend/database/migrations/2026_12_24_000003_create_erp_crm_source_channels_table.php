<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;
use Database\Seeders\ErpCrmSourceChannelSeeder;
use Database\Seeders\ErpRbacSeeder;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_crm_source_channels';
    public const ESTABLISHED_EXTENSION = true;
    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_crm_source_channels` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `department_legacy_ids` json DEFAULT NULL,
  `requires_platform_identity` tinyint(1) NOT NULL DEFAULT '0',
  `sort_order` int NOT NULL DEFAULT '0',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'enabled',
  `remark` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` bigint unsigned DEFAULT NULL,
  `updated_by` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `erp_crm_source_channels_code_unique` (`code`),
  UNIQUE KEY `erp_crm_source_channels_name_unique` (`name`),
  KEY `idx_status_sort` (`status`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public function up(): void
    {
        $connection = $this->databaseConnection();
        if ($connection->pretending()) {
            $this->createEstablishedExtension();
            return;
        }

        // 新库的两个原始建表定义已经带列。旧库必须先核对两表只缺指定列，不能顺带修复其他漂移。
        // DDL 会单独提交，任一步中断后只补缺，后续仍由标准扩展入口严格复核整库和迁移记录。
        $definitions = self::definitions();
        $pdo = $connection->getPdo();
        $version = $pdo->query('SELECT VERSION()')->fetchColumn();
        $pending = [];
        foreach (['erp_crm_customer_pools' => ['applicable_scopes', 'legacy_aliases'],
            'erp_business_lines' => ['name', 'sort_order']] as $table => [$after, $next]) {
            $actual = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetchColumn(1);
            if (!str_contains($actual, '`department_legacy_ids`')) {
                // 只在列声明前插入，保留索引中同名字段，交给基线逐项比较。
                $offset = strpos($actual, "`{$next}`");
                if ($offset === false) throw new RuntimeException("缺少预期字段 {$table}.{$next}");
                $actual = substr_replace($actual, '`department_legacy_ids` json DEFAULT NULL, ', $offset, 0);
                $pending[] = "ALTER TABLE `{$table}` ADD COLUMN `department_legacy_ids` JSON DEFAULT NULL AFTER `{$after}`";
            }
            $definitions[$table]->assertEquivalent($actual, $version);
        }
        foreach ($pending as $sql) {
            $pdo->exec($sql);
        }

        $this->createEstablishedExtension();
        $connection->transaction(static function (): void {
            ErpCrmSourceChannelSeeder::insertDefaults();
            ErpRbacSeeder::installCrmSettings();
        });
    }
};
