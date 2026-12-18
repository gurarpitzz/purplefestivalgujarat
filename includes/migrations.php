<?php
declare(strict_types=1);

/**
 * Purple Festival Gujarat 2027 — Versioned Database Migration Engine
 *
 * Native PHP + PDO MySQL 8.0 / MariaDB 10.4+ (Bluehost cPanel & XAMPP compatible).
 * Zero Docker, zero Composer, zero third-party frameworks.
 *
 * Guarantees:
 * - Tracks every migration in `schema_migrations` with SHA-256 checksum & timing.
 * - Acquires MySQL advisory lock `GET_LOCK('pfg27_schema_migration', 15)` to prevent concurrent runs.
 * - Detects checksum drift/tampering on already-applied migrations and aborts loudly.
 * - Provides MySQL 8.0 AND MariaDB 10.4+ portable `information_schema` helpers for conditional
 *   column, index, and foreign key creation (avoiding MariaDB-only `ADD COLUMN IF NOT EXISTS`).
 * - Supports both `.sql` and `.php` migrations in deterministic numeric order.
 */

require_once __DIR__ . '/config.php';

if (!defined('PFG_REQUIRED_SCHEMA_VERSION')) {
    define('PFG_REQUIRED_SCHEMA_VERSION', '016_add_gsfc_venue_partner');
}

if (!function_exists('pfgCreateDirectPdo')) {
    /**
     * Opens a raw PDO connection directly to MySQL/MariaDB WITHOUT running any implicit DDL
     * or schema checks — intended strictly for CLI migration/seeding/verification scripts.
     */
    function pfgCreateDirectPdo(?string $overrideDbName = null): PDO
    {
        $dbName = $overrideDbName !== null && $overrideDbName !== '' ? $overrideDbName : DB_NAME;
        if ($dbName === '' || DB_USER === '') {
            throw new RuntimeException('Database credentials (DB_NAME and DB_USER) are not configured.');
        }

        if (DB_SOCKET !== '') {
            $dsn = sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', DB_SOCKET, $dbName);
        } else {
            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, $dbName);
        }

        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => true,
        ]);
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("SET time_zone = '+05:30'");
        return $pdo;
    }
}

if (!function_exists('pfgDbTableExists')) {
    function pfgDbTableExists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl'
        );
        $stmt->execute([':tbl' => $table]);
        return (int)$stmt->fetchColumn() > 0;
    }
}

if (!function_exists('pfgDbColumnExists')) {
    function pfgDbColumnExists(PDO $pdo, string $table, string $column): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col'
        );
        $stmt->execute([':tbl' => $table, ':col' => $column]);
        return (int)$stmt->fetchColumn() > 0;
    }
}

if (!function_exists('pfgDbIndexExists')) {
    function pfgDbIndexExists(PDO $pdo, string $table, string $indexName): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND INDEX_NAME = :idx'
        );
        $stmt->execute([':tbl' => $table, ':idx' => $indexName]);
        return (int)$stmt->fetchColumn() > 0;
    }
}

if (!function_exists('pfgDbForeignKeyExists')) {
    function pfgDbForeignKeyExists(PDO $pdo, string $table, string $constraintName): bool
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :tbl
               AND CONSTRAINT_NAME = :cname
               AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
        );
        $stmt->execute([':tbl' => $table, ':cname' => $constraintName]);
        return (int)$stmt->fetchColumn() > 0;
    }
}

