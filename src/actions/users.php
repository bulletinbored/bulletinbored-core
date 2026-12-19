<?php

require_once __DIR__ . '/../../lib/Totp.php';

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

function bb_login_clear_pending_2fa(): void
{
    unset($_SESSION['login_2fa_user_id'], $_SESSION['login_2fa_expires']);
}

function bb_login_pending_2fa_valid(): bool
{
    $userId = (int)($_SESSION['login_2fa_user_id'] ?? 0);
    $expires = (int)($_SESSION['login_2fa_expires'] ?? 0);
    if ($userId <= 0 || $expires < time()) {
        bb_login_clear_pending_2fa();
        return false;
    }
    return true;
}

function bb_login_complete(PDO $pdo, array $user, $pluginManager): \Bulletin\Response
{
    bb_login_clear_pending_2fa();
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

function handle_login(string $method): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo; $pluginManager = App::getInstance()->pluginManager;
    if (is_logged_in()) {
        return redirect(url('home'));
    }

    $error = '';
    $loginStep = 'credentials';

    if ($method === 'GET') {
        $hadPending = isset($_SESSION['login_2fa_user_id']);
        if (bb_login_pending_2fa_valid()) {
            $loginStep = 'totp';
        } elseif ($hadPending) {
            $error = t('login_session_expired');
        }
    }

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            $error = t('csrf_invalid');
            log_security_event('csrf_fail', ['action' => 'login']);
            if (bb_login_pending_2fa_valid()) {
                $loginStep = 'totp';
            }
            include __DIR__ . '/../../views/login.php';
            return true;
        }

        $submittedStep = (string)($_POST['login_step'] ?? '');

        if ($submittedStep === 'cancel') {
            bb_login_clear_pending_2fa();
            return redirect(url('login'));
        }

        if ($submittedStep === 'totp') {
            $loginStep = 'totp';
            if (!bb_login_pending_2fa_valid()) {
                $error = t('login_session_expired');
                $loginStep = 'credentials';
                include __DIR__ . '/../../views/login.php';
                return true;
            }

            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([(int)$_SESSION['login_2fa_user_id']]);
            $user = $stmt->fetch();
            if (!$user) {
                bb_login_clear_pending_2fa();
                $error = t('login_session_expired');
                $loginStep = 'credentials';
                include __DIR__ . '/../../views/login.php';
                return true;
            }

            $username = (string)$user['username'];
            $normalizedUsername = strtolower(trim($username));
            $accountKey = $normalizedUsername !== '' ? $normalizedUsername : 'empty';
            $rlKey = rate_limit_client_ip() . '|' . $normalizedUsername;
            if (!rate_limit('login_totp', 5, 900, $rlKey)
                || !rate_limit('login_totp_account', 10, 900, $accountKey)) {
                $error = t('too_many_login_attempts');
                include __DIR__ . '/../../views/login.php';
                return true;
            }

            if ($user['status'] === 'banned') {
                bb_login_clear_pending_2fa();
                $error = 'user_banned';
                $loginStep = 'credentials';
            } elseif ($user['status'] === 'suspended' && !empty($user['suspension_time']) && time() < $user['suspension_time']) {
                bb_login_clear_pending_2fa();
                $error = 'user_suspended';
                $loginStep = 'credentials';
            } elseif (empty($user['email_verified'])) {
                bb_login_clear_pending_2fa();
                $error = 'email_not_verified';
                $loginStep = 'credentials';
            } elseif (empty($user['totp_enabled'])) {
                bb_login_clear_pending_2fa();
                $error = t('login_session_expired');
                $loginStep = 'credentials';
            } elseif (empty($user['totp_secret'])) {
                bb_login_clear_pending_2fa();
                $error = 'totp_configuration_error';
                $loginStep = 'credentials';
                log_security_event('login_totp_misconfigured', ['username' => $username]);
            } else {
                $totpCode = trim((string)($_POST['totp_code'] ?? ''));
                $secondFactor = bb_verify_second_factor($pdo, $user, $totpCode);
                if (empty($secondFactor['ok'])) {
                    $error = (string)($secondFactor['error'] ?? 'totp_invalid');
                    log_security_event('login_totp_failed', ['username' => $username, 'reason' => $error]);
                    include __DIR__ . '/../../views/login.php';
                    return true;
                }
                return bb_login_complete($pdo, $user, $pluginManager);
            }

            include __DIR__ . '/../../views/login.php';
            return true;
        }

        bb_login_clear_pending_2fa();

        $normalizedUsername = strtolower(trim((string)($_POST['username'] ?? '')));
        $accountKey = $normalizedUsername !== '' ? $normalizedUsername : 'empty';
        // Combined IP+account plus independent IP-only and account-only
        // buckets: distributed guessing is capped per IP and targeted
        // guessing is capped per account regardless of source address.
        $rlKey = rate_limit_client_ip() . '|' . $normalizedUsername;
        if (!rate_limit('login', 5, 900, $rlKey)
            || !rate_limit('login_ip', 20, 900)
            || !rate_limit('login_account', 10, 900, $accountKey)) {
            $error = t('too_many_login_attempts');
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
            } elseif (!empty($user['totp_enabled'])) {
                // Fail closed when 2FA is marked enabled but the secret is
                // missing; never silently skip the second factor.
                if (empty($user['totp_secret'])) {
                    $error = 'totp_configuration_error';
                    log_security_event('login_totp_misconfigured', ['username' => $username]);
                } else {
                    $_SESSION['login_2fa_user_id'] = (int)$user['id'];
                    $_SESSION['login_2fa_expires'] = time() + 300;
                    session_regenerate_id(true);
                    return redirect(url('login'));
                }
            } else {
                return bb_login_complete($pdo, $user, $pluginManager);
            }
        } else {
            $error = t('invalid_credentials');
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
            $error = t('csrf_invalid');
            include __DIR__ . '/../../views/register.php';
            return true;
        }

        if (!rate_limit('register', 5, 3600)) {
            $error = t('too_many_registrations');
            include __DIR__ . '/../../views/register.php';
            return true;
        }

        $username = validate_input($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($username === '' || $password === '') {
            $error = t('username_password_required');
            include __DIR__ . '/../../views/register.php';
            return true;
        }

        $nameErrors = validate_username_length($username);
        if (!empty($nameErrors)) {
            $error = $nameErrors[0] === 'username_too_long'
                ? t('username_too_long', ['max' => BB_USERNAME_MAX_LENGTH])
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
            $error = t('username_taken');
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

            $verifyLink = bb_canonical_absolute_url('verify_email', ['token' => $token]);
            if ($verifyLink === null) {
                error_log('Registration: app_url is not configured, verification email not sent');
                $verifyLink = '';
            }
            $subject = t('verify_email_subject');
            $body = '<p>'.t('email_greeting', ['username' => escape($username)]).'</p>
                    <p>'.escape(t('verify_email_intro')).'</p>
                    <p style="text-align:center;"><a class="btn" href="'.$verifyLink.'">'.escape(t('verify_email_button')).'</a></p>
                    <p>'.escape(t('verify_email_copy')).' <br><code>'.$verifyLink.'</code></p>
                    <p>'.escape(t('verify_email_expiry')).'</p>';
            if ($verifyLink !== '') {
                queue_email($email, $subject, $body);
            }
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
        throw new \Bulletin\ForbiddenException(t('csrf_invalid'));
    }

    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return redirect(url('login'));
    }
    if (!rate_limit('logout_others', 5, 3600, (string)$userId)) {
        throw new \Bulletin\TooManyRequestsException(t('too_many_requests'));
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
        $stickyOrder = (function_exists('bb_thread_flags_supported') && bb_thread_flags_supported($pdo))
            ? "(CASE WHEN t.is_sticky = 1 OR t.status = 'sticky' THEN 0 ELSE 1 END) ASC"
            : "(CASE WHEN t.status = 'sticky' THEN 0 ELSE 1 END) ASC";
        $userThreadsStmt = $pdo->prepare("
            SELECT t.*, u.username as author
            FROM threads t
            JOIN users u ON t.user_id = u.id
            WHERE t.user_id = ? AND t.status IN ('visible', 'sticky', 'locked')
              AND {$visibility['sql']}{$audienceSql}
            ORDER BY {$stickyOrder}, t.created_at DESC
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
            $_SESSION['profile_error'] = t('csrf_invalid');
            return redirect(url('edit_profile'));
        }

        if (!rate_limit('edit_profile', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            $_SESSION['profile_error'] = t('too_many_profile_updates');
            return redirect(url('edit_profile'));
        }

        if (isset($_POST['totp_action'])) {
            $totpAction = (string)$_POST['totp_action'];
            $password = (string)($_POST['totp_password'] ?? '');
            $stmt = $pdo->prepare("SELECT id, password, totp_secret, totp_enabled, totp_last_used_step, totp_recovery_codes FROM users WHERE id = ?");
            $stmt->execute([$_SESSION['user_id']]);
            $me = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            if (empty($me['password']) || !password_verify($password, (string)$me['password'])) {
                $_SESSION['profile_error'] = t('password_incorrect');
                return redirect(url('edit_profile'));
            }
            $code = trim((string)($_POST['totp_code'] ?? ''));
            if ($totpAction === 'enable') {
                $pendingSecret = (string)($_SESSION['totp_setup_secret'] ?? '');
                $step = $pendingSecret !== '' ? Totp::verifyCode($pendingSecret, $code) : null;
                if ($step === null) {
                    $_SESSION['profile_error'] = t('totp_invalid');
                    return redirect(url('edit_profile'));
                }
                $recoveryCodes = Totp::generateRecoveryCodes(8);
                $recoveryHashes = Totp::hashRecoveryCodes($recoveryCodes);
                $pdo->prepare("UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_last_used_step = ?, totp_recovery_codes = ? WHERE id = ?")
                    ->execute([$pendingSecret, $step, json_encode($recoveryHashes), $_SESSION['user_id']]);
                bb_bump_sessions_keep_current($pdo, (int)$_SESSION['user_id']);
                unset($_SESSION['totp_setup_secret']);
                $_SESSION['totp_recovery_codes_flash'] = $recoveryCodes;
                $_SESSION['profile_success'] = t('totp_enabled');
            } elseif ($totpAction === 'regenerate_recovery') {
                $me['id'] = (int)($me['id'] ?? $_SESSION['user_id']);
                $secondFactor = bb_verify_second_factor($pdo, $me, $code);
                if (empty($secondFactor['ok'])) {
                    $err = (string)($secondFactor['error'] ?? 'totp_invalid');
                    $_SESSION['profile_error'] = t($err);
                    return redirect(url('edit_profile'));
                }
                $recoveryCodes = Totp::generateRecoveryCodes(8);
                $recoveryHashes = Totp::hashRecoveryCodes($recoveryCodes);
                $pdo->prepare("UPDATE users SET totp_recovery_codes = ? WHERE id = ?")
                    ->execute([json_encode($recoveryHashes), $_SESSION['user_id']]);
                bb_bump_sessions_keep_current($pdo, (int)$_SESSION['user_id']);
                $_SESSION['totp_recovery_codes_flash'] = $recoveryCodes;
                $_SESSION['profile_success'] = t('totp_recovery_codes_regenerated');
            } elseif ($totpAction === 'disable') {
                $me['id'] = (int)($me['id'] ?? $_SESSION['user_id']);
                $secondFactor = bb_verify_second_factor($pdo, $me, $code);
                if (empty($secondFactor['ok'])) {
                    $err = (string)($secondFactor['error'] ?? 'totp_invalid');
                    $_SESSION['profile_error'] = t($err);
                    return redirect(url('edit_profile'));
                }
                $pdo->prepare("UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_last_used_step = NULL, totp_recovery_codes = NULL WHERE id = ?")
                    ->execute([$_SESSION['user_id']]);
                bb_bump_sessions_keep_current($pdo, (int)$_SESSION['user_id']);
                unset($_SESSION['totp_setup_secret'], $_SESSION['totp_recovery_codes_flash']);
                $_SESSION['profile_success'] = t('totp_disabled');
            }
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
                $_SESSION['avatar_upload_error'] = t('avatar_invalid_type');
                return redirect(url('edit_profile'));
            }

            if ($_FILES['avatar']['size'] > $maxSize) {
                $_SESSION['avatar_upload_error'] = t('avatar_too_large');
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
                    $_SESSION['avatar_upload_success'] = t('avatar_uploaded');
                } catch (Exception $e) {
                    $_SESSION['avatar_upload_error'] = t('database_error') . ': ' . $e->getMessage();
                    @unlink($uploadPath);
                }
            } else {
                $_SESSION['avatar_upload_error'] = t('avatar_upload_failed');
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
                    $_SESSION['profile_error'] = t('username_taken');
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

    $totpStmt = $pdo->prepare("SELECT totp_enabled, totp_secret FROM users WHERE id = ?");
    $totpStmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
    $totpRow = $totpStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $totpEnabled = !empty($totpRow['totp_enabled']);
    $totpRecoveryCodesFlash = $_SESSION['totp_recovery_codes_flash'] ?? null;
    unset($_SESSION['totp_recovery_codes_flash']);
    if (!$totpEnabled && !isset($_SERVER['totp_setup_secret'])) {
        if (empty($_SESSION['totp_setup_secret'])) {
            $_SESSION['totp_setup_secret'] = Totp::generateSecret();
        }
    }
    $totpSetupSecret = $_SESSION['totp_setup_secret'] ?? '';
    $totpProvisioningUri = $totpSetupSecret !== ''
        ? Totp::provisioningUri($totpSetupSecret, (string)($_SESSION['username'] ?? ''), (string)($config['site_name'] ?? 'bulletinbored'))
        : '';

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
            $_SESSION['avatar_upload_error'] = t('csrf_invalid');
            return redirect(url('edit_profile'));
        }

        if (!rate_limit('remove_avatar', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            $_SESSION['avatar_upload_error'] = t('too_many_requests');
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
            $_SESSION['avatar_upload_error'] = t('database_error') . ': ' . $e->getMessage();
        }
    }

    return redirect(url('edit_profile'));
}

