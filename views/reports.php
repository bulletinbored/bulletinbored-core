<?php
$reportStatus = (string)($status ?? 'open');
$highlightReportId = (int)($highlightId ?? 0);
$flash = (string)($_SESSION['report_action_success'] ?? '');
unset($_SESSION['report_action_success']);
$statusTabs = [
    'open' => t('report_status_open'),
    'resolved' => t('report_status_resolved'),
    'dismissed' => t('report_status_dismissed'),
    'all' => t('report_status_all'),
];
include __DIR__ . '/header.php';
render_header(t('reports'));
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= url('home') ?>"><?= t('all_discussions') ?></a></li>
        <li class="breadcrumb-item active"><?= t('reports') ?></li>
    </ol>
</nav>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h1 class="page-title mb-1"><i class="fas fa-flag me-2"></i><?= t('reports') ?></h1>
        <p class="text-muted mb-0 small"><?= t('report_queue_subtitle') ?></p>
    </div>
</div>

<?php if ($flash !== ''): ?>
    <div class="alert alert-success" role="status">
        <i class="fas fa-check-circle me-2"></i><?= escape($flash) ?>
    </div>
<?php endif; ?>

<div class="d-flex flex-wrap gap-2 mb-3">
    <?php foreach ($statusTabs as $tabKey => $tabLabel): ?>
        <a href="<?= url('reports', $tabKey === 'open' ? [] : ['status' => $tabKey]) ?>"
           class="btn btn-sm <?= $reportStatus === $tabKey ? 'btn-brand' : 'btn-outline-soft' ?>">
            <?= escape($tabLabel) ?>
            <span class="ms-1 small"><?= (int)($counts[$tabKey] ?? 0) ?></span>
        </a>
    <?php endforeach; ?>
</div>

<?php if (empty($reports)): ?>
    <div class="card">
        <div class="card-body text-center py-5 text-muted">
            <i class="fas fa-flag fa-2x mb-3"></i>
            <p class="mb-0"><?= $reportStatus === 'open' ? t('no_open_reports') : t('no_reports_found') ?></p>
        </div>
    </div>
<?php else: ?>
    <div class="d-flex flex-column gap-3">
        <?php foreach ($reports as $report):
            $reportId = (int)($report['id'] ?? 0);
            $rStatus = (string)($report['status'] ?? 'open');
            $rType = (string)($report['target_type'] ?? 'thread');
            $rThreadId = (int)($report['thread_id'] ?? 0);
            $rThreadTitle = (string)($report['thread_title'] ?? '');
            $rPostId = $rType === 'post' ? (int)($report['target_id'] ?? 0) : null;
            $rLink = $rThreadId > 0 ? bb_report_target_link($rThreadId, $rPostId, $rThreadTitle, false) : '';
            $rPreview = (string)($rType === 'post' ? ($report['post_content'] ?? '') : ($report['thread_content'] ?? ''));
            $rDeleted = $rThreadId <= 0 || ($rType === 'post' && array_key_exists('post_content', $report) && $report['post_content'] === null);
            if ($rDeleted) {
                $rLink = '';
            }
            $rReason = bb_report_reason_label((string)($report['reason'] ?? 'other'));
            $statusClass = $rStatus === 'open' ? 'bg-warning text-dark' : ($rStatus === 'resolved' ? 'bg-success' : 'bg-secondary');
            $isHighlighted = $highlightReportId > 0 && $highlightReportId === $reportId;
        ?>
            <article class="card report-card" id="report-<?= $reportId ?>"<?= $isHighlighted ? ' style="border-color: var(--fb-brand); box-shadow: 0 0 0 3px var(--fb-brand-ring);"' : '' ?>>
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <span class="badge <?= $statusClass ?>"><?= escape($statusTabs[$rStatus] ?? $rStatus) ?></span>
                        <span class="badge bg-secondary"><?= escape(bb_report_type_label($rType)) ?> #<?= $rType === 'post' ? (int)($report['target_id'] ?? 0) : $rThreadId ?></span>
                        <span class="badge bg-secondary"><?= escape($rReason) ?></span>
                        <?php if (!empty($report['category_name'])): ?>
                            <span class="badge bg-secondary"><?= escape($report['category_name']) ?></span>
                        <?php endif; ?>
                        <small class="text-muted ms-auto"><i class="fas fa-clock me-1"></i><?= escape($report['created_at'] ?? '') ?></small>
                    </div>

                    <div class="mb-2">
                        <?php if ($rLink !== ''): ?>
                            <a href="<?= escape($rLink) ?>" class="fw-semibold fs-6">
                                <i class="fas fa-arrow-up-right-from-square me-1"></i>
                                <?= escape($rThreadTitle !== '' ? $rThreadTitle : ('#' . $rThreadId)) ?>
                            </a>
                        <?php else: ?>
                            <span class="fw-semibold text-muted"><?= escape(t('report_content_deleted')) ?></span>
                        <?php endif; ?>
                    </div>

                    <?php if ($rPreview !== ''): ?>
                        <blockquote class="border-start ps-3 py-1 mb-3 text-muted small" style="border-color: var(--fb-border) !important;">
                            <?= escape(mb_substr($rPreview, 0, 300)) ?>
                        </blockquote>
                    <?php endif; ?>

                    <div class="small text-muted mb-3">
                        <i class="fas fa-user me-1"></i><?= t('reported_by') ?> <strong><?= escape($report['reporter'] ?? t('unknown')) ?></strong>
                        <?php if (!empty($report['details'])): ?>
                            <div class="mt-1"><i class="fas fa-comment me-1"></i><?= escape($report['details']) ?></div>
                        <?php endif; ?>
                        <?php if ($rStatus !== 'open' && !empty($report['handler'])): ?>
                            <div class="mt-1"><i class="fas fa-shield-halved me-1"></i><?= escape(t('report_handled_by', ['username' => (string)$report['handler']])) ?><?php if (!empty($report['handled_at'])): ?> · <?= escape($report['handled_at']) ?><?php endif; ?></div>
                        <?php endif; ?>
                    </div>

                    <div class="d-flex flex-wrap gap-2">
                        <?php if ($rLink !== ''): ?>
                            <a href="<?= escape($rLink) ?>" class="btn btn-sm btn-outline-soft">
                                <i class="fas fa-eye me-1"></i><?= t('report_open_content') ?>
                            </a>
                        <?php endif; ?>
                        <?php if ($rStatus === 'open'): ?>
                            <form method="POST" action="<?= url('reports_action') ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                <input type="hidden" name="report_id" value="<?= $reportId ?>">
                                <input type="hidden" name="filter_status" value="<?= escape($reportStatus) ?>">
                                <input type="hidden" name="do" value="resolve">
                                <button type="submit" class="btn btn-sm btn-success"><i class="fas fa-check me-1"></i><?= t('report_resolve') ?></button>
                            </form>
                            <form method="POST" action="<?= url('reports_action') ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                <input type="hidden" name="report_id" value="<?= $reportId ?>">
                                <input type="hidden" name="filter_status" value="<?= escape($reportStatus) ?>">
                                <input type="hidden" name="do" value="dismiss">
                                <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="fas fa-xmark me-1"></i><?= t('report_dismiss') ?></button>
                            </form>
                        <?php else: ?>
                            <form method="POST" action="<?= url('reports_action') ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                <input type="hidden" name="report_id" value="<?= $reportId ?>">
                                <input type="hidden" name="filter_status" value="<?= escape($reportStatus) ?>">
                                <input type="hidden" name="do" value="reopen">
                                <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="fas fa-rotate-left me-1"></i><?= t('report_reopen') ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php render_footer(); ?>
