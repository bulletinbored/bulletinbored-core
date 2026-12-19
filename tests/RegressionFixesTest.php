<?php

/**
 * Regression tests for the 1.2.5 integrity, privacy, moderation and update
 * fixes. They exercise the real schema (installer + migrations) and the real
 * request handlers.
 */

require_once __DIR__ . '/harness.php';
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/helpers.php';
require_once __DIR__ . '/../src/Security.php';
require_once __DIR__ . '/../src/Errors.php';
require_once __DIR__ . '/../lib/AuthZ.php';
require_once __DIR__ . '/../lib/Installer.php';
require_once __DIR__ . '/../lib/Migrator.php';
require_once __DIR__ . '/../lib/ConfigManager.php';
require_once __DIR__ . '/../src/actions/admin/moderation.php';
require_once __DIR__ . '/../src/actions/users.php';
require_once __DIR__ . '/../lib/DatabaseBackup.php';
require_once __DIR__ . '/../src/actions/admin/users.php';
require_once __DIR__ . '/../lib/DefaultRoles.php';
require_once __DIR__ . '/../lib/Totp.php';
require_once __DIR__ . '/../lib/CatalogResolver.php';
require_once __DIR__ . '/../src/actions/posts-thread.php';
require_once __DIR__ . '/../src/actions/posts.php';
require_once __DIR__ . '/../lib/PluginManager.php';
require_once __DIR__ . '/../lib/ThemeManager.php';
require_once __DIR__ . '/../lib/UpdateFetcher.php';
require_once __DIR__ . '/../lib/UpdateBackup.php';
require_once __DIR__ . '/../lib/UpdateManager.php';

function regression_db(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');
    bb_install_schema($pdo, 'sqlite', 'seed_admin', 'SeedPassword123!', 'seed@example.test');
    (new Migrator($pdo, []))->migrate();

    $pdo->exec('PRAGMA foreign_keys = OFF');
    foreach (['uploads', 'posts', 'thread_watchers', 'notifications', 'private_messages', 'email_verifications', 'password_resets', 'email_queue', 'threads', 'categories', 'users'] as $table) {
        try { $pdo->exec("DELETE FROM {$table}"); } catch (Throwable $e) {}
    }
    $pdo->exec('PRAGMA foreign_keys = ON');

    $app = App::getInstance();
    $app->pdo = $pdo;
    $app->config = [
        'email_notifications' => false,
        'base_url' => 'https://forum.example.test',
        'app_url' => 'https://forum.example.test',
        'site_name' => 'Test',
    ];
    $app->authz = null;
    $_SESSION = [];
    $_POST = [];
    $_GET = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    return $pdo;
}

function regression_user(PDO $pdo, string $username, string $role = 'user', string $profileVisibility = 'public'): int
{
    $pdo->prepare("INSERT INTO users (username, password, email, role, status, email_verified, profile_visibility) VALUES (?, '', ?, ?, 'active', 1, ?)")
        ->execute([$username, $username . '@example.test', $role, $profileVisibility]);
    return (int)$pdo->lastInsertId();
}

function regression_admin_session(PDO $pdo): int
{
    $id = regression_user($pdo, 'admin_' . bin2hex(random_bytes(3)), 'admin');
    $_SESSION = [
        'user_id' => $id,
        'user_role' => 'admin',
        'session_version' => 1,
        'csrf_token' => 'regression-csrf',
    ];
    return $id;
}

function regression_post_token(string $token = 'regression-csrf'): void
{
    $_SESSION['csrf_token'] = $token;
    $_POST['csrf_token'] = $token;
    $_SERVER['REQUEST_METHOD'] = 'POST';
}

function regression_cleanup_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

function test_regression_split_preserves_source_ids_and_visibility(): Test
{
    $t = new Test('Regression - split preserves source, IDs, nesting and visibility');
    $pdo = regression_db();
    regression_admin_session($pdo);
    $author = regression_user($pdo, 'author', 'user');
    $pdo->exec("INSERT INTO categories (id, name) VALUES (1, 'General')");
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (1, 1, ?, 'Source title', 'Source opening body', 'visible', 'private')")
        ->execute([$author]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status, parent_id) VALUES (1, 1, ?, 'first reply', 'visible', NULL)")->execute([$author]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status, parent_id) VALUES (2, 1, ?, 'second reply', 'visible', 1)")->execute([$author]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status, parent_id) VALUES (3, 1, ?, 'third reply', 'visible', 2)")->execute([$author]);
    $pdo->prepare("INSERT INTO uploads (thread_id, post_id, user_id, filename, original_name, size, mime_type) VALUES (1, 2, ?, 'a.bin', 'a.bin', 1, 'application/octet-stream')")->execute([$author]);

    regression_post_token();
    $_POST = array_merge($_POST, [
        'thread_id' => 1,
        'post_ids' => '1,2,3',
        'new_title' => 'Split thread',
    ]);
    handle_split_thread_post();

    $source = $pdo->query("SELECT * FROM threads WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $t->assert('Source thread is not deleted', $source !== false);
    $t->assertEquals('Source opening content intact', 'Source opening body', $source['content'] ?? null);

    $newThread = $pdo->query("SELECT * FROM threads WHERE title = 'Split thread'")->fetch(PDO::FETCH_ASSOC);
    $t->assert('New thread created', $newThread !== false);
    $newId = (int)($newThread['id'] ?? 0);
    $t->assertEquals('New thread inherits visibility', 'private', $newThread['visibility'] ?? null);
    $t->assertEquals('First selected post became the opening content', 'first reply', $newThread['content'] ?? null);
    $t->assertEquals('First selected post removed from posts', 0, (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE id = 1")->fetchColumn());

    $second = $pdo->query("SELECT * FROM posts WHERE id = 2")->fetch(PDO::FETCH_ASSOC);
    $t->assert('Second post ID preserved', $second !== false);
    $t->assertEquals('Second post moved to new thread', $newId, (int)$second['thread_id']);
    $t->assert('Second post parent (opening) becomes NULL', $second['parent_id'] === null);
    $third = $pdo->query("SELECT * FROM posts WHERE id = 3")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Third post keeps its parent link', 2, (int)$third['parent_id']);
    $upload = $pdo->query("SELECT * FROM uploads WHERE filename = 'a.bin'")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Attachment moved with its post', $newId, (int)$upload['thread_id']);
    $t->assertEquals('Attachment still linked to its post', 2, (int)$upload['post_id']);

    App::reset();
    return $t;
}

function test_regression_merge_transfers_opening_watchers_and_attachments(): Test
{
    $t = new Test('Regression - merge transfers opening post, IDs, watchers and attachments');
    $pdo = regression_db();
    regression_admin_session($pdo);
    $author = regression_user($pdo, 'author');
    $watcher = regression_user($pdo, 'watcher');
    $pdo->exec("INSERT INTO categories (id, name) VALUES (1, 'General')");
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (1, 1, ?, 'Source', 'Source body', 'visible', 'public')")->execute([$author]);
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (2, 1, ?, 'Target', 'Target body', 'visible', 'public')")->execute([$author]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status) VALUES (10, 1, ?, 'source reply', 'visible')")->execute([$author]);
    $pdo->prepare("INSERT INTO uploads (thread_id, post_id, user_id, filename, original_name, size, mime_type) VALUES (1, NULL, ?, 'op.bin', 'op.bin', 1, 'x/y')")->execute([$author]);
    $pdo->prepare("INSERT INTO thread_watchers (thread_id, user_id) VALUES (1, ?)")->execute([$watcher]);
    $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, link) VALUES (?, 'reply', 't', 'm', 'https://forum.example.test/thread/1-source')")->execute([$watcher]);

    regression_post_token();
    $_POST = array_merge($_POST, ['thread_id' => 1, 'target_thread_id' => 2]);
    handle_merge_thread_post();

    $t->assertFalse('Source thread removed after merge', $pdo->query("SELECT id FROM threads WHERE id = 1")->fetchColumn() !== false);
    $opening = $pdo->query("SELECT * FROM posts WHERE thread_id = 2 AND content LIKE '%Source body%'")->fetch(PDO::FETCH_ASSOC);
    $t->assert('Source opening became a reply in target', $opening !== false);
    $t->assert('Source title preserved in merged reply', str_contains((string)($opening['content'] ?? ''), 'Source'));
    $moved = $pdo->query("SELECT * FROM posts WHERE id = 10")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Reply ID preserved and moved to target', 2, (int)$moved['thread_id']);
    $upload = $pdo->query("SELECT * FROM uploads WHERE filename = 'op.bin'")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Opening attachment moved to target', 2, (int)$upload['thread_id']);
    $t->assertEquals('Opening attachment attached to new reply post', (int)$opening['id'], (int)$upload['post_id']);
    $t->assert('Watcher transferred', (int)$pdo->query("SELECT COUNT(*) FROM thread_watchers WHERE thread_id = 2 AND user_id = {$watcher}")->fetchColumn() === 1);
    $link = (string)$pdo->query("SELECT link FROM notifications WHERE user_id = {$watcher}")->fetchColumn();
    $t->assert('Notification link updated to target thread', str_contains($link, '/thread/2'));

    // Merging private source into public target is refused.
    $pdo->exec("UPDATE threads SET visibility = 'public' WHERE id = 2");
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (3, 1, ?, 'Private source', 'Secret', 'visible', 'private')")->execute([$author]);
    regression_post_token();
    $_POST = array_merge($_POST, ['thread_id' => 3, 'target_thread_id' => 2]);
    $threw = false;
    try {
        handle_merge_thread_post();
    } catch (\Bulletin\ValidationException $e) {
        $threw = true;
    }
    $t->assertTrue('Merge that widens visibility is rejected', $threw);
    $t->assert('Private source still exists', $pdo->query("SELECT id FROM threads WHERE id = 3")->fetchColumn() !== false);

    App::reset();
    return $t;
}

