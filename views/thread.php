<?php
$threadId    = (int)($thread['id'] ?? 0);
$threadUrl   = url('thread', ['id' => $threadId, 'slug' => slugify($thread['title'] ?? '')]);
$replyCount  = (int)($thread['reply_count'] ?? 0);
$viewCount   = (int)($thread['view_count'] ?? 0);
$postPage    = (int)($postPage ?? 1);
$perPage     = (int)($perPage ?? 15);
$totalPages  = (int)($totalPages ?? 1);
$isLogged    = function_exists('is_logged_in') && is_logged_in();
$modCaps     = $isLogged && function_exists('bb_moderation_caps') ? bb_moderation_caps() : [];
$canModerate = in_array(true, $modCaps, true);
$replyError = $_SESSION['reply_error'] ?? '';
$replyContent = $_SESSION['reply_content'] ?? '';
unset($_SESSION['reply_error'], $_SESSION['reply_content']);
$isLocked    = bb_thread_is_locked($thread);
$isSticky    = bb_thread_is_sticky($thread);
$threaded          = !empty($threaded);
$postNumbers       = $postNumbers ?? [];
$allById           = $allById ?? [];
$childrenMap       = $childrenMap ?? [];
$rootIds           = $rootIds ?? [];
$descendantCounts  = $descendantCounts ?? [];
$lastReplyAt       = $lastReplyAt ?? null;
// Below this depth a branch starts collapsed; opening a comment URL expands
// the path to that comment automatically (see thread-mod.js).
$autoCollapseDepth = 4;

$categories = [];
if ($canModerate) {
    $categories = $pdo->query("SELECT * FROM categories ORDER BY position")->fetchAll();
}

$isWatching = false;
if ($isLogged) {
    try {
        $watchStmt = $pdo->prepare("SELECT COUNT(*) FROM thread_watchers WHERE thread_id = ? AND user_id = ?");
        $watchStmt->execute([$threadId, $_SESSION['user_id']]);
        $isWatching = $watchStmt->fetchColumn() > 0;
    } catch (PDOException $e) {}
}

// Attachments of the opening post
$threadUploads = [];
try {
    $uploadsStmt = $pdo->prepare("SELECT * FROM uploads WHERE thread_id = ? AND post_id IS NULL ORDER BY created_at ASC");
    $uploadsStmt->execute([$threadId]);
    $threadUploads = $uploadsStmt->fetchAll();
} catch (PDOException $e) {}

// Compact recap shown at the top of the sidebar
$sidebarInfo = [
    t('posts')       => compact_number($replyCount + 1),
    t('views')       => compact_number($viewCount),
    t('started')     => time_ago($thread['created_at'] ?? ''),
];
if ($replyCount > 0) {
    $sidebarInfo[t('last_reply')] = time_ago($lastReplyAt ?? '');
}

/** Renders one moderation button as a self contained form. */
function mod_button($threadId, $do, $icon, $label, $variant = 'ghost', $confirm = '') {
    $dataConfirm = $confirm !== '' ? ' data-confirm="'.escape($confirm).'"' : '';
    echo '<form method="POST" action="'.url('frontend_moderate').'" class="d-inline"'.$dataConfirm.'>'
       . '<input type="hidden" name="csrf_token" value="'.generate_csrf_token().'">'
       . '<input type="hidden" name="do" value="'.escape($do).'">'
       . '<input type="hidden" name="id" value="'.(int)$threadId.'">'
       . '<button class="btn btn-'.escape($variant).' btn-sm" title="'.escape($label).'">'
       . '<i class="fas '.escape($icon).'"></i><span class="d-none d-xl-inline ms-1">'.escape($label).'</span>'
       . '</button></form>';
}

