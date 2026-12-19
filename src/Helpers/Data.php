<?php

/**
 * Data fetching helpers for sidebar, statistics, and thread listing.
 */

function sidebar_categories() {
    $pdo = App::getInstance()->pdo;
    // Attach the number of discussions per category, using the same visible
    // statuses as the thread listing so the sidebar count matches what the
    // category page actually shows.
    $stmt = $pdo->query("
        SELECT c.*,
               (SELECT COUNT(*) FROM threads t
                 WHERE t.category_id = c.id
                   AND t.status IN ('visible', 'sticky', 'locked')) AS thread_count
        FROM categories c
        ORDER BY c.position ASC, c.name ASC
    ");
    return $stmt->fetchAll();
}

function bb_compute_forum_statistics(PDO $pdo): array
{
    return [
        'threads' => (int)$pdo->query("SELECT COUNT(*) FROM threads")->fetchColumn(),
        'posts' => (int)$pdo->query("SELECT COUNT(*) FROM posts")->fetchColumn(),
        'members' => (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn(),
        'contributors' => (int)$pdo->query("SELECT COUNT(DISTINCT user_id) FROM posts")->fetchColumn(),
        'newest_member' => $pdo->query("SELECT username, avatar FROM users ORDER BY created_at DESC LIMIT 1")->fetch(),
    ];
}

function forum_statistics() {
    $app = App::getInstance();
    $pdo = $app->pdo;

    // Tests share one process across many fixtures: never serve cached counts.
    if (defined('BULLETIN_TEST_MODE') && BULLETIN_TEST_MODE) {
        return bb_compute_forum_statistics($pdo);
    }

    $config = $app->config;
    $ttl = (int)($config['stats_cache_ttl'] ?? 120);
    if ($ttl <= 0) {
        return bb_compute_forum_statistics($pdo);
    }
    $cacheDir = dirname(__DIR__, 2) . '/data/cache';
    $key = md5(json_encode([
        'db_driver' => $config['db_driver'] ?? '',
        'db_name' => $config['db_name'] ?? '',
        'db_host' => $config['db_host'] ?? '',
        'db_path' => $config['db_path'] ?? '',
    ]));
    $cacheFile = $cacheDir . '/stats_' . $key . '.json';
    if (is_file($cacheFile)) {
        $cached = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($cached) && isset($cached['ts'], $cached['data']) && (time() - (int)$cached['ts']) < $ttl) {
            return $cached['data'];
        }
    }
    $stats = bb_compute_forum_statistics($pdo);
    if (is_dir($cacheDir) || @mkdir($cacheDir, 0755, true)) {
        $tmp = $cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode(['ts' => time(), 'data' => $stats], JSON_UNESCAPED_UNICODE)) !== false) {
            @rename($tmp, $cacheFile);
        } else {
            @unlink($tmp);
        }
    }
    return $stats;
}

/**
 * Build a full-text search condition when the driver supports it, otherwise
 * return null so callers fall back to LIKE.
 *
 * @return array{sql:string, params:array<int,string>}|null
 */