function handle_forgot_password(string $method): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo; $config = App::getInstance()->config;

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            $error = t('csrf_invalid');
            include __DIR__ . '/../../views/forgot_password.php';
            return true;
        }

        if (!rate_limit('forgot_password', 5, 3600)) {
            $error = t('too_many_requests');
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

            $resetLink = bb_canonical_absolute_url('reset_password', ['token' => $token]);
            if ($resetLink !== null) {
                $subject = t('password_reset_subject');
                $body = '<p>'.t('email_greeting', ['username' => escape($user['username'])]).'</p>
                        <p>'.escape(t('password_reset_intro')).'</p>
                        <p style="text-align:center;"><a class="btn" href="'.$resetLink.'">'.escape(t('reset_password')).'</a></p>
                        <p>'.escape(t('verify_email_copy')).' <br><code>'.$resetLink.'</code></p>
                        <p>'.escape(t('password_reset_expiry')).'</p>
                        <p>'.escape(t('password_reset_ignore')).'</p>';
                queue_email($email, $subject, $body);
            } else {
                error_log('Forgot password: app_url is not configured, reset email not sent');
            }
        }

        $success = t('password_reset_if_exists');
    }

    include __DIR__ . '/../../views/forgot_password.php';
    return true;
}

function handle_reset_password(string $method): \Bulletin\Response|bool
{
    $pdo = App::getInstance()->pdo;

    if ($method === 'POST') {
        if (!csrf_validate_request()) {
            $error = t('csrf_invalid');
            include __DIR__ . '/../../views/reset_password.php';
            return true;
        }

        if (!rate_limit('reset_password', 10, 3600)) {
            $error = t('too_many_attempts');
            include __DIR__ . '/../../views/reset_password.php';
            return true;
        }

        $token = $_POST['token'] ?? '';
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if ($password !== $confirm) {
            $error = t('passwords_do_not_match');
            include __DIR__ . '/../../views/reset_password.php';
            return true;
        }
        $nameErrors = validate_username_length($username);
        if (!empty($nameErrors)) {
            $error = $nameErrors[0] === 'username_too_long'
                ? t('username_too_long', ['max' => BB_USERNAME_MAX_LENGTH])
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
            $error = t('invalid_reset_token');
            include __DIR__ . '/../../views/reset_password.php';
            return true;
        }

        $consumeStmt = $pdo->prepare("UPDATE password_resets SET used = 1 WHERE id = ? AND used = 0");
        $consumeStmt->execute([$validToken['id']]);
        if ($consumeStmt->rowCount() !== 1) {
            $error = t('invalid_reset_token');
            include __DIR__ . '/../../views/reset_password.php';
            return true;
        }

        $pdo->prepare("UPDATE users SET password = ?, session_version = COALESCE(session_version, 0) + 1 WHERE id = ?")
            ->execute([password_hash($password, PASSWORD_DEFAULT), $validToken['user_id']]);

        $userStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $userStmt->execute([$validToken['user_id']]);
        $user = $userStmt->fetch();
        if ($user && !empty($user['email'])) {
            $subject = t('password_reset_done_subject');
            $body = '<p>'.t('email_greeting', ['username' => escape($user['username'])]).'</p>
                    <p>'.escape(t('password_reset_done_body')).'</p>
                    <p>'.escape(t('password_reset_done_warning')).'</p>';
            queue_email($user['email'], $subject, $body);
        }

        return redirect(url('login'));
    }

    if (!isset($_GET['token'])) {
        throw new \Bulletin\NotFoundException('Page not found');
    }

    include __DIR__ . '/../../views/reset_password.php';
    return true;
}
