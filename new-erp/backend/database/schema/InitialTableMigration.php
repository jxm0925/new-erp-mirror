<?php

namespace Database\Schema;

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * 每表的完整初始定义共用此入口。旧库只读接纳，新库仅建缺表；
 * 不修复漂移，不回填业务数据，不代替 Laravel 写迁移记录。
 */
abstract class InitialTableMigration extends Migration
{
    public const TABLE = '';
    public const CREATE_SQL = '';
    public const DECLARED_CHECKS = [];
    public const LEGACY_UNIQUE_INDEX = [];
    public const ESTABLISHED_EXTENSION = false;

    public $withinTransaction = false;

    private static ?WeakMap $plans = null;
    private static ?WeakMap $unsafePdos = null;
    private static array $requiredPathCache = [];

    public static function baseline(): array
    {
        return json_decode(file_get_contents(__DIR__.'/baseline.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, self> */
    public static function definitions(): array
    {
        $definitions = [];
        foreach (static::baseline()['tables'] as $table => $name) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/D', $table) || !preg_match('/^[a-zA-Z0-9_]+$/D', $name)) {
                throw new RuntimeException('Invalid initial migration manifest entry.');
            }
            $path = __DIR__.'/../migrations/'.$name.'.php';
            // 重复 require 会持续注册匿名类；只缓存定义原型，逐次校验并返回独立实例。
            $definition = self::$requiredPathCache[$path] ??= require $path;
            if (!$definition instanceof self || $definition::TABLE !== $table) {
                throw new RuntimeException('Initial migration definition mismatch: '.$table);
            }
            [$header] = static::parts($definition::CREATE_SQL);
            if ($header !== ['create', 'table', static::quoteIdentifier($table)]) {
                throw new RuntimeException('CREATE TABLE target differs from manifest: '.$table);
            }
            $definitions[$table] = clone $definition;
        }

        return $definitions;
    }

    protected function databaseConnection(): Connection
    {
        return DB::connection($this->getConnection());
    }

    /**
     * 全库只读预检。可供维护工具调用；禁止在这里执行 SET、DDL 或写 ledger。
     * 使用写连接读取元数据，避免副本延迟把已有表误认为缺表。
     */
    public static function preflight(Connection $connection): array
    {
        return static::inspectBaseline($connection);
    }

    /**
     * 唯一索引兼容只由声明它的 owner 调用；普通 preflight 永远不忽略缺失约束。
     * 全表、完整 legacy ledger、owner 未登记、精确单索引缺口及零重复必须同时满足。
     */
    final public function preflightLegacyUniqueIndex(Connection $connection): array
    {
        $this->legacyUniqueIndexClause();

        return static::inspectBaseline($connection, $this);
    }

    /** 新业务表仅由声明它的完整 owner 扩展已接纳基线，普通预检仍拒绝缺表。 */
    final public function preflightEstablishedExtension(Connection $connection): array
    {
        if (!static::ESTABLISHED_EXTENSION) {
            throw new RuntimeException('This owner does not declare an established-baseline extension.');
        }
        return static::inspectBaseline($connection, null, $this);
    }

    private static function inspectBaseline(Connection $connection, ?self $owner = null, ?self $newOwner = null, ?string $indexOwner = null): array
    {
        if ($connection->pretending()) {
            throw new RuntimeException('Read-only preflight requires actual metadata, not pretend results.');
        }
        static::assertSafeSession($connection->getPdo());
        if ($connection->getDriverName() !== 'mysql' || $connection->getTablePrefix() !== '') {
            throw new RuntimeException('Initial migrations require MySQL and an empty table prefix.');
        }
        $identity = (array) $connection->selectOne('SELECT DATABASE() AS database_name, VERSION() AS server_version', [], false);
        if (empty($identity['database_name'])) {
            throw new RuntimeException('No database is selected for initial migration preflight.');
        }
        $version = (string) ($identity['server_version'] ?? '');
        static::checkVersion($version);
        $manifest = static::baseline();
        $definitions = static::definitions();
        if (array_keys($definitions) !== array_keys($manifest['tables'])) {
            throw new RuntimeException('Initial migration manifest and definitions disagree.');
        }
        $tables = static::tableNames($connection);
        $unknown = array_diff(array_keys($tables), array_merge(array_keys($definitions), ['migrations']));
        if ($unknown) {
            throw new RuntimeException('Unknown database tables: '.implode(', ', $unknown));
        }
        foreach ($tables as $table => $type) {
            if ($type !== 'BASE TABLE') {
                throw new RuntimeException('Views are not accepted by the initial baseline: '.$table);
            }
        }

        $records = [];
        if (isset($tables['migrations'])) {
            foreach ($connection->select('SELECT migration FROM '.static::quoteIdentifier('migrations'), [], false) as $row) {
                $name = (string) ((array) $row)['migration'];
                if (isset($records[$name])) {
                    throw new RuntimeException('Duplicate migration ledger entry: '.$name);
                }
                $records[$name] = true;
            }
        }
        $canonical = array_flip($manifest['tables']);
        $legacy = $manifest['legacy_migrations'];
        $indexMigrations = $manifest['index_migrations'];
        $columnMigrations = $manifest['column_migrations'] ?? [];
        $unknownRecords = array_diff(array_keys($records), array_keys($canonical), array_keys($legacy), array_keys($indexMigrations), array_keys($columnMigrations));
        if ($unknownRecords) {
            throw new RuntimeException('Unknown migration ledger entries: '.implode(', ', $unknownRecords));
        }
        $legacyRecords = array_intersect_key($records, $legacy);
        if ($legacyRecords && count($legacyRecords) !== count($legacy)) {
            throw new RuntimeException('Incomplete legacy migration ledger; historical data migrations must not be skipped.');
        }
        foreach (array_intersect_key($records, $canonical) as $name => $_) {
            if (!isset($tables[$canonical[$name]])) {
                throw new RuntimeException('Recorded initial migration has no table: '.$canonical[$name]);
            }
        }

        // 只应用账本中已登记的列变更。新库仍先按初始定义建表，再依次执行增量迁移。
        $columnChanges = static::recordedColumnChanges($columnMigrations, array_keys($records));
        foreach ($columnChanges as $table => $columns) {
            if (!isset($definitions[$table], $tables[$table])) {
                throw new RuntimeException('Missing table for recorded column migration: '.$table);
            }
        }
        $present = array_intersect_key($tables, $definitions);
        $missing = array_diff_key($definitions, $present);
        $establishedExtension = false;
        if ($newOwner) {
            $canonicalOwner = $definitions[$newOwner::TABLE] ?? null;
            if (!$canonicalOwner || !$canonicalOwner::ESTABLISHED_EXTENSION
                || static::normalizeSql($canonicalOwner::CREATE_SQL) !== static::normalizeSql($newOwner::CREATE_SQL)
                || $canonicalOwner::DECLARED_CHECKS !== $newOwner::DECLARED_CHECKS) {
                throw new RuntimeException('New-table owner differs from the canonical manifest.');
            }
            // 同一次发布可带多张新表：缺失的表必须全部是尚未登记的扩展 owner，
            // 其余全部初始定义必须已登记。既有表丢失或旧基线尚未接纳均不能走这个入口。
            $pendingOwners = array_values(array_filter(array_keys($missing), fn ($table) => $definitions[$table]::ESTABLISHED_EXTENSION
                && !isset($records[$manifest['tables'][$table]])));
            $pendingOwners = array_values(array_unique(array_merge($pendingOwners, [$newOwner::TABLE])));
            $otherDefinitions = array_diff_key($definitions, array_flip($pendingOwners));
            $otherNames = array_map(fn ($table) => $manifest['tables'][$table], array_keys($otherDefinitions));
            $establishedExtension = $otherDefinitions
                && !isset($records[$manifest['tables'][$newOwner::TABLE]])
                && array_diff($otherNames, array_keys($records)) === []
                && array_diff(array_keys($missing), $pendingOwners) === [];
        }
        if ($missing && $legacyRecords && !$establishedExtension) {
            throw new RuntimeException('Partial legacy database: missing '.implode(', ', array_keys($missing)));
        }
        $pendingLegacyIndex = false;
        if ($owner && (!isset($definitions[$owner::TABLE])
            || $definitions[$owner::TABLE]::LEGACY_UNIQUE_INDEX !== $owner::LEGACY_UNIQUE_INDEX
            || static::normalizeSql($definitions[$owner::TABLE]::CREATE_SQL) !== static::normalizeSql($owner::CREATE_SQL))) {
            throw new RuntimeException('Legacy compatibility owner differs from the canonical manifest.');
        }
        // 扩展表可能和后续索引一起上线。只有升级入口能接纳尚未登记的指定普通索引缺口，
        // 已登记的索引、普通 preflight、字段、唯一约束和历史账本仍须严格匹配。
        $allowedGaps = [];
        if ($indexOwner !== null || $establishedExtension) {
            foreach (array_diff_key($indexMigrations, $records) as $name => $indexes) {
                if ($indexOwner !== null && $name !== $indexOwner) continue;
                foreach ($indexes as $table => $keys) {
                    foreach ($keys as $key => $columns) {
                        $allowedGaps[$table][] = static::indexClause($key, $columns);
                    }
                }
            }
        }
        // 必须先核对所有表再允许首张表建表，不能一边修复一边发现后面的漂移。
        foreach ($present as $table => $_) {
            $actual = static::showCreate($connection, $table);
            if ($owner && $table === $owner::TABLE && $owner->schemaDifferences($actual, $version)) {
                $owner->assertOnlyLegacyUniqueIndexMissing($actual, $version);
                if ($missing || !$legacyRecords || count($legacyRecords) !== count($legacy)) {
                    throw new RuntimeException('Legacy index compatibility requires the complete legacy database and ledger.');
                }
                if (isset($records[$manifest['tables'][$table]])) {
                    throw new RuntimeException('Recorded initial migration lost its unique index; refusing compatibility repair.');
                }
                $pendingLegacyIndex = true;
            } elseif (isset($allowedGaps[$table]) || isset($columnChanges[$table])) {
                $sql = $definitions[$table]->expectedSql($version, $columnChanges[$table] ?? []);
                $expected = static::fingerprint($sql);
                $found = static::fingerprint($actual);
                foreach ($allowedGaps[$table] ?? [] as $clause) {
                    $key = implode(' ', static::tokens($clause));
                    if (!in_array($key, $expected['constraints'], true)) {
                        throw new RuntimeException('Index is not in canonical CREATE: '.$table.' '.$key);
                    }
                    if (!in_array($key, $found['constraints'], true)) $found['constraints'][] = $key;
                }
                sort($found['constraints']);
                if ($found !== $expected) {
                    throw new RuntimeException('Schema drift outside registered migration definitions in '.$table);
                }
            } else {
                $definitions[$table]->assertEquivalent($actual, $version);
            }
        }
        if ($pendingLegacyIndex) {
            $owner->assertNoLegacyIndexDuplicates($connection);
        }

        $allCanonicalRecorded = count(array_intersect_key($records, $canonical)) === count($canonical);
        $mode = $establishedExtension ? 'extension' : (!$missing && ($legacyRecords || $allCanonicalRecorded) ? 'existing' : 'fresh');
        if ($mode === 'fresh') {
            static::assertEmpty($connection, array_keys($present));
        }
        $warnings = [];
        if (!static::supportsChecks($version)) {
            foreach ($definitions as $table => $definition) {
                if ($definition::DECLARED_CHECKS) {
                    $warnings[] = $table.': MySQL '.$version.' does not enforce CHECK constraints; declared checks remain documented, not enforced.';
                }
            }
        }

        return [
            'mode' => $mode,
            'pending_legacy_unique_index' => $pendingLegacyIndex,
            'database' => (string) ($identity['database_name'] ?? ''),
            'version' => $version,
            'tables' => array_keys($present),
            'missing' => array_keys($missing),
            'recorded' => array_keys($records),
            'warnings' => $warnings,
        ];
    }

    private static function indexClause(string $key, array $columns): string
    {
        if (!$columns || count($columns) !== count(array_unique($columns))) {
            throw new RuntimeException('Invalid index columns: '.$key);
        }
        return 'KEY '.static::quoteIdentifier($key).' ('.implode(',', array_map(static::quoteIdentifier(...), $columns)).')';
    }

    /** 仅受理清单列出的索引升级，先核对整库，再用同一 PDO 短等待执行，失败可按表重入。 */
    final protected function installIndexes(string $migration, callable $existingIndexes): void
    {
        $connection = $this->databaseConnection();
        if ($connection->pretending()) return;
        $manifest = static::baseline();
        $indexes = $manifest['index_migrations'][$migration] ?? throw new RuntimeException('Unknown index migration: '.$migration);
        $pdo = $connection->getPdo();
        $plan = static::inspectBaseline($connection, indexOwner: $migration);
        static::assertSameSession($connection, $pdo);
        if ($plan['mode'] === 'fresh') {
            // 新库按文件名顺序执行，只有排在本次索引之后、尚未登记的扩展表可以缺席。
            // 已建表必须全部登记，不能把丢表或残缺账本当作正常的建库进度。
            $definitions = static::definitions();
            foreach ($plan['missing'] as $table) {
                $owner = $manifest['tables'][$table];
                if (!$definitions[$table]::ESTABLISHED_EXTENSION || $owner <= $migration || in_array($owner, $plan['recorded'], true)) {
                    throw new RuntimeException('Unexpected missing table during fresh index migration: '.$table);
                }
            }
            $presentOwners = array_intersect_key($manifest['tables'], array_flip($plan['tables']));
            if (array_diff($presentOwners, $plan['recorded']) || array_diff(array_keys($indexes), $plan['tables'])) {
                throw new RuntimeException('Fresh index migration requires all present tables recorded and all index targets present.');
            }
        } elseif ($plan['mode'] !== 'existing' || $plan['missing']) {
            throw new RuntimeException('Index migration requires a complete existing baseline.');
        }
        $statements = [];
        foreach ($indexes as $table => $keys) {
            $existing = $existingIndexes($connection, $table, $keys);
            $add = [];
            foreach ($keys as $key => $columns) {
                foreach ($existing as $parts) {
                    if (array_slice($parts, 0, count($columns)) === $columns) continue 2;
                }
                $add[] = 'ADD '.static::indexClause($key, $columns);
            }
            // 同表合并建索引，只允许在线添加普通二级索引，不降级到复制整表或阻塞写入。
            if ($add) $statements[] = 'ALTER TABLE '.static::quoteIdentifier($table).' '.implode(', ', $add).', ALGORITHM=INPLACE, LOCK=NONE';
        }
        static::assertSameSession($connection, $pdo);
        // 新库索引必须已由 CREATE 建好。即使有相同左前缀的索引，也必须通过无缺口豁免的严格复检。
        if ($statements === []) {
            static::preflight($connection);
            static::assertSameSession($connection, $pdo);
            return;
        }
        if ($plan['mode'] === 'fresh') {
            throw new RuntimeException('Fresh index migration cannot alter initial tables.');
        }
        $original = $pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
        if (!ctype_digit((string) $original) || (int) $original < 1 || (int) $original > 31536000) {
            throw new RuntimeException('Cannot determine original lock_wait_timeout.');
        }
        if (self::$plans !== null) unset(self::$plans[$connection]);
        try {
            static::execute($pdo, 'SET SESSION lock_wait_timeout = '.min(5, (int) $original));
            foreach ($statements as $sql) {
                static::assertSameSession($connection, $pdo);
                if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $plan['database']) {
                    throw new RuntimeException('Database changed after index preflight.');
                }
                static::execute($pdo, $sql);
            }
        } finally {
            try {
                static::execute($pdo, 'SET SESSION lock_wait_timeout = '.(int) $original);
            } catch (Throwable $failure) {
                static::discardSession($connection, $pdo);
                throw new RuntimeException('Failed to restore lock_wait_timeout; unsafe connection disconnected.', 0, $failure);
            }
        }
        static::preflight($connection);
        static::assertSameSession($connection, $pdo);
    }

