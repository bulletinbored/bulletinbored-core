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
 * Portable PHP-based MySQL/MariaDB dump fallback (no shell dependency).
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
        $tablesStmt = $pdo->query('SHOW FULL TABLES');
        $tables = [];
        foreach ($tablesStmt->fetchAll(PDO::FETCH_NUM) as $row) {
            $name = (string)($row[0] ?? '');
            $type = strtoupper((string)($row[1] ?? ''));
            if ($name !== '' && $type === 'BASE TABLE') {
                $tables[] = $name;
            }
        }
        // Use a consistent snapshot when running on InnoDB.
        try {
            if (!$pdo->inTransaction()) {
                $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
                $startedTransaction = true;
            }
        } catch (Throwable $e) {
            $startedTransaction = false;
        }
        if (@fwrite($fp, "-- bulletinbored database backup\nSET FOREIGN_KEY_CHECKS=0;\n") === false) {
            throw new RuntimeException('write failed');
        }
        foreach ($tables as $table) {
            $quotedTable = '`' . str_replace('`', '``', $table) . '`';
            $createStmt = $pdo->query('SHOW CREATE TABLE ' . $quotedTable);
            $createRow = $createStmt->fetch(PDO::FETCH_NUM);
            $createSql = (string)($createRow[1] ?? '');
            if ($createSql === '') {
                throw new RuntimeException('SHOW CREATE TABLE failed for ' . $table);
            }
            $chunk = "DROP TABLE IF EXISTS {$quotedTable};\n{$createSql};\n";
            if (@fwrite($fp, $chunk) === false) {
                throw new RuntimeException('write failed');
            }
            $select = $pdo->query('SELECT * FROM ' . $quotedTable);
            while (($row = $select->fetch(PDO::FETCH_ASSOC)) !== false) {
                $values = [];
                foreach ($row as $value) {
                    if ($value === null) {
                        $values[] = 'NULL';
                    } elseif (is_int($value) || is_float($value)) {
                        $values[] = (string)$value;
                    } else {
                        $values[] = $pdo->quote((string)$value);
                    }
                }
                $line = 'INSERT INTO ' . $quotedTable . ' VALUES (' . implode(',', $values) . ");\n";
                if (@fwrite($fp, $line) === false) {
                    throw new RuntimeException('write failed');
                }
            }
        }
        if (@fwrite($fp, "SET FOREIGN_KEY_CHECKS=1;\n") === false) {
            throw new RuntimeException('write failed');
        }
        fclose($fp);
        $fp = null;
        if ($startedTransaction) {
            try { $pdo->commit(); } catch (Throwable $e) {}
        }
        if (!is_file($tmp) || (int)@filesize($tmp) <= 0) {
            @unlink($tmp);
            return ['ok' => false, 'path' => null, 'error' => 'MySQL backup file is empty', 'skipped' => false];
        }
        if (!@rename($tmp, $dest)) {
            @unlink($tmp);
            return ['ok' => false, 'path' => null, 'error' => 'Cannot finalize MySQL backup file', 'skipped' => false];
        }
        return ['ok' => true, 'path' => $dest, 'error' => null, 'skipped' => false];
    } catch (Throwable $e) {
        if (is_resource($fp)) {
            fclose($fp);
        }
        @unlink($tmp);
        if ($startedTransaction && $pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (Throwable $e2) {}
        }
        return ['ok' => false, 'path' => null, 'error' => 'MySQL PHP dump failed: ' . $e->getMessage(), 'skipped' => false];
    }
}