if (!function_exists('pfgDbEnsureColumn')) {
    /**
     * MySQL 8.0 + MariaDB 10.4+ portable idempotent ADD COLUMN helper.
     */
    function pfgDbEnsureColumn(PDO $pdo, string $table, string $column, string $definition): bool
    {
        if (!pfgDbTableExists($pdo, $table) || pfgDbColumnExists($pdo, $table, $column)) {
            return false;
        }
        $pdo->exec(sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s', $table, $column, $definition));
        return true;
    }
}

if (!function_exists('pfgDbEnsureIndex')) {
    /**
     * MySQL 8.0 + MariaDB 10.4+ portable idempotent ADD INDEX / ADD UNIQUE INDEX helper.
     */
    function pfgDbEnsureIndex(PDO $pdo, string $table, string $indexName, string $columnsSql, bool $unique = false): bool
    {
        if (!pfgDbTableExists($pdo, $table) || pfgDbIndexExists($pdo, $table, $indexName)) {
            return false;
        }
        $kind = $unique ? 'UNIQUE INDEX' : 'INDEX';
        $pdo->exec(sprintf('ALTER TABLE `%s` ADD %s `%s` (%s)', $table, $kind, $indexName, $columnsSql));
        return true;
    }
}

if (!function_exists('pfgDbCountOrphans')) {
    /**
     * Counts non-null child values in `$childTable.$childColumn` that have no matching row in `$parentTable.$parentColumn`.
     */
    function pfgDbCountOrphans(
        PDO $pdo,
        string $childTable,
        string $childColumn,
        string $parentTable,
        string $parentColumn = 'id'
    ): int {
        if (!pfgDbTableExists($pdo, $childTable) || !pfgDbTableExists($pdo, $parentTable)) {
            return 0;
        }
        $sql = sprintf(
            'SELECT COUNT(*) FROM `%s` c LEFT JOIN `%s` p ON c.`%s` = p.`%s`
             WHERE c.`%s` IS NOT NULL AND c.`%s` <> \'\' AND p.`%s` IS NULL',
            $childTable,
            $parentTable,
            $childColumn,
            $parentColumn,
            $childColumn,
            $childColumn,
            $parentColumn
        );
        return (int)$pdo->query($sql)->fetchColumn();
    }
}

if (!function_exists('pfgDbEnsureForeignKey')) {
    /**
     * Non-destructively validates zero orphans and adds a safe, non-cascading foreign key constraint.
     * NEVER deletes orphaned records automatically — returns status 'SKIPPED_ORPHANS' with orphan count if found.
     */
    function pfgDbEnsureForeignKey(
        PDO $pdo,
        string $childTable,
        string $constraintName,
        string $childColumn,
        string $parentTable,
        string $parentColumn = 'id',
        string $onDelete = 'RESTRICT',
        string $onUpdate = 'CASCADE'
    ): array {
        if (!pfgDbTableExists($pdo, $childTable) || !pfgDbTableExists($pdo, $parentTable)) {
            return ['constraint' => $constraintName, 'status' => 'SKIPPED_TABLE_MISSING', 'orphans' => 0];
        }
        if (pfgDbForeignKeyExists($pdo, $childTable, $constraintName)) {
            return ['constraint' => $constraintName, 'status' => 'ALREADY_EXISTS', 'orphans' => 0];
        }

        // Normalize empty strings to NULL for nullable FK columns before orphan check
        if (strtoupper($onDelete) === 'SET NULL') {
            $pdo->exec(sprintf(
                "UPDATE `%s` SET `%s` = NULL WHERE `%s` = ''",
                $childTable,
                $childColumn,
                $childColumn
            ));
        }

        $orphans = pfgDbCountOrphans($pdo, $childTable, $childColumn, $parentTable, $parentColumn);
        if ($orphans > 0) {
            return [
                'constraint' => $constraintName,
                'status'     => 'SKIPPED_ORPHANS',
                'orphans'    => $orphans,
                'detail'     => "{$childTable}.{$childColumn} -> {$parentTable}.{$parentColumn} has {$orphans} orphan row(s)",
            ];
        }

        // Ensure supporting index exists on child column (good practice for MySQL/MariaDB FK performance)
        $autoIdx = 'idx_fk_' . substr($childTable, 0, 24) . '_' . substr($childColumn, 0, 24);
        if (!pfgDbIndexExists($pdo, $childTable, $autoIdx)) {
            try {
                $pdo->exec(sprintf('ALTER TABLE `%s` ADD INDEX `%s` (`%s`)', $childTable, $autoIdx, $childColumn));
            } catch (Throwable $e) {
                // Supporting index may already exist under another name
            }
        }

        $sql = sprintf(
            'ALTER TABLE `%s` ADD CONSTRAINT `%s` FOREIGN KEY (`%s`) REFERENCES `%s` (`%s`) ON DELETE %s ON UPDATE %s',
            $childTable,
            $constraintName,
            $childColumn,
            $parentTable,
            $parentColumn,
            strtoupper($onDelete),
            strtoupper($onUpdate)
        );
        $pdo->exec($sql);

        return ['constraint' => $constraintName, 'status' => 'ADDED', 'orphans' => 0];
    }
}

if (!function_exists('pfgEnsureMigrationsTable')) {
    function pfgEnsureMigrationsTable(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `schema_migrations` (
                `version` VARCHAR(120) NOT NULL,
                `filename` VARCHAR(255) NOT NULL,
                `checksum_sha256` CHAR(64) NOT NULL,
                `status` VARCHAR(32) NOT NULL DEFAULT 'APPLIED',
                `applied_at` DATETIME NOT NULL,
                `execution_ms` INT UNSIGNED NOT NULL DEFAULT 0,
                `notes` TEXT DEFAULT NULL,
                PRIMARY KEY (`version`),
                KEY `idx_schema_migrations_status` (`status`),
                KEY `idx_schema_migrations_applied` (`applied_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
}

if (!function_exists('pfgComputeMigrationChecksum')) {
    /**
     * Computes a cross-platform (Windows CRLF / Bluehost Linux LF) normalized SHA-256 checksum
     * so line-ending conversions during Git/cPanel deployment never cause false checksum drift,
     * while any actual SQL/PHP content modification still triggers immediate tamper detection.
     */
    function pfgComputeMigrationChecksum(string $filePath): string
    {
        $raw = (string)file_get_contents($filePath);
        $normalized = rtrim(str_replace(["\r\n", "\r"], "\n", $raw), "\n");
        return hash('sha256', $normalized);
    }
}

if (!function_exists('pfgDiscoverMigrations')) {
    /**
     * Discovers all ordered forward migrations (`.sql` and `.php`) in `database/migrations/`,
     * excluding `*_rollback.*` files.
     */
    function pfgDiscoverMigrations(?string $dir = null): array
    {
        $migrationsDir = $dir ?? (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
        if (!is_dir($migrationsDir)) {
            return [];
        }

        $files = scandir($migrationsDir) ?: [];
        $list = [];
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            if (preg_match('/_rollback\.(sql|php)$/i', $file)) {
                continue;
            }
            if (!preg_match('/^(\d{3}_[a-zA-Z0-9_]+)\.(sql|php)$/', $file, $m)) {
                continue;
            }
            $fullPath = $migrationsDir . DIRECTORY_SEPARATOR . $file;
            if (!is_file($fullPath)) {
                continue;
            }
            $list[] = [
                'version'  => $m[1],
                'type'     => strtolower($m[2]),
                'filename' => $file,
                'path'     => $fullPath,
                'checksum' => pfgComputeMigrationChecksum($fullPath),
            ];
        }

        usort($list, static fn(array $a, array $b): int => strcmp($a['filename'], $b['filename']));
        return $list;
    }
}

if (!function_exists('pfgSplitSqlStatements')) {
    /**
     * Splits a MySQL/MariaDB SQL script into individual executable statements,
     * preserving string literals and stripping `--` single-line comments.
     */
    function pfgSplitSqlStatements(string $sql): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $sql) ?: [];
        $cleanLines = [];
        foreach ($lines as $line) {
            $trim = ltrim($line);
            if ($trim === '' || str_starts_with($trim, '--')) {
                continue;
            }
            $cleanLines[] = $line;
        }
        $joined = implode("\n", $cleanLines);

        $statements = [];
        $buf = '';
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $len = strlen($joined);

        for ($i = 0; $i < $len; $i++) {
            $ch = $joined[$i];
            $prev = $i > 0 ? $joined[$i - 1] : '';

            if ($ch === "'" && !$inDouble && !$inBacktick && $prev !== '\\') {
                $inSingle = !$inSingle;
            } elseif ($ch === '"' && !$inSingle && !$inBacktick && $prev !== '\\') {
                $inDouble = !$inDouble;
            } elseif ($ch === '`' && !$inSingle && !$inDouble) {
                $inBacktick = !$inBacktick;
            }

            if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
                $stmt = trim($buf);
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $buf = '';
            } else {
                $buf .= $ch;
            }
        }
        $tail = trim($buf);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }
}

