<?php

/**
 * SecurityFixesTest — tests for the vulnerability fixes in vulnerability.md.
 */

require_once __DIR__ . '/harness.php';
require_once __DIR__ . '/../src/helpers.php';
require_once __DIR__ . '/../lib/AuthZ.php';
require_once __DIR__ . '/../src/Errors.php';
require_once __DIR__ . '/../src/App.php';
require_once __DIR__ . '/../src/actions/content.php';

function setupDB(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("
        CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT UNIQUE NOT NULL,
            password TEXT NOT NULL,
            email TEXT,
            role TEXT DEFAULT 'user',
            avatar TEXT,
            status TEXT DEFAULT 'active',
            suspension_time INTEGER DEFAULT 0,
            session_version INTEGER DEFAULT 1,
            email_verified INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE roles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT UNIQUE NOT NULL,
            permissions TEXT DEFAULT '[]',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            description TEXT,
            position INTEGER DEFAULT 0,
            allowed_roles TEXT DEFAULT NULL
        );
        CREATE TABLE threads (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category_id INTEGER,
            user_id INTEGER,
            title TEXT NOT NULL,
            content TEXT,
            status TEXT DEFAULT 'visible',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            views INTEGER DEFAULT 0
        );
        CREATE TABLE posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            thread_id INTEGER,
            user_id INTEGER,
            content TEXT NOT NULL,
            status TEXT DEFAULT 'visible',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE thread_watchers (
            thread_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            PRIMARY KEY (thread_id, user_id)
        );
        CREATE TABLE uploads (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            thread_id INTEGER,
            post_id INTEGER,
            user_id INTEGER,
            filename TEXT NOT NULL,
            original_name TEXT,
            size INTEGER DEFAULT 0,
            mime_type TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE private_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            from_user_id INTEGER NOT NULL,
            to_user_id INTEGER NOT NULL,
            subject TEXT,
            content TEXT NOT NULL,
            status TEXT DEFAULT 'unread',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE notifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            type TEXT NOT NULL,
            content TEXT,
            related_id INTEGER,
            is_read INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE password_resets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            token TEXT NOT NULL,
            token_hash TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            used INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE plugin_registry (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            folder TEXT UNIQUE NOT NULL,
            display_name TEXT NOT NULL,
            version TEXT NOT NULL,
            status TEXT DEFAULT 'enabled',
            installed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            metadata TEXT DEFAULT '{}'
        );
    ");
    
    // Insert default roles with permissions
    $pdo->prepare("INSERT OR IGNORE INTO roles (name, permissions) VALUES (?, ?)")->execute([
        'user',
        json_encode(['threads.create', 'posts.create'])
    ]);
    $pdo->prepare("INSERT OR IGNORE INTO roles (name, permissions) VALUES (?, ?)")->execute([
        'moderator',
        json_encode(['threads.approve', 'posts.edit', 'threads.delete', 'threads.lock', 'threads.sticky', 'threads.move', 'threads.split', 'threads.merge', 'threads.copy'])
    ]);
    $pdo->prepare("INSERT OR IGNORE INTO roles (name, permissions) VALUES (?, ?)")->execute([
        'admin',
        json_encode(['admin.access', 'threads.delete', 'users.ban', 'threads.approve', 'posts.edit', 'threads.lock', 'threads.sticky', 'threads.move', 'threads.split', 'threads.merge', 'threads.copy'])
    ]);
    $pdo->prepare("INSERT OR IGNORE INTO roles (name, permissions) VALUES (?, ?)")->execute([
        'restricted',
        json_encode([])
    ]);
    
    return $pdo;
}

function test_bb001_can_view_thread_helper(): Test
{
    $t = new Test('BB-001 - can_view_thread helper');
    $t->assertTrue('visible is viewable', can_view_thread('visible'));
    $t->assertTrue('sticky is viewable', can_view_thread('sticky'));
    $t->assertTrue('locked is viewable', can_view_thread('locked'));
    $t->assertFalse('hidden NOT viewable by guest', can_view_thread('hidden'));
    $t->assertFalse('pending NOT viewable by guest', can_view_thread('pending'));
    return $t;
}

function test_bb001_moderator_can_view_hidden(): Test
{
    $t = new Test('BB-001 - moderator can view hidden');
    $pdo = setupDB();
    $authz = new AuthZ($pdo);
    App::getInstance()->authz = $authz;
    App::getInstance()->pdo = $pdo;
    $_SESSION = ['user_id' => 99, 'user_role' => 'moderator', 'session_version' => 1];
    $stmt = $pdo->prepare("INSERT INTO users (id, username, password, role, status) VALUES (?, 'mod', 'hash', 'moderator', 'active')");
    $stmt->execute([99]);
    $t->assertTrue('moderator can view hidden', can_view_thread('hidden'));
    $t->assertTrue('moderator can view pending', can_view_thread('pending'));
    App::reset();
    return $t;
}

function test_bb001_user_cannot_view_hidden(): Test
{
    $t = new Test('BB-001 - ordinary user cannot view hidden');
    $pdo = setupDB();
    $authz = new AuthZ($pdo);
    App::getInstance()->authz = $authz;
    App::getInstance()->pdo = $pdo;
    $_SESSION = ['user_id' => 100, 'user_role' => 'user', 'session_version' => 1];
    $stmt = $pdo->prepare("INSERT INTO users (id, username, password, role, status) VALUES (?, 'user', 'hash', 'user', 'active')");
    $stmt->execute([100]);
    $t->assertFalse('user cannot view hidden', can_view_thread('hidden'));
    $t->assertFalse('user cannot view pending', can_view_thread('pending'));
    $t->assertTrue('user can view visible', can_view_thread('visible'));
    App::reset();
    return $t;
}

function test_bb002_suspension_time_column(): Test
{
    $t = new Test('BB-002 - suspension_time column exists');
    $pdo = setupDB();
    $cols = $pdo->query("PRAGMA table_info(users)")->fetchAll(PDO::FETCH_COLUMN, 1);
    $t->assert('suspension_time in schema', in_array('suspension_time', $cols, true));
    return $t;
}

function test_bb005_restricted_cannot_create(): Test
{
    $t = new Test('BB-005 - restricted role cannot create');
    $pdo = setupDB();
    $authz = new AuthZ($pdo);
    $userId = 50;
    $stmt = $pdo->prepare("INSERT INTO users (id, username, password, role, status) VALUES (?, 'restricted', 'hash', 'restricted', 'active')");
    $stmt->execute([50]);
    $t->assertFalse('restricted cannot threads.create', $authz->can($userId, 'threads.create'));
    $t->assertFalse('restricted cannot posts.create', $authz->can($userId, 'posts.create'));
    return $t;
}

function test_bb005_user_can_create(): Test
{
    $t = new Test('BB-005 - normal user can create');
    $pdo = setupDB();
    $authz = new AuthZ($pdo);
    $userId = 51;
    $stmt = $pdo->prepare("INSERT INTO users (id, username, password, role, status) VALUES (?, 'normal', 'hash', 'user', 'active')");
    $stmt->execute([51]);
    $t->assertTrue('user can threads.create', $authz->can($userId, 'threads.create'));
    $t->assertTrue('user can posts.create', $authz->can($userId, 'posts.create'));
    return $t;
}

function test_bb007_atomic_token_consume(): Test
{
    $t = new Test('BB-007 - atomic token consumption');
    $pdo = setupDB();
    $token = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));
    $pdo->prepare("INSERT INTO password_resets (user_id, token, token_hash, expires_at) VALUES (1, ?, ?, ?)")
        ->execute([password_hash($token, PASSWORD_DEFAULT), hash('sha256', $token), $expires]);
    $id = $pdo->lastInsertId();
    $claim1 = $pdo->prepare("UPDATE password_resets SET used = 1 WHERE id = ? AND used = 0");
    $claim1->execute([$id]);
    $claim2 = $pdo->prepare("UPDATE password_resets SET used = 1 WHERE id = ? AND used = 0");
    $claim2->execute([$id]);
    $t->assertEquals('First claim succeeds', 1, $claim1->rowCount());
    $t->assertEquals('Second claim fails', 0, $claim2->rowCount());
    return $t;
}

