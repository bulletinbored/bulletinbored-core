<?php include __DIR__.'/header.php'; render_header(t('edit_profile')); ?>
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= url('home') ?>"><?= t('all_discussions') ?></a></li>
            <li class="breadcrumb-item"><a href="<?= url('profile', ['user' => $_SESSION['username'] ?? '']) ?>"><?= t('profile') ?></a></li>
            <li class="breadcrumb-item active"><?= t('edit_profile') ?></li>
        </ol>
    </nav>

    <header class="page-head">
        <div>
            <h1 class="page-title"><?= t('edit_profile') ?></h1>
            <p class="page-subtitle"><?= t('edit_profile_hint') ?></p>
        </div>
    </header>

    <?php if (!empty($_SESSION['profile_success'] ?? '')): ?>
        <div class="alert alert-success"><i class="fas fa-check-circle me-2"></i><?= escape($_SESSION['profile_success']) ?></div>
        <?php unset($_SESSION['profile_success']); ?>
    <?php endif; ?>
    <?php if (!empty($_SESSION['profile_error'] ?? '')): ?>
        <div class="alert alert-danger"><i class="fas fa-exclamation-circle me-2"></i><?= escape($_SESSION['profile_error']) ?></div>
        <?php unset($_SESSION['profile_error']); ?>
    <?php endif; ?>
    <?php if (!empty($_SESSION['avatar_upload_success'] ?? '')): ?>
        <div class="alert alert-success"><i class="fas fa-check-circle me-2"></i><?= escape($_SESSION['avatar_upload_success']) ?></div>
        <?php unset($_SESSION['avatar_upload_success']); ?>
    <?php endif; ?>
    <?php if (!empty($_SESSION['avatar_upload_error'] ?? '')): ?>
        <div class="alert alert-danger"><i class="fas fa-exclamation-circle me-2"></i><?= escape($_SESSION['avatar_upload_error']) ?></div>
        <?php unset($_SESSION['avatar_upload_error']); ?>
    <?php endif; ?>
    <?php if (!empty($totpRecoveryCodesFlash) && is_array($totpRecoveryCodesFlash)): ?>
        <div class="alert alert-warning">
            <strong><?= t('totp_recovery_codes_title') ?></strong>
            <p class="mb-1"><?= t('totp_recovery_codes_hint') ?></p>
            <ul class="mb-0">
                <?php foreach ($totpRecoveryCodesFlash as $code): ?><li><code><?= escape($code) ?></code></li><?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-7">
            <section class="panel">
                <h2 class="panel-title"><?= t('account') ?></h2>
                <form method="POST" action="<?= url('update_profile') ?>">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <div class="mb-3">
                        <label class="form-label"><?= t('username') ?></label>
                        <input type="text" name="username" class="form-control" value="<?= escape($_SESSION['username'] ?? '') ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= t('email') ?></label>
                        <input type="email" name="email" class="form-control" value="<?= escape($_SESSION['email'] ?? '') ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= t('password') ?></label>
                        <input type="password" name="password" class="form-control" placeholder="<?= t('leave_blank_keep') ?>">
                    </div>
                    <button type="submit" class="btn btn-brand"><i class="fas fa-save me-2"></i><?= t('save_changes') ?></button>
                </form>
            </section>
        </div>

        <div class="col-lg-5">
            <section class="panel text-center">
                <h2 class="panel-title"><?= t('avatar') ?></h2>
                <div class="mb-3">
                    <?= render_avatar($_SESSION['username'] ?? '', $_SESSION['avatar'] ?? '', 110) ?>
                </div>
                <form method="POST" action="<?= url('upload_avatar') ?>" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <div class="mb-3 text-start">
                        <input type="file" name="avatar" class="form-control" accept="image/jpeg,image/png,image/gif,image/webp">
                        <div class="form-text"><?= t('avatar_hint') ?></div>
                    </div>
                    <button type="submit" class="btn btn-outline-soft w-100"><i class="fas fa-upload me-2"></i><?= t('upload_avatar') ?></button>
                </form>
                <?php if (!empty($_SESSION['avatar'] ?? '')): ?>
                    <form method="POST" action="<?= url('remove_avatar') ?>" class="mt-2">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                        <button type="submit" class="btn btn-outline-danger w-100"><i class="fas fa-trash-alt me-2"></i><?= t('remove_avatar') ?></button>
                    </form>
                <?php endif; ?>
            </section>
        </div>
    </div>

    <div class="row g-4 mt-1">
        <div class="col-lg-7">
            <section class="panel">
                <h2 class="panel-title"><?= t('two_factor_auth') ?></h2>
                <?php if (!empty($totpEnabled)): ?>
                    <p><?= t('two_factor_enabled_desc') ?></p>
                    <form method="POST" action="<?= url('update_profile') ?>">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                        <input type="hidden" name="totp_action" value="disable">
                        <div class="mb-3">
                            <label class="form-label"><?= t('current_password') ?></label>
                            <input type="password" name="totp_password" class="form-control" autocomplete="current-password" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label"><?= t('totp_code') ?></label>
                            <input type="text" name="totp_code" class="form-control" autocomplete="one-time-code" required placeholder="<?= t('totp_or_recovery_code') ?>">
                        </div>
                        <button type="submit" class="btn btn-outline-danger"><?= t('disable_two_factor') ?></button>
                    </form>
                    <hr>
                    <form method="POST" action="<?= url('update_profile') ?>">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                        <input type="hidden" name="totp_action" value="regenerate_recovery">
                        <p class="small text-muted"><?= t('totp_recovery_codes_hint') ?></p>
                        <div class="mb-3">
                            <label class="form-label"><?= t('current_password') ?></label>
                            <input type="password" name="totp_password" class="form-control" autocomplete="current-password" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label"><?= t('totp_code') ?></label>
                            <input type="text" name="totp_code" class="form-control" autocomplete="one-time-code" required placeholder="<?= t('totp_or_recovery_code') ?>">
                        </div>
                        <button type="submit" class="btn btn-outline-secondary"><?= t('regenerate_recovery_codes') ?></button>
                    </form>
                <?php else: ?>
                    <p><?= t('two_factor_setup_desc') ?></p>
                    <?php if (!empty($totpSetupSecret)): ?>
                        <?php if (!empty($totpProvisioningUri)): ?>
                            <div class="mb-3">
                                <div id="totpQr" class="d-inline-block p-2 bg-white border rounded" data-uri="<?= escape($totpProvisioningUri) ?>"></div>
                                <div class="form-text"><?= t('two_factor_qr_hint') ?></div>
                            </div>
                        <?php endif; ?>
                        <p class="mb-1"><strong><?= t('two_factor_secret') ?>:</strong> <code><?= escape($totpSetupSecret) ?></code></p>
                        <p class="small text-muted text-break"><?= escape($totpProvisioningUri ?? '') ?></p>
                    <?php endif; ?>
                    <form method="POST" action="<?= url('update_profile') ?>">
                        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                        <input type="hidden" name="totp_action" value="enable">
                        <div class="mb-3">
                            <label class="form-label"><?= t('current_password') ?></label>
                            <input type="password" name="totp_password" class="form-control" autocomplete="current-password" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label"><?= t('totp_code') ?></label>
                            <input type="text" name="totp_code" class="form-control" inputmode="numeric" maxlength="6" required>
                        </div>
                        <button type="submit" class="btn btn-brand"><?= t('enable_two_factor') ?></button>
                    </form>
                <?php endif; ?>
            </section>
        </div>
    </div>
<?php if (empty($totpEnabled) && !empty($totpProvisioningUri)): ?>
<script src="<?= base_url() ?>/assets/vendor/qrcode.js" nonce="<?= htmlspecialchars(csp_nonce(), ENT_QUOTES, 'UTF-8') ?>"></script>
<script nonce="<?= htmlspecialchars(csp_nonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var el = document.getElementById('totpQr');
    if (!el || typeof qrcode !== 'function') {
        return;
    }
    var qr = qrcode(0, 'M');
    qr.addData(el.getAttribute('data-uri') || '');
    qr.make();
    el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2 });
    var svg = el.querySelector('svg');
    if (svg) {
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', <?= json_encode(t('two_factor_qr_alt'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
        svg.style.maxWidth = '200px';
        svg.style.height = 'auto';
    }
})();
</script>
<?php endif; ?>
<?php render_footer(); ?>
