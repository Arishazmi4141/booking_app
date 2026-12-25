<?php
/**
 * Customer registration. Adults only: the date of birth is checked on the server (minimum_age(), never below 18),
 * and the customer must confirm 18+ and accept the Terms & Code of Conduct (both timestamps are stored).
 * Abuse protection: CSRF, honeypot field, max 3 accounts per browser session per hour.
 */
require_once __DIR__ . '/config/config.php';

const REGISTRATIONS_PER_SESSION_HOUR = 3;

if (is_customer_logged_in()) {
    redirect(url('dashboard.php'));
}

$minAge = minimum_age();
$errors = [];

if (is_post()) {
    verify_csrf();
    if (post('website') !== '') {                      // honeypot — bots only
        flash('success', 'Thank you. Please log in.');
        redirect(url('login.php'));
    }

    $v = [
        'full_name'     => preg_replace('/\s+/', ' ', post('full_name')),
        'email'         => strtolower(post('email')),
        'phone'         => post('phone'),
        'date_of_birth' => post('date_of_birth'),
    ];
    $password = post_raw('password');

    $recent = array_filter($_SESSION['registration_times'] ?? [], fn($t) => $t > time() - 3600);
    $_SESSION['registration_times'] = $recent;
    if (count($recent) >= REGISTRATIONS_PER_SESSION_HOUR) {
        $errors['form'] = 'Too many accounts were created from this browser. Please try again later.';
    }

    if (!$errors) {
        if (mb_strlen($v['full_name']) < 2 || mb_strlen($v['full_name']) > 120) { $errors['full_name'] = 'Enter your full name.'; }
        if (!valid_email($v['email']))                                         { $errors['email'] = 'Enter a valid email address.'; }
        if (!valid_phone($v['phone']))                                         { $errors['phone'] = 'Enter a valid phone number.'; }
        if (!valid_date($v['date_of_birth']) || $v['date_of_birth'] < '1900-01-01' || age_from_dob($v['date_of_birth']) === null) {
            $errors['date_of_birth'] = 'Enter your date of birth.';
        } elseif (!is_adult($v['date_of_birth'], $minAge)) {
            $errors['date_of_birth'] = "You must be $minAge or older to create an account.";
        }
        if (!valid_password($password)) {
            $errors['password'] = 'Use 8–72 characters with at least one letter and one number.';
        } elseif (!hash_equals($password, post_raw('password_confirm'))) {
            $errors['password_confirm'] = 'The two passwords do not match.';
        }
        if (post('age_confirm') !== '1') { $errors['age_confirm'] = "Please confirm that you are $minAge or older."; }
        if (post('terms') !== '1')       { $errors['terms'] = 'Please accept the Terms and the Code of Conduct.'; }
        if (!isset($errors['email']) && $db->getProductCount('SELECT COUNT(*) FROM customers WHERE email = ?', [$v['email']]) > 0) {
            $errors['email'] = 'An account with this email already exists. Log in or reset your password.';
        }
    }

    if (!$errors) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $id = (int) $db->insertData(
            'INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, status, age_confirmed_at, terms_accepted_at, last_login_at, last_login_ip)
             VALUES (?, ?, ?, ?, ?, \'active\', NOW(), NOW(), NOW(), ?)',
            [$v['full_name'], $v['email'], $v['phone'], $hash, $v['date_of_birth'], client_ip()]
        );
        if ($id > 0) {
            $_SESSION['registration_times'][] = time();
            login_customer_session(['id' => $id, 'full_name' => $v['full_name'], 'email' => $v['email'], 'password_hash' => $hash]);
            $site = setting('site_name', 'Booking App');
            send_mail($v['email'], "Welcome to $site",
                "Hello {$v['full_name']},\n\nYour account has been created. You can now browse verified companions and make bookings.\n\n"
                . "Please read our Safety & Code of Conduct: " . absolute_url('page.php?slug=safety') . "\n\n$site");
            flash('success', 'Welcome, ' . $v['full_name'] . '! Your account is ready.');
            redirect(intended_url('dashboard.php'));
        }
        $errors['form'] = 'Your account could not be created. Please try again.';
    }
}

