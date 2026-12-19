<?php

/**
 * Page that will contain a freshly created reply. Threaded pagination counts
 * top-level comments, so a reply belongs to the page of its root ancestor.
 */
function bb_reply_target_page(PDO $pdo, int $threadId, int $postId, int $parentId, bool $threaded): int
{
    if ($threaded) {
        $targetId = $parentId > 0 ? $parentId : $postId;
        $guard = 0;
        while ($targetId > 0 && $guard++ < 1000) {
            $stmt = $pdo->prepare("SELECT parent_id FROM posts WHERE id = ? AND thread_id = ?");
            $stmt->execute([$targetId, $threadId]);
            $parent = $stmt->fetchColumn();
            if ($parent === false || $parent === null) {
                break;
            }
            $targetId = (int)$parent;
        }

        $rootStmt = $pdo->prepare("SELECT created_at FROM posts WHERE id = ? AND thread_id = ?");
        $rootStmt->execute([$targetId, $threadId]);
        $createdAt = $rootStmt->fetchColumn();
        if ($createdAt === false) {
            return 1;
        }

        $countStmt = $pdo->prepare("
            SELECT COUNT(*) FROM posts
            WHERE thread_id = ? AND status = 'visible' AND parent_id IS NULL
              AND (created_at < ? OR (created_at = ? AND id <= ?))
        ");
        $countStmt->execute([$threadId, $createdAt, $createdAt, $targetId]);
    } else {
        $postStmt = $pdo->prepare("SELECT created_at FROM posts WHERE id = ? AND thread_id = ?");
        $postStmt->execute([$postId, $threadId]);
        $createdAt = $postStmt->fetchColumn();
        if ($createdAt === false) {
            return 1;
        }

        $countStmt = $pdo->prepare("
            SELECT COUNT(*) FROM posts
            WHERE thread_id = ? AND status = 'visible'
              AND (created_at < ? OR (created_at = ? AND id <= ?))
        ");
        $countStmt->execute([$threadId, $createdAt, $createdAt, $postId]);
    }

    $count = (int)$countStmt->fetchColumn();
    return max(1, (int)ceil($count / POSTS_PER_PAGE));
}

function handle_reply_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    $pluginManager = App::getInstance()->pluginManager;
    $authz = App::getInstance()->authz;

    if (!is_logged_in()) {
        return redirect(url('login')) ?? true;
    }

    $userId = (int)$_SESSION['user_id'];
    if (!$authz->can($userId, 'posts.create')) {
        throw new \Bulletin\ForbiddenException('Not authorized to create replies');
    }

    if (!csrf_validate_request()) {
        $_SESSION['reply_error'] = 'CSRF token invalid';
        return redirect(url('thread', ['id' => (int)($_POST['thread_id'] ?? 0)]));
    }

    if (!rate_limit('reply', 30, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        $_SESSION['reply_error'] = 'You are posting too fast. Please try again later.';
        return redirect(url('thread', ['id' => (int)($_POST['thread_id'] ?? 0)]));
    }

    $threadId = (int)($_POST['thread_id'] ?? 0);
    $content = validate_input($_POST['content'] ?? '');

    if ($threadId <= 0 || $content === '') {
        $_SESSION['reply_error'] = 'Content is required';
        $_SESSION['reply_content'] = $_POST['content'] ?? '';
        return redirect(url('thread', ['id' => $threadId]));
    }

    $threadStmt = $pdo->prepare("SELECT * FROM threads WHERE id = ?");
    $threadStmt->execute([$threadId]);
    $thread = $threadStmt->fetch();

    if (!$thread) {
        throw new \Bulletin\NotFoundException('Thread not found');
    }

    // Threaded comments are on by default; when the administrator disables
    // them every reply becomes a top-level reply again.
    $threadedEnabled = (bool)(App::getInstance()->config['threaded_comments'] ?? true);
    $parentId = $threadedEnabled ? (int)($_POST['parent_id'] ?? 0) : 0;

    $parentAuthorId = 0;
    if ($parentId > 0) {
        $parentStmt = $pdo->prepare("SELECT id, user_id FROM posts WHERE id = ? AND thread_id = ? AND status = 'visible'");
        $parentStmt->execute([$parentId, $threadId]);
        $parentRow = $parentStmt->fetch();
        if ($parentRow === false) {
            $_SESSION['reply_error'] = 'The comment you are replying to no longer exists.';
            $_SESSION['reply_content'] = $_POST['content'] ?? '';
            return redirect(url('thread', ['id' => $threadId]));
        }
        $parentAuthorId = (int)($parentRow['user_id'] ?? 0);
    }

    if (bb_thread_is_locked($thread) && !$authz->can((int)$_SESSION['user_id'], 'threads.lock')) {
        $_SESSION['reply_error'] = 'Thread is locked';
        return redirect(url('thread', ['id' => $threadId]));
    }

    if (!can_view_thread($thread['status']) || !bb_can_view_thread($thread)) {
        throw new \Bulletin\ForbiddenException('Not authorized to reply to this thread');
    }
    if (($thread['category_id'] ?? null) !== null
        && (int)$thread['category_id'] > 0
        && !can_post_in_category($pdo, (int)$thread['category_id'], $userId)) {
        throw new \Bulletin\ForbiddenException(t('not_authorized_category'));
    }

    $postData = [
        'thread_id' => $threadId,
        'user_id' => $_SESSION['user_id'],
        'content' => $content,
        'parent_id' => $parentId > 0 ? $parentId : null,
        'created_at' => date('Y-m-d H:i:s'),
    ];

    if (isset($pluginManager)) {
        $postData = $pluginManager->filter('post_before_create', $postData, $thread);
        if ($pluginManager->checkHook('post_create_block', $postData, $thread)) {
            $_SESSION['reply_error'] = t('post_creation_blocked');
            return redirect(url('thread', ['id' => $threadId]));
        }
    }

    $stmt = $pdo->prepare("
        INSERT INTO posts (thread_id, user_id, content, parent_id, created_at)
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $postData['thread_id'],
        $postData['user_id'],
        $postData['content'],
        !empty($postData['parent_id']) ? (int)$postData['parent_id'] : null,
        $postData['created_at'],
    ]);
    $postId = $pdo->lastInsertId();

    $pdo->prepare("UPDATE threads SET updated_at = ? WHERE id = ?")->execute([$postData['created_at'], $threadId]);

    if (isset($pluginManager)) {
        $pluginManager->runHook('post_after_create', $postId, $postData, $thread);
    }

    $targetPage = bb_reply_target_page($pdo, $threadId, (int)$postId, $parentId, $threadedEnabled);

    notify_thread_reply($thread, (int)$_SESSION['user_id'], $content, (int)$postId, $targetPage, $parentAuthorId);
    notify_mentioned_users(
        $pdo,
        $content,
        $threadId,
        $thread['title'] ?? '',
        (string)($_SESSION['username'] ?? ''),
        (int)$_SESSION['user_id']
    );

    $redirectParams = ['id' => $threadId, 'slug' => slugify($thread['title'] ?? '')];
    if ($targetPage > 1) {
        $redirectParams['post_page'] = $targetPage;
    }
    return redirect(url('thread', $redirectParams) . '#post-' . (int)$postId);
}

function handle_edit_post(string $method, array $params = []): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    $pluginManager = App::getInstance()->pluginManager;
    $authz = App::getInstance()->authz;

    if (!is_logged_in()) {
        return redirect(url('login')) ?? true;
    }

    $postId = (int)($params['id'] ?? $_POST['post_id'] ?? $_GET['id'] ?? 0);
    if ($postId <= 0) {
        return redirect(url('home'));
    }

    if (!rate_limit('edit_post', 30, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are editing too fast. Please try again later.');
    }

    $postStmt = $pdo->prepare("SELECT * FROM posts WHERE id = ?");
    $postStmt->execute([$postId]);
    $post = $postStmt->fetch();

    if (!$post) {
        return redirect(url('home'));
    }

    $threadStmt = $pdo->prepare("SELECT * FROM threads WHERE id = ?");
    $threadStmt->execute([$post['thread_id']]);
    $thread = $threadStmt->fetch();
    $post['thread_title'] = $thread['title'] ?? '';

    $userId = (int)$_SESSION['user_id'];
    if (!$authz->canOnOwned($userId, 'posts.edit', (int)$post['user_id'])) {
        throw new \Bulletin\ForbiddenException('Not authorized');
    }

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            throw new \Bulletin\ForbiddenException('CSRF token invalid');
        }

        $content = validate_input($_POST['content'] ?? '');
        if ($content !== '') {
            $updateData = ['content' => $content];

            if (isset($pluginManager)) {
                $updateData = $pluginManager->filter('post_before_update', $updateData, $post);
            }

            $setParts = [];
            $sqlParams = [];
            foreach ($updateData as $col => $val) {
                $setParts[] = "{$col} = ?";
                $sqlParams[] = $val;
            }
            $sqlParams[] = $postId;
            $pdo->prepare("UPDATE posts SET " . implode(', ', $setParts) . " WHERE id = ?")->execute($sqlParams);

            if (isset($pluginManager)) {
                $pluginManager->runHook('post_after_update', $postId, $updateData, $post);
            }
        }

        $slug = slugify($post['thread_title'] ?? '');
        $redirectUrl = $slug !== 'n-a'
            ? url('thread', ['id' => $post['thread_id'], 'slug' => $slug])
            : url('thread', ['id' => $post['thread_id']]);
        return redirect($redirectUrl);
    }

    $editThreadTitle = false;
    include __DIR__ . '/../../views/edit_post.php';
    return true;
}

