<?php

function handle_admin_plugins(string $method): \Bulletin\Response|bool
{
    global $config, $pluginManager, $updateManager;
    bb_require_permission('plugins.manage');

    $adminPluginError = '';
    $adminPluginSuccess = '';
    if ($method === 'POST' && isset($_POST['csrf_token'])) {
        if (!csrf_validate_request()) {
            $adminPluginError = 'Invalid CSRF token';
        } elseif (!rate_limit('admin_plugins', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            $adminPluginError = 'You are performing too many plugin operations. Please try again later.';
        } else {
            if (isset($_POST['toggle_safe_mode'])) {
                $safeFile = __DIR__ . '/../../../data/.safe_mode';
                if (is_file($safeFile)) {
                    @unlink($safeFile);
                    $adminPluginSuccess = 'Plugin recovery mode disabled';
                    log_admin_action('plugin_safe_mode_disable');
                } else {
                    @file_put_contents($safeFile, (string)time());
                    $adminPluginSuccess = 'Plugin recovery mode enabled: reload the admin panel without plugins, then disable or remove the problematic plugin';
                    log_admin_action('plugin_safe_mode_enable');
                }
            } elseif (isset($_POST['save_plugin_settings'])) {
                $allowCatalogOnly = !empty($_POST['allow_catalog_only']) ? 1 : 0;
                $verifyFiles = !empty($_POST['plugin_verify_files']) ? 1 : 0;
                $saved = ConfigManager::update(function (array $fresh) use ($allowCatalogOnly, $verifyFiles): array {
                    $fresh['allow_catalog_only'] = $allowCatalogOnly;
                    $fresh['plugin_verify_files'] = $verifyFiles;
                    return $fresh;
                });
                if ($saved) {
                    $config = ConfigManager::read();
                    $adminPluginSuccess = t('settings_saved');
                } else {
                    $adminPluginError = 'Failed to save settings';
                }
            } elseif (isset($_POST['install_plugin']) && !empty($_FILES['plugin_zip']['tmp_name'])) {
                if (!empty($config['allow_catalog_only'])) {
                    $adminPluginError = 'Catalog-only mode: direct ZIP installation is disabled. Install plugins from the official catalog.';
                    log_security_event('plugin_install', ['plugin' => $_POST['plugin_name'] ?? 'unknown', 'success' => 0, 'message' => $adminPluginError]);
                } else {
                    $tmpPath = $_FILES['plugin_zip']['tmp_name'];
                    $result = $pluginManager->installFromZip($tmpPath);
                    log_security_event('plugin_install', ['plugin' => $_POST['plugin_name'] ?? 'unknown', 'success' => (int)$result['success'], 'message' => $result['message']]);
                    if ($result['success']) {
                        $adminPluginSuccess = $result['message'];
                    } else {
                        $adminPluginError = $result['message'];
                    }
                }
            } elseif (isset($_POST['install_from_catalog'])) {
                require_once __DIR__ . '/../../../lib/CatalogResolver.php';
                $tag = $_POST['tag'] ?? null;
                $name = strtolower(trim($_POST['plugin_name'] ?? ''));
                $result = bb_install_catalog_extension('plugin', $name, !empty($config['allow_catalog_only']), $tag, $_POST['repo'] ?? null);
                if (!empty($result['success'])) {
                    bb_installed_record_save('plugin', $name, (string)($result['repo'] ?? ''), (string)($result['manifest']['version'] ?? '1.0.0'));
                    $adminPluginSuccess = 'Installed from catalog';
                } else {
                    $adminPluginError = $result['message'];
                }
            } elseif (isset($_POST['delete_plugin'])) {
                $pluginName = $_POST['plugin_name'] ?? '';
                $result = $pluginManager->uninstall($pluginName);
                if ($result['success']) {
                    $adminPluginSuccess = $result['message'];
                    log_admin_action('plugin_delete', ['plugin' => $pluginName]);
                } else {
                    $adminPluginError = $result['message'];
                }
            } elseif (isset($_POST['action'])) {
                $pluginName = $_POST['plugin_name'] ?? '';
                if ($_POST['action'] === 'enable') {
                    $result = $pluginManager->enableWithDeps($pluginName);
                    if (!empty($result['success'])) {
                        $adminPluginSuccess = 'Plugin enabled';
                        if (!empty($result['enabled'])) {
                            $adminPluginSuccess .= ': ' . implode(', ', $result['enabled']);
                        }
                        log_admin_action('plugin_enable', ['plugin' => $pluginName]);
                    } else {
                        $details = [];
                        foreach (($result['failed'] ?? []) as $failedName => $reason) {
                            $details[] = $failedName . ': ' . $reason;
                        }
                        $adminPluginError = 'Plugin not found or dependencies not met';
                        if ($details !== []) {
                            $adminPluginError .= ' (' . implode('; ', $details) . ')';
                        }
                    }
                } elseif ($_POST['action'] === 'disable') {
                    if ($pluginManager->disable($pluginName)) {
                        $adminPluginSuccess = 'Plugin disabled';
                        log_admin_action('plugin_disable', ['plugin' => $pluginName]);
                    } else {
                        $adminPluginError = 'Plugin not found';
                    }
                }
            }
        }
    }

    $allPlugins = $pluginManager->getAll();
    $missingPlugins = $pluginManager->removeMissing();
    if (!empty($missingPlugins)) {
        $installedPath = __DIR__.'/../../../data/installed.json';
        $installed = file_exists($installedPath) ? json_decode(file_get_contents($installedPath), true) : ['plugins'=>[], 'themes'=>[]];
        foreach ($missingPlugins as $removed) {
            $key = strtolower($removed);
            unset($installed['plugins'][$key]);
        }
        ConfigManager::writeJson($installedPath, $installed);
    }
    include __DIR__ . '/../../../views/admin_plugins.php';
    return true;
}