function test_regression_copy_and_move_preserve_visibility_and_attachments(): Test
{
    $t = new Test('Regression - copy/move preserve effective visibility and attachments');
    $pdo = regression_db();
    regression_admin_session($pdo);
    $author = regression_user($pdo, 'private_author', 'user', 'private');
    $pdo->exec("INSERT INTO categories (id, name) VALUES (1, 'General')");
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (1, NULL, ?, 'Social', 'Body', 'visible', 'public')")->execute([$author]);
    $srcName = 'regtest_' . bin2hex(random_bytes(4)) . '.bin';
    $srcDir = __DIR__ . '/../uploads/private';
    if (!is_dir($srcDir)) { @mkdir($srcDir, 0755, true); }
    file_put_contents($srcDir . '/' . $srcName, 'payload');
    $pdo->prepare("INSERT INTO uploads (thread_id, post_id, user_id, filename, original_name, size, mime_type) VALUES (1, NULL, ?, ?, 'x.bin', 7, 'application/octet-stream')")->execute([$author, $srcName]);

    // Move social post (author profile private) into classic category.
    regression_post_token();
    $_POST = array_merge($_POST, ['id' => 1, 'do' => 'move', 'category_id' => 1]);
    handle_frontend_moderate_post();
    $moved = $pdo->query("SELECT * FROM threads WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Thread moved to category', 1, (int)$moved['category_id']);
    $t->assertEquals('Move cannot broaden visibility beyond profile privacy', 'private', $moved['visibility']);

    // Copy keeps private visibility and duplicates the attachment file.
    regression_post_token();
    $_POST = array_merge($_POST, ['id' => 1, 'do' => 'copy', 'category_id' => 1]);
    handle_frontend_moderate_post();
    $copy = $pdo->query("SELECT * FROM threads WHERE id != 1 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assert('Copied thread created', $copy !== false);
    $t->assertEquals('Copy inherits effective visibility', 'private', $copy['visibility'] ?? null);
    $copyUpload = $pdo->query("SELECT * FROM uploads WHERE thread_id = " . (int)$copy['id'])->fetch(PDO::FETCH_ASSOC);
    $t->assert('Attachment copied to new thread', $copyUpload !== false);
    $t->assert('Copied attachment has a distinct filename', ($copyUpload['filename'] ?? '') !== $srcName);
    $t->assert('Copied attachment file exists', is_file($srcDir . '/' . basename((string)$copyUpload['filename'])));
    @unlink($srcDir . '/' . $srcName);
    @unlink($srcDir . '/' . basename((string)$copyUpload['filename']));

    App::reset();
    return $t;
}

function test_regression_notifications_do_not_leak_private_threads(): Test
{
    $t = new Test('Regression - notifications skip users who cannot see the thread');
    $pdo = regression_db();
    $author = regression_user($pdo, 'private_author');
    $stranger = regression_user($pdo, 'stranger');
    $pdo->exec("INSERT INTO categories (id, name) VALUES (1, 'General')");
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (1, 1, ?, 'Secret', 'Secret body', 'visible', 'private')")->execute([$author]);
    $pdo->prepare("INSERT INTO thread_watchers (thread_id, user_id) VALUES (1, ?)")->execute([$stranger]);
    $thread = $pdo->query("SELECT * FROM threads WHERE id = 1")->fetch(PDO::FETCH_ASSOC);

    notify_thread_reply($thread, $author, 'new reply');
    $count = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$stranger}")->fetchColumn();
    $t->assertEquals('Watcher without access receives no notification', 0, $count);

    $mentioned = notify_mentioned_users($pdo, 'hello @stranger', 1, 'Secret', 'private_author', $author);
    $t->assertEquals('Mention without access is skipped', 0, $mentioned);
    $t->assertEquals('No mention notification stored', 0, (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$stranger}")->fetchColumn());

    App::reset();
    return $t;
}

function test_regression_thread_flags_can_combine_sticky_and_locked(): Test
{
    $t = new Test('Regression - sticky and locked are independent');
    $pdo = regression_db();
    regression_admin_session($pdo);
    $author = regression_user($pdo, 'author');
    $pdo->exec("INSERT INTO categories (id, name) VALUES (1, 'General')");
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status) VALUES (1, 1, ?, 'Thread', 'Body', 'visible')")->execute([$author]);

    regression_post_token();
    $_POST = array_merge($_POST, ['id' => 1, 'do' => 'sticky']);
    handle_frontend_moderate_post();
    regression_post_token();
    $_POST = array_merge($_POST, ['id' => 1, 'do' => 'lock']);
    handle_frontend_moderate_post();

    $row = $pdo->query("SELECT * FROM threads WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('is_sticky set', 1, (int)$row['is_sticky']);
    $t->assertEquals('is_locked set', 1, (int)$row['is_locked']);
    $t->assertTrue('Helper reports both flags', bb_thread_is_locked($row) && bb_thread_is_sticky($row));

    regression_post_token();
    $_POST = array_merge($_POST, ['id' => 1, 'do' => 'unlock']);
    handle_frontend_moderate_post();
    $row = $pdo->query("SELECT * FROM threads WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertFalse('Unlock clears lock only', bb_thread_is_locked($row));
    $t->assertTrue('Sticky remains set after unlock', bb_thread_is_sticky($row));

    App::reset();
    return $t;
}

function test_regression_sqlite_fk_rebuild_migration_repairs_legacy_schema(): Test
{
    $t = new Test('Regression - SQLite FK rebuild migration');
    require_once __DIR__ . '/../migrations/20261219_enforce_sqlite_foreign_keys.php';
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT)");
    $pdo->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)");
    $pdo->exec("CREATE TABLE threads (id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER, user_id INTEGER, title TEXT, content TEXT, status TEXT DEFAULT 'visible', plugin_col TEXT)");
    $pdo->exec("CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, thread_id INTEGER, user_id INTEGER, content TEXT, status TEXT DEFAULT 'visible')");
    $pdo->exec("CREATE TABLE uploads (id INTEGER PRIMARY KEY AUTOINCREMENT, thread_id INTEGER, post_id INTEGER, user_id INTEGER, filename TEXT)");
    $pdo->exec("CREATE INDEX idx_posts_thread ON posts(thread_id)");

    $pdo->exec("INSERT INTO users (id, username) VALUES (1, 'u')");
    $pdo->exec("INSERT INTO categories (id, name) VALUES (1, 'General')");
    $pdo->exec("INSERT INTO threads (id, category_id, user_id, title, plugin_col) VALUES (1, 1, 1, 'valid', 'keepme')");
    $pdo->exec("INSERT INTO threads (id, category_id, user_id, title) VALUES (2, 999, 1, 'orphan category')");
    $pdo->exec("INSERT INTO posts (id, thread_id, user_id, content) VALUES (1, 1, 1, 'valid')");
    $pdo->exec("INSERT INTO posts (id, thread_id, user_id, content) VALUES (2, 999, 1, 'orphan')");
    $pdo->exec("INSERT INTO uploads (id, thread_id, post_id, user_id, filename) VALUES (1, 1, 1, 1, 'ok.bin')");
    $pdo->exec("INSERT INTO uploads (id, thread_id, post_id, user_id, filename) VALUES (2, 1, 999, 1, 'orphan.bin')");

    (new EnforceSqliteForeignKeys())->up($pdo);

    $postsFk = $pdo->query('PRAGMA foreign_key_list(posts)')->fetchAll(PDO::FETCH_ASSOC);
    $t->assert('Posts FK added', count($postsFk) >= 2);
    $threadsFk = $pdo->query('PRAGMA foreign_key_list(threads)')->fetchAll(PDO::FETCH_ASSOC);
    $t->assert('Threads FK added', count($threadsFk) >= 2);
    $t->assertEquals('Orphan post removed', 1, (int)$pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());
    $t->assertEquals('Orphan upload removed', 1, (int)$pdo->query('SELECT COUNT(*) FROM uploads')->fetchColumn());
    $orphanThread = $pdo->query('SELECT category_id, plugin_col FROM threads WHERE id = 2')->fetch(PDO::FETCH_ASSOC);
    $t->assert('Orphan category nulled', $orphanThread !== false && $orphanThread['category_id'] === null);
    $t->assertEquals('Extra/plugin column preserved', 'keepme', $pdo->query('SELECT plugin_col FROM threads WHERE id = 1')->fetchColumn());
    $t->assert('Index recreated', (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='index' AND name='idx_posts_thread'")->fetchColumn());
    $t->assertEquals('foreign_key_check clean', [], $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC));
    $pdo->exec('DELETE FROM threads WHERE id = 1');
    $t->assertEquals('FK cascade active after rebuild', 0, (int)$pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());

    return $t;
}

class RegressionCoreFetcher extends UpdateFetcher
{
    public string $zip = '';
    public string $sha = '';

    public function __construct()
    {
        parent::__construct(sys_get_temp_dir() . '/bb_reg_cache_' . uniqid('', true));
    }

    public function httpGet(string $url, int $timeout = 10, ?string $token = null): ?string
    {
        if (str_ends_with($url, '.sha256')) {
            return $this->sha;
        }
        if (str_ends_with($url, 'bulletinbored-core.zip')) {
            return $this->zip;
        }
        return null;
    }
}

function test_regression_core_update_requires_matching_checksum(): Test
{
    $t = new Test('Regression - core update verifies release SHA-256');
    $root = sys_get_temp_dir() . '/bb_reg_update_' . uniqid('', true);
    @mkdir($root . '/data', 0755, true);
    file_put_contents($root . '/VERSION', '0.9.0');
    file_put_contents($root . '/index.php', "<?php // old\n");
    file_put_contents($root . '/config.json', json_encode(['version' => '0.9.0', 'db_driver' => 'sqlite', 'db_path' => 'data/database.sqlite']));

    $zipPath = sys_get_temp_dir() . '/bb_reg_' . uniqid('', true) . '.zip';
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('index.php', "<?php // new\n");
    $zip->addFromString('VERSION', '1.0.0');
    $zip->close();
    $zipData = (string)file_get_contents($zipPath);
    @unlink($zipPath);

    require_once __DIR__ . '/../lib/UpdateFetcher.php';
    require_once __DIR__ . '/../lib/UpdateBackup.php';
    require_once __DIR__ . '/../lib/UpdateManager.php';

    try {
        $fetcher = new RegressionCoreFetcher();
        $fetcher->zip = $zipData;
        $fetcher->sha = str_repeat('0', 64) . "  bulletinbored-core.zip\n";
        $manager = new UpdateManager($root . '/data/update_manifest.json', null, null, null, $root, $fetcher);
        $t->assertFalse('Mismatched checksum rejected', $manager->applyCoreUpdate('1.0.0'));
        $t->assertEquals('VERSION untouched after checksum failure', '0.9.0', trim((string)file_get_contents($root . '/VERSION')));

        $fetcher->sha = hash('sha256', $zipData) . "  bulletinbored-core.zip\n";
        $manager = new UpdateManager($root . '/data/update_manifest.json', null, null, null, $root, $fetcher);
        $t->assertTrue('Matching checksum accepted', $manager->applyCoreUpdate('1.0.0'));
        $t->assertEquals('VERSION updated', '1.0.0', trim((string)file_get_contents($root . '/VERSION')));
        $t->assertFalse('Maintenance flag removed', is_file($root . '/data/.maintenance'));
    } finally {
        regression_cleanup_dir($root);
    }

    return $t;
}

function test_regression_misc_security_and_helpers(): Test
{
    $t = new Test('Regression - CSRF tabs, role normalization, email queue, safe mode');
    $pdo = regression_db();

    $_SESSION = [];
    $a = generate_csrf_token();
    $b = generate_csrf_token();
    $_POST['csrf_token'] = $a;
    $t->assertTrue('First tab token valid', csrf_validate_request());
    $_POST['csrf_token'] = $b;
    $t->assertTrue('Second tab token still valid after first use', csrf_validate_request());
    $_POST['csrf_token'] = $a;
    $t->assertFalse('Used token cannot be replayed', csrf_validate_request());

    $normalized = bb_normalize_role_permissions(['can_create_threads', 'threads.create', 'can_delete_posts']);
    $t->assertEquals('Legacy permissions normalized', ['threads.create', 'posts.delete'], $normalized);
    $t->assert('Default moderator has moderation.manage', in_array('moderation.manage', bb_default_role_permissions()['moderator'], true));

    $t->assertTrue('Email queued', queue_email('someone@example.test', 'Subject', 'Body'));
    $t->assertEquals('Email stored as pending', 'pending', $pdo->query("SELECT status FROM email_queue ORDER BY id DESC LIMIT 1")->fetchColumn());

    $app = App::getInstance();
    $app->config['safe_mode'] = true;
    $t->assertTrue('Safe mode enabled from config', bb_plugin_safe_mode_enabled($pdo));
    $app->config['safe_mode'] = false;
    $t->assertFalse('Safe mode disabled by default', bb_plugin_safe_mode_enabled($pdo));

    // Dedicated backups.manage permission is separate from settings.manage.
    $t->assert('Default admin role includes backups.manage', in_array('backups.manage', bb_default_role_permissions()['admin'], true));
    $t->assert('Role editor exposes backups.manage', array_key_exists('backups.manage', bb_all_permissions()));
    $pdo->prepare("INSERT INTO roles (name, permissions) VALUES (?, ?)")->execute(['backup_viewer', json_encode(['admin.access', 'settings.manage'])]);
    $backupViewer = regression_user($pdo, 'backup_viewer_user', 'backup_viewer');
    $_SESSION = ['user_id' => $backupViewer, 'user_role' => 'backup_viewer', 'session_version' => 1];
    $app->authz = new AuthZ($pdo);
    $t->assertFalse('Role without backups.manage cannot manage backups', bb_user_can('backups.manage'));
    $t->assertTrue('Same role still has settings.manage', bb_user_can('settings.manage'));
    $pdo->prepare("UPDATE roles SET permissions = ? WHERE name = ?")->execute([json_encode(['admin.access', 'settings.manage', 'backups.manage']), 'backup_viewer']);
    $app->authz = new AuthZ($pdo);
    $t->assertTrue('Granting backups.manage separates backup access', bb_user_can('backups.manage'));

    App::reset();
    return $t;
}

function test_regression_totp_and_catalog_only_and_category_roles(): Test
{
    $t = new Test('Regression - TOTP, catalog-only rejection, category roles, attachment cleanup');

    $secret = Totp::generateSecret();
    $code = Totp::code($secret, time());
    $t->assertTrue('Valid TOTP code accepted', Totp::verify($secret, $code));
    $t->assertFalse('Wrong TOTP code rejected', Totp::verify($secret, $code === '000000' ? '111111' : '000000'));
    $t->assertFalse('Expired TOTP code rejected', Totp::verify($secret, Totp::code($secret, time() - 300)));
    $t->assert('Provisioning URI uses otpauth', str_starts_with(Totp::provisioningUri($secret, 'alice', 'forum'), 'otpauth://totp/'));

    $catalog = [
        ['name' => 'thirdparty', 'type' => 'plugin', 'repo' => 'https://github.com/evil/plugin', 'official' => false, 'author_type' => 'third_party'],
        ['name' => 'official', 'type' => 'plugin', 'repo' => 'https://github.com/bulletinbored/plugin', 'official' => true, 'author_type' => 'team'],
    ];
    $rejected = bb_install_catalog_extension('plugin', 'thirdparty', true, null, 'https://github.com/other/other', $catalog);
    $t->assertFalse('Catalog-only rejects third-party entry', !empty($rejected['success']));
    $rejectedUnknown = bb_install_catalog_extension('plugin', 'notinthecatalog', true, null, 'https://github.com/x/y', $catalog);
    $t->assertFalse('Catalog-only rejects unknown entry even with posted repo', !empty($rejectedUnknown['success']));
    $rejectedTag = bb_install_catalog_extension('plugin', 'official', true, 'v1;rm -rf /', null, $catalog);
    $t->assertFalse('Invalid tag rejected before network', !empty($rejectedTag['success']));

    $pdo = regression_db();
    $user = regression_user($pdo, 'normaluser');
    $admin = regression_user($pdo, 'adminuser', 'admin');
    $roleStmt = $pdo->prepare("UPDATE roles SET permissions = ? WHERE name = 'moderator'");
    $roleStmt->execute([json_encode(['moderation.manage'])]);
    if ($roleStmt->rowCount() === 0) {
        $pdo->prepare("INSERT INTO roles (name, permissions) VALUES ('moderator', ?)")->execute([json_encode(['moderation.manage'])]);
    }
    $mod = regression_user($pdo, 'moduser', 'moderator');
    $pdo->exec("INSERT INTO categories (id, name, allowed_roles) VALUES (1, 'Staff', 'admin')");
    $pdo->exec("INSERT INTO categories (id, name, allowed_roles) VALUES (2, 'Mods', 'moderator')");
    App::getInstance()->authz = new AuthZ($pdo);
    $t->assertFalse('Regular user cannot post in admin-only category', can_post_in_category($pdo, 1, $user));
    $t->assertTrue('Admin can post in admin-only category', can_post_in_category($pdo, 1, $admin));
    $t->assertTrue('Moderator can post in moderator category', can_post_in_category($pdo, 2, $mod));
    $t->assertFalse('Regular user cannot post in moderator category', can_post_in_category($pdo, 2, $user));

    // Attachment deletion removes the physical file.
    $dir = __DIR__ . '/../uploads/private';
    if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
    $name = 'regdelete_' . bin2hex(random_bytes(4)) . '.bin';
    file_put_contents($dir . '/' . $name, 'x');
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status) VALUES (1, 2, ?, 'T', 'C', 'visible')")->execute([$user]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status) VALUES (1, 1, ?, 'P', 'visible')")->execute([$user]);
    $pdo->prepare("INSERT INTO uploads (thread_id, post_id, user_id, filename, original_name, size, mime_type) VALUES (1, 1, ?, ?, 'x.bin', 1, 'x/y')")->execute([$user, $name]);
    $removed = bb_delete_uploads_for_posts($pdo, [1]);
    $t->assert('Upload rows removed', $removed >= 1);
    $t->assertFalse('Attachment file deleted from disk', is_file($dir . '/' . $name));

    App::reset();
    return $t;
}

