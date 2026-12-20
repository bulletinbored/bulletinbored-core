<?php

/**
 * Email sending (SMTP and PHP mail()).
 *
 * The SMTP client is intentionally dependency-free (shared hosting often has no
 * Composer), but it follows the protocol instead of hoping for the best: every
 * server reply is read completely — including multi-line replies — and its
 * status code is checked before the next command is sent. A rejected
 * recipient, a refused message body or an expired timeout all make send_email()
 * return false instead of reporting a delivery that never happened.
 */

/**
 * Read one complete SMTP reply.
 *
 * SMTP replies can span several lines ("250-first\r\n250 second\r\n"): the code
 * is repeated on each line and the final line uses a space after the code.
 * Returns ['code' => int, 'text' => string] or null on I/O error, timeout or a
 * malformed reply.
 */
function bb_smtp_read_response($fp, int $timeout): ?array
{
    $text = '';
    $code = null;
    $deadline = microtime(true) + max(1, $timeout);

    while (true) {
        $line = fgets($fp, 2048);
        if ($line === false) {
            return null;
        }

        $meta = stream_get_meta_data($fp);
        if (!empty($meta['timed_out']) || !empty($meta['eof'])) {
            return null;
        }

        $text .= $line;
        // A server must not send megabytes of reply text; treat that as a
        // protocol error instead of buffering forever.
        if (strlen($text) > 65536) {
            return null;
        }

        if (!preg_match('/^(\d{3})([ -])(.*)$/s', rtrim($line, "\r\n"), $m)) {
            return null;
        }

        $code = (int)$m[1];

        if ($m[2] === ' ') {
            return ['code' => $code, 'text' => rtrim($text, "\r\n")];
        }

        if (microtime(true) > $deadline) {
            return null;
        }
    }
}

/**
 * Send one SMTP command and assert the expected reply code(s).
 * Returns the reply array, or null when the server refuses or times out.
 */
function bb_smtp_command($fp, string $command, array $expected, int $timeout, string $stage): ?array
{
    if (@fwrite($fp, $command . "\r\n") !== strlen($command) + 2) {
        error_log("SMTP {$stage}: write failed");
        return null;
    }

    $response = bb_smtp_read_response($fp, $timeout);
    if ($response === null) {
        error_log("SMTP {$stage}: no/invalid response");
        return null;
    }

    if (!in_array($response['code'], $expected, true)) {
        error_log("SMTP {$stage}: unexpected reply {$response['code']} ({$response['text']})");
        return null;
    }

    return $response;
}

/**
 * Apply SMTP transparency (dot-stuffing) and CRLF line endings to a message
 * body: a line consisting of a single "." would otherwise terminate DATA.
 */
function bb_smtp_dot_stuff(string $body): string
{
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    $lines = explode("\n", $body);
    foreach ($lines as $i => $line) {
        if ($line !== '' && $line[0] === '.') {
            $lines[$i] = '.' . $line;
        }
    }
    return implode("\r\n", $lines);
}

/**
 * Deliver a message over SMTP. Returns true only when the server accepted the
 * message body (final 250 after DATA).
 */
