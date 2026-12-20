<?php

/**
 * Moderation actions.
 *
 * Content-preservation guarantees:
 *   - split moves replies to a new thread without deleting the source thread
 *     or its opening post, preserves post IDs, parent links where possible
 *     and moves attachments with their post;
 *   - merge moves replies preserving IDs, converts the source opening post
 *     into a reply in the target, transfers watchers/attachments and refuses
 *     operations that would widen visibility;
 *   - copy maps parent relations/attachments and preserves effective
 *     visibility;
 *   - no moderation operation widens who can read a thread.
 */

function bb_moderation_require(string $permission): void
{
    if (!is_logged_in()) {
        throw new \Bulletin\ForbiddenException('Not authorized');
    }
    $authz = App::getInstance()->authz;
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        throw new \Bulletin\ForbiddenException('Not authorized');
    }
    if ($authz === null) {
        if (($_SESSION['user_role'] ?? '') === 'admin') {
            return;
        }
        throw new \Bulletin\ForbiddenException('Not authorized');
    }
    if ($authz->can($userId, $permission)) {
        return;
    }
    // Specific permissions are authoritative for roles that define any of
    // them: removing one (e.g. threads.merge) must not be bypassed merely
    // because the umbrella moderation.manage gate is also present. A legacy
    // role carrying only moderation.manage still works as a gateway.
    $specific = [
        'threads.approve', 'threads.delete', 'threads.edit', 'threads.lock',
        'threads.sticky', 'threads.move', 'threads.split', 'threads.merge',
        'threads.copy', 'posts.delete', 'posts.edit',
    ];
    $hasSpecific = false;
    foreach ($specific as $perm) {
        if ($authz->can($userId, $perm)) {
            $hasSpecific = true;
            break;
        }
    }
    if (!$hasSpecific && $authz->can($userId, 'moderation.manage')) {
        return;
    }
    throw new \Bulletin\ForbiddenException('Not authorized');
}

/**
 * Load a thread row including the author's profile visibility so effective
 * visibility can be computed without additional assumptions.
 */
