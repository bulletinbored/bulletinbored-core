<?php

/**
 * Notification and email functions.
 */

/**
 * Load the full thread row (with author profile visibility) for access checks.
 */
function bb_notification_thread_context(PDO $pdo, int $threadId, array $fallback = []): ?array
{
    if ($threadId <= 0) {
        return null;
    }
    try {
        $profileAsk = bb_profile_visibility_select('u');
        $stmt = $pdo->prepare("SELECT t.*, u.username AS author, u.avatar AS author_avatar, {$profileAsk} FROM threads t LEFT JOIN users u ON u.id = t.user_id WHERE t.id = ?");
        $stmt->execute([$threadId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $row;
        }
    } catch (\Throwable $e) {
        error_log('bb_notification_thread_context: ' . $e->getMessage());
    }
    return $fallback !== [] ? $fallback : null;
}

/**
 * Remove reply/mention notifications for users who can no longer view a thread.
 */
function bb_prune_thread_notifications(PDO $pdo, int $threadId, ?array $thread = null): int
{
    if ($threadId <= 0) {
        return 0;
    }
    $thread = $thread ?? bb_notification_thread_context($pdo, $threadId);
    if ($thread === null) {
        return 0;
    }
    try {
        $stmt = $pdo->prepare("SELECT id, user_id, link FROM notifications WHERE type IN ('reply', 'mention') AND link LIKE ?");
        $stmt->execute(['%/thread/' . $threadId . '%']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return 0;
    }
    $removed = 0;
    foreach ($rows as $row) {
        $link = (string)($row['link'] ?? '');
        if (!preg_match('~/thread/' . $threadId . '(?:[-/?#]|$)~', $link)) {
            continue;
        }
        if (!bb_can_view_thread($thread, (int)$row['user_id'])) {
            try {
                $pdo->prepare("DELETE FROM notifications WHERE id = ?")->execute([$row['id']]);
                $removed++;
            } catch (\Throwable $e) {}
        }
    }
    return $removed;
}

function notify_thread_reply($thread, int $authorId, string $content, int $postId = 0, int $postPage = 1, int $extraRecipientId = 0): void
{
    $pdo = App::getInstance()->pdo;
    if (!isset($pdo) || !$pdo) {
        return;
    }
    $threadId = (int)($thread['id'] ?? 0);
    if ($threadId <= 0) {
        return;
    }
    $thread = bb_notification_thread_context($pdo, $threadId, $thread);
    if ($thread === null) {
        return;
    }
    $title = $thread['title'] ?? '';
    $authorName = '';
    $authorStmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
    $authorStmt->execute([$authorId]);
    $authorName = (string)($authorStmt->fetchColumn() ?: '');

    $subject = t('reply_notification_subject', ['title' => $title]);

    $recipients = [];
    if (!empty($thread['user_id']) && (int)$thread['user_id'] !== $authorId) {
        $recipients[(int)$thread['user_id']] = true;
    }
    try {
        $wStmt = $pdo->prepare("SELECT user_id FROM thread_watchers WHERE thread_id = ?");
        $wStmt->execute([$threadId]);
        foreach ($wStmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            $uid = (int)$uid;
            if ($uid !== $authorId) {
                $recipients[$uid] = true;
            }
        }
    } catch (Throwable $e) {}

    // The author of the comment being answered must hear about it even when
    // they are not the thread owner and do not watch the thread.
    if ($extraRecipientId > 0 && $extraRecipientId !== $authorId) {
        $recipients[$extraRecipientId] = true;
    }

    // Never notify a user who is not allowed to see the thread (for example
    // after it was switched to private/followers-only).
    $ids = [];
    foreach (array_keys($recipients) as $recipientId) {
        if (bb_can_view_thread($thread, (int)$recipientId)) {
            $ids[] = (int)$recipientId;
        }
    }
    if (empty($ids)) {
        return;
    }

    // Load usernames/e-mails so each recipient gets a body addressed to them
    // ({username} = recipient) while {author} stays the person who replied.
    $byId = [];
    try {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $userStmt = $pdo->prepare("SELECT id, username, email FROM users WHERE id IN ($placeholders)");
        $userStmt->execute($ids);
        foreach ($userStmt->fetchAll() as $row) {
            $byId[(int)$row['id']] = $row;
        }
    } catch (Throwable $e) {}

    $now = date('Y-m-d H:i:s');
    $linkParams = ['id' => $threadId, 'slug' => slugify($title)];
    if ($postPage > 1) {
        $linkParams['post_page'] = $postPage;
    }
    $link = url('thread', $linkParams, true);
    if ($postId > 0) {
        $link .= '#post-' . $postId;
    }
    $ins = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, link, is_read, created_at) VALUES (?, 'reply', ?, ?, ?, 0, ?)");
    $emailEnabled = App::getInstance()->config['email_notifications'] ?? true;

    foreach ($ids as $uid) {
        $body = t('reply_notification_body', [
            'username' => escape($byId[$uid]['username'] ?? ''),
            'author' => escape($authorName),
            'title' => escape($title),
            'link' => $link,
        ]);
        try {
            $ins->execute([$uid, $subject, $body, $link, $now]);
        } catch (Throwable $e) {}
        if ($emailEnabled && !empty($byId[$uid]['email'])) {
            queue_email($byId[$uid]['email'], $subject, $body);
            bb_schedule_email_queue_processing();
        }
    }
}

function notify_admin_new_user($username, $email = '') {
    $config = App::getInstance()->config;
    $recipient = !empty($config['notify_admin_email']) ? $config['notify_admin_email'] : ($config['mail_from'] ?? '');
    if (empty($recipient)) {
        return false;
    }
    $subject = t('new_user_subject', ['username' => $username]);
    $body = t('new_user_body', [
        'site' => $config['site_name'] ?? 'bulletinbored',
        'username' => escape($username),
        'email' => $email !== '' ? escape($email) : '-',
        'link' => url('admin_users', [], true),
    ]);
    return send_email($recipient, $subject, $body);
}

function notify_mentioned_users($pdo, $content, $threadId, $threadTitle, $authorName, int $authorId = 0): int
{
    if (!isset($pdo) || !$pdo) {
        return 0;
    }
    $threadId = (int)$threadId;
    if ($threadId <= 0) {
        return 0;
    }
    // Match @username only when not preceded by a word character or another "@",
    // so e-mail addresses (foo@bar.com) are not treated as mentions.
    if (!preg_match_all('/(?<![\w@])@([a-zA-Z0-9_]+)/', (string)$content, $matches)) {
        return 0;
    }
    $usernames = array_unique($matches[1]);
    if (empty($usernames)) {
        return 0;
    }

    $threadContext = bb_notification_thread_context($pdo, $threadId);
    if ($threadContext === null) {
        return 0;
    }
    $threadTitle = (string)($threadContext['title'] ?? $threadTitle);
    $threadLink = url('thread', ['id' => $threadId, 'slug' => slugify($threadTitle)], true);
    $subject = t('mentioned_subject', ['title' => $threadTitle]);
    $now = date('Y-m-d H:i:s');
    $emailEnabled = App::getInstance()->config['email_notifications'] ?? true;

    $select = $pdo->prepare("SELECT id, username, email FROM users WHERE username = ?");
    $insert = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, link, is_read, created_at) VALUES (?, 'mention', ?, ?, ?, 0, ?)");

    $created = 0;
    foreach ($usernames as $username) {
        $select->execute([$username]);
        $user = $select->fetch();
        if (!$user) {
            continue;
        }
        $userId = (int)$user['id'];
        if ($authorId > 0 && $userId === $authorId) {
            continue;
        }
        if (!bb_can_view_thread($threadContext, $userId)) {
            continue;
        }
        $body = t('mentioned_body', [
            'username' => escape($user['username'] ?? $username),
            'author' => escape($authorName),
            'title' => escape($threadTitle),
            'link' => $threadLink,
        ]);
        try {
            $insert->execute([$userId, $subject, $body, $threadLink, $now]);
            $created++;
        } catch (Throwable $e) {
        }
        if ($emailEnabled && !empty($user['email'])) {
            queue_email($user['email'], $subject, $body);
            bb_schedule_email_queue_processing();
        }
    }
    return $created;
}

