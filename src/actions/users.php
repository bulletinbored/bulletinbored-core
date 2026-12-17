<?php

function handle_users_action(string $action, string $method): \Bulletin\Response|bool
{
    switch ($action) {
        case 'login':
            return handle_login($method);
        case 'register':
            return handle_register($method);
        case 'logout':
            return handle_logout();
        case 'verify_email':
            return handle_verify_email();
        case 'profile':
            return handle_profile();
        case 'edit_profile':
            return handle_edit_profile($method);
        case 'remove_avatar':
            return handle_remove_avatar($method);
        case 'forgot_password':
            return handle_forgot_password($method);
        case 'reset_password':
            return handle_reset_password($method);
        default:
            return false;
    }
}

function handle_login(string $method): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo; $pluginManager = App::getInstance()->pluginManager;
    if (is_logged_in()) {
        return redirect(url('home'));
    }

    $error = '';

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            $error = 'CSRF token invalid';
            log_security_event('csrf_fail', ['action' => 'login']);
            include __DIR__ . '/../../views/login.php';
            return true;
        }

        $rlKey = rate_limit_client_ip() . '|' . ($_POST['username'] ?? '');
        if (!rate_limit('login', 5, 900, $rlKey)) {
            $error = 'Too many login attempts. Please try again later.';
            include __DIR__ . '/../../views/login.php';
            return true;
        }

        $username = $_POST['username'] ?? '';
        $password = $_POST['password'] ?? '';

        if (isset($pluginManager)) {
            $pluginBlock = $pluginManager->applyHook('auth_pre_login', $username, $password);
            if (is_string($pluginBlock) && $pluginBlock !== '') {
                $error = $pluginBlock;
                log_security_event('login_blocked_by_plugin', ['username' => $username]);
                include __DIR__ . '/../../views/login.php';
                return true;
            }
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if (isset($pluginManager)) {
            $user = $pluginManager->filter('auth_before_verify', $user ?: null, $username, $password);
        }

        if ($user && password_verify($password, $user['password'])) {
            if (isset($pluginManager) && $pluginManager->checkHook('auth_login_block', $user)) {
                $error = 'login_blocked';
                log_security_event('login_blocked_by_plugin', ['username' => $username]);
                include __DIR__ . '/../../views/login.php';
                return true;
            }

            if ($user['status'] === 'banned') {
                $error = 'user_banned';
            } elseif ($user['status'] === 'suspended' && !empty($user['suspension_time']) && time() < $user['suspension_time']) {
                $error = 'user_suspended';
            } elseif (empty($user['email_verified'])) {
                $error = 'email_not_verified';
            } else {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['user_role'] = $user['role'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['email'] = $user['email'] ?? '';
                $_SESSION['avatar'] = $user['avatar'] ?? '';
                $_SESSION['user_status'] = $user['status'];
                $_SESSION['user_suspension_time'] = $user['suspension_time'] ?? 0;
                $_SESSION['session_version'] = (int)($user['session_version'] ?? 1);
                session_regenerate_id(true);
                if ($user['status'] === 'suspended' && !empty($user['suspension_time']) && time() >= $user['suspension_time']) {
                    // A status change invalidates sessions, like every other
                    // one; the version stored above is refreshed right after so
                    // the login that triggered it is not lost.
                    $pdo->prepare("UPDATE users SET status = 'active', suspension_time = 0, session_version = COALESCE(session_version, 0) + 1 WHERE id = ?")
                        ->execute([$user['id']]);
                    $versionStmt = $pdo->prepare("SELECT session_version FROM users WHERE id = ?");
                    $versionStmt->execute([$user['id']]);
                    $_SESSION['session_version'] = (int)$versionStmt->fetchColumn();
                    $_SESSION['user_status'] = 'active';
                    $_SESSION['user_suspension_time'] = 0;
                }

                if (isset($pluginManager)) {
                    $pluginManager->runHook('auth_after_login', $user['id'], $user);
                }

                session_write_close();
                return redirect(url('home'));
            }
        } else {
            $error = 'Invalid credentials';
            log_security_event('login_failed', ['username' => $username]);
            if (isset($pluginManager)) {
                $pluginManager->runHook('auth_login_failed', $username);
            }
        }
    }

    include __DIR__ . '/../../views/login.php';
    return true;
}

