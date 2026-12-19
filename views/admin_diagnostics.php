<?php include __DIR__.'/admin_header.php'; render_admin_header(t('diagnostics')); ?>
<div class="container-fluid">
    <div class="page-head">
        <div>
            <h1 class="page-title"><?= t('system_diagnostics') ?></h1>
            <p class="page-subtitle"><?= t('diagnostics') ?></p>
        </div>
    </div>

    <?php if ($diag['can_install']): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle me-2"></i>
            <?= t('one_click_install_supported') ?>
        </div>
    <?php else: ?>
        <div class="alert alert-warning">
            <i class="fas fa-exclamation-triangle me-2"></i>
            <?= t('one_click_install_may_not_work') ?>
        </div>
    <?php endif; ?>

    <div class="card shadow mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0"><i class="fas fa-check-circle me-2"></i><?= t('requirements') ?></h5>
        </div>
        <div class="card-body">
            <table class="table table-bordered">
                <thead>
                    <tr><th><?= t('check') ?></th><th><?= t('status') ?></th></tr>
                </thead>
                <tbody>
                    <tr>
                        <td><?= t('php_version') ?></td>
                        <td><?= escape($diag['php_version']) ?></td>
                    </tr>
                    <tr>
                        <td><?= t('zip_extension') ?></td>
                        <td><?= $diag['zip'] ? '<span class="badge bg-success">OK</span>' : '<span class="badge bg-danger">Missing</span>' ?></td>
                    </tr>
                    <tr>
                        <td><?= t('curl_extension') ?></td>
                        <td><?= $diag['curl'] ? '<span class="badge bg-success">OK</span>' : '<span class="badge bg-secondary">No</span>' ?></td>
                    </tr>
                    <tr>
                        <td><?= t('allow_url_fopen_setting') ?></td>
                        <td><?= $diag['allow_url_fopen'] ? '<span class="badge bg-success">On</span>' : '<span class="badge bg-secondary">Off</span>' ?></td>
                    </tr>
                    <tr>
                        <td><?= t('git_optional') ?></td>
                        <td><?= $diag['git'] ? '<span class="badge bg-success">Available</span>' : '<span class="badge bg-secondary">' . t('git_not_available') . '</span>' ?></td>
                    </tr>
                    <tr>
                        <td><?= t('reach_github_https') ?></td>
                        <td>
                            <?= $diag['github_reachable'] ? '<span class="badge bg-success">OK</span>' : '<span class="badge bg-danger">Failed</span>' ?>
                            <?php if (!$diag['github_reachable'] && !empty($diag['github_error'])): ?>
                                <div class="small text-danger mt-1"><?= escape($diag['github_error']) ?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card shadow mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0"><i class="fas fa-shield-halved me-2"></i><?= t('php_settings') ?></h5>
        </div>
        <div class="card-body">
            <table class="table table-bordered">
                <thead>
                    <tr><th><?= t('check') ?></th><th><?= t('status') ?></th></tr>
                </thead>
                <tbody>
                    <tr>
                        <td><?= t('display_errors_setting') ?></td>
                        <td><?= $diag['display_errors'] ? '<span class="badge bg-warning text-dark">On</span>' : '<span class="badge bg-success">Off</span>' ?></td>
                    </tr>
                    <tr>
                        <td><?= t('expose_php_setting') ?></td>
                        <td><?= $diag['expose_php'] ? '<span class="badge bg-warning text-dark">On</span>' : '<span class="badge bg-success">Off</span>' ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <?php if (!empty($canSettings)): ?>
    <div class="card shadow mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0"><i class="fas fa-paperclip me-2"></i><?= t('orphan_uploads') ?></h5>
        </div>
        <div class="card-body">
            <?php if (!empty($cleanupMessage)): ?>
                <div class="alert alert-success"><?= escape($cleanupMessage) ?></div>
            <?php endif; ?>
            <p>
                <?= t('orphan_uploads_preview') ?>: <strong><?= count($orphanUploads['files'] ?? []) ?></strong> file,
                <strong><?= number_format((int)($orphanUploads['bytes'] ?? 0)) ?></strong> bytes
                <?php if (!empty($orphanUploads['rows'])): ?>, <strong><?= count($orphanUploads['rows']) ?></strong> dangling rows<?php endif; ?>.
            </p>
            <?php if (!empty($orphanUploads['files'])): ?>
                <form method="POST" action="<?= url('admin_diagnostics') ?>">
                    <?= csrf_field() ?>
                    <button type="submit" name="cleanup_uploads" value="1" class="btn btn-outline-danger btn-sm" data-confirm="<?= t('delete_confirm') ?>">
                        <i class="fas fa-broom me-1"></i><?= t('cleanup_orphan_uploads') ?>
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php endif; ?>
    <?php if (!empty($canBackups)): ?>
    <div class="card shadow mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0"><i class="fas fa-database me-2"></i><?= t('backup_management') ?></h5>
        </div>
        <div class="card-body">
            <?php if (!empty($backupMessage)): ?>
                <div class="alert alert-success"><?= escape($backupMessage) ?></div>
            <?php endif; ?>
            <?php if (!empty($backupError)): ?>
                <div class="alert alert-danger"><?= escape($backupError) ?></div>
            <?php endif; ?>
            <p class="mb-2">
                <?= t('backup_usage', ['size' => number_format((int)($backupUsage['bytes'] ?? 0)), 'count' => (int)($backupUsage['count'] ?? 0)]) ?>
                <span class="text-muted small">— <?= t('backup_retention_info', ['count' => (int)$backupRetentionCount, 'days' => (int)$backupRetentionDays]) ?></span>
            </p>
            <?php if (empty($backups)): ?>
                <p class="text-muted mb-0"><?= t('no_backups') ?></p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr>
                                <th><?= t('backup_name') ?></th>
                                <th><?= t('backup_type') ?></th>
                                <th><?= t('backup_date') ?></th>
                                <th><?= t('backup_size') ?></th>
                                <th><?= t('backup_status') ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($backups as $backup): ?>
                                <tr>
                                    <td><code><?= escape($backup['name']) ?></code></td>
                                    <td><?= $backup['type'] === 'core' ? t('type_core') : t('type_database') ?></td>
                                    <td><?= escape(date('Y-m-d H:i:s', (int)$backup['mtime'])) ?></td>
                                    <td><?= number_format((int)$backup['size']) ?> B</td>
                                    <td>
                                        <?php if (!empty($backup['complete'])): ?>
                                            <span class="badge bg-success"><?= t('backup_complete') ?></span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark"><?= t('backup_incomplete') ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap">
                                        <a class="btn btn-sm btn-outline-primary" href="<?= url('admin_backup_download', ['file' => $backup['name']]) ?>">
                                            <i class="fas fa-download me-1"></i><?= t('backup_download') ?>
                                        </a>
                                        <form method="POST" action="<?= url('admin_diagnostics') ?>" class="d-inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="backup_name" value="<?= escape($backup['name']) ?>">
                                            <button type="submit" name="delete_backup" value="1" class="btn btn-sm btn-outline-danger" data-confirm="<?= t('delete_confirm') ?>">
                                                <i class="fas fa-trash me-1"></i><?= t('backup_delete') ?>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <form method="POST" action="<?= url('admin_diagnostics') ?>" class="mt-2">
                    <?= csrf_field() ?>
                    <button type="submit" name="prune_backups" value="1" class="btn btn-outline-warning btn-sm" data-confirm="<?= t('delete_confirm') ?>">
                        <i class="fas fa-broom me-1"></i><?= t('backup_prune') ?>
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php endif; ?>
    <div class="card shadow mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0"><i class="fas fa-clipboard-list me-2"></i><?= t('recommendations') ?></h5>
        </div>
        <div class="card-body">
            <?php if (empty($recommendations)): ?>
                <p class="text-muted mb-0"><?= t('nothing_to_report') ?></p>
            <?php else: ?>
                <ul class="mb-0">
                    <?php foreach ($recommendations as $rec): ?>
                        <li><?= $rec ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php include __DIR__.'/admin_footer.php'; ?>
