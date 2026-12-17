<?php include __DIR__.'/admin_header.php'; render_admin_header(t('edit_user') . ' ' . escape($editUser['username'])); ?>
<div class="container-fluid">
    <div class="page-head">
        <div>
            <h1 class="page-title"><?= t('edit_user') ?>: <?= escape($editUser['username']) ?></h1>
            <p class="page-subtitle"><?= t('users') ?></p>
        </div>
        <div class="page-actions">
            <a href="<?= url('admin_users') ?>" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> <?= t('cancel') ?></a>
        </div>
    </div>

    <?php if (!empty($_SESSION['admin_user_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="fas fa-check-circle me-1"></i> <?= escape($_SESSION['admin_user_success']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['admin_user_success']); ?>
    <?php endif; ?>

    <?php if (!empty($_SESSION['admin_user_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= escape($_SESSION['admin_user_error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['admin_user_error']); ?>
    <?php endif; ?>

    <div class="card shadow mb-4">
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">

                <div class="mb-3">
                    <label class="form-label"><?= t('username') ?></label>
                    <input type="text" name="username" class="form-control" value="<?= escape($editUser['username']) ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label"><?= t('email') ?></label>
                    <input type="email" name="email" class="form-control" value="<?= escape($editUser['email'] ?? '') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="adminNewPassword"><?= t('new_password') ?></label>
                    <input type="password" name="password" id="adminNewPassword" class="form-control" autocomplete="new-password" minlength="10">
                    <div class="form-text"><?= t('admin_password_hint') ?></div>
                    <div class="form-text"><?= t('password_requirements') ?></div>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label"><?= t('role') ?></label>
                        <select name="role" class="form-select">
                            <option value="user" <?= $editUser['role'] === 'user' ? 'selected' : '' ?>><?= t('role_user') ?></option>
                            <option value="moderator" <?= $editUser['role'] === 'moderator' ? 'selected' : '' ?>><?= t('role_moderator') ?></option>
                            <option value="admin" <?= $editUser['role'] === 'admin' ? 'selected' : '' ?>><?= t('role_admin') ?></option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label"><?= t('status') ?></label>
                        <select name="status" class="form-select">
                            <option value="active" <?= $editUser['status'] === 'active' ? 'selected' : '' ?>><i class="fas fa-check-circle text-success me-1"></i><?= t('active') ?></option>
                            <option value="suspended" <?= $editUser['status'] === 'suspended' ? 'selected' : '' ?>><i class="fas fa-clock text-warning me-1"></i><?= t('suspended') ?></option>
                            <option value="banned" <?= $editUser['status'] === 'banned' ? 'selected' : '' ?>><i class="fas fa-ban text-danger me-1"></i><?= t('banned') ?></option>
                        </select>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i><?= t('save_changes') ?></button>
                <a href="<?= url('admin_users') ?>" class="btn btn-secondary"><?= t('cancel') ?></a>
            </form>
        </div>
    </div>
</div>
<?php include __DIR__.'/admin_footer.php'; ?>