<?php

function handle_new_thread(string $method): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    $config = App::getInstance()->config;
    $pluginManager = App::getInstance()->pluginManager;
    $authz = App::getInstance()->authz;

    if (!is_logged_in()) {
        return redirect(url('login')) ?? true;
    }

    $userId = (int)$_SESSION['user_id'];
    if (!$authz->can($userId, 'threads.create')) {
        throw new \Bulletin\ForbiddenException('Not authorized to create threads');
    }

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            $_SESSION['new_thread_error'] = 'CSRF token invalid';
            include __DIR__ . '/../../views/new_thread.php';
            return true;
        }

        if (!rate_limit('new_thread', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            $_SESSION['new_thread_error'] = 'You are posting too fast. Please try again later.';
            include __DIR__ . '/../../views/new_thread.php';
            return true;
        }

        $title = clean_text($_POST['title'] ?? '');
        $content = validate_input($_POST['content'] ?? '');
        $categoryId = (int)($_POST['category_id'] ?? 1);

        $catExists = $pdo->prepare("SELECT COUNT(*) FROM categories WHERE id = ?");
        $catExists->execute([$categoryId]);
        if ((int)$catExists->fetchColumn() === 0) {
            throw new \Bulletin\ValidationException(['category' => 'Category not found']);
        }
        if (!can_post_in_category($pdo, $categoryId, (int)$_SESSION['user_id'])) {
            throw new \Bulletin\ForbiddenException(t('not_authorized_category'));
        }

        if ($title === '' || $content === '') {
            $_SESSION['new_thread_error'] = 'Title and content are required';
            $_SESSION['new_thread_title'] = $_POST['title'] ?? '';
            $_SESSION['new_thread_content'] = $_POST['content'] ?? '';
            $_SESSION['new_thread_category'] = $categoryId;
            include __DIR__ . '/../../views/new_thread.php';
            return true;
        }

        $threadData = [
            'category_id' => $categoryId,
            'user_id' => $_SESSION['user_id'],
            'title' => $title,
            'content' => $content,
            'created_at' => date('Y-m-d H:i:s'),
        ];

        if (isset($pluginManager)) {
            $threadData = $pluginManager->filter('thread_before_create', $threadData);
            if ($pluginManager->checkHook('thread_create_block', $threadData)) {
                $_SESSION['new_thread_error'] = t('thread_creation_blocked');
                include __DIR__ . '/../../views/new_thread.php';
                return true;
            }
        }

        $stmt = $pdo->prepare("
            INSERT INTO threads (category_id, user_id, title, content, created_at)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$threadData['category_id'], $threadData['user_id'], $threadData['title'], $threadData['content'], $threadData['created_at']]);
        $threadId = $pdo->lastInsertId();

        if (isset($pluginManager)) {
            $pluginManager->runHook('thread_after_create', $threadId, $threadData);
        }

        notify_mentioned_users(
            $pdo,
            $content,
            (int)$threadId,
            $title,
            (string)($_SESSION['username'] ?? ''),
            (int)$_SESSION['user_id']
        );

        return redirect(url('thread', ['id' => $threadId, 'slug' => slugify($title)]));
    }

    include __DIR__ . '/../../views/new_thread.php';
    return true;
}