    public function up(): void
    {
        $connection = $this->databaseConnection();
        // 离线编译绝不能解析 PDO，也不能把模拟 SELECT 的空结果当成真实空库。
        if ($connection->pretending()) {
            $version = (string) ($connection->getConfig('version') ?: static::baseline()['source_server_version']);
            $connection->statement($this->createSql($version));

            return;
        }

        $pdo = $connection->getPdo();
        static::assertSafeSession($pdo);
        self::$plans ??= new WeakMap;
        $manifestKey = hash('sha256', json_encode(static::baseline(), JSON_THROW_ON_ERROR));
        $cached = self::$plans[$connection] ?? null;
        if (!$cached || $cached['pdo'] !== $pdo || $cached['manifest'] !== $manifestKey) {
            $plan = static::preflight($connection);
            static::assertSameSession($connection, $pdo);
            self::$plans[$connection] = ['pdo' => $pdo, 'manifest' => $manifestKey, 'plan' => $plan];
            $this->reportWarnings($plan['warnings']);
        }
        $plan = self::$plans[$connection]['plan'];
        $identity = (array) $connection->selectOne('SELECT DATABASE() AS database_name', [], false);
        if (($identity['database_name'] ?? null) !== $plan['database']) {
            throw new RuntimeException('Database changed after initial migration preflight.');
        }
        $tables = static::tableNames($connection);
        if (isset($tables[static::TABLE])) {
            $this->assertEquivalent(static::showCreate($connection, static::TABLE), $plan['version']);
            static::assertSameSession($connection, $pdo);

            return;
        }
        if ($plan['mode'] !== 'fresh' || !in_array(static::TABLE, $plan['missing'], true)) {
            throw new RuntimeException('An existing baseline table disappeared; refusing to create '.$this::TABLE);
        }
        $allowed = array_keys(static::baseline()['tables']);
        if (array_diff(array_keys($tables), array_merge($allowed, ['migrations']))) {
            throw new RuntimeException('Database tables changed after initial migration preflight.');
        }
        static::assertEmpty($connection, array_values(array_intersect(array_keys($tables), $allowed)));
        static::assertSameSession($connection, $pdo);
        $setting = (array) $connection->selectOne('SELECT @@SESSION.FOREIGN_KEY_CHECKS AS foreign_key_checks', [], false);
        if (!isset($setting['foreign_key_checks']) || !in_array((string) $setting['foreign_key_checks'], ['0', '1'], true)) {
            throw new RuntimeException('Cannot determine the original FOREIGN_KEY_CHECKS session setting.');
        }
        $original = (int) $setting['foreign_key_checks'];
        static::assertSameSession($connection, $pdo);
        // PDO 固定会话且不使用 Laravel 自动重连重试：断线后绝不能在另一会话建表/恢复开关。
        // 外键循环只在已经确认空库的分支放行；恢复检查不会追溯扫描，所以不能用于业务库。
        try {
            static::execute($pdo, 'SET SESSION FOREIGN_KEY_CHECKS = 0');
            static::execute($pdo, $this->createSql($plan['version']));
        } finally {
            try {
                static::execute($pdo, 'SET SESSION FOREIGN_KEY_CHECKS = '.$original);
            } catch (Throwable $failure) {
                static::discardSession($connection, $pdo);
                throw new RuntimeException('Failed to restore FOREIGN_KEY_CHECKS; unsafe connection disconnected and cached plan discarded.', 0, $failure);
            }
        }
        $this->assertEquivalent(static::showCreate($connection, static::TABLE), $plan['version']);
        static::assertSameSession($connection, $pdo);
        $cached = self::$plans[$connection];
        $cached['plan']['missing'] = array_values(array_diff($cached['plan']['missing'], [static::TABLE]));
        $cached['plan']['tables'][] = static::TABLE;
        self::$plans[$connection] = $cached;
    }

