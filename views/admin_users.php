<?php 
global $pdo;
$users = $pdo->query("SELECT * FROM users ORDER BY id ASC")->fetchAll();
?>
<?php include __DIR__.'/admin_header.php'; render_admin_header(t('users')); ?>
<div class="container-fluid">
    <?php if (!empty($_SESSION['admin_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= escape($_SESSION['admin_error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['admin_error']); ?>
    <?php endif; ?>
    <div class="page-head">
        <div>
            <h1 class="page-title"><?= t('users_management') ?></h1>
            <p class="page-subtitle"><?= t('users') ?></p>
        </div>
        <div class="page-actions">
            <a href="#createUser" class="btn btn-primary" data-bs-toggle="collapse" data-bs-target="#createUser" aria-expanded="false" aria-controls="createUser">
                <i class="fas fa-user-plus"></i> <?= t('add_user') ?>
            </a>
        </div>
    </div>

    <div class="card shadow mb-4 collapse" id="createUser">
        <div class="card-header">
            <h5 class="card-title mb-0"><i class="fas fa-user-plus me-2"></i><?= t('create_user') ?></h5>
        </div>
        <div class="card-body">
            <?php
            $old = $_SESSION['admin_user_old'] ?? [];
            unset($_SESSION['admin_user_old']);
            if (!empty($_SESSION['admin_user_error'])): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <?= escape($_SESSION['admin_user_error']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php unset($_SESSION['admin_user_error']); endif; ?>
            <form method="POST" action="<?= url('admin_create_user') ?>" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                <div class="col-md-3">
                    <label class="form-label small fw-bold"><?= t('username') ?></label>
                    <input type="text" name="username" class="form-control" value="<?= escape($old['username'] ?? '') ?>" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold"><?= t('email') ?></label>
                    <input type="email" name="email" class="form-control" value="<?= escape($old['email'] ?? '') ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold"><?= t('password') ?></label>
                    <input type="password" name="password" class="form-control" autocomplete="new-password" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold"><?= t('role') ?></label>
                    <select name="role" class="form-select">
                        <option value="user" <?= ($old['role'] ?? 'user') === 'user' ? 'selected' : '' ?>><?= t('role_user') ?></option>
                        <option value="moderator" <?= ($old['role'] ?? '') === 'moderator' ? 'selected' : '' ?>><?= t('role_moderator') ?></option>
                        <option value="admin" <?= ($old['role'] ?? '') === 'admin' ? 'selected' : '' ?>><?= t('role_admin') ?></option>
                    </select>
                </div>
                <div class="col-md-1">
                    <label class="form-label small fw-bold"><?= t('status') ?></label>
                    <select name="status" class="form-select">
                        <option value="active" <?= ($old['status'] ?? 'active') === 'active' ? 'selected' : '' ?>><?= t('active') ?></option>
                        <option value="suspended" <?= ($old['status'] ?? '') === 'suspended' ? 'selected' : '' ?>><?= t('suspended') ?></option>
                        <option value="banned" <?= ($old['status'] ?? '') === 'banned' ? 'selected' : '' ?>><?= t('banned') ?></option>
                    </select>
                </div>
                <div class="col-md-1 d-flex align-items-end">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="email_verified" id="email_verified" <?= ($old['emailVerified'] ?? true) ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="email_verified"><?= t('verified') ?></label>
                    </div>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-plus me-1"></i><?= t('add_user') ?></button>
                </div>
            </form>
        </div>
    </div>

    <div class="card shadow mb-4">
        <div class="card-body">
            <div class="table-responsive-md">
                <table class="table table-hover align-middle">
                    <thead>
                        <tr>
                            <th><?= t('id') ?></th>
                            <th><?= t('username') ?></th>
                            <th><?= t('email') ?></th>
                            <th><?= t('role') ?></th>
                            <th><?= t('status') ?></th>
                            <th><?= t('registered') ?></th>
                            <th class="text-end"><?= t('actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $u): ?>
                        <tr>
                            <td><?= $u['id'] ?></td>
                            <td><a href="<?= url('admin_user_edit', ['id' => $u['id']]) ?>" class="text-decoration-none"><?= escape($u['username']) ?></a></td>
                            <td><?= escape($u['email'] ?? 'N/A') ?></td>
                            <td>
                                <span class="badge <?= $u['role'] === 'admin' ? 'bg-warning' : 'bg-info' ?>">
                                    <?= escape(ucfirst($u['role'])) ?>
                                </span>
                            </td>
                            <td>
                                <?php 
                                $status = $u['status'] ?? 'active';
                                $suspensionTime = $u['suspension_time'] ?? 0;
                                $now = time();
                                
                                if ($suspensionTime > $now) {
                                    $remaining = $suspensionTime - $now;
                                    $days = floor($remaining / 86400);
                                    $hours = floor(($remaining % 86400) / 3600);
                                    $minutes = floor(($remaining % 3600) / 60);
                                    $timeStr = '';
                                    if ($days > 0) $timeStr .= $days . 'd ';
                                    if ($hours > 0) $timeStr .= $hours . 'h ';
                                    if ($minutes > 0) $timeStr .= $minutes . 'm';
                                    echo '<span class="badge bg-warning">' . t('suspended') . ' (' . trim($timeStr) . ' ' . t('left') . ')</span>';
                                 } elseif ($status === 'banned') {
                                     echo '<span class="badge bg-danger">' . t('banned') . '</span>';
                                 } elseif ($status === 'active') {
                                     echo '<span class="badge bg-success">' . t('active') . '</span>';
                                } else {
                                    echo '<span class="badge bg-secondary">' . escape(ucfirst($status)) . '</span>';
                                }
                                ?>
                            </td>
                            <td><?= escape($u['created_at'] ?? 'N/A') ?></td>
                            <td class="text-end">
                                <?php if ($u['role'] !== 'admin'): ?>
                                <div class="dropdown actions-dropdown">
                                    <button class="btn btn-sm btn-outline-secondary actions-toggle" type="button"
                                            data-bs-toggle="dropdown" data-bs-boundary="viewport"
                                            aria-expanded="false" aria-label="<?= t('actions') ?>">
                                        <i class="fas fa-ellipsis-vertical"></i>
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end">
                                        <li>
                                            <a class="dropdown-item" href="<?= url('admin_user_edit', ['id' => $u['id']]) ?>">
                                                <i class="fas fa-pen"></i><?= t('edit') ?>
                                            </a>
                                        </li>
                                        <li><hr class="dropdown-divider"></li>
                                        <?php if ($u['status'] === 'banned' || ($suspensionTime > $now && $now < $suspensionTime)): ?>
                                        <li>
                                            <form method="POST" action="<?= url('unban_user', ['id' => $u['id']]) ?>" data-confirm='<?= t('unban_user') ?>?'>
                                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                                <input type="hidden" name="redirect" value="/admin/users">
                                                <button type="submit" class="dropdown-item"><i class="fas fa-unlock"></i><?= t('unban_user') ?></button>
                                            </form>
                                        </li>
                                        <?php else: ?>
                                        <li>
                                            <form method="POST" action="<?= url('ban_user', ['id' => $u['id']]) ?>" data-confirm='<?= t('ban_user') ?>?'>
                                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                                <input type="hidden" name="redirect" value="/admin/users">
                                                <button type="submit" class="dropdown-item"><i class="fas fa-ban"></i><?= t('ban_user') ?></button>
                                            </form>
                                        </li>
                                        <li>
                                            <form method="POST" action="<?= url('suspend_user', ['id' => $u['id']]) ?>"
                                                  data-suspend-form data-suspend-prompt="<?= t('suspend_prompt') ?>">
                                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                                <input type="hidden" name="days" value="1">
                                                <input type="hidden" name="redirect" value="/admin/users">
                                                <button type="submit" class="dropdown-item"><i class="fas fa-lock"></i><?= t('suspend') ?></button>
                                            </form>
                                        </li>
                                        <?php endif; ?>
                                        <li>
                                            <form method="POST" action="<?= url('disconnect_user', ['id' => $u['id']]) ?>" data-confirm='<?= t('disconnect_confirm') ?>'>
                                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                                <input type="hidden" name="redirect" value="/admin/users">
                                                <button type="submit" class="dropdown-item"><i class="fas fa-power-off"></i><?= t('disconnect_user') ?></button>
                                            </form>
                                        </li>
                                        <li><hr class="dropdown-divider"></li>
                                        <li>
                                            <form method="POST" action="<?= url('delete_user', ['id' => $u['id']]) ?>" data-confirm='<?= t('delete_confirm') ?>?'>
                                                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                                <button type="submit" class="dropdown-item text-danger"><i class="fas fa-trash"></i><?= t('delete') ?></button>
                                            </form>
                                        </li>
                                    </ul>
                                </div>
                                <?php else: ?>
                                <span class="badge bg-light text-danger" title="<?= t('admin') ?>"><i class="fas fa-shield-halved"></i></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<?php include __DIR__.'/admin_footer.php'; ?>