<?php

namespace Database\Seeders;

use Database\Seeders\Support\RunsSafeSeed;
use Database\Seeders\Support\SeedSafety;
use Illuminate\Database\Seeder;

class ErpDocumentNumberRuleSeeder extends Seeder
{
    use RunsSafeSeed;

    private function seed(): void
    {
        self::insertMissing();
    }

    /** 在迁移或 Seeder 的外层事务内仅按类型补缺，保留人工配置和原有流水。 */
    public static function insertMissing(): void
    {
        foreach (config('erp_document_numbers.default_rules') as $type => $rule) {
            SeedSafety::insertMissing('erp_document_number_rules', ['document_type' => $type], $rule + [
                'allow_manual_edit' => false,
                'enabled' => true,
            ]);
        }
    }
}