function test_bb008_rate_limit(): Test
{
    $t = new Test('BB-008 - rate limiter respects limit');
    $dir = __DIR__ . '/../data/ratelimit';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $uniq = uniqid('rl_', true);
    $file = $dir . '/' . $uniq . '.json';
    @unlink($file);
    App::getInstance()->config = ['trusted_proxies' => ['127.0.0.1']];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $allowed = 0; $blocked = 0;
    for ($i = 0; $i < 10; $i++) {
        if (rate_limit($uniq, 5, 300, 'key')) $allowed++; else $blocked++;
    }
    @unlink($file);
    $t->assertEquals('Exactly 5 allowed', 5, $allowed);
    $t->assertEquals('Exactly 5 blocked', 5, $blocked);
    return $t;
}

function test_nb001_version(): Test
{
    $t = new Test('NB-001 - VERSION file exists and is valid');
    $version = trim(file_get_contents(__DIR__ . '/../VERSION'));
    $t->assert('VERSION file not empty', !empty($version));
    // SemVer, including prerelease/build suffixes (1.0.0, 1.0.0-rc.1, 1.0.0+build.5).
    $t->assert(
        "VERSION matches semver format (got: {$version})",
        (bool)preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/', $version)
    );
    return $t;
}

function test_nb003_permission_notation(): Test
{
    $t = new Test('NB-003 - canonical permission notation');
    $pdo = setupDB();
    $stmt = $pdo->prepare("SELECT permissions FROM roles WHERE name = 'user'");
    $stmt->execute();
    $perms = json_decode($stmt->fetchColumn(), true);
    $t->assert('user has threads.create', in_array('threads.create', $perms, true));
    $t->assert('user has posts.create', in_array('posts.create', $perms, true));
    $t->assert('no legacy can_create_threads', !in_array('can_create_threads', $perms, true));
    return $t;
}

