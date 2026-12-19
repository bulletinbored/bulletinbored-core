<?php

/**
 * PackageInstaller — unified package installation lifecycle.
 *
 * Shared by PluginManager, ThemeManager, and UpdateManager.
 *
 * Lifecycle:
 *   1. extractToTemp() — safe ZIP extraction to temp directory
 *   2. verifyManifest() — validate manifest.json
 *   3. verifyFiles() — check declared files match actual files
 *   4. flatten() — normalize nested directory structure
 *   5. detectName() — determine package name from manifest
 *   6. commit() — atomic rename to final location
 *   7. rollback() — delete temp directory on failure
 */
class PackageInstaller
{
    private string $packagesDir;
    private string $verifyConfigKey;

    public function __construct(string $packagesDir, string $verifyConfigKey)
    {
        $this->packagesDir = rtrim($packagesDir, '/');
        $this->verifyConfigKey = $verifyConfigKey;
    }

    /**
     * Install a ZIP package to the given directory.
     *
     * @param string $zipPath Path to the ZIP file
     * @param string $targetDir Final destination directory
     * @param callable|null $verifyCallback Optional callback for additional verification
     * @return array ['success' => bool, 'message' => string]
     */
    public function install(string $zipPath, string $targetDir, ?callable $verifyCallback = null): array
    {
        if (!file_exists($zipPath)) {
            return ['success' => false, 'message' => 'File not found'];
        }

        if (!class_exists('ZipArchive')) {
            return ['success' => false, 'message' => 'The PHP zip extension is not enabled'];
        }

        $zip = new ZipArchive();
        $res = $zip->open($zipPath);
        if ($res !== true) {
            return ['success' => false, 'message' => 'Invalid ZIP file'];
        }

        $tmpDir = $this->packagesDir . '/.install-tmp-' . bin2hex(random_bytes(8));
        if (!@mkdir($tmpDir, 0755, true)) {
            $zip->close();
            @unlink($zipPath);
            return ['success' => false, 'message' => 'Cannot create temporary directory'];
        }

        $ok = $this->safeExtractZip($zip, $tmpDir);
        $zip->close();
        @unlink($zipPath);

        if (!$ok) {
            $this->deleteDir($tmpDir);
            return ['success' => false, 'message' => 'Invalid ZIP entries'];
        }

        if ($this->verifyFilesEnabled()) {
            $check = $this->verifyInstalledFiles($tmpDir);
            if (!$check['success']) {
                $this->deleteDir($tmpDir);
                return $check;
            }
        }

        $this->flattenNestedDir($tmpDir);
        $this->stripRepoOnlyFiles($tmpDir);

        if ($verifyCallback !== null) {
            $verifyResult = $verifyCallback($tmpDir);
            if ($verifyResult !== null) {
                $this->deleteDir($tmpDir);
                return $verifyResult;
            }
        }

        if (@rename($tmpDir, $targetDir) === false) {
            $this->deleteDir($tmpDir);
            return ['success' => false, 'message' => 'Failed to move package to final location'];
        }

        return ['success' => true, 'message' => 'Package installed'];
    }

    /**
     * Safe ZIP extraction with Zip Slip protection.
     * Single-pass: validate AND extract in one go to prevent TOCTOU between validation and extraction.
     */
    public function safeExtractZip(ZipArchive $zip, string $dest): bool
    {
        $dest = rtrim(str_replace('\\', '/', $dest), '/');
        // Resolve ".." through the existing parent so a caller passing e.g.
        // "<root>/lib/../plugins/.install-tmp-x" is canonicalised even if the
        // intermediate does not exist on Linux (where realpath() otherwise
        // fails and extraction is rejected).
        $parentReal = realpath(dirname($dest));
        if ($parentReal !== false) {
            $dest = rtrim(str_replace('\\', '/', $parentReal), '/') . '/' . basename($dest);
        }
        if (!is_dir($dest)) {
            @mkdir($dest, 0755, true);
        }
        $realDest = realpath($dest);
        if ($realDest === false) {
            return false;
        }
        // Canonicalise $dest as well: callers may pass a path containing ".."
        // (e.g. "<root>/lib/../plugins"). Without this, the prefix checks below
        // compare a canonical path (`$realDest`) against a non-canonical
        // `$target`, so every entry is rejected as "Invalid ZIP entries".
        $dest = str_replace('\\', '/', $realDest);
        $realDest = $dest;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) {
                continue;
            }