function handle_register(string $method): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo; $config = App::getInstance()->config; $pluginManager = App::getInstance()->pluginManager;
    $error = '';

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            $error = 'CSRF token invalid';
            include __DIR__ . '/../../views/register.php';
            return true;
        }

        if (!rate_limit('register', 5, 3600)) {
            $error = 'Too many registration attempts. Please try again later.';
            include __DIR__ . '/../../views/register.php';
            return true;
        }

        $username = validate_input($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($username === '' || $password === '') {
            $error = 'Username and password are required';
            include __DIR__ . '/../../views/register.php';
            return true;
        }

        $nameErrors = validate_username_length($username);
        if (!empty($nameErrors)) {
            $error = $nameErrors[0] === 'username_too_long'
                ? 'Username is too long (maximum ' . BB_USERNAME_MAX_LENGTH . ' characters)'
                : t($nameErrors[0]);
            include __DIR__ . '/../../views/register.php';
            return true;
        }

        $pwErrors = validate_password_strength($password);
        if (!empty($pwErrors)) {
            $error = t($pwErrors[0]);
            include __DIR__ . '/../../views/register.php';
            return true;
        }

        $existsStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
        $existsStmt->execute([$username]);
        $exists = $existsStmt->fetchColumn();
        if ($exists > 0) {
            $error = 'Username already taken';
            include __DIR__ . '/../../views/register.php';
            return true;
        }

        $email = validate_input($_POST['email'] ?? '');

        if (isset($pluginManager)) {
            $pluginBlock = $pluginManager->applyHook('auth_pre_register', $username, $email);
            if (is_string($pluginBlock) && $pluginBlock !== '') {
                $error = $pluginBlock;
                log_security_event('register_blocked_by_plugin', ['username' => $username]);
                include __DIR__ . '/../../views/register.php';
                return true;
            }
        }

        $pdo->prepare("INSERT INTO users (username, password, email, role, email_verified) VALUES (?, ?, ?, 'user', 0)")
            ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $email]);

        $userId = $pdo->lastInsertId();
        $pluginManager->runHook('user_registered', $userId, $username);

        if (!empty($email)) {
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', strtotime('+24 hours'));
            $pdo->prepare("INSERT INTO email_verifications (user_id, token, token_hash, expires_at) VALUES (?, ?, ?, ?)")
                ->execute([$userId, password_hash($token, PASSWORD_DEFAULT), hash('sha256', $token), $expires]);

            $verifyLink = url('verify_email', ['token' => $token], true);
            $subject = 'Confirm your email';
            $body = '<p>Hello '.escape($username).',</p>
                    <p>Thank you for registering! Please click the button below to confirm your email address:</p>
                    <p style="text-align:center;"><a class="btn" href="'.$verifyLink.'">Verify Email</a></p>
                    <p>Or copy this link: <br><code>'.$verifyLink.'</code></p>
                    <p>This link expires in 24 hours.</p>';
            send_email($email, $subject, $body);
        }

        notify_admin_new_user($username, $email);

        return redirect(url('login', ['registered' => 1]));
    }

    include __DIR__ . '/../../views/register.php';
    return true;
}

/**
 * Sign out every other device of the current user.
 *
 * session_version is bumped (all cookies become stale) and the value stored in
 * the current session is refreshed, so this device stays signed in: exactly the
 * "log out my other devices" behaviour.
 */
function handle_logout_others_post(): \Bulletin\Response|bool
{
    if (!csrf_validate_request()) {
        throw new \Bulletin\ForbiddenException('CSRF token invalid');
    }

    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return redirect(url('login'));
    }
    if (!rate_limit('logout_others', 5, 3600, (string)$userId)) {
        throw new \Bulletin\TooManyRequestsException('Too many requests. Please try again later.');
    }

    $pdo = App::getInstance()->pdo;
    $pdo->prepare("UPDATE users SET session_version = COALESCE(session_version, 0) + 1 WHERE id = ?")
        ->execute([$userId]);

    $stmt = $pdo->prepare("SELECT session_version FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $version = $stmt->fetchColumn();
    if ($version !== false) {
        // Keep this device signed in with the new version.
        $_SESSION['session_version'] = (int)$version;
    }

    log_security_event('logout_other_devices', ['user_id' => $userId]);
    return redirect(url('edit_profile'));
}

function handle_logout(): \Bulletin\Response|bool
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return redirect(url('home'));
    }
    if (!csrf_validate_request()) {
        return redirect(url('home'));
    }
    session_regenerate_id(true);
    session_destroy();
    return redirect(url('home'));
}