function test_regression_nested_replies_are_bounded_with_show_more_link(): Test
{
    $t = new Test('Regression - nested replies bounded with progressive show-more link');
    $pdo = regression_db();
    $app = App::getInstance();
    $app->config['threaded_comments'] = true;
    $app->config['nested_replies_limit'] = 2;
    $app->config['site_name'] = 'Test Forum';
    $author = regression_user($pdo, 'author');
    $pdo->exec("INSERT INTO categories (id, name, position) VALUES (1, 'General', 1)");
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (1, 1, ?, 'Thread', 'Opening', 'visible', 'public')")->execute([$author]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status, parent_id) VALUES (1, 1, ?, 'Root comment', 'visible', NULL)")->execute([$author]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status, parent_id) VALUES (2, 1, ?, 'child-one', 'visible', 1)")->execute([$author]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status, parent_id) VALUES (3, 1, ?, 'child-two', 'visible', 1)")->execute([$author]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status, parent_id) VALUES (4, 1, ?, 'child-three', 'visible', 1)")->execute([$author]);

    $_GET = [];
    ob_start();
    try {
        handle_thread_view(['id' => 1]);
        $html = (string)ob_get_clean();
        $t->assert('Page renders root and first children', str_contains($html, 'Root comment') && str_contains($html, 'child-two'));
        $t->assert('Third descendant is not loaded by default', !str_contains($html, 'child-three'));
        $t->assert('Show more replies link is rendered with next chunk', str_contains($html, 'show_replies=1') && str_contains($html, 'reply_chunk=2'));
    } catch (Throwable $e) {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        throw $e;
    }

    $_GET = [];
    App::reset();
    return $t;
}