    /**
     * 只 CREATE 当前新表，不 ALTER 原表、不回填、不写迁移记录、不关闭外键检查。
     * Laravel 在本方法成功后正常登记 owner；DDL 成功但登记中断时可精确重试。
     */
    final protected function createEstablishedExtension(): void
    {
        $connection = $this->databaseConnection();
        if ($connection->pretending()) {
            $this->upAsInitialTable();
            return;
        }
        $pdo = $connection->getPdo();
        static::assertSafeSession($pdo);
        $plan = $this->preflightEstablishedExtension($connection);
        static::assertSameSession($connection, $pdo);
        if ($plan['mode'] !== 'extension') {
            $this->upAsInitialTable();
            return;
        }
        if (!in_array(static::TABLE, $plan['missing'], true)) {
            // 上次已建成但尚未登记：只核对，不重复建表，也不要求旧业务表为空。
            return;
        }
        $setting = (array) $connection->selectOne('SELECT @@SESSION.lock_wait_timeout AS lock_wait_timeout', [], false);
        $original = $setting['lock_wait_timeout'] ?? null;
        if (!ctype_digit((string) $original) || (int) $original < 1 || (int) $original > 31536000) {
            throw new RuntimeException('Cannot determine the original lock_wait_timeout session setting.');
        }
        static::assertSameSession($connection, $pdo);
        $identity = (array) $connection->selectOne('SELECT DATABASE() AS database_name', [], false);
        if (($identity['database_name'] ?? null) !== $plan['database']) {
            throw new RuntimeException('Database changed after extension preflight.');
        }
        static::assertSameSession($connection, $pdo);
        try {
            static::execute($pdo, 'SET SESSION lock_wait_timeout = '.min(5, (int) $original));
            static::assertSameSession($connection, $pdo);
            static::execute($pdo, $this->createSql($plan['version']));
        } finally {
            try {
                static::execute($pdo, 'SET SESSION lock_wait_timeout = '.(int) $original);
            } catch (Throwable $failure) {
                static::discardSession($connection, $pdo);
                throw new RuntimeException('Failed to restore lock_wait_timeout; unsafe connection disconnected.', 0, $failure);
            }
        }
        static::assertSameSession($connection, $pdo);
        if (self::$plans !== null) unset(self::$plans[$connection]);
        // 新表落地后再核对整库；不能以成功执行 CREATE 冒充完整接纳。
        $after = $this->preflightEstablishedExtension($connection);
        if ($after['database'] !== $plan['database']) {
            throw new RuntimeException('Database changed after extension CREATE.');
        }
        static::assertSameSession($connection, $pdo);
    }

