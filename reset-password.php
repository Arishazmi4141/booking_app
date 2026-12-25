<?php
/**
 * Customer reset password, opened from the emailed link (?token=…). On success every open reset link is
 * invalidated and other logged-in sessions end (the session password fingerprint no longer matches).
 */
require_once __DIR__ . '/config/config.php';

$token = is_post() ? post('token') : get('token');
$reset = find_password_reset('customer', $token);
$resetCustomer = $reset ? $db->getData("SELECT id, email FROM customers WHERE id = ? AND status = 'active'", [$reset['user_id']]) : null;
$errors = [];

if ($resetCustomer && is_post()) {
    verify_csrf();
    $password = post_raw('password');
    if (!valid_password($password)) {
        $errors['password'] = 'Use 8–72 characters with at least one letter and one number.';
    } elseif (!hash_equals($password, post_raw('password_confirm'))) {
        $errors['password_confirm'] = 'The two passwords do not match.';
    }
    if (!$errors) {
        $db->updateData('UPDATE customers SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $resetCustomer['id']]);
        invalidate_password_resets('customer', (int) $resetCustomer['id']);
        record_login_attempt('customer', $resetCustomer['email'], true);   // clears a login lockout
        if (is_customer_logged_in()) {
            logout_customer();
        }
        flash('success', 'Your password has been changed. Please log in with the new password.');
        redirect(url('login.php'));
    }
}

$pageTitle = 'Reset password';
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="auth-wrap">
    <div class="container">
        <div class="auth-card">
            <?php if (!$resetCustomer): ?>
            <h1>Link not valid</h1>
            <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
                <div class="alert-body">This reset link is invalid, has expired or was already used. Please request a new one.</div></div>
            <a class="btn btn-primary btn-block" href="<?= e(url('forgot-password.php')) ?>">Request a new link</a>
            <?php else: ?>
            <h1>Choose a new password</h1>
            <p class="sub">Use at least 8 characters with a letter and a number.</p>
            <form class="form-card" method="post" action="<?= e(url('reset-password.php')) ?>" data-loading novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <div class="form-group">
                    <label class="form-label" for="password">New password</label>
                    <div class="input-group">
                        <input class="form-control<?= invalid_class($errors, 'password') ?>" id="password" name="password" type="password" autocomplete="new-password" maxlength="72" required<?= field_aria($errors, 'password') ?>>
                        <button class="input-action" type="button" data-password-toggle aria-label="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button>
                    </div>
                    <?= field_error($errors, 'password') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="password_confirm">Confirm new password</label>
                    <input class="form-control<?= invalid_class($errors, 'password_confirm') ?>" id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" maxlength="72" required<?= field_aria($errors, 'password_confirm') ?>>
                    <?= field_error($errors, 'password_confirm') ?>
                </div>
                <button class="btn btn-primary btn-block btn-lg" type="submit">Save new password</button>
            </form>
            <?php endif; ?>
            <p class="auth-foot"><a href="<?= e(url('login.php')) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to login</a></p>
        </div>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
