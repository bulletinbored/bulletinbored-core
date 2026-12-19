<?php

require_once __DIR__ . '/../../../lib/DatabaseBackup.php';

function handle_admin_diagnostics_get(): \Bulletin\Response|bool
{
    global $config, $pdo;
    $canSettings = bb_user_can('settings.manage');
    $canBackups = bb_user_can('backups.manage');
    if (!$canSettings && !$canBackups) {
        throw new \Bulletin\ForbiddenException('Not authorized');
    }

    $cleanupMessage = '';
    $cleanupRemoved = null;
    $backupMessage = '';
    $backupError = '';
    $backupsDir = bb_backup_default_dir();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $postAction = isset($_POST['cleanup_uploads']) ? 'cleanup_uploads'
            : (isset($_POST['delete_backup']) ? 'delete_backup'
            : (isset($_POST['prune_backups']) ? 'prune_backups' : ''));
        if ($postAction !== '') {
            if (!csrf_validate_request()) {
                throw new \Bulletin\ForbiddenException('CSRF token invalid');
            }
            $rateAction = $postAction === 'cleanup_uploads' ? 'admin_cleanup_uploads' : 'admin_backups';
            if (!rate_limit($rateAction, 10, 3600, (string)($_SESSION['user_id'] ?? 0))) {
                throw new \Bulletin\TooManyRequestsException('You are performing backup/cleanup actions too fast. Please try again later.');
            }
            if ($postAction === 'cleanup_uploads') {
                if (!$canSettings) {
                    throw new \Bulletin\ForbiddenException('Not authorized');
                }
                if ($pdo instanceof PDO) {
                    $cleanupRemoved = bb_cleanup_orphan_uploads($pdo);
                    $cleanupMessage = t('orphan_uploads_cleaned') . ': ' . $cleanupRemoved;
                    log_admin_action('uploads_cleanup', ['removed' => $cleanupRemoved]);
                }
            } elseif ($postAction === 'delete_backup') {
                if (!$canBackups) {
                    throw new \Bulletin\ForbiddenException('Not authorized');
                }
                $backupName = trim((string)($_POST['backup_name'] ?? ''));
                if ($backupName !== '' && bb_backup_delete_entry($backupsDir, $backupName)) {
                    $backupMessage = t('backup_deleted') . ': ' . basename($backupName);
                    log_admin_action('backup_delete', ['backup' => basename($backupName)]);
                } else {
                    $backupError = t('backup_delete_failed');
                }
            } elseif ($postAction === 'prune_backups') {
                if (!$canBackups) {
                    throw new \Bulletin\ForbiddenException('Not authorized');
                }
                $keepCount = (int)($config['backup_retention_count'] ?? 5);
                $keepDays = (int)($config['backup_retention_days'] ?? 30);
                $pruned = bb_backup_prune($backupsDir, $keepCount, $keepDays);
                $backupMessage = t('backup_pruned', ['n' => count($pruned['removed']), 'bytes' => number_format((int)$pruned['freed_bytes'])]);
                log_admin_action('backup_prune', ['removed' => count($pruned['removed']), 'freed' => $pruned['freed_bytes']]);
            }
        }
    }
    $orphanUploads = ($pdo instanceof PDO) ? bb_find_orphan_uploads($pdo) : ['files' => [], 'rows' => [], 'bytes' => 0];
    $backups = bb_backup_list_all($backupsDir);
    $backupUsage = bb_backup_usage($backupsDir);
    $backupRetentionCount = max(1, (int)($config['backup_retention_count'] ?? 5));
    $backupRetentionDays = max(1, (int)($config['backup_retention_days'] ?? 30));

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


function handle_admin_backup_download(): \Bulletin\Response|bool
{
    bb_require_permission('backups.manage');
    $backupsDir = bb_backup_default_dir();
    $entry = bb_backup_find($backupsDir, (string)($_GET['file'] ?? ''));
    if ($entry === null) {
        throw new \Bulletin\NotFoundException('Backup not found');
    }
    $downloadName = $entry['name'];
    $filePath = $entry['path'];
    $isZip = false;
    if ($entry['type'] === 'core') {
        if (!class_exists('ZipArchive')) {
            throw new \Bulletin\NotFoundException('ZIP extension required to download core backups');
        }
        $tmpBase = tempnam(sys_get_temp_dir(), 'bbbackup');
        if ($tmpBase === false) {
            throw new \Bulletin\NotFoundException('Could not allocate temporary archive');
        }
        @unlink($tmpBase);
        $tmpZip = $tmpBase . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpZip);
            throw new \Bulletin\NotFoundException('Could not package core backup');
        }
        $baseLen = strlen(rtrim($filePath, '/')) + 1;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($filePath, FilesystemIterator::SKIP_DOTS)
        );
        $added = true;
        foreach ($it as $file) {
            if ($file->isFile() && !$file->isLink()) {
                $relative = str_replace('\\', '/', substr($file->getPathname(), $baseLen));
                if (!$zip->addFile($file->getPathname(), $relative)) {
                    $added = false;
                    break;
                }
            }
        }
        if (!$added || !$zip->close()) {
            @unlink($tmpZip);
            throw new \Bulletin\NotFoundException('Could not package core backup');
        }
        $filePath = $tmpZip;
        $downloadName = $entry['name'] . '.zip';
        $isZip = true;
    }
    if (!is_file($filePath) || (int)@filesize($filePath) <= 0) {
        if ($isZip) {
            @unlink($filePath);
        }
        throw new \Bulletin\NotFoundException('Backup file not found');
    }
    $safeName = preg_replace('/[\x00-\x1F\x7F\r\n"]/', '', basename($downloadName)) ?: 'backup.bin';
    if (!headers_sent()) {
        header('Content-Type: application/octet-stream');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . (string)filesize($filePath));
        header('Cache-Control: private, no-store');
    }
    readfile($filePath);
    if ($isZip) {
        @unlink($filePath);
    }
    exit;
}