    private function upAsInitialTable(): void
    {
        // 调用本类初始建表实现，避免 owner 的 up() 再次进入扩展方法。
        self::up();
    }

    /**
     * 受限旧库补缺：固定 PDO、短 metadata-lock 等待、只 ADD owner 声明的唯一索引。
     * 并发插入重复仍由 MySQL 的原子 ADD UNIQUE 拒绝；绝不删数据或写 migration ledger。
     */
    final protected function completeLegacyUniqueIndex(): void
    {
        $connection = $this->databaseConnection();
        if ($connection->pretending()) return;
        $pdo = $connection->getPdo();
        static::assertSafeSession($pdo);
        $plan = $this->preflightLegacyUniqueIndex($connection);
        static::assertSameSession($connection, $pdo);
        if (!$plan['pending_legacy_unique_index']) return;

        $setting = (array) $connection->selectOne('SELECT @@SESSION.lock_wait_timeout AS lock_wait_timeout', [], false);
        $original = $setting['lock_wait_timeout'] ?? null;
        if (!ctype_digit((string) $original) || (int) $original < 1 || (int) $original > 31536000) {
            throw new RuntimeException('Cannot determine the original lock_wait_timeout session setting.');
        }
        static::assertSameSession($connection, $pdo);
        if (self::$plans !== null) unset(self::$plans[$connection]);
        try {
            static::execute($pdo, 'SET SESSION lock_wait_timeout = '.min(5, (int) $original));
            // 当前表在真正 DDL 前再次逐项核对；任何新差异都不能被这项授权覆盖。
            $this->assertOnlyLegacyUniqueIndexMissing(static::showCreate($connection, static::TABLE), $plan['version']);
            $this->assertNoLegacyIndexDuplicates($connection);
            static::assertSameSession($connection, $pdo);
            static::execute($pdo, 'ALTER TABLE '.static::quoteIdentifier(static::TABLE).' ADD '.$this->legacyUniqueIndexClause());
        } finally {
            try {
                static::execute($pdo, 'SET SESSION lock_wait_timeout = '.(int) $original);
            } catch (Throwable $failure) {
                static::discardSession($connection, $pdo);
                throw new RuntimeException('Failed to restore lock_wait_timeout; unsafe connection disconnected and cached plan discarded.', 0, $failure);
            }
        }
        // 成功返回前重新执行普通严格全库预检；不得把“ALTER 成功”当成全库已接纳。
        static::preflight($connection);
        static::assertSameSession($connection, $pdo);
    }