function handle_verify_email(): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    $token = $_GET['token'] ?? '';

    if (empty($token)) {
        $error = 'verify_email_invalid';
        include __DIR__ . '/../../views/verify_email.php';
        return true;
    }

    $tokenHash = hash('sha256', $token);
    $stmt = $pdo->prepare("SELECT * FROM email_verifications WHERE token_hash = ? AND used = 0 AND expires_at > CURRENT_TIMESTAMP");
    $stmt->execute([$tokenHash]);
    $validToken = $stmt->fetch();

    if (!$validToken || !password_verify($token, $validToken['token'])) {
        $error = 'verify_email_invalid';
        include __DIR__ . '/../../views/verify_email.php';
        return true;
    }

    $consumeStmt = $pdo->prepare("UPDATE email_verifications SET used = 1 WHERE id = ? AND used = 0");
    $consumeStmt->execute([$validToken['id']]);
    if ($consumeStmt->rowCount() !== 1) {
        $error = 'verify_email_invalid';
        include __DIR__ . '/../../views/verify_email.php';
        return true;
    }

    $pdo->prepare("UPDATE users SET email_verified = 1 WHERE id = ?")->execute([$validToken['user_id']]);

    $success = 'verify_email_success';
    include __DIR__ . '/../../views/verify_email.php';
    return true;
}

function handle_profile(array $params = []): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    $username = $params['user'] ?? $_GET['user'] ?? '';
    $profileStmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
    $profileStmt->execute([$username]);
    $profileUser = $profileStmt->fetch();

    if (!$profileUser) {
        throw new \Bulletin\NotFoundException('User not found');
    }

    $viewerId = (int)($_SESSION['user_id'] ?? 0);
    $profileVisible = bb_can_view_profile($profileUser);

    $userThreads = [];
    $profileStats = ['threads' => 0, 'posts' => 0];

    if ($profileVisible) {
        // Enforce both thread visibility and (for social posts) the profile
        // visibility of the author, exactly like the listings.
        $visibility = bb_thread_visibility_condition('t', $viewerId, null, 'u');
        $audience = bb_plugin_audience_sql('t', $viewerId, null);
        $audienceSql = $audience !== null ? ' AND ' . $audience['sql'] : '';
        $audienceParams = $audience['params'] ?? [];
        $userThreadsStmt = $pdo->prepare("
            SELECT t.*, u.username as author
            FROM threads t
            JOIN users u ON t.user_id = u.id
            WHERE t.user_id = ? AND t.status IN ('visible', 'sticky', 'locked')
              AND {$visibility['sql']}{$audienceSql}
            ORDER BY (t.status = 'sticky') DESC, t.created_at DESC
            LIMIT 20
        ");
        $userThreadsStmt->execute(array_merge([$profileUser['id']], $visibility['params'], $audienceParams));
        $userThreads = $userThreadsStmt->fetchAll();

        try {
            $s = $pdo->prepare("
                SELECT COUNT(*) FROM threads t JOIN users u ON u.id = t.user_id
                WHERE t.user_id = ? AND t.status IN ('visible','sticky','locked')
                  AND {$visibility['sql']}{$audienceSql}
            ");
            $s->execute(array_merge([$profileUser['id']], $visibility['params'], $audienceParams));
            $profileStats['threads'] = (int)$s->fetchColumn();
            $s = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE user_id = ? AND status = 'visible'");
            $s->execute([$profileUser['id']]);
            $profileStats['posts'] = (int)$s->fetchColumn();
        } catch (PDOException $e) {}
    }

    include __DIR__ . '/../../views/profile.php';
    return true;
}

function handle_edit_profile(string $method): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo; $config = App::getInstance()->config;

    if (!is_logged_in()) {
        return redirect(url('login')) ?? true;
    }

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            $_SESSION['profile_error'] = 'CSRF token invalid';
            return redirect(url('edit_profile'));
        }

        if (!rate_limit('edit_profile', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            $_SESSION['profile_error'] = 'You are updating your profile too fast. Please try again later.';
            return redirect(url('edit_profile'));
        }

        if (!empty($_FILES['avatar']['name'])) {
            $avatarDir = __DIR__ . '/../../uploads/avatars/';
            if (!is_dir($avatarDir)) {
                @mkdir($avatarDir, 0777, true);
            }

            if (empty($_FILES['avatar']['name']) || $_FILES['avatar']['error'] !== UPLOAD_ERR_OK) {
                $_SESSION['avatar_upload_error'] = 'No file uploaded or upload error occurred.';
                return redirect(url('edit_profile'));
            }

            $allowed = $config['avatar_allowed_types'] ?? ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            $maxSize = $config['avatar_max_size'] ?? 2*1024*1024;

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($_FILES['avatar']['tmp_name']);

            if (!in_array($mime, $allowed)) {
                $_SESSION['avatar_upload_error'] = 'Invalid file type. Allowed: JPG, PNG, GIF, WebP.';
                return redirect(url('edit_profile'));
            }

            if ($_FILES['avatar']['size'] > $maxSize) {
                $_SESSION['avatar_upload_error'] = 'File is too large. Max 2MB.';
                return redirect(url('edit_profile'));
            }

            $ext = match($mime) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/gif' => 'gif',
                'image/webp' => 'webp',
                default => 'bin',
            };

            $safeName = 'avatar_'.$_SESSION['user_id'].'.'.$ext;
            $uploadPath = $avatarDir . $safeName;

            foreach (glob($avatarDir . 'avatar_'.$_SESSION['user_id'].'.*') as $oldAvatar) {
                @unlink($oldAvatar);
            }

            if (move_uploaded_file($_FILES['avatar']['tmp_name'], $uploadPath)) {
                try {
                    $pdo->prepare("UPDATE users SET avatar = ? WHERE id = ?")
                        ->execute([$safeName, $_SESSION['user_id']]);
                    $_SESSION['avatar'] = $safeName;
                    $_SESSION['avatar_upload_success'] = 'Avatar uploaded successfully.';
                } catch (Exception $e) {
                    $_SESSION['avatar_upload_error'] = 'Database error: ' . $e->getMessage();
                    @unlink($uploadPath);
                }
            } else {
                $_SESSION['avatar_upload_error'] = 'Failed to move uploaded file. Check directory permissions.';
            }

            return redirect(url('edit_profile'));
        } else {
            $updates = [];
            $params = [];

            if (!empty($_POST['username'])) {
                $newUsername = validate_input($_POST['username']);
                $existingStmt = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id <> ?");
                $existingStmt->execute([$newUsername, $_SESSION['user_id']]);
                $existing = $existingStmt->fetchColumn();
                if ($existing) {
                    $_SESSION['profile_error'] = 'Username already taken';
                    return redirect(url('edit_profile'));
                }
                $updates[] = "username = ?";
                $params[] = $newUsername;
            }

            if (isset($_POST['email'])) {
                $newEmail = validate_input($_POST['email']);
                $updates[] = "email = ?";
                $params[] = $newEmail;
            }

            $passwordChanged = false;
            if (!empty($_POST['password'])) {
                $pwErrors = validate_password_strength($_POST['password']);
                if (!empty($pwErrors)) {
                    $_SESSION['profile_error'] = t($pwErrors[0]);
                    return redirect(url('edit_profile'));
                }
                $updates[] = "password = ?";
                $params[] = password_hash($_POST['password'], PASSWORD_DEFAULT);
                $passwordChanged = true;
            }

            if (!empty($updates)) {
                if ($passwordChanged) {
                    // Changing the password invalidates every other session,
                    // exactly like the reset-password flow does.
                    $updates[] = "session_version = COALESCE(session_version, 0) + 1";
                }

                $params[] = $_SESSION['user_id'];
                // @session-version-reviewed: the bump is appended above when
                // the password changes; the column list is built from a closed
                // set of fragments defined in this handler.
                $pdo->prepare("UPDATE users SET ".implode(', ', $updates)." WHERE id = ?")
                    ->execute($params);

                if ($passwordChanged) {
                    // Keep this device signed in with the new version.
                    $versionStmt = $pdo->prepare("SELECT session_version FROM users WHERE id = ?");
                    $versionStmt->execute([$_SESSION['user_id']]);
                    $_SESSION['session_version'] = (int)$versionStmt->fetchColumn();
                }

                if (!empty($_POST['username'])) {
                    $_SESSION['username'] = validate_input($_POST['username']);
                }
            }

            return redirect(url('profile', ['user' => $_SESSION['username']]));
        }
    }

    include __DIR__ . '/../../views/edit_profile.php';
    return true;
}

