<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;
use Illuminate\Database\Connection;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public const TABLE = 'erp_system_settings';
    public const ESTABLISHED_EXTENSION = true;
    public const CREATE_SQL = <<<'SQL'
CREATE TABLE `erp_system_settings` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `setting_group` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `setting_key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `setting_value` json NOT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `business_version` int unsigned NOT NULL DEFAULT '1',
  `updated_by_legacy_id` bigint unsigned DEFAULT NULL,
  `updated_by_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_system_settings_group_key` (`setting_group`,`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public function up(): void
    {
        $this->createEstablishedExtension();
        $db = $this->databaseConnection();
        if ($db->pretending()) return;

        // MySQL 建表会隐式提交。若在登记迁移前中断，重入时仅补缺项，不能重置人工维护的值或版本。
        $db->transaction(function () use ($db) {
            $now = now();
            foreach ($this->defaults() as [$group, $key, $description, $value]) {
                $identity = ['setting_group' => $group, 'setting_key' => $key];
                if ($db->table(self::TABLE)->where($identity)->lockForUpdate()->first()) continue;
                $db->table(self::TABLE)->insert($identity + [
                    'description' => $description,
                    'setting_value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $this->preserveAttendanceCodes($db);
        });
    }

    private function defaults(): array
    {
        return [
            ['brand', 'site_profile', '系统名称、公司与媒体域名', [
                'system_name' => '简谈ERP', 'short_name' => '简谈', 'company_name' => '简云智水',
                'media_domain' => 'media.sdjiantan.com', 'legacy_media_host' => 'media.sdjiantan.com',
            ]],
            ['finance', 'payment_entities', '付款主体与钉钉关键词', [
                ['name' => '山东简谈控股有限公司', 'aliases' => ['简谈'], 'dingtalk_keywords' => ['简谈'],
                    'is_default' => true, 'enabled' => true, 'sort_order' => 10],
                ['name' => '简云智水（青岛）工业科技有限公司', 'aliases' => ['简云智水'], 'dingtalk_keywords' => ['简云智水'],
                    'is_default' => false, 'enabled' => true, 'sort_order' => 20],
            ]],
            ['finance', 'payment_entity_match_rules', '钉钉主体识别与回退', [
                'supplemental_matches' => [['keywords' => ['绿水', '简信智云'], 'entity' => '绿水']],
                'exclude_keywords' => ['俞姐', '其他', '现金', '打款', '微信', '支付宝', '银行', '转账', '公户', '私户', '付款', '代付', '个人', '账号', '账户'],
                'company_keywords' => ['公司', '企业', '集团', '商行', '工厂', '中心', '事务所', '合作社', '经营部', '工作室'],
                'fallback_entity' => '',
            ]],
            ['finance', 'payment_expense_categories', '付款申请费用大类', [
                '生产零星物料', '车间耗材工具', '物流与货拉拉运费', '车辆加油与差旅',
                '话费宽带与认证', '平台推广与续费', '办公与行政采购',
            ]],
        ];
    }

    private function preserveAttendanceCodes(Connection $db): void
    {
        $query = $db->table('erp_third_party_services')->where('service_code', 'dingtalk')->where('category', 'oa');
        $row = $query->lockForUpdate()->first();
        if (!$row || (!$row->enabled && !$row->encrypted_credentials)) return;

        // 仅旧应用曾依赖这组隐式值。显式留空表示关闭该类同步，重试不应恢复；JSON_SET 保留无关配置及其类型。
        $config = json_decode($row->config_json ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        $codes = $config['attendance_process_codes'] ?? [];
        $missing = array_diff_key([
            'leave' => 'PROC-791AC3B1-0BF3-443F-B12F-354FFA0860F9',
            'overtime' => 'PROC-4F6A1701-AE27-4115-868B-A667ADD2DA37',
            'trip' => 'PROC-D124343A-4E7A-4C7C-9D2F-BD5D33EEE021',
            'out' => 'PROC-82DDBDFB-B9E9-48EB-AFFA-F8CDD4B31EFD',
            'repair' => 'PROC-77A825B2-B0D3-4FF0-8BAD-4EE2A52B525F',
        ], $codes);
        if (!$missing) return;
        $affected = $db->update(
            "UPDATE erp_third_party_services SET config_json = JSON_SET(COALESCE(config_json, JSON_OBJECT()),
                '$.attendance_process_codes', CAST(? AS JSON)), business_version = business_version + 1, updated_at = ?
             WHERE id = ? AND business_version = ? AND service_code = 'dingtalk' AND category = 'oa'",
            [json_encode($codes + $missing, JSON_THROW_ON_ERROR), now(), $row->id, $row->business_version]
        );
        if ($affected !== 1) throw new RuntimeException('钉钉应用版本已变更，未能保留原考勤流程码。');
    }
};
