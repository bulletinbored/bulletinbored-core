<?php

/**
 * ConfigManager — serialized, atomic read-modify-write for config.json.
 *
 * Every runtime change to configuration goes through here:
 *   - the whole read/modify/write cycle is protected by an exclusive lock,
 *     so two concurrent admin requests cannot lose each other's change;
 *   - the payload is written through AtomicFile (temporary file + rename,
 *     exact byte count, valid JSON, owner-only permissions);
 *   - failures are reported to the caller instead of being ignored.
 */
final class ConfigManager
{
    public static function path(): string
    {
        return dirname(__DIR__) . '/config.json';
    }

    private static function lockPath(): string
    {
        $dir = dirname(__DIR__) . '/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir . '/.config.lock';
    }

    /**
     * Read the current configuration from disk (without touching the cache).
     */
    public static function read(): array
    {
        $path = self::path();
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    /**
     * Persist a complete configuration array atomically.
     */
    public static function save(array $config): bool
    {
        require_once __DIR__ . '/AtomicFile.php';
        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            error_log('ConfigManager: cannot encode configuration');
            return false;
        }
        $ok = AtomicFile::write(self::path(), $json, 0600, true);
        if ($ok) {
            self::syncInMemory($config);
        }
        return $ok;
    }

    /**
     * Atomically apply a mutation to the on-disk configuration.
     *
     * The callback receives the freshly read configuration by reference; it
     * may return false to abort the write, or an array to replace it.
     *
     * @param callable(array): (array|bool|null) $mutator
     */
    public static function update(callable $mutator): bool
    {
        $lockPath = self::lockPath();
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            error_log('ConfigManager: cannot open configuration lock');
            return false;
        }
        if (!@flock($lock, LOCK_EX)) {
            fclose($lock);
            error_log('ConfigManager: cannot acquire configuration lock');
            return false;
        }
        try {
            $config = self::read();
            $result = $mutator($config);
            if ($result === false) {
                return false;
            }
            if (is_array($result)) {
                $config = $result;
            }
            return self::save($config);
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * Atomically write a JSON metadata file (installed.json, catalogs, ...).
     */
    public static function writeJson(string $path, array $data, int $mode = 0644): bool
    {
        require_once __DIR__ . '/AtomicFile.php';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return false;
        }
        return AtomicFile::write($path, $json, $mode, true);
    }

    private static function syncInMemory(array $config): void
    {
        if (!class_exists('App', false)) {
            return;
        }
        $app = App::getInstance();
        $app->config = $config;
        $GLOBALS['config'] = $config;
    }
}