/** Renders a post block (opening post or reply). */
function render_post($data, $number, $threadId, $threadUrl, $opts = []) {
    $isOp       = !empty($opts['is_op']);
    $thread     = $opts['thread'] ?? [];
    $isWatching = !empty($opts['is_watching']);
    $canModerate = !empty($opts['can_moderate']);
    $modCaps     = $opts['mod_caps'] ?? [];
    $categories  = $opts['categories'] ?? [];
    $isLogged    = !empty($opts['is_logged']);
    $anchor     = $isOp ? 'post-op' : 'post-'.(int)($data['id'] ?? 0);
    $author     = $data['author'] ?? '';
    $role       = $data['author_role'] ?? 'user';
    $depth      = (int)($opts['depth'] ?? 0);
    $threaded   = !empty($opts['threaded']);
    $isOwner    = $isLogged && (int)($_SESSION['user_id'] ?? 0) === (int)($data['user_id'] ?? -1);
    $canEdit    = $isLogged && (bb_user_can($isOp ? 'threads.edit' : 'posts.edit')
                || ($isOwner && bb_user_can($isOp ? 'threads.edit_own' : 'posts.edit_own')));
    $canDelete  = $isLogged && (bb_user_can($isOp ? 'threads.delete' : 'posts.delete')
                || ($isOwner && bb_user_can($isOp ? 'threads.delete_own' : 'posts.delete_own')));
    $isLocked   = bb_thread_is_locked($thread);
    $compact    = $depth > 0;
    $collapsed  = !empty($opts['collapsed']);
    $hiddenCount = (int)($opts['hidden_count'] ?? 0);
    ?>
    <article class="post <?= $isOp ? 'post-op' : '' ?> <?= $compact ? 'post-nested' : '' ?>" id="<?= escape($anchor) ?>" data-post-id="<?= (int)($data['id'] ?? 0) ?>" data-is-op="<?= $isOp ? '1' : '0' ?>" data-depth="<?= $depth ?>">
        <?php if (!$compact): ?>
            <div class="post-side">
                <a href="<?= url('profile', ['user' => $author]) ?>" class="post-side-avatar">
                    <?= render_avatar($author, $data['author_avatar'] ?? '', 56) ?>
                </a>
                <a href="<?= url('profile', ['user' => $author]) ?>" class="post-author"><?= escape($author ?: '—') ?></a>
                <?php if ($role === 'admin'): ?>
                    <span class="role-badge role-admin"><?= t('role_admin') ?></span>
                <?php elseif ($role === 'moderator'): ?>
                    <span class="role-badge role-mod"><?= t('role_moderator') ?></span>
                <?php endif; ?>
                <span class="post-side-meta"><?= t('posts') ?> <?= compact_number($data['author_posts'] ?? 0) ?></span>
            </div>
        <?php endif; ?>

        <div class="post-main">
            <?php if ($isOp && !empty($thread)): ?>
                <div class="thread-head">
                    <div class="thread-head-top">
                        <?php if (!empty($thread['category_name'])): ?>
                            <a class="pill-cat" href="<?= url('category', ['id' => $thread['category_id'] ?? 0, 'slug' => slugify($thread['category_name'] ?? '')]) ?>">
                                <?= escape($thread['category_name'] ?? 'General') ?>
                            </a>
                        <?php endif; ?>
                        <?php if (!empty($isSticky) || bb_thread_is_sticky($thread)): ?>
                            <span class="pill pill-sticky"><i class="fas fa-thumbtack"></i><?= t('sticky') ?></span>
                        <?php endif; ?>
                        <?php if ($isLocked): ?>
                            <span class="pill pill-locked"><i class="fas fa-lock"></i><?= t('locked') ?></span>
                        <?php endif; ?>
                        <?php if (($thread['status'] ?? '') === 'hidden'): ?>
                            <span class="pill pill-hidden"><i class="fas fa-eye-slash"></i><?= t('hidden') ?></span>
                        <?php endif; ?>
                    </div>

                    <h1 class="thread-heading"><?= escape($thread['title'] ?? '') ?></h1>

                    <div class="thread-head-meta">
                        <span><?= t('started_by') ?> <a href="<?= url('profile', ['user' => $thread['author'] ?? '']) ?>"><?= escape($thread['author'] ?? '—') ?></a></span>
                        <span class="dot">·</span>
                        <span><?= time_ago($thread['created_at'] ?? '') ?></span>
                        <span class="dot">·</span>
                        <span><i class="fas fa-comment-dots me-1"></i><?= compact_number($thread['reply_count'] ?? 0) ?> <span class="count-label"><?= t('replies') ?></span></span>
                        <span class="dot">·</span>
                        <span><i class="fas fa-eye me-1"></i><?= compact_number($thread['view_count'] ?? 0) ?> <span class="count-label"><?= t('views') ?></span></span>

                        <div class="thread-head-actions">
                            <?php if ($isLogged): ?>
                                <a class="btn btn-outline-soft btn-sm"
                                   href="<?= $isWatching ? url('unwatch', ['thread_id' => $threadId]) : url('watch', ['thread_id' => $threadId]) ?>">
                                    <i class="fas <?= $isWatching ? 'fa-bell-slash' : 'fa-bell' ?> me-1"></i><?= $isWatching ? t('unwatch') : t('watch') ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($canModerate): ?>
                        <div class="mod-bar">
                            <div class="dropdown">
                                <button class="btn btn-outline-soft btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                    <i class="fas fa-shield-halved"></i> <?= t('moderation') ?>
                                </button>
                                <ul class="dropdown-menu">
                                    <?php if (($thread['status'] ?? '') === 'pending' && !empty($modCaps['approve'])): ?>
                                        <li>
                                            <form method="POST" action="<?= url('frontend_moderate') ?>" class="dropdown-form">
                                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                <input type="hidden" name="do" value="approve">
                                                <input type="hidden" name="id" value="<?= (int)$threadId ?>">
                                                <button type="submit" class="btn btn-sm btn-success w-100"><?= t('approve_thread') ?></button>
                                            </form>
                                        </li>
                                        <li><hr class="dropdown-divider"></li>
                                    <?php endif; ?>
                                    <?php if (!empty($modCaps['lock'])): ?>
                                        <li>
                                            <form method="POST" action="<?= url('frontend_moderate') ?>" class="dropdown-form">
                                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                <input type="hidden" name="do" value="<?= $isLocked ? 'unlock' : 'lock' ?>">
                                                <input type="hidden" name="id" value="<?= (int)$threadId ?>">
                                                <button type="submit" class="dropdown-item">
                                                    <i class="fas fa-<?= $isLocked ? 'unlock' : 'lock' ?>"></i> <?= $isLocked ? t('unlock_thread') : t('lock_thread') ?>
                                                </button>
                                            </form>
                                        </li>
                                    <?php endif; ?>
                                    <?php if (!empty($modCaps['sticky'])): ?>
                                        <li>
                                            <form method="POST" action="<?= url('frontend_moderate') ?>" class="dropdown-form">
                                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                <input type="hidden" name="do" value="<?= bb_thread_is_sticky($thread) ? 'unsticky' : 'sticky' ?>">
                                                <input type="hidden" name="id" value="<?= (int)$threadId ?>">
                                                <button type="submit" class="dropdown-item">
                                                    <i class="fas fa-thumbtack"></i> <?= bb_thread_is_sticky($thread) ? t('unsticky_thread') : t('sticky_thread') ?>
                                                </button>
                                            </form>
                                        </li>
                                    <?php endif; ?>
                                    <?php if (!empty($modCaps['approve'])): ?>
                                        <li>
                                            <form method="POST" action="<?= url('frontend_moderate') ?>" class="dropdown-form">
                                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                <input type="hidden" name="do" value="<?= ($thread['status'] ?? '') === 'hidden' ? 'approve' : 'hide' ?>">
                                                <input type="hidden" name="id" value="<?= (int)$threadId ?>">
                                                <button type="submit" class="dropdown-item">
                                                    <i class="fas fa-<?= ($thread['status'] ?? '') === 'hidden' ? 'eye' : 'eye-slash' ?>"></i> <?= ($thread['status'] ?? '') === 'hidden' ? t('approve_thread') : t('hide_thread') ?>
                                                </button>
                                            </form>
                                        </li>
                                    <?php endif; ?>
                                    <?php if (!empty($modCaps['move']) || !empty($modCaps['copy']) || !empty($modCaps['merge']) || !empty($modCaps['split'])): ?>
                                        <li><hr class="dropdown-divider"></li>
                                        <?php if (!empty($modCaps['move'])): ?>
                                            <li>
                                                <button type="button" class="dropdown-item" data-modal-open="move-modal">
                                                    <i class="fas fa-up-down-left-right"></i> <?= t('move_thread') ?>
                                                </button>
                                            </li>
                                        <?php endif; ?>
                                        <?php if (!empty($modCaps['copy'])): ?>
                                            <li>
                                                <button type="button" class="dropdown-item" data-modal-open="copy-modal">
                                                    <i class="fas fa-copy"></i> <?= t('copy_thread') ?>
                                                </button>
                                            </li>
                                        <?php endif; ?>
                                        <?php if (!empty($modCaps['merge'])): ?>
                                            <li>
                                                <button type="button" class="dropdown-item" data-modal-open="merge-modal">
                                                    <i class="fas fa-code-branch"></i> <?= t('merge_thread') ?>
                                                </button>
                                            </li>
                                        <?php endif; ?>
                                        <?php if (!empty($modCaps['split'])): ?>
                                            <li>
                                                <button type="button" class="dropdown-item" data-modal-open="split-modal">
                                                    <i class="fas fa-scissors"></i> <?= t('split_thread') ?>
                                                </button>
                                            </li>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if (!empty($modCaps['delete'])): ?>
                                        <li><hr class="dropdown-divider"></li>
                                        <li>
                                            <form method="POST" action="<?= url('frontend_moderate') ?>" class="dropdown-form" data-confirm="<?= t('delete_thread_confirm') ?>">
                                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                <input type="hidden" name="do" value="delete">
                                                <input type="hidden" name="id" value="<?= (int)$threadId ?>">
                                                <button type="submit" class="dropdown-item text-danger">
                                                    <i class="fas fa-trash"></i> <?= t('delete') ?>
                                                </button>
                                            </form>
                                        </li>
                                    <?php endif; ?>
                                </ul>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="post-head<?= $compact ? ' post-head-compact' : '' ?>">
                <?php if ($compact): ?>
                    <a href="<?= url('profile', ['user' => $author]) ?>" class="post-compact-avatar">
                        <?= render_avatar($author, $data['author_avatar'] ?? '', 26) ?>
                    </a>
                    <a href="<?= url('profile', ['user' => $author]) ?>" class="post-compact-author"><?= escape($author ?: '—') ?></a>
                    <?php if ($role === 'admin'): ?>
                        <span class="role-badge role-admin"><?= t('role_admin') ?></span>
                    <?php elseif ($role === 'moderator'): ?>
                        <span class="role-badge role-mod"><?= t('role_moderator') ?></span>
                    <?php endif; ?>
                <?php endif; ?>
                <span class="post-number">#<?= (int)$number ?></span>
                <span class="dot">·</span>
                <time datetime="<?= escape($data['created_at'] ?? '') ?>" title="<?= escape($data['created_at'] ?? '') ?>">
                    <?= $compact ? '' : t('published').' ' ?><?= time_ago($data['created_at'] ?? '') ?>
                </time>
                <div class="post-actions">
                    <?php if (!empty($opts['has_children'])): ?>
                        <button type="button" class="post-action post-collapse"
                                data-collapse-target="<?= escape($opts['children_id'] ?? '') ?>"
                                data-collapse-label="<?= t('collapse_replies') ?>"
                                data-expand-label="<?= t('expand_replies') ?>"
                                aria-expanded="<?= $collapsed ? 'false' : 'true' ?>" aria-controls="<?= escape($opts['children_id'] ?? '') ?>"
                                title="<?= $collapsed ? t('expand_replies') : t('collapse_replies') ?>">
                            <i class="fas <?= $collapsed ? 'fa-plus' : 'fa-minus' ?>"></i>
                            <?php if ($hiddenCount > 0): ?><span class="post-collapse-count"><?= $hiddenCount ?></span><?php endif; ?>
                        </button>
                    <?php endif; ?>
                    <?php if (!empty($opts['more_replies_url'])): ?>
                        <a class="post-action post-more-replies" href="<?= escape($opts['more_replies_url']) ?>">
                            <i class="fas fa-comments"></i> <?= t('show_more_replies') ?>
                        </a>
                    <?php endif; ?>
                    <a class="post-action" href="<?= $threadUrl ?>#<?= escape($anchor) ?>" title="<?= t('permalink') ?>"><i class="fas fa-link"></i></a>
                    <?php if ($isLogged): ?>
                        <button type="button" class="post-action post-report-btn"
                                data-report-type="<?= $isOp ? 'thread' : 'post' ?>"
                                data-report-id="<?= $isOp ? (int)$threadId : (int)($data['id'] ?? 0) ?>"
                                title="<?= escape(t('report_content')) ?>" aria-label="<?= escape(t('report_content')) ?>">
                            <i class="fas fa-flag"></i>
                        </button>
                    <?php endif; ?>
                    <?php if ($canEdit || $canDelete): ?>
                        <div class="dropdown">
                            <button class="post-action dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= t('actions') ?>">
                                <i class="fas fa-ellipsis-vertical"></i>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <?php if ($canEdit): ?>
                                    <li>
                                        <a class="dropdown-item" href="<?= url(!empty($opts['is_op']) ? 'edit_thread' : 'edit_post', ['id' => !empty($opts['is_op']) ? $threadId : $data['id']]) ?>">
                                            <i class="fas fa-pen"></i><?= t('edit') ?>
                                        </a>
                                    </li>
                                <?php endif; ?>
                                <?php if ($canDelete): ?>
                                    <li>
                                        <form method="POST" action="<?= url(!empty($opts['is_op']) ? 'delete_thread' : 'delete_post', ['id' => !empty($opts['is_op']) ? $threadId : $data['id']]) ?>" data-confirm="<?= t('delete_confirm') ?>">
                                            <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                            <button type="submit" class="dropdown-item text-danger"><i class="fas fa-trash"></i><?= t('delete') ?></button>
                                        </form>
                                    </li>
                                <?php endif; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="post-body markdown-body"><?= marked_parse($data['content'] ?? '') ?></div>

            <?php if (!empty($opts['uploads'])): ?>
                <div class="post-attachments">
                    <h6><i class="fas fa-paperclip me-1"></i><?= t('attachments') ?></h6>
                    <?php foreach ($opts['uploads'] as $upload): ?>
                        <a href="<?= url('download', ['id' => $upload['id']]) ?>" class="attachment" download>
                            <i class="fas fa-file"></i><?= escape($upload['original_name']) ?>
                            <span><?= round($upload['size'] / 1024, 1) ?> KB</span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($threaded && $isLogged && (!$isLocked || !empty($modCaps['lock']))): ?>
                <details class="post-reply">
                    <summary class="post-reply-toggle">
                        <i class="fas fa-reply"></i> <?= t('reply_to_comment') ?>
                    </summary>
                    <form method="POST" action="<?= url('reply') ?>" class="nested-reply-form">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                        <input type="hidden" name="thread_id" value="<?= (int)$threadId ?>">
                        <input type="hidden" name="parent_id" value="<?= $isOp ? '' : (int)($data['id'] ?? 0) ?>">
                        <?php // The editbored class makes the editor skip this field at page load; it is removed lazily when the composer opens. ?>
                        <div class="nested-reply-editor editbored-wrap" data-reply-editor>
                            <textarea name="content" class="form-control" rows="3"
                                      placeholder="<?= t('reply_placeholder') ?>" required></textarea>
                        </div>
                        <div class="nested-reply-actions">
                            <button type="button" class="btn btn-outline-soft btn-sm" data-reply-cancel><?= t('cancel') ?></button>
                            <button type="submit" class="btn btn-brand btn-sm"><i class="fas fa-paper-plane me-1"></i><?= t('submit_reply') ?></button>
                        </div>
                    </form>
                </details>
            <?php endif; ?>
        </div>
    </article>
    <?php
}

