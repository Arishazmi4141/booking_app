<?php
/**
 * Site settings (table `settings`), in three tabs: general, booking rules, email — plus a read-only
 * "System check" tab (go-live checklist from system_checks(), Phase 12).
 * Homepage texts are edited on homepage.php (Phase 11).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('settings');

$tabs = ['general' => 'General', 'booking' => 'Booking rules', 'email' => 'Email & messages', 'system' => 'System check'];
$tab = array_key_exists(get('tab'), $tabs) ? get('tab') : 'general';
$errors = [];

/** Integer from POST within [min, max], or null if invalid. */
function post_int_between($key, $min, $max)
{
    $v = post($key);
    if (!preg_match('/^\d{1,6}$/', $v)) {
        return null;
    }
    $v = (int) $v;
    return ($v >= $min && $v <= $max) ? $v : null;
}

if (is_post()) {
    verify_csrf();
    $form = post('form');

    if ($form === 'general') {
        $tab = 'general';
        $v = [
            'site_name'        => post('site_name'),
            'site_tagline'     => post('site_tagline'),
            'site_email'       => strtolower(post('site_email')),
            'site_phone'       => post('site_phone'),
            'site_address'     => post('site_address'),
            'currency_code'    => strtoupper(post('currency_code')),
            'currency_symbol'  => post('currency_symbol'),
            'maintenance_mode' => post('maintenance_mode') === '1' ? '1' : '0',
        ];
        if ($v['site_name'] === '' || mb_strlen($v['site_name']) > 80)         { $errors['site_name'] = 'Enter a site name (up to 80 characters).'; }
        if (mb_strlen($v['site_tagline']) > 150)                                { $errors['site_tagline'] = 'Keep the tagline under 150 characters.'; }
        if (!valid_email($v['site_email']))                                     { $errors['site_email'] = 'Enter a valid email address.'; }
        if ($v['site_phone'] !== '' && !valid_phone($v['site_phone']))          { $errors['site_phone'] = 'Enter a valid phone number.'; }
        if (mb_strlen($v['site_address']) > 255)                                { $errors['site_address'] = 'Keep the address under 255 characters.'; }
        if (!preg_match('/^[A-Z]{3}$/', $v['currency_code']))                   { $errors['currency_code'] = 'Use a 3-letter ISO code, e.g. INR.'; }
        if ($v['currency_symbol'] === '' || mb_strlen($v['currency_symbol']) > 5) { $errors['currency_symbol'] = 'Enter a symbol (1–5 characters).'; }

        // Logo: new upload replaces the old file; "remove" clears it. Processed only when everything else is valid,
        // so a failed save never leaves an orphan file behind.
        $oldLogo = (string) setting('site_logo', '');
        if (!$errors && !empty($_FILES['site_logo']['name'])) {
            $upload = upload_image($_FILES['site_logo'], 'site', 400);
            if ($upload['success']) {
                $v['site_logo'] = $upload['path'];
            } else {
                $errors['site_logo'] = $upload['error'];
            }
        } elseif (post('remove_logo') === '1') {
            $v['site_logo'] = '';
        }
        if (!$errors && array_key_exists('site_logo', $v) && $oldLogo !== '') {
            delete_upload($oldLogo);
        }
    } elseif ($form === 'booking') {
        $tab = 'booking';
        $v = [
            'slot_interval_min'         => in_array(post('slot_interval_min'), ['15', '30', '45', '60'], true) ? (int) post('slot_interval_min') : null,
            'booking_buffer_min'        => post_int_between('booking_buffer_min', 0, 120),
            'min_lead_time_hours'       => post_int_between('min_lead_time_hours', 0, 168),
            'booking_window_days'       => post_int_between('booking_window_days', 1, 180),
            'cancellation_cutoff_hours' => post_int_between('cancellation_cutoff_hours', 0, 168),
            'min_age'                   => post_int_between('min_age', 18, 99),
            'auto_confirm_bookings'     => post('auto_confirm_bookings') === '1' ? 1 : 0,
        ];
        $messages = [
            'slot_interval_min' => 'Choose 15, 30, 45 or 60 minutes.', 'booking_buffer_min' => 'Enter 0–120 minutes.',
            'min_lead_time_hours' => 'Enter 0–168 hours.', 'booking_window_days' => 'Enter 1–180 days.',
            'cancellation_cutoff_hours' => 'Enter 0–168 hours.', 'min_age' => 'Must be 18 or higher.',
        ];
        foreach ($messages as $key => $msg) {
            if ($v[$key] === null) {
                $errors[$key] = $msg;
            }
        }
    } elseif ($form === 'email') {
        $tab = 'email';
        // Only the sender details are stored here. Delivery (email + WhatsApp) is the owner's third-party
        // integration, added in the final phase; until then messages are written to logs/mail.log.
        $v = [
            'mail_from_name'  => post('mail_from_name'),
            'mail_from_email' => strtolower(post('mail_from_email')),
        ];
        if ($v['mail_from_name'] === '' || mb_strlen($v['mail_from_name']) > 100) { $errors['mail_from_name'] = 'Enter a sender name (up to 100 characters).'; }
        if (!valid_email($v['mail_from_email']))                                { $errors['mail_from_email'] = 'Enter a valid email address.'; }
    } elseif ($form === 'test_email') {
        $me = current_admin();
        $ok = send_mail($me['email'], setting('site_name', 'Booking App') . ': test email',
            "This is a test message from the admin settings page.\n\nCreated " . date('d M Y, h:i A') . '.');
        log_activity('settings.test_email', null, null, $ok ? 'logged' : 'failed');
        if ($ok) {
            flash('info', 'Test message written to logs/mail.log (real delivery is connected in the final phase).');
        } else {
            flash('error', 'The test message could not be written. Check that the logs/ folder is writable.');
        }
        redirect(admin_url('settings.php?tab=email'));
    } else {
        redirect(admin_url('settings.php'));
    }

    if (!$errors) {
        save_settings($v, $tab);
        $logged = array_keys($v);
        log_activity('settings.update', 'settings', null, ucfirst($tab) . ': ' . implode(', ', $logged));
        flash('success', $tabs[$tab] . ' settings saved.');
        redirect(admin_url('settings.php?tab=' . $tab));
    }
}

