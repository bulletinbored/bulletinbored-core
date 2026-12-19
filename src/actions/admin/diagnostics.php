<?php

function handle_admin_diagnostics_get(): \Bulletin\Response|bool
{
    global $config, $pdo;
    bb_require_permission('settings.manage');

    $cleanupMessage = '';
    $cleanupRemoved = null;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['cleanup_uploads'])) {
        if (!csrf_validate_request()) {
            throw new \Bulletin\ForbiddenException('CSRF token invalid');
        }
        if (!rate_limit('admin_cleanup_uploads', 10, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            throw new \Bulletin\TooManyRequestsException('You are cleaning uploads too fast. Please try again later.');
        }
        if ($pdo instanceof PDO) {
            $cleanupRemoved = bb_cleanup_orphan_uploads($pdo);
            $cleanupMessage = t('orphan_uploads_cleaned') . ': ' . $cleanupRemoved;
            log_admin_action('uploads_cleanup', ['removed' => $cleanupRemoved]);
        }
    }
    $orphanUploads = ($pdo instanceof PDO) ? bb_find_orphan_uploads($pdo) : ['files' => [], 'rows' => [], 'bytes' => 0];

    $diag = [];

    $diag['php_version'] = PHP_VERSION;
    $diag['display_errors'] = (bool) ini_get('display_errors');
    $diag['expose_php'] = (bool) ini_get('expose_php');

    $diag['zip'] = extension_loaded('zip');
    $diag['curl'] = extension_loaded('curl');
    $diag['allow_url_fopen'] = (bool) ini_get('allow_url_fopen');
    $diag['exec'] = function_exists('exec');
    $diag['git'] = false;
    if (function_exists('exec') && !ini_get('disable_functions') && !str_contains(ini_get('disable_functions') ?? '', 'exec')) {
        $out = @exec('git --version 2>/dev/null', $output, $ret);
        $diag['git'] = ($ret === 0) && !empty($out);
    }

    $githubOk = false;
    $githubError = '';
    $testUrl = 'https://github.com/bulletinbored/editbored-plugin/archive/refs/heads/main.zip';
    if (extension_loaded('curl')) {
        $ch = curl_init($testUrl);
        curl_setopt_array($ch, [
            CURLOPT_HEADER => true,
            CURLOPT_NOBODY => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; ForumDiagnostics/1.0)',
        ]);
        $githubOk = curl_exec($ch) !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) < 500;
        if (!$githubOk) {
            $githubError = curl_error($ch) ?: ('HTTP ' . curl_getinfo($ch, CURLINFO_HTTP_CODE));
        }
        curl_close($ch);
    } elseif (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => ['timeout' => 15, 'method' => 'HEAD'], 'https' => ['timeout' => 15, 'method' => 'HEAD']]);
        $headers = @get_headers($testUrl, 0, $ctx);
        if ($headers && !str_contains(implode("\n", $headers), ' 5')) {
            $githubOk = true;
        } else {
            $githubError = 'Unable to reach GitHub via file_get_contents';
        }
    } else {
        $githubError = 'No outbound HTTP transport available (need curl or allow_url_fopen)';
    }
    $diag['github_reachable'] = $githubOk;
    $diag['github_error'] = $githubError;

    $diag['can_install'] = $diag['zip'] && ($diag['curl'] || $diag['allow_url_fopen']) && $githubOk;

    $recommendations = [];
    if (!$diag['zip']) {
        $recommendations[] = 'Enable the PHP <code>zip</code> extension so packages can be extracted.';
    }
    if (!$diag['curl'] && !$diag['allow_url_fopen']) {
        $recommendations[] = 'Enable <code>curl</code> or set <code>allow_url_fopen = On</code> so the server can download packages.';
    }
    if (!$githubOk) {
        $recommendations[] = 'The server cannot reach GitHub (' . escape($githubError) . '). Outbound HTTPS is required for one-click install.';
    }
    if ($diag['git']) {
        $recommendations[] = 'Git is available — installs will use it directly.';
    } elseif ($diag['can_install']) {
        $recommendations[] = t('all_requirements_met');
    }
    if ($diag['display_errors']) {
        $recommendations[] = t('rec_display_errors');
    }
    if ($diag['expose_php']) {
        $recommendations[] = t('rec_expose_php');
    }

    include __DIR__ . '/../../../views/admin_diagnostics.php';
    return true;
}
