<?php

/**
 * Content reports, report notifications and category moderator assignments.
 */

if (!function_exists('bb_reports_ensure_tables')) {
    function bb_reports_ensure_tables(PDO $pdo): void
    {
        static $done = null;
        if (!$done instanceof \WeakMap) {
            $done = new \WeakMap();
        }
        if ($done[$pdo] ?? false) {
            return;
        }
        try {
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
            $done[$pdo] = true;
        } catch (Throwable $e) {
            error_log('bb_reports_ensure_tables: ' . $e->getMessage());
        }
    }
}

if (!function_exists('bb_report_reasons')) {
    /**
     * @return string[]
     */
    function bb_report_reasons(): array
    {
        return ['spam', 'abuse', 'off_topic', 'other'];
    }

    function bb_report_reason_label(string $reason): string
    {
        $key = 'report_reason_' . $reason;
        $label = t($key);
        return $label !== $key ? $label : t('report_reason_other');
    }

    function bb_report_type_label(string $targetType): string
    {
        return t($targetType === 'thread' ? 'report_type_thread' : 'report_type_post');
    }

    function bb_report_target_link(int $threadId, ?int $postId = null, string $threadTitle = '', bool $absolute = true): string
    {
        $link = url('thread', ['id' => $threadId, 'slug' => slugify($threadTitle)], $absolute);
        return $link . '#post-' . ($postId !== null && $postId > 0 ? $postId : 'op');
    }

    function bb_report_management_link(int $reportId = 0, bool $absolute = true): string
    {
        $params = $reportId > 0 ? ['report' => $reportId] : [];
        $link = url('reports', $params, $absolute);
        return $reportId > 0 ? $link . '#report-' . $reportId : $link;
    }

    function bb_report_can_manage(?int $userId = null): bool
    {
        if (!function_exists('is_logged_in') || !is_logged_in()) {
            return false;
        }
        $userId = $userId ?? (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        $role = (string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? '');
        if (in_array($role, ['admin', 'moderator'], true)) {
            return true;
        }
        return function_exists('bb_can_moderate_categories') && bb_can_moderate_categories($userId);
    }
}

if (!function_exists('bb_category_moderator_map')) {
    /**
     * @return array<int, int[]> category id => moderator user ids
     */
    function bb_category_moderator_map(PDO $pdo): array
    {
        bb_reports_ensure_tables($pdo);
        $map = [];
        try {
            $rows = $pdo->query("SELECT category_id, user_id FROM category_moderators ORDER BY category_id")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $cid = (int)($row['category_id'] ?? 0);
                $uid = (int)($row['user_id'] ?? 0);
                if ($cid > 0 && $uid > 0) {
                    $map[$cid][] = $uid;
                }
            }
        } catch (Throwable $e) {
        }
        return $map;
    }

    function bb_save_category_moderators(PDO $pdo, int $categoryId, array $moderatorIds): void
    {
        if ($categoryId <= 0) {
            return;
        }
        bb_reports_ensure_tables($pdo);
        $valid = [];
        try {
            $rows = $pdo->query("SELECT id FROM users WHERE role = 'moderator'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $id) {
                $valid[(int)$id] = true;
            }
        } catch (Throwable $e) {
            return;
        }
        $ids = [];
        foreach ($moderatorIds as $id) {
            $id = (int)$id;
            if ($id > 0 && isset($valid[$id])) {
                $ids[$id] = $id;
            }
        }
        try {
            $pdo->prepare("DELETE FROM category_moderators WHERE category_id = ?")->execute([$categoryId]);
            $ins = $pdo->prepare("INSERT INTO category_moderators (category_id, user_id) VALUES (?, ?)");
            foreach ($ids as $id) {
                $ins->execute([$categoryId, $id]);
            }
        } catch (Throwable $e) {
            error_log('bb_save_category_moderators: ' . $e->getMessage());
        }
    }

    function bb_delete_category_moderators(PDO $pdo, int $categoryId): void
    {
        if ($categoryId <= 0) {
            return;
        }
        bb_reports_ensure_tables($pdo);
        try {
            $pdo->prepare("DELETE FROM category_moderators WHERE category_id = ?")->execute([$categoryId]);
        } catch (Throwable $e) {
        }
    }
}

