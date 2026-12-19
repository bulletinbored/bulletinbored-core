<?php

/**
 * Optional TOTP two-factor authentication columns on users.
 */
class TwoFactorAuth
{
    public function irreversible(): bool
    {
        return false;
    }

    private function hasColumn(PDO $pdo, string $column): bool
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        try {
            if ($driver === 'mysql') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = ?");
                $stmt->execute([$column]);
                return (int)$stmt->fetchColumn() > 0;
            }
            $stmt = $pdo->query("PRAGMA table_info(users)");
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
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!$this->hasColumn($pdo, 'totp_secret')) {
            $pdo->exec($driver === 'mysql'
                ? "ALTER TABLE users ADD COLUMN totp_secret VARCHAR(64) NULL"
                : "ALTER TABLE users ADD COLUMN totp_secret TEXT NULL");
        }
        if (!$this->hasColumn($pdo, 'totp_enabled')) {
            $pdo->exec($driver === 'mysql'
                ? "ALTER TABLE users ADD COLUMN totp_enabled TINYINT(1) NOT NULL DEFAULT 0"
                : "ALTER TABLE users ADD COLUMN totp_enabled INTEGER NOT NULL DEFAULT 0");
        }
    }

    public function down(PDO $pdo): void
    {
    }
}
