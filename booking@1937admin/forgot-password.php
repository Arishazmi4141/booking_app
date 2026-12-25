<?php
/** Admin forgot password: emails a single-use reset link (valid 60 minutes). */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions/admin.php';

if (admin_id() > 0) {
    redirect(admin_url('dashboard.php'));
}

$email = '';
$error = '';

if (is_post()) {
    verify_csrf();
    $email = strtolower(trim(post('email')));
    if (!valid_email($email)) {
        $error = 'Please enter a valid email address.';
    } else {
        $admin = $db->getData("SELECT id, name, email FROM admins WHERE email = ? AND status = 'active'", [$email]);
        if ($admin) {
            $token = create_password_reset('admin', (int) $admin['id']);
            if ($token !== null) {
                $link = rtrim(APP_ORIGIN, '/') . admin_url('reset-password.php?token=' . $token);
                $site = setting('site_name', 'Booking App');
                send_mail($admin['email'], $site . ' admin: reset your password',
                    "Hello {$admin['name']},\n\n"
                    . "We received a request to reset your admin password. Open this link within "
                    . PASSWORD_RESET_MINUTES . " minutes to choose a new password:\n\n{$link}\n\n"
                    . "If you did not ask for this, you can ignore this email — your password will not change.\n\n{$site}");
            }
        }
        // Same message whether or not the account exists (does not reveal staff emails).
        flash('success', 'If that email belongs to an active admin account, a reset link has been sent. Please check your inbox.');
        redirect(admin_url('forgot-password.php'));
    }
}

$pageTitle = 'Forgot password';
$authHeading = 'Forgot password?';
$authIntro = 'Enter your admin email and we will send you a link to choose a new password.';
include __DIR__ . '/include/auth-header.php';
?>
<?php if ($error): ?>
    <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($error) ?></div></div>
<?php endif; ?>
<form method="post" data-loading novalidate>
    <?= csrf_field() ?>
    <div class="form-group">
        <label class="form-label" for="email">Email</label>
        <div class="input-group">
            <i class="fa-regular fa-envelope input-icon" aria-hidden="true"></i>
            <input class="form-control" id="email" name="email" type="email" value="<?= e($email) ?>" autocomplete="username" required autofocus maxlength="150">
        </div>
    </div>
    <button class="btn btn-primary btn-block" type="submit">Send reset link</button>
</form>
<p class="text-center text-sm mt-5"><a href="<?= e(admin_url('index.php')) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to login</a></p>
<?php include __DIR__ . '/include/auth-footer.php'; ?>
