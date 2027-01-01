<?php

declare(strict_types=1);

use Database\Schema\InitialTableMigration;
use Illuminate\Database\Connection;

require_once __DIR__.'/../schema/InitialTableMigration.php';

return new class extends InitialTableMigration
{
    public function up(): void
    {
        // 索引清单由 baseline.json 按迁移文件名登记，必须与各表 CREATE_SQL 逐项一致。
        $this->installIndexes(basename(__FILE__, '.php'), $this->existingIndexes(...));
    }

    private function existingIndexes(Connection $connection, string $table, array $keys): array
    {
        $fields = $connection->select('SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table], false);
        $missing = array_diff(array_merge(...array_values($keys)), array_column($fields, 'COLUMN_NAME'));
        if ($missing) {
            throw new RuntimeException('Missing index columns in '.$table.': '.implode(', ', $missing));
        }

        $rows = $connection->select("SELECT INDEX_NAME, COLUMN_NAME, SUB_PART FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_TYPE = 'BTREE' AND IS_VISIBLE = 'YES'
            ORDER BY INDEX_NAME, SEQ_IN_INDEX", [$table], false);
        $indexes = [];
        foreach ($rows as $row) {
            // 字符串前缀索引、表达式均不等价于完整列，保留占位以免后续列被误认为首列。
            $indexes[$row->INDEX_NAME][] = $row->SUB_PART === null ? $row->COLUMN_NAME : null;
        }
        return $indexes;
    }
};
