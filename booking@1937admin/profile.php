<?php
/** Logged-in admin's own profile: details, photo, password. Available to every admin. */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';

$admin = current_admin();
$errors = [];
$form = post('form');

if (is_post()) {
    verify_csrf();
    $hash = (string) $db->getValue('SELECT password_hash FROM admins WHERE id = ?', [$admin['id']]);

    if ($form === 'details') {
        $name  = post('name');
        $phone = post('phone');
        $email = strtolower(post('email'));

        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'Please enter your name (up to 100 characters).';
        }
        if ($phone !== '' && !valid_phone($phone)) {
            $errors['phone'] = 'Please enter a valid phone number.';
        }
        if (!valid_email($email) || mb_strlen($email) > 150) {
            $errors['email'] = 'Please enter a valid email address.';
        } elseif ($email !== $admin['email']) {
            if (!password_verify(post_raw('current_password'), $hash)) {
                $errors['current_password'] = 'Enter your current password to change your email.';
            } elseif ($db->getProductCount('SELECT COUNT(*) FROM admins WHERE email = ? AND id <> ?', [$email, $admin['id']]) > 0) {
                $errors['email'] = 'Another admin account already uses this email.';
            }
        }

        // Optional new photo
        $newPhoto = null;
        if (!$errors && !empty($_FILES['photo']['name'])) {
            $upload = upload_image($_FILES['photo'], 'admins', 600);
            if ($upload['success']) {
                $newPhoto = $upload['path'];
            } else {
                $errors['photo'] = $upload['error'];
            }
        }

        if (!$errors) {
            $db->updateData('UPDATE admins SET name = ?, phone = ?, email = ?' . ($newPhoto ? ', photo = ?' : '') . ' WHERE id = ?',
                array_merge([$name, $phone !== '' ? $phone : null, $email], $newPhoto ? [$newPhoto] : [], [$admin['id']]));
            if ($newPhoto && $admin['photo']) {
                delete_upload($admin['photo']);
            }
            log_activity('profile.update', 'admin', $admin['id'], $email !== $admin['email'] ? 'Email changed' : null);
            flash('success', 'Your profile has been updated.');
            redirect(admin_url('profile.php'));
        }
    } elseif ($form === 'remove_photo') {
        if ($admin['photo']) {
            $db->updateData('UPDATE admins SET photo = NULL WHERE id = ?', [$admin['id']]);
            delete_upload($admin['photo']);
            log_activity('profile.photo_remove', 'admin', $admin['id']);
        }
        flash('success', 'Photo removed.');
        redirect(admin_url('profile.php'));
    } elseif ($form === 'password') {
        $password = post_raw('password');
        if (!password_verify(post_raw('current_password_pw'), $hash)) {
            $errors['current_password_pw'] = 'Your current password is not correct.';
        }
        if (!valid_password($password)) {
            $errors['password'] = 'Use 8–72 characters with at least one letter and one number.';
        } elseif (!hash_equals($password, post_raw('password_confirm'))) {
            $errors['password_confirm'] = 'The two passwords do not match.';
        }
        if (!$errors) {
            $db->updateData('UPDATE admins SET password_hash = ?, must_change_password = 0 WHERE id = ?',
                [password_hash($password, PASSWORD_DEFAULT), $admin['id']]);
            invalidate_password_resets('admin', (int) $admin['id']);
            refresh_admin_session_after_password_change();   // other sessions of this account are logged out
            log_activity('auth.password_change', 'admin', $admin['id']);
            flash('success', 'Your password has been changed. Any other devices have been logged out.');
            redirect(admin_url('profile.php'));
        }
    }
}

// Values shown in the details form: what was just submitted (on error) or the saved values.
$values = ($form === 'details' && $errors)
    ? ['name' => post('name'), 'phone' => post('phone'), 'email' => post('email')]
    : ['name' => $admin['name'], 'phone' => (string) $admin['phone'], 'email' => $admin['email']];