function bb_search_condition(PDO $pdo, string $query, string $alias = 't'): ?array
{
    static $hasFts = [];
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $key = spl_object_id($pdo) . ':' . $driver;
    $trimmed = trim($query);
    if ($trimmed === '') {
        return null;
    }
    try {
        if (!array_key_exists($key, $hasFts)) {
            if ($driver === 'sqlite') {
                $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'threads_fts'");
                $hasFts[$key] = $stmt !== false && $stmt->fetchColumn() !== false;
            } elseif ($driver === 'mysql') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'threads' AND INDEX_NAME = 'idx_threads_fulltext'");
                $stmt->execute();
                $hasFts[$key] = (int)$stmt->fetchColumn() > 0;
            } else {
                $hasFts[$key] = false;
            }
        }
    } catch (Throwable $e) {
        $hasFts[$key] = false;
    }
    if (empty($hasFts[$key])) {
        return null;
    }
    $terms = preg_split('/\s+/', $trimmed) ?: [];
    $terms = array_values(array_filter(array_map(fn($t) => preg_replace('/[^\pL\pN_-]/u', '', (string)$t), $terms), fn($t) => $t !== ''));
    if ($terms === []) {
        return null;
    }
    // Avoid driver-specific minimum-token-length surprises (MySQL InnoDB
    // ignores tokens shorter than 3 chars, FTS5 may match prefixes only).
    foreach ($terms as $term) {
        if ((function_exists('mb_strlen') ? mb_strlen($term) : strlen($term)) < 3) {
            return null;
        }
    }
    try {
        if ($driver === 'sqlite') {
            $match = implode(' AND ', array_map(fn($t) => '"' . str_replace('"', '""', $t) . '"*', $terms));
            return [
                'sql' => "{$alias}.id IN (SELECT rowid FROM threads_fts WHERE threads_fts MATCH ?)",
                'params' => [$match],
            ];
        }
        $match = implode(' ', array_map(fn($t) => '+' . $t . '*', $terms));
        return [
            'sql' => "MATCH({$alias}.title, {$alias}.content) AGAINST (? IN BOOLEAN MODE)",
            'params' => [$match],
        ];
    } catch (Throwable $e) {
        return null;
    }
}

function thread_sort_options() {
    $options = ['latest' => t('sort_latest'), 'replies' => t('sort_replies'), 'views' => t('sort_views'), 'newest' => t('sort_newest'), 'oldest' => t('sort_oldest')];

    // Plugins may add their own sort options (e.g. updownbored's "Votes").
    $pluginManager = App::getInstance()->pluginManager;
    if ($pluginManager !== null) {
        $options = $pluginManager->filter('thread_sort_options', $options);
    }

    return $options;
}

