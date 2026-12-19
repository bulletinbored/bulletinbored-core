<?php

/**
 * DatabaseBackup — consistent, verified database snapshots used before core
 * updates and pending migrations.
 *
 * SQLite uses VACUUM INTO (a consistent snapshot, safe with WAL). MySQL and
 * MariaDB use a PHP exporter when mysqldump is unavailable; the dump is written
 * to a temporary file, verified non-empty and atomically renamed. Callers get an
 * explicit ok/error result instead of a silent best-effort attempt.
 */

/**
 * @return array{ok:bool,path:?string,error:?string,skipped:bool}
 */
function bb_backup_database(?PDO $pdo, array $config, string $backupDir, string $prefix = 'db'): array
{
    $driver = (string)($config['db_driver'] ?? 'sqlite');
    if ($pdo instanceof PDO) {
        try {
            $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable $e) {
        }
    }
    if ($driver === 'sqlite') {
        $result = bb_backup_database_sqlite($pdo, $config, $backupDir, $prefix);
    } elseif ($driver === 'mysql') {
        if (!$pdo instanceof PDO) {
            if (empty($config['db_name'])) {
                return ['ok' => true, 'path' => null, 'error' => null, 'skipped' => true];
            }
            try {
                $dsn = 'mysql:host=' . ($config['db_host'] ?? 'localhost') . ';dbname=' . $config['db_name'] . ';charset=utf8mb4';
                $pdo = new PDO($dsn, (string)($config['db_user'] ?? ''), (string)($config['db_pass'] ?? ''));
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            } catch (Throwable $e) {
                return ['ok' => false, 'path' => null, 'error' => 'Cannot connect for MySQL backup: ' . $e->getMessage(), 'skipped' => false];
            }
        }
        $result = bb_backup_database_mysql($pdo, $backupDir, $prefix, [
            'allow_non_transactional' => !empty($config['backup_allow_non_transactional']),
        ]);
    } else {
        return ['ok' => true, 'path' => null, 'error' => null, 'skipped' => true];
    }
    if (!empty($result['ok']) && !empty($result['path'])) {
        try {
            $count = (int)($config['backup_retention_count'] ?? 5);
            $days = (int)($config['backup_retention_days'] ?? 30);
            bb_backup_prune($backupDir, $count, $days);
        } catch (Throwable $e) {
            error_log('DatabaseBackup: retention cleanup failed: ' . $e->getMessage());
        }
    }
    return $result;
}

function bb_backup_ensure_dir(string $dir): bool
{
    if (is_dir($dir)) {
        return is_writable($dir);
    }
    return @mkdir($dir, 0755, true) || is_dir($dir);
}

/**
 * @return array{ok:bool,path:?string,error:?string,skipped:bool}
 */
function bb_backup_database_sqlite(?PDO $pdo, array $config, string $backupDir, string $prefix): array
{
    $file = '';
    if ($pdo instanceof PDO) {
        try {
            foreach ($pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (($row['name'] ?? '') === 'main') {
                    $file = (string)($row['file'] ?? '');
                    break;
                }
            }
        } catch (Throwable $e) {
        }
    }
    if ($file === '' && !empty($config['db_path'])) {
        $candidate = (string)$config['db_path'];
        if ($candidate !== '' && is_file($candidate)) {
            $file = $candidate;
        }
    }
    if ($file === '' || !is_file($file)) {
        // In-memory databases or a fresh install with no database file yet.
        return ['ok' => true, 'path' => null, 'error' => null, 'skipped' => true];
    }
    if (!bb_backup_ensure_dir($backupDir)) {
        return ['ok' => false, 'path' => null, 'error' => 'Cannot create database backup directory: ' . $backupDir, 'skipped' => false];
    }
    $stamp = date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    $dest = rtrim($backupDir, '/') . '/' . $prefix . '_' . $stamp . '_' . basename($file);
    if (is_file($dest)) {
        return ['ok' => false, 'path' => null, 'error' => 'Backup destination already exists: ' . $dest, 'skipped' => false];
    }
    try {
        $ownPdo = false;
        if (!$pdo instanceof PDO) {
            $pdo = new PDO('sqlite:' . $file);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $ownPdo = true;
        }
        $pdo->exec('VACUUM INTO ' . $pdo->quote($dest));
        if ($ownPdo) {
            $pdo = null;
        }
    } catch (Throwable $e) {
        @unlink($dest);
        return ['ok' => false, 'path' => null, 'error' => 'SQLite VACUUM INTO failed: ' . $e->getMessage(), 'skipped' => false];
    }
    if (!is_file($dest) || (int)@filesize($dest) <= 0) {
        @unlink($dest);
        return ['ok' => false, 'path' => null, 'error' => 'SQLite backup file was not created or is empty', 'skipped' => false];
    }
    return ['ok' => true, 'path' => $dest, 'error' => null, 'skipped' => false];
}

