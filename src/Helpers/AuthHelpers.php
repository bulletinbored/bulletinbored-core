<?php

require_once __DIR__ . '/../../lib/Totp.php';

/**
 * Authentication and authorization helpers.
 */

/**
 * Invalidate the current session.
 *
 * Session data is cleared before the session is destroyed so that a stale
 * identity cannot be reused and so callers holding $_SESSION in memory see an
 * empty array instead of revoked credentials.
 */
function session_invalidate(): void
{
    $_SESSION = [];
    $GLOBALS['__bb_auth_cache'] = null;
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function is_logged_in(): bool
{
    if (!isset($_SESSION['user_id'])) {
        return false;
    }
    if (!isset($_SESSION['session_version'])) {
        session_invalidate();
        return false;
    }

    $pdo = App::getInstance()->pdo;
    if (!$pdo instanceof PDO) {
        // No database handle: the identity cannot be confirmed, fail closed.
        session_invalidate();
        return false;
    }

    // Memoise the verified identity for the duration of this HTTP request.
    // Session validity is still checked at least once per request; logout,
    // session_version bumps or a new request change the cache key. Tests run
    // many logical requests in one process, so caching is disabled there.
    $cacheable = !(defined('BULLETIN_TEST_MODE') && BULLETIN_TEST_MODE);
    $cacheKey = implode('|', [
        spl_object_id($pdo),
        (string)($_SESSION['user_id'] ?? ''),
        (string)($_SESSION['session_version'] ?? ''),
        (string)session_id(),
    ]);
    if ($cacheable && is_array($GLOBALS['__bb_auth_cache'] ?? null)
        && ($GLOBALS['__bb_auth_cache']['key'] ?? '') === $cacheKey
        && !empty($GLOBALS['__bb_auth_cache']['ok'])) {
        return true;
    }

    try {
        // SELECT * keeps this helper compatible with the minimal user tables
        // used by tests and older schemas; production columns are read with
        // array_key_exists below.
        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (\PDOException $e) {
        // A database error must never be reported as a valid session, but the
        // session is left intact so a transient failure does not log everyone
        // out permanently.
        error_log('is_logged_in: database error: ' . $e->getMessage());
        return false;
    }

    // false means the user row no longer exists (account deleted). That is as
    // invalid as a version mismatch: never keep a session alive for an identity
    // that is gone.
    if ($row === false
        || (array_key_exists('session_version', $row)
            && (int)$row['session_version'] !== (int)$_SESSION['session_version'])
    ) {
        session_invalidate();
        return false;
    }

    // Keep the cached identity in sync with the database. Avatar/profile
    // changes made in another session (or by an administrator) must show up in
    // the navbar and composer immediately.
    if (array_key_exists('username', $row)) {
        $_SESSION['username'] = (string)$row['username'];
    }
    if (array_key_exists('email', $row)) {
        $_SESSION['email'] = (string)($row['email'] ?? '');
    }
    if (array_key_exists('avatar', $row)) {
        $_SESSION['avatar'] = (string)($row['avatar'] ?? '');
    }

    if ($cacheable) {
        $GLOBALS['__bb_auth_cache'] = ['key' => $cacheKey, 'ok' => true];
    }
    return true;
}

/**
 * Session-only role check.
 *
 * The role cached in the session is only trustworthy because changing a user's
 * role or status bumps users.session_version, which invalidates the session on
 * the next is_logged_in() call. Endpoints that skip bootstrap.php (such as
 * api/install.php) must verify the role against the database instead — see
 * AdminAuth::verifySession().
 */
function is_admin() { return ($_SESSION['user_role'] ?? '') === 'admin'; }

/**
 * Require the current session to hold a permission. Fails closed.
 *
 * Used by admin/moderation handlers that are reachable through the generic
 * "admin.access" middleware: panel access must never imply every operation.
 */
function bb_require_permission(string $permission, string $message = 'Not authorized'): void
{
    if (!is_logged_in()) {
        throw new \Bulletin\ForbiddenException($message);
    }
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        throw new \Bulletin\ForbiddenException($message);
    }
    $authz = App::getInstance()->authz;
    if ($authz === null) {
        // AuthZ is always installed by index.php before dispatch. If a
        // bootstrap-less caller reaches here, only the built-in admin role is
        // accepted (it has every permission by definition).
        if (($_SESSION['user_role'] ?? '') === 'admin') {
            return;
        }
        throw new \Bulletin\ForbiddenException($message);
    }
    if (!$authz->can($userId, $permission)) {
        throw new \Bulletin\ForbiddenException($message);
    }
}

/**
 * Specific moderation permissions. A role that defines any of these is
 * authoritative: removing one (for example threads.merge) must not be
 * bypassed by also holding the umbrella moderation.manage permission. A legacy
 * role carrying only moderation.manage still works as a gateway.
 *
 * @return string[]
 */
function bb_moderation_specific_permissions(): array
{
    return [
        'threads.approve', 'threads.delete', 'threads.edit', 'threads.lock',
        'threads.sticky', 'threads.move', 'threads.split', 'threads.merge',
        'threads.copy', 'posts.delete', 'posts.edit',
    ];
}

/**
 * Whether the current user may perform a moderation action.
 */
function bb_moderation_can(string $permission): bool
{
    if (!function_exists('is_logged_in') || !is_logged_in()) {
        return false;
    }
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return false;
    }
    $authz = App::getInstance()->authz;
    if ($authz === null) {
        return ($_SESSION['user_role'] ?? '') === 'admin';
    }
    if ($authz->can($userId, $permission)) {
        return true;
    }
    foreach (bb_moderation_specific_permissions() as $specificPermission) {
        if ($authz->can($userId, $specificPermission)) {
            return false;
        }
    }
    return $authz->can($userId, 'moderation.manage');
}