/**
 * Render a level of the comment tree. $visited guards against malformed data
 * (for example a cycle introduced by a third-party plugin) so a thread can
 * never recurse forever.
 */
function render_comment_tree($ids, $byId, $childrenMap, $depth, $ctx, $numbers, &$visited) {
    foreach ($ids as $id) {
        $id = (int)$id;
        if (isset($visited[$id]) || !isset($byId[$id])) {
            continue;
        }
        $visited[$id] = true;
        $post = $byId[$id];
        $hasChildren = !empty($childrenMap[$id]);
        $childrenId = 'comment-children-'.$id;
        $autoCollapseDepth = (int)($ctx['auto_collapse_depth'] ?? 4);
        $collapsed = $hasChildren && $depth >= $autoCollapseDepth;

        echo '<div class="comment-node'.($collapsed ? ' comment-collapsed' : '').'" data-depth="'.(int)$depth.'">';
        $moreUrl = null;
        if (!empty($ctx['more_replies'][$id])) {
            $nextChunk = is_numeric($ctx['more_replies'][$id]) ? (int)$ctx['more_replies'][$id] : 2;
            $moreUrl = url('thread', [
                'id' => $ctx['thread_id'],
                'slug' => slugify($ctx['thread_title'] ?? ''),
                'post_page' => $ctx['post_page'] ?? 1,
                'show_replies' => $id,
                'reply_chunk' => $nextChunk,
            ]) . '#post-' . $id;
        }
        render_post($post, $numbers[$id] ?? 0, $ctx['thread_id'], $ctx['thread_url'], [
            'can_moderate' => $ctx['can_moderate'],
            'mod_caps'     => $ctx['mod_caps'] ?? [],
            'categories'   => $ctx['categories'],
            'is_logged'    => $ctx['is_logged'],
            'thread'       => $ctx['thread'],
            'threaded'     => true,
            'depth'        => $depth,
            'has_children' => $hasChildren,
            'children_id'  => $childrenId,
            'hidden_count' => (int)($ctx['descendant_counts'][$id] ?? 0),
            'collapsed'    => $collapsed,
            'more_replies_url' => $moreUrl,
        ]);

        if ($hasChildren) {
            // Indentation stops after max_indent levels: past that point the
            // branch continues at the same left edge instead of squeezing the
            // text into a narrow column.
            $maxIndent = (int)($ctx['max_indent'] ?? 6);
            $flat = $depth >= $maxIndent;
            echo '<div class="comment-children'.($flat ? ' comment-children-flat' : '').'" id="'.escape($childrenId).'"'.($collapsed ? ' hidden' : '').'>';
            render_comment_tree($childrenMap[$id], $byId, $childrenMap, $depth + 1, $ctx, $numbers, $visited);
            echo '</div>';
        }

        echo '</div>';
    }
}