            $name = str_replace('\\', '/', $name);
            if (str_starts_with($name, '/') || str_contains($name, '..')) {
                return false;
            }

            $target = $dest . '/' . $name;
            $realTarget = realpath($target);
            if ($realTarget !== false) {
                $realTarget = str_replace('\\', '/', $realTarget);
                if (!str_starts_with($realTarget, $realDest . '/')) {
                    return false;
                }
            } else {
                if (!str_starts_with($target, $realDest . '/')) {
                    return false;
                }
            }

            if (substr($name, -1) === '/') {
                if (!is_dir($target)) {
                    @mkdir($target, 0755, true);
                }
            } else {
                $parent = dirname($target);
                if (!is_dir($parent)) {
                    @mkdir($parent, 0755, true);
                }
                $content = $zip->getFromIndex($i);
                if ($content === false) {
                    return false;
                }
                if (file_put_contents($target, $content) === false) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Verify that every extracted package honours the "files" list in its manifest.json.
     * Handles both wrapped (one subdir) and flat (manifest at root) layouts.
     */
    public function verifyInstalledFiles(string $targetDir): array
    {
        $pending = [];
        $violations = [];

        $dirsToCheck = [];
        if (file_exists($targetDir . '/manifest.json')) {
            $dirsToCheck[] = $targetDir;
        }
        foreach (glob($targetDir . '/*', GLOB_ONLYDIR) as $dir) {
            if (file_exists($dir . '/manifest.json')) {
                $dirsToCheck[] = $dir;
            }
        }

        foreach ($dirsToCheck as $dir) {
            $manifest = json_decode(file_get_contents($dir . '/manifest.json'), true);
            if (!is_array($manifest) || empty($manifest['files']) || !is_array($manifest['files'])) {
                continue;
            }
            $expected = array_map(fn($f) => ltrim(str_replace('\\', '/', (string)$f), '/'), $manifest['files']);
            // manifest.json is the package metadata file, not a declared payload
            // entry: it is present by definition and must not be reported as
            // "undeclared" (which is what made nested archives always fail the
            // integrity check).
            $expected = array_values(array_filter($expected, fn($f) => $f !== 'manifest.json'));

            $actual = [];
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $item) {
                if ($item->isFile()) {
                    $relative = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($dir) + 1)), '/');
                    // GitHub source archives (and many repos) contain CI/test
                    // metadata that is not part of the distributable package.
                    // It is not expected in the manifest "files" list.
                    if (self::isRepoOnlyPath($relative)) {
                        continue;
                    }
                    if ($relative === 'manifest.json') {
                        continue;
                    }
                    $actual[] = $relative;
                }
            }

            $missing = array_diff($expected, $actual);
            $extra = array_diff($actual, $expected);
            if (!empty($missing) || !empty($extra)) {
                $pending[] = [
                    'package' => basename($dir),
                    'missing' => array_values($missing),
                    'extra' => array_values($extra),
                ];
            }

            // Optional cryptographic manifest: either {"checksums": {"file": "sha256"}}
            // or {"files_sha256": {...}}. When present every declared payload
            // file must match, so a tampered mirror or repository is rejected.
            $checksums = $manifest['checksums'] ?? $manifest['files_sha256'] ?? null;
            if (is_array($checksums)) {
                foreach ($checksums as $relative => $hash) {
                    $relative = ltrim(str_replace('\\', '/', (string)$relative), '/');
                    if ($relative === 'manifest.json' || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/i', $hash)) {
                        continue;
                    }
                    $file = $dir . '/' . $relative;
                    if (!is_file($file) || !hash_equals(strtolower($hash), hash_file('sha256', $file))) {
                        $violations[] = $relative;
                    }
                }
            }
        }

        if (!empty($violations)) {
            return ['success' => false, 'message' => 'Package checksum verification failed: ' . implode(', ', array_slice($violations, 0, 10))];
        }

        if (!empty($pending)) {
            $detail = '';
            foreach ($pending as $p) {
                $detail .= "\n- " . $p['package'];
                if (!empty($p['missing'])) {
                    $detail .= "\n  missing: " . implode(', ', $p['missing']);
                }
                if (!empty($p['extra'])) {
                    $detail .= "\n  undeclared: " . implode(', ', $p['extra']);
                }
            }
            return ['success' => false, 'message' => 'Package integrity check failed:' . $detail];
        }

        return ['success' => true, 'message' => 'ok'];
    }

    /**
     * Flatten nested directory structure (e.g. package-1.0.0/file → file).
     * Works whether the package has exactly one top-level subdir or is already flat.
     */
    public function flattenNestedDir(string $targetDir): void
    {
        $entries = glob($targetDir . '/*', GLOB_ONLYDIR);
        $files = glob($targetDir . '/*');
        $topLevelFiles = array_filter($files, fn($f) => !is_dir($f));

        if (count($entries) === 1 && empty($topLevelFiles)) {
            $nested = $entries[0];
            // scandir() instead of glob(): a package may ship dotfiles such as
            // .gitignore or .github/, which glob('*') ignores and which would
            // otherwise be left behind in the wrapper directory.
            $children = @scandir($nested) ?: [];
            foreach ($children as $child) {
                if ($child === '.' || $child === '..') {
                    continue;
                }
                $item = $nested . '/' . $child;
                $destItem = $targetDir . '/' . $child;
                if (file_exists($destItem)) {
                    continue;
                }
                @rename($item, $destItem);
            }
            // Whatever could not be moved is a leftover tree: remove it so the
            // installed package never contains the wrapper directory.
            $this->deleteDir($nested);
            return;
        }

        if (count($entries) === 1 && !empty($topLevelFiles)) {
            return;
        }

        if (empty($entries) && !empty($topLevelFiles)) {
            return;
        }
    }

    /**
     * Detect package name from manifest.json.
     */
    public function detectName(string $dir): ?string
    {
        foreach (glob($dir . '/*', GLOB_ONLYDIR) as $subdir) {
            if (file_exists($subdir . '/manifest.json')) {
                return basename($subdir);
            }
        }
        $entries = glob($dir . '/*', GLOB_ONLYDIR);
        if (count($entries) === 1) {
            return basename($entries[0]);
        }
        if (file_exists($dir . '/manifest.json')) {
            $manifest = json_decode(file_get_contents($dir . '/manifest.json'), true);
            if (!empty($manifest['name'])) {
                return strtolower(preg_replace('/[^a-z0-9_-]/', '', str_replace(' ', '-', $manifest['name'])));
            }
        }
        return null;
    }

    /**
     * Recursively delete a directory, dotfiles included.
     *
     * glob('*') skips hidden entries, which used to leave ".gitignore",
     * ".github/" and similar leftovers inside the temporary package directory
     * (and made rmdir() fail, leaking ".install-tmp-*" directories into the
     * plugins/themes folder where the loader would notice them).
     */
    public function deleteDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        $items = @scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_link($path) || !is_dir($path)) {
                @unlink($path);
            } else {
                $this->deleteDir($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * Paths that belong to a source repository but not to a distributed
     * plugin/theme package (CI config, tests, VCS metadata). They are
     * ignored by the manifest "files" integrity check and stripped from the
     * deployed package.
     */
    public static function isRepoOnlyPath(string $relative): bool
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        return (bool)preg_match(
            '#^(?:\.git/|\.github/|tests/|\.gitignore$|\.gitattributes$|\.editorconfig$|composer\.(?:json|lock)$|phpunit\.xml(?:\.dist)?$|\.travis\.yml$)#i',
            $relative
        );
    }

    /**
     * Remove repo-only paths (tests/, .github/, VCS metadata, ...) from an
     * extracted package so they are not deployed with the plugin/theme.
     */
    public function stripRepoOnlyFiles(string $dir): void
    {
        foreach (['.git', '.github', 'tests'] as $child) {
            $path = rtrim($dir, '/') . '/' . $child;
            if (is_dir($path)) {
                $this->deleteDir($path);
            }
        }
        foreach (['.gitignore', '.gitattributes', '.editorconfig', 'composer.json', 'composer.lock', 'phpunit.xml', 'phpunit.xml.dist', '.travis.yml'] as $file) {
            $path = rtrim($dir, '/') . '/' . $file;
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    public static function configFlagEnabled(mixed $value, bool $default = true): bool
    {
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int)$value !== 0;
        }
        if (is_string($value)) {
            return !in_array(strtolower(trim($value)), ['', '0', 'false', 'off', 'no'], true);
        }
        return (bool)$value;
    }

    private function verifyFilesEnabled(): bool
    {
        $config = App::getInstance()->config;
        if (!array_key_exists($this->verifyConfigKey, $config)) {
            return true;
        }
        return self::configFlagEnabled($config[$this->verifyConfigKey], true);
    }
}