$fv = fn($k) => $errors ? post($k) : '';
$maxDob = date('Y-m-d', strtotime("-$minAge years"));
$pageTitle = 'Create account';
$pageDescription = 'Create a free account to book verified companions. Adults only.';
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="auth-wrap">
    <div class="container">
        <div class="auth-card auth-card-wide">
            <h1>Create your account</h1>
            <p class="sub">Adults (<?= (int) $minAge ?>+) only. It takes a minute.</p>
            <?php if ($errors): ?>
            <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($errors['form'] ?? 'Please correct the highlighted fields.') ?></div></div>
            <?php endif; ?>
            <form class="form-card" method="post" action="<?= e(url('register.php')) ?>" data-loading novalidate>
                <?= csrf_field() ?>
                <div class="hp-field" aria-hidden="true"><label for="website">Leave this field empty</label><input id="website" name="website" type="text" tabindex="-1" autocomplete="off"></div>
                <div class="form-group">
                    <label class="form-label" for="full_name">Full name</label>
                    <input class="form-control<?= invalid_class($errors, 'full_name') ?>" id="full_name" name="full_name" value="<?= e($fv('full_name')) ?>" autocomplete="name" maxlength="120" required<?= field_aria($errors, 'full_name') ?>>
                    <?= field_error($errors, 'full_name') ?>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="email">Email</label>
                        <input class="form-control<?= invalid_class($errors, 'email') ?>" id="email" name="email" type="email" value="<?= e($fv('email')) ?>" autocomplete="email" maxlength="150" required<?= field_aria($errors, 'email') ?>>
                        <?= field_error($errors, 'email') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="phone">Mobile number</label>
                        <input class="form-control<?= invalid_class($errors, 'phone') ?>" id="phone" name="phone" type="tel" value="<?= e($fv('phone')) ?>" autocomplete="tel" maxlength="20" required<?= field_aria($errors, 'phone') ?>>
                        <?= field_error($errors, 'phone') ?>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="date_of_birth">Date of birth</label>
                    <input class="form-control<?= invalid_class($errors, 'date_of_birth') ?>" id="date_of_birth" name="date_of_birth" type="date" min="1900-01-01" max="<?= e($maxDob) ?>" value="<?= e($fv('date_of_birth')) ?>" autocomplete="bday" required<?= field_aria($errors, 'date_of_birth') ?>>
                    <div class="form-help">Used only to confirm you are <?= (int) $minAge ?> or older. It cannot be changed later.</div>
                    <?= field_error($errors, 'date_of_birth') ?>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="password">Password</label>
                        <div class="input-group">
                            <input class="form-control<?= invalid_class($errors, 'password') ?>" id="password" name="password" type="password" autocomplete="new-password" maxlength="72" required<?= field_aria($errors, 'password') ?>>
                            <button class="input-action" type="button" data-password-toggle aria-label="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button>
                        </div>
                        <div class="form-help">At least 8 characters, with a letter and a number.</div>
                        <?= field_error($errors, 'password') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="password_confirm">Confirm password</label>
                        <input class="form-control<?= invalid_class($errors, 'password_confirm') ?>" id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" maxlength="72" required<?= field_aria($errors, 'password_confirm') ?>>
                        <?= field_error($errors, 'password_confirm') ?>
                    </div>
                </div>
                <div class="form-group">
                    <label class="check"><input type="checkbox" name="age_confirm" value="1" <?= post('age_confirm') === '1' ? 'checked' : '' ?> required<?= field_aria($errors, 'age_confirm') ?>> <span>I confirm that I am <?= (int) $minAge ?> years of age or older.</span></label>
                    <?= field_error($errors, 'age_confirm') ?>
                </div>
                <div class="form-group">
                    <label class="check"><input type="checkbox" name="terms" value="1" <?= post('terms') === '1' ? 'checked' : '' ?> required<?= field_aria($errors, 'terms') ?>>
                        <span>I accept the <a href="<?= e(url('page.php?slug=terms')) ?>" target="_blank" rel="noopener">Terms</a>, the <a href="<?= e(url('page.php?slug=safety')) ?>" target="_blank" rel="noopener">Safety &amp; Code of Conduct</a> and the <a href="<?= e(url('page.php?slug=privacy')) ?>" target="_blank" rel="noopener">Privacy policy</a>. Services are lawful, consensual companionship between adults only.</span></label>
                    <?= field_error($errors, 'terms') ?>
                </div>
                <button class="btn btn-primary btn-block btn-lg" type="submit">Create account</button>
            </form>
            <p class="auth-foot">Already have an account? <a href="<?= e(url('login.php')) ?>">Log in</a></p>
        </div>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