/**
 * Write the exact byte count to the dump stream, failing on short writes.
 *
 * @param resource $fp
 */
function bb_backup_write($fp, string $data): void
{
    $length = strlen($data);
    $written = 0;
    while ($written < $length) {
        $chunk = $written === 0 && $length <= 1048576 ? $data : substr($data, $written, 1048576);
        $result = @fwrite($fp, $chunk);
        if ($result === false || $result === 0) {
            throw new RuntimeException('write failed (disk full or I/O error)');
        }
        $written += $result;
    }
}

function bb_backup_mysql_ident(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

function bb_backup_mysql_strip_definer(string $sql): string
{
    $stripped = preg_replace('/DEFINER\s*=\s*(?:`[^`]*`(?:\s*@\s*`[^`]*`)?|\'[^\']*\'(?:\s*@\s*\'[^\']*\')?|[A-Za-z0-9_.-]+(?:\s*@\s*[A-Za-z0-9_.%:-]+)?)\s*/i', '', $sql, 1);
    return is_string($stripped) ? $stripped : $sql;
}

/**
 * Portable PHP-based MySQL/MariaDB dump fallback (no shell dependency).
 *
 * Exports base tables and data, views and triggers. Requires a consistent
 * snapshot transaction; otherwise the backup is aborted instead of producing an
 * inconsistent file. Every write is checked for the exact byte count, a footer
 * marker is appended and the finished file is verified before being renamed.
 *
 * @return array{ok:bool,path:?string,error:?string,skipped:bool}
 */
function bb_backup_database_mysql(PDO $pdo, string $backupDir, string $prefix, array $options = []): array
{
    if (!bb_backup_ensure_dir($backupDir)) {
        return ['ok' => false, 'path' => null, 'error' => 'Cannot create database backup directory: ' . $backupDir, 'skipped' => false];
    }
    $stamp = date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    $dest = rtrim($backupDir, '/') . '/' . $prefix . '_' . $stamp . '.sql';
    $tmp = $dest . '.tmp';
    $fp = @fopen($tmp, 'wb');
    if ($fp === false) {
        return ['ok' => false, 'path' => null, 'error' => 'Cannot open database backup file: ' . $tmp, 'skipped' => false];
    }
    $startedTransaction = false;
    try {
        // A consistent snapshot is mandatory: never silently export a
        // potentially inconsistent database.
        if ($pdo->inTransaction()) {
            throw new RuntimeException('connection already has an open transaction; cannot start a consistent snapshot');
        }
        try {
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ # bulletinbored snapshot isolation');
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $startedTransaction = true;
        } catch (Throwable $e) {
            throw new RuntimeException('cannot start consistent snapshot: ' . $e->getMessage(), 0, $e);
        }

        $tablesStmt = $pdo->query('SHOW FULL TABLES');
        $tables = [];
        $views = [];
        foreach ($tablesStmt->fetchAll(PDO::FETCH_NUM) as $row) {
            $name = (string)($row[0] ?? '');
            $type = strtoupper((string)($row[1] ?? ''));
            if ($name === '') {
                continue;
            }
            if ($type === 'BASE TABLE') {
                $tables[] = $name;
            } elseif ($type === 'VIEW') {
                $views[] = $name;
            }
        }

        // Transactional snapshot does not cover non-transactional engines
        // (MyISAM, etc.): fail closed unless explicitly allowed.
        $nonTransactional = [];
        try {
            $engStmt = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'");
            foreach ($engStmt->fetchAll(PDO::FETCH_ASSOC) as $engRow) {
                $engine = strtoupper((string)($engRow['ENGINE'] ?? ''));
                if ($engine !== '' && $engine !== 'INNODB') {
                    $nonTransactional[] = (string)($engRow['TABLE_NAME'] ?? '?') . ' (' . $engine . ')';
                }
            }
        } catch (Throwable $e) {
        }
        if ($nonTransactional !== [] && empty($options['allow_non_transactional'])) {
            throw new RuntimeException('non-transactional tables prevent a consistent snapshot: ' . implode(', ', $nonTransactional) . ' (set backup_allow_non_transactional to override)');
        }

        // Order views so dependent views are created after the views they use.
        $viewDeps = [];
        $viewSet = array_flip($views);
        try {
            $usageStmt = $pdo->query("SELECT VIEW_NAME, TABLE_NAME FROM information_schema.VIEW_TABLE_USAGE WHERE VIEW_SCHEMA = DATABASE() AND TABLE_SCHEMA = DATABASE()");
            foreach ($usageStmt->fetchAll(PDO::FETCH_ASSOC) as $usageRow) {
                $v = (string)($usageRow['VIEW_NAME'] ?? '');
                $dep = (string)($usageRow['TABLE_NAME'] ?? '');
                if ($v !== '' && $dep !== '' && isset($viewSet[$dep])) {
                    $viewDeps[$v][$dep] = true;
                }
            }
        } catch (Throwable $e) {
            // MariaDB builds without VIEW_TABLE_USAGE: inspect VIEW_DEFINITION
            // for references to other views instead.
            try {
                $defsStmt = $pdo->query("SELECT TABLE_NAME, VIEW_DEFINITION FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()");
                foreach ($defsStmt->fetchAll(PDO::FETCH_ASSOC) as $defRow) {
                    $v = (string)($defRow['TABLE_NAME'] ?? '');
                    $definition = (string)($defRow['VIEW_DEFINITION'] ?? '');
                    if ($v === '' || $definition === '') {
                        continue;
                    }
                    foreach ($views as $candidate) {
                        if ($candidate === $v) {
                            continue;
                        }
                        if (preg_match('/(?:`|\'|"|\b)' . preg_quote($candidate, '/') . '(?:`|\'|"|\b)/i', $definition)) {
                            $viewDeps[$v][$candidate] = true;
                        }
                    }
                }
            } catch (Throwable $e2) {
            }
        }
        $orderedViews = [];
        $visiting = [];
        $visited = [];
        $visitView = function (string $view) use (&$visitView, &$orderedViews, &$visiting, &$visited, $viewDeps, $views): void {
            if (isset($visited[$view]) || isset($visiting[$view])) {
                return;
            }
            $visiting[$view] = true;
            foreach (array_keys($viewDeps[$view] ?? []) as $dep) {
                $visitView($dep);
            }
            unset($visiting[$view]);
            $visited[$view] = true;
            $orderedViews[] = $view;
        };
        foreach ($views as $view) {
            $visitView($view);
        }

        bb_backup_write($fp, "-- bulletinbored database backup\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        if ($nonTransactional !== []) {
            bb_backup_write($fp, "-- WARNING: non-transactional tables: " . implode(', ', $nonTransactional) . "\n");
        }

        foreach ($tables as $table) {
            $quotedTable = bb_backup_mysql_ident($table);
            $createStmt = $pdo->query('SHOW CREATE TABLE ' . $quotedTable);
            $createRow = $createStmt->fetch(PDO::FETCH_NUM);
            $createSql = (string)($createRow[1] ?? '');
            if ($createSql === '') {
                throw new RuntimeException('SHOW CREATE TABLE failed for ' . $table);
            }
            bb_backup_write($fp, "DROP TABLE IF EXISTS {$quotedTable};\n{$createSql};\n");

            // Exclude generated columns from INSERT: MySQL rejects explicit
            // values for generated columns.
            $writeColumns = [];
            try {
                $colStmt = $pdo->prepare("SELECT COLUMN_NAME, EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION");
                $colStmt->execute([$table]);
                foreach ($colStmt->fetchAll(PDO::FETCH_ASSOC) as $colRow) {
                    $extra = strtoupper((string)($colRow['EXTRA'] ?? ''));
                    $generation = trim((string)($colRow['GENERATION_EXPRESSION'] ?? ''));
                    // Only real generated columns (VIRTUAL/STORED GENERATED)
                    // must be excluded; DEFAULT_GENERATED is a default-value
                    // expression (e.g. DEFAULT CURRENT_TIMESTAMP) and must be
                    // exported to preserve historical dates.
                    if (str_contains($extra, 'VIRTUAL GENERATED') || str_contains($extra, 'STORED GENERATED') || $generation !== '') {
                        continue;
                    }
                    $writeColumns[] = (string)$colRow['COLUMN_NAME'];
                }
            } catch (Throwable $e) {
                $writeColumns = [];
            }
            $selectColumns = [];
            if ($writeColumns !== []) {
                foreach ($writeColumns as $colName) {
                    $selectColumns[] = bb_backup_mysql_ident($colName);
                }
                $selectSql = implode(', ', $selectColumns);
                $select = $pdo->query('SELECT ' . $selectSql . ' FROM ' . $quotedTable);
                $columnSql = ' (' . $selectSql . ')';
            } else {
                $select = $pdo->query('SELECT * FROM ' . $quotedTable);
                $columnSql = '';
            }
            while (($row = $select->fetch(PDO::FETCH_NUM)) !== false) {
                $values = [];
                foreach ($row as $value) {
                    $values[] = $value === null ? 'NULL' : $pdo->quote((string)$value);
                }
                bb_backup_write($fp, 'INSERT INTO ' . $quotedTable . $columnSql . ' VALUES (' . implode(',', $values) . ");\n");
            }
        }

        foreach ($orderedViews as $view) {
            $quotedView = bb_backup_mysql_ident($view);
            $viewStmt = $pdo->query('SHOW CREATE VIEW ' . $quotedView);
            $viewRow = $viewStmt->fetch(PDO::FETCH_NUM);
            $viewSql = (string)($viewRow[1] ?? '');
            if ($viewSql === '') {
                throw new RuntimeException('SHOW CREATE VIEW failed for ' . $view);
            }
            $viewSql = bb_backup_mysql_strip_definer($viewSql);
            $viewSql = preg_replace('/^CREATE\s+/i', 'CREATE OR REPLACE ', $viewSql, 1) ?? $viewSql;
            bb_backup_write($fp, "DROP VIEW IF EXISTS {$quotedView};\n{$viewSql};\n");
        }

        $triggerStmt = $pdo->query('SHOW TRIGGERS');
        $triggers = $triggerStmt !== false ? $triggerStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        foreach ($triggers as $trigger) {
            $name = (string)($trigger['Trigger'] ?? '');
            if ($name === '') {
                continue;
            }
            $quotedTrigger = bb_backup_mysql_ident($name);
            $createTrigger = $pdo->query('SHOW CREATE TRIGGER ' . $quotedTrigger);
            $triggerRow = $createTrigger !== false ? $createTrigger->fetch(PDO::FETCH_ASSOC) : false;
            $triggerSql = '';
            if (is_array($triggerRow)) {
                foreach ($triggerRow as $value) {
                    if (is_string($value) && preg_match('/^\s*CREATE\b/i', $value)) {
                        $triggerSql = trim($value);
                        break;
                    }
                }
            }
            if ($triggerSql === '') {
                throw new RuntimeException('SHOW CREATE TRIGGER failed for ' . $name);
            }
            $triggerSql = bb_backup_mysql_strip_definer($triggerSql);
            bb_backup_write($fp, "DELIMITER $$\nDROP TRIGGER IF EXISTS {$quotedTrigger}$$\n{$triggerSql}$$\nDELIMITER ;\n");
        }

        $footer = "-- bulletinbored backup complete\n";
        bb_backup_write($fp, "SET FOREIGN_KEY_CHECKS=1;\n{$footer}");
        fclose($fp);
        $fp = null;

        try {
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            throw new RuntimeException('cannot commit backup snapshot: ' . $e->getMessage(), 0, $e);
        }
        $startedTransaction = false;

        $size = is_file($tmp) ? (int)@filesize($tmp) : 0;
        if ($size <= 0) {
            throw new RuntimeException('MySQL backup file is empty');
        }
        $tail = (string)@file_get_contents($tmp, false, null, max(0, $size - 256));
        if (!str_contains($tail, '-- bulletinbored backup complete')) {
            throw new RuntimeException('MySQL backup is incomplete (footer missing)');
        }
        if (!@rename($tmp, $dest)) {
            throw new RuntimeException('Cannot finalize MySQL backup file');
        }
        return ['ok' => true, 'path' => $dest, 'error' => null, 'skipped' => false];
    } catch (Throwable $e) {
        if (is_resource($fp)) {
            fclose($fp);
        }
        @unlink($tmp);
        if ($startedTransaction) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable $e2) {}
        }
        return ['ok' => false, 'path' => null, 'error' => 'MySQL PHP dump failed: ' . $e->getMessage(), 'skipped' => false];
    }
}