/** Value for a field: the submitted value after a failed save, otherwise the stored setting. */
function setting_value($key, $default = '')
{
    global $errors;
    if ($errors && isset($_POST[$key])) {
        return post($key);
    }
    return (string) setting($key, $default);
}

$pageTitle = 'Settings';
$breadcrumbs = ['Administration' => null, 'Settings' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Settings</h1>
        <p>Site details, booking rules, email delivery and the go-live system check.</p>
    </div>
</div>

<nav class="settings-nav" aria-label="Settings sections">
    <?php foreach ($tabs as $key => $label): ?>
    <a class="btn btn-sm <?= $tab === $key ? 'btn-primary' : '' ?>" href="<?= e(admin_url('settings.php?tab=' . $key)) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($errors): ?>
<div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body">Please correct the highlighted fields. Nothing was saved.</div></div>
<?php endif; ?>

<?php if ($tab === 'general'): ?>
<form class="card" method="post" action="<?= e(admin_url('settings.php?tab=general')) ?>" enctype="multipart/form-data" data-loading novalidate>
    <div class="card-header"><h2>General</h2></div>
    <div class="card-body">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="general">
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="site_name">Site name <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'site_name') ?>" id="site_name" name="site_name" value="<?= e(setting_value('site_name')) ?>" maxlength="80" required<?= field_aria($errors, 'site_name') ?>>
                <?= field_error($errors, 'site_name') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="site_tagline">Tagline</label>
                <input class="form-control<?= invalid_class($errors, 'site_tagline') ?>" id="site_tagline" name="site_tagline" value="<?= e(setting_value('site_tagline')) ?>" maxlength="150"<?= field_aria($errors, 'site_tagline') ?>>
                <?= field_error($errors, 'site_tagline') ?>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="site_email">Contact email <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'site_email') ?>" id="site_email" name="site_email" type="email" value="<?= e(setting_value('site_email')) ?>" maxlength="150" required<?= field_aria($errors, 'site_email') ?>>
                <?= field_error($errors, 'site_email') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="site_phone">Contact phone</label>
                <input class="form-control<?= invalid_class($errors, 'site_phone') ?>" id="site_phone" name="site_phone" type="tel" value="<?= e(setting_value('site_phone')) ?>" maxlength="20"<?= field_aria($errors, 'site_phone') ?>>
                <?= field_error($errors, 'site_phone') ?>
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="site_address">Address</label>
            <input class="form-control<?= invalid_class($errors, 'site_address') ?>" id="site_address" name="site_address" value="<?= e(setting_value('site_address')) ?>" maxlength="255"<?= field_aria($errors, 'site_address') ?>>
            <?= field_error($errors, 'site_address') ?>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="currency_code">Currency code <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'currency_code') ?>" id="currency_code" name="currency_code" value="<?= e(setting_value('currency_code', 'INR')) ?>" maxlength="3" required<?= field_aria($errors, 'currency_code') ?>>
                <?= field_error($errors, 'currency_code') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="currency_symbol">Currency symbol <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'currency_symbol') ?>" id="currency_symbol" name="currency_symbol" value="<?= e(setting_value('currency_symbol', '₹')) ?>" maxlength="5" required<?= field_aria($errors, 'currency_symbol') ?>>
                <?= field_error($errors, 'currency_symbol') ?>
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="site_logo">Logo</label>
            <div class="d-flex flex-wrap gap-4 items-center">
                <?php if (setting('site_logo', '') !== ''): ?>
                <img class="logo-preview" src="<?= e(upload_url(setting('site_logo'))) ?>" alt="Current logo">
                <?php endif; ?>
                <div class="flex-1">
                    <input class="form-control<?= invalid_class($errors, 'site_logo') ?>" id="site_logo" name="site_logo" type="file" accept="image/jpeg,image/png,image/webp"<?= field_aria($errors, 'site_logo') ?>>
                    <div class="form-help">Square image works best (shown at 36×36 px). JPG, PNG or WEBP up to 3 MB; transparency is kept. Without a logo the first letter of the site name is shown.</div>
                    <?= field_error($errors, 'site_logo') ?>
                    <?php if (setting('site_logo', '') !== ''): ?>
                    <label class="check mt-2"><input type="checkbox" name="remove_logo" value="1"> Remove the logo</label>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="form-group">
            <label class="switch"><input type="checkbox" name="maintenance_mode" value="1" <?= setting_value('maintenance_mode') === '1' ? 'checked' : '' ?>><span class="track"></span> Maintenance mode</label>
            <div class="form-help">The public website shows a “we’ll be right back” page. The admin panel keeps working, and logged-in admins can still view the site.</div>
        </div>
    </div>
    <div class="card-footer"><span></span><button class="btn btn-primary" type="submit">Save general settings</button></div>
