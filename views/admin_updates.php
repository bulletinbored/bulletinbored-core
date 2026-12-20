<?php include __DIR__.'/admin_header.php'; render_admin_header(t('updates')); ?>
<div class="container-fluid">
    <div class="page-head">
        <div>
            <h1 class="page-title"><?= t('update_manager') ?></h1>
            <p class="page-subtitle"><?= t('updates') ?></p>
        </div>
        <div class="page-actions">
            <form method="POST" class="m-0">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                <button type="submit" name="check_updates" value="1" class="btn btn-primary"><i class="fas fa-sync"></i><?= t('check_for_updates') ?></button>
            </form>
        </div>
    </div>

    <?php if ($updateSuccess): ?>
        <div class="alert alert-success"><?= escape($updateSuccess) ?></div>
    <?php elseif (isset($_GET['updated'])): ?>
        <div class="alert alert-success">Update completed successfully</div>
    <?php endif; ?>
    <?php if ($updateError): ?>
        <div class="alert alert-danger"><?= escape($updateError) ?></div>
    <?php endif; ?>

    <?php if ($updateStatus !== null): ?>
        <div class="card shadow mb-4">
            <div class="card-header">
                <h5 class="card-title mb-0"><i class="fas fa-info-circle me-2"></i><?= t('update_status') ?></h5>
            </div>
            <div class="card-body">
                <?php
                $installedLanguageCount = count(array_filter($updateStatus['languages'] ?? [], fn($i) => $i['installed'] ?? false));
                $languageUpdates = array_filter($updateStatus['languages'] ?? [], fn($i) => ($i['installed'] ?? false) && ($i['update_available'] ?? false));
                ?>
                <div class="row">
                    <div class="col-xl-3 col-md-6">
                        <div class="card border-left-<?= ($updateStatus['core']['update_available'] ?? false) ? 'warning' : 'success' ?>">
                            <div class="card-body">
                                <div class="text-xs font-weight-bold text-uppercase text-muted mb-1"><?= t('core') ?></div>
                                <div class="h5 mb-0">v<?= escape($updateStatus['core']['installed']) ?></div>
                                <?php if ($updateStatus['core']['remote'] ?? null): ?>
                                    <small class="text-muted">Remote: v<?= escape($updateStatus['core']['remote']) ?></small>
                                <?php endif; ?>
                                <?php if ($updateStatus['core']['update_available'] ?? false): ?>
                                    <br><span class="badge bg-warning"><?= t('update_available') ?></span>
                                <?php else: ?>
                                    <br><span class="badge bg-success"><?= t('up_to_date') ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="col-xl-3 col-md-6">
                        <div class="card border-left-info">
                            <div class="card-body">
                                <div class="text-xs font-weight-bold text-uppercase text-muted mb-1"><?= t('plugins') ?></div>
                                <div class="h5 mb-0"><?= count($updateStatus['plugins'] ?? []) ?></div>
                                <small class="text-muted"><?= t('tracked') ?></small>
                                <?php $pluginUpdates = array_filter($updateStatus['plugins'] ?? [], fn($i) => $i['update_available'] ?? false); ?>
                                <?php if ($pluginUpdates): ?>
                                    <br><span class="badge bg-warning"><?= t('updates_count', ['n' => count($pluginUpdates)]) ?></span>
                                <?php else: ?>
                                    <br><span class="badge bg-success"><?= t('all_up_to_date') ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="col-xl-3 col-md-6">
                        <div class="card border-left-primary">
                            <div class="card-body">
                                <div class="text-xs font-weight-bold text-uppercase text-muted mb-1"><?= t('themes') ?></div>
                                <div class="h5 mb-0"><?= count($updateStatus['themes'] ?? []) ?></div>
                                <small class="text-muted"><?= t('tracked') ?></small>
                                <?php $themeUpdates = array_filter($updateStatus['themes'] ?? [], fn($i) => $i['update_available'] ?? false); ?>
                                <?php if ($themeUpdates): ?>
                                    <br><span class="badge bg-warning"><?= t('updates_count', ['n' => count($themeUpdates)]) ?></span>
                                <?php else: ?>
                                    <br><span class="badge bg-success"><?= t('all_up_to_date') ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="col-xl-3 col-md-6">
                        <div class="card border-left-<?= $languageUpdates ? 'warning' : 'success' ?>">
                            <div class="card-body">
                                <div class="text-xs font-weight-bold text-uppercase text-muted mb-1"><?= t('languages') ?></div>
                                <div class="h5 mb-0"><?= $installedLanguageCount ?></div>
                                <small class="text-muted"><?= t('installed') ?></small>
                                <?php if ($languageUpdates): ?>
                                    <br><span class="badge bg-warning"><?= t('updates_count', ['n' => count($languageUpdates)]) ?></span>
                                <?php else: ?>
                                    <br><span class="badge bg-success"><?= t('all_up_to_date') ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if (!empty($pluginUpdates) || !empty($themeUpdates) || !empty($languageUpdates) || ($updateStatus['core']['update_available'] ?? false)): ?>
                    <div class="mt-4">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="mb-0"><?= t('available_updates') ?></h6>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                <button type="submit" name="apply_all_updates" value="1" class="btn btn-sm btn-success" onclick="return confirm('<?= escape(t('update_all_confirm')) ?>');"><i class="fas fa-download me-1"></i><?= t('update_all') ?></button>
                            </form>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm table-striped">
                                <thead>
                                    <tr><th><?= t('component') ?></th><th><?= t('type') ?></th><th><?= t('installed') ?></th><th><?= t('remote') ?></th><th><?= t('apply_update') ?></th></tr>
                                </thead>
                                <tbody>
                                    <?php if ($updateStatus['core']['update_available'] ?? false): ?>
                                        <tr>
                                            <td><?= t('core') ?></td>
                                            <td><span class="badge bg-warning text-dark"><?= t('core') ?></span></td>
                                            <td>v<?= escape($updateStatus['core']['installed']) ?></td>
                                            <td>v<?= escape($updateStatus['core']['remote']) ?></td>
                                            <td>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                    <input type="hidden" name="type" value="core">
                                                    <input type="hidden" name="name" value="core">
                                                    <input type="hidden" name="core_tag" value="<?= escape($updateStatus['core']['remote']) ?>">
                                                    <button type="submit" name="apply_update" value="1" class="btn btn-sm btn-success"><?= t('apply') ?></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                    <?php foreach ($pluginUpdates as $name => $info): ?>
                                        <tr>
                                            <td><?= escape($name) ?></td>
                                            <td><span class="badge bg-info"><?= t('plugin') ?></span></td>
                                            <td>v<?= escape($info['installed']) ?></td>
                                            <td>v<?= escape($info['remote']) ?></td>
                                            <td>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                    <input type="hidden" name="type" value="plugins">
                                                    <input type="hidden" name="name" value="<?= escape($name) ?>">
                                                    <input type="hidden" name="ext_tag" value="<?= escape($info['remote']) ?>">
                                                    <button type="submit" name="apply_update" value="1" class="btn btn-sm btn-success"><?= t('apply') ?></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php foreach ($themeUpdates as $name => $info): ?>
                                        <tr>
                                            <td><?= escape($name) ?></td>
                                            <td><span class="badge bg-primary"><?= t('theme') ?></span></td>
                                            <td>v<?= escape($info['installed']) ?></td>
                                            <td>v<?= escape($info['remote']) ?></td>
                                            <td>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                    <input type="hidden" name="type" value="themes">
                                                    <input type="hidden" name="name" value="<?= escape($name) ?>">
                                                    <input type="hidden" name="ext_tag" value="<?= escape($info['remote']) ?>">
                                                    <button type="submit" name="apply_update" value="1" class="btn btn-sm btn-success"><?= t('apply') ?></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php foreach ($languageUpdates as $code => $info): ?>
                                        <tr>
                                            <td><?= escape($code) ?></td>
                                            <td><span class="badge bg-secondary"><?= t('language') ?></span></td>
                                            <td><code><?= escape(substr((string)($info['local_sha'] ?? ''), 0, 8)) ?></code></td>
                                            <td><code><?= escape(substr((string)($info['remote'] ?? ''), 0, 8)) ?></code></td>
                                            <td>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                    <input type="hidden" name="type" value="languages">
                                                    <input type="hidden" name="name" value="<?= escape($code) ?>">
                                                    <input type="hidden" name="lang_sha" value="<?= escape($info['remote']) ?>">
                                                    <button type="submit" name="apply_update" value="1" class="btn btn-sm btn-success"><?= t('apply') ?></button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="mt-4 alert alert-success">
                        <i class="fas fa-check-circle me-1"></i><?= t('all_components_up_to_date') ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php else: ?>
        <div class="card shadow">
            <div class="card-body empty-state">
                <i class="fas fa-arrow-up-from-bracket"></i>
                <h5><?= t('no_update_info') ?></h5>
                <p><?= t('update_info_hint') ?></p>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php include __DIR__.'/admin_footer.php'; ?>
