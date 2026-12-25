<?php
/** Customer login (rate-limited: 5 failures per email / 20 per IP in 15 minutes). Returns to the page that was requested. */
require_once __DIR__ . '/config/config.php';

if (is_customer_logged_in()) {
    redirect(intended_url('dashboard.php'));
}

$email = '';
$error = '';

if (is_post()) {
    verify_csrf();
    $email = strtolower(post('email'));
    $password = post_raw('password');

    if ($email === '' || $password === '') {
        $error = 'Please enter your email and password.';
    } elseif (login_is_locked('customer', $email)) {
        $error = login_locked_message();
    } else {
        $row = $db->getData('SELECT id, full_name, email, password_hash, status FROM customers WHERE email = ?', [$email]);
        if (password_check($password, $row['password_hash'] ?? null)) {
            if ($row['status'] !== 'active') {
                record_login_attempt('customer', $email, false);
                $error = 'This account has been blocked. Please contact us if you think this is a mistake.';
            } else {
                record_login_attempt('customer', $email, true);
                if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
                    $row['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                    $db->updateData('UPDATE customers SET password_hash = ? WHERE id = ?', [$row['password_hash'], $row['id']]);
                }
                $db->updateData('UPDATE customers SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?', [client_ip(), $row['id']]);
                login_customer_session($row);
                redirect(intended_url('dashboard.php'));
            }
        } else {
            record_login_attempt('customer', $email, false);
            $error = 'Incorrect email or password.';
        }
    }
}

$pageTitle = 'Log in';
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="auth-wrap">
    <div class="container">
        <div class="auth-card">
            <h1>Welcome back</h1>
            <p class="sub">Log in to book and manage your bookings.</p>
            <?php if ($error): ?>
            <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($error) ?></div></div>
            <?php endif; ?>
            <form class="form-card" method="post" action="<?= e(url('login.php')) ?>" data-loading novalidate>
                <?= csrf_field() ?>
                <div class="form-group">
                    <label class="form-label" for="email">Email</label>
                    <div class="input-group">
                        <i class="fa-regular fa-envelope input-icon" aria-hidden="true"></i>
                        <input class="form-control" id="email" name="email" type="email" value="<?= e($email) ?>" autocomplete="username" maxlength="150" required autofocus>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="password">Password</label>
                    <div class="input-group">
                        <i class="fa-solid fa-lock input-icon" aria-hidden="true"></i>
                        <input class="form-control" id="password" name="password" type="password" autocomplete="current-password" maxlength="72" required>
                        <button class="input-action" type="button" data-password-toggle aria-label="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button>
                    </div>
                </div>
                <div class="form-group text-right">
                    <a class="text-sm" href="<?= e(url('forgot-password.php')) ?>">Forgot password?</a>
                </div>
                <button class="btn btn-primary btn-block btn-lg" type="submit">Log in</button>
            </form>
            <p class="auth-foot">New here? <a href="<?= e(url('register.php')) ?>">Create an account</a></p>
        </div>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