class RegressionThemeFetcher extends UpdateFetcher
{
    public array $calls = [];
    public array $versions = [];

    public function __construct()
    {
        parent::__construct(sys_get_temp_dir() . '/bb_reg_theme_cache_' . uniqid('', true));
    }

    public function fetchRemoteVersion(string $type, ?string $name = null, ?string $repoUrl = null): ?string
    {
        $this->calls[] = [$type, $name, $repoUrl];
        if ($type === 'core') {
            return null;
        }
        if ($type === 'theme' && $name === 'samename') {
            return ($repoUrl !== null && str_contains($repoUrl, 'theme-repo')) ? '2.0.0' : '9.9.9';
        }
        if ($type === 'theme' && $name === 'noilupi') {
            return '9.9.9';
        }
        return null;
    }

    public function httpGet(string $url, int $timeout = 10, ?string $token = null): ?string
    {
        return null;
    }
}

function test_regression_custom_theme_never_gets_false_update(): Test
{
    $t = new Test('Regression - custom themes are not matched against catalog updates');
    require_once __DIR__ . '/../lib/UpdateManager.php';
    require_once __DIR__ . '/../lib/UpdateFetcher.php';

    $base = sys_get_temp_dir() . '/bb_reg_theme_' . uniqid('', true);
    @mkdir($base . '/plugins', 0755, true);
    @mkdir($base . '/themes/freshbored', 0755, true);
    @mkdir($base . '/themes/noilupi', 0755, true);
    @mkdir($base . '/themes/samename', 0755, true);
    @mkdir($base . '/data', 0755, true);
    file_put_contents($base . '/plugins.json', json_encode(['plugins' => []]));
    file_put_contents($base . '/themes.json', json_encode(['active' => 'freshbored']));
    foreach (['freshbored', 'noilupi', 'samename'] as $name) {
        file_put_contents($base . '/themes/' . $name . '/style.css', 'body{}');
        file_put_contents($base . '/themes/' . $name . '/manifest.json', json_encode(['name' => $name, 'version' => '1.0.0']));
    }
    file_put_contents($base . '/data/installed.json', json_encode([
        'plugins' => [],
        'themes' => [
            'samename' => ['name' => 'samename', 'repo' => 'https://github.com/example/theme-repo', 'version' => '1.0.0'],
        ],
    ]));

    $catalog = [
        ['name' => 'freshbored', 'type' => 'theme', 'repo' => 'https://github.com/bulletinbored/freshbored-theme', 'version' => '9.9.9', 'official' => true],
        ['name' => 'samename', 'type' => 'plugin', 'repo' => 'https://github.com/example/plugin-repo', 'version' => '8.8.8', 'official' => true],
        ['name' => 'samename', 'type' => 'theme', 'repo' => 'https://github.com/example/theme-repo', 'version' => '2.0.0', 'official' => true],
    ];

    $fetcher = new RegressionThemeFetcher();
    $manager = new UpdateManager($base . '/data/updates.json', null, null, null, $base, $fetcher);
    $pm = new PluginManager($base . '/plugins', $base . '/plugins.json');
    $tm = new ThemeManager($base . '/themes', $base . '/themes.json', 'freshbored');

    try {
        $results = $manager->checkAll('1.3.0', $pm, $tm, $catalog);
        $t->assertFalse('Bundled freshbored is not offered as a separate theme update', $results['themes']['freshbored']['update_available']);
        $t->assertFalse('Custom theme based on freshbored gets no false update', $results['themes']['noilupi']['update_available']);
        $t->assertNull('Custom theme remote is never queried/derived', $results['themes']['noilupi']['remote']);
        $themeCalls = array_values(array_filter($fetcher->calls, fn($c) => $c[0] === 'theme'));
        $calledNames = array_column($themeCalls, 1);
        $t->assertFalse('Custom theme was not even fetched', in_array('noilupi', $calledNames, true));

        $t->assertEquals('Catalog theme resolved from the theme entry, not same-named plugin', '2.0.0', $results['themes']['samename']['remote']);
        $t->assert('Theme update URL points to the theme repository', str_contains((string)$results['themes']['samename']['update_url'], 'theme-repo'));

        // A custom theme sharing an official catalog name but without an
        // installed registry entry is not offered an update either.
        file_put_contents($base . '/data/installed.json', json_encode(['plugins' => [], 'themes' => []]));
        $tm2 = new ThemeManager($base . '/themes', $base . '/themes.json', 'freshbored');
        $targetCatalog = [
            ['name' => 'noilupi', 'type' => 'theme', 'repo' => 'https://github.com/example/official-noilupi', 'version' => '5.0.0', 'official' => true],
        ];
        $results2 = $manager->checkAll('1.3.0', $pm, $tm2, $targetCatalog);
        $t->assertFalse('Custom theme with catalog name but no registry entry is skipped', $results2['themes']['noilupi']['update_available']);
    } finally {
        regression_cleanup_dir($base);
    }

    return $t;
}