include __DIR__.'/header.php';
render_header($thread['title'] ?? 'Thread', ['info' => $sidebarInfo]);
?>
        <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= url('home') ?>"><?= t('all_discussions') ?></a></li>
            <li class="breadcrumb-item">
                <a href="<?= url('category', ['id' => $thread['category_id'] ?? 0, 'slug' => slugify($thread['category_name'] ?? '')]) ?>">
                    <?= escape($thread['category_name'] ?? 'General') ?>
                </a>
            </li>
            <li class="breadcrumb-item active"><?= escape($thread['title'] ?? '') ?></li>
        </ol>
    </nav>

    <?php if (!empty($_SESSION['report_success'])): ?>
        <div class="alert alert-success" role="status">
            <i class="fas fa-check-circle me-2"></i><?= escape($_SESSION['report_success']) ?>
        </div>
        <?php unset($_SESSION['report_success']); ?>
    <?php endif; ?>

    <?php if ($isLogged): ?>
        <dialog id="report-modal" class="bb-modal">
            <div class="modal-content">
                <form method="POST" action="<?= url('report') ?>">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="target_type" id="report-target-type" value="">
                    <input type="hidden" name="target_id" id="report-target-id" value="">
                    <h3 class="h5 mb-3"><i class="fas fa-flag me-2"></i><?= t('report_modal_title') ?></h3>
                    <div class="mb-3">
                        <label class="form-label" for="report-reason"><?= t('report_reason') ?></label>
                        <select name="reason" id="report-reason" class="form-select" required>
                            <option value="spam"><?= t('report_reason_spam') ?></option>
                            <option value="abuse"><?= t('report_reason_abuse') ?></option>
                            <option value="off_topic"><?= t('report_reason_off_topic') ?></option>
                            <option value="other"><?= t('report_reason_other') ?></option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="report-details"><?= t('report_details') ?></label>
                        <textarea name="details" id="report-details" class="form-control" rows="3" maxlength="2000"></textarea>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-secondary" data-modal-close="report-modal"><?= t('cancel') ?></button>
                        <button type="submit" class="btn btn-brand"><?= t('report_submit') ?></button>
                    </div>
                </form>
            </div>
        </dialog>
    <?php endif; ?>

        <?php if (!empty($modCaps['move'])): ?>
        <dialog id="move-modal" class="bb-modal">
            <div class="modal-content">
                <form method="POST" action="<?= url('frontend_moderate') ?>">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="do" value="move">
                    <input type="hidden" name="id" value="<?= (int)$threadId ?>">
                    <div class="mb-3">
                        <label class="form-label"><?= t('move_thread') ?></label>
                        <select name="category_id" class="form-select" required>
                            <option value=""><?= t('select_category') ?></option>
                            <?php foreach ($categories ?? [] as $cat): ?>
                                <?php if ((int)$cat['id'] !== (int)($thread['category_id'] ?? 0)): ?>
                                    <option value="<?= (int)$cat['id'] ?>"><?= escape($cat['name']) ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-secondary" data-modal-close="move-modal"><?= t('cancel') ?></button>
                        <button type="submit" class="btn btn-brand"><?= t('move_thread') ?></button>
                    </div>
                </form>
            </div>
        </dialog>
        <?php endif; ?>

        <?php if (!empty($modCaps['copy'])): ?>
        <dialog id="copy-modal" class="bb-modal">
            <div class="modal-content">
                <form method="POST" action="<?= url('frontend_moderate') ?>">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="do" value="copy">
                    <input type="hidden" name="id" value="<?= (int)$threadId ?>">
                    <div class="mb-3">
                        <label class="form-label"><?= t('copy_thread') ?></label>
                        <select name="category_id" class="form-select" required>
                            <option value=""><?= t('select_category') ?></option>
                            <?php foreach ($categories ?? [] as $cat): ?>
                                <option value="<?= (int)$cat['id'] ?>"><?= escape($cat['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-secondary" data-modal-close="copy-modal"><?= t('cancel') ?></button>
                        <button type="submit" class="btn btn-brand"><?= t('copy_thread') ?></button>
                    </div>
                </form>
            </div>
        </dialog>
        <?php endif; ?>

        <?php if (!empty($modCaps['merge'])): ?>
        <dialog id="merge-modal" class="bb-modal">
            <div class="modal-content">
                <form method="POST" action="<?= url('merge_thread') ?>">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="thread_id" value="<?= (int)$threadId ?>">
                    <div class="mb-3">
                        <label class="form-label"><?= t('merge_thread') ?></label>
                        <select name="target_thread_id" class="form-select" required>
                            <option value=""><?= t('target_thread_title') ?></option>
                            <?php
                            $allThreads = $pdo->query("SELECT id, title FROM threads WHERE id != " . (int)$threadId . " ORDER BY created_at DESC LIMIT 100")->fetchAll();
                            foreach ($allThreads as $t): ?>
                                <option value="<?= (int)$t['id'] ?>">#<?= (int)$t['id'] ?> — <?= escape($t['title']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text"><?= t('merge_thread_confirm') ?></div>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-secondary" data-modal-close="merge-modal"><?= t('cancel') ?></button>
                        <button type="submit" class="btn btn-brand"><?= t('merge_thread') ?></button>
                    </div>
                </form>
            </div>
        </dialog>
        <?php endif; ?>

        <?php if (!empty($modCaps['split'])): ?>
        <dialog id="split-modal" class="bb-modal">
            <div class="modal-content">
                <form method="POST" action="<?= url('split_thread') ?>" id="split-form">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="thread_id" value="<?= (int)$threadId ?>">
                    <input type="hidden" name="post_ids" id="split-post-ids" value="">
                    <div class="mb-3">
                        <label class="form-label"><?= t('split_thread') ?></label>
                        <input type="text" name="new_title" class="form-control" placeholder="<?= t('new_thread_title') ?>" required>
                        <div class="form-text"><?= t('split_thread_confirm') ?></div>
                    </div>
                    <?php if (!empty($posts ?? [])): ?>
                        <div class="mb-3">
                            <label class="form-label"><?= t('split_preview') ?></label>
                            <div class="list-group list-group-flush" style="max-height:240px;overflow-y:auto;">
                                <?php foreach ($posts as $index => $post): ?>
                                    <label class="list-group-item d-flex align-items-center gap-2">
                                        <input type="checkbox" class="split-post-check" value="<?= (int)$post['id'] ?>">
                                        <span class="small text-muted">#<?= $threaded ? (int)($postNumbers[(int)$post['id']] ?? 0) : ($postPage - 1) * $perPage + $index + 2 ?></span>
                                        <span class="small"><?= escape(mb_substr(strip_tags(marked_parse($post['content'] ?? '')), 0, 120)) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-secondary" data-modal-close="split-modal"><?= t('cancel') ?></button>
                        <button type="submit" class="btn btn-brand"><?= t('split_thread') ?></button>
                    </div>
                </form>
            </div>
        </dialog>
        <?php endif; ?>

    <div class="post-stream">
        <?php if ($postPage === 1): ?>
            <?php render_post($thread, 1, $threadId, $threadUrl, [
                'is_op' => true,
                'uploads' => $threadUploads,
                'thread' => $thread,
                'is_watching' => $isWatching,
                'is_locked' => $isLocked,
                'can_moderate' => $canModerate,
                'mod_caps' => $modCaps,
                'categories' => $categories,
                'is_logged' => $isLogged,
                'threaded' => $threaded,
            ]); ?>
        <?php else: ?>
            <a class="stream-jump" href="<?= url('thread', ['id' => $threadId, 'slug' => slugify($thread['title'] ?? '')]) ?>">
                <i class="fas fa-arrow-up me-2"></i><?= t('back_to_first_post') ?>
            </a>
        <?php endif; ?>

        <?php if ($threaded ? empty($rootIds) : empty($posts ?? [])): ?>
            <div class="empty-state empty-state-sm">
                <i class="fas fa-comments"></i>
                <p><?= t('no_replies') ?></p>
            </div>
        <?php elseif ($threaded): ?>
            <?php
            $visitedCommentIds = [];
            render_comment_tree($rootIds, $allById, $childrenMap, 0, [
                'thread_id' => $threadId,
                'thread_url' => $threadUrl,
                'can_moderate' => $canModerate,
                'mod_caps' => $modCaps,
                'categories' => $categories,
                'is_logged' => $isLogged,
                'thread' => $thread,
                'max_indent' => 6,
                'auto_collapse_depth' => $autoCollapseDepth,
                'descendant_counts' => $descendantCounts,
                'more_replies' => $moreReplies ?? [],
                'thread_title' => $thread['title'] ?? '',
                'post_page' => $postPage,
            ], $postNumbers, $visitedCommentIds);
            ?>
        <?php else: ?>
            <?php foreach ($posts as $index => $post): ?>
                <?php render_post($post, ($postPage - 1) * $perPage + $index + 2, $threadId, $threadUrl, [
                    'can_moderate' => $canModerate,
                    'mod_caps' => $modCaps,
                    'categories' => $categories,
                    'is_logged' => $isLogged,
                ]); ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?php if ($totalPages > 1): ?>
        <nav class="pager" aria-label="<?= t('pagination') ?>">
            <ul class="pagination justify-content-center">
                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                    <li class="page-item <?= $i === $postPage ? 'active' : '' ?>">
                        <a class="page-link" href="<?= url('thread', ['id' => $threadId, 'slug' => slugify($thread['title'] ?? ''), 'post_page' => $i]) ?>"><?= $i ?></a>
                    </li>
                <?php endfor; ?>
            </ul>
        </nav>
    <?php endif; ?>

    <?php if ($isLogged): ?>
        <?php if ($isLocked && empty($modCaps['lock'])): ?>
            <div class="reply-box reply-box-locked">
                <i class="fas fa-lock"></i>
                <p class="mb-0"><?= t('thread_locked') ?></p>
            </div>
        <?php else: ?>
            <section class="reply-box" id="reply">
                <h2 class="reply-title"><i class="fas fa-reply me-2"></i><?= $threaded ? t('add_comment') : t('reply') ?></h2>
                <?php if ($threaded): ?>
                    <p class="form-text mb-3"><?= t('top_level_comment_hint') ?></p>
                <?php endif; ?>
                <?php if ($replyError): ?>
                <div class="alert alert-danger" role="alert">
                    <?= escape($replyError) ?>
                </div>
                <?php endif; ?>
                <form method="POST" action="<?= url('reply') ?>">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="thread_id" value="<?= $threadId ?>">
                    <input type="hidden" name="parent_id" value="">
                    <div class="mb-3">
                        <textarea id="editbored-content" name="content" class="form-control" rows="6"
                                  placeholder="<?= t('reply_placeholder') ?>" required><?= escape($replyContent) ?></textarea>
                    </div>
                    <button type="submit" class="btn btn-brand"><i class="fas fa-paper-plane me-2"></i><?= t('submit_reply') ?></button>
                </form>
            </section>
        <?php endif; ?>
    <?php else: ?>
        <section class="reply-box reply-box-cta">
            <h2 class="reply-title"><?= t('join_conversation') ?></h2>
            <p class="mb-3"><?= t('join_conversation_text') ?></p>
            <a href="<?= url('register') ?>" class="btn btn-brand"><?= t('register') ?></a>
            <a href="<?= url('login') ?>" class="btn btn-outline-soft"><?= t('login') ?></a>
        </section>
    <?php endif; ?>
<?php render_footer(); ?>
<script src="<?= htmlspecialchars(base_url() . '/assets/js/thread-mod.js', ENT_QUOTES, 'UTF-8') ?>" nonce="<?= htmlspecialchars(csp_nonce(), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars(base_url() . '/assets/js/report.js', ENT_QUOTES, 'UTF-8') ?>" nonce="<?= htmlspecialchars(csp_nonce(), ENT_QUOTES, 'UTF-8') ?>"></script>
<script nonce="<?= htmlspecialchars(csp_nonce(), ENT_QUOTES, 'UTF-8') ?>">
    // The reply editor (editbored) calls .focus() during init; focusing the
    // form at the bottom of the page drags the viewport down. We (1) strip the
    // scroll side-effect from focus while the page is settling, and (2) when
    // the URL has no post anchor, pin the viewport to the first post using a
    // genuinely instant scroll. Note: window.scrollTo({behavior:'auto'}) is NOT
    // instant here -- it follows the CSS `html { scroll-behavior: smooth }`,
    // which is exactly what produced the down-then-up animation. The smooth
    // behaviour is disabled inline around the scroll instead. Anchor links and
    // any later user interaction are left untouched.
    (function () {
        var docEl = document.documentElement;
        var hasHash = !!window.location.hash;
        var originalFocus = HTMLElement.prototype.focus;
        var patched = true;

        function inReplyBox(el) {
            var box = document.querySelector('.reply-box');
            return !!(box && el && box.contains(el));
        }

        function scrollTopInstant() {
            var previous = docEl.style.scrollBehavior;
            docEl.style.scrollBehavior = 'auto';
            window.scrollTo(0, 0);
            docEl.style.scrollBehavior = previous;
        }

        function restoreFocus() {
            if (!patched) return;
            patched = false;
            HTMLElement.prototype.focus = originalFocus;
        }

        // Neutralise the editor's programmatic autofocus scroll for the whole
        // settling phase, whether or not the URL has an anchor.
        HTMLElement.prototype.focus = function (opts) {
            var options = opts || {};
            options.preventScroll = true;
            return originalFocus.call(this, options);
        };

        document.addEventListener('focusin', function (e) {
            if (!patched || !inReplyBox(e.target)) return;
            e.target.blur();
            if (!hasHash) scrollTopInstant();
        }, true);

        function settle() {
            restoreFocus();
            if (!hasHash) {
                if (inReplyBox(document.activeElement)) document.activeElement.blur();
                scrollTopInstant();
            }
        }

        window.addEventListener('load', settle);
        window.addEventListener('pageshow', settle);
        document.addEventListener('pointerdown', restoreFocus, true);
        document.addEventListener('keydown', restoreFocus, true);
    })();
</script>