/**
 * Directory used for automatic database/core backups.
 */
function bb_backup_default_dir(): string
{
    return dirname(__DIR__) . '/data/backups';
}

function bb_backup_dir_size(string $path): int
{
    if (is_file($path)) {
        return (int)@filesize($path);
    }
    if (!is_dir($path) || is_link($path)) {
        return 0;
    }
    $size = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if ($file->isFile() && !$file->isLink()) {
            $size += (int)$file->getSize();
        }
    }
    return $size;
}

/**
 * List recognized core-update and database backup artifacts in $backupDir.
 *
 * @return array<int, array{name:string,type:string,path:string,size:int,mtime:int,complete:bool,downloadable:bool}>
 */
function bb_backup_list_all(string $backupDir): array
{
    if (!is_dir($backupDir)) {
        return [];
    }
    $entries = [];
    foreach (scandir($backupDir) ?: [] as $name) {
        if ($name === '.' || $name === '..' || $name[0] === '.' || str_ends_with($name, '.tmp')) {
            continue;
        }
        $path = rtrim($backupDir, '/') . '/' . $name;
        if (is_link($path)) {
            continue;
        }
        if (is_dir($path) && str_starts_with($name, 'core_')) {
            $manifestPath = $path . '.json';
            $complete = false;
            if (is_file($manifestPath)) {
                $manifest = json_decode((string)@file_get_contents($manifestPath), true);
                $complete = is_array($manifest) && !empty($manifest['complete']);
            }
            $entries[] = [
                'name' => $name,
                'type' => 'core',
                'path' => $path,
                'size' => bb_backup_dir_size($path),
                'mtime' => (int)@filemtime($path),
                'complete' => $complete,
                'downloadable' => true,
            ];
        } elseif (is_file($path)) {
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($ext, ['sql', 'sqlite', 'db'], true)) {
                $size = (int)@filesize($path);
                $entries[] = [
                    'name' => $name,
                    'type' => 'database',
                    'path' => $path,
                    'size' => $size,
                    'mtime' => (int)@filemtime($path),
                    'complete' => $size > 0,
                    'downloadable' => true,
                ];
            }
        }
    }
    usort($entries, fn($a, $b) => ($b['mtime'] <=> $a['mtime']) ?: strcmp($b['name'], $a['name']));
    return $entries;
}