if (!function_exists('bb_report_recipients')) {
    /**
     * Admins always receive reports. Moderators assigned to the thread's
     * category receive them when any exist, otherwise every moderator does.
     *
     * @return array<int, array{id:int, username:string, email:string, role:string}>
     */
    function bb_report_recipients(PDO $pdo, ?int $categoryId, int $excludeUserId = 0): array
    {
        bb_reports_ensure_tables($pdo);
        $rows = [];
        try {
            $rows = $pdo->query("SELECT id, username, role, email FROM users WHERE role IN ('admin', 'moderator') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            try {
                $rows = $pdo->query("SELECT id, username, role FROM users WHERE role IN ('admin', 'moderator') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e2) {
                return [];
            }
        }

        $admins = [];
        $moderators = [];
        foreach ($rows as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id <= 0 || $id === $excludeUserId) {
                continue;
            }
            $entry = [
                'id' => $id,
                'username' => (string)($row['username'] ?? ''),
                'email' => (string)($row['email'] ?? ''),
                'role' => (string)($row['role'] ?? ''),
            ];
            if ($entry['role'] === 'admin') {
                $admins[$id] = $entry;
            } elseif ($entry['role'] === 'moderator') {
                $moderators[$id] = $entry;
            }
        }

        if ($categoryId !== null && $categoryId > 0 && $moderators !== []) {
            $assigned = [];
            try {
                $stmt = $pdo->prepare("SELECT user_id FROM category_moderators WHERE category_id = ?");
                $stmt->execute([$categoryId]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
                    $uid = (int)$uid;
                    if (isset($moderators[$uid])) {
                        $assigned[$uid] = $moderators[$uid];
                    }
                }
            } catch (Throwable $e) {
            }
            if ($assigned !== []) {
                $moderators = $assigned;
            }
        }

        $recipients = [];
        foreach ($admins as $id => $row) {
            $recipients[$id] = $row;
        }
        foreach ($moderators as $id => $row) {
            $recipients[$id] = $row;
        }
        return array_values($recipients);
    }
}

if (!function_exists('bb_notify_report')) {
    function bb_notify_report(
        PDO $pdo,
        int $reportId,
        string $targetType,
        int $threadId,
        ?int $categoryId,
        string $threadTitle,
        int $reporterId,
        string $reporterName,
        string $reason,
        string $details,
        ?int $postId = null
    ): int {
        $recipients = bb_report_recipients($pdo, $categoryId, $reporterId);
        if ($recipients === []) {
            return 0;
        }

        $typeLabel = bb_report_type_label($targetType);
        $reasonLabel = bb_report_reason_label($reason);
        $subject = t('report_notification_subject', ['type' => $typeLabel, 'title' => $threadTitle]);
        $link = bb_report_management_link($reportId, true);
        $emailEnabled = App::getInstance()->config['email_notifications'] ?? true;
        $created = 0;

        foreach ($recipients as $recipient) {
            $body = t('report_notification_body', [
                'username' => escape($recipient['username']),
                'reporter' => escape($reporterName),
                'type' => escape($typeLabel),
                'title' => escape($threadTitle),
                'reason' => escape($reasonLabel),
                'details' => $details !== '' ? escape($details) : '-',
                'link' => $link,
            ]);
            try {
                create_notification($pdo, (int)$recipient['id'], 'report', $subject, $body, $link);
                $created++;
            } catch (Throwable $e) {
                error_log('bb_notify_report: notification failed: ' . $e->getMessage());
            }
            if ($emailEnabled && $recipient['email'] !== '') {
                try {
                    queue_email($recipient['email'], $subject, $body);
                    bb_schedule_email_queue_processing();
                } catch (Throwable $e) {
                    error_log('bb_notify_report: email failed: ' . $e->getMessage());
                }
            }
        }
        return $created;
    }
}