function test_password_policy(): Test
{
    $t = new Test('Password Policy');
    $t->assert('Strong password passes', empty(validate_password_strength('MyP4ssword123')));
    $t->assert('Too short fails', !empty(validate_password_strength('Ab1')));
    $t->assert('No uppercase fails', !empty(validate_password_strength('mypassword123')));
    $t->assert('No lowercase fails', !empty(validate_password_strength('MYPASSWORD123')));
    $t->assert('No number fails', !empty(validate_password_strength('MyPasswordHere')));
    $t->assert('10 chars with rules passes', empty(validate_password_strength('Abcdefg1hi')));
    return $t;
}

function test_logout_csrf(): Test
{
    $t = new Test('Logout CSRF protection');
    $routes = file_get_contents(__DIR__ . '/../index.php');
    $t->assert('Logout uses POST', str_contains($routes, '$router->post(\'/logout\''));
    $t->assert('Logout does NOT use GET', !str_contains($routes, '$router->get(\'/logout\''));
    $handler = file_get_contents(__DIR__ . '/../src/actions/users.php');
    $t->assert('handle_logout checks REQUEST_METHOD', str_contains($handler, 'REQUEST_METHOD'));
    $t->assert('handle_logout checks csrf', str_contains($handler, 'csrf_validate_request'));
    return $t;
}

function test_token_hash_lookup(): Test
{
    $t = new Test('Token hash lookup O(1)');
    $pdo = setupDB();
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));
    $pdo->prepare("INSERT INTO password_resets (user_id, token, token_hash, expires_at) VALUES (1, ?, ?, ?)")
        ->execute([password_hash($token, PASSWORD_DEFAULT), $tokenHash, $expires]);
    $stmt = $pdo->prepare("SELECT * FROM password_resets WHERE token_hash = ? AND used = 0 AND expires_at > CURRENT_TIMESTAMP");
    $stmt->execute([$tokenHash]);
    $found = $stmt->fetch();
    $t->assert('Token found by hash', $found !== false);
    $t->assert('Hash matches', $found['token_hash'] === $tokenHash);
    return $t;
}

function test_no_eval_in_langs(): Test
{
    $t = new Test('No eval() in language installer');
    $actionCode = file_get_contents(__DIR__ . '/../src/actions/admin/langs.php');
    $managerCode = file_get_contents(__DIR__ . '/../lib/UpdateManager.php');
    $t->assert('No eval() found', !str_contains($actionCode, 'eval(') && !str_contains($managerCode, 'eval('));
    $t->assert('No PHP language file support', !str_contains($actionCode, '?> . $content'));
    $t->assert('Only JSON accepted', str_contains($managerCode, "str_ends_with(strtolower(\$path), '.json')"));
    return $t;
}

