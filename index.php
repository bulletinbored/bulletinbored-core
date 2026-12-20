<?php
/**
 * index.php — front controller.
 *
 * Wires up the bootstrap, database, managers and router, then registers
 * all routes and dispatches the request. Core handlers live in src/actions/.
 */

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/helpers.php';
require __DIR__ . '/src/markdown.php';

// Maintenance window (set by the updater while files are being replaced).
// Anonymous visitors get a 503 instead of a half-updated application; an
// authenticated admin session may pass through to finish/recover the update.
$maintenanceFile = __DIR__ . '/data/.maintenance';
if (is_file($maintenanceFile) && (($_SESSION['user_role'] ?? '') !== 'admin' || empty($_SESSION['user_id']))) {
    http_response_code(503);
    header('Retry-After: 120');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Maintenance</title></head><body style="font-family:system-ui,sans-serif;max-width:38rem;margin:4rem auto;padding:0 1rem"><h1>Maintenance in progress</h1><p>The forum is being updated. Please try again in a few minutes.</p></body></html>';
    exit;
}

require __DIR__ . '/src/setup.php';

// Load managers
require __DIR__ . '/lib/PluginManager.php';
require __DIR__ . '/lib/ThemeManager.php';
require __DIR__ . '/lib/UpdateManager.php';
require __DIR__ . '/lib/AuthZ.php';

$pluginManager = new PluginManager(__DIR__ . '/plugins', $config['plugin_manifest'] ?? __DIR__ . '/data/plugins.json');
$app->pluginManager = $pluginManager;
$themeManager = new ThemeManager(
    __DIR__ . '/themes',
    $config['theme_manifest'] ?? __DIR__ . '/data/themes.json',
    $config['theme'] ?? 'default'
);

// Load plugin/theme translations into their own namespaced scopes, separate
// from the core, before plugins run their init hooks.
$pluginManager->loadTranslations($lang);
$themeManager->loadTranslations($lang);

$bbSafeMode = bb_plugin_safe_mode_enabled($pdo);
if ($bbSafeMode) {
    if (!defined('BB_SAFE_MODE')) {
        define('BB_SAFE_MODE', true);
    }
} else {
    $pluginManager->loadEnabled();
}

$updateManager = new UpdateManager(
    $config['update_manifest'] ?? __DIR__ . '/data/updates.json',
    !empty($config['update_server']) ? $config['update_server'] : null,
    !empty($config['github_token']) ? $config['github_token'] : null,
    !empty($config['update_mirror']) ? $config['update_mirror'] : null
);

// Anonymous active-installation heartbeat (opt-in via config "telemetry").
// Runs after the response has been produced so it is off the critical path;
// guarded internally to at most one ping per day and never allowed to throw.
require_once __DIR__ . '/lib/Telemetry.php';
$telemetry = new Telemetry(__DIR__ . '/data', $config, __DIR__ . '/config.json');
$bbTelemetryCounts = [count($pluginManager->getAll()), count($themeManager->getAll())];
register_shutdown_function(function () use ($telemetry, $bbTelemetryCounts): void {
    try {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        $telemetry->maybePing($bbTelemetryCounts[0], $bbTelemetryCounts[1]);
        bb_maybe_process_email_queue_periodic(5);
    } catch (\Throwable $e) {
        // Telemetry/queue maintenance must never affect request handling.
    }
});

$activeTheme = $themeManager->getActive();
$themeApiVersion = $activeTheme ? $themeManager->getVersion($activeTheme) : '1.0.0';
$themeCssUrl = $themeManager->getCssUrl();
$themeCssPath = $themeManager->getCssPath();
$themeName = $activeTheme;

// Load all action handlers
require __DIR__ . '/src/actions/posts.php';
require __DIR__ . '/src/actions/users.php';
require __DIR__ . '/src/actions/content.php';
require __DIR__ . '/src/actions/reports.php';
require __DIR__ . '/src/actions/misc.php';
require __DIR__ . '/src/actions/admin.php';

