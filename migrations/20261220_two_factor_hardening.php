<?php

/**
 * TOTP replay protection and one-time recovery codes.
 */
class TwoFactorHardening
{
    public function irreversible(): bool
    {
        return false;
    }

    private function hasColumn(PDO $pdo, string $column): bool
    {
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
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
        if (!$this->hasColumn($pdo, 'totp_last_used_step')) {
            $pdo->exec($driver === 'mysql'
                ? "ALTER TABLE users ADD COLUMN totp_last_used_step BIGINT NULL"
                : "ALTER TABLE users ADD COLUMN totp_last_used_step INTEGER NULL");
        }
        if (!$this->hasColumn($pdo, 'totp_recovery_codes')) {
            $pdo->exec($driver === 'mysql'
                ? "ALTER TABLE users ADD COLUMN totp_recovery_codes TEXT NULL"
                : "ALTER TABLE users ADD COLUMN totp_recovery_codes TEXT NULL");
        }
    }

    public function down(PDO $pdo): void
    {
    }
}