function bb_smtp_send(array $config, string $to, string $subject, string $htmlBody, string $from, string $fromName): bool
{
    $host = trim((string)($config['mail_host'] ?? 'localhost'));
    $port = (int)($config['mail_port'] ?? 25);
    $username = (string)($config['mail_username'] ?? '');
    $password = (string)($config['mail_password'] ?? '');
    $secure = strtolower(trim((string)($config['mail_secure'] ?? '')));
    $timeout = (int)($config['mail_timeout'] ?? 10);
    if ($timeout <= 0) {
        $timeout = 10;
    }

    if ($host === '') {
        error_log('SMTP: no host configured');
        return false;
    }
    if ($port < 1 || $port > 65535) {
        error_log('SMTP: invalid port ' . $port);
        return false;
    }

    $connectHost = $secure === 'ssl' ? 'ssl://' . $host : $host;

    $fp = @fsockopen($connectHost, $port, $errno, $errstr, $timeout);
    if (!$fp) {
        error_log("SMTP connect failed: {$errstr} ({$errno})");
        return false;
    }
    stream_set_timeout($fp, $timeout);

    $clientName = php_uname('n') ?: 'localhost';

    // Greeting
    $greeting = bb_smtp_read_response($fp, $timeout);
    if ($greeting === null || $greeting['code'] !== 220) {
        error_log('SMTP greeting rejected: ' . ($greeting['text'] ?? 'no response'));
        fclose($fp);
        return false;
    }

    // EHLO, falling back to HELO for servers that do not implement ESMTP.
    $hello = bb_smtp_command($fp, 'EHLO ' . $clientName, [250], $timeout, 'EHLO');
    if ($hello === null) {
        $hello = bb_smtp_command($fp, 'HELO ' . $clientName, [250], $timeout, 'HELO');
        if ($hello === null) {
            fclose($fp);
            return false;
        }
    }

    if ($secure === 'tls') {
        if (bb_smtp_command($fp, 'STARTTLS', [220], $timeout, 'STARTTLS') === null) {
            fclose($fp);
            return false;
        }
        $crypto = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($crypto !== true) {
            error_log('SMTP STARTTLS failed');
            fclose($fp);
            return false;
        }
        // The session state is discarded after STARTTLS: EHLO must be repeated.
        if (bb_smtp_command($fp, 'EHLO ' . $clientName, [250], $timeout, 'EHLO (post-TLS)') === null) {
            fclose($fp);
            return false;
        }
    }

    if ($username !== '' && $password !== '') {
        // Base64 is not encryption: without TLS the credentials cross the
        // network in clear. Refuse when the administrator asked for that
        // guarantee, otherwise warn loudly instead of failing silently.
        if ($secure !== 'tls' && $secure !== 'ssl') {
            if (!empty($config['mail_require_tls_for_auth'])) {
                error_log('SMTP: refusing to authenticate over an unencrypted connection (mail_require_tls_for_auth is enabled)');
                fclose($fp);
                return false;
            }
            error_log('SMTP WARNING: authenticating over an unencrypted connection; the password is only base64-encoded. Set mail_secure to "tls" (STARTTLS) or "ssl", or enable mail_require_tls_for_auth to refuse this.');
        }
        if (bb_smtp_command($fp, 'AUTH LOGIN', [334], $timeout, 'AUTH LOGIN') === null) {
            fclose($fp);
            return false;
        }
        if (bb_smtp_command($fp, base64_encode($username), [334], $timeout, 'AUTH username') === null) {
            fclose($fp);
            return false;
        }
        if (bb_smtp_command($fp, base64_encode($password), [235], $timeout, 'AUTH password') === null) {
            fclose($fp);
            return false;
        }
    }

    if (bb_smtp_command($fp, 'MAIL FROM:<' . $from . '>', [250], $timeout, 'MAIL FROM') === null) {
        fclose($fp);
        return false;
    }
    // 251 = user not local, will forward.
    if (bb_smtp_command($fp, 'RCPT TO:<' . $to . '>', [250, 251], $timeout, 'RCPT TO') === null) {
        fclose($fp);
        return false;
    }
    if (bb_smtp_command($fp, 'DATA', [354], $timeout, 'DATA') === null) {
        fclose($fp);
        return false;
    }

    $hostForId = str_contains($from, '@') ? substr($from, strpos($from, '@') + 1) : 'localhost';
    $headers = 'Date: ' . date('r') . "\r\n";
    $headers .= 'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $hostForId . ">\r\n";
    $headers .= 'Subject: =?UTF-8?B?' . base64_encode($subject) . "?=\r\n";
    $headers .= 'From: ' . $fromName . ' <' . $from . ">\r\n";
    $headers .= 'To: ' . $to . "\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "Content-Transfer-Encoding: 8bit\r\n";

    $payload = bb_smtp_dot_stuff($headers . "\r\n" . $htmlBody) . "\r\n.\r\n";

    if (@fwrite($fp, $payload) !== strlen($payload)) {
        error_log('SMTP DATA: write failed');
        fclose($fp);
        return false;
    }

    $accepted = bb_smtp_read_response($fp, $timeout);
    if ($accepted === null || $accepted['code'] !== 250) {
        error_log('SMTP DATA: message not accepted: ' . ($accepted['text'] ?? 'no response'));
        // Best effort: tell the server we are done before closing.
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        return false;
    }

    // QUIT is polite but not required: a failure here must not turn a
    // successfully accepted message into an error.
    if (bb_smtp_command($fp, 'QUIT', [221], $timeout, 'QUIT') === null) {
        @fwrite($fp, "QUIT\r\n");
    }
    fclose($fp);
    return true;
}