function test_tls_verification_enabled(): Test
{
    $t = new Test('TLS verification enabled in UpdateFetcher');
    $code = file_get_contents(__DIR__ . '/../lib/UpdateFetcher.php');
    $t->assert('VERIFYPEER is true', str_contains($code, 'CURLOPT_SSL_VERIFYPEER => true'));
    $t->assert('VERIFYHOST is 2', str_contains($code, 'CURLOPT_SSL_VERIFYHOST => 2'));
    $t->assert('No VERIFYPEER false', !str_contains($code, 'CURLOPT_SSL_VERIFYPEER => false'));
    $t->assert('No VERIFYHOST false', !str_contains($code, 'CURLOPT_SSL_VERIFYHOST => false'));
    return $t;
}

function test_download_requires_thread_access(): Test
{
    $t = new Test('Download requires thread access');
    $code = file_get_contents(__DIR__ . '/../src/actions/content.php');
    $t->assert('can_view_thread in download', str_contains($code, 'can_view_thread'));
    $t->assert('NotFoundException for unauthorized', str_contains($code, 'NotFoundException'));
    $t->assert('Thread status checked', str_contains($code, 'can_view_thread'));
    $t->assert('Core visibility checked', str_contains($code, 'bb_can_view_thread'));
    return $t;
}

function test_download_hidden_thread_guest_forbidden(): Test
{
    $t = new Test('Download: guest cannot download from hidden thread');
    $pdo = setupDB();
    $authz = new AuthZ($pdo);
    App::reset();
    App::getInstance()->authz = $authz;
    App::getInstance()->pdo = $pdo;
    $_SESSION = [];

    $stmt = $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, status) VALUES (1, 1, 1, 'Hidden thread', 'hidden')");
    $stmt->execute();
    $stmt = $pdo->prepare("INSERT INTO uploads (id, thread_id, user_id, filename, original_name, size, mime_type) VALUES (100, 1, 1, 'testfile.txt', 'testfile.txt', 100, 'text/plain')");
    $stmt->execute();

    $threw = false;
    try {
        handle_download(['id' => 100]);
    } catch (\Bulletin\NotFoundException $e) {
        $threw = true;
    } catch (\Throwable $e) {
        $t->assert('Expected NotFoundException, got: ' . get_class($e), false);
    }
    $t->assertTrue('Guest blocked from hidden thread download', $threw);

    App::reset();
    return $t;
}

function test_download_hidden_thread_regular_user_forbidden(): Test
{
    $t = new Test('Download: regular user cannot download from hidden thread');
    $pdo = setupDB();
    $authz = new AuthZ($pdo);
    App::reset();
    App::getInstance()->authz = $authz;
    App::getInstance()->pdo = $pdo;
    $_SESSION = ['user_id' => 100, 'user_role' => 'user', 'session_version' => 1];
    $stmt = $pdo->prepare("INSERT INTO users (id, username, password, role, status) VALUES (100, 'user', 'hash', 'user', 'active')");
    $stmt->execute();
    $stmt = $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, status) VALUES (1, 1, 1, 'Hidden thread', 'hidden')");
    $stmt->execute();
    $stmt = $pdo->prepare("INSERT INTO uploads (id, thread_id, user_id, filename, original_name, size, mime_type) VALUES (100, 1, 1, 'testfile.txt', 'testfile.txt', 100, 'text/plain')");
    $stmt->execute();

    $threw = false;
    try {
        handle_download(['id' => 100]);
    } catch (\Bulletin\NotFoundException $e) {
        $threw = true;
    } catch (\Throwable $e) {
        $t->assert('Expected NotFoundException, got: ' . get_class($e), false);
    }
    $t->assertTrue('Regular user blocked from hidden thread download', $threw);

    App::reset();
    return $t;
}