</form>

<?php elseif ($tab === 'booking'): ?>
<form class="card" method="post" action="<?= e(admin_url('settings.php?tab=booking')) ?>" data-loading novalidate>
    <div class="card-header"><h2>Booking rules</h2></div>
    <div class="card-body">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="booking">
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="slot_interval_min">Slot interval</label>
                <select class="form-select<?= invalid_class($errors, 'slot_interval_min') ?>" id="slot_interval_min" name="slot_interval_min"<?= field_aria($errors, 'slot_interval_min') ?>>
                    <?php foreach ([15, 30, 45, 60] as $m): ?>
                    <option value="<?= (int) $m ?>" <?= setting_value('slot_interval_min', '30') === (string) $m ? 'selected' : '' ?>>Every <?= (int) $m ?> minutes</option>
                    <?php endforeach; ?>
                </select>
                <div class="form-help">How often a new start time is offered.</div>
                <?= field_error($errors, 'slot_interval_min') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="booking_buffer_min">Buffer between bookings (minutes)</label>
                <input class="form-control<?= invalid_class($errors, 'booking_buffer_min') ?>" id="booking_buffer_min" name="booking_buffer_min" type="number" min="0" max="120" value="<?= e(setting_value('booking_buffer_min', '15')) ?>"<?= field_aria($errors, 'booking_buffer_min') ?>>
                <div class="form-help">Free time kept before and after each booking (travel, rest).</div>
                <?= field_error($errors, 'booking_buffer_min') ?>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="min_lead_time_hours">Minimum notice (hours)</label>
                <input class="form-control<?= invalid_class($errors, 'min_lead_time_hours') ?>" id="min_lead_time_hours" name="min_lead_time_hours" type="number" min="0" max="168" value="<?= e(setting_value('min_lead_time_hours', '2')) ?>"<?= field_aria($errors, 'min_lead_time_hours') ?>>
                <div class="form-help">Earliest a booking can start, counted from now.</div>
                <?= field_error($errors, 'min_lead_time_hours') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="booking_window_days">Booking window (days)</label>
                <input class="form-control<?= invalid_class($errors, 'booking_window_days') ?>" id="booking_window_days" name="booking_window_days" type="number" min="1" max="180" value="<?= e(setting_value('booking_window_days', '30')) ?>"<?= field_aria($errors, 'booking_window_days') ?>>
                <div class="form-help">How far ahead customers can book.</div>
                <?= field_error($errors, 'booking_window_days') ?>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="cancellation_cutoff_hours">Customer cancellation cut-off (hours)</label>
                <input class="form-control<?= invalid_class($errors, 'cancellation_cutoff_hours') ?>" id="cancellation_cutoff_hours" name="cancellation_cutoff_hours" type="number" min="0" max="168" value="<?= e(setting_value('cancellation_cutoff_hours', '6')) ?>"<?= field_aria($errors, 'cancellation_cutoff_hours') ?>>
                <div class="form-help">Customers can cancel online until this many hours before the start.</div>
                <?= field_error($errors, 'cancellation_cutoff_hours') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="min_age">Minimum age</label>
                <input class="form-control<?= invalid_class($errors, 'min_age') ?>" id="min_age" name="min_age" type="number" min="18" max="99" value="<?= e(setting_value('min_age', '18')) ?>"<?= field_aria($errors, 'min_age') ?>>
                <div class="form-help">Applies to customers and providers. Can never be lower than 18.</div>
                <?= field_error($errors, 'min_age') ?>
            </div>
        </div>
        <div class="form-group">
            <label class="switch"><input type="checkbox" name="auto_confirm_bookings" value="1" <?= setting_value('auto_confirm_bookings') === '1' ? 'checked' : '' ?>><span class="track"></span> Confirm new bookings automatically</label>
            <div class="form-help">When off, new bookings stay “pending” until an admin confirms them.</div>
        </div>
    </div>
    <div class="card-footer"><span></span><button class="btn btn-primary" type="submit">Save booking rules</button></div>
