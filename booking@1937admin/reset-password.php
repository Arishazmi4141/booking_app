<?php
/** Admin reset password: opened from the emailed link (?token=…). */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions/admin.php';

$token = is_post() ? post('token') : get('token');
$reset = find_password_reset('admin', $token);
$admin = $reset ? $db->getData("SELECT id, email FROM admins WHERE id = ? AND status = 'active'", [$reset['user_id']]) : null;
$errors = [];

if ($admin && is_post()) {
    verify_csrf();
    $password = post_raw('password');
    if (!valid_password($password)) {
        $errors['password'] = 'Use 8–72 characters with at least one letter and one number.';
    } elseif (!hash_equals($password, post_raw('password_confirm'))) {
        $errors['password_confirm'] = 'The two passwords do not match.';
    }
    if (!$errors) {
        $db->updateData('UPDATE admins SET password_hash = ?, must_change_password = 0 WHERE id = ?',
            [password_hash($password, PASSWORD_DEFAULT), $admin['id']]);
        invalidate_password_resets('admin', (int) $admin['id']);
        record_login_attempt('admin', $admin['email'], true);   // clears any login lockout
        $db->insertData('INSERT INTO admin_activity_log (admin_id, action, entity, entity_id, ip) VALUES (?, ?, ?, ?, ?)',
            [$admin['id'], 'auth.password_reset', 'admin', $admin['id'], client_ip()]);
        flash('success', 'Your password has been changed. Please log in.');
        redirect(admin_url('index.php'));
    }
}

$pageTitle = 'Reset password';
$authHeading = $admin ? 'Choose a new password' : 'Link not valid';
$authIntro = $admin ? 'Use at least 8 characters with a letter and a number.' : '';
include __DIR__ . '/include/auth-header.php';
?>
<?php if (!$admin): ?>
    <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
        <div class="alert-body">This reset link is invalid, has expired or was already used. Please request a new one.</div></div>
    <a class="btn btn-primary btn-block" href="<?= e(admin_url('forgot-password.php')) ?>">Request a new link</a>
<?php else: ?>
<form method="post" action="<?= e(admin_url('reset-password.php')) ?>" data-loading novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <div class="form-group">
        <label class="form-label" for="password">New password</label>
        <div class="input-group">
            <input class="form-control<?= invalid_class($errors, 'password') ?>" id="password" name="password" type="password" autocomplete="new-password" required maxlength="72"<?= field_aria($errors, 'password') ?>>
            <button class="input-action" type="button" data-password-toggle aria-label="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button>
        </div>
        <?= field_error($errors, 'password') ?>
    </div>
    <div class="form-group">
        <label class="form-label" for="password_confirm">Confirm new password</label>
        <input class="form-control<?= invalid_class($errors, 'password_confirm') ?>" id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" required maxlength="72"<?= field_aria($errors, 'password_confirm') ?>>
        <?= field_error($errors, 'password_confirm') ?>
    </div>
    <button class="btn btn-primary btn-block" type="submit">Save new password</button>
</form>
<?php endif; ?>
<p class="text-center text-sm mt-5"><a href="<?= e(admin_url('index.php')) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to login</a></p>
<?php include __DIR__ . '/include/auth-footer.php'; ?>