// Redirect banned/suspended users
if (is_logged_in()) {
    $userId = (int)($_SESSION['user_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT status, suspension_time FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row) {
        session_destroy();
        $response = redirect(url('home'));
        $response->send();
        exit;
    }
    $_SESSION['user_status'] = $row['status'];
    $_SESSION['user_suspension_time'] = (int)($row['suspension_time'] ?? 0);
    if ($row['status'] === 'banned' || ($row['status'] === 'suspended' && (int)($row['suspension_time'] ?? 0) > 0 && time() < (int)$row['suspension_time'])) {
        session_destroy();
        $response = redirect(url('home'));
        $response->send();
        exit;
    }
    if ($row['status'] === 'suspended' && (int)($row['suspension_time'] ?? 0) > 0 && time() >= (int)$row['suspension_time']) {
        // Expired suspension: reactivate and invalidate the older sessions of
        // this account (a status change always bumps session_version). The
        // current session is refreshed immediately so this request is kept.
        $pdo->prepare("UPDATE users SET status = 'active', suspension_time = 0, session_version = COALESCE(session_version, 0) + 1 WHERE id = ?")
            ->execute([$userId]);
        $versionStmt = $pdo->prepare("SELECT session_version FROM users WHERE id = ?");
        $versionStmt->execute([$userId]);
        $_SESSION['session_version'] = (int)$versionStmt->fetchColumn();
        $_SESSION['user_status'] = 'active';
        $_SESSION['user_suspension_time'] = 0;
    }
}

// Create router and let plugins register their routes/middleware
$router = new Bulletin\Router();
$pluginManager->setRouter($router);
$pluginManager->applyRoutes();

// Register authorization service and can: middleware
$authz = new AuthZ($pdo);
$app->authz = $authz;
$app->pdo = $pdo;
$router->registerCanMiddleware($authz);

// --- Public routes ---
$router->get('/', function() {
    $page = max(1, (int)($_GET['page'] ?? 1));
    $sort = $_GET['sort'] ?? 'latest';
    $listing = fetch_threads(['page' => $page, 'sort' => $sort, 'per_page' => 15, 'sticky_first' => false]);
    $threads = $listing['threads'];
    $total = $listing['total'];
    $totalPages = $listing['pages'];
    $page = $listing['page'];
    $sort = $listing['sort'];
    $listContext = 'home';
    $categories = sidebar_categories();
    include __DIR__ . '/views/home.php';
});

$router->get('/thread/{id:\d+}', fn($p) => handle_thread_view());
$router->get('/thread/{id:\d+}-{slug}', fn($p) => handle_thread_view());
$router->get('/category/{id:\d+}', fn($p) => handle_category());
$router->get('/category/{id:\d+}-{slug}', fn($p) => handle_category());
$router->get('/u/{user}', fn($p) => handle_profile());
$router->get('/search', fn() => handle_search());
$router->get('/download/{id:\d+}', fn($p) => handle_download());

// --- Guest-only routes ---
$router->middleware('guest')->group(function($router) {
    $router->get('/login', fn() => handle_login('GET'));
    $router->post('/login', fn() => handle_login('POST'));
    $router->get('/register', fn() => handle_register('GET'));
    $router->post('/register', fn() => handle_register('POST'));
    $router->get('/forgot-password', fn() => handle_forgot_password('GET'));
    $router->post('/forgot-password', fn() => handle_forgot_password('POST'));
    $router->get('/reset-password', fn() => handle_reset_password('GET'));
    $router->post('/reset-password', fn() => handle_reset_password('POST'));
});

// --- Verified email ---
$router->get('/verify-email', fn() => handle_verify_email());

// --- Authenticated routes ---
$router->middleware('auth')->group(function($router) {
    $router->get('/new-thread', fn() => handle_new_thread('GET'));
    $router->post('/new-thread', fn() => handle_new_thread('POST'));
    $router->post('/reply', fn() => handle_reply_post());
    $router->get('/edit-post/{id:\d+}', fn($p) => handle_edit_post('GET'));
    $router->post('/edit-post/{id:\d+}', fn($p) => handle_edit_post('POST'));
    $router->post('/delete-post/{id:\d+}', fn($p) => handle_delete_post());
    $router->get('/edit-thread/{id:\d+}', fn($p) => handle_edit_thread('GET'));
    $router->post('/edit-thread/{id:\d+}', fn($p) => handle_edit_thread('POST'));
    $router->post('/delete-thread/{id:\d+}', fn($p) => handle_delete_thread());
    $router->post('/watch', fn() => handle_watch());
    $router->post('/unwatch', fn() => handle_unwatch());
    $router->post('/upload-image', fn() => handle_upload_image());
    $router->post('/logout', fn() => handle_logout());
    $router->post('/logout-others', fn() => handle_logout_others_post());
    $router->get('/edit-profile', fn() => handle_edit_profile('GET'));
    $router->post('/edit-profile', fn() => handle_edit_profile('POST'));
    $router->post('/remove-avatar', fn() => handle_remove_avatar('POST'));
    $router->post('/preview', fn() => handle_markdown_preview());
    $router->get('/mention-users', fn() => handle_mention_users());
    $router->post('/report', fn() => handle_report_content());
    $router->get('/reports', fn() => handle_reports_page());
    $router->post('/reports-action', fn() => handle_report_action_post());
});

// --- Admin routes ---
$router->middleware('admin')->group(function($router) {
    $router->get('/admin', fn() => handle_admin_dashboard());
    $router->get('/admin/settings', fn() => handle_admin_settings_get());
    $router->post('/admin/settings', fn() => handle_admin_settings_post());
    $router->get('/admin/smtp', fn() => handle_admin_smtp_get());
    $router->post('/admin/smtp', fn() => handle_admin_smtp_post());
    $router->post('/admin/upload-site-image', fn() => handle_admin_upload_site_image());
    $router->get('/admin/get-images', fn() => handle_admin_get_images());
    $router->get('/admin/moderation', fn() => handle_admin_moderation_get());
    $router->post('/admin/moderate', fn() => handle_moderate_post());
    $router->post('/admin/front-moderate', fn() => handle_frontend_moderate_post());
    $router->post('/admin/reports-action', fn() => handle_report_action_post());
    $router->post('/admin/split-thread', fn() => handle_split_thread_post());
    $router->post('/admin/merge-thread', fn() => handle_merge_thread_post());
    $router->get('/admin/roles', fn() => handle_admin_roles_get());
    $router->post('/admin/roles-action', fn() => handle_admin_roles_action_post());
    $router->get('/admin/users', fn() => handle_admin_users_get());
    $router->get('/admin/users/{id:\d+}/edit', fn($p) => handle_admin_user_edit('GET'));
    $router->post('/admin/users/{id:\d+}/edit', fn($p) => handle_admin_user_edit('POST'));
    $router->post('/admin/create-user', fn() => handle_admin_create_user_post());
    $router->get('/admin/categories', fn() => handle_admin_categories('GET'));
    $router->post('/admin/categories', fn() => handle_admin_categories('POST'));
    $router->post('/admin/delete-category', fn() => handle_delete_category_post());
    $router->post('/admin/update-category-order', fn() => handle_update_category_order_post());
    $router->get('/admin/langs', fn() => handle_admin_langs('GET'));
    $router->post('/admin/langs', fn() => handle_admin_langs('POST'));
    $router->get('/admin/diagnostics', fn() => handle_admin_diagnostics_get());
    $router->post('/admin/diagnostics', fn() => handle_admin_diagnostics_get());
    $router->get('/admin/diagnostics/backup-download', fn() => handle_admin_backup_download());
    $router->get('/admin/plugins', fn() => handle_admin_plugins('GET'));
    $router->post('/admin/plugins', fn() => handle_admin_plugins('POST'));
    $router->get('/admin/themes', fn() => handle_admin_themes('GET'));
    $router->post('/admin/themes', fn() => handle_admin_themes('POST'));
    $router->get('/admin/catalog', fn() => handle_admin_catalog('GET'));
    $router->post('/admin/catalog', fn() => handle_admin_catalog('POST'));
    $router->get('/admin/updates', fn() => handle_admin_updates('GET'));
    $router->post('/admin/updates', fn() => handle_admin_updates('POST'));
    $router->post('/admin/delete-user', fn() => handle_delete_user_post());
    $router->post('/admin/ban-user', fn() => handle_ban_user_post());
    $router->post('/admin/unban-user', fn() => handle_unban_user_post());
    $router->post('/admin/suspend-user', fn() => handle_suspend_user_post());
    $router->post('/admin/disconnect-user', fn() => handle_admin_disconnect_user_post());
});

// --- Permission-based routes (moderators + admins) ---
$router->middleware('auth')->group(function($router) {
    $router->middleware('can:moderation.manage')->group(function($router) {
        $router->post('/moderate/{id:\d+}', fn($p) => handle_moderate_post());
    });
});

$router->dispatch();
