<?php

require_once __DIR__ . '/App.php';

function generate_csp_nonce(): string {
    $app = App::getInstance();
    if (empty($app->cspNonce)) {
        $app->cspNonce = base64_encode(random_bytes(18));
    }
    return $app->cspNonce;
}

function csp_nonce(): string {
    return generate_csp_nonce();
}

/**
 * Build the HSTS header value from configuration, or null when HSTS is disabled.
 *
 * includeSubDomains is opt-IN (config: hsts_include_subdomains = true). It
 * binds every subdomain of the domain to HTTPS for the whole max-age, so a
 * forum installed on "forum.example.com" would also break "shop.example.com"
 * if that host has no valid certificate. The main host is protected by
 * max-age alone, which is what a stock installation gets.
 * hsts_max_age = 0 disables HSTS entirely, for example while a certificate is
 * being rolled out.
 */
function build_hsts_header(array $config = []): ?string
{
    $maxAge = $config['hsts_max_age'] ?? 31536000;
    if (!is_numeric($maxAge)) {
        $maxAge = 31536000;
    }
    $maxAge = (int)$maxAge;
    if ($maxAge <= 0) {
        return null;
    }
    $header = 'max-age=' . $maxAge;
    if (!empty($config['hsts_include_subdomains'])) {
        $header .= '; includeSubDomains';
    }
    return $header;
}

/**
 * Sanitize extra CSP origins configured by extensions (e.g. privacybored
 * analytics services enabled after consent). Only bare HTTPS/WSS origins are
 * accepted: paths, wildcards in the scheme and inline keywords are rejected so
 * a configuration mistake cannot weaken the policy with script-src unsafe-inline.
 *
 * @param mixed $origins
 * @return string[]
 */
function bb_csp_clean_origins(mixed $origins): array
{
    if (!is_array($origins)) {
        return [];
    }
    $clean = [];
    foreach ($origins as $origin) {
        if (!is_string($origin)) {
            continue;
        }
        $origin = trim($origin);
        if ($origin === '' || !preg_match('#^(https|wss)://[a-z0-9*.-]+(?::\d+)?$#i', $origin)) {
            continue;
        }
        $origin = strtolower($origin);
        if (!in_array($origin, $clean, true)) {
            $clean[] = $origin;
        }
    }
    return $clean;
}

/**
 * Build the extra-origin suffix for one CSP directive.
 */
function bb_csp_directive_suffix(array $extra, string $directive): string
{
    $origins = bb_csp_clean_origins($extra[$directive] ?? []);
    return $origins === [] ? '' : ' ' . implode(' ', $origins);
}

/**
 * Send the security headers.
 *
 * @param string    $nonce  CSP nonce.
 * @param array     $config Forum configuration (HSTS settings, optional csp_extra).
 * @param bool|null $isHttps Whether the visitor is on HTTPS. Pass the value
 *                           already resolved through trusted proxies: behind a
 *                           reverse proxy PHP sees plain HTTP, so detecting it
 *                           here would silently drop HSTS on those hosts.
 */
function send_security_headers(string $nonce, array $config = [], ?bool $isHttps = null): void {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=()');
    // Only advertise HSTS over an actual HTTPS connection: sending it over
    // plain HTTP has no effect (and would be ignored by browsers anyway).
    if ($isHttps === null) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
    }
    if ($isHttps) {
        $hsts = build_hsts_header($config);
        if ($hsts !== null) {
            header('Strict-Transport-Security: ' . $hsts);
        }
    }
    if (!headers_sent()) {
        $extra = isset($config['csp_extra']) && is_array($config['csp_extra']) ? $config['csp_extra'] : [];
        $csp = "default-src 'self'; script-src 'self' 'nonce-{$nonce}' https://platform.twitter.com https://cdn.syndication.twimg.com https://challenges.cloudflare.com" . bb_csp_directive_suffix($extra, 'script-src')
            . "; style-src 'self' 'nonce-{$nonce}" . bb_csp_directive_suffix($extra, 'style-src')
            . "; style-src-attr 'unsafe-inline'; font-src 'self' data:" . bb_csp_directive_suffix($extra, 'font-src')
            . "; img-src 'self' data: https: https://*.twimg.com" . bb_csp_directive_suffix($extra, 'img-src')
            . "; media-src 'self' https:" . bb_csp_directive_suffix($extra, 'media-src')
            . "; frame-src https://www.youtube.com https://www.youtube-nocookie.com https://player.vimeo.com https://platform.twitter.com https://publish.twitter.com https://syndication.twitter.com https://www.instagram.com https://connect.facebook.net https://www.facebook.com https://facebook.com https://challenges.cloudflare.com" . bb_csp_directive_suffix($extra, 'frame-src')
            . "; connect-src 'self' https://publish.twitter.com https://platform.twitter.com https://syndication.twitter.com https://cdn.syndication.twimg.com https://challenges.cloudflare.com" . bb_csp_directive_suffix($extra, 'connect-src')
            . "; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
        header("Content-Security-Policy: {$csp}");
    }
}
