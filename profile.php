<?php
/**
 * Customer profile: name, phone, photo, email (needs the current password; the old address is told about the
 * change) and password change (other logged-in devices are signed out). Date of birth is read-only: it is the
 * basis of the 18+ check.
 */
require_once __DIR__ . '/config/config.php';
require_customer();

$cid = customer_id();
$me = $db->getData('SELECT * FROM customers WHERE id = ?', [$cid]);
$errors = [];
$form = post('form');

if (is_post()) {
    verify_csrf();

    if ($form === 'details') {
        $name  = preg_replace('/\s+/', ' ', post('full_name'));
        $phone = post('phone');
        $email = strtolower(post('email'));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['full_name'] = 'Enter your full name.';
        }
        if (!valid_phone($phone)) {
            $errors['phone'] = 'Enter a valid phone number.';
        }
        if (!valid_email($email)) {
            $errors['email'] = 'Enter a valid email address.';
        } elseif ($email !== $me['email']) {
            if (!password_verify(post_raw('current_password'), $me['password_hash'])) {
                $errors['current_password'] = 'Enter your current password to change your email.';
            } elseif ($db->getProductCount('SELECT COUNT(*) FROM customers WHERE email = ? AND id <> ?', [$email, $cid]) > 0) {
                $errors['email'] = 'Another account already uses this email.';
            }
        }
        $newPhoto = null;
        if (!$errors && !empty($_FILES['photo']['name'])) {
            $up = upload_image($_FILES['photo'], 'customers', 600);
            $up['success'] ? $newPhoto = $up['path'] : $errors['photo'] = $up['error'];
        }
        if (!$errors) {
            $ok = $db->updateData('UPDATE customers SET full_name = ?, phone = ?, email = ?' . ($newPhoto ? ', photo = ?' : '') . ' WHERE id = ?',
                array_merge([$name, $phone, $email], $newPhoto ? [$newPhoto] : [], [$cid]));
            if ($ok) {
                if ($newPhoto && $me['photo']) {
                    delete_upload($me['photo']);
                }
                if ($email !== $me['email']) {
                    $site = setting('site_name', 'Booking App');
                    send_mail($me['email'], "$site: your email address was changed",
                        "Hello {$me['full_name']},\n\nThe email address of your account was changed to $email.\n"
                        . "If you did not do this, please contact us immediately.\n\n$site");
                    invalidate_password_resets('customer', $cid);   // old reset links go to the old address
                }
                refresh_customer_session(['id' => $cid, 'full_name' => $name, 'email' => $email, 'password_hash' => $me['password_hash']]);
                flash('success', 'Your profile has been updated.');
                redirect(url('profile.php'));
            }
            if ($newPhoto) {
                delete_upload($newPhoto);
            }
            $errors['form'] = 'Your profile could not be saved. Please try again.';
        }
    } elseif ($form === 'remove_photo') {
        if ($me['photo'] && $db->updateData('UPDATE customers SET photo = NULL WHERE id = ?', [$cid])) {
            delete_upload($me['photo']);
        }
        flash('success', 'Photo removed.');
        redirect(url('profile.php'));
    } elseif ($form === 'password') {
        $password = post_raw('password');
        if (!password_verify(post_raw('current_password_pw'), $me['password_hash'])) {
            $errors['current_password_pw'] = 'Your current password is not correct.';
        }
        if (!valid_password($password)) {
            $errors['password'] = 'Use 8–72 characters with at least one letter and one number.';
        } elseif (!hash_equals($password, post_raw('password_confirm'))) {
            $errors['password_confirm'] = 'The two passwords do not match.';
        }
        if (!$errors) {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if ($db->updateData('UPDATE customers SET password_hash = ? WHERE id = ?', [$hash, $cid])) {
                invalidate_password_resets('customer', $cid);
                session_regenerate_id(true);
                // This device stays logged in; every other session no longer matches the fingerprint.
                refresh_customer_session(['id' => $cid, 'full_name' => $me['full_name'], 'email' => $me['email'], 'password_hash' => $hash]);
                flash('success', 'Your password has been changed. Other devices have been logged out.');
                redirect(url('profile.php'));
            }
            $errors['form'] = 'Your password could not be changed. Please try again.';
        }
    }
}

$values = ($form === 'details' && $errors)
    ? ['full_name' => post('full_name'), 'phone' => post('phone'), 'email' => post('email')]
    : ['full_name' => $me['full_name'], 'phone' => $me['phone'], 'email' => $me['email']];
$err = fn($f) => $form === $f ? $errors : [];

$pageTitle = 'Profile';
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container">
        <h1>Profile</h1>
        <p>Your details are private and only used for your bookings.</p>
    </div>
</section>