    private function legacyUniqueIndexClause(): string
    {
        $index = static::LEGACY_UNIQUE_INDEX;
        if (!isset($index['name'], $index['columns']) || !is_array($index['columns']) || !$index['columns']
            || count($index['columns']) !== count(array_unique($index['columns']))) {
            throw new RuntimeException('This initial migration has no authorized legacy unique index.');
        }
        foreach (array_merge([$index['name']], $index['columns']) as $identifier) {
            if (!is_string($identifier) || !preg_match('/^[a-zA-Z0-9_]+$/D', $identifier)) {
                throw new RuntimeException('Invalid legacy unique index identifier.');
            }
        }

        return 'UNIQUE KEY '.static::quoteIdentifier($index['name']).' ('
            .implode(',', array_map(static fn ($column) => static::quoteIdentifier($column), $index['columns'])).')';
    }

    private function assertOnlyLegacyUniqueIndexMissing(string $actual, string $version): void
    {
        $expected = static::fingerprint($this->createSql($version));
        $clause = implode(' ', static::tokens($this->legacyUniqueIndexClause()));
        $matches = array_keys($expected['constraints'], $clause, true);
        if (count($matches) !== 1) {
            throw new RuntimeException('Authorized unique index must occur exactly once in the canonical CREATE definition.');
        }
        unset($expected['constraints'][$matches[0]]);
        $expected['constraints'] = array_values($expected['constraints']);
        if ($expected !== static::fingerprint($actual)) {
            throw new RuntimeException('Schema drift exceeds the authorized missing unique index in '.static::TABLE);
        }
    }

