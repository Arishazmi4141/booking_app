<?php
/** Forced password change (temporary password / first login of the seeded super admin). */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';

$admin = current_admin();
if ((int) $admin['must_change_password'] !== 1) {
    redirect(admin_url('profile.php'));   // normal password changes live on the profile page
}
$errors = [];

if (is_post()) {
    verify_csrf();
    $current  = post_raw('current_password');
    $password = post_raw('password');
    $hash = $db->getValue('SELECT password_hash FROM admins WHERE id = ?', [$admin['id']]);

    if (!password_verify($current, (string) $hash)) {
        $errors['current_password'] = 'Your current password is not correct.';
    }
    if (!valid_password($password)) {
        $errors['password'] = 'Use 8–72 characters with at least one letter and one number.';
    } elseif (password_verify($password, (string) $hash)) {
        $errors['password'] = 'Choose a password different from the current one.';
    } elseif (!hash_equals($password, post_raw('password_confirm'))) {
        $errors['password_confirm'] = 'The two passwords do not match.';
    }
    if (!$errors) {
        $db->updateData('UPDATE admins SET password_hash = ?, must_change_password = 0 WHERE id = ?',
            [password_hash($password, PASSWORD_DEFAULT), $admin['id']]);
        invalidate_password_resets('admin', (int) $admin['id']);
        refresh_admin_session_after_password_change();
        log_activity('auth.password_change', 'admin', $admin['id'], 'Forced change of temporary password');
        flash('success', 'Password changed. Welcome to the admin panel.');
        redirect(admin_home_url());
    }
}

$pageTitle = 'Change password';
$authHeading = 'Set your own password';
$authIntro = 'For security, you need to replace your temporary password before continuing.';
include __DIR__ . '/include/auth-header.php';
?>
<form method="post" data-loading novalidate>
    <?= csrf_field() ?>
    <div class="form-group">
        <label class="form-label" for="current_password">Current (temporary) password</label>
        <input class="form-control<?= invalid_class($errors, 'current_password') ?>" id="current_password" name="current_password" type="password" autocomplete="current-password" required maxlength="72"<?= field_aria($errors, 'current_password') ?>>
        <?= field_error($errors, 'current_password') ?>
    </div>
    <div class="form-group">
        <label class="form-label" for="password">New password</label>
        <div class="input-group">
            <input class="form-control<?= invalid_class($errors, 'password') ?>" id="password" name="password" type="password" autocomplete="new-password" required maxlength="72"<?= field_aria($errors, 'password') ?>>
            <button class="input-action" type="button" data-password-toggle aria-label="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button>
        </div>
        <div class="form-help">At least 8 characters, with a letter and a number.</div>
        <?= field_error($errors, 'password') ?>
    </div>
    <div class="form-group">
        <label class="form-label" for="password_confirm">Confirm new password</label>
        <input class="form-control<?= invalid_class($errors, 'password_confirm') ?>" id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" required maxlength="72"<?= field_aria($errors, 'password_confirm') ?>>
        <?= field_error($errors, 'password_confirm') ?>
    </div>
    <button class="btn btn-primary btn-block" type="submit">Save and continue</button>
</form>
<form class="text-center mt-5" method="post" action="<?= e(admin_url('logout.php')) ?>">
    <?= csrf_field() ?>
    <button class="btn btn-ghost btn-sm" type="submit">Log out</button>
</form>
<?php include __DIR__ . '/include/auth-footer.php'; ?>
