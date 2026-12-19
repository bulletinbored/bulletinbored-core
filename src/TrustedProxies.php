<?php

/**
 * TrustedProxies.php — detect client IP behind reverse proxies.
 *
 * X-Forwarded-* headers are only trusted when the request comes from a known
 * proxy (load balancer, CDN, reverse proxy).
 *
 * Supports both IPv4 and IPv6 addresses and CIDR notation.
 */

require_once __DIR__ . '/App.php';

/**
 * Is the current request served over HTTPS?
 *
 * Considers the direct connection and the forwarded headers already validated
 * by trusted_proxies_detect(). The resolved value is what HSTS and the
 * HTTPS redirect must use: behind a proxy PHP sees plain HTTP even though the
 * visitor is on HTTPS, and deciding from $_SERVER['HTTPS'] alone would drop
 * HSTS on those installations.
 *
 * @param array|null $proxyInfo Result of trusted_proxies_detect(); detected
 *                              when omitted.
 */
function request_is_https(?array $proxyInfo = null): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
        return true;
    }

    $info = $proxyInfo ?? trusted_proxies_detect();
    if (($info['forwarded_proto'] ?? null) === 'https') {
        return true;
    }
    return ($info['forwarded_ssl'] ?? null) === 'on';
}

function trusted_proxies_is_trusted(string $ip, array $trustedProxies): bool
{
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }
    foreach ($trustedProxies as $proxy) {
        if (!is_string($proxy) || $proxy === '') {
            continue;
        }
        if (str_contains($proxy, '/')) {
            if (trusted_proxies_ip_in_cidr($ip, $proxy)) {
                return true;
            }
        } elseif (hash_equals($proxy, $ip)) {
            return true;
        }
    }
    return false;
}

/**
 * Resolve the real client IP from X-Forwarded-For using a right-to-left walk.
 *
 * Entries are trusted only while the address on their right is a configured
 * trusted proxy; the first untrusted address from the right is the client.
 * Client-supplied entries further left can therefore never spoof the IP.
 */
function trusted_proxies_client_ip(): string
{
    $remoteAddr = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    if (filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
        $remoteAddr = '0.0.0.0';
    }
    $config = App::getInstance()->config;
    $trustedProxies = (array)($config['trusted_proxies'] ?? ['127.0.0.1', '::1']);
    if (!trusted_proxies_is_trusted($remoteAddr, $trustedProxies)) {
        return $remoteAddr;
    }
    if (empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return $remoteAddr;
    }

    $chain = [];
    foreach (explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']) as $candidate) {
        $candidate = trim($candidate);
        if ($candidate === '' || filter_var($candidate, FILTER_VALIDATE_IP) === false) {
            continue;
        }
        $chain[] = $candidate;
    }
    if ($chain === []) {
        return $remoteAddr;
    }
    $chain[] = $remoteAddr;
    $client = $remoteAddr;
    for ($i = count($chain) - 1; $i >= 0; $i--) {
        $ip = $chain[$i];
        if (!trusted_proxies_is_trusted($ip, $trustedProxies)) {
            $client = $ip;
            break;
        }
        if ($i > 0) {
            $client = $chain[$i - 1];
        }
    }
    return $client;
}

function trusted_proxies_detect(): array
{
    $config = App::getInstance()->config;
    $trustedProxies = (array)($config['trusted_proxies'] ?? ['127.0.0.1', '::1']);
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $isTrusted = trusted_proxies_is_trusted((string)$remoteAddr, $trustedProxies);

    $forwardedProto = null;
    if ($isTrusted && isset($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        // Only an exact, known protocol value is accepted; comma lists or
        // garbage are rejected rather than interpreted.
        $first = trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0]);
        $first = strtolower($first);
        if (in_array($first, ['http', 'https'], true)) {
            $forwardedProto = $first;
        }
    }
    $forwardedSsl = null;
    if ($isTrusted && isset($_SERVER['HTTP_X_FORWARDED_SSL'])) {
        $first = strtolower(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_SSL'])[0]));
        if (in_array($first, ['on', 'off'], true)) {
            $forwardedSsl = $first;
        }
    }
    $forwardedFor = $isTrusted && isset($_SERVER['HTTP_X_FORWARDED_FOR'])
        ? trusted_proxies_client_ip()
        : null;

    return [
        'is_trusted' => $isTrusted,
        'forwarded_proto' => $forwardedProto,
        'forwarded_ssl' => $forwardedSsl,
        'forwarded_for' => $forwardedFor,
    ];
}

/**
 * Check if an IP address is within a CIDR range.
 * Supports both IPv4 and IPv6.
 */
function trusted_proxies_ip_in_cidr(string $ip, string $cidr): bool
{
    [$subnet, $mask] = explode('/', $cidr, 2);
    $mask = (int)$mask;
    if (!filter_var($ip, FILTER_VALIDATE_IP) || !filter_var($subnet, FILTER_VALIDATE_IP)) {
        return false;
    }

    if (str_contains($ip, ':') || str_contains($subnet, ':')) {
        if (!str_contains($ip, ':') || !str_contains($subnet, ':') || $mask < 0 || $mask > 128) {
            return false;
        }
        return trusted_proxies_ipv6_in_cidr($ip, $subnet, $mask);
    }
    if (str_contains($ip, ':') || str_contains($subnet, ':') || $mask < 0 || $mask > 32) {
        return false;
    }

    return trusted_proxies_ipv4_in_cidr($ip, $subnet, $mask);
}

function trusted_proxies_ipv4_in_cidr(string $ip, string $subnet, int $mask): bool
{
    $ipLong = ip2long($ip);
    $subnetLong = ip2long($subnet);
    if ($ipLong === false || $subnetLong === false) {
        return false;
    }
    $maskLong = $mask === 0 ? 0 : (-1 << (32 - $mask));
    return ($ipLong & $maskLong) === ($subnetLong & $maskLong);
}

function trusted_proxies_ipv6_in_cidr(string $ip, string $subnet, int $mask): bool
{
    $ipBin = inet_pton($ip);
    $subnetBin = inet_pton($subnet);
    if ($ipBin === false || $subnetBin === false) {
        return false;
    }

    $bytes = intdiv($mask, 8);
    $bits = $mask % 8;

    if (substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
        return false;
    }

    if ($bits === 0) {
        return true;
    }

    $ipByte = ord($ipBin[$bytes]);
    $subnetByte = ord($subnetBin[$bytes]);
    $maskByte = (0xFF << (8 - $bits)) & 0xFF;

    return ($ipByte & $maskByte) === ($subnetByte & $maskByte);
}
