<?php

function bb_can_manage_extension_type(string $type): bool
{
    $authz = App::getInstance()->authz;
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($authz === null || $uid <= 0) {
        return false;
    }
    return $authz->can($uid, $type === 'theme' ? 'themes.manage' : 'plugins.manage');
}

function handle_admin_catalog(string $method): \Bulletin\Response|bool
{
    global $config, $updateManager;
    require_once __DIR__ . '/../../../lib/CatalogResolver.php';

    $adminCatalogError = '';
    $adminCatalogSuccess = '';
    if ($method === 'POST' && isset($_POST['csrf_token'])) {
        if (!csrf_validate_request()) {
            $adminCatalogError = 'Invalid CSRF token';
        } elseif (!rate_limit('admin_catalog', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            $adminCatalogError = 'You are performing too many catalog operations. Please try again later.';
        } elseif (isset($_POST['uninstall_from_catalog'])) {
            $name = strtolower(trim($_POST['name'] ?? ''));
            $type = strtolower(trim($_POST['type'] ?? ''));
            if ($name === '' || !in_array($type, ['plugin', 'theme'])) {
                $adminCatalogError = 'Invalid request';
            } elseif (!bb_can_manage_extension_type($type)) {
                $adminCatalogError = 'Not authorized';
            } else {
                $baseDir = $type === 'plugin' ? __DIR__ . '/../../../plugins' : __DIR__ . '/../../../themes';
                $target = $baseDir.'/'.$name;
                if (is_dir($target)) {
                    require_once __DIR__ . '/../../../lib/PluginManager.php';
                    require_once __DIR__ . '/../../../lib/ThemeManager.php';
                    if ($type === 'plugin') {
                        $pm = new PluginManager(__DIR__ . '/../../../plugins', __DIR__ . '/../../../data/plugins.json');
                        $pm->uninstall($name);
                    } else {
                        $tm = new ThemeManager(__DIR__ . '/../../../themes', __DIR__ . '/../../../data/themes.json', 'freshbored');
                        $tm->delete($name);
                    }
                }
                $installedPath = __DIR__.'/../../../data/installed.json';
                $installed = file_exists($installedPath) ? json_decode(file_get_contents($installedPath), true) : ['plugins'=>[], 'themes'=>[]];
                unset($installed[$type.'s'][$name]);
                ConfigManager::writeJson($installedPath, $installed);
                $adminCatalogSuccess = 'Uninstalled successfully';
            }
        } elseif (isset($_POST['install_from_catalog'])) {
            $name = strtolower(trim($_POST['name'] ?? ''));
            $type = strtolower(trim($_POST['type'] ?? ''));
            $tag = $_POST['tag'] ?? null;
            if ($name === '' || !in_array($type, ['plugin', 'theme'])) {
                $adminCatalogError = 'Invalid request';
            } elseif (!bb_can_manage_extension_type($type)) {
                $adminCatalogError = 'Not authorized';
            } else {
                $result = bb_install_catalog_extension($type, $name, !empty($config['allow_catalog_only']), $tag, $_POST['repo'] ?? null);
                if (!empty($result['success'])) {
                    bb_installed_record_save($type, $name, (string)($result['repo'] ?? ''), (string)($result['manifest']['version'] ?? '1.0.0'));
                    $adminCatalogSuccess = 'Installed successfully';
                } else {
                    $adminCatalogError = $result['message'];
                }
            }
        }
    }

    $catalogMirrorBase = !empty($config['update_mirror']) ? rtrim($config['update_mirror'], '/') : 'https://extend.bulletinbored.net';
    $remoteCatalogRaw = @file_get_contents($catalogMirrorBase . '/catalog.json');
    $remoteCatalog = is_string($remoteCatalogRaw) ? json_decode($remoteCatalogRaw, true) : null;
    if (is_array($remoteCatalog)) {
        $catalog = $remoteCatalog;
    } else {
        $catalog = json_decode(file_get_contents(__DIR__.'/../../../data/catalog.json'), true) ?: [];
    }
    $installed = json_decode(file_get_contents(__DIR__.'/../../../data/installed.json'), true) ?: ['plugins'=>[], 'themes'=>[]];

    // The mirror catalog carries categories; older local catalogs may not.
    // Keep the same category names used by extend.bulletinbored.net and give
    // known first-party components a sensible fallback.
    $categoryDefaults = [
        'core' => 'Core',
        'editbored' => 'Content & Editing',
        'bellbored' => 'Communication',
        'textmebored' => 'Communication',
        'hellobored' => 'Developer Tools',
        'updownbored' => 'Engagement & Social',
        'signaturebored' => 'Engagement & Social',
        'socialbored' => 'Engagement & Social',
        'sitemapbored' => 'SEO & Discovery',
        'backbored' => 'Performance & Maintenance',
        'altchabored' => 'Security',
        'freshbored' => 'Themes',
    ];
    foreach ($catalog as &$catalogItem) {
        $itemName = strtolower((string)($catalogItem['name'] ?? ''));
        $itemType = strtolower((string)($catalogItem['type'] ?? 'plugin'));
        $category = trim((string)($catalogItem['category'] ?? ''));
        if ($category === '') {
            $category = $categoryDefaults[$itemName]
                ?? ($itemType === 'theme' ? 'Themes' : ($itemType === 'core' ? 'Core' : 'Other'));
        }
        $catalogItem['category'] = $category;
        $catalogItem['tags'] = is_array($catalogItem['tags'] ?? null) ? $catalogItem['tags'] : [];
    }
    unset($catalogItem);

    $search = strtolower(trim($_GET['q'] ?? ''));
    if ($search !== '') {
        $catalog = array_filter($catalog, function($item) use ($search) {
            return str_contains(strtolower($item['name'] ?? ''), $search) || str_contains(strtolower($item['description'] ?? ''), $search);
        });
    }
    $typeFilter = strtolower(trim($_GET['type'] ?? ''));
    if ($typeFilter !== '' && $typeFilter !== 'all') {
        $catalog = array_filter($catalog, fn($item) => strtolower($item['type'] ?? '') === $typeFilter);
    }

    $catalogCategoryCounts = [];
    foreach ($catalog as $catalogItem) {
        $category = (string)($catalogItem['category'] ?? 'Other');
        $catalogCategoryCounts[$category] = ($catalogCategoryCounts[$category] ?? 0) + 1;
    }

    $categoryFilter = trim((string)($_GET['category'] ?? ''));
    if ($categoryFilter !== '' && strtolower($categoryFilter) !== 'all') {
        $catalog = array_filter($catalog, fn($item) => (string)($item['category'] ?? 'Other') === $categoryFilter);
    }

    foreach ($catalog as $item) {
        $name = strtolower($item['name'] ?? '');
        $type = strtolower($item['type'] ?? '');
        if (!in_array($type, ['plugin', 'theme'], true)) {
            continue;
        }
        $group = $type . 's';
        $baseDir = $type === 'plugin' ? __DIR__ . '/../../../plugins' : __DIR__ . '/../../../themes';
        $requiredFile = $type === 'plugin' ? '/manifest.json' : '/style.css';
        $hasFiles = is_dir($baseDir.'/'.$name) && file_exists($baseDir.'/'.$name.$requiredFile);
        if ($hasFiles) {
            $manifestPath = $baseDir.'/'.$name.'/manifest.json';
            $manifest = file_exists($manifestPath) ? json_decode(file_get_contents($manifestPath), true) : [];
            $diskVersion = is_array($manifest) && !empty($manifest['version']) ? (string)$manifest['version'] : '1.0.0';
            if (!isset($installed[$group][$name])) {
                $installed[$group][$name] = [
                    'name' => $name,
                    'repo' => $item['repo'] ?? '',
                    'version' => $diskVersion,
                    'installed_at' => date('c')
                ];
            } else {
                // Reconcile the recorded version with the manifest on disk so a
                // stale installed.json cannot report a false "Update available".
                $installed[$group][$name]['version'] = $diskVersion;
                if (empty($installed[$group][$name]['repo']) && !empty($item['repo'])) {
                    $installed[$group][$name]['repo'] = $item['repo'];
                }
            }
        }
    }

    foreach (['plugins','themes'] as $group) {
        foreach ($installed[$group] as $name => $data) {
            $baseDir = $group === 'plugins' ? __DIR__ . '/../../../plugins' : __DIR__ . '/../../../themes';
            $requiredFile = $group === 'plugins' ? '/manifest.json' : '/style.css';
            if (!is_dir($baseDir.'/'.$name) || !file_exists($baseDir.'/'.$name.$requiredFile)) {
                unset($installed[$group][$name]);
            }
        }
    }
    if (is_array($installed)) {
        ConfigManager::writeJson(__DIR__.'/../../../data/installed.json', $installed);
    }

    $catalogRemoteVersions = [];
    foreach ($catalog as $item) {
        $name = strtolower($item['name'] ?? '');
        $type = strtolower($item['type'] ?? '');
        $repo = $item['repo'] ?? '';
        // Type-scoped key: plugins and themes can share names.
        $catalogRemoteVersions[$type . ':' . $name] = $updateManager->getRemoteVersion($type, $name, $repo);
    }

    include __DIR__ . '/../../../views/admin_catalog.php';
    return true;
}
