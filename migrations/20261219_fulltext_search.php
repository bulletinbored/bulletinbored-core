<?php

/**
 * Optional full-text search index. The application falls back to LIKE when
 * the index cannot be created (e.g. SQLite without FTS5).
 */
class FulltextSearch
{
    public function irreversible(): bool
    {
        return false;
    }

    public function up(PDO $pdo): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            try {
                $pdo->exec("CREATE VIRTUAL TABLE IF NOT EXISTS threads_fts USING fts5(title, content, content='threads', content_rowid='id')");
                $pdo->exec("CREATE TRIGGER IF NOT EXISTS threads_ai AFTER INSERT ON threads BEGIN
                    INSERT INTO threads_fts(rowid, title, content) VALUES (new.id, new.title, new.content);
                END");
                $pdo->exec("CREATE TRIGGER IF NOT EXISTS threads_ad AFTER DELETE ON threads BEGIN
                    INSERT INTO threads_fts(threads_fts, rowid, title, content) VALUES('delete', old.id, old.title, old.content);
                END");
                $pdo->exec("CREATE TRIGGER IF NOT EXISTS threads_au AFTER UPDATE ON threads BEGIN
                    INSERT INTO threads_fts(threads_fts, rowid, title, content) VALUES('delete', old.id, old.title, old.content);
                    INSERT INTO threads_fts(rowid, title, content) VALUES (new.id, new.title, new.content);
                END");
                $pdo->exec("INSERT INTO threads_fts(threads_fts) VALUES('rebuild')");
            } catch (Throwable $e) {
                error_log('FulltextSearchMigration (sqlite): ' . $e->getMessage());
            }
            return;
        }
        if ($driver === 'mysql') {
            try {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'threads' AND INDEX_NAME = 'idx_threads_fulltext'");
                $stmt->execute();
                if ((int)$stmt->fetchColumn() === 0) {
                    $pdo->exec("ALTER TABLE threads ADD FULLTEXT INDEX idx_threads_fulltext (title, content)");
                }
            } catch (Throwable $e) {
                error_log('FulltextSearchMigration (mysql): ' . $e->getMessage());
            }
        }
    }

    public function down(PDO $pdo): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $pdo->exec("DROP TRIGGER IF EXISTS threads_ai");
            $pdo->exec("DROP TRIGGER IF EXISTS threads_ad");
            $pdo->exec("DROP TRIGGER IF EXISTS threads_au");
            $pdo->exec("DROP TABLE IF EXISTS threads_fts");
        }
    }
}
