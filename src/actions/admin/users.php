<?php

require_once __DIR__ . '/../../../lib/DefaultRoles.php';

function handle_admin_roles_get(): \Bulletin\Response|bool
{
    bb_require_permission('roles.manage');
    include __DIR__ . '/../../../views/admin_roles.php';
    return true;
}

function handle_admin_roles_action_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_require_permission('roles.manage');

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_roles_action', 30, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are making too many role changes. Please try again later.');
    }
    $roleAction = $_POST['do'] ?? '';
    if ($roleAction === 'create') {
        $roleName = validate_input($_POST['role_name'] ?? '');
        $permissions = bb_normalize_role_permissions((array)($_POST['permissions'] ?? []));
        if ($roleName !== '') {
            $pdo->prepare("INSERT INTO roles (name, permissions) VALUES (?, ?)")
                ->execute([$roleName, json_encode($permissions)]);
            log_admin_action('role_create', ['role' => $roleName]);
        }
    } elseif ($roleAction === 'update') {
        $roleId = (int)($_POST['role_id'] ?? 0);
        $permissions = bb_normalize_role_permissions((array)($_POST['permissions'] ?? []));
        if ($roleId > 0) {
            $pdo->prepare("UPDATE roles SET permissions = ? WHERE id = ?")
                ->execute([json_encode($permissions), $roleId]);
            log_admin_action('role_update', ['role_id' => $roleId]);
        }
    } elseif ($roleAction === 'delete') {
        $roleId = (int)($_POST['role_id'] ?? 0);
        if ($roleId > 0) {
            $pdo->prepare("DELETE FROM roles WHERE id = ? AND name <> 'admin'")->execute([$roleId]);
            log_admin_action('role_delete', ['role_id' => $roleId]);
        }
    }
    return redirect(url('admin_roles'));
}

function handle_admin_users_get(): \Bulletin\Response|bool
{
    bb_require_permission('users.edit');
    include __DIR__ . '/../../../views/admin_users.php';
    return true;
}

function handle_admin_user_edit(string $method, array $params = []): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_require_permission('users.edit');

    $editUserId = (int)($params['id'] ?? $_GET['id'] ?? 0);
    if ($editUserId <= 0) {
        return redirect(url('admin_users'));
    }
    $editUser = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $editUser->execute([$editUserId]);
    $editUser = $editUser->fetch();
    if (!$editUser) {
        return redirect(url('admin_users'));
    }
    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            throw new \Bulletin\ForbiddenException('CSRF token invalid');
        }
        if (!rate_limit('admin_user_edit', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            throw new \Bulletin\TooManyRequestsException('You are editing users too fast. Please try again later.');
        }
        $newUsername = trim($_POST['username'] ?? '');
        $newEmail = trim($_POST['email'] ?? '');
        $newRole = $_POST['role'] ?? 'user';
        $newStatus = $_POST['status'] ?? 'active';
        $newPassword = $_POST['password'] ?? '';

        // Editing a user's basic fields must not allow privilege escalation or
        // account lockout through the generic users.edit permission alone.
        if ($newRole !== (string)($editUser['role'] ?? 'user')) {
            bb_require_permission('roles.manage');
        }
        if ($newRole === 'admin' && !is_admin()) {
            throw new \Bulletin\ForbiddenException('Only administrators can grant the admin role');
        }
        if ($newStatus !== (string)($editUser['status'] ?? 'active')) {
            bb_require_permission('users.ban');
        }
        if ($newUsername !== '' && !empty(validate_username_length($newUsername))) {
            $_SESSION['admin_user_error'] = 'Username is too long (maximum ' . BB_USERNAME_MAX_LENGTH . ' characters)';
            return redirect(url('admin_user_edit', ['id' => $editUserId]));
        }
        $passwordChanged = $newPassword !== '';
        if ($passwordChanged) {
            $pwErrors = validate_password_strength($newPassword);
            if (!empty($pwErrors)) {
                $_SESSION['admin_user_error'] = t($pwErrors[0]);
                return redirect(url('admin_user_edit', ['id' => $editUserId]));
            }
        }
        if ($newUsername !== '') {
            // A change of role, status or password must invalidate every session
            // already open for that account: the session caches user_role/user_status,
            // so without a bump a demoted admin would keep admin UI access
            // until logout. Bumping session_version forces re-authentication.
            $privilegesChanged = $newRole !== ($editUser['role'] ?? '')
                || $newStatus !== ($editUser['status'] ?? '');
            $invalidateSessions = $privilegesChanged || $passwordChanged;

            // The bump is a bound value instead of conditionally concatenated
            // SQL: one statement to review, and the policy test can see that
            // every role/status update touches session_version.
            $pdo->prepare("
                UPDATE users
                SET username = ?, email = ?, role = ?, status = ?,
                    password = COALESCE(?, password),
                    session_version = COALESCE(session_version, 0) + ?
                WHERE id = ?
            ")->execute([
                $newUsername,
                $newEmail,
                $newRole,
                $newStatus,
                $passwordChanged ? password_hash($newPassword, PASSWORD_DEFAULT) : null,
                $invalidateSessions ? 1 : 0,
                $editUserId,
            ]);
            log_admin_action('user_update', [
                'target_id' => $editUserId,
                'username' => $newUsername,
                'role' => $newRole,
                'status' => $newStatus,
                'password_changed' => $passwordChanged,
                'sessions_invalidated' => $invalidateSessions,
            ]);
            if ($passwordChanged && !$privilegesChanged && $editUserId === (int)($_SESSION['user_id'] ?? 0)) {
                // Keep the current device signed in after changing our own password,
                // unless role or status changed too: the session caches those and
                // must be revalidated through a fresh login.
                $versionStmt = $pdo->prepare("SELECT session_version FROM users WHERE id = ?");
                $versionStmt->execute([$editUserId]);
                $_SESSION['session_version'] = (int)$versionStmt->fetchColumn();
            }
            if ($editUserId === (int)($_SESSION['user_id'] ?? 0)) {
                $_SESSION['username'] = $newUsername;
            }
            $_SESSION['admin_user_success'] = t('user_updated');
        }
        return redirect(url('admin_user_edit', ['id' => $editUserId]));
    }
    include __DIR__ . '/../../../views/admin_user_edit.php';
    return true;
}