/**
 * Whether the current user can perform a specific moderation action by
 * capability key (approve, lock, sticky, move, copy, merge, split, delete).
 *
 * @return array<string, bool>
 */
function bb_moderation_caps(): array
{
    $map = [
        'approve' => 'threads.approve',
        'lock' => 'threads.lock',
        'sticky' => 'threads.sticky',
        'move' => 'threads.move',
        'copy' => 'threads.copy',
        'merge' => 'threads.merge',
        'split' => 'threads.split',
        'delete' => 'threads.delete',
    ];
    $caps = [];
    foreach ($map as $key => $permission) {
        $caps[$key] = bb_moderation_can($permission);
    }
    return $caps;
}

/**
 * True when a role has a moderation permission (specific or the umbrella one).
 */
function bb_can_moderate_categories(int $userId): bool
{
    $authz = App::getInstance()->authz;
    if ($userId <= 0 || $authz === null) {
        return false;
    }
    foreach (array_merge(['moderation.manage'], bb_moderation_specific_permissions()) as $perm) {
        if ($authz->can($userId, $perm)) {
            return true;
        }
    }
    return false;
}

/**
 * Centralized category posting check used for both new threads and replies.
 */
function can_post_in_category(PDO $pdo, int $categoryId, int $userId): bool
{
    $stmt = $pdo->prepare("SELECT allowed_roles FROM categories WHERE id = ?");
    $stmt->execute([$categoryId]);
    $allowedRoles = $stmt->fetchColumn();
    if ($allowedRoles === false || $allowedRoles === null || $allowedRoles === '' || $allowedRoles === 'all') {
        return true;
    }
    $authz = App::getInstance()->authz;
    if ($authz !== null && ($authz->can($userId, 'admin.access') || $authz->hasRole($userId, 'admin'))) {
        return true;
    }
    if ($allowedRoles === 'admin') {
        return $authz !== null && $authz->hasRole($userId, 'admin');
    }
    if ($allowedRoles === 'moderator') {
        return $authz !== null && ($authz->hasRole($userId, 'moderator') || bb_can_moderate_categories($userId));
    }
    $allowed = json_decode((string)$allowedRoles, true);
    if (is_array($allowed)) {
        return $authz !== null && in_array($authz->getUserRole($userId), $allowed, true);
    }
    return false;
}

