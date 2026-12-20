<?php

/**
 * Content reports and per-category moderator assignments.
 */
class ContentReports
{
    public function irreversible(): bool
    {
        return false;
    }

    public function up(PDO $pdo): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS reports (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    reporter_id INT NOT NULL,
                    target_type VARCHAR(20) NOT NULL,
                    target_id INT NOT NULL,
                    thread_id INT NULL,
                    category_id INT NULL,
                    reason VARCHAR(50) NOT NULL,
                    details TEXT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT 'open',
                    handled_by INT NULL,
                    handled_at DATETIME NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_reports_status_created (status, created_at),
                    INDEX idx_reports_target (target_type, target_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS category_moderators (
                    category_id INT NOT NULL,
                    user_id INT NOT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (category_id, user_id),
                    INDEX idx_category_moderators_user (user_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS reports (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    reporter_id INTEGER NOT NULL,
                    target_type TEXT NOT NULL,
                    target_id INTEGER NOT NULL,
                    thread_id INTEGER,
                    category_id INTEGER,
                    reason TEXT NOT NULL,
                    details TEXT,
                    status TEXT NOT NULL DEFAULT 'open',
                    handled_by INTEGER,
                    handled_at DATETIME,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_reports_status_created ON reports(status, created_at)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_reports_target ON reports(target_type, target_id)");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS category_moderators (
                    category_id INTEGER NOT NULL,
                    user_id INTEGER NOT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (category_id, user_id)
                )
            ");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_category_moderators_user ON category_moderators(user_id)");
        }
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec("DROP TABLE IF EXISTS category_moderators");
        $pdo->exec("DROP TABLE IF EXISTS reports");
    }
}
