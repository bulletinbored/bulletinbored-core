<?php

/**
 * Minimal RFC 6238 TOTP (SHA-1, 30s, 6 digits) used for optional two-factor
 * authentication. No external dependencies.
 */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    public static function base32Encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }
        return $out;
    }

    public static function base32Decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret) ?? '');
        $bits = '';
        $len = strlen($secret);
        for ($i = 0; $i < $len; $i++) {
            $val = strpos(self::ALPHABET, $secret[$i]);
            if ($val === false) {
                continue;
            }
            $bits .= str_pad(decbin($val), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr(bindec($chunk));
            }
        }
        return $out;
    }

    public static function code(string $secret, ?int $timestamp = null, int $period = 30, int $digits = 6): string
    {
        $timestamp = $timestamp ?? time();
        $key = self::base32Decode($secret);
        $counter = intdiv($timestamp, $period);
        $binary = pack('N*', 0) . pack('N', $counter);
        $hash = hash_hmac('sha1', $binary, $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff);
        return str_pad((string)($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Verify a TOTP code and return the matched time step (for replay
     * protection), or null when invalid.
     */
    public static function verifyCode(string $secret, string $code, int $window = 1, int $period = 30, ?int $now = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if ($secret === '' || !preg_match('/^\d{6}$/', $code)) {
            return null;
        }
        $now = $now ?? time();
        for ($i = -$window; $i <= $window; $i++) {
            $timestamp = $now + ($i * $period);
            $expected = self::code($secret, $timestamp, $period);
            if (hash_equals($expected, $code)) {
                return intdiv($timestamp, $period);
            }
        }
        return null;
    }

    public static function verify(string $secret, string $code, int $window = 1, int $period = 30): bool
    {
        return self::verifyCode($secret, $code, $window, $period) !== null;
    }

    /**
     * Generate one-time recovery codes (12 characters, 4-4-4 formatted).
     *
     * @return string[]
     */
    public static function generateRecoveryCodes(int $count = 8): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codes = [];
        while (count($codes) < $count) {
            $raw = '';
            for ($i = 0; $i < 12; $i++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 4);
            $codes[$code] = true;
        }
        return array_keys($codes);
    }

    public static function normalizeRecoveryCode(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($code)) ?? '';
    }

    /**
     * Hash recovery codes for at-rest storage. New hashes use password_hash()
     * (slow, resistant to offline guessing); legacy SHA-256 hex hashes are
     * still accepted by bb_verify_second_factor().
     *
     * @param string[] $codes
     * @return string[]
     */
    public static function hashRecoveryCodes(array $codes): array
    {
        $out = [];
        foreach ($codes as $code) {
            $normalized = self::normalizeRecoveryCode((string)$code);
            if ($normalized !== '') {
                $hashed = password_hash($normalized, PASSWORD_DEFAULT);
                $out[] = is_string($hashed) && $hashed !== '' ? $hashed : hash('sha256', $normalized);
            }
        }
        return $out;
    }

    public static function provisioningUri(string $secret, string $account, string $issuer = 'bulletinbored'): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return 'otpauth://totp/' . $label . '?secret=' . rawurlencode($secret)
            . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }
}