function handle_admin_create_user_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_require_permission('users.create');

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_create_user', 10, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are creating too many users. Please try again later.');
    }

    $username = validate_input($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $email = validate_input($_POST['email'] ?? '');
    $role = $_POST['role'] ?? 'user';
    $status = $_POST['status'] ?? 'active';
    $emailVerified = isset($_POST['email_verified']) ? 1 : 0;

    if ($username === '' || $password === '') {
        $_SESSION['admin_user_error'] = 'Username and password are required';
        $_SESSION['admin_user_old'] = compact('username', 'email', 'role', 'status', 'emailVerified');
        return redirect(url('admin_users'));
    }

    if (!empty(validate_username_length($username))) {
        $_SESSION['admin_user_error'] = 'Username is too long (maximum ' . BB_USERNAME_MAX_LENGTH . ' characters)';
        $_SESSION['admin_user_old'] = compact('username', 'email', 'role', 'status', 'emailVerified');
        return redirect(url('admin_users'));
    }

    $pwErrors = validate_password_strength($password);
    if (!empty($pwErrors)) {
        $_SESSION['admin_user_error'] = t($pwErrors[0]);
        $_SESSION['admin_user_old'] = compact('username', 'email', 'role', 'status', 'emailVerified');
        return redirect(url('admin_users'));
    }

    $existsStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
    $existsStmt->execute([$username]);
    $exists = $existsStmt->fetchColumn();
    if ($exists > 0) {
        $_SESSION['admin_user_error'] = 'Username already taken';
        $_SESSION['admin_user_old'] = compact('username', 'email', 'role', 'status', 'emailVerified');
        return redirect(url('admin_users'));
    }

    if ($email === '') {
        $emailVerified = 1;
    }

    $pdo->prepare("INSERT INTO users (username, password, email, role, status, email_verified) VALUES (?, ?, ?, ?, ?, ?)")
        ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $email, $role, $status, $emailVerified]);

    $userId = $pdo->lastInsertId();
    log_admin_action('user_create', ['new_user_id' => $userId, 'username' => $username, 'role' => $role]);

    if (!empty($email) && empty($emailVerified)) {
        $token = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', strtotime('+24 hours'));
        $pdo->prepare("INSERT INTO email_verifications (user_id, token, expires_at) VALUES (?, ?, ?)")
            ->execute([$userId, password_hash($token, PASSWORD_DEFAULT), $expires]);

        $verifyLink = bb_canonical_absolute_url('verify_email', ['token' => $token]);
        if ($verifyLink !== null) {
            $subject = t('verify_email_subject');
            $body = '<p>'.t('email_greeting', ['username' => escape($username)]).'</p>
                    <p>'.escape(t('admin_create_verify_email_intro')).'</p>
                    <p style="text-align:center;"><a class="btn" href="'.$verifyLink.'">'.escape(t('verify_email_button')).'</a></p>
                    <p>'.escape(t('verify_email_copy')).' <br><code>'.$verifyLink.'</code></p>
                    <p>'.escape(t('verify_email_expiry')).'</p>';
            queue_email($email, $subject, $body);
        } else {
            error_log('Admin create user: app_url is not configured, verification email not sent');
        }
    }

    notify_admin_new_user($username, $email);

    return redirect(url('admin_users'));
}

