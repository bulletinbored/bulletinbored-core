<?php

/**
 * Content report submission and moderation actions.
 */

function handle_report_content(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    if (!is_logged_in()) {
        return redirect(url('login'));
    }
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return redirect(url('login'));
    }

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('report_content', 20, 3600, (string)$userId)) {
        throw new \Bulletin\TooManyRequestsException(t('too_many_requests'));
    }

    $targetType = (string)($_POST['target_type'] ?? '');
    $targetId = (int)($_POST['target_id'] ?? 0);
    if (!in_array($targetType, ['thread', 'post'], true) || $targetId <= 0) {
        throw new \Bulletin\ValidationException(['target' => t('report_invalid_target')]);
    }

    $postId = null;
    if ($targetType === 'thread') {
        $threadId = $targetId;
        $thread = null;
        try {
            $stmt = $pdo->prepare("
                SELECT t.*, " . bb_profile_visibility_select('u') . "
                FROM threads t
                LEFT JOIN users u ON u.id = t.user_id
                WHERE t.id = ?
            ");
            $stmt->execute([$threadId]);
            $thread = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            try {
                $stmt = $pdo->prepare("SELECT * FROM threads WHERE id = ?");
                $stmt->execute([$threadId]);
                $thread = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable $e2) {
            }
        }
        if (!is_array($thread)) {
            throw new \Bulletin\NotFoundException('Thread not found');
        }
    } else {
        $postId = $targetId;
        try {
            $stmt = $pdo->prepare("SELECT * FROM posts WHERE id = ?");
            $stmt->execute([$postId]);
            $post = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $post = false;
        }
        if (!is_array($post) || ((string)($post['status'] ?? 'visible') !== 'visible')) {
            throw new \Bulletin\NotFoundException('Post not found');
        }
        $threadId = (int)($post['thread_id'] ?? 0);
        if ($threadId <= 0) {
            throw new \Bulletin\NotFoundException('Thread not found');
        }
        $thread = null;
        try {
            $stmt = $pdo->prepare("
                SELECT t.*, " . bb_profile_visibility_select('u') . "
                FROM threads t
                LEFT JOIN users u ON u.id = t.user_id
                WHERE t.id = ?
            ");
            $stmt->execute([$threadId]);
            $thread = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            try {
                $stmt = $pdo->prepare("SELECT * FROM threads WHERE id = ?");
                $stmt->execute([$threadId]);
                $thread = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable $e2) {
            }
        }
        if (!is_array($thread)) {
            throw new \Bulletin\NotFoundException('Thread not found');
        }
    }

    $threadStatus = (string)($thread['status'] ?? 'visible');
    if (!can_view_thread($threadStatus) || !bb_can_view_thread($thread, $userId)) {
        throw new \Bulletin\ForbiddenException('Not authorized');
    }

    $reason = (string)($_POST['reason'] ?? '');
    if (!in_array($reason, bb_report_reasons(), true)) {
        throw new \Bulletin\ValidationException(['reason' => t('report_reason_invalid')]);
    }
    $details = trim((string)($_POST['details'] ?? ''));
    if (function_exists('mb_substr')) {
        $details = mb_substr($details, 0, 2000);
    } else {
        $details = substr($details, 0, 2000);
    }

    $categoryId = ($thread['category_id'] ?? null) !== null && (int)$thread['category_id'] > 0
        ? (int)$thread['category_id']
        : null;
    $threadTitle = (string)($thread['title'] ?? '');

    bb_reports_ensure_tables($pdo);

    $reporterName = '';
    try {
        $uStmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
        $uStmt->execute([$userId]);
        $reporterName = (string)($uStmt->fetchColumn() ?: '');
    } catch (Throwable $e) {
    }
    if ($reporterName === '') {
        $reporterName = (string)($_SESSION['username'] ?? '');
    }

    $pdo->prepare("
        INSERT INTO reports (reporter_id, target_type, target_id, thread_id, category_id, reason, details, status, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'open', ?)
    ")->execute([
        $userId,
        $targetType,
        $targetId,
        $threadId,
        $categoryId,
        $reason,
        $details !== '' ? $details : null,
        date('Y-m-d H:i:s'),
    ]);
    $reportId = (int)$pdo->lastInsertId();

    bb_notify_report(
        $pdo,
        $reportId,
        $targetType,
        $threadId,
        $categoryId,
        $threadTitle,
        $userId,
        $reporterName,
        $reason,
        $details,
        $postId
    );

    $_SESSION['report_success'] = t('report_submitted');
    $anchor = $postId !== null ? '#post-' . $postId : '#post-op';
    return redirect(url('thread', ['id' => $threadId, 'slug' => slugify($threadTitle)]) . $anchor);
}