    private function assertNoLegacyIndexDuplicates(Connection $connection): void
    {
        $columns = array_map(static fn ($column) => static::quoteIdentifier($column), static::LEGACY_UNIQUE_INDEX['columns']);
        $query = 'SELECT 1 FROM '.static::quoteIdentifier(static::TABLE).' WHERE '
            .implode(' AND ', array_map(static fn ($column) => $column.' IS NOT NULL', $columns))
            .' GROUP BY '.implode(',', $columns).' HAVING COUNT(*) > 1 LIMIT 1';
        if ($connection->select($query, [], false)) {
            throw new RuntimeException('Duplicate non-null combinations prevent the authorized unique index in '.static::TABLE);
        }
    }

    private static function assertSafeSession(PDO $pdo): void
    {
        if (self::$unsafePdos !== null && isset(self::$unsafePdos[$pdo])) {
            throw new RuntimeException('An unsafe database session must not be reused after restoration failure.');
        }
    }

    private static function discardSession(Connection $connection, PDO $pdo): void
    {
        if (self::$plans !== null) unset(self::$plans[$connection]);
        self::$unsafePdos ??= new WeakMap;
        self::$unsafePdos[$pdo] = true;
        // disconnect 同时释放读/写 PDO。保留隔离标记，防错误 reconnect closure 再返回原会话。
        $connection->disconnect();
    }

    public function down(): void
    {
        throw new RuntimeException('Automatic rollback of the initial baseline is forbidden; preserve tables, business data and legacy migration history.');
    }

    protected function reportWarnings(array $warnings): void
    {
        foreach ($warnings as $warning) {
            fwrite(STDERR, 'WARNING: '.$warning.PHP_EOL);
        }
    }

    private static function execute(PDO $pdo, string $sql): void
    {
        if ($pdo->exec($sql) === false) {
            throw new RuntimeException('Initial schema statement failed; migration must not be recorded.');
        }
    }

    private static function assertSameSession(Connection $connection, PDO $pdo): void
    {
        static::assertSafeSession($pdo);
        if ($connection->getPdo() !== $pdo) {
            throw new RuntimeException('Database session changed during initial migration preflight.');
        }
    }

    private static function tableNames(Connection $connection): array
    {
        $tables = [];
        foreach ($connection->select('SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()', [], false) as $row) {
            $row = (array) $row;
            $tables[$row['TABLE_NAME']] = $row['TABLE_TYPE'];
        }

        return $tables;
    }

    private static function showCreate(Connection $connection, string $table): string
    {
        $row = (array) $connection->selectOne('SHOW CREATE TABLE '.static::quoteIdentifier($table), [], false);
        if (!isset($row['Create Table'])) {
            throw new RuntimeException('Cannot read table definition: '.$table);
        }

        return $row['Create Table'];
    }

    private static function assertEmpty(Connection $connection, array $tables): void
    {
        foreach ($tables as $table) {
            if ($connection->select('SELECT 1 FROM '.static::quoteIdentifier($table).' LIMIT 1', [], false)) {
                throw new RuntimeException('Fresh/recovery baseline requires empty tables; data found in '.$table);
            }
        }
    }

    private static function quoteIdentifier(string $name): string
    {
        return chr(96).str_replace(chr(96), chr(96).chr(96), $name).chr(96);
    }

    private static function checkVersion(string $version): void
    {
        if (!preg_match('/^(\d+\.\d+\.\d+)/', $version, $match)
            || str_contains(strtolower($version), 'mariadb')
            || version_compare($match[1], '8.0.12', '<')) {
            throw new RuntimeException('Unsupported MySQL server version: '.$version);
        }
    }

    private static function supportsChecks(string $version): bool
    {
        static::checkVersion($version);
        preg_match('/^(\d+\.\d+\.\d+)/', $version, $match);

        return version_compare($match[1], '8.0.16', '>=');
    }

    /** 完整 CREATE SQL；高版本只在新库建表时合入同文件中声明的 CHECK。 */
    public function createSql(string $version): string
    {
        static::checkVersion($version);
        $sql = static::CREATE_SQL;
        if (!static::supportsChecks($version) || !static::DECLARED_CHECKS) {
            return $sql;
        }
        [, $clauses, $tail, $closingOffset] = static::parts($sql);
        $checks = static::checks($clauses);
        $charset = static::tableCharset($tail);
        $additions = [];
        foreach (static::DECLARED_CHECKS as $name => $expression) {
            if (isset($checks[$name])) {
                if (static::expression($checks[$name], $charset) !== static::expression(static::tokens($expression), $charset)) {
                    throw new RuntimeException('Conflicting inline and declared CHECK: '.$name);
                }
                continue;
            }
            $additions[] = 'CONSTRAINT '.static::quoteIdentifier($name).' CHECK ('.$expression.')';
        }

        // 保留原 SQL 字面量及字符集前缀的紧邻关系，只在表体末尾插入约束。
        return $additions ? substr($sql, 0, $closingOffset).', '.implode(', ', $additions).substr($sql, $closingOffset) : $sql;
    }