function handle_delete_post(array $params = []): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    $pluginManager = App::getInstance()->pluginManager;
    $authz = App::getInstance()->authz;

    if (!is_logged_in()) {
        return redirect(url('login')) ?? true;
    }

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }

    if (!rate_limit('delete_post', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are deleting too fast. Please try again later.');
    }

    $postId = (int)($params['id'] ?? $_GET['id'] ?? 0);
    if ($postId <= 0) {
        return redirect(url('home'));
    }

    $postStmt = $pdo->prepare("SELECT * FROM posts WHERE id = ?");
    $postStmt->execute([$postId]);
    $post = $postStmt->fetch();

    if (!$post) {
        return redirect(url('home'));
    }

    $userId = (int)$_SESSION['user_id'];
    if (!$authz->canOnOwned($userId, 'posts.delete', (int)$post['user_id'])) {
        throw new \Bulletin\ForbiddenException('Not authorized');
    }

    $threadId = $post['thread_id'];

    if (isset($pluginManager) && $pluginManager->checkHook('post_delete_block', $post)) {
        throw new \Bulletin\ForbiddenException(t('post_deletion_blocked'));
    }

    if (isset($pluginManager)) {
        $pluginManager->runHook('post_before_delete', $postId, $post);
    }

    // Keep the discussion intact: replies to the deleted comment move up to
    // its parent instead of becoming unreachable orphans.
    $pdo->prepare("UPDATE posts SET parent_id = ? WHERE parent_id = ?")
        ->execute([$post['parent_id'] ?? null, $postId]);

    // Remove attachment rows and physical files before the post disappears
    // (a DB cascade would delete the rows but leave the files on disk).
    bb_delete_uploads_for_posts($pdo, [$postId]);
    $pdo->prepare("DELETE FROM posts WHERE id = ?")->execute([$postId]);

    if (isset($pluginManager)) {
        $pluginManager->runHook('post_after_delete', $postId, $threadId);
    }

    return redirect(url('thread', ['id' => $threadId]));
}