function handle_reports_page(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    if (!bb_report_can_manage()) {
        throw new \Bulletin\ForbiddenException('Not authorized');
    }

    $highlightId = (int)($_GET['report'] ?? 0);
    $status = (string)($_GET['status'] ?? ($highlightId > 0 ? 'all' : 'open'));
    if (!in_array($status, ['open', 'resolved', 'dismissed', 'all'], true)) {
        $status = 'open';
    }

    bb_reports_ensure_tables($pdo);
    $reports = [];
    $counts = ['open' => 0, 'resolved' => 0, 'dismissed' => 0, 'all' => 0];
    try {
        foreach ($pdo->query("SELECT status, COUNT(*) AS total FROM reports GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $st = (string)($row['status'] ?? '');
            $total = (int)($row['total'] ?? 0);
            if (isset($counts[$st])) {
                $counts[$st] = $total;
            }
            $counts['all'] += $total;
        }

        $sql = "
            SELECT r.*, ru.username AS reporter, hu.username AS handler,
                   t.title AS thread_title, t.content AS thread_content, t.status AS thread_status,
                   p.content AS post_content, p.status AS post_status,
                   c.name AS category_name
            FROM reports r
            LEFT JOIN users ru ON ru.id = r.reporter_id
            LEFT JOIN users hu ON hu.id = r.handled_by
            LEFT JOIN threads t ON t.id = r.thread_id
            LEFT JOIN posts p ON r.target_type = 'post' AND p.id = r.target_id
            LEFT JOIN categories c ON c.id = t.category_id
        ";
        $params = [];
        if ($status !== 'all') {
            $sql .= " WHERE r.status = ? ";
            $params[] = $status;
        }
        $sql .= " ORDER BY r.created_at DESC, r.id DESC LIMIT 200";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // Minimal/legacy schemas: expose the report rows without the joined
        // content metadata rather than breaking the moderation page.
        try {
            if ($status === 'all') {
                $stmt = $pdo->query("SELECT * FROM reports ORDER BY created_at DESC, id DESC LIMIT 200");
            } else {
                $stmt = $pdo->prepare("SELECT * FROM reports WHERE status = ? ORDER BY created_at DESC, id DESC LIMIT 200");
                $stmt->execute([$status]);
            }
            $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e2) {
            $reports = [];
        }
    }

    include __DIR__ . '/../../views/reports.php';
    return true;
}

function handle_report_action_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    if (!bb_report_can_manage()) {
        throw new \Bulletin\ForbiddenException('Not authorized');
    }
    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_report_action', 60, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException(t('too_many_requests'));
    }

    $reportId = (int)($_POST['report_id'] ?? $_POST['id'] ?? 0);
    $do = (string)($_POST['do'] ?? '');
    $statusMap = ['resolve' => 'resolved', 'dismiss' => 'dismissed', 'reopen' => 'open'];
    if ($reportId <= 0 || !isset($statusMap[$do])) {
        throw new \Bulletin\ValidationException(['report' => t('report_invalid_action')]);
    }

    bb_reports_ensure_tables($pdo);
    $check = $pdo->prepare("SELECT id FROM reports WHERE id = ?");
    $check->execute([$reportId]);
    if ($check->fetchColumn() === false) {
        throw new \Bulletin\NotFoundException('Report not found');
    }

    $newStatus = $statusMap[$do];
    $pdo->prepare("
        UPDATE reports
        SET status = ?, handled_by = ?, handled_at = ?
        WHERE id = ?
    ")->execute([
        $newStatus,
        $newStatus === 'open' ? null : (int)($_SESSION['user_id'] ?? 0),
        $newStatus === 'open' ? null : date('Y-m-d H:i:s'),
        $reportId,
    ]);
    log_admin_action('report_' . $do, ['report_id' => $reportId]);
    $_SESSION['report_action_success'] = t('report_handled');

    if (($_POST['return_to'] ?? '') === 'admin') {
        $_SESSION['admin_report_success'] = t('report_handled');
        return redirect(url('admin_moderation') . '#reports');
    }

    $filter = (string)($_POST['filter_status'] ?? 'open');
    if (!in_array($filter, ['open', 'resolved', 'dismissed', 'all'], true) || $newStatus === $filter) {
        $filter = $newStatus === 'open' ? 'open' : ($filter !== '' ? $filter : 'open');
    }
    $params = [];
    if ($filter !== 'open') {
        $params['status'] = $filter;
    }
    return redirect(url('reports', $params));
}
