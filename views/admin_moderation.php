<?php 
global $pdo;
$pendingThreads = $pdo->query("
    SELECT t.*, u.username as author 
    FROM threads t 
    LEFT JOIN users u ON t.user_id = u.id 
    WHERE t.status = 'pending' 
    ORDER BY t.created_at DESC
")->fetchAll();
?>
<?php include __DIR__.'/admin_header.php'; render_admin_header(t('moderation')); ?>
<div class="container-fluid">
    <div class="page-head">
        <div>
            <h1 class="page-title"><?= t('moderation_queue') ?></h1>
            <p class="page-subtitle"><?= t('pending_threads') ?></p>
        </div>
    </div>

    <?php if (!empty($_SESSION['admin_report_success'])): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle me-2"></i><?= escape($_SESSION['admin_report_success']) ?>
            <?php unset($_SESSION['admin_report_success']); ?>
        </div>
    <?php endif; ?>

    <div class="card mb-4" id="reports">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="card-title mb-0"><i class="fas fa-flag me-2"></i><?= t('reports') ?></h2>
            <span class="badge <?= !empty($openReports ?? []) ? 'bg-danger' : 'bg-success' ?>"><?= count($openReports ?? []) ?></span>
        </div>
        <div class="card-body p-0">
            <?php if (empty($openReports ?? [])): ?>
                <div class="p-3 text-muted"><i class="fas fa-check-circle me-2"></i><?= t('no_open_reports') ?></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th><?= t('report_target') ?></th>
                                <th><?= t('reported_by') ?></th>
                                <th><?= t('report_reason') ?></th>
                                <th><?= t('date') ?></th>
                                <th class="text-end"><?= t('actions') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($openReports as $report):
                                $rType = (string)($report['target_type'] ?? 'thread');
                                $rThreadId = (int)($report['thread_id'] ?? 0);
                                $rThreadTitle = (string)($report['thread_title'] ?? '');
                                $rPostId = $rType === 'post' ? (int)($report['target_id'] ?? 0) : null;
                                $rLink = $rThreadId > 0 ? bb_report_target_link($rThreadId, $rPostId, $rThreadTitle, false) : '';
                                $rPreview = (string)($rType === 'post' ? ($report['post_content'] ?? '') : ($report['thread_content'] ?? ''));
                                $rReason = bb_report_reason_label((string)($report['reason'] ?? 'other'));
                            ?>
                            <tr>
                                <td>
                                    <?php if ($rLink !== ''): ?>
                                        <a href="<?= escape($rLink) ?>" class="fw-semibold">
                                            <?= escape($rThreadTitle !== '' ? $rThreadTitle : ('#' . $rThreadId)) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">#<?= (int)($report['target_id'] ?? 0) ?></span>
                                    <?php endif; ?>
                                    <div class="small text-muted">
                                        <?= escape(bb_report_type_label($rType)) ?>
                                        <?php if (!empty($report['category_name'])): ?> · <?= escape($report['category_name']) ?><?php endif; ?>
                                        <?php if ($rType === 'post'): ?> · #<?= (int)($report['target_id'] ?? 0) ?><?php endif; ?>
                                    </div>
                                    <?php if ($rPreview !== ''): ?>
                                        <div class="small text-muted text-truncate" style="max-width: 22rem;"><?= escape(mb_substr($rPreview, 0, 140)) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= escape($report['reporter'] ?? t('unknown')) ?></td>
                                <td>
                                    <span class="badge bg-secondary"><?= escape($rReason) ?></span>
                                    <?php if (!empty($report['details'])): ?>
                                        <div class="small text-muted"><?= escape($report['details']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= escape($report['created_at'] ?? '') ?></td>
                                <td class="text-end">
                                    <?php if ($rLink !== ''): ?>
                                        <a href="<?= escape($rLink) ?>" class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                    <?php endif; ?>
                                    <form method="POST" action="<?= url('reports_action') ?>" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                        <input type="hidden" name="report_id" value="<?= (int)$report['id'] ?>">
                                        <input type="hidden" name="return_to" value="admin">
                                        <input type="hidden" name="do" value="resolve">
                                        <button type="submit" class="btn btn-sm btn-success"><i class="fas fa-check me-1"></i><?= t('report_resolve') ?></button>
                                    </form>
                                    <form method="POST" action="<?= url('reports_action') ?>" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                        <input type="hidden" name="report_id" value="<?= (int)($report['id'] ?? 0) ?>">
                                        <input type="hidden" name="return_to" value="admin">
                                        <input type="hidden" name="do" value="dismiss">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary"><?= t('report_dismiss') ?></button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (empty($pendingThreads)): ?>
        <div class="alert alert-info">
            <i class="fas fa-check-circle me-2"></i><?= t('no_pending_threads') ?>
        </div>
    <?php else: ?>
        <div class="card">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th><?= t('title') ?></th>
                                <th><?= t('author') ?></th>
                                <th><?= t('date') ?></th>
                                <th class="text-end"><?= t('actions') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pendingThreads as $thread): ?>
                            <tr>
                                <td><?= escape($thread['title']) ?></td>
                                <td><?= escape($thread['author'] ?? t('unknown')) ?></td>
                                <td><?= escape($thread['created_at']) ?></td>
                                <td class="text-end">
                                    <form method="POST" action="<?= url('moderate') ?>" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                        <input type="hidden" name="do" value="approve">
                                        <input type="hidden" name="id" value="<?= $thread['id'] ?>">
                                        <button class="btn btn-success btn-sm"><i class="fas fa-check"></i><?= t('approve') ?></button>
                                    </form>
                                    <form method="POST" action="<?= url('moderate') ?>" class="d-inline ms-1" data-confirm="<?= t('delete_confirm') ?>">
                                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                        <input type="hidden" name="do" value="delete">
                                        <input type="hidden" name="id" value="<?= $thread['id'] ?>">
                                        <button class="btn btn-danger btn-sm"><i class="fas fa-trash"></i><?= t('delete') ?></button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php include __DIR__.'/admin_footer.php'; ?>