if (!function_exists('pfgGetMigrationStatus')) {
    /**
     * Returns full status report of discovered vs applied migrations, including checksum drift verification.
     */
    function pfgGetMigrationStatus(PDO $pdo, ?string $dir = null): array
    {
        $discovered = pfgDiscoverMigrations($dir);
        $hasTable = pfgDbTableExists($pdo, 'schema_migrations');
        $appliedMap = [];

        if ($hasTable) {
            $rows = $pdo->query('SELECT * FROM schema_migrations ORDER BY version ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $row) {
                $appliedMap[(string)$row['version']] = $row;
            }
        }

        $items = [];
        $pending = [];
        $checksumMismatches = [];

        foreach ($discovered as $m) {
            $ver = $m['version'];
            $rec = $appliedMap[$ver] ?? null;
            if ($rec && ($rec['status'] ?? '') === 'APPLIED') {
                $checksumOk = hash_equals((string)$rec['checksum_sha256'], $m['checksum']);
                if (!$checksumOk) {
                    $checksumMismatches[] = [
                        'version'          => $ver,
                        'filename'         => $m['filename'],
                        'recordedChecksum' => (string)$rec['checksum_sha256'],
                        'currentChecksum'  => $m['checksum'],
                    ];
                }
                $items[] = [
                    'version'     => $ver,
                    'filename'    => $m['filename'],
                    'state'       => $checksumOk ? 'APPLIED' : 'CHECKSUM_MISMATCH',
                    'appliedAt'   => (string)$rec['applied_at'],
                    'executionMs' => (int)$rec['execution_ms'],
                    'notes'       => $rec['notes'] ?? null,
                ];
            } else {
                $pending[] = $m;
                $items[] = [
                    'version'     => $ver,
                    'filename'    => $m['filename'],
                    'state'       => 'PENDING',
                    'appliedAt'   => null,
                    'executionMs' => null,
                    'notes'       => null,
                ];
            }
        }

        return [
            'hasMigrationsTable' => $hasTable,
            'discoveredCount'    => count($discovered),
            'appliedCount'       => count($discovered) - count($pending),
            'pendingCount'       => count($pending),
            'checksumMismatches' => $checksumMismatches,
            'items'              => $items,
            'pending'            => $pending,
        ];
    }
}