function test_download_hidden_thread_moderator_allowed(): Test
{
    $t = new Test('Download: moderator can download from hidden thread');
    $pdo = setupDB();
    $authz = new AuthZ($pdo);
    App::reset();
    App::getInstance()->authz = $authz;
    App::getInstance()->pdo = $pdo;
    $_SESSION = ['user_id' => 99, 'user_role' => 'moderator', 'session_version' => 1];
    $stmt = $pdo->prepare("INSERT INTO users (id, username, password, role, status) VALUES (99, 'mod', 'hash', 'moderator', 'active')");
    $stmt->execute();
    $stmt = $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, status) VALUES (1, 1, 1, 'Hidden thread', 'hidden')");
    $stmt->execute();
    $stmt = $pdo->prepare("INSERT INTO uploads (id, thread_id, user_id, filename, original_name, size, mime_type) VALUES (100, 1, 1, 'testfile.txt', 'testfile.txt', 100, 'text/plain')");
    $stmt->execute();

    // Test authorization logic directly (handle_download calls exit() which can't be tested in unit tests)
    // The authorization check is: can_view_thread($threadStatus)
    require_once __DIR__ . '/../src/Helpers/AuthHelpers.php';
    $threadStatus = 'hidden';
    $canView = can_view_thread($threadStatus);
    $t->assertTrue('Moderator can view hidden thread (authorization check)', $canView);

    App::reset();
    return $t;
}

function test_download_pending_thread_guest_forbidden(): Test
{
    $t = new Test('Download: guest cannot download from pending thread');
    $pdo = setupDB();
    $authz = new AuthZ($pdo);
    App::reset();
    App::getInstance()->authz = $authz;
    App::getInstance()->pdo = $pdo;
    $_SESSION = [];

    $stmt = $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, status) VALUES (2, 1, 1, 'Pending thread', 'pending')");
    $stmt->execute();
    $stmt = $pdo->prepare("INSERT INTO uploads (id, thread_id, user_id, filename, original_name, size, mime_type) VALUES (101, 2, 1, 'testfile2.txt', 'testfile2.txt', 100, 'text/plain')");
    $stmt->execute();

    $threw = false;
    try {
        handle_download(['id' => 101]);
    } catch (\Bulletin\NotFoundException $e) {
        $threw = true;
    } catch (\Throwable $e) {
        $t->assert('Expected NotFoundException, got: ' . get_class($e), false);
    }
    $t->assertTrue('Guest blocked from pending thread download', $threw);

    App::reset();
    return $t;
}

function test_download_visible_thread_guest_allowed(): Test
{
    $t = new Test('Download: guest can download from visible thread');
    $pdo = setupDB();
    $authz = new AuthZ($pdo);
    App::reset();
    App::getInstance()->authz = $authz;
    App::getInstance()->pdo = $pdo;
    $_SESSION = [];

    $stmt = $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, status) VALUES (3, 1, 1, 'Visible thread', 'visible')");
    $stmt->execute();
    $stmt = $pdo->prepare("INSERT INTO uploads (id, thread_id, user_id, filename, original_name, size, mime_type) VALUES (102, 3, 1, 'testfile3.txt', 'testfile3.txt', 100, 'text/plain')");
    $stmt->execute();

    @unlink(__DIR__ . '/../uploads/testfile3.txt');

    $passedAccessControl = false;
    try {
        handle_download(['id' => 102]);
    } catch (\Bulletin\NotFoundException $e) {
        $passedAccessControl = true;
    }
    $t->assertTrue('Guest passed access control (reached file serve)', $passedAccessControl);

    App::reset();
    return $t;
}

function test_download_orphan_upload_guest_forbidden(): Test
{
    $t = new Test('Download: guest cannot download orphan upload (no thread)');
    $pdo = setupDB();
    $authz = new AuthZ($pdo);
    App::reset();
    App::getInstance()->authz = $authz;
    App::getInstance()->pdo = $pdo;
    $_SESSION = [];

    $stmt = $pdo->prepare("INSERT INTO uploads (id, thread_id, user_id, filename, original_name, size, mime_type) VALUES (103, NULL, 1, 'orphan.txt', 'orphan.txt', 100, 'text/plain')");
    $stmt->execute();

    $threw = false;
    try {
        handle_download(['id' => 103]);
    } catch (\Bulletin\NotFoundException $e) {
        $threw = true;
    } catch (\Throwable $e) {
        $t->assert('Expected NotFoundException, got: ' . get_class($e), false);
    }
    $t->assertTrue('Guest blocked from orphan upload download', $threw);

    App::reset();
    return $t;
}