/**
 * Accept only simple CSS colour values from a theme stylesheet so arbitrary
 * CSS cannot be injected into the e-mail markup.
 */
function bb_email_safe_color(?string $value, string $fallback): string
{
    $value = trim((string)$value);
    if ($value === '') {
        return $fallback;
    }
    if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $value)) {
        return $value;
    }
    if (preg_match('/^(?:rgb|rgba|hsl|hsla)\(\s*[0-9.%,\s\/]+\)$/i', $value)) {
        return $value;
    }
    if (preg_match('/^[a-zA-Z]{3,20}$/', $value)) {
        return $value;
    }
    return $fallback;
}

/**
 * Read the palette of the active frontend theme (CSS custom properties). Falls
 * back to the default freshbored palette when no theme stylesheet is available.
 *
 * @return array<string, string>
 */
function bb_email_theme_palette(): array
{
    $palette = [
        'brand' => '#550296',
        'brand_dark' => '#3d046f',
        'brand_bright' => '#7a04d4',
        'brand_soft' => '#f4eafb',
        'bg' => '#f4f5fa',
        'surface' => '#ffffff',
        'text' => '#1c1e2e',
        'muted' => '#646881',
        'border' => '#e5e7f0',
    ];

    $css = '';
    $app = App::getInstance();
    $themeManager = $app->themeManager ?? null;
    if (is_object($themeManager) && method_exists($themeManager, 'getCssPath')) {
        try {
            $path = $themeManager->getCssPath();
            if (is_string($path) && $path !== '' && is_file($path)) {
                $css = (string)@file_get_contents($path);
            }
        } catch (\Throwable $e) {
        }
    }
    if ($css === '') {
        $themeName = '';
        $manifestFile = (string)($app->config['theme_manifest'] ?? '');
        if ($manifestFile !== '' && is_file($manifestFile)) {
            $manifest = json_decode((string)@file_get_contents($manifestFile), true);
            if (is_array($manifest) && !empty($manifest['active'])) {
                $themeName = (string)$manifest['active'];
            }
        }
        if ($themeName === '') {
            $themeName = (string)($app->config['theme'] ?? 'freshbored');
        }
        $themeName = basename($themeName);
        if ($themeName === '') {
            $themeName = 'freshbored';
        }
        $path = dirname(__DIR__, 2) . '/themes/' . $themeName . '/style.css';
        if (is_file($path)) {
            $css = (string)@file_get_contents($path);
        }
    }
    if ($css === '') {
        return $palette;
    }

    $vars = [];
    // Prefer the light :root palette; themes such as freshbored also override
    // these tokens inside html.social-mode, which must not leak into e-mails.
    if (preg_match_all('/([^{}]+)\{([^{}]*)\}/s', $css, $blocks, PREG_SET_ORDER)) {
        foreach ($blocks as $block) {
            $selector = trim($block[1]);
            if (!preg_match('/(?:^|,)\s*(?:html)?:root\b/i', $selector)) {
                continue;
            }
            if (preg_match_all('/--([A-Za-z0-9_-]+)\s*:\s*([^;{}]+)\s*;/', $block[2], $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $name = strtolower($match[1]);
                    $value = trim($match[2]);
                    if ($value !== '' && stripos($value, 'var(') === false) {
                        $vars[$name] = $value;
                    }
                }
            }
        }
    }
    if ($vars === [] && preg_match_all('/--([A-Za-z0-9_-]+)\s*:\s*([^;{}]+)\s*;/', $css, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            $name = strtolower($match[1]);
            $value = trim($match[2]);
            if (!isset($vars[$name]) && $value !== '' && stripos($value, 'var(') === false) {
                $vars[$name] = $value;
            }
        }
    }

    $pick = function (array $names, string $fallback) use ($vars): string {
        foreach ($names as $name) {
            if (isset($vars[$name])) {
                $safe = bb_email_safe_color($vars[$name], '');
                if ($safe !== '') {
                    return $safe;
                }
            }
        }
        return $fallback;
    };

    $palette['brand'] = $pick(['fb-brand', 'brand', 'primary', 'primary-color', 'accent', 'theme-primary'], $palette['brand']);
    $palette['brand_dark'] = $pick(['fb-brand-dark', 'brand-dark', 'primary-dark', 'primary-dark-color'], $palette['brand_dark']);
    $palette['brand_bright'] = $pick(['fb-brand-bright', 'brand-bright', 'primary-bright'], $palette['brand_bright']);
    $palette['brand_soft'] = $pick(['fb-brand-soft', 'brand-soft', 'primary-soft'], $palette['brand_soft']);
    $palette['bg'] = $pick(['fb-bg', 'bg', 'background', 'body-bg'], $palette['bg']);
    $palette['surface'] = $pick(['fb-surface', 'surface', 'card-bg'], $palette['surface']);
    $palette['text'] = $pick(['fb-text', 'text', 'foreground'], $palette['text']);
    $palette['muted'] = $pick(['fb-muted', 'muted', 'text-muted'], $palette['muted']);
    $palette['border'] = $pick(['fb-border', 'border', 'border-color'], $palette['border']);

    return $palette;
}

