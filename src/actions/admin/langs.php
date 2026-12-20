<?php

function handle_admin_langs(string $method)
{
    global $config, $pdo, $updateManager;
    bb_require_permission('langs.manage');

    $langMirrorBase = !empty($config['update_mirror']) ? rtrim($config['update_mirror'], '/') : 'https://extend.bulletinbored.net';
    $languageStatus = [];
    if ($updateManager instanceof UpdateManager) {
        $languageStatus = $updateManager->checkLanguages(false, $langMirrorBase);
    }
    $langSuccess = $_SESSION['lang_success'] ?? '';
    $langError = $_SESSION['lang_error'] ?? '';
    unset($_SESSION['lang_success'], $_SESSION['lang_error']);
    if ($method === 'POST' && isset($_POST['csrf_token'])) {
        if (!csrf_validate_request()) {
            $langError = 'Invalid CSRF token';
        } elseif (!rate_limit('admin_langs', 20, 3600, (string)($_SESSION['user_id'] ?? 0))) {
            $langError = 'You are performing too many language operations. Please try again later.';
        } else {
            if (isset($_POST['save_lang_settings'])) {
                $defaultLang = trim((string)($_POST['default_lang'] ?? ($config['default_lang'] ?? 'en')));
                $installedLangs = [];
                foreach (glob(__DIR__ . '/../../../lang/*.json') as $file) {
                    $installedLangs[] = basename($file, '.json');
                }
                $installedLangs = array_values(array_unique($installedLangs));
                $saved = ConfigManager::update(function (array $fresh) use ($defaultLang, $installedLangs): array {
                    $fresh['default_lang'] = $defaultLang;
                    $fresh['available_langs'] = $installedLangs;
                    return $fresh;
                });
                if (!$saved) {
                    $langError = 'Failed to save language settings: check config.json permissions and disk space';
                } else {
                    $config = ConfigManager::read();
                    $_SESSION['lang_success'] = 'Language settings saved';
                    return redirect(url('admin_langs'));
                }
            } elseif (isset($_POST['upload_lang']) && !empty($_FILES['lang_file']['tmp_name'])) {
                $langCode = preg_replace('/[^a-z_]/', '', strtolower($_POST['lang_code'] ?? ''));
                if ($langCode === '') {
                    $langError = 'Invalid language code';
                } else {
                    $dest = __DIR__ . '/../../../lang/'.$langCode.'.json';
                    if (file_exists($dest)) {
                        $langError = 'Language file already exists: '.escape($langCode);
                    } else {
                        $raw = file_get_contents($_FILES['lang_file']['tmp_name']);
                        if ($raw === false) {
                            $langError = 'Failed to read uploaded file';
                        } else {
                            $decoded = json_decode($raw, true);
                            $valid = is_array($decoded);
                            if ($valid) {
                                foreach ($decoded as $k => $v) {
                                    if (!is_string($k) || !is_string($v)) {
                                        $valid = false;
                                        break;
                                    }
                                }
                            }
                            if (!$valid) {
                                $langError = 'Language file must be a JSON array of "key": "translation" strings';
                            } else {
                                require_once __DIR__ . '/../../../lib/AtomicFile.php';
                                $encoded = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                if (is_string($encoded) && AtomicFile::write($dest, $encoded)) {
                                    $_SESSION['lang_success'] = 'Language file uploaded: '.escape($langCode);
                                    return redirect(url('admin_langs'));
                                } else {
                                    $langError = 'Failed to upload language file';
                                }
                            }
                        }
                    }
                }
            } elseif (isset($_POST['install_github_lang'])) {
                $langCode = preg_replace('/[^a-z_]/', '', strtolower($_POST['lang_code'] ?? ''));
                if ($langCode === '') {
                    $langError = 'Invalid language code';
                } elseif (!($updateManager instanceof UpdateManager)) {
                    $langError = 'Update manager unavailable';
                } else {
                    $dest = __DIR__ . '/../../../lang/'.$langCode.'.json';
                    if (file_exists($dest)) {
                        $langError = 'Language file already exists: '.escape($langCode);
                    } elseif ($updateManager->installLanguage($langCode, $langMirrorBase)) {
                        $_SESSION['lang_success'] = 'Language file installed: '.escape($langCode);
                        return redirect(url('admin_langs'));
                    } else {
                        $langError = 'Failed to install language file from the language repository';
                    }
                }
            } elseif (isset($_POST['delete_lang'])) {
                $langCode = $_POST['lang_code'] ?? '';
                $langCode = preg_replace('/[^a-z_]/', '', strtolower($langCode));
                $dest = __DIR__ . '/../../../lang/'.$langCode.'.json';
                if ($langCode === $config['default_lang']) {
                    $langError = 'Cannot delete the default language';
                } elseif (file_exists($dest)) {
                    @unlink($dest);
                    $_SESSION['lang_success'] = 'Language file deleted: '.escape($langCode);
                    return redirect(url('admin_langs'));
                } else {
                    $langError = 'Language file not found';
                }
            }
        }
    }

    $langFiles = glob(__DIR__ . '/../../../lang/*.json') ?: [];
    $langOptions = [];
    foreach ($langFiles as $file) {
        $langOptions[] = basename($file, '.json');
    }
    include __DIR__ . '/../../../views/admin_langs.php';
    return true;
}