if (!function_exists('pfgRunMigrations')) {
    /**
     * Executes all pending migrations in strict numeric order under a MySQL advisory lock.
     * Aborts immediately if any already-applied migration's checksum has drifted.
     */
    function pfgRunMigrations(PDO $pdo, ?string $dir = null): array
    {
        $lockName = 'pfg27_schema_migration_' . substr(hash('sha256', (string)$pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 16);
        $lockStmt = $pdo->prepare('SELECT GET_LOCK(:lock_name, 15)');
        $lockStmt->execute([':lock_name' => $lockName]);
        $gotLock = (int)$lockStmt->fetchColumn();
        if ($gotLock !== 1) {
            throw new RuntimeException('Could not acquire MySQL migration advisory lock. Another migration may be running.');
        }

        try {
            pfgEnsureMigrationsTable($pdo);
            $status = pfgGetMigrationStatus($pdo, $dir);

            if (!empty($status['checksumMismatches'])) {
                $bad = array_map(static fn(array $x): string => $x['filename'], $status['checksumMismatches']);
                throw new RuntimeException(
                    'Migration checksum mismatch detected for already-applied migration(s): ' . implode(', ', $bad)
                    . '. Never modify an already-applied migration file; create a new numbered migration instead.'
                );
            }

            $appliedNow = [];
            foreach ($status['pending'] as $m) {
                $start = microtime(true);
                $notes = null;

                try {
                    if ($m['type'] === 'sql') {
                        $sql = (string)file_get_contents($m['path']);
                        $statements = pfgSplitSqlStatements($sql);
                        foreach ($statements as $stmtSql) {
                            $pdo->exec($stmtSql);
                        }
                        $notes = jsonEncode(['statementsExecuted' => count($statements)]);
                    } elseif ($m['type'] === 'php') {
                        $runner = require $m['path'];
                        if (!is_callable($runner)) {
                            throw new RuntimeException("PHP migration {$m['filename']} must return a callable.");
                        }
                        $result = $runner($pdo);
                        $notes = is_array($result) ? jsonEncode($result) : (string)$result;
                    }

                    $elapsedMs = (int)round((microtime(true) - $start) * 1000);
                    $ins = $pdo->prepare(
                        "INSERT INTO schema_migrations (version, filename, checksum_sha256, status, applied_at, execution_ms, notes)
                         VALUES (:version, :filename, :checksum, 'APPLIED', :applied_at, :ms, :notes)
                         ON DUPLICATE KEY UPDATE
                             filename = VALUES(filename),
                             checksum_sha256 = VALUES(checksum_sha256),
                             status = 'APPLIED',
                             applied_at = VALUES(applied_at),
                             execution_ms = VALUES(execution_ms),
                             notes = VALUES(notes)"
                    );
                    $ins->execute([
                        ':version'    => $m['version'],
                        ':filename'   => $m['filename'],
                        ':checksum'   => $m['checksum'],
                        ':applied_at' => nowSql(),
                        ':ms'         => $elapsedMs,
                        ':notes'      => $notes,
                    ]);

                    $appliedNow[] = [
                        'version'     => $m['version'],
                        'filename'    => $m['filename'],
                        'executionMs' => $elapsedMs,
                        'notes'       => $notes,
                    ];
                } catch (Throwable $e) {
                    $elapsedMs = (int)round((microtime(true) - $start) * 1000);
                    try {
                        $failIns = $pdo->prepare(
                            "INSERT INTO schema_migrations (version, filename, checksum_sha256, status, applied_at, execution_ms, notes)
                             VALUES (:version, :filename, :checksum, 'FAILED', :applied_at, :ms, :notes)
                             ON DUPLICATE KEY UPDATE
                                 status = 'FAILED',
                                 applied_at = VALUES(applied_at),
                                 execution_ms = VALUES(execution_ms),
                                 notes = VALUES(notes)"
                        );
                        $failIns->execute([
                            ':version'    => $m['version'],
                            ':filename'   => $m['filename'],
                            ':checksum'   => $m['checksum'],
                            ':applied_at' => nowSql(),
                            ':ms'         => $elapsedMs,
                            ':notes'      => 'ERROR: ' . $e->getMessage(),
                        ]);
                    } catch (Throwable $inner) {
                        // ignore secondary logging failure
                    }
                    throw new RuntimeException("Migration {$m['filename']} failed: " . $e->getMessage(), 0, $e);
                }
            }

            return [
                'appliedNow'   => $appliedNow,
                'finalStatus'  => pfgGetMigrationStatus($pdo, $dir),
            ];
        } finally {
            try {
                $rel = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                $rel->execute([':lock_name' => $lockName]);
            } catch (Throwable $e) {
                // ignore
            }
        }
    }
}

if (!function_exists('pfgCleanupRemovedVenues')) {
    /**
     * Safe, idempotent data cleanup removing retired venue rows matching `/sama\s+indoor/i`
     * from `venues`, safely detaching/re-linking dependent rows in `checkin_stations`,
     * `festival_sessions`, and `duty_assignments`, and replacing retired venue text in
     * `programme_items`, `festival_sessions`, `checkins`, `attendance_records`,
     * `volunteer_applications`, `sli_applications`, `cms_sections`, `faq_items`,
     * `announcements`, and optional `programme_sessions` / `event_passes` tables.
     *
     * Works portably on MySQL 8.0, MariaDB 10.4+, and SQLite test databases.
     */
    function pfgCleanupRemovedVenues(PDO $pdo): array
    {
        $isSqlite = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';

        $tableExists = static function (string $table) use ($pdo, $isSqlite): bool {
            if ($isSqlite) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :tbl");
                $st->execute([':tbl' => $table]);
                return (int)$st->fetchColumn() > 0;
            }
            return pfgDbTableExists($pdo, $table);
        };

        $columnExists = static function (string $table, string $column) use ($pdo, $isSqlite, $tableExists): bool {
            if (!$tableExists($table)) {
                return false;
            }
            if ($isSqlite) {
                $safeTable = str_replace('"', '""', $table);
                $st = $pdo->query('PRAGMA table_info("' . $safeTable . '")');
                if ($st) {
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $colInfo) {
                        if (strcasecmp((string)($colInfo['name'] ?? ''), $column) === 0) {
                            return true;
                        }
                    }
                }
                return false;
            }
            return pfgDbColumnExists($pdo, $table, $column);
        };

        $cleanText = static function (string $text, bool $isEventVenue = false): string {
            $out = $text;
            $out = preg_replace('/main\s+gate\s*[—–\-]\s*sama\s+(?:indoor\s+stadium|university)/iu', 'Main Registration Desk — Vadodara', $out) ?? $out;
            $out = preg_replace(
                '/sama\s+(?:indoor\s+stadium|university)\s*&\s*msu\s+baroda/iu',
                $isEventVenue ? 'MSU Baroda & TBC (To Be Confirmed)' : 'MSU Baroda & Participating Vadodara Venues',
                $out
            ) ?? $out;
            $out = preg_replace(
                '/sama\s+(?:indoor\s+stadium|university)\s*&\s*participating\s+vadodara\s+venues/iu',
                $isEventVenue ? 'TBC (To Be Confirmed)' : 'Participating Vadodara Venues',
                $out
            ) ?? $out;
            $out = preg_replace('/\bhosted\s+at\s+sama\s+(?:indoor\s+stadium|university)\s+and\s+university\s+grounds\b/iu', 'hosted across participating Vadodara venues and university grounds', $out) ?? $out;
            $out = preg_replace('/\bat\s+sama\s+(?:indoor\s+stadium|university)\b/iu', 'in Vadodara (venue TBC)', $out) ?? $out;
            $out = preg_replace('/sama\s+(?:indoor\s+stadium|university)\s+vadodara\s*,\s*/iu', '', $out) ?? $out;
            $out = preg_replace(
                '/sama\s+(?:indoor\s+stadium|university)/iu',
                $isEventVenue ? 'TBC (To Be Confirmed)' : 'Participating Vadodara Venues',
                $out
            ) ?? $out;
            return $out;
        };

        $report = [
            'venuesRemoved'        => 0,
            'stationsUpdated'      => 0,
            'referencesDetached'   => 0,
            'textFieldsSanitized'  => [],
        ];

        $retiredVenueIds = [];
        $msuVenueId = null;

        if ($tableExists('venues')) {
            $hasAddress = $columnExists('venues', 'address');
            $vCols = $hasAddress ? 'id, name, address' : 'id, name';
            $vRows = $pdo->query("SELECT {$vCols} FROM `venues`")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($vRows as $vRow) {
                $vid = (string)($vRow['id'] ?? '');
                $vName = (string)($vRow['name'] ?? '');
                $vAddr = (string)($vRow['address'] ?? '');
                if ($vid === '') {
                    continue;
                }
                if (
                    preg_match('/sama\s+(?:indoor|university)/i', $vName) === 1
                    || (preg_match('/\bsama\b/i', $vName) === 1 && preg_match('/sama,\s*vadodara/i', $vAddr) === 1)
                ) {
                    $retiredVenueIds[] = $vid;
                } elseif (
                    $msuVenueId === null
                    && (stripos($vName, 'maharaja sayajirao') !== false || stripos($vName, 'msu baroda') !== false)
                ) {
                    $msuVenueId = $vid;
                }
            }
        }

        // 1. Safely detach FK references in festival_sessions and duty_assignments before deleting venues
        if (!empty($retiredVenueIds)) {
            $placeholders = implode(', ', array_fill(0, count($retiredVenueIds), '?'));
            foreach (['festival_sessions', 'duty_assignments'] as $childTbl) {
                if ($columnExists($childTbl, 'venue_id')) {
                    $det = $pdo->prepare("UPDATE `{$childTbl}` SET `venue_id` = NULL WHERE `venue_id` IN ({$placeholders})");
                    $det->execute($retiredVenueIds);
                    $report['referencesDetached'] += $det->rowCount();
                }
            }
        }

        // 2. Re-link or sanitize checkin_stations referencing retired venues
        if ($tableExists('checkin_stations') && $columnExists('checkin_stations', 'name')) {
            $hasVenueId = $columnExists('checkin_stations', 'venue_id');
            $hasGateCode = $columnExists('checkin_stations', 'gate_code');
            $stCols = ['id', 'name'];
            if ($hasVenueId) {
                $stCols[] = 'venue_id';
            }
            if ($hasGateCode) {
                $stCols[] = 'gate_code';
            }
            $stRows = $pdo->query('SELECT ' . implode(', ', $stCols) . ' FROM `checkin_stations`')->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($stRows as $stRow) {
                $sid = (string)($stRow['id'] ?? '');
                $sName = (string)($stRow['name'] ?? '');
                $sVenueId = $hasVenueId ? (string)($stRow['venue_id'] ?? '') : '';
                $sGateCode = $hasGateCode ? strtoupper(trim((string)($stRow['gate_code'] ?? ''))) : '';

                $pointsToRetired = $hasVenueId && $sVenueId !== '' && in_array($sVenueId, $retiredVenueIds, true);
                $hasRetiredLabel = preg_match('/sama\s+indoor/i', $sName) === 1
                    || in_array($sGateCode, ['SAMA-A', 'SAMA-ACC'], true);

                if (!$pointsToRetired && !$hasRetiredLabel) {
                    continue;
                }

                $newName = $cleanText($sName);
                $newGate = $hasGateCode ? (string)($stRow['gate_code'] ?? '') : null;
                $newVenueId = $pointsToRetired ? $msuVenueId : ($hasVenueId ? ($stRow['venue_id'] ?? null) : null);

                if ($sid === '31000000-0000-4000-8000-000000000001' || $sGateCode === 'SAMA-A') {
                    $newName = 'MSU Baroda — Main Registration Desk A';
                    $newGate = 'MSU-A';
                    $newVenueId = $msuVenueId;
                } elseif ($sid === '31000000-0000-4000-8000-000000000002' || $sGateCode === 'SAMA-ACC') {
                    $newName = 'MSU Baroda — Accessible Priority Desk';
                    $newGate = 'MSU-ACC';
                    $newVenueId = $msuVenueId;
                }

                $sets = ['`name` = :name'];
                $params = [':name' => $newName, ':id' => $sid];
                if ($hasVenueId) {
                    $sets[] = '`venue_id` = :venue_id';
                    $params[':venue_id'] = $newVenueId;
                }
                if ($hasGateCode) {
                    $sets[] = '`gate_code` = :gate_code';
                    $params[':gate_code'] = $newGate;
                }
                $upd = $pdo->prepare('UPDATE `checkin_stations` SET ' . implode(', ', $sets) . ' WHERE `id` = :id');
                $upd->execute($params);
                $report['stationsUpdated'] += $upd->rowCount();
            }
        }

        // 3. Remove retired venue row(s) from venues
        if (!empty($retiredVenueIds) && $tableExists('venues')) {
            $placeholders = implode(', ', array_fill(0, count($retiredVenueIds), '?'));
            $del = $pdo->prepare("DELETE FROM `venues` WHERE `id` IN ({$placeholders})");
            $del->execute($retiredVenueIds);
            $report['venuesRemoved'] += $del->rowCount();
        }

        // 4. Preserve ALL scheduled events (never hard-delete); replace retired venue names with TBC (To Be Confirmed)
        $likeIndoor = '%' . 'sama' . ' ' . 'indoor' . '%';
        $likeUniv   = '%' . 'sama' . ' ' . 'university' . '%';
        $eventVenueCols = ['venue_name', 'venue', 'location'];
        $textTargets = [
            'programme_items'        => ['venue_name', 'description', 'title'],
            'programme_sessions'     => ['venue_name', 'venue', 'location', 'description', 'title'],
            'festival_sessions'      => ['title', 'description'],
            'event_passes'           => ['venue_name', 'venue_label', 'venue', 'location'],
            'checkins'               => ['venue_label'],
            'attendance_records'     => ['venue_label'],
            'volunteer_applications' => ['assigned_venue'],
            'sli_applications'       => ['assigned_venue'],
            'cms_sections'           => ['subtitle', 'body', 'data'],
            'faq_items'              => ['question', 'answer'],
            'announcements'          => ['title', 'message'],
        ];

        foreach ($textTargets as $tbl => $cols) {
            if (!$tableExists($tbl) || !$columnExists($tbl, 'id')) {
                continue;
            }
            foreach ($cols as $col) {
                if (!$columnExists($tbl, $col)) {
                    continue;
                }
                $isEventVenueCol = in_array($tbl, ['programme_items', 'programme_sessions'], true)
                    && in_array($col, $eventVenueCols, true);
                $sel = $pdo->prepare("SELECT `id`, `{$col}` FROM `{$tbl}` WHERE LOWER(COALESCE(`{$col}`, '')) LIKE :p1 OR LOWER(COALESCE(`{$col}`, '')) LIKE :p2");
                $sel->execute([':p1' => $likeIndoor, ':p2' => $likeUniv]);
                $matches = $sel->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $updatedCount = 0;
                foreach ($matches as $mRow) {
                    $orig = (string)($mRow[$col] ?? '');
                    $next = $cleanText($orig, $isEventVenueCol);
                    if ($next !== $orig) {
                        $upd = $pdo->prepare("UPDATE `{$tbl}` SET `{$col}` = :val WHERE `id` = :id");
                        $upd->execute([':val' => $next, ':id' => $mRow['id']]);
                        $updatedCount += $upd->rowCount();
                    }
                }
                if ($updatedCount > 0) {
                    $report['textFieldsSanitized']["{$tbl}.{$col}"] = $updatedCount;
                }
            }
        }

        return $report;
    }
}