/**
 * @return array{bytes:int,count:int,core_count:int,database_count:int}
 */
function bb_backup_usage(string $backupDir): array
{
    $entries = bb_backup_list_all($backupDir);
    $bytes = 0;
    $core = 0;
    $db = 0;
    foreach ($entries as $entry) {
        $bytes += (int)$entry['size'];
        if ($entry['type'] === 'core') {
            $core++;
        } else {
            $db++;
        }
    }
    return ['bytes' => $bytes, 'count' => count($entries), 'core_count' => $core, 'database_count' => $db];
}

/**
 * Look up a backup entry by basename (never accepts paths).
 */
function bb_backup_find(string $backupDir, string $name): ?array
{
    $name = basename(trim($name));
    if ($name === '' || $name === '.' || $name === '..') {
        return null;
    }
    foreach (bb_backup_list_all($backupDir) as $entry) {
        if ($entry['name'] === $name) {
            return $entry;
        }
    }
    return null;
}

function bb_backup_delete_tree(string $path): bool
{
    if (!is_dir($path) || is_link($path)) {
        return @unlink($path);
    }
    $items = @scandir($path);
    if ($items === false) {
        return false;
    }
    $ok = true;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $child = $path . '/' . $item;
        $removed = (is_dir($child) && !is_link($child)) ? bb_backup_delete_tree($child) : @unlink($child);
        if (!$removed) {
            $ok = false;
        }
    }
    return $ok && @rmdir($path);
}