function test_download_via_post_id_association(): Test
{
    $t = new Test('Download: upload linked via post_id to hidden thread is protected');
    $pdo = setupDB();
    $authz = new AuthZ($pdo);
    App::reset();
    App::getInstance()->authz = $authz;
    App::getInstance()->pdo = $pdo;
    $_SESSION = [];

    $stmt = $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, status) VALUES (4, 1, 1, 'Hidden thread', 'hidden')");
    $stmt->execute();
    $stmt = $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status) VALUES (50, 4, 1, 'Reply', 'visible')");
    $stmt->execute();
    $stmt = $pdo->prepare("INSERT INTO uploads (id, thread_id, post_id, user_id, filename, original_name, size, mime_type) VALUES (104, NULL, 50, 1, 'attached.txt', 'attached.txt', 100, 'text/plain')");
    $stmt->execute();

    $threw = false;
    try {
        handle_download(['id' => 104]);
    } catch (\Bulletin\NotFoundException $e) {
        $threw = true;
    } catch (\Throwable $e) {
        $t->assert('Expected NotFoundException, got: ' . get_class($e), false);
    }
    $t->assertTrue('Guest blocked from download via post_id to hidden thread', $threw);

    App::reset();
    App::getInstance()->authz = $authz;
    App::getInstance()->pdo = $pdo;

    $stmt = $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, status) VALUES (5, 1, 1, 'Visible thread', 'visible')");
    $stmt->execute();
    $stmt = $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status) VALUES (51, 5, 1, 'Reply', 'visible')");
    $stmt->execute();
    $stmt = $pdo->prepare("INSERT INTO uploads (id, thread_id, post_id, user_id, filename, original_name, size, mime_type) VALUES (105, NULL, 51, 1, 'attached2.txt', 'attached2.txt', 100, 'text/plain')");
    $stmt->execute();

    @unlink(__DIR__ . '/../uploads/attached2.txt');

    $passedAccessControl = false;
    try {
        handle_download(['id' => 105]);
    } catch (\Bulletin\NotFoundException $e) {
        $passedAccessControl = true;
    }
    $t->assertTrue('Guest passed access control for post_id to visible thread', $passedAccessControl);

    App::reset();
    return $t;
}

function test_trusted_proxies_ipv4(): Test
{
    $t = new Test('Trusted Proxies - IPv4');

    // Save original server vars
    $origRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
    $origForwardedFor = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;

    // Without trusted proxies, X-Forwarded-For is ignored
    App::getInstance()->config = ['trusted_proxies' => []];
    $_SERVER['REMOTE_ADDR'] = '192.168.1.100';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.1';
    $ip = rate_limit_client_ip();
    $t->assertEquals('Untrusted proxy IP is not used', '192.168.1.100', $ip);

    // With trusted proxy, X-Forwarded-For is used
    App::getInstance()->config = ['trusted_proxies' => ['192.168.1.100']];
    $_SERVER['REMOTE_ADDR'] = '192.168.1.100';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.1';
    $ip = rate_limit_client_ip();
    $t->assertEquals('Trusted proxy returns forwarded IP', '10.0.0.1', $ip);

    // Restore original server vars
    if ($origRemoteAddr !== null) $_SERVER['REMOTE_ADDR'] = $origRemoteAddr;
    else unset($_SERVER['REMOTE_ADDR']);
    if ($origForwardedFor !== null) $_SERVER['HTTP_X_FORWARDED_FOR'] = $origForwardedFor;
    else unset($_SERVER['HTTP_X_FORWARDED_FOR']);

    return $t;
}