</form>

<?php elseif ($tab === 'email'): ?>
<div class="alert alert-info" role="status"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>
    <div class="alert-body"><strong>Email &amp; WhatsApp delivery is connected in the final phase.</strong> Real sending will use your third-party integration. Until then every message (password resets, booking updates, test messages) is written to <code>logs/mail.log</code> on the server.</div></div>
<form class="card" method="post" action="<?= e(admin_url('settings.php?tab=email')) ?>" data-loading novalidate>
    <div class="card-header"><h2>Sender details</h2></div>
    <div class="card-body">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="email">
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="mail_from_name">Sender name <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'mail_from_name') ?>" id="mail_from_name" name="mail_from_name" value="<?= e(setting_value('mail_from_name')) ?>" maxlength="100" required<?= field_aria($errors, 'mail_from_name') ?>>
                <?= field_error($errors, 'mail_from_name') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="mail_from_email">Sender email <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'mail_from_email') ?>" id="mail_from_email" name="mail_from_email" type="email" value="<?= e(setting_value('mail_from_email')) ?>" maxlength="150" required<?= field_aria($errors, 'mail_from_email') ?>>
                <?= field_error($errors, 'mail_from_email') ?>
            </div>
        </div>
    </div>
    <div class="card-footer"><span></span><button class="btn btn-primary" type="submit">Save sender details</button></div>
</form>

<form class="card mt-4" method="post" action="<?= e(admin_url('settings.php?tab=email')) ?>" data-loading>
    <div class="card-body d-flex flex-wrap gap-3 items-center">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="test_email">
        <div class="flex-1"><strong>Create a test message</strong><br><small class="text-muted">Addressed to <?= e(current_admin()['email']) ?> and written to logs/mail.log.</small></div>
        <button class="btn" type="submit"><i class="fa-regular fa-paper-plane" aria-hidden="true"></i> Create test message</button>
    </div>
</form>
<?php elseif ($tab === 'system'):
    $checks = system_checks();
    $failing = count(array_filter($checks, fn($c) => $c['status'] === 'fail'));
    $warning = count(array_filter($checks, fn($c) => $c['status'] === 'warn'));
    $icons = ['ok' => 'fa-circle-check', 'warn' => 'fa-triangle-exclamation', 'fail' => 'fa-circle-xmark'];
    $words = ['ok' => 'OK', 'warn' => 'Review', 'fail' => 'Fix before launch'];
?>
<div class="alert <?= $failing ? 'alert-error' : ($warning ? 'alert-warning' : 'alert-success') ?>">
    <i class="fa-solid <?= $failing ? 'fa-circle-xmark' : ($warning ? 'fa-triangle-exclamation' : 'fa-circle-check') ?>" aria-hidden="true"></i>
    <div class="alert-body"><strong><?= $failing ? "$failing item" . ($failing === 1 ? '' : 's') . ' must be fixed before going live' : ($warning ? 'Ready, with items to review' : 'Ready to go live') ?></strong>
        Read-only: nothing here changes the site. <?= APP_ENV === 'development' ? 'On this development computer most “fix” items are expected.' : '' ?></div>
</div>
<div class="card">
    <ul class="list-plain system-checks">
        <?php foreach ($checks as $c): ?>
        <li class="list-row check-<?= e($c['status']) ?>">
            <span class="check-icon"><i class="fa-solid <?= e($icons[$c['status']]) ?>" aria-hidden="true"></i></span>
            <span class="grow"><strong><?= e($c['label']) ?></strong>
                <small><?= e($c['detail']) ?></small>
                <?php if ($c['status'] !== 'ok' && $c['fix'] !== ''): ?><small class="check-fix"><?= e($c['fix']) ?></small><?php endif; ?></span>
            <span class="badge badge-<?= $c['status'] === 'ok' ? 'success' : ($c['status'] === 'warn' ? 'warning' : 'danger') ?>"><?= e($words[$c['status']]) ?></span>
        </li>
        <?php endforeach; ?>
    </ul>
</div>
<p class="text-sm text-muted mt-4">Folder protection, security headers and backups are covered in the deployment checklist (docs/DEPLOYMENT.md) and by the automated security tests.</p>
<?php endif; ?>
<?php include __DIR__ . '/include/footer.php'; ?>