<section class="section-sm pt-0">
    <div class="container">
        <?php include __DIR__ . '/include/account-nav.php'; ?>
        <?php if (!empty($errors['form'])): ?>
        <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($errors['form']) ?></div></div>
        <?php endif; ?>

        <div class="layout-sidebar">
            <div class="card">
                <div class="card-header"><h2 class="h4">Personal details</h2></div>
                <div class="card-body">
                    <div class="account-photo mb-5">
                        <?php if ($me['photo']): ?>
                        <img class="avatar avatar-lg" src="<?= e(upload_url($me['photo'])) ?>" alt="Your photo">
                        <?php else: ?>
                        <span class="avatar avatar-lg" aria-hidden="true"><?= e(initials($me['full_name'])) ?></span>
                        <?php endif; ?>
                        <div>
                            <strong><?= e($me['full_name']) ?></strong>
                            <div class="text-sm text-muted">Member since <?= e(format_date($me['created_at'])) ?></div>
                            <?php if ($me['photo']): ?>
                            <form method="post" action="<?= e(url('profile.php')) ?>" class="mt-2">
                                <?= csrf_field() ?><input type="hidden" name="form" value="remove_photo">
                                <button class="btn btn-sm btn-ghost" type="submit"><i class="fa-regular fa-trash-can" aria-hidden="true"></i> Remove photo</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>

                    <form method="post" action="<?= e(url('profile.php')) ?>" enctype="multipart/form-data" data-loading novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="form" value="details">
                        <div class="form-group">
                            <label class="form-label" for="full_name">Full name</label>
                            <input class="form-control<?= invalid_class($err('details'), 'full_name') ?>" id="full_name" name="full_name" value="<?= e($values['full_name']) ?>" autocomplete="name" maxlength="120" required<?= field_aria($err('details'), 'full_name') ?>>
                            <?= field_error($err('details'), 'full_name') ?>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label" for="phone">Mobile number</label>
                                <input class="form-control<?= invalid_class($err('details'), 'phone') ?>" id="phone" name="phone" type="tel" value="<?= e($values['phone']) ?>" autocomplete="tel" maxlength="20" required<?= field_aria($err('details'), 'phone') ?>>
                                <?= field_error($err('details'), 'phone') ?>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="dob">Date of birth</label>
                                <input class="form-control" id="dob" type="text" value="<?= e(format_date($me['date_of_birth'])) ?>" readonly aria-describedby="dob-help">
                                <div class="form-help" id="dob-help">Cannot be changed. Contact us if it is wrong.</div>
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="email">Email</label>
                            <input class="form-control<?= invalid_class($err('details'), 'email') ?>" id="email" name="email" type="email" value="<?= e($values['email']) ?>" autocomplete="email" maxlength="150" required<?= field_aria($err('details'), 'email') ?>>
                            <?= field_error($err('details'), 'email') ?>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="current_password">Current password <span class="text-muted text-sm">(only needed to change your email)</span></label>
                            <input class="form-control<?= invalid_class($err('details'), 'current_password') ?>" id="current_password" name="current_password" type="password" autocomplete="current-password" maxlength="72"<?= field_aria($err('details'), 'current_password') ?>>
                            <?= field_error($err('details'), 'current_password') ?>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="photo">Profile photo</label>
                            <input class="form-control<?= invalid_class($err('details'), 'photo') ?>" id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp"<?= field_aria($err('details'), 'photo') ?>>
                            <div class="form-help">Optional. JPG, PNG or WEBP up to 3 MB.</div>
                            <?= field_error($err('details'), 'photo') ?>
                        </div>
                        <div class="form-actions">
                            <button class="btn btn-primary" type="submit">Save details</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h2 class="h4">Change password</h2></div>
                <form class="card-body" method="post" action="<?= e(url('profile.php')) ?>" data-loading novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="form" value="password">
                    <div class="form-group">
                        <label class="form-label" for="current_password_pw">Current password</label>
                        <input class="form-control<?= invalid_class($err('password'), 'current_password_pw') ?>" id="current_password_pw" name="current_password_pw" type="password" autocomplete="current-password" maxlength="72" required<?= field_aria($err('password'), 'current_password_pw') ?>>
                        <?= field_error($err('password'), 'current_password_pw') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="password">New password</label>
                        <div class="input-group">
                            <input class="form-control<?= invalid_class($err('password'), 'password') ?>" id="password" name="password" type="password" autocomplete="new-password" maxlength="72" required<?= field_aria($err('password'), 'password') ?>>
                            <button class="input-action" type="button" data-password-toggle aria-label="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button>
                        </div>
                        <?= field_error($err('password'), 'password') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="password_confirm">Confirm new password</label>
                        <input class="form-control<?= invalid_class($err('password'), 'password_confirm') ?>" id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" maxlength="72" required<?= field_aria($err('password'), 'password_confirm') ?>>
                        <?= field_error($err('password'), 'password_confirm') ?>
                    </div>
                    <p class="form-help">Changing your password logs you out on all other devices.</p>
                    <button class="btn btn-primary btn-block" type="submit">Change password</button>
                </form>
            </div>
        </div>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