function handle_edit_thread(string $method, array $params = []): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    $pluginManager = App::getInstance()->pluginManager;
    $authz = App::getInstance()->authz;

    if (!is_logged_in()) {
        return redirect(url('login')) ?? true;
    }

    $threadId = (int)($params['id'] ?? $_GET['id'] ?? 0);
    if ($threadId <= 0) {
        return redirect(url('home'));
    }

    if (!rate_limit('edit_thread', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are editing too fast. Please try again later.');
    }

    $threadStmt = $pdo->prepare("SELECT * FROM threads WHERE id = ?");
    $threadStmt->execute([$threadId]);
    $thread = $threadStmt->fetch();

    if (!$thread) {
        return redirect(url('home'));
    }

    $userId = (int)$_SESSION['user_id'];
    if (!$authz->canOnOwned($userId, 'threads.edit', (int)$thread['user_id'])) {
        throw new \Bulletin\ForbiddenException('Not authorized');
    }

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            throw new \Bulletin\ForbiddenException('CSRF token invalid');
        }

        $content = validate_input($_POST['content'] ?? '');
        $updateData = [];
        if ($content !== '') {
            $updateData['content'] = $content;
        }
        if (!empty($_POST['title'])) {
            $updateData['title'] = clean_text($_POST['title']);
        }

        if (!empty($updateData)) {
            if (isset($pluginManager)) {
                $updateData = $pluginManager->filter('thread_before_update', $updateData, $thread);
            }

            $setParts = [];
            $params = [];
            foreach ($updateData as $col => $val) {
                $setParts[] = "{$col} = ?";
                $params[] = $val;
            }
            $params[] = $threadId;
            $pdo->prepare("UPDATE threads SET " . implode(', ', $setParts) . " WHERE id = ?")->execute($params);

            if (isset($pluginManager)) {
                $pluginManager->runHook('thread_after_update', $threadId, $updateData, $thread);
            }
            if (array_key_exists('visibility', $updateData) || array_key_exists('status', $updateData)) {
                try {
                    bb_prune_thread_notifications($pdo, $threadId);
                } catch (\Throwable $e) {
                    // Notification cleanup must not break editing.
                }
            }
        }

        $slug = slugify($thread['title'] ?? '');
        $redirectUrl = $slug !== 'n-a'
            ? url('thread', ['id' => $threadId, 'slug' => $slug])
            : url('thread', ['id' => $threadId]);
        return redirect($redirectUrl);
    }

    $editThreadTitle = true;
    $post = $thread;
    $post['thread_id'] = $thread['id'];
    $post['thread_title'] = $thread['title'];

    include __DIR__ . '/../../views/edit_post.php';
    return true;
}

