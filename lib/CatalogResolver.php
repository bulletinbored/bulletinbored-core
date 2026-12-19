<?php

/**
 * CatalogResolver — single source of truth for catalog-backed extension
 * installations. The repository (and installability in catalog-only mode) is
 * always resolved server-side from the verified catalog; request fields can
 * never substitute a different repository.
 */

function bb_catalog_load(?array $catalog = null): array
{
    if (is_array($catalog)) {
        return $catalog;
    }
    $app = class_exists('App', false) ? App::getInstance() : null;
    $um = $app?->updateManager;
    if ($um instanceof UpdateManager) {
        try {
            return $um->getCatalog();
        } catch (\Throwable $e) {
        }
    }
    $path = dirname(__DIR__) . '/data/catalog.json';
    if (is_file($path)) {
        $data = json_decode((string)@file_get_contents($path), true);
        if (is_array($data)) {
            return $data;
        }
    }
    return [];
}

function bb_catalog_find(string $type, string $name, ?array $catalog = null): ?array
{
    $type = strtolower(trim($type));
    $name = strtolower(trim($name));
    if ($type === '' || $name === '') {
        return null;
    }
    foreach (bb_catalog_load($catalog) as $item) {
        if (!is_array($item)) {
            continue;
        }
        if (strtolower((string)($item['name'] ?? '')) === $name
            && strtolower((string)($item['type'] ?? '')) === $type) {
            return $item;
        }
    }
    return null;
}

function bb_catalog_item_installable(array $item, bool $catalogOnly): bool
{
    if (!$catalogOnly) {
        return true;
    }
    if (($item['official'] ?? false) !== true) {
        return false;
    }
    return ($item['author_type'] ?? '') !== 'third_party';
}

function bb_catalog_validate_tag(?string $tag): ?string
{
    if ($tag === null) {
        return null;
    }
    $tag = trim($tag);
    if ($tag === '') {
        return null;
    }
    if (str_contains($tag, '..') || !preg_match('#^[A-Za-z0-9._/-]+$#', $tag)) {
        return null;
    }
    return $tag;
}

/**
 * Resolve and install an extension from the server-side catalog.
 *
 * @return array{success:bool,message:string,manifest?:array,repo?:string}
 */
function bb_install_catalog_extension(
    string $type,
    string $name,
    bool $catalogOnly,
    ?string $requestedTag = null,
    ?string $fallbackRepo = null,
    ?array $catalog = null
): array
{
    $type = strtolower(trim($type));
    $name = strtolower(trim($name));
    if (!in_array($type, ['plugin', 'theme'], true) || $name === '') {
        return ['success' => false, 'message' => 'Invalid catalog item'];
    }

    $item = bb_catalog_find($type, $name, $catalog);
    if ($item === null) {
        if ($catalogOnly) {
            return ['success' => false, 'message' => 'Catalog-only mode: this entry is not present in the catalog.'];
        }
        $repo = trim((string)$fallbackRepo);
        if ($repo === '' || !preg_match('#^https?://#i', $repo)) {
            return ['success' => false, 'message' => 'Invalid catalog item'];
        }
    } else {
        if (!bb_catalog_item_installable($item, $catalogOnly)) {
            return ['success' => false, 'message' => 'Catalog-only mode: third-party extensions cannot be installed. Only bulletinbored team extensions are allowed.'];
        }
        $repo = trim((string)($item['repo'] ?? ''));
        if ($repo === '' || !preg_match('#^https?://#i', $repo)) {
            return ['success' => false, 'message' => 'Invalid catalog repository'];
        }
    }

    $tag = bb_catalog_validate_tag($requestedTag);
    if ($requestedTag !== null && trim($requestedTag) !== '' && $tag === null) {
        return ['success' => false, 'message' => 'Invalid tag'];
    }

    if ($type === 'plugin') {
        require_once __DIR__ . '/PluginManager.php';
        $pm = new PluginManager(dirname(__DIR__) . '/plugins', dirname(__DIR__) . '/data/plugins.json');
        $result = $pm->installFromRepo($repo, $tag, $name);
    } else {
        require_once __DIR__ . '/ThemeManager.php';
        $tm = new ThemeManager(dirname(__DIR__) . '/themes', dirname(__DIR__) . '/data/themes.json', 'freshbored');
        $result = $tm->installFromRepo($repo, $tag, $name);
    }
    $result['repo'] = $repo;
    return $result;
}

function bb_installed_record_save(string $type, string $name, string $repo, string $version): bool
{
    $installedPath = dirname(__DIR__) . '/data/installed.json';
    $installed = ['plugins' => [], 'themes' => []];
    if (is_file($installedPath)) {
        $decoded = json_decode((string)@file_get_contents($installedPath), true);
        if (is_array($decoded)) {
            $installed = array_merge($installed, $decoded);
        }
    }
    $group = $type === 'theme' || $type === 'themes' ? 'themes' : 'plugins';
    if (!isset($installed[$group]) || !is_array($installed[$group])) {
        $installed[$group] = [];
    }
    $installed[$group][strtolower($name)] = [
        'name' => strtolower($name),
        'repo' => $repo,
        'version' => $version,
        'installed_at' => date('c'),
    ];
    require_once __DIR__ . '/ConfigManager.php';
    return ConfigManager::writeJson($installedPath, $installed);
}
