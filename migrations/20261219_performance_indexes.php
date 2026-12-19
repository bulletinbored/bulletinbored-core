<?php

/**
 * Composite indexes used by the thread listing, reply ordering, pagination,
 * notification listing and attachment lookups.
 */
class PerformanceIndexes
{
    public function irreversible(): bool
    {
        return false;
    }

    private function indexExists(PDO $pdo, string $table, string $index): bool
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        try {
            if ($driver === 'mysql') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
                $stmt->execute([$table, $index]);
                return (int)$stmt->fetchColumn() > 0;
            }
            $stmt = $pdo->prepare("PRAGMA index_list(" . $table . ")");
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ((string)($row['name'] ?? '') === $index) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            return false;
        }
        return false;
    }

    private function tableExists(PDO $pdo, string $table): bool
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        try {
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

    public function up(PDO $pdo): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $indexes = [
            'posts' => [
                'idx_posts_thread_status_created' => '(thread_id, status, created_at, id)',
                'idx_posts_thread_status_parent' => '(thread_id, status, parent_id)',
            ],
            'threads' => [
                'idx_threads_status_updated' => '(status, updated_at)',
                'idx_threads_category_status_updated' => '(category_id, status, updated_at)',
            ],
            'notifications' => [
                'idx_notifications_user_read_created' => '(user_id, is_read, created_at)',
            ],
            'uploads' => [
                'idx_uploads_thread_post' => '(thread_id, post_id)',
            ],
        ];
        foreach ($indexes as $table => $defs) {
            if (!$this->tableExists($pdo, $table)) {
                continue;
            }
            foreach ($defs as $name => $cols) {
                if ($this->indexExists($pdo, $table, $name)) {
                    continue;
                }
                try {
                    if ($driver === 'mysql') {
                        $pdo->exec("ALTER TABLE {$table} ADD INDEX {$name} {$cols}");
                    } else {
                        $pdo->exec("CREATE INDEX IF NOT EXISTS {$name} ON {$table} {$cols}");
                    }
                } catch (Throwable $e) {
                    error_log("PerformanceIndexes: cannot create {$name}: " . $e->getMessage());
                }
            }
        }
    }

    public function down(PDO $pdo): void
    {
        // Keep indexes: dropping them only degrades performance.
    }
}