function handle_remove_avatar(string $method): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    if (!is_logged_in()) {
        return redirect(url('login')) ?? true;
    }

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            $_SESSION['avatar_upload_error'] = 'CSRF token invalid';
            return redirect(url('edit_profile'));
        }

        if (!rate_limit('remove_avatar', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            $_SESSION['avatar_upload_error'] = 'You are removing avatars too fast. Please try again later.';
            return redirect(url('edit_profile'));
        }

        $avatarDir = __DIR__ . '/../../uploads/avatars/';
        foreach (glob($avatarDir . 'avatar_' . $_SESSION['user_id'] . '.*') as $oldAvatar) {
            @unlink($oldAvatar);
        }

        try {
            $pdo->prepare("UPDATE users SET avatar = '' WHERE id = ?")
                ->execute([$_SESSION['user_id']]);
            $_SESSION['avatar'] = '';
            $_SESSION['avatar_upload_success'] = t('avatar_removed');
        } catch (Exception $e) {
            $_SESSION['avatar_upload_error'] = 'Database error: ' . $e->getMessage();
        }
    }

    return redirect(url('edit_profile'));
}

function handle_forgot_password(string $method): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo; $config = App::getInstance()->config;

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            $error = 'CSRF token invalid';
            include __DIR__ . '/../../views/forgot_password.php';
            return true;
        }

        if (!rate_limit('forgot_password', 5, 3600)) {
            $error = 'Too many requests. Please try again later.';
            include __DIR__ . '/../../views/forgot_password.php';
            return true;
        }

        $email = validate_input($_POST['email'] ?? '');
        $userStmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $userStmt->execute([$email]);
        $user = $userStmt->fetch();

        if ($user) {
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));
            $pdo->prepare("INSERT INTO password_resets (user_id, token, token_hash, expires_at) VALUES (?, ?, ?, ?)")
                ->execute([$user['id'], password_hash($token, PASSWORD_DEFAULT), hash('sha256', $token), $expires]);

            $resetLink = url('reset_password', ['token' => $token], true);
            $subject = 'Password Reset Request';
            $body = '<p>Hello '.escape($user['username']).',</p>
                    <p>You requested a password reset. Click the button below to reset your password:</p>
                    <p style="text-align:center;"><a class="btn" href="'.$resetLink.'">Reset Password</a></p>
                    <p>Or copy this link: <br><code>'.$resetLink.'</code></p>
                    <p>This link expires in 1 hour.</p>
                    <p>If you did not request this, please ignore this email.</p>';
            send_email($email, $subject, $body);
        }

        $success = 'If an account with that email exists, a password reset link has been sent.';
    }

    include __DIR__ . '/../../views/forgot_password.php';
    return true;
}