/**
 * Invalidate every session of a user without touching the account itself.
 *
 * Note: an administrator cannot disconnect another administrator (the same rule
 * as delete/ban) — use the role editor if the account must lose its privileges.
 */
function handle_admin_disconnect_user_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_require_permission('users.edit');

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_disconnect_user', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are disconnecting too many users. Please try again later.');
    }

    $userId = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
    if ($userId <= 0) {
        $_SESSION['admin_error'] = t('invalid_user_id') ?? 'Invalid user id.';
        return redirect(url('admin_users'));
    }

    $stmt = $pdo->prepare("UPDATE users SET session_version = COALESCE(session_version, 0) + 1 WHERE id = ? AND role <> 'admin'");
    $stmt->execute([$userId]);

    if ($stmt->rowCount() === 0) {
        $_SESSION['admin_error'] = 'Sessions could not be invalidated (user does not exist or is an admin).';
    } else {
        log_admin_action('user_disconnect', ['target_id' => $userId]);
    }

    return redirect(url('admin_users'));
}

function handle_delete_user_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_require_permission('users.delete');

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_delete_user', 10, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are deleting too many users. Please try again later.');
    }
    $userId = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
    if ($userId > 0) {
        $stmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND role <> 'admin'");
        $stmt->execute([$userId]);
        if ($stmt->rowCount() === 0) {
            $_SESSION['admin_error'] = t('user_not_deleted') ?? 'User could not be deleted (does not exist or is an admin).';
        } else {
            log_admin_action('user_delete', ['target_id' => $userId]);
            $pluginManager = App::getInstance()->pluginManager;
            if ($pluginManager instanceof PluginManager) {
                $pluginManager->runHook('user_after_delete', $userId);
            }
        }
    } else {
        $_SESSION['admin_error'] = t('invalid_user_id') ?? 'Invalid user id.';
    }
    return redirect(url('admin_users'));
}

function handle_unban_user_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_require_permission('users.ban');

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_unban_user', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are unbanning too many users. Please try again later.');
    }
    $userId = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
    if ($userId > 0) {
        $pdo->prepare("UPDATE users SET status = 'active', suspension_time = 0, session_version = COALESCE(session_version, 0) + 1 WHERE id = ?")->execute([$userId]);
        log_admin_action('user_unban', ['target_id' => $userId]);
    }
    return redirect(url('admin_users'));
}

function handle_ban_user_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_require_permission('users.ban');

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_ban_user', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are banning too many users. Please try again later.');
    }
    $userId = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
    if ($userId > 0) {
        $pdo->prepare("UPDATE users SET status = 'banned', session_version = COALESCE(session_version, 0) + 1 WHERE id = ? AND role <> 'admin'")->execute([$userId]);
        log_admin_action('user_ban', ['target_id' => $userId]);
    }
    return redirect(url('admin_users'));
}

function handle_suspend_user_post(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;
    bb_require_permission('users.suspend');

    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }
    if (!rate_limit('admin_suspend_user', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
        throw new \Bulletin\TooManyRequestsException('You are suspending too many users. Please try again later.');
    }
    $userId = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
    $days = max(1, (int)($_POST['days'] ?? 1));
    $suspensionTime = time() + ($days * 86400);
    if ($userId > 0) {
        $pdo->prepare("UPDATE users SET status = 'suspended', suspension_time = ?, session_version = COALESCE(session_version, 0) + 1 WHERE id = ?")
            ->execute([$suspensionTime, $userId]);
        log_admin_action('user_suspend', ['target_id' => $userId, 'days' => $days]);
    }
    return redirect(url('admin_users'));
}