function handle_delete_thread(array $params = []): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    $pluginManager = App::getInstance()->pluginManager;
    $authz = App::getInstance()->authz;

    if (!is_logged_in()) {
        return redirect(url('login')) ?? true;
    }

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }

    if (!rate_limit('delete_thread', 10, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are deleting threads too fast. Please try again later.');
    }

    $threadId = (int)($params['id'] ?? $_GET['id'] ?? 0);
    if ($threadId <= 0) {
        return redirect(url('home'));
    }

    $threadStmt = $pdo->prepare("SELECT * FROM threads WHERE id = ?");
    $threadStmt->execute([$threadId]);
    $thread = $threadStmt->fetch();

    if (!$thread) {
        return redirect(url('home'));
    }

    $userId = (int)$_SESSION['user_id'];
    if (!$authz->canOnOwned($userId, 'threads.delete', (int)$thread['user_id'])) {
        throw new \Bulletin\ForbiddenException('Not authorized');
    }

    if (isset($pluginManager) && $pluginManager->checkHook('thread_delete_block', $thread)) {
        throw new \Bulletin\ForbiddenException(t('thread_deletion_blocked'));
    }

    if (isset($pluginManager)) {
        $pluginManager->runHook('thread_before_delete', $threadId, $thread);
    }

    bb_delete_thread_cascade($pdo, $threadId);

    if (isset($pluginManager)) {
        $pluginManager->runHook('thread_after_delete', $threadId, $thread);
    }

    return redirect(url('category', ['id' => $thread['category_id']]));
}