function fetch_threads(array $opts = []) {
    $pdo = App::getInstance()->pdo;
    $allowedStatuses = ['visible', 'sticky', 'locked', 'hidden', 'pending'];
    $statusFilter = $opts['status'] ?? ['visible', 'sticky', 'locked'];
    // Whitelist: only allow known status values
    $statusFilter = array_values(array_intersect($statusFilter, $allowedStatuses));
    if (empty($statusFilter)) {
        $statusFilter = ['visible'];
    }

    $categoryId = $opts['category_id'] ?? null;
    $search = $opts['search'] ?? '';
    $sort = $opts['sort'] ?? 'latest';
    $page = max(1, $opts['page'] ?? 1);
    $perPage = $opts['per_page'] ?? 20;
    $offset = ($page - 1) * $perPage;

    $where = [];
    $params = [];

    // Build IN clause with placeholders
    $statusPlaceholders = implode(',', array_fill(0, count($statusFilter), '?'));
    $where[] = "t.status IN ($statusPlaceholders)";
    $params = array_merge($params, $statusFilter);

    if ($categoryId) {
        $where[] = "t.category_id = ?";
        $params[] = $categoryId;
    }
    // Core-enforced visibility: works for classic threads and for social posts,
    // and keeps private/followers-only content hidden even if the social plugin
    // is disabled. The join to users is required by the profile-visibility part.
    $viewerId = (int)($_SESSION['user_id'] ?? 0);
    $visibility = bb_thread_visibility_condition('t', $viewerId, null, 'u');
    $where[] = $visibility['sql'];
    $params = array_merge($params, $visibility['params']);

    // Social plugins may add audience filters (blocks, mutes) on top of core
    // visibility without owning the listing query.
    $audience = bb_plugin_audience_sql('t', $viewerId, null);
    if ($audience !== null) {
        $where[] = $audience['sql'];
        $params = array_merge($params, $audience['params']);
    }

    $orderBy = match($sort) {
        'replies' => "(SELECT COUNT(*) FROM posts WHERE thread_id = t.id AND status = 'visible') DESC, t.id DESC",
        'views' => 't.views DESC, t.id DESC',
        'newest' => 't.created_at DESC, t.id DESC',
        'oldest' => 't.created_at ASC, t.id ASC',
        default => 't.updated_at DESC, t.id DESC',
    };
    if (!empty($opts['sticky_first'])) {
        $stickyExpr = function_exists('bb_thread_flags_supported') && bb_thread_flags_supported($pdo)
            ? "(CASE WHEN t.is_sticky = 1 OR t.status = 'sticky' THEN 0 ELSE 1 END)"
            : "(CASE WHEN t.status = 'sticky' THEN 0 ELSE 1 END)";
        $orderBy = "{$stickyExpr} ASC, {$orderBy}";
    }

    // Let plugins provide the ordering clause for their own sort keys
    // (e.g. updownbored's "votes" sorts by summed post vote score).
    $pluginManager = App::getInstance()->pluginManager;
    if ($pluginManager !== null) {
        $orderBy = $pluginManager->filter('thread_order_by', $orderBy, $sort);
    }

    $profileVisibilitySelect = bb_profile_visibility_select('u');
    $runQuery = function (?array $searchCondition, bool $useLike) use (
        $pdo, $where, $params, $search, $orderBy, $profileVisibilitySelect, $perPage, $offset, $page, $sort
    ): array {
        $whereParts = $where;
        $queryParams = $params;
        if ($search !== '') {
            if ($useLike) {
                $whereParts[] = "(t.title LIKE ? OR t.content LIKE ?)";
                $likeTerm = '%' . $search . '%';
                $queryParams[] = $likeTerm;
                $queryParams[] = $likeTerm;
            } elseif ($searchCondition !== null) {
                $whereParts[] = $searchCondition['sql'];
                $queryParams = array_merge($queryParams, $searchCondition['params']);
            }
        }
        $whereSql = implode(' AND ', $whereParts);
        $stmt = $pdo->prepare("
            SELECT t.*, u.username AS author, u.avatar AS author_avatar,
                   {$profileVisibilitySelect},
                   c.name AS category_name, c.id AS category_id,
                   COALESCE(t.views, 0) AS view_count,
                   (SELECT COUNT(*) FROM posts WHERE thread_id = t.id AND status = 'visible') AS reply_count,
                   lp.user_id AS last_author_id,
                   lu.username AS last_author,
                   lu.avatar AS last_author_avatar,
                   lp.created_at AS last_post_at,
                   lp.id AS last_post_id,
                   lp.content AS last_post_content
            FROM threads t
            JOIN users u ON t.user_id = u.id
            LEFT JOIN categories c ON t.category_id = c.id
            LEFT JOIN posts lp ON lp.id = (
                SELECT lp2.id
                FROM posts lp2
                WHERE lp2.thread_id = t.id AND lp2.status = 'visible'
                ORDER BY lp2.created_at DESC, lp2.id DESC
                LIMIT 1
            )
            LEFT JOIN users lu ON lu.id = lp.user_id
            WHERE {$whereSql}
            ORDER BY {$orderBy}
            LIMIT ? OFFSET ?
        ");
        $stmt->execute([...$queryParams, $perPage, $offset]);
        $threads = $stmt->fetchAll();

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM threads t JOIN users u ON u.id = t.user_id WHERE {$whereSql}");
        $countStmt->execute($queryParams);
        $total = (int)$countStmt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $perPage));
        return [
            'threads' => $threads,
            'total' => $total,
            'pages' => $totalPages,
            'page' => $page,
            'sort' => $sort,
        ];
    };

    if ($search === '') {
        return $runQuery(null, false);
    }
    $fulltext = bb_search_condition($pdo, (string)$search, 't');
    if ($fulltext === null) {
        return $runQuery(null, true);
    }
    try {
        $result = $runQuery($fulltext, false);
        // Full-text indexes tokenise words; retry with LIKE when they produce
        // no matches so substring-style searches keep working across drivers.
        if ((int)($result['total'] ?? 0) === 0) {
            $likeResult = $runQuery(null, true);
            if (!empty($likeResult['total'])) {
                return $likeResult;
            }
        }
        return $result;
    } catch (Throwable $e) {
        // Partially created/misconfigured FTS indexes must never break search.
        error_log('Full-text search failed, falling back to LIKE: ' . $e->getMessage());
        return $runQuery(null, true);
    }
}
