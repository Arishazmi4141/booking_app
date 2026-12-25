<?php
/** Admin login. */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions/admin.php';

if (admin_id() > 0) {
    redirect(admin_url('dashboard.php'));   // the dashboard's guard re-checks the session
}

$email = '';
$error = '';

if (is_post()) {
    verify_csrf();
    $email = strtolower(trim((string) post('email')));
    $password = post_raw('password');

    if ($email === '' || $password === '') {
        $error = 'Please enter your email and password.';
    } elseif (login_is_locked('admin', $email)) {
        $error = login_locked_message();
    } else {
        $row = $db->getData('SELECT id, password_hash, status FROM admins WHERE email = ?', [$email]);
        if (password_check($password, $row['password_hash'] ?? null)) {
            if ($row['status'] !== 'active') {
                record_login_attempt('admin', $email, false);
                $error = 'This account is inactive. Please contact a super admin.';
            } else {
                record_login_attempt('admin', $email, true);
                if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
                    $db->updateData('UPDATE admins SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $row['id']]);
                }
                login_admin_session($row);
                log_activity('auth.login', 'admin', $row['id']);
                redirect(admin_intended_url());
            }
        } else {
            record_login_attempt('admin', $email, false);
            $error = 'Incorrect email or password.';
        }
    }
}

$pageTitle = 'Log in';
$authHeading = 'Welcome back';
$authIntro = 'Sign in to the admin panel.';
include __DIR__ . '/include/auth-header.php';
?>
<?php if ($error): ?>
    <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($error) ?></div></div>
<?php endif; ?>
<form method="post" action="<?= e(admin_url('index.php')) ?>" data-loading novalidate>
    <?= csrf_field() ?>
    <div class="form-group">
        <label class="form-label" for="email">Email</label>
        <div class="input-group">
            <i class="fa-regular fa-envelope input-icon" aria-hidden="true"></i>
            <input class="form-control" id="email" name="email" type="email" value="<?= e($email) ?>" autocomplete="username" required autofocus maxlength="150">
        </div>
    </div>
    <div class="form-group">
        <label class="form-label" for="password">Password</label>
        <div class="input-group">
            <i class="fa-solid fa-lock input-icon" aria-hidden="true"></i>
            <input class="form-control" id="password" name="password" type="password" autocomplete="current-password" required maxlength="72">
            <button class="input-action" type="button" data-password-toggle aria-label="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button>
        </div>
    </div>
    <div class="form-group text-right">
        <a class="text-sm" href="<?= e(admin_url('forgot-password.php')) ?>">Forgot password?</a>
    </div>
    <button class="btn btn-primary btn-block" type="submit">Log in</button>
</form>
<?php include __DIR__ . '/include/auth-footer.php'; ?>
