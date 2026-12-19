<?php

/**
 * Hardening for the persistent email queue: atomic claiming, retry backoff and
 * privacy cleanup of already-delivered messages (which may contain reset
 * tokens and verification links).
 */
class EmailQueueProcessing
{
    public function irreversible(): bool
    {
        return false;
    }

    private function hasTable(PDO $pdo, string $table): bool
    {
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'mysql') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
                $stmt->execute([$table]);
                return (int)$stmt->fetchColumn() > 0;
            }
            $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
            $stmt->execute([$table]);
            return $stmt->fetchColumn() !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function hasColumn(PDO $pdo, string $table, string $column): bool
    {
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'mysql') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
                $stmt->execute([$table, $column]);
                return (int)$stmt->fetchColumn() > 0;
            }
            $stmt = $pdo->query("PRAGMA table_info(" . $table . ")");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ((string)($row['name'] ?? '') === $column) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            return false;
        }
        return false;
    }

    public function up(PDO $pdo): void
    {
        if (!$this->hasTable($pdo, 'email_queue')) {
            return;
        }
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        foreach (['claimed_at', 'available_at'] as $column) {
            if (!$this->hasColumn($pdo, 'email_queue', $column)) {
                $pdo->exec($driver === 'mysql'
                    ? "ALTER TABLE email_queue ADD COLUMN {$column} DATETIME NULL"
                    : "ALTER TABLE email_queue ADD COLUMN {$column} DATETIME NULL");
            }
        }
        try {
            // Remove sensitive payloads retained by earlier queue rows.
            $pdo->exec("UPDATE email_queue SET body = '' WHERE status IN ('sent', 'failed')");
            $pdo->exec("DELETE FROM email_queue WHERE status = 'sent' AND created_at < " . $pdo->quote(date('Y-m-d H:i:s', time() - 86400)));
        } catch (Throwable $e) {
        }
    }

    public function down(PDO $pdo): void
    {
    }
}