    /** 同一张表可多次升级。预检和只读核验按清单顺序累加，防止后一次覆盖前一次（如发货作业能力和计件）。 */
    public static function recordedColumnChanges(array $migrations, array $applied): array
    {
        $changes = [];
        foreach (array_intersect_key($migrations, array_flip($applied)) as $migration) {
            foreach ($migration as $table => $columns) {
                $changes[$table] = array_merge($changes[$table] ?? [], $columns);
            }
        }
        return $changes;
    }

    private function expectedSql(string $version, array $changes): string
    {
        $sql = $this->createSql($version);
        foreach ($changes as $change) {
            if (is_string($change)) {
                [, , , $end] = static::parts($sql);
                $sql = substr_replace($sql, ', '.$change, $end, 0);
                continue;
            }
            // MODIFY 与 AFTER 必须精确命中原始列定义，只改期望 SQL，实际库仍逐列逐约束严格比较。
            $sql = str_replace($change['replace'], implode(', ', $change['with']), $sql, $count);
            if ($count !== 1) {
                throw new RuntimeException('Column migration does not match a unique definition in '.static::TABLE);
            }
        }
        return $sql;
    }

    public function assertEquivalent(string $actualSql, string $version): void
    {
        $differences = $this->schemaDifferences($actualSql, $version);
        if ($differences) {
            throw new RuntimeException('Schema drift in '.static::TABLE.': '.implode('; ', $differences));
        }
    }

    /** 只读纯比较；既有库缺高版本 CHECK 也必须拒绝，不偷偷 ALTER。 */
    public function schemaDifferences(string $actualSql, string $version, array $columnChanges = []): array
    {
        $expected = static::fingerprint($this->expectedSql($version, $columnChanges));
        $actual = static::fingerprint($actualSql);
        $differences = [];
        foreach (['header', 'columns', 'constraints', 'options', 'checks'] as $part) {
            if ($expected[$part] !== $actual[$part]) {
                $differences[] = $part.' differ';
            }
        }

        return $differences;
    }