/**
 * Maximum stored username length.
 *
 * Indexed string columns are VARCHAR(191) on MySQL so their utf8mb4 index fits
 * the 767/1000-byte key limits of older servers; allowing longer usernames
 * would fail with "Data too long for column 'username'" on those installs.
 */
const BB_USERNAME_MAX_LENGTH = 191;

/**
 * @return string[] error keys, empty when the username is acceptable
 */
function validate_username_length(string $username): array
{
    // mbstring is optional on minimal PHP builds: fall back to byte length so
    // the check never turns into a fatal error.
    $length = function_exists('mb_strlen') ? mb_strlen($username) : strlen($username);
    if ($length > BB_USERNAME_MAX_LENGTH) {
        return ['username_too_long'];
    }
    return [];
}

function validate_password_strength(string $password): array
{
    $errors = [];
    if (strlen($password) < 10) {
        $errors[] = 'password_too_short';
    }
    if (!preg_match('/[a-z]/', $password)) {
        $errors[] = 'password_no_lowercase';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        $errors[] = 'password_no_uppercase';
    }
    if (!preg_match('/[0-9]/', $password)) {
        $errors[] = 'password_no_number';
    }
    return $errors;
}

function can_view_thread(string $threadStatus): bool
{
    if (in_array($threadStatus, ['visible', 'sticky', 'locked'], true)) {
        return true;
    }
    if (!is_logged_in()) {
        return false;
    }
    $authz = App::getInstance()->authz;
    if (isset($authz) && $authz->can((int)($_SESSION['user_id'] ?? 0), 'threads.approve')) {
        return true;
    }
    return false;
}

function is_banned() { return ($_SESSION['user_status'] ?? '') === 'banned'; }

function is_suspended()
{
    $status = $_SESSION['user_status'] ?? '';
    $suspensionTime = $_SESSION['user_suspension_time'] ?? 0;
    if ($status !== 'suspended') return false;
    if ($suspensionTime > 0 && time() >= $suspensionTime) return false;
    return true;
}


/**
 * Plugin recovery ("safe") mode: boot the admin panel without loading any
 * plugin. Triggered by data/.safe_mode, config safe_mode, or ?safemode=1 from
 * a verified logged-in administrator.
 */
function bb_plugin_safe_mode_enabled(?PDO $pdo = null): bool
{
    if (is_file(__DIR__ . '/../../data/.safe_mode')) {
        return true;
    }
    $app = App::getInstance();
    if (!empty($app->config['safe_mode'])) {
        return true;
    }
    if (($_GET['safemode'] ?? '') === '1' && is_logged_in()) {
        $pdo = $pdo ?? $app->pdo;
        if ($pdo instanceof PDO) {
            try {
                $stmt = $pdo->prepare("SELECT role, status FROM users WHERE id = ?");
                $stmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($row) && ($row['role'] ?? '') === 'admin' && ($row['status'] ?? 'active') === 'active') {
                    return true;
                }
            } catch (\Throwable $e) {
                return false;
            }
        }
    }
    return false;
}


/**
 * Whether the threads table has the independent moderation flag columns.
 * Cached per connection; legacy/minimal schemas fall back to the status column.
 */