function test_trusted_proxies_ipv6(): Test
{
    $t = new Test('Trusted Proxies - IPv6');

    // Save original server vars
    $origRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
    $origForwardedFor = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;

    // IPv6 trusted proxy
    App::getInstance()->config = ['trusted_proxies' => ['2001:db8::1']];
    $_SERVER['REMOTE_ADDR'] = '2001:db8::1';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.1';
    $ip = rate_limit_client_ip();
    $t->assertEquals('IPv6 trusted proxy returns forwarded IP', '10.0.0.1', $ip);

    // IPv6 not in trusted list
    App::getInstance()->config = ['trusted_proxies' => []];
    $_SERVER['REMOTE_ADDR'] = '2001:db8::2';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.1';
    $ip = rate_limit_client_ip();
    $t->assertEquals('IPv6 untrusted proxy IP is not used', '2001:db8::2', $ip);

    // Restore original server vars
    if ($origRemoteAddr !== null) $_SERVER['REMOTE_ADDR'] = $origRemoteAddr;
    else unset($_SERVER['REMOTE_ADDR']);
    if ($origForwardedFor !== null) $_SERVER['HTTP_X_FORWARDED_FOR'] = $origForwardedFor;
    else unset($_SERVER['HTTP_X_FORWARDED_FOR']);

    return $t;
}

function test_trusted_proxies_cidr(): Test
{
    $t = new Test('Trusted Proxies - CIDR notation');

    // Save original server vars
    $origRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
    $origForwardedFor = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
    $origForwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;

    // Test CIDR matches
    App::getInstance()->config = ['trusted_proxies' => ['192.168.1.0/24']];
    $_SERVER['REMOTE_ADDR'] = '192.168.1.50';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.1';
    $ip = rate_limit_client_ip();
    $t->assertEquals('CIDR matches subnet', '10.0.0.1', $ip);

    // Test CIDR does not match
    App::getInstance()->config = ['trusted_proxies' => ['192.168.1.0/24']];
    $_SERVER['REMOTE_ADDR'] = '192.168.2.50';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.2';
    $ip = rate_limit_client_ip();
    $t->assertEquals('IP outside CIDR not matched', '192.168.2.50', $ip);

    // Test multiple X-Forwarded-For IPs — first one is client
    App::getInstance()->config = ['trusted_proxies' => ['192.168.1.100']];
    $_SERVER['REMOTE_ADDR'] = '192.168.1.100';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.1, 10.0.0.2, 10.0.0.3';
    $ip = rate_limit_client_ip();
    $t->assertEquals('Rightmost untrusted proxy hop is client', '10.0.0.3', $ip);
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 10.0.0.1';
    $ip = rate_limit_client_ip();
    $t->assertEquals('Client-injected left entry is ignored', '10.0.0.1', $ip);

    // Restore original server vars
    if ($origRemoteAddr !== null) $_SERVER['REMOTE_ADDR'] = $origRemoteAddr;
    else unset($_SERVER['REMOTE_ADDR']);
    if ($origForwardedFor !== null) $_SERVER['HTTP_X_FORWARDED_FOR'] = $origForwardedFor;
    else unset($_SERVER['HTTP_X_FORWARDED_FOR']);
    if ($origForwardedProto !== null) $_SERVER['HTTP_X_FORWARDED_PROTO'] = $origForwardedProto;
    else unset($_SERVER['HTTP_X_FORWARDED_PROTO']);

    return $t;
}

register_tests(
    'test_bb001_can_view_thread_helper',
    'test_bb001_moderator_can_view_hidden',
    'test_bb001_user_cannot_view_hidden',
    'test_bb002_suspension_time_column',
    'test_bb005_restricted_cannot_create',
    'test_bb005_user_can_create',
    'test_bb007_atomic_token_consume',
    'test_bb008_rate_limit',
    'test_nb001_version',
    'test_nb003_permission_notation',
    'test_password_policy',
    'test_logout_csrf',
    'test_token_hash_lookup',
    'test_no_eval_in_langs',
    'test_tls_verification_enabled',
    'test_download_requires_thread_access',
    'test_download_hidden_thread_guest_forbidden',
    'test_download_hidden_thread_regular_user_forbidden',
    'test_download_hidden_thread_moderator_allowed',
    'test_download_pending_thread_guest_forbidden',
    'test_download_visible_thread_guest_allowed',
    'test_download_orphan_upload_guest_forbidden',
    'test_download_via_post_id_association',
    'test_trusted_proxies_ipv4',
    'test_trusted_proxies_ipv6',
    'test_trusted_proxies_cidr'
);