/**
 * Turn a site asset path (e.g. /uploads/logo.png) into an absolute URL usable
 * by e-mail clients. Absolute URLs are returned unchanged.
 */
function bb_email_absolute_asset_url(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $url)) {
        return $url;
    }

    $canonical = function_exists('bb_app_url') ? bb_app_url() : null;
    if ($canonical === null) {
        $config = App::getInstance()->config;
        $candidate = trim((string)($config['app_url'] ?? $config['base_url'] ?? ''));
        if ($candidate !== '' && preg_match('#^https?://#i', $candidate)) {
            $canonical = rtrim($candidate, '/');
        }
    }
    if ($canonical === null) {
        $scheme = (function_exists('request_is_https') && request_is_https()) ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');
        $host = preg_replace('/[\x00-\x1F\x7F\r\n\/]/', '', (string)$host);
        $basePath = function_exists('base_url') ? base_url() : '';
        $canonical = $scheme . '://' . $host . $basePath;
    }
    if (str_starts_with($url, '//')) {
        $scheme = parse_url($canonical, PHP_URL_SCHEME) ?: 'https';
        return $scheme . ':' . $url;
    }
    if ($url[0] !== '/') {
        $url = '/' . $url;
    }
    return rtrim($canonical, '/') . $url;
}

function send_email($to, $subject, $body) {
    if ($to === '' || preg_match('/[\r\n]/', $to)) {
        error_log("send_email: invalid recipient address");
        return false;
    }

    $filtered = filter_var($to, FILTER_VALIDATE_EMAIL);
    if ($filtered === false) {
        error_log("send_email: email validation failed for: " . substr($to, 0, 50));
        return false;
    }
    $to = $filtered;

    $config = App::getInstance()->config;

    $mailFrom = $config['mail_from'] ?? '';
    $mailFromName = $config['mail_from_name'] ?? '';

    $filteredFrom = filter_var($mailFrom, FILTER_VALIDATE_EMAIL);
    if ($mailFrom === '' || $filteredFrom === false) {
        error_log("send_email: invalid mail_from address");
        return false;
    }
    $mailFrom = $filteredFrom;
    if (preg_match('/[\r\n]/', $mailFromName)) {
        error_log("send_email: invalid mail_from_name");
        return false;
    }

    $headers = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "From: {$mailFromName} <{$mailFrom}>\r\n";
    $headers .= "X-Mailer: bulletinbored/1.0\r\n";

    $palette = bb_email_theme_palette();
    $brand = $palette['brand'];
    $brandDark = $palette['brand_dark'];
    $brandBright = $palette['brand_bright'];
    $brandSoft = $palette['brand_soft'];
    $pageBg = $palette['bg'];
    $surface = $palette['surface'];
    $text = $palette['text'];
    $muted = $palette['muted'];
    $border = $palette['border'];

    $siteName = render_site_name($config['site_name'] ?? 'bulletinbored');
    $siteNamePlain = strip_tags((string)$siteName);

    $siteLogoHtml = '';
    if (!empty($config['site_logo'])) {
        $logoUrl = bb_email_absolute_asset_url((string)$config['site_logo']);
        if ($logoUrl !== '') {
            $siteLogoHtml = '<div style="margin-bottom:10px;"><img src="' . escape($logoUrl) . '" alt="' . escape($siteNamePlain) . '" style="max-height:48px;width:auto;vertical-align:middle;border:0;"></div>';
        }
    }

    // Give plain links generated from translation templates the theme colour
    // inline as well, because several e-mail clients strip <style> rules.
    $body = preg_replace(
        '/<a\s+(?![^>]*\bstyle=)/i',
        '<a style="color:' . $brand . ';font-weight:600;text-decoration:underline;" ',
        (string)$body
    );

    $htmlBody = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
        body { font-family: Arial, sans-serif; background: ' . $pageBg . '; color: ' . $text . '; margin: 0; padding: 20px; }
        .container { max-width: 600px; margin: 0 auto; background: ' . $surface . '; border: 1px solid ' . $border . '; border-radius: 10px; overflow: hidden; }
        .header { background-color: ' . $brand . '; background: linear-gradient(135deg, ' . $brandBright . ', ' . $brandDark . '); color: #ffffff; padding: 24px 20px; text-align: center; }
        .header h2 { margin: 0; color: #ffffff; font-size: 22px; }
        .content { padding: 30px; color: ' . $text . '; line-height: 1.6; }
        .content a { color: ' . $brand . '; }
        .content blockquote { margin: 16px 0; padding: 12px 16px; background: ' . $brandSoft . '; border-left: 4px solid ' . $brand . '; color: ' . $text . '; }
        .footer { background: ' . $pageBg . '; border-top: 1px solid ' . $border . '; padding: 15px; text-align: center; font-size: 12px; color: ' . $muted . '; }
        .btn { display: inline-block; padding: 10px 20px; background: ' . $brand . '; color: #ffffff; text-decoration: none; border-radius: 5px; }
    </style></head><body style="background: ' . $pageBg . '; color: ' . $text . ';">
    <div class="container" style="background: ' . $surface . '; border-color: ' . $border . ';">
        <div class="header" style="background-color: ' . $brand . '; background: linear-gradient(135deg, ' . $brandBright . ', ' . $brandDark . '); color: #ffffff;">' . $siteLogoHtml . '<h2 style="margin:0;color:#ffffff;">' . $siteName . '</h2></div>
        <div class="content" style="color: ' . $text . ';">' . $body . '</div>
        <div class="footer" style="background: ' . $pageBg . '; color: ' . $muted . '; border-top-color: ' . $border . ';">&copy; ' . date('Y') . ' ' . $siteName . '</div>
    </div></body></html>';

    if (($config['mail_method'] ?? 'mail') === 'smtp') {
        return bb_smtp_send($config, $to, (string)$subject, $htmlBody, $mailFrom, (string)$mailFromName);
    }

    $envelope = '-f' . $mailFrom;
    return @mail($to, '=?UTF-8?B?'.base64_encode($subject).'?=', $htmlBody, $headers, $envelope);
}


/**
 * Whether the email_queue table has the atomic-claim/backoff columns.
 */
function email_queue_hardened(PDO $pdo): bool
{
    static $cache = [];
    $key = spl_object_id($pdo);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_queue' AND COLUMN_NAME IN ('claimed_at','available_at')");
            $stmt->execute();
            $cache[$key] = (int)$stmt->fetchColumn() === 2;
        } else {
            $stmt = $pdo->query("PRAGMA table_info(email_queue)");
            $cols = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $cols[(string)($row['name'] ?? '')] = true;
            }
            $cache[$key] = isset($cols['claimed_at'], $cols['available_at']);
        }
    } catch (\Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

/**
 * Enqueue an email for deferred delivery. Falls back to direct sending when the
 * queue table is not available (legacy/minimal schemas). Processing is always
 * scheduled after a successful enqueue, so verification/reset emails are not
 * left waiting for an unrelated notification event.
 */
function queue_email($to, $subject, $body): bool
{
    if ($to === '' || preg_match('/[\r\n]/', (string)$to) || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        error_log('queue_email: invalid recipient address');
        return false;
    }
    $pdo = App::getInstance()->pdo ?? null;
    if (!$pdo instanceof PDO) {
        return send_email($to, $subject, $body);
    }
    try {
        $pdo->prepare("INSERT INTO email_queue (to_email, subject, body, status, attempts, created_at) VALUES (?, ?, ?, 'pending', 0, ?)")
            ->execute([$to, (string)$subject, (string)$body, date('Y-m-d H:i:s')]);
    } catch (\Throwable $e) {
        // Queue unavailable: keep the previous behaviour instead of losing mail.
        return send_email($to, $subject, $body);
    }
    bb_schedule_email_queue_processing();
    return true;
}

/**
 * Process a small batch of queued emails. Safe to call opportunistically on
 * every request; cron can call it with a larger limit.
 *
 * Messages are claimed atomically (single UPDATE pending -> processing), so two
 * concurrent workers never send the same row twice. Successful messages are
 * deleted immediately so tokens/links are not retained in clear text; failed
 * messages use exponential backoff and are purged after the retention window.
 *
 * @param callable|null $sender Optional sender override for tests; defaults to send_email().
 */
function process_email_queue(int $limit = 5, ?callable $sender = null): int
{
    $pdo = App::getInstance()->pdo ?? null;
    if (!$pdo instanceof PDO) {
        return 0;
    }
    $send = $sender ?? 'send_email';
    $limit = max(1, min(500, $limit));
    $sent = 0;
    $now = time();

    if (email_queue_hardened($pdo)) {
        $nowSql = date('Y-m-d H:i:s', $now);
        try {
            // Recover rows whose worker crashed while claiming them. Rows that
            // already reached the max attempt budget must become failed (with
            // their sensitive body cleared), not pending where they would be
            // invisible to both the selector and the cleanup sweep forever.
            $stale = date('Y-m-d H:i:s', $now - 900);
            $pdo->prepare("UPDATE email_queue SET status = 'failed', body = '', last_error = ?, claimed_at = NULL, available_at = NULL WHERE status = 'processing' AND attempts >= 5 AND (claimed_at IS NULL OR claimed_at < ?)")
                ->execute(['worker interrupted after max attempts', $stale]);
            $pdo->prepare("UPDATE email_queue SET status = 'pending', claimed_at = NULL WHERE status = 'processing' AND attempts < 5 AND (claimed_at IS NULL OR claimed_at < ?)")
                ->execute([$stale]);
            // Also normalise any legacy pending rows that already exhausted attempts.
            $pdo->prepare("UPDATE email_queue SET status = 'failed', body = '', last_error = ?, claimed_at = NULL, available_at = NULL WHERE status = 'pending' AND attempts >= 5")
                ->execute(['max attempts reached']);
            $stmt = $pdo->prepare("SELECT id, attempts FROM email_queue WHERE status = 'pending' AND attempts < 5 AND (available_at IS NULL OR available_at <= ?) ORDER BY id ASC LIMIT {$limit}");
            $stmt->execute([$nowSql]);
            $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return 0;
        }
        foreach ($candidates as $candidate) {
            $id = (int)$candidate['id'];
            try {
                // Compute the claim timestamp per message: a long-running cron
                // batch must not mark later messages as older than they are.
                $claimNowSql = date('Y-m-d H:i:s');
                $claim = $pdo->prepare("UPDATE email_queue SET status = 'processing', claimed_at = ?, attempts = attempts + 1 WHERE id = ? AND status = 'pending' AND attempts < 5 AND (available_at IS NULL OR available_at <= ?)");
                $claim->execute([$claimNowSql, $id, $claimNowSql]);
                if ($claim->rowCount() !== 1) {
                    continue;
                }
                $rowStmt = $pdo->prepare("SELECT * FROM email_queue WHERE id = ?");
                $rowStmt->execute([$id]);
                $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
                if (!is_array($row)) {
                    continue;
                }
                $ok = (bool)$send($row['to_email'], $row['subject'], $row['body']);
                if ($ok) {
                    // Delete on success: no token/verification link left in DB.
                    $pdo->prepare("DELETE FROM email_queue WHERE id = ?")->execute([$id]);
                    $sent++;
                } else {
                    $attempts = (int)($row['attempts'] ?? 1);
                    if ($attempts >= 5) {
                        $pdo->prepare("UPDATE email_queue SET status = 'failed', body = '', last_error = ?, claimed_at = NULL, available_at = NULL WHERE id = ?")
                            ->execute(['send_email returned false', $id]);
                    } else {
                        $delay = min(3600, 30 * (2 ** max(0, $attempts - 1)));
                        $available = date('Y-m-d H:i:s', time() + $delay);
                        $pdo->prepare("UPDATE email_queue SET status = 'pending', body = CASE WHEN attempts >= 5 THEN '' ELSE body END, last_error = ?, claimed_at = NULL, available_at = ? WHERE id = ?")
                            ->execute(['send_email returned false', $available, $id]);
                    }
                }
            } catch (\Throwable $e) {
                error_log('process_email_queue: ' . $e->getMessage());
            }
        }

        // Periodic privacy cleanup of retained non-pending rows.
        try {
            $config = App::getInstance()->config;
            $days = max(1, (int)($config['email_queue_retention_days'] ?? 7));
            $cutoff = date('Y-m-d H:i:s', $now - ($days * 86400));
            $pdo->prepare("DELETE FROM email_queue WHERE status IN ('sent', 'failed') AND created_at < ?")->execute([$cutoff]);
        } catch (\Throwable $e) {
        }
        return $sent;
    }

    // Legacy table without claimed_at/available_at (pre-migration/minimal schema).
    try {
        $stmt = $pdo->prepare("SELECT id FROM email_queue WHERE status = 'pending' AND attempts < 5 ORDER BY id ASC LIMIT {$limit}");
        $stmt->execute();
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (\Throwable $e) {
        return 0;
    }
    foreach ($ids as $id) {
        try {
            $claim = $pdo->prepare("UPDATE email_queue SET status = 'processing' WHERE id = ? AND status = 'pending'");
            $claim->execute([$id]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $rowStmt = $pdo->prepare("SELECT * FROM email_queue WHERE id = ?");
            $rowStmt->execute([$id]);
            $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                continue;
            }
            $ok = (bool)$send($row['to_email'], $row['subject'], $row['body']);
            if ($ok) {
                $pdo->prepare("DELETE FROM email_queue WHERE id = ?")->execute([$id]);
                $sent++;
            } else {
                $pdo->prepare("UPDATE email_queue SET status = CASE WHEN attempts + 1 >= 5 THEN 'failed' ELSE 'pending' END, attempts = attempts + 1, last_error = ? WHERE id = ?")
                    ->execute(['send_email returned false', $id]);
            }
        } catch (\Throwable $e) {
            error_log('process_email_queue: ' . $e->getMessage());
        }
    }
    return $sent;
}

/**
 * Register opportunistic queue processing after the HTTP response when possible.
 */
function bb_schedule_email_queue_processing(int $limit = 5): void
{
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;
    register_shutdown_function(function () use ($limit): void {
        try {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            process_email_queue($limit);
        } catch (\Throwable $e) {
            // Never let mail delivery failures affect the request lifecycle.
        }
    });
}

/**
 * Periodic opportunistic processing for leftovers (e.g. after a crash or a
 * failed attempt): at most one small batch per minute across requests.
 */
function bb_maybe_process_email_queue_periodic(int $limit = 5): void
{
    try {
        $root = dirname(__DIR__, 2);
        $stateFile = $root . '/data/email_queue_state.json';
        $last = is_file($stateFile) ? (int)@file_get_contents($stateFile) : 0;
        if (time() - $last < 60) {
            return;
        }
        @file_put_contents($stateFile, (string)time(), LOCK_EX);
        process_email_queue($limit);
    } catch (\Throwable $e) {
        // Queue maintenance must never affect request handling.
    }
}
