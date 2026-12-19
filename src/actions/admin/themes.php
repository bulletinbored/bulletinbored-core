<?php

function handle_admin_themes(string $method): \Bulletin\Response|bool
{
    global $config, $themeManager, $updateManager;
    bb_require_permission('themes.manage');

    $adminThemeError = '';
    $adminThemeSuccess = '';
    if ($method === 'POST' && isset($_POST['csrf_token'])) {
        if (!csrf_validate_request()) {
            $adminThemeError = 'Invalid CSRF token';
        } elseif (!rate_limit('admin_themes', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            $adminThemeError = 'You are performing too many theme operations. Please try again later.';
        } else {
            if (isset($_POST['install_theme']) && !empty($_FILES['theme_zip']['tmp_name'])) {
                if (!empty($config['allow_catalog_only'])) {
                    $adminThemeError = 'Catalog-only mode: direct ZIP installation is disabled. Install themes from the official catalog.';
                } else {
                    $tmpPath = $_FILES['theme_zip']['tmp_name'];
                    $result = $themeManager->installFromZip($tmpPath);
                    if ($result['success']) {
                        $adminThemeSuccess = $result['message'];
                    } else {
                        $adminThemeError = $result['message'];
                    }
                }
            } elseif (isset($_POST['install_from_catalog'])) {
                require_once __DIR__ . '/../../../lib/CatalogResolver.php';
                $tag = $_POST['tag'] ?? null;
                $name = strtolower(trim($_POST['theme_name'] ?? ''));
                $result = bb_install_catalog_extension('theme', $name, !empty($config['allow_catalog_only']), $tag, $_POST['repo'] ?? null);
                if (!empty($result['success'])) {
                    bb_installed_record_save('theme', $name, (string)($result['repo'] ?? ''), (string)($result['manifest']['version'] ?? '1.0.0'));
                    $adminThemeSuccess = 'Installed from catalog';
                } else {
                    $adminThemeError = $result['message'];
                }
            } elseif (isset($_POST['activate_theme'])) {
                $themeName = $_POST['theme_name'] ?? '';
                if ($themeManager->activate($themeName)) {
                    $adminThemeSuccess = 'Theme activated';
                    log_admin_action('theme_activate', ['theme' => $themeName]);
                } else {
                    $adminThemeError = 'Theme not found';
                }
            } elseif (isset($_POST['delete_theme'])) {
                $themeName = $_POST['theme_name'] ?? '';
                $result = $themeManager->delete($themeName);
                if ($result['success']) {
                    $adminThemeSuccess = $result['message'];
                    log_admin_action('theme_delete', ['theme' => $themeName]);
                } else {
                    $adminThemeError = $result['message'];
                }
            } elseif (isset($_POST['save_theme_settings'])) {
                $allowCatalogOnly = !empty($_POST['allow_catalog_only']) ? 1 : 0;
                $saved = ConfigManager::update(function (array $fresh) use ($allowCatalogOnly): array {
                    $fresh['allow_catalog_only'] = $allowCatalogOnly;
                    return $fresh;
                });
                if ($saved) {
                    $config = ConfigManager::read();
                    $adminThemeSuccess = t('settings_saved');
                } else {
                    $adminThemeError = 'Failed to save settings';
                }
            }
        }
    }

    $allThemes = $themeManager->getAll();
    $missingThemes = $themeManager->removeMissing();
    if (!empty($missingThemes)) {
        $installedPath = __DIR__.'/../../../data/installed.json';
        $installed = file_exists($installedPath) ? json_decode(file_get_contents($installedPath), true) : ['plugins'=>[], 'themes'=>[]];
        foreach ($missingThemes as $removed) {
            $key = strtolower($removed);
            unset($installed['themes'][$key]);
        }
        ConfigManager::writeJson($installedPath, $installed);
    }
    include __DIR__ . '/../../../views/admin_themes.php';
    return true;
}
