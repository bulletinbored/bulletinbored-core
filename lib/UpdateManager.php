<?php

require_once __DIR__ . '/Version.php';
require_once __DIR__ . '/AtomicFile.php';
require_once __DIR__ . '/UpdateFetcher.php';
require_once __DIR__ . '/UpdateBackup.php';
require_once __DIR__ . '/PackageInstaller.php';
require_once __DIR__ . '/DatabaseBackup.php';

class UpdateManager
{
    private string $manifestPath;
    private array $manifest = [];
    private ?string $updateServer;
    private ?string $updateMirror;
    private UpdateFetcher $fetcher;
    private UpdateBackup $backup;
    private string $rootDir;
    private bool $allowPrerelease;
    private ?array $languageCatalog = null;
    private ?string $languageCatalogBase = null;

    public function __construct(
        string $manifestPath,
        ?string $updateServer = null,
        ?string $githubToken = null,
        ?string $updateMirror = null,
        ?string $rootDir = null,
        ?UpdateFetcher $fetcher = null,
        ?UpdateBackup $backup = null
    ) {
        $this->manifestPath = $manifestPath;
        $this->updateServer = $updateServer;
        $this->updateMirror = $updateMirror !== null ? rtrim($updateMirror, '/') : null;
        $this->rootDir = rtrim($rootDir ?? __DIR__ . '/../', '/');
        $this->loadManifest();

        $dataDir = dirname($manifestPath);
        $this->fetcher = $fetcher ?? new UpdateFetcher($dataDir, $updateServer, $githubToken, $updateMirror);

        // Prereleases are opt-in: a stable installation must never be offered
        // 1.0.0-rc.1, while an installation already running a prerelease may
        // follow the next one.
        $this->allowPrerelease = false;
        $appConfig = [];
        if (class_exists('App')) {
            $appConfig = App::getInstance()->config;
            $this->allowPrerelease = !empty($appConfig['allow_prerelease_updates']);
        }
        $maxCoreBackups = max(1, (int)($appConfig['backup_retention_count'] ?? 5));
        $coreRetentionDays = max(0, (int)($appConfig['backup_retention_days'] ?? 30));
        // Injectable so the failure paths (disk full, permission denied) can be
        // exercised without filling a filesystem.
        $this->backup = $backup ?? new UpdateBackup($dataDir, $this->rootDir, $maxCoreBackups, $coreRetentionDays);
    }

    /**
     * Enable or disable prerelease updates (config: allow_prerelease_updates).
     */
    public function setAllowPrerelease(bool $allow): self
    {
        $this->allowPrerelease = $allow;
        return $this;
    }

    public function allowsPrerelease(): bool
    {
        return $this->allowPrerelease;
    }

    /**
     * A SemVer prerelease has a suffix after the patch number: 1.0.0-rc.1,
     * 1.0.0-beta.2. Build metadata alone (1.0.0+build) is not a prerelease.
     */
    public static function isPrerelease(string $version): bool
    {
        return bb_version_is_prerelease($version);
    }

    /**
     * Should $remote be offered to an installation running $installed?
     *
     * Rules: the remote must be strictly newer, and a prerelease is only
     * offered when the installation is itself a prerelease or the administrator
     * opted in. version_compare() already ranks 1.0.0-rc.1 below 1.0.0.
     */
    public function isUpdateAllowed(string $installed, ?string $remote): bool
    {
        $installed = trim($installed);
        $remote = $remote !== null ? trim($remote) : '';
        if ($remote === '' || $installed === '') {
            return false;
        }
        if (!version_compare($remote, $installed, '>')) {
            return false;
        }
        if (self::isPrerelease($remote) && !$this->allowPrerelease && !self::isPrerelease($installed)) {
            return false;
        }
        return true;
    }

    private function loadManifest(): void
    {
        if (file_exists($this->manifestPath)) {
            $data = json_decode(file_get_contents($this->manifestPath), true);
            $this->manifest = is_array($data) ? $data : [];
        }
    }