function handle_reset_password(string $method): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            $error = 'CSRF token invalid';
            include __DIR__ . '/../../views/reset_password.php';
            return true;
        }

        if (!rate_limit('reset_password', 10, 3600)) {
            $error = 'Too many attempts. Please try again later.';
            include __DIR__ . '/../../views/reset_password.php';
            return true;
        }

        $token = $_POST['token'] ?? '';
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if ($password !== $confirm) {
            $error = 'Passwords do not match.';
            include __DIR__ . '/../../views/reset_password.php';
            return true;
        }
        $nameErrors = validate_username_length($username);
        if (!empty($nameErrors)) {
            $error = $nameErrors[0] === 'username_too_long'
                ? 'Username is too long (maximum ' . BB_USERNAME_MAX_LENGTH . ' characters)'
                : t($nameErrors[0]);
            include __DIR__ . '/../../views/register.php';
            return true;
        }

        $pwErrors = validate_password_strength($password);
        if (!empty($pwErrors)) {
            $error = t($pwErrors[0]);
            include __DIR__ . '/../../views/reset_password.php';
            return true;
        }

        $tokenHash = hash('sha256', $token);
        $stmt = $pdo->prepare("SELECT * FROM password_resets WHERE token_hash = ? AND used = 0 AND expires_at > CURRENT_TIMESTAMP");
        $stmt->execute([$tokenHash]);
        $validToken = $stmt->fetch();

        if (!$validToken || !password_verify($token, $validToken['token'])) {
            $error = 'Invalid or expired reset token.';
            include __DIR__ . '/../../views/reset_password.php';
            return true;
        }

        $consumeStmt = $pdo->prepare("UPDATE password_resets SET used = 1 WHERE id = ? AND used = 0");
        $consumeStmt->execute([$validToken['id']]);
        if ($consumeStmt->rowCount() !== 1) {
            $error = 'Invalid or expired reset token.';
            include __DIR__ . '/../../views/reset_password.php';
            return true;
        }

        $pdo->prepare("UPDATE users SET password = ?, session_version = COALESCE(session_version, 0) + 1 WHERE id = ?")
            ->execute([password_hash($password, PASSWORD_DEFAULT), $validToken['user_id']]);

        $userStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $userStmt->execute([$validToken['user_id']]);
        $user = $userStmt->fetch();
        if ($user && !empty($user['email'])) {
            $subject = 'Password Reset Successful';
            $body = '<p>Hello '.escape($user['username']).',</p>
                    <p>Your password has been successfully reset.</p>
                    <p>If you did not make this change, please contact an administrator immediately.</p>';
            send_email($user['email'], $subject, $body);
        }

        return redirect(url('login'));
    }

    if (!isset($_GET['token'])) {
        throw new \Bulletin\NotFoundException('Page not found');
    }

    include __DIR__ . '/../../views/reset_password.php';
    return true;
}