function bb_thread_flags_supported(PDO $pdo): bool
{
    static $cache = [];
    $key = spl_object_id($pdo);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'threads' AND COLUMN_NAME IN ('is_sticky','is_locked')");
            $stmt->execute();
            $cache[$key] = (int)$stmt->fetchColumn() === 2;
        } else {
            $stmt = $pdo->query("PRAGMA table_info(threads)");
            $cols = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $cols[(string)($row['name'] ?? '')] = true;
            }
            $cache[$key] = isset($cols['is_sticky'], $cols['is_locked']);
        }
    } catch (\Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function bb_thread_is_locked(array $thread): bool
{
    return (int)($thread['is_locked'] ?? 0) === 1 || (($thread['status'] ?? '') === 'locked');
}

function bb_thread_is_sticky(array $thread): bool
{
    return (int)($thread['is_sticky'] ?? 0) === 1 || (($thread['status'] ?? '') === 'sticky');
}

/**
 * Update independent sticky/locked flags (and keep legacy status in sync).
 * Hidden/pending visibility is never overwritten by lock/sticky changes.
 */
function bb_update_thread_flags(PDO $pdo, int $threadId, ?bool $locked = null, ?bool $sticky = null): void
{
    if ($threadId <= 0) {
        return;
    }
    $stmt = $pdo->prepare("SELECT status FROM threads WHERE id = ?");
    $stmt->execute([$threadId]);
    $status = (string)($stmt->fetchColumn() ?: 'visible');
    $restricted = in_array($status, ['hidden', 'pending'], true);

    if (bb_thread_flags_supported($pdo)) {
        $flagStmt = $pdo->prepare("SELECT is_locked, is_sticky FROM threads WHERE id = ?");
        $flagStmt->execute([$threadId]);
        $row = $flagStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $isLocked = $locked !== null ? $locked : ((int)($row['is_locked'] ?? 0) === 1 || $status === 'locked');
        $isSticky = $sticky !== null ? $sticky : ((int)($row['is_sticky'] ?? 0) === 1 || $status === 'sticky');
        if ($restricted) {
            $newStatus = $status;
        } elseif ($isLocked) {
            $newStatus = 'locked';
        } elseif ($isSticky) {
            $newStatus = 'sticky';
        } else {
            $newStatus = 'visible';
        }
        $pdo->prepare("UPDATE threads SET is_locked = ?, is_sticky = ?, status = ? WHERE id = ?")
            ->execute([$isLocked ? 1 : 0, $isSticky ? 1 : 0, $newStatus, $threadId]);
        return;
    }

    $isLocked = $locked !== null ? $locked : ($status === 'locked');
    $isSticky = $sticky !== null ? $sticky : ($status === 'sticky');
    if ($restricted) {
        return;
    }
    $newStatus = $isLocked ? 'locked' : ($isSticky ? 'sticky' : 'visible');
    $pdo->prepare("UPDATE threads SET status = ? WHERE id = ?")->execute([$newStatus, $threadId]);
}

/**
 * Change the visibility status (visible/hidden/pending/...) while preserving
 * independent sticky/locked flags.
 */
function bb_set_thread_status(PDO $pdo, int $threadId, string $status): void
{
    if (bb_thread_flags_supported($pdo)) {
        $stmt = $pdo->prepare("SELECT is_locked, is_sticky FROM threads WHERE id = ?");
        $stmt->execute([$threadId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $isLocked = (int)($row['is_locked'] ?? 0) === 1;
        $isSticky = (int)($row['is_sticky'] ?? 0) === 1;
        if ($status === 'visible') {
            if ($isLocked) {
                $status = 'locked';
            } elseif ($isSticky) {
                $status = 'sticky';
            }
        }
    }
    $pdo->prepare("UPDATE threads SET status = ? WHERE id = ?")->execute([$status, $threadId]);
}


/**
 * Whether the current user may enter the admin area (role admin or the
 * explicit admin.access permission). Used to render admin navigation links.
 */
function can_access_admin(): bool
{
    if (is_admin()) {
        return true;
    }
    if (!is_logged_in()) {
        return false;
    }
    $authz = App::getInstance()->authz;
    $userId = (int)($_SESSION['user_id'] ?? 0);
    return $userId > 0 && $authz !== null && $authz->can($userId, 'admin.access');
}


/**
 * Verify a second factor for a user (current TOTP code with replay protection,
 * or a one-time recovery code which is consumed atomically).
 *
 * @return array{ok:bool,error?:string,method?:string,step?:int}
 */
function bb_verify_second_factor(PDO $pdo, array $user, string $code): array
{
    $userId = (int)($user['id'] ?? 0);
    $secret = (string)($user['totp_secret'] ?? '');
    if ($userId <= 0 || empty($user['totp_enabled']) || $secret === '') {
        return ['ok' => false, 'error' => 'totp_configuration_error'];
    }
    $code = trim($code);
    if ($code === '') {
        return ['ok' => false, 'error' => 'totp_required'];
    }
    if (preg_match('/^\d{6}$/', $code)) {
        $step = Totp::verifyCode($secret, $code);
        if ($step !== null) {
            $last = (int)($user['totp_last_used_step'] ?? 0);
            if ($last >= $step) {
                return ['ok' => false, 'error' => 'totp_replayed'];
            }
            try {
                $upd = $pdo->prepare("UPDATE users SET totp_last_used_step = ? WHERE id = ? AND (totp_last_used_step IS NULL OR totp_last_used_step < ?)");
                $upd->execute([$step, $userId, $step]);
                if ($upd->rowCount() !== 1) {
                    return ['ok' => false, 'error' => 'totp_replayed'];
                }
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => 'totp_configuration_error'];
            }
            return ['ok' => true, 'method' => 'totp', 'step' => $step];
        }
    }

    // One-time recovery code fallback.
    $storedJson = (string)($user['totp_recovery_codes'] ?? '');
    $hashes = $storedJson !== '' ? json_decode($storedJson, true) : null;
    if (!is_array($hashes) || $hashes === []) {
        return ['ok' => false, 'error' => 'totp_invalid'];
    }
    $normalized = Totp::normalizeRecoveryCode($code);
    if ($normalized === '') {
        return ['ok' => false, 'error' => 'totp_invalid'];
    }
    $candidateHash = hash('sha256', $normalized);
    $matchedIndex = null;
    foreach ($hashes as $index => $hash) {
        if (!is_string($hash) || $hash === '') {
            continue;
        }
        if (str_starts_with($hash, '$')) {
            if (password_verify($normalized, $hash)) {
                $matchedIndex = $index;
                break;
            }
        } elseif (hash_equals($hash, $candidateHash)) {
            $matchedIndex = $index;
            break;
        }
    }
    if ($matchedIndex === null) {
        return ['ok' => false, 'error' => 'totp_invalid'];
    }
    $remaining = $hashes;
    unset($remaining[$matchedIndex]);
    $newJson = json_encode(array_values($remaining));
    try {
        $upd = $pdo->prepare("UPDATE users SET totp_recovery_codes = ? WHERE id = ? AND totp_recovery_codes = ?");
        $upd->execute([$newJson, $userId, $storedJson]);
        if ($upd->rowCount() !== 1) {
            return ['ok' => false, 'error' => 'totp_invalid'];
        }
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => 'totp_configuration_error'];
    }
    return ['ok' => true, 'method' => 'recovery'];
}

/**
 * Increment session_version for a user and synchronise the current session
 * so enabling/disabling security settings signs out other devices.
 */
function bb_bump_sessions_keep_current(PDO $pdo, int $userId): void
{
    $pdo->prepare("UPDATE users SET session_version = COALESCE(session_version, 0) + 1 WHERE id = ?")->execute([$userId]);
    $stmt = $pdo->prepare("SELECT session_version FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $_SESSION['session_version'] = (int)$stmt->fetchColumn();
    $GLOBALS['__bb_auth_cache'] = null;
}


/**
 * Whether the current session holds a permission (fails closed).
 */
function bb_user_can(string $permission): bool
{
    if (!is_logged_in()) {
        return false;
    }
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return false;
    }
    $authz = App::getInstance()->authz;
    if ($authz === null) {
        return ($_SESSION['user_role'] ?? '') === 'admin';
    }
    return $authz->can($userId, $permission);
}