    /**
     * Persist the manifest. Returns false when the file could not be written,
     * so callers (in particular the core update finalization) do not report
     * success for metadata that never reached the disk.
     */
    private function saveManifest(): bool
    {
        $dir = dirname($this->manifestPath);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            error_log('UpdateManager: cannot create manifest directory ' . $dir);
            return false;
        }
        $json = json_encode($this->manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            error_log('UpdateManager: cannot encode the update manifest');
            return false;
        }
        return $this->writeFileAtomically($this->manifestPath, $json, true);
    }

    /**
     * Write a file so that a partial or failed write can never be observed.
     *
     * file_put_contents() returns the number of bytes written and can stop at a
     * positive number smaller than the content (a disk that fills up mid-write),
     * which a `=== false` check does not catch. The content goes to a temporary
     * file in the same directory, the exact byte count and (optionally) the JSON
     * validity are verified, and only then is the original replaced with
     * rename(). A failure leaves the previous file untouched.
     *
     * Protected so the partial-write path can be tested by overriding it.
     */
    protected function writeFileAtomically(string $path, string $contents, bool $mustBeJson = false): bool
    {
        // One implementation for every metadata write of the project: see
        // lib/AtomicFile.php. putContents() stays a seam for the tests.
        return AtomicFile::write(
            $path,
            $contents,
            $this->targetMode($path),
            $mustBeJson,
            fn(string $tmp, string $data): int => $this->putContents($tmp, $data)
        );
    }

    /**
     * Bytes accepted by the filesystem, 0 on failure.
     * Protected so a short write (disk full mid-write) can be tested.
     */
    protected function putContents(string $path, string $contents): int
    {
        return AtomicFile::putContents($path, $contents);
    }

    /**
     * Permission bits to give the replacement file: the ones of the file it
     * replaces, or a conservative default for a new one. Credentials-bearing
     * configuration defaults to owner-only.
     */
    protected function targetMode(string $path): int
    {
        $sensitive = in_array(basename($path), ['config.json', 'config.php'], true);

        if (file_exists($path)) {
            $perms = @fileperms($path);
            if ($perms !== false && ($perms & 0777) !== 0) {
                $mode = $perms & 0777;
                if ($sensitive && ($mode & 0077) !== 0) {
                    // The file holds credentials: never keep a mode that lets
                    // group or others read it, even if the operator set one.
                    error_log(sprintf(
                        'UpdateManager: tightening %s from %04o to 0600',
                        $path,
                        $mode
                    ));
                    return 0600;
                }
                return $mode;
            }
        }

        return $sensitive ? 0600 : 0644;
    }

    private function getSection(string $type, string $name): array
    {
        $this->manifest[$type] = $this->manifest[$type] ?? [];
        return $this->manifest[$type];
    }

    private function getEntry(string $type, string $name): array
    {
        $section = $this->getSection($type, $name);
        return $section[$name] ?? ['version' => '1.0.0', 'last_check' => null, 'remote_version' => null, 'available_update' => null];
    }

    /**
     * Record the installed version of a component.
     * Returns false when the manifest could not be persisted.
     */
    public function setVersion(string $type, string $name, string $version): bool
    {
        $section = $this->getSection($type, $name);
        $section[$name]['version'] = $version;
        $section[$name]['last_updated'] = date('c');
        $this->manifest[$type] = $section;
        return $this->saveManifest();
    }

    public function getVersion(string $type, string $name): string
    {
        return $this->getEntry($type, $name)['version'] ?? '1.0.0';
    }

    public function recordCheck(string $type, string $name, ?string $remoteVersion, ?string $updateUrl = null, ?string $updateNotes = null): void
    {
        $section = $this->getSection($type, $name);
        $section[$name]['remote_version'] = $remoteVersion;
        $section[$name]['last_check'] = date('c');
        if ($updateUrl) {
            $section[$name]['available_update'] = [
                'url' => $updateUrl,
                'notes' => $updateNotes,
            ];
        } else {
            $section[$name]['available_update'] = null;
        }
        $this->manifest[$type] = $section;
        $this->saveManifest();
    }

    public function getAvailableUpdate(string $type, string $name): ?array
    {
        return $this->getEntry($type, $name)['available_update'] ?? null;
    }

    public function checkAll(
        string $coreVersion,
        PluginManager $pluginManager,
        ThemeManager $themeManager,
        ?array $catalog = null
    ): array {
        $results = [
            'core' => ['installed' => $coreVersion, 'remote' => null, 'update_available' => false, 'update_url' => null],
        ];
        $results['core']['remote'] = $this->fetcher->fetchRemoteVersion('core');
        $results['core']['update_available'] = $this->isUpdateAllowed($coreVersion, $results['core']['remote']);
        if ($results['core']['update_available']) {
            $results['core']['update_url'] = $this->updateServer;
        }
        // Surfaced by the admin UI: "a newer prerelease exists but this
        // installation only follows stable releases".
        $results['core']['prerelease_ignored'] = $results['core']['remote'] !== null
            && self::isPrerelease((string)$results['core']['remote'])
            && !$results['core']['update_available']
            && version_compare((string)$results['core']['remote'], $coreVersion, '>');
        $this->recordCheck('core', 'core', $results['core']['remote']);

        $catalog = $catalog ?? [];
        // Catalog items are matched by type AND name. Keying only by name let
        // a plugin and a theme with the same name overwrite each other and
        // could offer an official catalog update for a local custom theme.
        $catalogByType = [];
        foreach ($catalog as $item) {
            $type = strtolower(trim((string)($item['type'] ?? '')));
            $key = strtolower(trim((string)($item['name'] ?? '')));
            if ($type === '' || $key === '') {
                continue;
            }
            $catalogByType[$type][$key] = $item;
        }
        $installedRegistry = $this->loadInstalledRegistry();

        foreach ($pluginManager->getAll() as $key => $plugin) {
            $source = $this->resolveExtensionSource('plugin', (string)$key, $catalogByType['plugin'] ?? [], $installedRegistry['plugins'] ?? []);
            if (!$source['updatable']) {
                // Custom/local extension: no verified update source. Never let
                // a stale cache or mirror entry offer an update for it.
                $this->fetcher->forgetCachedVersion('plugin', (string)$key);
                $results['plugins'][$key] = [
                    'installed' => $plugin['version'] ?? '1.0.0',
                    'remote' => null,
                    'update_available' => false,
                    'update_url' => null,
                ];
                $this->recordCheck('plugins', $key, null);
                continue;
            }
            $repoUrl = $source['repo'];
            $remote = $this->fetcher->fetchRemoteVersion('plugin', (string)$key, $repoUrl);
            if ($remote === null && $source['catalog_version'] !== null) {
                $remote = $source['catalog_version'];
            }
            $updateAvailable = $this->isUpdateAllowed((string)($plugin['version'] ?? '1.0.0'), $remote);
            $results['plugins'][$key] = [
                'installed' => $plugin['version'] ?? '1.0.0',
                'remote' => $remote,
                'update_available' => $updateAvailable,
                'update_url' => $updateAvailable ? $repoUrl : null,
            ];
            $this->recordCheck('plugins', $key, $remote);
        }

        foreach ($themeManager->getAll() as $key => $theme) {
            $source = $this->resolveExtensionSource('theme', (string)$key, $catalogByType['theme'] ?? [], $installedRegistry['themes'] ?? []);
            if (!$source['updatable']) {
                $this->fetcher->forgetCachedVersion('theme', (string)$key);
                $results['themes'][$key] = [
                    'installed' => $theme['version'] ?? '1.0.0',
                    'remote' => null,
                    'update_available' => false,
                    'update_url' => null,
                ];
                $this->recordCheck('themes', $key, null);
                continue;
            }
            $repoUrl = $source['repo'];
            $remote = $this->fetcher->fetchRemoteVersion('theme', (string)$key, $repoUrl);
            if ($remote === null && $source['catalog_version'] !== null) {
                $remote = $source['catalog_version'];
            }
            $updateAvailable = $this->isUpdateAllowed((string)($theme['version'] ?? '1.0.0'), $remote);
            $results['themes'][$key] = [
                'installed' => $theme['version'] ?? '1.0.0',
                'remote' => $remote,
                'update_available' => $updateAvailable,
                'update_url' => $updateAvailable ? $repoUrl : null,
            ];
            $this->recordCheck('themes', $key, $remote);
        }

        $results['languages'] = $this->checkLanguages();

        return $results;
    }

    /**
     * GitHub blob SHA of a file: sha1("blob <size>\0<content>"). The language
     * repository publishes this hash for every pack in langs.json, so it can be
     * compared directly with the bytes on disk and with downloaded content.
     */
    public static function blobSha(string $content): string
    {
        return sha1('blob ' . strlen($content) . "\0" . $content);
    }

    private function languageMirrorBase(?string $mirrorBase = null): ?string
    {
        $base = $mirrorBase !== null ? $mirrorBase : $this->updateMirror;
        if ($base === null) {
            return null;
        }
        $base = trim($base);
        return $base === '' ? null : rtrim($base, '/');
    }

    /**
     * Fetch and validate the language pack index published by the mirror.
     *
     * @return array<string, array{sha:string,url:string,file:string}>
     */
    public function getLanguageCatalog(bool $forceRefresh = false, ?string $mirrorBase = null): array
    {
        $base = $this->languageMirrorBase($mirrorBase);
        if ($base === null) {
            return [];
        }
        if (!$forceRefresh
            && $this->languageCatalog !== null
            && $this->languageCatalogBase === $base) {
            return $this->languageCatalog;
        }

        $this->languageCatalog = [];
        $this->languageCatalogBase = $base;
        $json = $this->fetcher->httpGet($base . '/langs.json', 10);
        if ($json === null || $json === '') {
            return $this->languageCatalog;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return $this->languageCatalog;
        }

        $catalog = [];
        foreach ($decoded as $code => $entry) {
            if (!is_string($code) || !is_array($entry)) {
                continue;
            }
            $code = strtolower(trim($code));
            if (!$this->isValidLanguageCode($code)) {
                continue;
            }
            $sha = isset($entry['sha']) && is_string($entry['sha']) ? trim($entry['sha']) : '';
            $url = isset($entry['url']) && is_string($entry['url']) ? trim($entry['url']) : '';
            if ($sha === '' || $url === '' || strlen($sha) > 128) {
                continue;
            }
            $relative = $this->sanitizeLanguagePath($url);
            if ($relative === null) {
                continue;
            }
            $displayFile = isset($entry['file']) && is_string($entry['file']) && trim($entry['file']) !== ''
                ? basename(trim($entry['file']))
                : basename($relative);
            $catalog[$code] = [
                'sha' => strtolower($sha),
                'url' => $relative,
                'file' => $displayFile,
            ];
        }
        ksort($catalog);
        $this->languageCatalog = $catalog;
        return $this->languageCatalog;
    }

    private function isValidLanguageCode(string $code): bool
    {
        return (bool)preg_match('/^[a-z][a-z0-9_]{0,31}$/', $code);
    }

    /**
     * Accept only relative JSON paths inside the mirror (no scheme, host,
     * traversal or backslashes).
     */
    private function sanitizeLanguagePath(string $url): ?string
    {
        if ($url === '' || str_contains($url, "\0") || str_contains($url, '\\')) {
            return null;
        }
        if (str_starts_with($url, '//')) {
            return null;
        }
        $parsed = parse_url($url);
        if ($parsed === false || isset($parsed['scheme']) || isset($parsed['host'])) {
            return null;
        }
        $path = ltrim((string)($parsed['path'] ?? $url), '/');
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }
        if (!preg_match('#^[A-Za-z0-9._/-]+$#', $path)) {
            return null;
        }
        if (!str_ends_with(strtolower($path), '.json')) {
            return null;
        }
        return $path;
    }

    /**
     * Compare installed language files with the mirror catalog.
     *
     * @return array<string, array{installed:bool,local_sha:?string,remote:?string,sha:?string,url:?string,file:string,update_available:bool,installable:bool}>
     */
    public function checkLanguages(bool $forceRefresh = false, ?string $mirrorBase = null): array
    {
        $base = $this->languageMirrorBase($mirrorBase);
        $catalog = $this->getLanguageCatalog($forceRefresh, $mirrorBase);

        $installed = [];
        $langDir = rtrim($this->rootDir, '/') . '/lang';
        foreach (glob($langDir . '/*.json') ?: [] as $file) {
            $code = strtolower(basename($file, '.json'));
            if (!$this->isValidLanguageCode($code)) {
                continue;
            }
            $raw = @file_get_contents($file);
            if ($raw === false) {
                continue;
            }
            $installed[$code] = self::blobSha($raw);
        }

        $codes = array_values(array_unique(array_merge(array_keys($installed), array_keys($catalog))));
        sort($codes);

        $results = [];
        foreach ($codes as $code) {
            $isInstalled = array_key_exists($code, $installed);
            $localSha = $installed[$code] ?? null;
            $remote = $catalog[$code] ?? null;
            $remoteSha = $remote['sha'] ?? null;
            $updateAvailable = $isInstalled
                && $localSha !== null
                && $remoteSha !== null
                && !hash_equals($remoteSha, strtolower($localSha));
            $results[$code] = [
                'installed' => $isInstalled,
                'local_sha' => $localSha,
                'remote' => $remoteSha,
                'sha' => $remoteSha,
                'url' => $remote['url'] ?? null,
                'file' => $remote['file'] ?? ($code . '.json'),
                'update_available' => $updateAvailable,
                'installable' => !$isInstalled && $remote !== null,
            ];
            if ($isInstalled) {
                $updateUrl = ($updateAvailable && $base !== null && $remote !== null)
                    ? $base . '/' . $remote['url']
                    : null;
                $this->recordCheck('languages', $code, $remoteSha, $updateUrl);
            }
        }
        return $results;
    }

    /**
     * Install a language pack that is not present yet. Returns false when it
     * already exists, is not in the verified mirror index, or fails validation.
     */
    public function installLanguage(string $code, ?string $mirrorBase = null): bool
    {
        $code = strtolower(trim($code));
        if (!$this->isValidLanguageCode($code)) {
            return false;
        }
        $dest = rtrim($this->rootDir, '/') . '/lang/' . $code . '.json';
        if (file_exists($dest)) {
            return false;
        }
        return $this->applyLanguagePack($code, false, null, $mirrorBase);
    }

    /**
     * Update an installed language pack to the version in the mirror index.
     * The mirror URL is resolved from the validated index, not from the
     * request, and the downloaded bytes must match the published blob SHA.
     */
    public function applyLanguageUpdate(string $code, ?string $expectedSha = null, ?string $mirrorBase = null): bool
    {
        $code = strtolower(trim($code));
        if (!$this->isValidLanguageCode($code)) {
            return false;
        }
        $dest = rtrim($this->rootDir, '/') . '/lang/' . $code . '.json';
        if (!is_file($dest)) {
            return false;
        }
        $expectedSha = $expectedSha !== null ? strtolower(trim($expectedSha)) : null;
        return $this->applyLanguagePack($code, true, $expectedSha !== '' ? $expectedSha : null, $mirrorBase);
    }

    private function applyLanguagePack(string $code, bool $requireInstalled, ?string $expectedSha, ?string $mirrorBase): bool
    {
        $base = $this->languageMirrorBase($mirrorBase);
        if ($base === null) {
            return false;
        }
        $catalog = $this->getLanguageCatalog(false, $base);
        $remote = $catalog[$code] ?? null;
        if ($remote === null) {
            error_log('UpdateManager: language pack not found in mirror index: ' . $code);
            return false;
        }
        if ($expectedSha !== null && !hash_equals($remote['sha'], $expectedSha)) {
            error_log('UpdateManager: language pack index changed for ' . $code . ', refusing stale update');
            return false;
        }

        $dest = rtrim($this->rootDir, '/') . '/lang/' . $code . '.json';
        if ($requireInstalled && !is_file($dest)) {
            return false;
        }
        if (!$requireInstalled && file_exists($dest)) {
            return false;
        }
        if ($requireInstalled && is_file($dest)) {
            $current = @file_get_contents($dest);
            if ($current !== false && hash_equals($remote['sha'], strtolower(self::blobSha($current)))) {
                return false;
            }
        }

        $url = $base . '/' . $remote['url'];
        $raw = $this->fetcher->httpGet($url, 20);
        if ($raw === null || $raw === '') {
            error_log('UpdateManager: failed to download language pack ' . $code);
            return false;
        }
        if (!hash_equals($remote['sha'], strtolower(self::blobSha($raw)))) {
            error_log('UpdateManager: checksum mismatch for language pack ' . $code);
            return false;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            error_log('UpdateManager: invalid JSON in language pack ' . $code);
            return false;
        }
        foreach ($decoded as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                error_log('UpdateManager: invalid translation entry in language pack ' . $code);
                return false;
            }
        }

        $langDir = dirname($dest);
        if (!is_dir($langDir) && !@mkdir($langDir, 0755, true) && !is_dir($langDir)) {
            error_log('UpdateManager: language directory is not writable: ' . $langDir);
            return false;
        }
        // Write the exact downloaded bytes so the local blob SHA equals the
        // published one and the pack is no longer offered as an update.
        if (!$this->writeFileAtomically($dest, $raw, true)) {
            error_log('UpdateManager: cannot write language pack ' . $code);
            return false;
        }
        if (!$this->saveLanguageMeta($code, $remote['sha'])) {
            error_log('UpdateManager: language pack installed but lang-meta.json could not be written');
            return false;
        }
        if (!$this->setVersion('languages', $code, $remote['sha'])) {
            error_log('UpdateManager: language pack installed but the update manifest could not be written');
            return false;
        }
        $this->recordCheck('languages', $code, $remote['sha']);
        return true;
    }

    private function saveLanguageMeta(string $code, string $sha): bool
    {
        $path = dirname($this->manifestPath) . '/lang-meta.json';
        $meta = [];
        if (is_file($path)) {
            $decoded = json_decode((string)@file_get_contents($path), true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }
        $meta[$code] = ['sha' => $sha, 'updated' => date('c')];
        $json = json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return false;
        }
        return $this->writeFileAtomically($path, $json . "\n", true);
    }

    /**
     * Read data/installed.json metadata (repository/source recorded by the
     * installer or catalog manager). Missing/invalid file yields empty lists.
     */
    private function loadInstalledRegistry(): array
    {
        $path = rtrim($this->rootDir, '/') . '/data/installed.json';
        if (!is_file($path)) {
            return ['plugins' => [], 'themes' => []];
        }
        $data = json_decode((string)@file_get_contents($path), true);
        if (!is_array($data)) {
            return ['plugins' => [], 'themes' => []];
        }
        return [
            'plugins' => is_array($data['plugins'] ?? null) ? $data['plugins'] : [],
            'themes' => is_array($data['themes'] ?? null) ? $data['themes'] : [],
        ];
    }

    private function normalizeRepoUrl(?string $url): string
    {
        $url = strtolower(trim((string)$url));
        $url = preg_replace('#^https?://(?:www\.)?#', '', $url) ?? $url;
        $url = rtrim($url, '/');
        if (str_ends_with($url, '.git')) {
            $url = substr($url, 0, -4);
        }
        return $url;
    }

    /**
     * Decide whether an installed extension has a trusted update source.
     *
     * Custom themes/plugins based on a bundled extension have unique names and
     * are not in the catalog or installed registry: they must never be checked
     * against official catalog/mirror versions. The bundled Freshbored theme
     * is shipped and updated with the core package, so it is not offered as a
     * separate update either (this also protects in-place customizations).
     *
     * @return array{updatable:bool,repo:?string,catalog_version:?string}
     */
    private function resolveExtensionSource(string $type, string $name, array $catalogForType, array $installedRegistry): array
    {
        $key = strtolower($name);
        $none = ['updatable' => false, 'repo' => null, 'catalog_version' => null];

        if ($type === 'theme' && $key === 'freshbored') {
            return $none;
        }

        $catalogItem = $catalogForType[$key] ?? null;
        $catalogRepo = is_array($catalogItem) ? trim((string)($catalogItem['repo'] ?? '')) : '';
        $catalogVersion = is_array($catalogItem) && trim((string)($catalogItem['version'] ?? '')) !== ''
            ? trim((string)$catalogItem['version'])
            : null;
        $registry = $installedRegistry[$key] ?? null;
        $installedRepo = is_array($registry) ? trim((string)($registry['repo'] ?? '')) : '';
        $source = is_array($registry) ? strtolower(trim((string)($registry['source'] ?? ''))) : '';

        // A theme/plugin installed from a ZIP/repository registry entry with
        // no repository is local code and is never auto-updated.
        if ($source === 'zip' && $installedRepo === '') {
            return $none;
        }
        if ($installedRepo !== '') {
            $sameCatalogRepo = $catalogRepo !== ''
                && $this->normalizeRepoUrl($catalogRepo) === $this->normalizeRepoUrl($installedRepo);
            return [
                'updatable' => true,
                'repo' => $installedRepo,
                'catalog_version' => $sameCatalogRepo ? $catalogVersion : null,
            ];
        }
        if (is_array($registry) && $catalogRepo !== '') {
            // Legacy official installations: entry recorded without repo.
            return ['updatable' => true, 'repo' => $catalogRepo, 'catalog_version' => $catalogVersion];
        }
        // Plugins installed before repo tracking / without installed.json but
        // present in the verified catalog can still receive official updates.
        // Themes require a registry entry (or Freshbored, excluded above) so a
        // custom theme that reuses/builds on a known name is never overwritten.
        if ($type === 'plugin' && $catalogRepo !== '' && ($catalogItem['official'] ?? false) === true) {
            return ['updatable' => true, 'repo' => $catalogRepo, 'catalog_version' => $catalogVersion];
        }
        return $none;
    }

    public function preflight(string $type, string $tag, int $requiredBytes = 0): array
    {
        $errors = [];

        if ($type === 'core') {
            if (version_compare(PHP_VERSION, '8.1.0', '<')) {
                $errors[] = 'PHP 8.1+ required, current: ' . PHP_VERSION;
            }
        }

        $needed = $requiredBytes > 0 ? $requiredBytes : (50 * 1024 * 1024);
        $root = $this->rootDir;
        $freeSpace = @disk_free_space($root);
        if ($freeSpace !== false && $freeSpace < $needed) {
            $errors[] = sprintf(
                'Insufficient disk space: %s free, %s needed',
                $this->formatBytes($freeSpace),
                $this->formatBytes($needed)
            );
        }

        if (!is_writable($root)) {
            $errors[] = 'Root directory is not writable: ' . $root;
        }

        $configPath = $root . '/config.json';
        if (file_exists($configPath) && !is_writable($configPath)) {
            $errors[] = 'config.json is not writable';
        }

        return $errors;
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $size = (float)$bytes;
        while ($size >= 1024 && $i < count($units) - 1) {
            $size /= 1024;
            $i++;
        }
        return round($size, 2) . ' ' . $units[$i];
    }

    public function applyUpdate(string $type, string $name, string $zipPath): bool
    {
        if (!file_exists($zipPath)) {
            return false;
        }

        // The admin form submits "plugins"/"themes"; normalise to the singular
        // values used by the extension pipeline.
        $type = rtrim(strtolower($type), 's');

        if ($type === 'plugin' || $type === 'theme') {
            return $this->applyExtensionUpdateFromZip($type, $name, $zipPath);
        }

        return $this->applyCoreUpdateFromZip($zipPath);
    }

    private function applyExtensionUpdateFromZip(string $type, string $name, string $zipPath): bool
    {
        $errors = $this->preflight($type, '');
        if (!empty($errors)) {
            error_log('BB EXTENSION PREFLIGHT FAIL: ' . implode('; ', $errors));
            return false;
        }

        require_once __DIR__ . '/PluginManager.php';
        require_once __DIR__ . '/ThemeManager.php';

        $root = $this->rootDir;
        $dataDir = dirname($this->manifestPath);

        // Delegate to the manager that owns the package lifecycle, so backup,
        // manifest validation, installed.json, lifecycle hooks (on_update) and
        // rollback all follow exactly one code path instead of the simplified
        // pipeline this method used to implement.
        if ($type === 'plugin') {
            $manager = new PluginManager($root . '/plugins', $dataDir . '/plugins.json');
            $result = $manager->updateFromZip($name, $zipPath);
            $group = 'plugins';
        } else {
            $manager = new ThemeManager($root . '/themes', $dataDir . '/themes.json', 'freshbored');
            $result = $manager->updateFromZip($name, $zipPath);
            $group = 'themes';
        }

        if (empty($result['success'])) {
            error_log('BB EXTENSION UPDATE FAIL (' . $type . ' ' . $name . '): ' . ($result['message'] ?? 'unknown'));
            return false;
        }

        $version = $result['manifest']['version'] ?? '1.0.0';
        $this->fetcher->clearCache();
        if (!$this->setVersion($group, $name, $version)) {
            // The files are installed but the recorded version is stale: report
            // the update as failed instead of claiming success.
            error_log('BB EXTENSION UPDATE FAIL (' . $type . ' ' . $name . '): cannot write the update manifest');
            return false;
        }
        return true;
    }

    /**
     * Verify a freshly extracted extension package.
     * Returns null on success, or ['success'=>false, 'message'=>...] to abort.
     */
    public function verifyExtractedPackage(string $type, string $targetDir): ?array
    {
        $manifestFile = $targetDir . '/manifest.json';
        if (!file_exists($manifestFile)) {
            return ['success' => false, 'message' => 'Missing manifest.json'];
        }

        $manifest = json_decode(file_get_contents($manifestFile), true);
        if (!is_array($manifest)) {
            return ['success' => false, 'message' => 'Invalid manifest.json'];
        }

        if (empty($manifest['name'])) {
            return ['success' => false, 'message' => 'Manifest missing required field: name'];
        }
        if (empty($manifest['version'])) {
            return ['success' => false, 'message' => 'Manifest missing required field: version'];
        }

        if (isset($manifest['id']) && !preg_match('/^[a-z][a-z0-9-]*$/', $manifest['id'])) {
            return ['success' => false, 'message' => "Manifest invalid 'id' format: must be lowercase alphanumeric + hyphens, starting with a letter"];
        }

        if (isset($manifest['permissions']) && !is_array($manifest['permissions'])) {
            return ['success' => false, 'message' => "Manifest invalid 'permissions' (should be an array of permission strings)"];
        }

        if (isset($manifest['bootstrap']) && !is_string($manifest['bootstrap'])) {
            return ['success' => false, 'message' => "Manifest invalid 'bootstrap' (should be a filename string)"];
        }

        if (!empty($manifest['core'])) {
            $coreVersion = trim(@file_get_contents(__DIR__ . '/../VERSION') ?: '0.0.0');
            $constraint = $manifest['core'];
            // Requirements are matched against the base version, so a plugin
            // asking for ">=1.0.0" installs on 1.0.0-rc.1.
            $ok = $this->checkVersionConstraint(bb_version_base($coreVersion), $constraint);
            if (!$ok) {
                return ['success' => false, 'message' => "Core version {$coreVersion} does not satisfy constraint '{$constraint}'"];
            }
        }

        if (!empty($manifest['php'])) {
            $ok = $this->checkVersionConstraint(PHP_VERSION, $manifest['php']);
            if (!$ok) {
                return ['success' => false, 'message' => "PHP version " . PHP_VERSION . " does not satisfy constraint '{$manifest['php']}'"];
            }
        }

        return null;
    }

    /**
     * Check a version against a constraint string (e.g. ">=8.1 <9.0").
     * Returns true if all parts of the constraint are satisfied.
     */
    public function checkVersionConstraint(string $version, string $constraint): bool
    {
        $parts = preg_split('/\s+/', trim($constraint));
        foreach ($parts as $c) {
            $c = trim($c);
            if ($c === '') {
                continue;
            }
            if (!preg_match('/^(>=|<=|>|<|==|!=)(.+)$/', $c, $m)) {
                return false;
            }
            if (!version_compare($version, trim($m[2]), $m[1])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Apply a core update from a ZIP archive uploaded by an administrator.
     *
     * Shares every post-copy step with applyCoreUpdate() through
     * completeCoreUpdate()/finalizeCoreUpdate(), so both update routes leave
     * the installation in exactly the same state.
     */
    private function applyCoreUpdateFromZip(string $zipPath): bool
    {
        $errors = $this->preflight('core', '');
        if (!empty($errors)) {
            error_log('BB CORE PREFLIGHT FAIL: ' . implode('; ', $errors));
            return false;
        }

        require_once __DIR__ . '/repo_install.php';

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            error_log('BB CORE FAIL zip open');
            return false;
        }

        $tmpExtract = rtrim(sys_get_temp_dir(), '/') . '/bb_upd_' . uniqid() . '/';
        mkdir($tmpExtract, 0755, true);
        $ok = extract_zip($zipPath, $tmpExtract);
        $zip->close();
        @unlink($zipPath);

        if (!$ok) {
            $this->backup->deleteRecursive($tmpExtract);
            error_log('BB CORE FAIL unsafe zip');
            return false;
        }

        return $this->completeCoreUpdate($tmpExtract);
    }

    /**
     * Download the official release ZIP and verify its published SHA-256.
     * Returns null on download failure, missing checksum or mismatch.
     */
    private function downloadVerifiedCoreRelease(string $tag): ?string
    {
        $baseTags = [trim($tag)];
        $alternate = (str_starts_with(trim($tag), 'v') ? ltrim(trim($tag), 'v') : 'v' . trim($tag));
        if ($alternate !== '' && !in_array($alternate, $baseTags, true)) {
            $baseTags[] = $alternate;
        }
        foreach ($baseTags as $releaseTag) {
            if ($releaseTag === '' || str_contains($releaseTag, '..')) {
                continue;
            }
            $base = 'https://github.com/bulletinbored/bulletinbored-core/releases/download/' . rawurlencode($releaseTag);
            $zipUrl = $base . '/bulletinbored-core.zip';
            $shaUrl = $base . '/bulletinbored-core.zip.sha256';
            $zip = $this->fetcher->httpGet($zipUrl, 60);
            if ($zip === null || $zip === '') {
                continue;
            }
            $shaRaw = $this->fetcher->httpGet($shaUrl, 15);
            if ($shaRaw === null || trim($shaRaw) === '') {
                error_log('BB CORE FAIL: checksum file unavailable for tag ' . $releaseTag);
                continue;
            }
            if (!preg_match('/\b([a-f0-9]{64})\b/i', trim($shaRaw), $m)) {
                error_log('BB CORE FAIL: malformed checksum file for tag ' . $releaseTag);
                continue;
            }
            $expected = strtolower($m[1]);
            $actual = hash('sha256', $zip);
            if (!hash_equals($expected, $actual)) {
                error_log('BB CORE FAIL: checksum mismatch for tag ' . $releaseTag);
                continue;
            }
            return $zip;
        }
        return null;
    }

    public function applyCoreUpdate(string $tag): bool
    {
        $errors = $this->preflight('core', $tag);
        if (!empty($errors)) {
            error_log('BB CORE PREFLIGHT FAIL: ' . implode('; ', $errors));
            return false;
        }

        // Official updates use the release asset (dist/bulletinbored-core.zip)
        // together with its published SHA-256 checksum, never the raw source
        // archive of the tag (which has no integrity metadata).
        $data = $this->downloadVerifiedCoreRelease($tag);
        if ($data === null) {
            error_log('BB CORE FAIL verified release download');
            return false;
        }
        $tmpZip = tempnam(sys_get_temp_dir(), 'bbcore') . '.zip';
        error_log('BB CORE START tag=' . $tag . ' bytes=' . strlen($data));
        file_put_contents($tmpZip, $data);

        require_once __DIR__ . '/repo_install.php';

        $zip = new ZipArchive();
        if ($zip->open($tmpZip) !== true) {
            error_log('BB CORE FAIL zip open');
            @unlink($tmpZip);
            return false;
        }

        $tmpExtract = rtrim(sys_get_temp_dir(), '/') . '/bb_core_' . uniqid() . '/';
        mkdir($tmpExtract, 0755, true);
        $ok = extract_zip($tmpZip, $tmpExtract);
        $zip->close();
        @unlink($tmpZip);

        if (!$ok) {
            $this->backup->deleteRecursive($tmpExtract);
            error_log('BB CORE FAIL unsafe zip');
            return false;
        }

        return $this->completeCoreUpdate($tmpExtract, $tag);
    }

    /**
     * Install an already extracted core package and finalize it.
     *
     * @param string      $tmpExtract Directory the archive was extracted into.
     * @param string|null $tag        Version being applied; when null it is read
     *                                from the VERSION file in the package.
     */
    private function completeCoreUpdate(string $tmpExtract, ?string $tag = null): bool
    {
        // A GitHub archive wraps everything in a single "<project>-<version>/"
        // directory; a hand-made release ZIP usually has the files at the root
        // but may also contain exactly one real directory (e.g. lib/). Only
        // treat the single directory as a wrapper when it actually holds the
        // application entry points.
        $sourceDir = $tmpExtract;
        if (!file_exists($tmpExtract . '/index.php') || !file_exists($tmpExtract . '/VERSION')) {
            $topDirs = glob($tmpExtract . '*', GLOB_ONLYDIR) ?: [];
            if (count($topDirs) === 1
                && file_exists($topDirs[0] . '/index.php')
                && file_exists($topDirs[0] . '/VERSION')) {
                $sourceDir = $topDirs[0];
            }
        }
        if (!file_exists($sourceDir . '/index.php') || !file_exists($sourceDir . '/VERSION')) {
            $this->backup->deleteRecursive($tmpExtract);
            error_log('BB CORE FAIL invalid package structure');
            return false;
        }

        // Read the version shipped in the package before the files are copied:
        // the manual ZIP route has no tag to fall back on.
        $packageVersion = $this->readPackageVersion($sourceDir);
        if ($tag !== null && $packageVersion !== null && ltrim($tag, 'v') !== ltrim($packageVersion, 'v')) {
            error_log('BB CORE FAIL: package VERSION (' . $packageVersion . ') does not match requested tag (' . $tag . ')');
            $this->backup->deleteRecursive($tmpExtract);
            return false;
        }
        $version = $tag !== null ? $tag : $packageVersion;

        $dataDir = dirname($this->manifestPath);
        $lock = $this->acquireUpdateLock($dataDir);
        if ($lock === null) {
            error_log('BB CORE FAIL: another update is already running');
            $this->backup->deleteRecursive($tmpExtract);
            return false;
        }
        $maintenanceFile = $dataDir . '/.maintenance';
        @file_put_contents($maintenanceFile, (string)time());

        try {
            $dbBackup = $this->backupDatabaseBeforeMigrate($dataDir);
            if (empty($dbBackup['ok'])) {
                error_log('BB CORE FAIL: database backup failed, aborting update: ' . ($dbBackup['error'] ?? 'unknown error'));
                $this->backup->deleteRecursive($tmpExtract);
                return false;
            }

            $backupPath = $this->backup->backupCore();
            if ($backupPath === null) {
                error_log('BB CORE FAIL: backup failed, aborting update');
                $this->backup->deleteRecursive($tmpExtract);
                return false;
            }

            $root = $this->rootDir;

            try {
                $this->stripPreservedPackageEntries($sourceDir);
                $this->backup->copyRecursive($sourceDir, $root);
            } catch (\Throwable $e) {
                // The files may be half copied (full disk, permissions): put the
                // previous installation back before reporting the failure.
                if (!$this->backup->restoreCoreBackup($backupPath)) {
                    error_log('BB CORE FAIL: rollback could not restore the backup at ' . $backupPath);
                }
                $this->backup->deleteRecursive($tmpExtract);
                error_log('BB CORE FAIL copy error: ' . $e->getMessage());
                return false;
            }
            $this->backup->deleteRecursive($tmpExtract);

            try {
                $this->flattenNestedCoreDir($root);
            } catch (\Throwable $e) {
                // Moving the nested package into place is still part of the file
                // installation: undo it exactly like a failed copy.
                if (!$this->backup->restoreCoreBackup($backupPath)) {
                    error_log('BB CORE FAIL: rollback could not restore the backup at ' . $backupPath);
                }
                error_log('BB CORE FAIL while flattening the package: ' . $e->getMessage());
                return false;
            }
            error_log('BB CORE extracted');

            $result = $this->finalizeCoreUpdate($root, $version);
            if ($result && (!is_file($root . '/index.php') || !is_file($root . '/VERSION'))) {
                error_log('BB CORE FAIL: post-update verification failed (missing index.php or VERSION)');
                return false;
            }
            return $result;
        } finally {
            @unlink($maintenanceFile);
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * Exclusive lock preventing two concurrent core updates.
     *
     * @return resource|null
     */
    private function acquireUpdateLock(string $dataDir)
    {
        if (!is_dir($dataDir)) {
            @mkdir($dataDir, 0755, true);
        }
        $fp = @fopen($dataDir . '/.update.lock', 'c');
        if ($fp === false) {
            return null;
        }
        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            @fclose($fp);
            return null;
        }
        return $fp;
    }

    /**
     * Consistent, verified database backup before a core update.
     * Returns the helper result; callers abort the update on failure.
     *
     * @return array{ok:bool,path:?string,error:?string,skipped:bool}
     */
    private function backupDatabaseBeforeMigrate(string $dataDir): array
    {
        $configPath = rtrim($this->rootDir, '/') . '/config.json';
        if (!is_file($configPath)) {
            return ['ok' => true, 'path' => null, 'error' => null, 'skipped' => true];
        }
        $config = json_decode((string)@file_get_contents($configPath), true);
        if (!is_array($config)) {
            // Let finalization report the corrupted config; there is no usable
            // database configuration to back up from.
            return ['ok' => true, 'path' => null, 'error' => null, 'skipped' => true];
        }
        $backupDir = rtrim($dataDir, '/') . '/backups';
        return bb_backup_database(null, $config, $backupDir, 'db');
    }


    /**
     * Extract a version number from a package VERSION file.
     * Returns null when the file is missing or does not look like a version.
     */
    private function readPackageVersion(string $sourceDir): ?string
    {
        $raw = @file_get_contents($sourceDir . '/VERSION');
        if ($raw === false) {
            return null;
        }
        $version = trim($raw);
        if ($version === '' || !preg_match('/^v?\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $version)) {
            return null;
        }
        return $version;
    }

    /**
     * GitHub archives sometimes contain a top-level project folder that ends up
     * nested inside the installation root (e.g. bulletinbored-core-1.0.0/).
     * Move its contents one level up and remove the wrapper directory.
     */
    /**
     * Remove installation-owned state files from an extracted package so a
     * core update cannot reset them (the active theme in data/themes.json,
     * extension state, language metadata, config and user directories).
     */
    private function stripPreservedPackageEntries(string $packageDir): void
    {
        $stateFiles = array_fill_keys(UpdateBackup::PACKAGE_STATE_FILES, true);
        $userDirs = array_fill_keys(UpdateBackup::PACKAGE_USER_DIRS, true);

        foreach ($this->backup->listEntries($packageDir) as $entry) {
            $base = basename($entry);
            if (isset($userDirs[$base])) {
                $this->backup->deleteRecursive($entry);
                continue;
            }
            if ($base === 'data' && is_dir($entry) && !is_link($entry)) {
                foreach ($this->backup->listEntries($entry) as $dataEntry) {
                    if (isset($stateFiles['data/' . basename($dataEntry)])) {
                        $this->backup->deleteRecursive($dataEntry);
                    }
                }
                continue;
            }
            if (isset($stateFiles[$base])) {
                $this->backup->deleteRecursive($entry);
            }
        }
    }

    private function flattenNestedCoreDir(string $root): void
    {
        foreach (glob($root . '/bulletinbored-core-*', GLOB_ONLYDIR) ?: [] as $nested) {
            // User-owned state must survive the nested-wrapper flatten too.
            $this->stripPreservedPackageEntries($nested);
            // listEntries(), not glob(): glob('*') skips dotfiles, so a nested
            // package would lose .htaccess while the wrapper directory (and
            // whatever it still contains) was deleted.
            foreach ($this->backup->listEntries($nested) as $item) {
                $base = basename($item);
                $dest = $root . '/' . $base;
                if (is_dir($item) && !is_link($item)) {
                    $this->backup->copyRecursive($item, $dest);
                } elseif (is_file($item)) {
                    if (is_dir($dest)) {
                        $this->backup->deleteRecursive($dest);
                    }
                    // copyRecursive() checks the result and throws; a bare
                    // copy() would fail silently on a full disk.
                    $this->backup->copyRecursive($item, $dest);
                }
            }
            $this->backup->deleteRecursive($nested);
        }
    }

    /**
     * Post-copy steps shared by every core update route.
     *
     * Keeping them in one place is what makes "update from upload" behave like
     * "update from repository": installer scripts are removed, the version is
     * recorded in the manifest, in VERSION and in config.json, and the update
     * cache is cleared.
     */
    /**
     * Post-copy steps shared by every core update route.
     *
     * Every metadata write is verified: the update is reported as successful
     * only when VERSION, config.json and the manifest all carry the new
     * version. The files themselves are already in place at this point, so a
     * failure here is reported (and logged with the exact step) instead of
     * leaving a silent mismatch between the code and the recorded version; a
     * retry re-runs the copy and the metadata writes idempotently.
     */
    private function finalizeCoreUpdate(string $root, ?string $version): bool
    {
        $this->removeInstallerScripts($root);

        $failures = [];
        $normalized = $version !== null ? ltrim(trim($version), 'v') : '';
        if ($normalized !== '' && preg_match('/^\d+\.\d+\.\d+/', $normalized)) {
            if (!$this->setVersion('core', 'core', $normalized)) {
                $failures[] = 'update manifest';
            }

            $versionFile = rtrim($root, '/') . '/VERSION';
            if (is_file($versionFile) && !$this->writeFileAtomically($versionFile, $normalized)) {
                $failures[] = 'VERSION';
            }

            if (!$this->updateVersionInConfig($root, $normalized)) {
                $failures[] = 'config.json';
            }
        } else {
            error_log('BB CORE WARN: package version unknown, version metadata left unchanged');
        }

        $this->fetcher->clearCache();

        if (!empty($failures)) {
            error_log('BB CORE FAIL: files updated but version metadata not finalized ('
                . implode(', ', $failures) . '). Fix permissions and re-run the update.');
            return false;
        }
        return true;
    }

    /**
     * Update the version stored in config.json (or the legacy config.php).
     * Returns false when the file exists but could not be updated.
     */
    private function updateVersionInConfig(string $root, string $tag): bool
    {
        $configJsonPath = rtrim($root, '/') . '/config.json';
        $legacyConfigPath = rtrim($root, '/') . '/config.php';
        $version = ltrim($tag, 'v');

        if (file_exists($configJsonPath)) {
            if (!is_writable($configJsonPath)) {
                error_log('UpdateManager: config.json is not writable, version not updated');
                return false;
            }
            $raw = @file_get_contents($configJsonPath);
            $config = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($config)) {
                error_log('UpdateManager: config.json is not valid JSON, version not updated');
                return false;
            }
            $config['version'] = $version;
            $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            if (!is_string($json)) {
                error_log('UpdateManager: cannot encode config.json, version not updated');
                return false;
            }
            return $this->writeFileAtomically($configJsonPath, $json, true);
        }

        if (file_exists($legacyConfigPath)) {
            if (!is_writable($legacyConfigPath)) {
                error_log('UpdateManager: config.php is not writable, version not updated');
                return false;
            }
            $content = @file_get_contents($legacyConfigPath);
            if (!is_string($content)) {
                return false;
            }
            $updated = preg_replace(
                '/\$config\[\'version\'\]\s*=\s*\'[^\']*\';/',
                "\$config['version'] = '{$version}';",
                $content
            );
            if (!is_string($updated)) {
                return false;
            }
            return $this->writeFileAtomically($legacyConfigPath, $updated);
        }

        // No configuration file at all: there is no version to update, but that
        // is not an error (fresh unpack, tests).
        return true;
    }

    /**
     * Return the extension catalog, refreshing it from the mirror when the
     * local cache (data/catalog.json) is missing or older than $ttl seconds.
     * Falls back to the local cache when the mirror is unreachable.
     */
    public function getCatalog(bool $forceRefresh = false, int $ttl = 3600): array
    {
        $localPath = __DIR__ . '/../data/catalog.json';
        $local = [];
        if (file_exists($localPath)) {
            $decoded = json_decode((string)file_get_contents($localPath), true);
            if (is_array($decoded)) {
                $local = $decoded;
            }
        }

        $isFresh = file_exists($localPath) && (time() - (int)@filemtime($localPath)) < $ttl;
        if (!$forceRefresh && $isFresh && !empty($local)) {
            return $local;
        }

        if (!empty($this->updateMirror)) {
            $json = $this->fetcher->httpGet($this->updateMirror . '/catalog.json', 10);
            if ($json !== null) {
                $remote = json_decode($json, true);
                if (is_array($remote)) {
                    $dir = dirname($localPath);
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0755, true);
                    }
                    require_once __DIR__ . '/ConfigManager.php';
                    ConfigManager::writeJson($localPath, $remote);
                    return $remote;
                }
            }
        }

        return $local;
    }

    public function applyExtensionUpdate(string $type, string $name, string $tag, ?string $repoUrl = null): bool
    {
        $key = strtolower($name);

        // Resolve the repository from the (auto-refreshed) catalog. The local
        // data/catalog.json was previously used alone and could be stale, which
        // made updates for newly catalogued extensions fail.
        if (!$repoUrl) {
            foreach ($this->getCatalog() as $item) {
                if (strtolower($item['name'] ?? '') === $key && strtolower($item['type'] ?? '') === $type) {
                    $repoUrl = $item['repo'] ?? null;
                    break;
                }
            }
        }

        // Fall back to the repository recorded at install time: a plugin/theme
        // may be installed from a repo without being present in the catalog
        // (e.g. sitemapbored), which previously made every update fail.
        if (!$repoUrl) {
            $installedPath = __DIR__ . '/../data/installed.json';
            if (file_exists($installedPath)) {
                $installed = json_decode(file_get_contents($installedPath), true);
                $group = $type === 'theme' ? 'themes' : 'plugins';
                $entry = $installed[$group][$name] ?? $installed[$group][strtolower($name)] ?? null;
                if (is_array($entry) && !empty($entry['repo'])) {
                    $repoUrl = $entry['repo'];
                }
            }
        }

        if (!$repoUrl || !preg_match('#github\.com/([^/]+)/([^/]+?)(?:\.git)?/?$#i', $repoUrl, $m)) {
            error_log('BB EXTENSION UPDATE: no repository resolved for ' . $type . ' "' . $name . '" (checked mirror catalog, local catalog, installed.json)');
            return false;
        }

        $zipUrl = 'https://github.com/' . rawurlencode($m[1]) . '/' . rawurlencode($m[2]) . '/archive/refs/tags/' . rawurlencode($tag) . '.zip';
        $tmpZip = tempnam(sys_get_temp_dir(), 'bbext') . '.zip';
        $data = $this->fetcher->httpGet($zipUrl, 30);
        if ($data === null) {
            error_log('BB EXTENSION UPDATE: download failed for ' . $name . ' tag ' . $tag . ' (' . $zipUrl . ')');
            return false;
        }
        file_put_contents($tmpZip, $data);

        return $this->applyExtensionUpdateFromZip($type, $name, $tmpZip);
    }

    /**
     * Remove the web installer scripts after a core update.
     *
     * Only the setup wizards are removed: they can create a config.json and
     * reset the database, so they must not survive on a live installation.
     * api/install.php is deliberately kept — it is a runtime admin endpoint
     * (plugin/theme install from the catalog) protected by a database-backed
     * administrator check, and deleting it would leave updated installations
     * different from freshly installed ones.
     */
    private function removeInstallerScripts(string $root): void
    {
        if (!file_exists($root . '/config.json')) {
            return;
        }
        $installerScripts = [
            $root . '/install.php',
            $root . '/install2.php',
            $root . '/install3.php',
        ];
        foreach ($installerScripts as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }

    public function getRemoteVersion(string $type, string $name, ?string $repoUrl = null): ?string
    {
        return $this->fetcher->fetchRemoteVersion($type, $name, $repoUrl);
    }

    public function getLockedExtensions(): array
    {
        return ['php', 'css', 'js', 'json', 'sql', 'html', 'md', 'txt', 'ico', 'gif', 'png', 'jpg', 'jpeg', 'svg', 'webp', 'woff', 'woff2', 'ttf', 'eot'];
    }

    public function backupCore(): ?string
    {
        return $this->backup->backupCore();
    }

    public function restoreCoreBackup(string $backupPath): bool
    {
        return $this->backup->restoreCoreBackup($backupPath);
    }

    public function listBackups(): array
    {
        return $this->backup->listBackups();
    }
}