function ensure_private_messages_table($pdo) {
    $cfg = App::getInstance()->config;
    $driver = ($cfg['db_driver'] ?? 'sqlite');
    if ($driver === 'mysql') {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS private_messages (
                id INT PRIMARY KEY AUTO_INCREMENT,
                sender_id INT NOT NULL,
                recipient_id INT NOT NULL,
                subject TEXT,
                content TEXT NOT NULL,
                is_read INT DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");
        try { $pdo->exec("CREATE INDEX idx_pm_recipient ON private_messages(recipient_id, is_read, created_at)"); } catch (Throwable $e) {}
        try { $pdo->exec("CREATE INDEX idx_pm_sender ON private_messages(sender_id, created_at)"); } catch (Throwable $e) {}
    } else {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS private_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                sender_id INTEGER NOT NULL,
                recipient_id INTEGER NOT NULL,
                subject TEXT DEFAULT '',
                content TEXT NOT NULL,
                is_read INTEGER DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pm_recipient ON private_messages(recipient_id, is_read, created_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pm_sender ON private_messages(sender_id, created_at)");
    }
}

/**
 * Core notification adapter.
 *
 * All code and plugins should create in-app notifications through this helper
 * instead of inserting into `notifications` directly. The `notification_created`
 * hook lets a plugin (bellbored, e-mail digests, push) react to a notification
 * without owning the notification model.
 */
function create_notification(PDO $pdo, int $userId, string $type, string $title, string $message, string $link = ''): void
{
    if ($userId <= 0) {
        return;
    }

    $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, link) VALUES (?, ?, ?, ?, ?)")
        ->execute([$userId, $type, $title, $message, $link]);

    $pluginManager = App::getInstance()->pluginManager;
    if ($pluginManager instanceof PluginManager) {
        $pluginManager->runHook(
            'notification_created',
            (int)$pdo->lastInsertId(),
            $userId,
            $type,
            $title,
            $message,
            $link
        );
    }
}

function notification_label(array $n): string
{
    $type = $n['type'] ?? '';
    $msg = $n['message'] ?? '';
    $map = [
        'pm'             => 'pm_notification',
        'pm_notification'=> 'pm_notification',
        'vote'           => 'vote_notification',
        'reply'          => 'reply_notification',
        'mention'        => 'mentioned_notification',
        'follow'         => 'new_follower_notification',
        'role'           => 'role_updated_notification',
        'report'         => 'report_notification_label',
        'note'           => 'note_notification',
        'note_notification' => 'note_notification',
    ];
    if (isset($map[$type])) {
        return t($map[$type]);
    }
    if (preg_match('/^[a-z_]+$/', $msg)) {
        $translated = t($msg);
        if ($translated !== $msg) {
            return $translated;
        }
    }
    return $msg;
}
