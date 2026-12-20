<?php

function handle_admin_categories(string $method): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_require_permission('categories.manage');

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            throw new \Bulletin\ForbiddenException('CSRF token invalid');
        }
        if (!rate_limit('admin_categories', 30, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            throw new \Bulletin\TooManyRequestsException('You are changing categories too fast. Please try again later.');
        }
        $allowedRoles = $_POST['allowed_roles'] ?? 'all';
        $allowedRoles = in_array($allowedRoles, ['all', 'admin', 'moderator'], true) ? $allowedRoles : 'all';
        if (isset($_GET['id'])) {
            $catId = (int)$_GET['id'];
            $name = validate_input($_POST['name'] ?? '');
            $description = validate_input($_POST['description'] ?? '');
            if ($catId > 0 && $name !== '') {
                $pdo->prepare("UPDATE categories SET name = ?, description = ?, allowed_roles = ? WHERE id = ?")->execute([$name, $description, $allowedRoles, $catId]);
                bb_save_category_moderators($pdo, $catId, (array)($_POST['moderator_ids'] ?? []));
                log_admin_action('category_update', ['category_id' => $catId, 'name' => $name]);
            }
        } else {
            $name = validate_input($_POST['name'] ?? '');
            $description = validate_input($_POST['description'] ?? '');
            if ($name !== '') {
                $pdo->prepare("INSERT INTO categories (name, description, allowed_roles) VALUES (?, ?, ?)")->execute([$name, $description, $allowedRoles]);
                $newCatId = (int)$pdo->lastInsertId();
                if ($newCatId > 0) {
                    bb_save_category_moderators($pdo, $newCatId, (array)($_POST['moderator_ids'] ?? []));
                }
                log_admin_action('category_create', ['name' => $name]);
            }
        }
        return redirect(url('admin_categories'));
    }
    include __DIR__ . '/../../../views/admin_categories.php';
    return true;
}

function handle_delete_category_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_require_permission('categories.manage');

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_delete_category', 10, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are deleting categories too fast. Please try again later.');
    }
    $catId = (int)($_GET['id'] ?? 0);
    if ($catId > 0) {
        $pdo->prepare("DELETE FROM categories WHERE id = ?")->execute([$catId]);
        bb_delete_category_moderators($pdo, $catId);
        log_admin_action('category_delete', ['category_id' => $catId]);
    }
    return redirect(url('admin_categories'));
}

function handle_update_category_order_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_require_permission('categories.manage');

    if (!csrf_validate_request()) {
        return \Bulletin\Response::json(['success' => false, 'message' => 'CSRF token invalid'], 403);
    }
    if (!rate_limit('admin_category_order', 30, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        return \Bulletin\Response::json(['success' => false, 'message' => 'You are reordering categories too fast. Please try again later.'], 429);
    }
    $orderRaw = $_POST['order'] ?? '';
    $order = is_string($orderRaw) ? json_decode($orderRaw, true) : $orderRaw;
    if (!is_array($order)) {
        return \Bulletin\Response::json(['success' => false, 'message' => 'Invalid order data'], 400);
    }
    $position = 1;
    $stmt = $pdo->prepare("UPDATE categories SET position = ? WHERE id = ?");
    foreach ($order as $catId) {
        $catId = (int)$catId;
        if ($catId > 0) {
            $stmt->execute([$position, $catId]);
            $position++;
        }
    }
    return \Bulletin\Response::json(['success' => true]);
}
