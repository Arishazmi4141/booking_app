<?php
/** Customer forgot password: sends a single-use reset link (valid 60 minutes) through send_mail(). */
require_once __DIR__ . '/config/config.php';

if (is_customer_logged_in()) {
    redirect(url('profile.php'));
}

$email = '';
$error = '';

if (is_post()) {
    verify_csrf();
    $email = strtolower(post('email'));
    if (!valid_email($email)) {
        $error = 'Please enter a valid email address.';
    } else {
        $found = $db->getData("SELECT id, full_name, email FROM customers WHERE email = ? AND status = 'active'", [$email]);
        if ($found) {
            $token = create_password_reset('customer', (int) $found['id']);
            if ($token !== null) {
                $link = absolute_url('reset-password.php?token=' . $token);
                $site = setting('site_name', 'Booking App');
                send_mail($found['email'], "$site: reset your password",
                    "Hello {$found['full_name']},\n\nWe received a request to reset your password. Open this link within "
                    . PASSWORD_RESET_MINUTES . " minutes to choose a new password:\n\n$link\n\n"
                    . "If you did not ask for this, you can ignore this message — your password will not change.\n\n$site");
            }
        }
        // Same answer whether or not the account exists (does not reveal who is registered).
        flash('success', 'If an account exists for that email, a reset link has been sent. Please check your inbox.');
        redirect(url('forgot-password.php'));
    }
}

$pageTitle = 'Forgot password';
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="auth-wrap">
    <div class="container">
        <div class="auth-card">
            <h1>Forgot password?</h1>
            <p class="sub">Enter your email and we will send you a link to choose a new password.</p>
            <?php if ($error): ?>
            <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($error) ?></div></div>
            <?php endif; ?>
            <form class="form-card" method="post" action="<?= e(url('forgot-password.php')) ?>" data-loading novalidate>
                <?= csrf_field() ?>
                <div class="form-group">
                    <label class="form-label" for="email">Email</label>
                    <div class="input-group">
                        <i class="fa-regular fa-envelope input-icon" aria-hidden="true"></i>
                        <input class="form-control" id="email" name="email" type="email" value="<?= e($email) ?>" autocomplete="username" maxlength="150" required autofocus>
                    </div>
                </div>
                <button class="btn btn-primary btn-block btn-lg" type="submit">Send reset link</button>
            </form>
            <p class="auth-foot"><a href="<?= e(url('login.php')) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to login</a></p>
        </div>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