$pageTitle = 'My profile';
$activeMenu = '';
$breadcrumbs = ['My profile' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>My profile</h1>
        <p><?= e($admin['role_name']) ?> · Last login <?= $admin['last_login_at'] ? e(format_datetime($admin['last_login_at'])) : '—' ?></p>
    </div>
</div>

<div class="detail-grid">
    <div class="card">
        <div class="card-header"><h2>Account details</h2></div>
        <form class="card-body" method="post" enctype="multipart/form-data" data-loading novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="details">
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="name">Full name <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'name') ?>" id="name" name="name" value="<?= e($values['name']) ?>" maxlength="100" required<?= field_aria($errors, 'name') ?>>
                    <?= field_error($errors, 'name') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="phone">Phone</label>
                    <input class="form-control<?= invalid_class($errors, 'phone') ?>" id="phone" name="phone" type="tel" value="<?= e($values['phone']) ?>" maxlength="20"<?= field_aria($errors, 'phone') ?>>
                    <?= field_error($errors, 'phone') ?>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="email">Email <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'email') ?>" id="email" name="email" type="email" value="<?= e($values['email']) ?>" maxlength="150" required autocomplete="username"<?= field_aria($errors, 'email') ?>>
                    <?= field_error($errors, 'email') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="current_password">Current password</label>
                    <input class="form-control<?= invalid_class($errors, 'current_password') ?>" id="current_password" name="current_password" type="password" maxlength="72" autocomplete="current-password"<?= field_aria($errors, 'current_password') ?>>
                    <div class="form-help">Only needed when you change your email.</div>
                    <?= field_error($errors, 'current_password') ?>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="photo">Photo</label>
                <input class="form-control<?= invalid_class($errors, 'photo') ?>" id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp"<?= field_aria($errors, 'photo') ?>>
                <div class="form-help">JPG, PNG or WEBP, up to 3 MB.</div>
                <?= field_error($errors, 'photo') ?>
            </div>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Save changes</button></div>
        </form>
    </div>

    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Photo</h2></div>
            <div class="card-body text-center">
                <img class="upload-preview" src="<?= e(upload_url($admin['photo'])) ?>" alt="Your profile photo">
                <?php if ($admin['photo']): ?>
                <form class="mt-3" method="post" data-confirm="Remove your photo?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="form" value="remove_photo">
                    <button class="btn btn-ghost btn-sm" type="submit"><i class="fa-regular fa-trash-can" aria-hidden="true"></i> Remove photo</button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2>Change password</h2></div>
            <form class="card-body" method="post" data-loading novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="form" value="password">
                <div class="form-group">
                    <label class="form-label" for="current_password_pw">Current password</label>
                    <input class="form-control<?= invalid_class($errors, 'current_password_pw') ?>" id="current_password_pw" name="current_password_pw" type="password" maxlength="72" required autocomplete="current-password"<?= field_aria($errors, 'current_password_pw') ?>>
                    <?= field_error($errors, 'current_password_pw') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="password">New password</label>
                    <div class="input-group">
                        <input class="form-control<?= invalid_class($errors, 'password') ?>" id="password" name="password" type="password" maxlength="72" required autocomplete="new-password"<?= field_aria($errors, 'password') ?>>
                        <button class="input-action" type="button" data-password-toggle aria-label="Show password"><i class="fa-regular fa-eye" aria-hidden="true"></i></button>
                    </div>
                    <?= field_error($errors, 'password') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="password_confirm">Confirm new password</label>
                    <input class="form-control<?= invalid_class($errors, 'password_confirm') ?>" id="password_confirm" name="password_confirm" type="password" maxlength="72" required autocomplete="new-password"<?= field_aria($errors, 'password_confirm') ?>>
                    <?= field_error($errors, 'password_confirm') ?>
                </div>
                <button class="btn btn-primary btn-block" type="submit">Update password</button>
            </form>
        </div>
    </div>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