function bb_backup_delete_entry(string $backupDir, string $name): bool
{
    $entry = bb_backup_find($backupDir, $name);
    if ($entry === null) {
        return false;
    }
    $path = $entry['path'];
    if ($entry['type'] === 'core') {
        $manifest = $path . '.json';
        if (is_file($manifest)) {
            @unlink($manifest);
        }
        return bb_backup_delete_tree($path);
    }
    return @unlink($path);
}

/**
 * Retention cleanup: keep the newest $keepCount complete backups per type and
 * anything newer than $keepDays days; delete older entries.
 *
 * @return array{removed:array<int,string>,freed_bytes:int,kept:int}
 */
function bb_backup_prune(string $backupDir, int $keepCount = 5, int $keepDays = 30): array
{
    $entries = bb_backup_list_all($backupDir);
    if ($entries === []) {
        return ['removed' => [], 'freed_bytes' => 0, 'kept' => 0];
    }
    $keepCount = max(0, $keepCount);
    $keepDays = max(0, $keepDays);
    $cutoff = time() - ($keepDays * 86400);
    $validSeen = ['core' => 0, 'database' => 0];
    $toDelete = [];
    $kept = 0;
    foreach ($entries as $entry) {
        $type = $entry['type'];
        $isValid = !empty($entry['complete']);
        $keep = false;
        if ($isValid) {
            if ($validSeen[$type] < $keepCount) {
                $validSeen[$type]++;
                $keep = true;
            } elseif ($keepDays > 0 && (int)$entry['mtime'] >= $cutoff) {
                $keep = true;
            }
        } else {
            // Incomplete/empty artifacts are only kept briefly for inspection.
            $keep = $keepDays > 0 && (int)$entry['mtime'] >= $cutoff;
        }
        if ($keep) {
            $kept++;
        } else {
            $toDelete[] = $entry;
        }
    }
    $removed = [];
    $freed = 0;
    foreach ($toDelete as $entry) {
        $size = (int)$entry['size'];
        if (bb_backup_delete_entry($backupDir, $entry['name'])) {
            $removed[] = $entry['name'];
            $freed += $size;
        } else {
            error_log('DatabaseBackup: could not prune ' . $entry['name']);
        }
    }
    return ['removed' => $removed, 'freed_bytes' => $freed, 'kept' => $kept];
}