    /**
     * 只忽略表计数器、非 ZEROFILL 整数显示宽度和词间空白。
     * 字符串/注释/标识符逐字保留，不能用全局正则误改默认值或 COMMENT。
     */
    public static function normalizeSql(string $sql): string
    {
        [$head, $clauses, $tail] = static::parts($sql);
        foreach ($clauses as &$clause) {
            if (str_starts_with($clause[0] ?? '', chr(96))
                && in_array($clause[1] ?? '', ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint'], true)
                && ($clause[2] ?? '') === '(' && ctype_digit($clause[3] ?? '')
                && ($clause[4] ?? '') === ')' && !in_array('zerofill', $clause, true)) {
                array_splice($clause, 2, 3);
            }
            // 列只写 COLLATE 时补上排序规则对应的 CHARACTER SET：MySQL 8 各小版本 SHOW CREATE 是否输出字符集不一致。
            if (str_starts_with($clause[0] ?? '', chr(96)) && ($k = array_search('collate', $clause, true)) !== false
                && !in_array('character', $clause, true) && isset($clause[$k + 1])) {
                array_splice($clause, $k, 0, ['character', 'set', explode('_', $clause[$k + 1])[0]]);
            }
        }
        unset($clause);
        for ($i = 0; $i < count($tail); $i++) {
            if ($tail[$i] === 'auto_increment' && ($tail[$i + 1] ?? '') === '=' && ctype_digit($tail[$i + 2] ?? '')) {
                array_splice($tail, $i, 3);
                $i--;
            }
        }

        return implode(' ', $head).' ( '.implode(' , ', array_map(static fn ($clause) => implode(' ', $clause), $clauses)).' ) '.implode(' ', $tail);
    }

    private static function fingerprint(string $sql): array
    {
        [$head, $clauses, $tail] = static::parts(static::normalizeSql($sql));
        $result = ['header' => $head, 'columns' => [], 'constraints' => [], 'options' => $tail, 'checks' => []];
        $checks = static::checks($clauses);
        foreach ($checks as $name => $expression) {
            $result['checks'][$name] = static::expression($expression, static::tableCharset($tail));
        }
        ksort($result['checks']);
        foreach ($clauses as $clause) {
            if (str_starts_with($clause[0], chr(96))) {
                $result['columns'][] = $clause;
            } elseif (!(($clause[0] ?? '') === 'constraint' && ($clause[2] ?? '') === 'check')) {
                $result['constraints'][] = implode(' ', $clause);
            }
        }
        sort($result['constraints']);

        return $result;
    }

    /** @return array<string, array> */
    private static function checks(array $clauses): array
    {
        $checks = [];
        foreach ($clauses as $clause) {
            if (($clause[0] ?? '') === 'constraint' && ($clause[2] ?? '') === 'check') {
                $name = trim($clause[1], chr(96));
                if (isset($checks[$name])) {
                    throw new RuntimeException('Duplicate CHECK name: '.$name);
                }
                // NOT ENFORCED remains part of the expression and therefore cannot pass equivalence.
                $checks[$name] = array_slice($clause, 3);
            }
        }

        return $checks;
    }

    private static function parts(string $sql): array
    {
        $positions = [];
        $tokens = static::tokens($sql, $positions);
        $open = array_search('(', $tokens, true);
        if ($open === false || array_slice($tokens, 0, 2) !== ['create', 'table']) {
            throw new RuntimeException('Expected a complete CREATE TABLE definition.');
        }
        $clauses = [];
        $clause = [];
        $depth = 1;
        for ($i = $open + 1; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            if ($token === '(') $depth++;
            if ($token === ')') $depth--;
            if ($depth === 0) {
                $clauses[] = $clause;
                $tail = array_slice($tokens, $i + 1);
                if (end($tail) === ';') array_pop($tail);

                return [array_slice($tokens, 0, $open), $clauses, $tail, $positions[$i]];
            }
            if ($token === ',' && $depth === 1) {
                $clauses[] = $clause;
                $clause = [];
            } else {
                $clause[] = $token;
            }
        }

        throw new RuntimeException('Unbalanced CREATE TABLE definition.');
    }

    private static function tokens(string $sql, ?array &$positions = null): array
    {
        $tokens = [];
        $length = strlen($sql);
        for ($i = 0; $i < $length;) {
            if (ctype_space($sql[$i])) { $i++; continue; }
            $start = $i;
            $positions[] = $start;
            $char = $sql[$i];
            if ($char === "'" || $char === '"' || $char === chr(96)) {
                $i++;
                $closed = false;
                while ($i < $length) {
                    if ($sql[$i] === '\\' && $char !== chr(96)) { $i += 2; continue; }
                    if ($sql[$i] === $char) {
                        if (($sql[$i + 1] ?? '') === $char) { $i += 2; continue; }
                        $i++;
                        $closed = true;
                        break;
                    }
                    $i++;
                }
                if (!$closed) throw new RuntimeException('Unterminated SQL quoted token.');
                $tokens[] = substr($sql, $start, $i - $start);
            } elseif (preg_match('/\G(?:[a-zA-Z_][a-zA-Z_0-9$]*|[0-9]+(?:\.[0-9]+)?|<=>|>=|<=|<>|!=|&&|\|\|)/A', $sql, $match, 0, $i)) {
                $tokens[] = strtolower($match[0]);
                $i += strlen($match[0]);
            } else {
                $tokens[] = $char;
                $i++;
            }
        }

        return $tokens;
    }

    /**
     * MySQL SHOW CREATE 为布尔操作数添加括号/反引号。按运算优先级比较，
     * 只处理声明所用的 AND/OR/比较/IN；未知形式保守保留原 token。
     */
    private static function tableCharset(array $tail): ?string
    {
        foreach ($tail as $i => $token) {
            if ($token === 'charset' && ($tail[$i + 1] ?? '') === '=') {
                return $tail[$i + 2] ?? null;
            }
        }

        return null;
    }

    private static function expression(array $tokens, ?string $charset = null): array
    {
        // SHOW CREATE 在 CHECK 字符串前补表默认字符集前缀；只接受与该表完全相同的前缀。
        if ($charset !== null) {
            foreach ($tokens as $i => $token) {
                if ($token === '_'.$charset && str_starts_with($tokens[$i + 1] ?? '', "'")) {
                    unset($tokens[$i]);
                }
            }
            $tokens = array_values($tokens);
        }
        while (($tokens[0] ?? '') === '(' && end($tokens) === ')') {
            $depth = 0;
            foreach ($tokens as $i => $token) {
                if ($token === '(') $depth++;
                if ($token === ')') $depth--;
                if ($depth === 0 && $i !== count($tokens) - 1) break;
            }
            if ($i !== count($tokens) - 1) break;
            $tokens = array_slice($tokens, 1, -1);
        }
        foreach ([['or'], ['and'], ['is', 'in', '=', '<>', '!=', '<', '>', '<=', '>=']] as $operators) {
            $depth = 0;
            foreach ($tokens as $i => $token) {
                if ($token === '(') $depth++;
                if ($token === ')') $depth--;
                if ($depth === 0 && in_array($token, $operators, true)) {
                    return [$token, static::expression(array_slice($tokens, 0, $i), $charset), static::expression(array_slice($tokens, $i + 1), $charset)];
                }
            }
        }

        return array_map(static function ($token) {
            // 区分标识符和 NULL 等关键字；不能把名为 `null` 的列当成 NULL 常量。
            if (str_starts_with($token, chr(96))) {
                return ['identifier', strtolower(str_replace(chr(96).chr(96), chr(96), substr($token, 1, -1)))];
            }
            if (preg_match('/^[a-z_][a-z_0-9$]*$/iD', $token)
                && !in_array($token, ['null', 'not', 'true', 'false', 'is', 'in', 'and', 'or'], true)) {
                return ['identifier', $token];
            }

            return $token;
        }, $tokens);
    }
}