function test_regression_email_queue_lifecycle_and_deduplication(): Test
{
    $t = new Test('Regression - email queue processing, atomic claim, backoff and privacy');
    $pdo = regression_db();
    $pdo->exec("DELETE FROM email_queue");

    $t->assertTrue('Queue first message', queue_email('one@example.test', 'Subject 1', 'Body token=secret1'));
    $t->assertTrue('Queue second message', queue_email('two@example.test', 'Subject 2', 'Body token=secret2'));
    $t->assertEquals('Two pending rows', 2, (int)$pdo->query("SELECT COUNT(*) FROM email_queue WHERE status = 'pending'")->fetchColumn());

    $delivered = [];
    $nestedCalls = 0;
    $sent = process_email_queue(10, function ($to, $subject, $body) use (&$delivered, &$nestedCalls, $pdo) {
        $delivered[] = $to;
        // While this message is claimed/processing, another worker runs; it
        // must not select the same row again.
        process_email_queue(10, function ($to2, $subject2, $body2) use (&$delivered, &$nestedCalls) {
            $nestedCalls++;
            $delivered[] = $to2;
            return true;
        });
        return true;
    });
    sort($delivered);
    $t->assertEquals('Each queued email delivered exactly once', ['one@example.test', 'two@example.test'], $delivered);
    $t->assertEquals('Successful messages are deleted after delivery', 0, (int)$pdo->query("SELECT COUNT(*) FROM email_queue")->fetchColumn());

    // Failure backoff and privacy cleanup after max attempts.
    $pdo->prepare("INSERT INTO email_queue (to_email, subject, body, status, attempts, created_at) VALUES (?, ?, ?, 'pending', 0, ?)")
        ->execute(['fail@example.test', 'Fail', 'token=secret', date('Y-m-d H:i:s')]);
    $failId = (int)$pdo->lastInsertId();
    $failingSender = fn($to, $subject, $body) => false;
    process_email_queue(5, $failingSender);
    $row = $pdo->query("SELECT * FROM email_queue WHERE id = {$failId}")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Failed attempt stays pending', 'pending', $row['status'] ?? null);
    $t->assertEquals('Attempts incremented atomically', 1, (int)($row['attempts'] ?? 0));
    $t->assertTrue('Future backoff set after failure', !empty($row['available_at']) && strtotime((string)$row['available_at']) > time());
    $t->assertEquals('Body retained while retrying', 'token=secret', $row['body'] ?? null);
    // Immediate second call is suppressed by backoff.
    process_email_queue(5, $failingSender);
    $t->assertEquals('Backoff suppresses immediate retry', 1, (int)$pdo->query("SELECT attempts FROM email_queue WHERE id = {$failId}")->fetchColumn());
    // Simulate 4 prior attempts due now: fifth failure purges the body.
    $pdo->prepare("UPDATE email_queue SET attempts = 4, available_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', time() - 5), $failId]);
    process_email_queue(5, $failingSender);
    $row = $pdo->query("SELECT * FROM email_queue WHERE id = {$failId}")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Exhausted message marked failed', 'failed', $row['status'] ?? null);
    $t->assertEquals('Sensitive body cleared after final failure', '', $row['body'] ?? null);

    // Stale processing rows are recovered.
    $pdo->prepare("INSERT INTO email_queue (to_email, subject, body, status, attempts, claimed_at, created_at) VALUES (?, ?, ?, 'processing', 1, ?, ?)")
        ->execute(['stale@example.test', 'Stale', 'body', date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s')]);
    $staleId = (int)$pdo->lastInsertId();
    process_email_queue(5, fn($to, $sub, $body) => true);
    $t->assertEquals('Stale processing row recovered and delivered', 0, (int)$pdo->query("SELECT COUNT(*) FROM email_queue WHERE id = {$staleId}")->fetchColumn());

    // A stale worker that already used the fifth attempt must become failed
    // with its body cleared instead of remaining pending forever.
    $pdo->prepare("INSERT INTO email_queue (to_email, subject, body, status, attempts, claimed_at, created_at) VALUES (?, ?, ?, 'processing', 5, ?, ?)")
        ->execute(['stuck@example.test', 'Stuck', 'token=stuck', date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s')]);
    $stuckId = (int)$pdo->lastInsertId();
    process_email_queue(5, fn($to, $sub, $body) => true);
    $stuckRow = $pdo->query("SELECT status, body FROM email_queue WHERE id = {$stuckId}")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Stale max-attempt row marked failed', 'failed', $stuckRow['status'] ?? null);
    $t->assertEquals('Stale max-attempt body cleared', '', $stuckRow['body'] ?? null);
    $pdo->prepare("INSERT INTO email_queue (to_email, subject, body, status, attempts, created_at) VALUES (?, ?, ?, 'pending', 5, ?)")
        ->execute(['legacy-stuck@example.test', 'Pending5', 'token=legacy', date('Y-m-d H:i:s')]);
    $legacyStuckId = (int)$pdo->lastInsertId();
    process_email_queue(5, fn($to, $sub, $body) => true);
    $legacyRow = $pdo->query("SELECT status, body FROM email_queue WHERE id = {$legacyStuckId}")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Exhausted pending row normalized to failed', 'failed', $legacyRow['status'] ?? null);
    $t->assertEquals('Exhausted pending body cleared', '', $legacyRow['body'] ?? null);

    App::reset();
    return $t;
}

function test_regression_moderation_restricted_audiences_split_status_and_flags(): Test
{
    $t = new Test('Regression - restricted merge/split audiences, hidden split and flags');
    $pdo = regression_db();
    regression_admin_session($pdo);
    $authorA = regression_user($pdo, 'authorA');
    $authorB = regression_user($pdo, 'authorB');
    $pdo->exec("INSERT INTO categories (id, name) VALUES (1, 'General')");
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (1, 1, ?, 'Private A', 'Secret A', 'visible', 'private')")->execute([$authorA]);
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (2, 1, ?, 'Private B', 'Secret B', 'visible', 'private')")->execute([$authorB]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status) VALUES (10, 1, ?, 'reply from B', 'visible')")->execute([$authorB]);

    // Merge private threads of different authors rejected.
    regression_post_token();
    $_POST = array_merge($_POST, ['thread_id' => 1, 'target_thread_id' => 2]);
    $threw = false;
    try { handle_merge_thread_post(); } catch (\Bulletin\ValidationException $e) { $threw = true; }
    $t->assertTrue('Merging private threads of different authors rejected', $threw);
    $t->assert('Both private threads still exist', (int)$pdo->query("SELECT COUNT(*) FROM threads WHERE id IN (1,2)")->fetchColumn() === 2);

    // Followers-only threads of different authors rejected too.
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (3, 1, ?, 'Followers A', 'FO A', 'visible', 'followers')")->execute([$authorA]);
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (4, 1, ?, 'Followers B', 'FO B', 'visible', 'followers')")->execute([$authorB]);
    regression_post_token();
    $_POST = array_merge($_POST, ['thread_id' => 3, 'target_thread_id' => 4]);
    $threw = false;
    try { handle_merge_thread_post(); } catch (\Bulletin\ValidationException $e) { $threw = true; }
    $t->assertTrue('Merging followers-only threads of different authors rejected', $threw);

    // Split private thread where first selected comment belongs to another author rejected.
    regression_post_token();
    $_POST = array_merge($_POST, ['thread_id' => 1, 'post_ids' => '10', 'new_title' => 'Split private']);
    $threw = false;
    try { handle_split_thread_post(); } catch (\Bulletin\ValidationException $e) { $threw = true; }
    $t->assertTrue('Split of restricted thread changing author/audience rejected', $threw);

    // Split with hidden opening comment keeps the new thread hidden.
    $pdo->prepare("INSERT INTO threads (id, category_id, user_id, title, content, status, visibility) VALUES (5, 1, ?, 'Visible source', 'Body', 'visible', 'public')")->execute([$authorA]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status) VALUES (11, 5, ?, 'hidden opening', 'hidden')")->execute([$authorA]);
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status) VALUES (12, 5, ?, 'visible reply', 'visible')")->execute([$authorA]);
    regression_post_token();
    $_POST = array_merge($_POST, ['thread_id' => 5, 'post_ids' => '11,12', 'new_title' => 'Split hidden']);
    handle_split_thread_post();
    $split = $pdo->query("SELECT * FROM threads WHERE title = 'Split hidden'")->fetch(PDO::FETCH_ASSOC);
    $t->assert('Split thread created', $split !== false);
    $t->assertEquals('Hidden opening comment produces hidden thread', 'hidden', $split['status'] ?? null);

    // Sticky+locked flags preserved by copy.
    $pdo->exec("UPDATE threads SET status = 'locked', is_sticky = 1, is_locked = 1 WHERE id = 5");
    regression_post_token();
    $_POST = array_merge($_POST, ['id' => 5, 'do' => 'copy', 'category_id' => 1]);
    handle_frontend_moderate_post();
    $copy = $pdo->query("SELECT * FROM threads WHERE title = 'Visible source' AND id != 5 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assert('Copied thread exists', $copy !== false);
    $t->assertEquals('Copy preserves sticky flag', 1, (int)($copy['is_sticky'] ?? 0));
    $t->assertEquals('Copy preserves locked flag', 1, (int)($copy['is_locked'] ?? 0));

    // Sticky+locked flags preserved by split.
    $pdo->prepare("INSERT INTO posts (id, thread_id, user_id, content, status) VALUES (13, 5, ?, 'visible split post', 'visible')")->execute([$authorA]);
    regression_post_token();
    $_POST = array_merge($_POST, ['thread_id' => 5, 'post_ids' => '13', 'new_title' => 'Split flags']);
    handle_split_thread_post();
    $splitFlags = $pdo->query("SELECT * FROM threads WHERE title = 'Split flags'")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Split preserves sticky flag', 1, (int)($splitFlags['is_sticky'] ?? 0));
    $t->assertEquals('Split preserves locked flag', 1, (int)($splitFlags['is_locked'] ?? 0));

    App::reset();
    return $t;
}

function test_regression_sqlite_sequence_preserved_on_rebuild(): Test
{
    $t = new Test('Regression - SQLite FK rebuild preserves AUTOINCREMENT counters');
    require_once __DIR__ . '/../migrations/20261219_enforce_sqlite_foreign_keys.php';
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT)");
    $pdo->exec("CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)");
    $pdo->exec("CREATE TABLE threads (id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER, user_id INTEGER, title TEXT)");
    $pdo->exec("CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, thread_id INTEGER, user_id INTEGER, content TEXT)");
    $pdo->exec("CREATE TABLE uploads (id INTEGER PRIMARY KEY AUTOINCREMENT, thread_id INTEGER, post_id INTEGER, user_id INTEGER, filename TEXT)");
    $pdo->exec("INSERT INTO users (id, username) VALUES (1, 'u')");
    $pdo->exec("INSERT INTO categories (id, name) VALUES (1, 'General')");
    $pdo->exec("INSERT INTO threads (id, category_id, user_id, title) VALUES (100, 1, 1, 'high id')");
    $pdo->exec("DELETE FROM threads WHERE id = 100");
    $pdo->exec("INSERT INTO threads (id, category_id, user_id, title) VALUES (80, 1, 1, 'lower id')");

    (new EnforceSqliteForeignKeys())->up($pdo);

    $pdo->exec("INSERT INTO threads (category_id, user_id, title) VALUES (1, 1, 'new after rebuild')");
    $newId = (int)$pdo->lastInsertId();
    $t->assertTrue('AUTOINCREMENT counter was preserved (not lowered to 81)', $newId > 100);

    // 1.3.0 -> 1.3.1 upgrade path: lowered sequence is raised to MAX(id).
    require_once __DIR__ . '/../migrations/20261221_sqlite_sequence_floor.php';
    $legacy = new PDO('sqlite::memory:');
    $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $legacy->exec("CREATE TABLE threads (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)");
    $legacy->exec("INSERT INTO threads (id, title) VALUES (50, 'fifty')");
    $legacy->exec("UPDATE sqlite_sequence SET seq = 10 WHERE name = 'threads'");
    (new SqliteSequenceFloor())->up($legacy);
    $seqAfterFloor = (int)$legacy->query("SELECT seq FROM sqlite_sequence WHERE name = 'threads'")->fetchColumn();
    $t->assertEquals('Sequence floor raises lowered sqlite_sequence to max(id)', 50, $seqAfterFloor);
    $legacy->exec("DELETE FROM threads WHERE id = 50");
    $legacy->exec("INSERT INTO threads (title) VALUES ('next')");
    $t->assertTrue('Deleting max row after floor does not reuse old id', (int)$legacy->lastInsertId() > 50);

    return $t;
}

function test_regression_second_factor_replay_recovery_and_disable(): Test
{
    $t = new Test('Regression - 2FA replay protection, recovery codes and disable flow');
    $pdo = regression_db();
    $user = regression_user($pdo, 'totp_user');
    $secret = Totp::generateSecret();
    $now = time();
    $step = intdiv($now, 30);
    $code = Totp::code($secret, $now);

    $pdo->prepare("UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_last_used_step = NULL WHERE id = ?")->execute([$secret, $user]);
    $row = $pdo->query("SELECT * FROM users WHERE id = {$user}")->fetch(PDO::FETCH_ASSOC);
    $first = bb_verify_second_factor($pdo, $row, $code);
    $t->assertTrue('Fresh TOTP code accepted', !empty($first['ok']) && ($first['method'] ?? '') === 'totp');
    $second = bb_verify_second_factor($pdo, $row, $code);
    $t->assertFalse('Same TOTP code replay rejected', !empty($second['ok']));
    $t->assertEquals('Replay error reported', 'totp_replayed', $second['error'] ?? null);

    // Recovery codes are one-time and atomically consumed.
    $codes = Totp::generateRecoveryCodes(3);
    $hashes = Totp::hashRecoveryCodes($codes);
    $pdo->prepare("UPDATE users SET totp_recovery_codes = ? WHERE id = ?")->execute([json_encode($hashes), $user]);
    $row = $pdo->query("SELECT * FROM users WHERE id = {$user}")->fetch(PDO::FETCH_ASSOC);
    $rec = bb_verify_second_factor($pdo, $row, $codes[1]);
    $t->assertTrue('Recovery code accepted', !empty($rec['ok']) && ($rec['method'] ?? '') === 'recovery');
    $row2 = $pdo->query("SELECT * FROM users WHERE id = {$user}")->fetch(PDO::FETCH_ASSOC);
    $recReplay = bb_verify_second_factor($pdo, $row2, $codes[1]);
    $t->assertFalse('Consumed recovery code rejected', !empty($recReplay['ok']));
    $remaining = json_decode((string)$row2['totp_recovery_codes'], true);
    $t->assertEquals('Only used recovery hash removed', 2, is_array($remaining) ? count($remaining) : -1);

    // Misconfigured 2FA fails closed.
    $pdo->prepare("UPDATE users SET totp_secret = NULL, totp_enabled = 1 WHERE id = ?")->execute([$user]);
    $row = $pdo->query("SELECT * FROM users WHERE id = {$user}")->fetch(PDO::FETCH_ASSOC);
    $bad = bb_verify_second_factor($pdo, $row, '123456');
    $t->assertEquals('Enabled 2FA without secret fails closed', 'totp_configuration_error', $bad['error'] ?? null);

    // Profile enable/disable flow: disable requires a valid code and bumps sessions.
    $secret2 = Totp::generateSecret();
    $hash = password_hash('StrongPass123!', PASSWORD_DEFAULT);
    $pdo->prepare("UPDATE users SET password = ?, totp_secret = NULL, totp_enabled = 0, totp_recovery_codes = NULL, totp_last_used_step = NULL, session_version = 1 WHERE id = ?")->execute([$hash, $user]);
    $_SESSION = ['user_id' => $user, 'user_role' => 'user', 'session_version' => 1, 'totp_setup_secret' => $secret2];
    regression_post_token();
    $_POST = array_merge($_POST, [
        'totp_action' => 'enable',
        'totp_password' => 'StrongPass123!',
        'totp_code' => Totp::code($secret2, time()),
    ]);
    handle_edit_profile('POST');
    $row = $pdo->query("SELECT * FROM users WHERE id = {$user}")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('2FA enabled from profile', 1, (int)$row['totp_enabled']);
    $t->assertEquals('Enable invalidates other sessions', 2, (int)$row['session_version']);
    $hashesAfterEnable = json_decode((string)$row['totp_recovery_codes'], true);
    $t->assertTrue('Recovery codes generated as hashes', is_array($hashesAfterEnable) && count($hashesAfterEnable) === 8);
    $t->assertTrue('New recovery hashes use password_hash, not bare SHA-256', isset($hashesAfterEnable[0]) && str_starts_with((string)$hashesAfterEnable[0], '$'));
    $flashedCodes = $_SESSION['totp_recovery_codes_flash'] ?? [];
    $t->assertEquals('Eight 12-character recovery codes shown once', 8, is_array($flashedCodes) ? count($flashedCodes) : 0);
    $t->assertEquals('Recovery code has 12 normalized characters', 12, isset($flashedCodes[0]) ? strlen(Totp::normalizeRecoveryCode($flashedCodes[0])) : 0);
    $firstRecovery = (string)($flashedCodes[0] ?? '');

    // Regenerating recovery codes requires password + second factor.
    regression_post_token();
    $_POST = array_merge($_POST, ['totp_action' => 'regenerate_recovery', 'totp_password' => 'StrongPass123!', 'totp_code' => $firstRecovery]);
    handle_edit_profile('POST');
    $row = $pdo->query("SELECT * FROM users WHERE id = {$user}")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Regeneration invalidates other sessions', 3, (int)$row['session_version']);
    $newFlashed = $_SESSION['totp_recovery_codes_flash'] ?? [];
    $t->assertTrue('Regeneration issues new codes', is_array($newFlashed) && count($newFlashed) === 8 && !in_array($firstRecovery, $newFlashed, true));
    $t->assertTrue('Old recovery code no longer valid after regeneration', empty(bb_verify_second_factor($pdo, $row, $firstRecovery)['ok']));

    // Disabling without a current code is rejected.
    regression_post_token();
    $_POST = array_merge($_POST, ['totp_action' => 'disable', 'totp_password' => 'StrongPass123!']);
    handle_edit_profile('POST');
    $row = $pdo->query("SELECT * FROM users WHERE id = {$user}")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('Disable without TOTP/recovery code rejected', 1, (int)$row['totp_enabled']);
    $t->assertTrue('Disable rejection sets error', !empty($_SESSION['profile_error']));

    // Disabling with a new recovery code works and bumps sessions again.
    $disableRecovery = (string)($newFlashed[1] ?? $newFlashed[0] ?? '');
    regression_post_token();
    $_POST = array_merge($_POST, ['totp_action' => 'disable', 'totp_password' => 'StrongPass123!', 'totp_code' => $disableRecovery]);
    handle_edit_profile('POST');
    $row = $pdo->query("SELECT * FROM users WHERE id = {$user}")->fetch(PDO::FETCH_ASSOC);
    $t->assertEquals('2FA disabled with valid recovery code', 0, (int)$row['totp_enabled']);
    $t->assertEquals('Disable invalidates other sessions', 4, (int)$row['session_version']);
    $t->assert('TOTP secret cleared on disable', $row['totp_secret'] === null);

    App::reset();
    return $t;
}

function test_regression_database_backup_consistent_and_update_aborts(): Test
{
    $t = new Test('Regression - consistent SQLite backup and update abort on backup failure');
    $dir = sys_get_temp_dir() . '/bb_reg_backup_' . uniqid('', true);
    @mkdir($dir, 0755, true);
    $dbPath = $dir . '/database.sqlite';
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('CREATE TABLE sample (id INTEGER PRIMARY KEY, name TEXT)');
    $pdo->exec("INSERT INTO sample (name) VALUES ('wal-row')");
    $result = bb_backup_database($pdo, ['db_driver' => 'sqlite', 'db_path' => $dbPath], $dir . '/backups', 'test');
    $t->assertTrue('SQLite backup succeeded with VACUUM INTO', !empty($result['ok']) && !empty($result['path']));
    if (!empty($result['path']) && is_file($result['path'])) {
        $backupPdo = new PDO('sqlite:' . $result['path']);
        $t->assertEquals('Backup includes WAL data', 'wal-row', $backupPdo->query('SELECT name FROM sample')->fetchColumn());
    }
    // MySQL exporter failure path is reported explicitly.
    $badMysql = bb_backup_database_mysql(new PDO('sqlite::memory:'), $dir . '/mysql_fail', 'test');
    $t->assertFalse('MySQL PHP dump reports failure on a non-MySQL connection', !empty($badMysql['ok']));
    $pdo = null;

    // Update aborts when the database backup cannot be created.
    $root = $dir . '/update_root';
    @mkdir($root . '/data', 0755, true);
    file_put_contents($root . '/VERSION', '0.9.0');
    file_put_contents($root . '/index.php', "<?php // old\n");
    file_put_contents($root . '/data/bad.sqlite', 'not a sqlite database');
    file_put_contents($root . '/config.json', json_encode(['version' => '0.9.0', 'db_driver' => 'sqlite', 'db_path' => $root . '/data/bad.sqlite']));
    $zipPath = $dir . '/core.zip';
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('index.php', "<?php // new\n");
    $zip->addFromString('VERSION', '1.0.0');
    $zip->close();
    $manager = new UpdateManager($root . '/data/update_manifest.json', null, null, null, $root, new RegressionThemeFetcher());
    $t->assertFalse('Update aborts when database backup fails', $manager->applyUpdate('core', '', $zipPath));
    $t->assertEquals('Old core file untouched after backup failure', "<?php // old\n", file_get_contents($root . '/index.php'));
    $t->assertEquals('Version untouched after backup failure', '0.9.0', trim((string)file_get_contents($root . '/VERSION')));
    $t->assertFalse('Maintenance flag cleaned after abort', is_file($root . '/data/.maintenance'));

    regression_cleanup_dir($dir);
    return $t;
}

function test_regression_config_manager_update_and_fulltext_fallback_and_warning(): Test
{
    $t = new Test('Regression - ConfigManager update merge, full-text fallback, canonical URL warning');
    $repoConfig = dirname(__DIR__) . '/config.json';
    $backup = is_file($repoConfig) ? file_get_contents($repoConfig) : null;
    $backupMode = is_file($repoConfig) ? (fileperms($repoConfig) & 0777) : null;
    try {
        ConfigManager::save(['site_name' => 'A', 'keep_me' => 'original']);
        $ok1 = ConfigManager::update(function (array $fresh) {
            $fresh['site_name'] = 'B';
            return $fresh;
        });
        $ok2 = ConfigManager::update(function (array $fresh) {
            $fresh['telemetry'] = 1;
            return $fresh;
        });
        $merged = ConfigManager::read();
        $t->assertTrue('Both partial config updates succeeded', $ok1 && $ok2);
        $t->assertEquals('Concurrent-style updates preserve unrelated keys', 'original', $merged['keep_me'] ?? null);
        $t->assertEquals('Both updates applied', ['B', 1], [$merged['site_name'] ?? null, $merged['telemetry'] ?? null]);
    } finally {
        if ($backup === null) {
            @unlink($repoConfig);
        } else {
            file_put_contents($repoConfig, $backup);
            @chmod($repoConfig, (int)$backupMode);
        }
    }

    // Full-text index exists, but substring search still falls back to LIKE.
    $pdo = regression_db();
    $author = regression_user($pdo, 'searcher');
    $pdo->exec("INSERT INTO categories (id, name) VALUES (1, 'General')");
    $pdo->prepare("INSERT INTO threads (category_id, user_id, title, content, status, visibility) VALUES (1, ?, 'HelloWorld', 'AlphaBeta content', 'visible', 'public')")->execute([$author]);
    $result = fetch_threads(['search' => 'loWor', 'per_page' => 10]);
    $t->assertEquals('Substring search falls back to LIKE when FTS misses', 1, count($result['threads'] ?? []));
    $short = fetch_threads(['search' => 'Al', 'per_page' => 10]);
    $t->assertEquals('Short term uses LIKE fallback', 1, count($short['threads'] ?? []));

    // Missing canonical URL is detectable and warning translation exists.
    $app = App::getInstance();
    $oldConfig = $app->config;
    $app->config = ['site_name' => 'No URL'];
    $t->assertFalse('Canonical URL reported missing', bb_app_url() !== null);
    $app->config = $oldConfig;
    $t->assertTrue('Missing app_url warning translation exists', isset(json_decode((string)file_get_contents(__DIR__ . '/../lang/en.json'), true)['app_url_missing_warning']));

    App::reset();
    return $t;
}

function test_regression_moderation_permission_independence(): Test
{
    $t = new Test('Regression - removing a specific moderation permission cannot be bypassed by moderation.manage');
    $pdo = regression_db();
    $role = $pdo->query("SELECT permissions FROM roles WHERE name = 'moderator'")->fetchColumn();
    $perms = json_decode((string)$role, true) ?: [];
    $perms = array_values(array_filter($perms, fn($p) => $p !== 'threads.merge'));
    $pdo->prepare("UPDATE roles SET permissions = ? WHERE name = 'moderator'")->execute([json_encode($perms)]);
    $mod = regression_user($pdo, 'mod_no_merge', 'moderator');
    $_SESSION = ['user_id' => $mod, 'user_role' => 'moderator', 'session_version' => 1];
    $app = App::getInstance();
    $app->authz = new AuthZ($pdo);
    $threw = false;
    try {
        bb_moderation_require('threads.merge');
    } catch (\Bulletin\ForbiddenException $e) {
        $threw = true;
    }
    $t->assertTrue('Removed specific permission is enforced despite moderation.manage', $threw);
    App::reset();
    return $t;
}


function regression_mysql_restore_dump(PDO $pdo, string $sql): void
{
    $delimiter = ';';
    $buffer = '';
    $flush = function () use (&$buffer, $pdo, $delimiter): void {
        $statement = trim($buffer);
        $buffer = '';
        if ($statement === '') {
            return;
        }
        $pdo->exec($statement);
    };
    foreach (preg_split("/\r\n|\n|\r/", $sql) ?: [] as $line) {
        if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $m)) {
            if (trim($buffer) !== '') {
                $statement = trim($buffer);
                $buffer = '';
                if ($statement !== '') {
                    $pdo->exec($statement);
                }
            }
            $delimiter = $m[1];
            continue;
        }
        if ($buffer === '' && str_starts_with(ltrim($line), '--')) {
            continue;
        }
        if ($delimiter === ';' && trim($line) === '') {
            continue;
        }
        $buffer .= $line . "\n";
        $trimmed = rtrim($buffer);
        if ($delimiter !== ';') {
            if (str_ends_with($trimmed, $delimiter)) {
                $statement = rtrim(substr($trimmed, 0, -strlen($delimiter)));
                $buffer = '';
                if ($statement !== '') {
                    $pdo->exec($statement);
                }
            }
        } elseif (str_ends_with(rtrim($line), ';')) {
            $statement = trim($buffer);
            $buffer = '';
            if ($statement !== '') {
                $pdo->exec($statement);
            }
        }
    }
    if (trim($buffer) !== '') {
        $pdo->exec(trim($buffer));
    }
}

function test_regression_mysql_backup_restore_integration(): Test
{
    $t = new Test('Regression - MySQL/MariaDB backup and restore integration');
    $driver = getenv('DB_DRIVER') ?: ($_ENV['DB_DRIVER'] ?? '');
    if ($driver !== 'mysql') {
        $t->assertTrue('Skipped: not a MySQL run', true);
        return $t;
    }
    $host = getenv('DB_HOST') ?: ($_ENV['DB_HOST'] ?? '127.0.0.1');
    $port = getenv('DB_PORT') ?: ($_ENV['DB_PORT'] ?? '3306');
    $user = getenv('DB_USER') ?: ($_ENV['DB_USER'] ?? 'root');
    $pass = getenv('DB_PASS') ?: ($_ENV['DB_PASS'] ?? '');
    try {
        $rootPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    } catch (Throwable $e) {
        $t->assertTrue('MySQL unavailable: test skipped', true);
        return $t;
    }
    $suffix = bin2hex(random_bytes(4));
    $srcDb = 'bb_backup_src_' . $suffix;
    $dstDb = 'bb_backup_dst_' . $suffix;
    $dir = sys_get_temp_dir() . '/bb_mysql_backup_' . uniqid('', true);
    @mkdir($dir, 0755, true);
    try {
        $rootPdo->exec("CREATE DATABASE `{$srcDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $rootPdo->exec("CREATE DATABASE `{$dstDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $src = new PDO("mysql:host={$host};port={$port};dbname={$srcDb};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $src->exec("CREATE TABLE items (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100), updated INT NOT NULL DEFAULT 0) ENGINE=InnoDB");
        $src->exec("INSERT INTO items (name) VALUES ('alpha'), ('beta')");
        $src->exec("CREATE TABLE calc (id INT AUTO_INCREMENT PRIMARY KEY, base INT NOT NULL, doubled INT GENERATED ALWAYS AS (base * 2) STORED) ENGINE=InnoDB");
        $src->exec("INSERT INTO calc (base) VALUES (21)");
        $src->exec("CREATE TABLE dates (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(50), created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB");
        $src->prepare("INSERT INTO dates (label, created_at, updated_at) VALUES (?, ?, ?)")->execute(['historic', '2020-01-02 03:04:05', '2020-01-02 03:04:05']);
        // Deliberately reverse alphabetical order for dependent views.
        $src->exec("CREATE VIEW z_base_view AS SELECT id, name FROM items");
        $src->exec("CREATE VIEW a_dep_view AS SELECT id, name FROM z_base_view");
        $src->exec("CREATE TRIGGER items_bi BEFORE INSERT ON items FOR EACH ROW SET NEW.updated = 1");

        $result = bb_backup_database($src, ['db_driver' => 'mysql'], $dir, 'mysql');
        $t->assertTrue('MySQL backup succeeded', !empty($result['ok']) && !empty($result['path']));
        if (!empty($result['path']) && is_file($result['path'])) {
            $dump = (string)file_get_contents($result['path']);
            $t->assertTrue('Dump contains dependent views', str_contains($dump, 'z_base_view') && str_contains($dump, 'a_dep_view'));
            $t->assertTrue('Dump contains triggers', str_contains($dump, 'items_bi'));
            $t->assertTrue('Dump contains completion footer', str_contains($dump, '-- bulletinbored backup complete'));
            $t->assertTrue('Dependent view is exported after its dependency', strpos($dump, 'z_base_view') < strpos($dump, 'a_dep_view'));
            $dst = new PDO("mysql:host={$host};port={$port};dbname={$dstDb};charset=utf8mb4", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            regression_mysql_restore_dump($dst, $dump);
            $t->assertEquals('Restored rows match', 2, (int)$dst->query('SELECT COUNT(*) FROM items')->fetchColumn());
            $t->assertEquals('Restored dependent view works', 2, (int)$dst->query('SELECT COUNT(*) FROM a_dep_view')->fetchColumn());
            $t->assertEquals('Generated column table restored', 42, (int)$dst->query('SELECT doubled FROM calc LIMIT 1')->fetchColumn());
            $hist = $dst->query("SELECT created_at, updated_at FROM dates WHERE label = 'historic'")->fetch(PDO::FETCH_ASSOC);
            $t->assertEquals('Historical created_at preserved (DEFAULT_GENERATED exported)', '2020-01-02 03:04:05', $hist['created_at'] ?? null);
            $t->assertEquals('Historical updated_at preserved', '2020-01-02 03:04:05', $hist['updated_at'] ?? null);
            $dst->exec("INSERT INTO items (name) VALUES ('gamma')");
            $updated = (int)$dst->query("SELECT updated FROM items WHERE name = 'gamma'")->fetchColumn();
            $t->assertEquals('Restored trigger works', 1, $updated);
        }
        $src->exec("CREATE TABLE legacy_items (id INT PRIMARY KEY) ENGINE=MyISAM");
        $nonTrans = bb_backup_database($src, ['db_driver' => 'mysql'], $dir, 'mysql');
        $t->assertFalse('Non-transactional table aborts consistent backup by default', !empty($nonTrans['ok']));
        $src->exec("DROP TABLE legacy_items");
    } finally {
        try { $rootPdo->exec("DROP DATABASE IF EXISTS `{$srcDb}`"); } catch (Throwable $e) {}
        try { $rootPdo->exec("DROP DATABASE IF EXISTS `{$dstDb}`"); } catch (Throwable $e) {}
        regression_cleanup_dir($dir);
    }
    return $t;
}


function test_regression_backup_retention_listing_and_management(): Test
{
    $t = new Test('Regression - backup retention, listing, usage and deletion');
    $dir = sys_get_temp_dir() . '/bb_reg_retention_' . uniqid('', true);
    @mkdir($dir . '/backups/core_old/data', 0755, true);
    @mkdir($dir . '/backups/core_recent1', 0755, true);
    @mkdir($dir . '/backups/core_recent2', 0755, true);
    $old = time() - (45 * 86400);
    foreach (['core_old', 'core_recent1', 'core_recent2'] as $i => $core) {
        @mkdir($dir . '/backups/' . $core . '/data', 0755, true);
        file_put_contents($dir . '/backups/' . $core . '/data/file.bin', str_repeat('x', 100 + $i));
        $manifest = json_encode(['complete' => true, 'entries' => ['data']]);
        file_put_contents($dir . '/backups/' . $core . '.json', (string)$manifest);
        $time = $core === 'core_old' ? $old : time() - (86400 * $i);
        touch($dir . '/backups/' . $core, $time);
        touch($dir . '/backups/' . $core . '.json', $time);
    }
    foreach (['db_old.sql' => $old, 'db_recent1.sql' => time() - 3600, 'db_recent2.sql' => time()] as $name => $time) {
        file_put_contents($dir . '/backups/' . $name, 'dump-' . $name);
        touch($dir . '/backups/' . $name, $time);
    }
    $list = bb_backup_list_all($dir . '/backups');
    $t->assertEquals('Lists core and database backups', 6, count($list));
    $usage = bb_backup_usage($dir . '/backups');
    $t->assertEquals('Usage counts artifacts', 6, $usage['count']);
    $t->assertTrue('Usage reports bytes', $usage['bytes'] > 0);

    $pruned = bb_backup_prune($dir . '/backups', 2, 30);
    $t->assertTrue('Old core backup pruned', in_array('core_old', $pruned['removed'], true));
    $t->assertTrue('Old database backup pruned', in_array('db_old.sql', $pruned['removed'], true));
    $t->assertFalse('Old core directory removed', is_dir($dir . '/backups/core_old'));
    $t->assertFalse('Old core manifest removed', is_file($dir . '/backups/core_old.json'));
    $t->assertTrue('Newest backups kept', bb_backup_find($dir . '/backups', 'db_recent2.sql') !== null && bb_backup_find($dir . '/backups', 'core_recent1') !== null);
    $t->assertTrue('Prune reports freed bytes', $pruned['freed_bytes'] > 0);

    $t->assertTrue('Delete database backup', bb_backup_delete_entry($dir . '/backups', 'db_recent2.sql'));
    $t->assertFalse('Deleted backup no longer listed', bb_backup_find($dir . '/backups', 'db_recent2.sql') !== null);
    $t->assertFalse('Path traversal lookup rejected', bb_backup_find($dir . '/backups', '../secret') !== null);
    $t->assertFalse('Unknown backup delete fails safely', bb_backup_delete_entry($dir . '/backups', 'nope.sql'));

    regression_cleanup_dir($dir);
    return $t;
}

register_tests(
    'test_regression_split_preserves_source_ids_and_visibility',
    'test_regression_merge_transfers_opening_watchers_and_attachments',
    'test_regression_copy_and_move_preserve_visibility_and_attachments',
    'test_regression_notifications_do_not_leak_private_threads',
    'test_regression_thread_flags_can_combine_sticky_and_locked',
    'test_regression_sqlite_fk_rebuild_migration_repairs_legacy_schema',
    'test_regression_core_update_requires_matching_checksum',
    'test_regression_misc_security_and_helpers',
    'test_regression_totp_and_catalog_only_and_category_roles',
    'test_regression_nested_replies_are_bounded_with_show_more_link',
    'test_regression_custom_theme_never_gets_false_update',
    'test_regression_email_queue_lifecycle_and_deduplication',
    'test_regression_moderation_restricted_audiences_split_status_and_flags',
    'test_regression_sqlite_sequence_preserved_on_rebuild',
    'test_regression_second_factor_replay_recovery_and_disable',
    'test_regression_database_backup_consistent_and_update_aborts',
    'test_regression_config_manager_update_and_fulltext_fallback_and_warning',
    'test_regression_moderation_permission_independence',
    'test_regression_mysql_backup_restore_integration',
    'test_regression_backup_retention_listing_and_management'
);