if (!function_exists('pfgEnsureGsfcVenuePartner')) {
    /**
     * Safe, idempotent helper for Migration 016:
     *   - Updates any previously-replaced programme_items venues ('Participating Vadodara Venues')
     *     to 'TBC (To Be Confirmed)' (preserving 100% of scheduled events — never deleting them)
     *   - Upserts GSFC University, Vadodara as a published Venue Partner (with official logo)
     *     and adds GSFC University to `venues` if not already present.
     * Works portably on MySQL 8.0, MariaDB 10.4+, and SQLite.
     */
    function pfgEnsureGsfcVenuePartner(PDO $pdo): array
    {
        $isSqlite = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $tableExists = static function (string $table) use ($pdo, $isSqlite): bool {
            if ($isSqlite) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :tbl");
                $st->execute([':tbl' => $table]);
                return (int)$st->fetchColumn() > 0;
            }
            return pfgDbTableExists($pdo, $table);
        };
        $columnExists = static function (string $table, string $column) use ($pdo, $isSqlite, $tableExists): bool {
            if (!$tableExists($table)) {
                return false;
            }
            if ($isSqlite) {
                $safeTable = str_replace('"', '""', $table);
                $st = $pdo->query('PRAGMA table_info("' . $safeTable . '")');
                if ($st) {
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $colInfo) {
                        if (strcasecmp((string)($colInfo['name'] ?? ''), $column) === 0) {
                            return true;
                        }
                    }
                }
                return false;
            }
            return pfgDbColumnExists($pdo, $table, $column);
        };

        $report = [
            'tbcVenuesUpdated' => 0,
            'gsfcVenueAdded'   => 0,
            'gsfcOrgAdded'     => 0,
            'gsfcPartnerAdded' => 0,
        ];

        // 1. Re-run retired-venue cleanup first (sets any remaining Sama events to TBC without deleting)
        pfgCleanupRemovedVenues($pdo);

        // 2. Update any event venues set to generic 'Participating Vadodara Venues' to explicit TBC (To Be Confirmed)
        if ($tableExists('programme_items') && $columnExists('programme_items', 'venue_name')) {
            $u1 = $pdo->prepare("UPDATE `programme_items` SET `venue_name` = 'TBC (To Be Confirmed)' WHERE `venue_name` = 'Participating Vadodara Venues'");
            $u1->execute();
            $report['tbcVenuesUpdated'] += $u1->rowCount();

            $u2 = $pdo->prepare("UPDATE `programme_items` SET `venue_name` = 'MSU Baroda & TBC (To Be Confirmed)' WHERE `venue_name` = 'MSU Baroda & Participating Vadodara Venues'");
            $u2->execute();
            $report['tbcVenuesUpdated'] += $u2->rowCount();
        }

        // Resolve active edition ID
        $editionId = '00000000-0000-4000-8000-000000002027';
        if ($tableExists('festival_editions')) {
            $edStmt = $pdo->query("SELECT `id` FROM `festival_editions` WHERE `is_active` = 1 LIMIT 1");
            $foundEd = $edStmt ? $edStmt->fetchColumn() : false;
            if (is_string($foundEd) && trim($foundEd) !== '') {
                $editionId = trim($foundEd);
            }
        }

        $now = date('Y-m-d H:i:s');
        $gsfcVenueId   = '30000000-0000-4000-8000-000000000004';
        $gsfcOrgId     = '60000000-0000-4000-8000-000000000012';
        $gsfcPartnerId = '61000000-0000-4000-8000-000000000012';

        // 3. Add GSFC University to `venues` if not already present
        if ($tableExists('venues') && $columnExists('venues', 'name')) {
            $chkV = $pdo->query("SELECT COUNT(*) FROM `venues` WHERE LOWER(`name`) LIKE '%gsfc%'");
            if ((int)($chkV ? $chkV->fetchColumn() : 0) === 0) {
                $cols = ['id', 'edition_id', 'name', 'address', 'confirmation_status', 'accessibility_features', 'capacity'];
                $vals = [':id', ':ed', ':name', ':addr', ':status', ':feat', ':cap'];
                $params = [
                    ':id'     => $gsfcVenueId,
                    ':ed'     => $editionId,
                    ':name'   => 'GSFC University, Vadodara',
                    ':addr'   => 'Vigyan Bhavan, P. O. Fertilizernagar, Vadodara - 391750, Gujarat',
                    ':status' => 'COMMITTED',
                    ':feat'   => '["Venue partner campus"]',
                    ':cap'    => 2000,
                ];
                if ($columnExists('venues', 'created_at')) {
                    $cols[] = 'created_at';
                    $vals[] = ':now';
                    $params[':now'] = $now;
                }
                $insV = $pdo->prepare('INSERT INTO `venues` (`' . implode('`, `', $cols) . '`) VALUES (' . implode(', ', $vals) . ')');
                $insV->execute($params);
                $report['gsfcVenueAdded'] = $insV->rowCount();
            }
        }

        // 4. Add GSFC University to `organizations` and `partners` as Venue Partner
        if ($tableExists('organizations') && $tableExists('partners')) {
            $findOrg = $pdo->query("SELECT `id` FROM `organizations` WHERE LOWER(`name`) LIKE '%gsfc%' LIMIT 1");
            $existingOrgId = $findOrg ? $findOrg->fetchColumn() : false;
            if (is_string($existingOrgId) && $existingOrgId !== '') {
                $gsfcOrgId = $existingOrgId;
            } else {
                $orgCols = ['id', 'name', 'short_name', 'logo_url', 'logo_alt_text', 'description'];
                $orgVals = [':id', ':name', ':short', ':logo', ':alt', ':desc'];
                $orgParams = [
                    ':id'    => $gsfcOrgId,
                    ':name'  => 'GSFC University, Vadodara',
                    ':short' => 'GSFC University',
                    ':logo'  => '/assets/logos/gsfc-university.png',
                    ':alt'   => 'GSFC University, Vadodara official logo',
                    ':desc'  => 'Venue partner hosting inclusive sessions and festival activities in Vadodara.',
                ];
                if ($columnExists('organizations', 'website_url')) {
                    $orgCols[] = 'website_url';
                    $orgVals[] = ':web';
                    $orgParams[':web'] = 'https://www.gsfcuniversity.ac.in/';
                }
                if ($columnExists('organizations', 'created_at')) {
                    $orgCols[] = 'created_at';
                    $orgVals[] = ':now';
                    $orgParams[':now'] = $now;
                }
                $insO = $pdo->prepare('INSERT INTO `organizations` (`' . implode('`, `', $orgCols) . '`) VALUES (' . implode(', ', $orgVals) . ')');
                $insO->execute($orgParams);
                $report['gsfcOrgAdded'] = $insO->rowCount();
            }

            $chkP = $pdo->prepare("SELECT COUNT(*) FROM `partners` WHERE `organization_id` = :oid");
            $chkP->execute([':oid' => $gsfcOrgId]);
            if ((int)$chkP->fetchColumn() === 0) {
                $pCols = ['id', 'edition_id', 'organization_id', 'category', 'consent_verified', 'display_order', 'status'];
                $pVals = [':id', ':ed', ':oid', ':cat', ':cons', ':ord', ':stat'];
                $pParams = [
                    ':id'   => $gsfcPartnerId,
                    ':ed'   => $editionId,
                    ':oid'  => $gsfcOrgId,
                    ':cat'  => 'Venue Partners',
                    ':cons' => 1,
                    ':ord'  => 7,
                    ':stat' => 'PUBLISHED',
                ];
                if ($columnExists('partners', 'created_at')) {
                    $pCols[] = 'created_at';
                    $pVals[] = ':now';
                    $pParams[':now'] = $now;
                }
                if ($columnExists('partners', 'updated_at')) {
                    $pCols[] = 'updated_at';
                    $pVals[] = ':upd';
                    $pParams[':upd'] = $now;
                }
                $insP = $pdo->prepare('INSERT INTO `partners` (`' . implode('`, `', $pCols) . '`) VALUES (' . implode(', ', $pVals) . ')');
                $insP->execute($pParams);
                $report['gsfcPartnerAdded'] = $insP->rowCount();
            }
        }

        return $report;
    }
}

