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
        return bb_backup_database_sqlite($pdo, $config, $backupDir, $prefix);
    }
    if ($driver === 'mysql') {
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
        return bb_backup_database_mysql($pdo, $backupDir, $prefix);
    }
    return ['ok' => true, 'path' => null, 'error' => null, 'skipped' => true];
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
function bb_backup_database_mysql(PDO $pdo, string $backupDir, string $prefix): array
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

        bb_backup_write($fp, "-- bulletinbored database backup\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");

        foreach ($tables as $table) {
            $quotedTable = bb_backup_mysql_ident($table);
            $createStmt = $pdo->query('SHOW CREATE TABLE ' . $quotedTable);
            $createRow = $createStmt->fetch(PDO::FETCH_NUM);
            $createSql = (string)($createRow[1] ?? '');
            if ($createSql === '') {
                throw new RuntimeException('SHOW CREATE TABLE failed for ' . $table);
            }
            bb_backup_write($fp, "DROP TABLE IF EXISTS {$quotedTable};\n{$createSql};\n");
            $select = $pdo->query('SELECT * FROM ' . $quotedTable);
            while (($row = $select->fetch(PDO::FETCH_ASSOC)) !== false) {
                $values = [];
                foreach ($row as $value) {
                    $values[] = $value === null ? 'NULL' : $pdo->quote((string)$value);
                }
                bb_backup_write($fp, 'INSERT INTO ' . $quotedTable . ' VALUES (' . implode(',', $values) . ");\n");
            }
        }

        foreach ($views as $view) {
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