function bb_moderation_thread(PDO $pdo, int $threadId): ?array
{
    $profileSelect = bb_profile_visibility_select('u');
    $stmt = $pdo->prepare("
        SELECT t.*, u.username AS author, u.avatar AS author_avatar, {$profileSelect}
        FROM threads t LEFT JOIN users u ON u.id = t.user_id
        WHERE t.id = ?
    ");
    $stmt->execute([$threadId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/**
 * Re-point attachment download IDs inside copied content.
 *
 * @param array<int, int> $uploadMap old upload id => new upload id
 */
function bb_moderation_remap_upload_links(string $content, array $uploadMap): string
{
    if ($uploadMap === [] || $content === '') {
        return $content;
    }
    return (string)preg_replace_callback('#/download/(\d+)#', function (array $m) use ($uploadMap): string {
        $old = (int)$m[1];
        return isset($uploadMap[$old]) ? '/download/' . $uploadMap[$old] : $m[0];
    }, $content);
}

/**
 * Duplicate a thread, its replies, nesting and attachments into a category.
 */
function bb_duplicate_thread(PDO $pdo, array $sourceThread, int $targetCategoryId): int
{
    $sourceId = (int)($sourceThread['id'] ?? 0);
    $visibility = bb_effective_thread_visibility($sourceThread);
    $status = (string)($sourceThread['status'] ?? 'visible');
    if (!in_array($status, ['visible', 'sticky', 'locked', 'hidden', 'pending'], true)) {
        $status = 'visible';
    }

    $pdo->beginTransaction();
    try {
        $copyFlags = bb_thread_flags_supported($pdo);
        if ($copyFlags) {
            $ins = $pdo->prepare("
                INSERT INTO threads (category_id, user_id, title, content, status, visibility, is_sticky, is_locked, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $ins->execute([
                $targetCategoryId,
                $sourceThread['user_id'] ?? null,
                $sourceThread['title'] ?? '',
                $sourceThread['content'] ?? '',
                $status,
                $visibility,
                bb_thread_is_sticky($sourceThread) ? 1 : 0,
                bb_thread_is_locked($sourceThread) ? 1 : 0,
                $sourceThread['created_at'] ?? date('Y-m-d H:i:s'),
                $sourceThread['updated_at'] ?? ($sourceThread['created_at'] ?? date('Y-m-d H:i:s')),
            ]);
        } else {
            $ins = $pdo->prepare("
                INSERT INTO threads (category_id, user_id, title, content, status, visibility, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $ins->execute([
                $targetCategoryId,
                $sourceThread['user_id'] ?? null,
                $sourceThread['title'] ?? '',
                $sourceThread['content'] ?? '',
                $status,
                $visibility,
                $sourceThread['created_at'] ?? date('Y-m-d H:i:s'),
                $sourceThread['updated_at'] ?? ($sourceThread['created_at'] ?? date('Y-m-d H:i:s')),
            ]);
        }
        $newThreadId = (int)$pdo->lastInsertId();

        $postsStmt = $pdo->prepare("SELECT * FROM posts WHERE thread_id = ? ORDER BY created_at ASC, id ASC");
        $postsStmt->execute([$sourceId]);
        $posts = $postsStmt->fetchAll(PDO::FETCH_ASSOC);

        $postMap = [];
        $insertPost = $pdo->prepare("
            INSERT INTO posts (thread_id, user_id, content, status, parent_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        foreach ($posts as $post) {
            $oldParent = $post['parent_id'] ?? null;
            $newParent = ($oldParent !== null && isset($postMap[(int)$oldParent])) ? $postMap[(int)$oldParent] : null;
            $insertPost->execute([
                $newThreadId,
                $post['user_id'] ?? null,
                $post['content'] ?? '',
                $post['status'] ?? 'visible',
                $newParent,
                $post['created_at'] ?? date('Y-m-d H:i:s'),
            ]);
            $postMap[(int)$post['id']] = (int)$pdo->lastInsertId();
        }

        // Copy attachments (physical files get a fresh name so deleting one
        // copy can never break the other).
        $uploadMap = [];
        try {
            $uploadStmt = $pdo->prepare("
                SELECT * FROM uploads
                WHERE thread_id = ?
                   OR post_id IN (SELECT id FROM posts WHERE thread_id = ?)
                ORDER BY id ASC
            ");
            $uploadStmt->execute([$sourceId, $sourceId]);
            $uploads = $uploadStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            $uploads = [];
        }
        $insertUpload = $pdo->prepare("
            INSERT INTO uploads (thread_id, post_id, user_id, filename, original_name, size, mime_type, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($uploads as $upload) {
            $newFilename = bb_copy_upload_file((string)($upload['filename'] ?? ''));
            if ($newFilename === null) {
                continue;
            }
            $oldPostId = (int)($upload['post_id'] ?? 0);
            if ($oldPostId > 0 && !isset($postMap[$oldPostId])) {
                @unlink(__DIR__ . '/../../../uploads/private/' . basename($newFilename));
                continue;
            }
            $newPostId = $oldPostId > 0 ? $postMap[$oldPostId] : null;
            $insertUpload->execute([
                $newThreadId,
                $newPostId,
                $upload['user_id'] ?? null,
                $newFilename,
                $upload['original_name'] ?? $newFilename,
                $upload['size'] ?? null,
                $upload['mime_type'] ?? null,
                $upload['created_at'] ?? date('Y-m-d H:i:s'),
            ]);
            $uploadMap[(int)$upload['id']] = (int)$pdo->lastInsertId();
        }

        if ($uploadMap !== []) {
            $newContent = bb_moderation_remap_upload_links((string)($sourceThread['content'] ?? ''), $uploadMap);
            if ($newContent !== (string)($sourceThread['content'] ?? '')) {
                $pdo->prepare("UPDATE threads SET content = ? WHERE id = ?")->execute([$newContent, $newThreadId]);
            }
            $updatePost = $pdo->prepare("UPDATE posts SET content = ? WHERE id = ?");
            foreach ($posts as $post) {
                $mapped = bb_moderation_remap_upload_links((string)($post['content'] ?? ''), $uploadMap);
                if ($mapped !== (string)($post['content'] ?? '')) {
                    $updatePost->execute([$mapped, $postMap[(int)$post['id']]]);
                }
            }
        }

        $pdo->commit();
        return $newThreadId;
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function handle_admin_moderation_get(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_moderation_require('threads.approve');

    $openReports = [];
    try {
        bb_reports_ensure_tables($pdo);
        $openReports = $pdo->query("
            SELECT r.*, ru.username AS reporter, t.title AS thread_title, t.content AS thread_content,
                   t.status AS thread_status, p.content AS post_content, p.status AS post_status,
                   c.name AS category_name
            FROM reports r
            LEFT JOIN users ru ON ru.id = r.reporter_id
            LEFT JOIN threads t ON t.id = r.thread_id
            LEFT JOIN posts p ON r.target_type = 'post' AND p.id = r.target_id
            LEFT JOIN categories c ON c.id = t.category_id
            WHERE r.status = 'open'
            ORDER BY r.created_at DESC, r.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $openReports = [];
    }

    include __DIR__ . '/../../../views/admin_moderation.php';
    return true;
}

function handle_moderate_post(array $params = []): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_moderate', 30, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are moderating too fast. Please try again later.');
    }

    $threadId = (int)($params['id'] ?? $_POST['id'] ?? 0);
    $action = $_POST['do'] ?? '';

    if ($threadId <= 0) {
        throw new \Bulletin\NotFoundException('Invalid thread ID');
    }

    if ($action === 'approve') {
        bb_moderation_require('threads.approve');
        bb_set_thread_status($pdo, $threadId, 'visible');
        log_admin_action('thread_approve', ['thread_id' => $threadId]);
    } elseif ($action === 'hide') {
        bb_moderation_require('threads.approve');
        bb_set_thread_status($pdo, $threadId, 'hidden');
        log_admin_action('thread_hide', ['thread_id' => $threadId]);
    } elseif ($action === 'delete') {
        bb_moderation_require('threads.delete');
        $catIdStmt = $pdo->prepare("SELECT category_id FROM threads WHERE id = ?");
        $catIdStmt->execute([$threadId]);
        $catId = (int)($catIdStmt->fetchColumn() ?: 0);
        bb_delete_thread_cascade($pdo, $threadId);
        log_admin_action('thread_delete', ['thread_id' => $threadId, 'category_id' => $catId]);
        if ($catId > 0) {
            return redirect(url('category', ['id' => $catId]));
        }
        return redirect(url('home'));
    }

    return redirect(url('admin_moderation'));
}

function handle_frontend_moderate_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_front_moderate', 30, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are moderating too fast. Please try again later.');
    }
    $threadId = (int)($_POST['id'] ?? 0);
    $modAction = $_POST['do'] ?? '';
    if ($threadId <= 0) {
        throw new \Bulletin\NotFoundException('Invalid thread ID');
    }

    $permission = match ($modAction) {
        'lock', 'unlock' => 'threads.lock',
        'sticky', 'unsticky' => 'threads.sticky',
        'hide', 'approve' => 'threads.approve',
        'delete' => 'threads.delete',
        'move' => 'threads.move',
        'copy' => 'threads.copy',
        default => null,
    };
    if ($permission === null) {
        throw new \Bulletin\ValidationException(['action' => 'Invalid moderation action']);
    }
    bb_moderation_require($permission);

    if ($modAction === 'lock') {
        bb_update_thread_flags($pdo, $threadId, true, null);
        log_admin_action('thread_lock', ['thread_id' => $threadId]);
    } elseif ($modAction === 'unlock') {
        bb_update_thread_flags($pdo, $threadId, false, null);
        log_admin_action('thread_unlock', ['thread_id' => $threadId]);
    } elseif ($modAction === 'sticky') {
        bb_update_thread_flags($pdo, $threadId, null, true);
        log_admin_action('thread_sticky', ['thread_id' => $threadId]);
    } elseif ($modAction === 'unsticky') {
        bb_update_thread_flags($pdo, $threadId, null, false);
        log_admin_action('thread_unsticky', ['thread_id' => $threadId]);
    } elseif ($modAction === 'hide') {
        bb_set_thread_status($pdo, $threadId, 'hidden');
        log_admin_action('thread_hide', ['thread_id' => $threadId]);
        $thread = bb_moderation_thread($pdo, $threadId);
        if ($thread !== null) {
            bb_prune_thread_notifications($pdo, $threadId, $thread);
        }
    } elseif ($modAction === 'approve') {
        bb_set_thread_status($pdo, $threadId, 'visible');
        log_admin_action('thread_approve', ['thread_id' => $threadId]);
    } elseif ($modAction === 'delete') {
        $catIdStmt = $pdo->prepare("SELECT category_id FROM threads WHERE id = ?");
        $catIdStmt->execute([$threadId]);
        $catId = (int)($catIdStmt->fetchColumn() ?: 0);
        bb_delete_thread_cascade($pdo, $threadId);
        log_admin_action('thread_delete', ['thread_id' => $threadId, 'category_id' => $catId]);
        if ($catId > 0) {
            return redirect(url('category', ['id' => $catId]));
        }
        return redirect(url('home'));
    } elseif ($modAction === 'move') {
        $targetCat = (int)($_POST['category_id'] ?? 0);
        if ($targetCat > 0) {
            $catCheck = $pdo->prepare("SELECT id FROM categories WHERE id = ?");
            $catCheck->execute([$targetCat]);
            if ($catCheck->fetchColumn() === false) {
                throw new \Bulletin\ValidationException(['category' => 'Target category not found']);
            }
            $thread = bb_moderation_thread($pdo, $threadId);
            if ($thread === null) {
                throw new \Bulletin\NotFoundException('Thread not found');
            }
            // Moving a social post (category NULL) into a classic category
            // ignores the author's profile visibility: fold the effective
            // visibility into threads.visibility first so the move can never
            // make private/followers-only content public.
            if (bb_thread_is_social($thread)) {
                $effective = bb_effective_thread_visibility($thread);
                $pdo->prepare("UPDATE threads SET category_id = ?, visibility = ? WHERE id = ?")
                    ->execute([$targetCat, $effective, $threadId]);
            } else {
                $pdo->prepare("UPDATE threads SET category_id = ? WHERE id = ?")->execute([$targetCat, $threadId]);
            }
            log_admin_action('thread_move', ['thread_id' => $threadId, 'category_id' => $targetCat]);
            $threadAfter = bb_moderation_thread($pdo, $threadId);
            if ($threadAfter !== null) {
                bb_prune_thread_notifications($pdo, $threadId, $threadAfter);
            }
        }
    } elseif ($modAction === 'copy') {
        $targetCat = (int)($_POST['category_id'] ?? 0);
        if ($targetCat > 0) {
            $catCheck = $pdo->prepare("SELECT id FROM categories WHERE id = ?");
            $catCheck->execute([$targetCat]);
            if ($catCheck->fetchColumn() === false) {
                throw new \Bulletin\ValidationException(['category' => 'Target category not found']);
            }
            $srcThread = bb_moderation_thread($pdo, $threadId);
            if ($srcThread !== null) {
                $newThreadId = bb_duplicate_thread($pdo, $srcThread, $targetCat);
                log_admin_action('thread_copy', ['thread_id' => $threadId, 'new_thread_id' => $newThreadId, 'category_id' => $targetCat]);
            }
        }
    }

    $threadTitleStmt = $pdo->prepare("SELECT title FROM threads WHERE id = ?");
    $threadTitleStmt->execute([$threadId]);
    $threadTitle = $threadTitleStmt->fetchColumn();
    return redirect(url('thread', ['id' => $threadId, 'slug' => slugify($threadTitle ?? '')]));
}

function handle_split_thread_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_split_thread', 10, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are splitting threads too fast. Please try again later.');
    }
    bb_moderation_require('threads.split');

    $threadId = (int)($_POST['thread_id'] ?? 0);
    $postIds = $_POST['post_ids'] ?? '';
    $newTitle = trim($_POST['new_title'] ?? '');
    if (!is_array($postIds)) {
        $postIds = array_filter(array_map('trim', explode(',', (string)$postIds)));
    }
    if ($threadId <= 0 || empty($postIds) || $newTitle === '') {
        throw new \Bulletin\ValidationException(['input' => 'Invalid input']);
    }

    $srcThread = bb_moderation_thread($pdo, $threadId);
    if ($srcThread === null) {
        throw new \Bulletin\NotFoundException('Thread not found');
    }

    $intIds = array_values(array_unique(array_filter(array_map('intval', $postIds), fn($id) => $id > 0)));
    if ($intIds === []) {
        throw new \Bulletin\ValidationException(['posts' => 'No valid posts selected']);
    }
    $placeholders = implode(',', array_fill(0, count($intIds), '?'));
    $selStmt = $pdo->prepare("SELECT * FROM posts WHERE thread_id = ? AND id IN ($placeholders) ORDER BY created_at ASC, id ASC");
    $selStmt->execute(array_merge([$threadId], $intIds));
    $selPosts = $selStmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($selPosts)) {
        throw new \Bulletin\ValidationException(['posts' => 'No valid posts selected']);
    }

    $firstPost = $selPosts[0];
    $firstId = (int)$firstPost['id'];
    $movedIds = [];
    foreach ($selPosts as $post) {
        $id = (int)$post['id'];
        if ($id !== $firstId) {
            $movedIds[] = $id;
        }
    }
    $movedSet = array_fill_keys($movedIds, true);

    // Inherit the source's effective visibility (never less restrictive).
    $visibility = bb_effective_thread_visibility($srcThread);
    $status = (string)($srcThread['status'] ?? 'visible');
    if (!in_array($status, ['visible', 'sticky', 'locked', 'hidden', 'pending'], true)) {
        $status = 'visible';
    }

    // Restricted threads derive their audience from the thread owner (profile
    // followers/private). Assigning the new thread to a different comment
    // author would silently change who can read the split content.
    if ($visibility !== 'public'
        && (int)($firstPost['user_id'] ?? 0) !== (int)($srcThread['user_id'] ?? 0)) {
        throw new \Bulletin\ValidationException(['visibility' => 'Splitting a restricted thread whose first selected comment belongs to a different author would change its audience']);
    }
    // A hidden/pending opening comment must not be promoted into a visible
    // opening post; keep the new thread at least as restricted as that comment.
    $firstStatus = (string)($firstPost['status'] ?? 'visible');
    if (in_array($firstStatus, ['hidden', 'pending'], true) && !in_array($status, ['hidden', 'pending'], true)) {
        $status = $firstStatus;
    }

    try {
        $pdo->beginTransaction();

        $now = date('Y-m-d H:i:s');
        $splitFlags = bb_thread_flags_supported($pdo);
        if ($splitFlags) {
            $ins = $pdo->prepare("
                INSERT INTO threads (category_id, user_id, title, content, status, visibility, is_sticky, is_locked, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $ins->execute([
                $srcThread['category_id'] ?? null,
                $firstPost['user_id'] ?? null,
                $newTitle,
                $firstPost['content'] ?? '',
                $status,
                $visibility,
                bb_thread_is_sticky($srcThread) ? 1 : 0,
                bb_thread_is_locked($srcThread) ? 1 : 0,
                $firstPost['created_at'] ?? $now,
                $now,
            ]);
        } else {
            $ins = $pdo->prepare("
                INSERT INTO threads (category_id, user_id, title, content, status, visibility, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $ins->execute([
                $srcThread['category_id'] ?? null,
                $firstPost['user_id'] ?? null,
                $newTitle,
                $firstPost['content'] ?? '',
                $status,
                $visibility,
                $firstPost['created_at'] ?? $now,
                $now,
            ]);
        }
        $newThreadId = (int)$pdo->lastInsertId();

        // Move replies preserving their IDs and attachments. A moved reply
        // whose parent stayed in the source (or was the opening post) becomes
        // a top-level comment in the new thread.
        $updPost = $pdo->prepare("UPDATE posts SET thread_id = ?, parent_id = ? WHERE id = ?");
        $updUpload = $pdo->prepare("UPDATE uploads SET thread_id = ? WHERE post_id = ?");
        $movedAll = $firstId !== 0 ? array_merge([$firstId], $movedIds) : $movedIds;
        $movedAllSet = array_fill_keys($movedAll, true);

        foreach ($selPosts as $post) {
            $id = (int)$post['id'];
            if ($id === $firstId) {
                continue;
            }
            $parent = $post['parent_id'] ?? null;
            $newParent = ($parent !== null && isset($movedSet[(int)$parent])) ? (int)$parent : null;
            $updPost->execute([$newThreadId, $newParent, $id]);
            $updUpload->execute([$newThreadId, $id]);
        }

        // Opening-post attachments become attachments of the new thread.
        $pdo->prepare("UPDATE uploads SET thread_id = ?, post_id = NULL WHERE post_id = ?")
            ->execute([$newThreadId, $firstId]);
        $pdo->prepare("DELETE FROM posts WHERE id = ?")->execute([$firstId]);

        // Replies left in the source that pointed at a moved/deleted post
        // become top-level instead of unreachable orphans.
        if ($movedAll !== []) {
            $ph = implode(',', array_fill(0, count($movedAll), '?'));
            $pdo->prepare("UPDATE posts SET parent_id = NULL WHERE thread_id = ? AND parent_id IN ($ph)")
                ->execute(array_merge([$threadId], $movedAll));
        }
        $pdo->prepare("UPDATE threads SET updated_at = ? WHERE id = ?")->execute([$now, $threadId]);

        $pdo->commit();

        log_admin_action('thread_split', [
            'thread_id' => $threadId,
            'new_thread_id' => $newThreadId,
            'moved_posts' => count($movedIds) + 1,
        ]);
        return redirect(url('thread', ['id' => $newThreadId, 'slug' => slugify($newTitle)]));
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function handle_merge_thread_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_merge_thread', 10, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are merging threads too fast. Please try again later.');
    }
    bb_moderation_require('threads.merge');

    $threadId = (int)($_POST['thread_id'] ?? 0);
    $targetThreadId = (int)($_POST['target_thread_id'] ?? 0);
    if ($threadId <= 0 || $targetThreadId <= 0) {
        throw new \Bulletin\ValidationException(['input' => 'Select a target thread by ID']);
    }
    if ($threadId === $targetThreadId) {
        throw new \Bulletin\ConflictException('Cannot merge a thread into itself');
    }

    $srcThread = bb_moderation_thread($pdo, $threadId);
    $targetThread = bb_moderation_thread($pdo, $targetThreadId);
    if ($srcThread === null) {
        throw new \Bulletin\NotFoundException('Thread not found');
    }
    if ($targetThread === null) {
        throw new \Bulletin\NotFoundException('Target thread not found');
    }

    // Refuse operations that would widen visibility or reveal hidden/pending
    // content inside a public thread.
    $srcVisibility = bb_effective_thread_visibility($srcThread);
    $tgtVisibility = bb_effective_thread_visibility($targetThread);
    if (bb_visibility_rank($tgtVisibility) < bb_visibility_rank($srcVisibility)) {
        throw new \Bulletin\ValidationException(['visibility' => 'The target thread is more public than the source thread; merging would expose private content']);
    }
    // Restricted threads are scoped to their author (private/followers
    // audience). Merging them across different authors can expose content to
    // the target author or their follower graph.
    if ($srcVisibility !== 'public'
        && (int)($srcThread['user_id'] ?? 0) !== (int)($targetThread['user_id'] ?? 0)) {
        throw new \Bulletin\ValidationException(['visibility' => 'Restricted threads owned by different authors cannot be merged']);
    }
    $restrictedStatuses = ['hidden', 'pending'];
    $srcStatus = (string)($srcThread['status'] ?? 'visible');
    $tgtStatus = (string)($targetThread['status'] ?? 'visible');
    if (in_array($srcStatus, $restrictedStatuses, true) && !in_array($tgtStatus, $restrictedStatuses, true)) {
        throw new \Bulletin\ValidationException(['status' => 'The source thread is hidden or pending and cannot be merged into a public thread']);
    }

    try {
        $pdo->beginTransaction();

        // Source opening post becomes a reply in the target thread.
        $now = date('Y-m-d H:i:s');
        $openingContent = (string)($srcThread['content'] ?? '');
        $srcTitle = trim((string)($srcThread['title'] ?? ''));
        if ($srcTitle !== '') {
            $openingContent = '**' . $srcTitle . "**\n\n" . $openingContent;
        }
        $ins = $pdo->prepare("
            INSERT INTO posts (thread_id, user_id, content, status, parent_id, created_at)
            VALUES (?, ?, ?, 'visible', NULL, ?)
        ");
        $ins->execute([
            $targetThreadId,
            $srcThread['user_id'] ?? null,
            $openingContent,
            $srcThread['created_at'] ?? $now,
        ]);
        $newOpeningPostId = (int)$pdo->lastInsertId();

        $openingUploadIds = [];
        try {
            $up = $pdo->prepare("SELECT id FROM uploads WHERE thread_id = ? AND post_id IS NULL");
            $up->execute([$threadId]);
            $openingUploadIds = array_map('intval', $up->fetchAll(PDO::FETCH_COLUMN));
        } catch (\Throwable $e) {
        }

        // Move replies preserving IDs and nesting.
        $pdo->prepare("UPDATE posts SET thread_id = ? WHERE thread_id = ?")
            ->execute([$targetThreadId, $threadId]);

        // Move attachments (opening attachments now belong to the new post).
        $pdo->prepare("UPDATE uploads SET thread_id = ? WHERE thread_id = ?")
            ->execute([$targetThreadId, $threadId]);
        if ($openingUploadIds !== []) {
            $ph = implode(',', array_fill(0, count($openingUploadIds), '?'));
            $pdo->prepare("UPDATE uploads SET post_id = ? WHERE id IN ($ph)")
                ->execute(array_merge([$newOpeningPostId], $openingUploadIds));
        }

        // Copy watchers without failing on duplicates.
        try {
            $watchStmt = $pdo->prepare("SELECT user_id FROM thread_watchers WHERE thread_id = ?");
            $watchStmt->execute([$threadId]);
            $watchers = $watchStmt->fetchAll(PDO::FETCH_COLUMN);
            $exists = $pdo->prepare("SELECT COUNT(*) FROM thread_watchers WHERE thread_id = ? AND user_id = ?");
            $add = $pdo->prepare("INSERT INTO thread_watchers (thread_id, user_id, created_at) VALUES (?, ?, ?)");
            foreach ($watchers as $watcherId) {
                $exists->execute([$targetThreadId, (int)$watcherId]);
                if ((int)$exists->fetchColumn() === 0) {
                    $add->execute([$targetThreadId, (int)$watcherId, $now]);
                }
            }
        } catch (\Throwable $e) {
            // Watch tables may be absent in minimal installations.
        }

        // Re-point existing notification links from the source id to target.
        try {
            $notifStmt = $pdo->prepare("SELECT id, link FROM notifications WHERE link LIKE ?");
            $notifStmt->execute(['%/thread/' . $threadId . '%']);
            $updNotif = $pdo->prepare("UPDATE notifications SET link = ? WHERE id = ?");
            foreach ($notifStmt->fetchAll(PDO::FETCH_ASSOC) as $n) {
                $link = (string)($n['link'] ?? '');
                $newLink = preg_replace('~/thread/' . $threadId . '(?=[-/?&#]|$)~', '/thread/' . $targetThreadId, $link, 1);
                if (is_string($newLink) && $newLink !== $link) {
                    $updNotif->execute([$newLink, $n['id']]);
                }
            }
        } catch (\Throwable $e) {
        }

        $pdo->prepare("DELETE FROM threads WHERE id = ?")->execute([$threadId]);
        $pdo->prepare("UPDATE threads SET updated_at = ? WHERE id = ?")->execute([$now, $targetThreadId]);
        $pdo->commit();

        log_admin_action('thread_merge', ['thread_id' => $threadId, 'target_thread_id' => $targetThreadId]);
        return redirect(url('thread', ['id' => $targetThreadId, 'slug' => slugify($targetThread['title'] ?? '')]));
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
