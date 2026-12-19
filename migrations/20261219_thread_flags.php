<?php

/**
 * Independent sticky/locked flags.
 *
 * Previously sticky, locked, hidden and pending shared the single `status`
 * column, so a thread could not be both sticky and locked and changing one
 * state silently cleared the other. The legacy `status` column remains in
 * sync for compatibility/queries, while is_sticky/is_locked hold the two
 * independent properties.
 */
class ThreadFlags
{
    public function irreversible(): bool
    {
        return false;
    }

    private function hasColumn(PDO $pdo, string $table, string $column): bool
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        try {
            if ($driver === 'mysql') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
                $stmt->execute([$table, $column]);
                return (int)$stmt->fetchColumn() > 0;
            }
            $stmt = $pdo->prepare("PRAGMA table_info(" . $table . ")");
            $stmt->execute();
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
        if (!$this->hasColumn($pdo, 'threads', 'is_sticky')) {
            $pdo->exec($driver === 'mysql'
                ? "ALTER TABLE threads ADD COLUMN is_sticky TINYINT(1) NOT NULL DEFAULT 0"
                : "ALTER TABLE threads ADD COLUMN is_sticky INTEGER NOT NULL DEFAULT 0");
        }
        if (!$this->hasColumn($pdo, 'threads', 'is_locked')) {
            $pdo->exec($driver === 'mysql'
                ? "ALTER TABLE threads ADD COLUMN is_locked TINYINT(1) NOT NULL DEFAULT 0"
                : "ALTER TABLE threads ADD COLUMN is_locked INTEGER NOT NULL DEFAULT 0");
        }
        try {
            $pdo->exec("UPDATE threads SET is_sticky = 1 WHERE status = 'sticky' AND is_sticky = 0");
            $pdo->exec("UPDATE threads SET is_locked = 1 WHERE status = 'locked' AND is_locked = 0");
        } catch (Throwable $e) {
        }
    }

    public function down(PDO $pdo): void
    {
        // Columns are harmless; drop for a clean rollback where supported.
    }
}
