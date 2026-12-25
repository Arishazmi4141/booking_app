<?php
/**
 * Admin-only helpers: session, permissions, activity log.
 * Loaded by include/auth.php (protected pages) and directly by the login/forgot/reset pages.
 *
 * Session: $_SESSION['admin'] = ['id' => int, 'last_activity' => unix time]
 * The admin row (status, role, permissions) is re-read from the database on every request,
 * so deactivating an admin or removing a permission takes effect immediately.
 */

/** Permission modules: key => label. A role gets access to a module by a row in role_permissions. */
const ADMIN_MODULES = [
    'dashboard'     => 'Dashboard',
    'providers'     => 'Providers',
    'catalog'       => 'Categories & services',
    'customers'     => 'Customers',
    'bookings'      => 'Bookings & calendar',
    'locations'     => 'Company locations',
    'payments'      => 'Payments',
    'reports'       => 'Reports',
    'notifications' => 'Notifications',
    'safety'        => 'Safety reports',
    'content'       => 'Website content',
    'staff'         => 'Staff & roles',
    'settings'      => 'Settings',
];

const ADMIN_IDLE_MINUTES = 30;
const ADMIN_MAX_SESSION_HOURS = 12;   // absolute limit: log in again at least twice a day

/** Load an admin with role name, super flag and permission list. Null if not found. */
function load_admin($adminId)
{
    global $db;
    $admin = $db->getData(
        'SELECT a.*, r.name AS role_name, r.is_super
           FROM admins a JOIN roles r ON r.id = a.role_id
          WHERE a.id = ?',
        [(int) $adminId]
    );
    if (!$admin) {
        return null;
    }
    $rows = $db->getAllData('SELECT module FROM role_permissions WHERE role_id = ?', [$admin['role_id']]) ?: [];
    $admin['permissions'] = array_column($rows, 'module');
    $admin['is_super'] = (int) $admin['is_super'] === 1;
    $admin['pw_fingerprint'] = password_fingerprint((string) $admin['password_hash']);   // never the hash itself
    unset($admin['password_hash']);
    return $admin;
}

/** The logged-in admin (fresh from the DB, cached per request) or null. */
function current_admin($reload = false)
{
    static $cache = null;
    $id = (int) ($_SESSION['admin']['id'] ?? 0);
    if ($id <= 0) {
        return null;
    }
    if ($reload || $cache === null || (int) $cache['id'] !== $id) {
        $cache = load_admin($id);
    }
    return $cache;
}

function admin_id()
{
    return (int) ($_SESSION['admin']['id'] ?? 0);
}

/** True if the logged-in admin may use the module (super admins may use everything). */
function admin_can($module)
{
    $admin = current_admin();
    if (!$admin) {
        return false;
    }
    return $admin['is_super'] || in_array($module, $admin['permissions'], true);
}

/** First page this admin may open (used after login and on the 403 page). */
function admin_home_url()
{
    $pages = [
        'dashboard' => 'dashboard.php', 'bookings' => 'bookings.php', 'providers' => 'providers.php',
        'customers' => 'customers.php', 'catalog' => 'categories.php', 'locations' => 'locations.php',
        'payments' => 'payments.php', 'reports' => 'reports.php', 'notifications' => 'notifications.php',
        'safety' => 'safety-reports.php', 'content' => 'pages.php', 'staff' => 'staff.php', 'settings' => 'settings.php',
    ];
    foreach ($pages as $module => $page) {
        if (admin_can($module)) {
            return admin_url($page);
        }
    }
    return admin_url('profile.php');
}

/** Start the admin session after a successful login. */
function login_admin_session(array $admin)
{
    global $db;
    session_regenerate_id(true);
    $hash = (string) $db->getValue('SELECT password_hash FROM admins WHERE id = ?', [(int) $admin['id']]);
    $_SESSION['admin'] = ['id' => (int) $admin['id'], 'last_activity' => time(), 'started' => time(), 'pw' => password_fingerprint($hash)];
    unset($_SESSION['csrf_token']);
    $db->updateData('UPDATE admins SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?', [client_ip(), $admin['id']]);
    purge_old_security_rows();
}

/**
 * After the logged-in admin changed their own password: keep THIS session (new id, new fingerprint).
 * Every other session of the account no longer matches the fingerprint and is logged out on its next request.
 */
function refresh_admin_session_after_password_change()
{
    global $db;
    session_regenerate_id(true);
    $hash = (string) $db->getValue('SELECT password_hash FROM admins WHERE id = ?', [admin_id()]);
    $_SESSION['admin']['pw'] = password_fingerprint($hash);
}

/** End the admin session (a customer session in the same browser is kept). */
function logout_admin()
{
    unset($_SESSION['admin'], $_SESSION['admin_intended']);
    session_regenerate_id(true);
    unset($_SESSION['csrf_token']);
}

/**
 * Protect an admin page or admin AJAX file: logged in, active, not idle for too long,
 * and password changed if the account was created with a temporary password.
 */
function require_admin()
{
    $reason = null;
    if (admin_id() <= 0) {
        $reason = 'Please log in to continue.';
    } elseif (time() - (int) ($_SESSION['admin']['last_activity'] ?? 0) > ADMIN_IDLE_MINUTES * 60) {
        $reason = 'You were logged out after ' . ADMIN_IDLE_MINUTES . ' minutes of inactivity. Please log in again.';
    } elseif (time() - (int) ($_SESSION['admin']['started'] ?? 0) > ADMIN_MAX_SESSION_HOURS * 3600) {
        $reason = 'Your session has expired. Please log in again.';
    } else {
        $admin = current_admin(true);
        if (!$admin || $admin['status'] !== 'active') {
            $reason = 'Your account is not active. Please contact a super admin.';
        } elseif (!hash_equals($admin['pw_fingerprint'], (string) ($_SESSION['admin']['pw'] ?? ''))) {
            $reason = 'Your password was changed. Please log in with the new password.';
        }
    }

    if ($reason !== null) {
        $wasLoggedIn = admin_id() > 0;
        if ($wasLoggedIn) {
            logout_admin();
        }
        if (is_ajax()) {
            json_response(false, $reason, ['login_url' => admin_url('index.php')], 401);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $_SESSION['admin_intended'] = $_SERVER['REQUEST_URI'] ?? '';
        }
        flash($wasLoggedIn ? 'warning' : 'info', $reason);
        redirect(admin_url('index.php'));
    }

    $_SESSION['admin']['last_activity'] = time();

    // Forced password change (new accounts, temporary passwords, the seeded super admin).
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ((int) $admin['must_change_password'] === 1 && !in_array($script, ['change-password.php', 'logout.php'], true)) {
        if (is_ajax()) {
            json_response(false, 'Please change your password first.', [], 403);
        }
        redirect(admin_url('change-password.php'));
    }
}

/** Stop with 403 if the admin lacks the module permission. Use on every page and AJAX file. */
function require_permission($module)
{
    if (admin_can($module)) {
        return;
    }
    if (is_ajax()) {
        json_response(false, 'You do not have permission to do this.', [], 403);
    }
    http_response_code(403);
    $pageTitle = 'Access denied';
    include ADMIN_PATH . '/include/header.php';
    ?>
    <div class="card">
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-lock" aria-hidden="true"></i></div>
            <h3>Access denied</h3>
            <p>Your role does not include access to this section. Ask a super admin if you need it.</p>
            <a class="btn btn-primary" href="<?= e(admin_home_url()) ?>">Go to my home page</a>
        </div>
    </div>
    <?php
    include ADMIN_PATH . '/include/footer.php';
    exit;
}

/** Only super admins (staff & role management of super accounts). */
function is_super_admin()
{
    $admin = current_admin();
    return $admin && $admin['is_super'];
}

/**
 * Write to admin_activity_log. Call after every successful admin write.
 * $action like 'service.update'; $details is a short human-readable note (no passwords).
 */
function log_activity($action, $entity = null, $entityId = null, $details = null)
{
    global $db;
    $db->insertData(
        'INSERT INTO admin_activity_log (admin_id, action, entity, entity_id, details, ip) VALUES (?, ?, ?, ?, ?, ?)',
        [admin_id() ?: null, $action, $entity, $entityId !== null ? (int) $entityId : null,
         $details !== null ? mb_substr((string) $details, 0, 2000) : null, client_ip()]
    );
}

/** Unread admin notifications (addressed to everyone, or to this admin). */
function admin_unread_notifications()
{
    global $db;
    if (admin_id() <= 0) {
        return 0;
    }
    return (int) $db->getProductCount(
        "SELECT COUNT(*) FROM notifications
          WHERE recipient_type = 'admin' AND (recipient_id IS NULL OR recipient_id = ?) AND is_read = 0",
        [admin_id()]
    );
}

/** Where to go after login: the admin page that was requested, or the admin's home page. */
function admin_intended_url()
{
    $target = (string) ($_SESSION['admin_intended'] ?? '');
    unset($_SESSION['admin_intended']);
    $prefix = BASE_URL . '/' . ADMIN_DIR . '/';
    if ($target !== '' && str_starts_with($target, $prefix) && safe_redirect_target($target, '') === $target) {
        return $target;
    }
    return admin_home_url();
}

/** Number of active super admin accounts (used to protect the last one). */
function active_super_admin_count($exceptAdminId = 0)
{
    global $db;
    return (int) $db->getProductCount(
        "SELECT COUNT(*) FROM admins a JOIN roles r ON r.id = a.role_id
          WHERE r.is_super = 1 AND a.status = 'active' AND a.id <> ?",
        [(int) $exceptAdminId]
    );
}

/** Generate a readable temporary password (letters + digits, always valid for valid_password()). */
function temporary_password()
{
    return random_code(4, 'ABCDEFGHJKMNPQRSTUVWXYZ') . random_code(4, 'abcdefghjkmnpqrstuvwxyz') . random_code(4, '23456789');
}

/** Save settings of one group (INSERT … ON DUPLICATE KEY so a missing key is created). Used by settings.php and homepage.php. */
function save_settings(array $values, $group)
{
    global $db;
    $ok = true;
    foreach ($values as $key => $value) {
        $ok = $db->executeStatement(
            'INSERT INTO settings (setting_key, setting_value, setting_group) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            [$key, (string) $value, $group]
        ) !== false && $ok;
    }
    return $ok;
}

/**
 * One CSV cell, safe to open in Excel / Sheets: text starting with = + - @ (or a tab / carriage return) is
 * prefixed with ' so it is never run as a formula (CSV injection). Plain numbers stay numbers.
 */
function csv_cell($value)
{
    $value = (string) $value;
    if ($value !== '' && !is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

/** Send rows as a UTF-8 CSV download (BOM so Excel shows ₹ and names correctly) and stop. */
function csv_download($filename, array $header, array $rows)
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '-', $filename) . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map('csv_cell', $header));
    foreach ($rows as $row) {
        fputcsv($out, array_map('csv_cell', array_values($row)));
    }
    fclose($out);
    exit;
}

/** "3M" / "128M" / "1G" (php.ini sizes) → bytes. */
function ini_bytes($value)
{
    $value = trim((string) $value);
    $num = (float) $value;
    switch (strtoupper(substr($value, -1))) {
        case 'G': return (int) ($num * 1024 * 1024 * 1024);
        case 'M': return (int) ($num * 1024 * 1024);
        case 'K': return (int) ($num * 1024);
        default:  return (int) $num;
    }
}

/**
 * Go-live checks (Phase 12) shown read-only on Settings → System check. Reads the live configuration; changes
 * nothing. Each item: ['label', 'status' => 'ok'|'warn'|'fail', 'detail', 'fix']. 'fail' = must be fixed before
 * going live, 'warn' = review. The full list is in docs/DEPLOYMENT.md.
 */
function system_checks()
{
    global $db;
    $c = [];
    $add = function ($label, $status, $detail, $fix = '') use (&$c) {
        $c[] = ['label' => $label, 'status' => $status, 'detail' => $detail, 'fix' => $fix];
    };
    $live = APP_ENV === 'production';
    $add('Environment', $live ? 'ok' : 'fail', 'APP_ENV = ' . APP_ENV, "Set APP_ENV to 'production' in config/config.php on the live server.");
    $add('Error display', ini_get('display_errors') && ini_get('display_errors') !== '0' && strtolower((string) ini_get('display_errors')) !== 'off' ? 'fail' : 'ok',
        'display_errors = "' . ini_get('display_errors') . '"; errors are logged to logs/php-error.log', 'Production mode turns this off automatically.');
    $https = request_is_https();
    $add('HTTPS', $https ? 'ok' : 'fail', $https ? 'This page was loaded over HTTPS (secure cookies + HSTS are on).' : 'This page was loaded over plain HTTP.',
        'Install a TLS certificate and redirect all http:// traffic to https://.');
    $originOk = str_starts_with(APP_ORIGIN, 'https://') && !preg_match('/localhost|127\.0\.0\.1/', APP_ORIGIN);
    $add('Site address (APP_ORIGIN)', $originOk ? 'ok' : 'fail', APP_ORIGIN, 'Set APP_ORIGIN to the real https:// address — password-reset links are built from it.');
    $dbWeak = DB_USER === 'root' || DB_PASS === '';
    $add('Database account', $dbWeak ? 'fail' : 'ok', 'User “' . DB_USER . '”' . (DB_PASS === '' ? ' without a password' : ''),
        'Create a dedicated MySQL user with a strong password and only SELECT/INSERT/UPDATE/DELETE on this database.');
    $seed = $db->getData("SELECT password_hash, status FROM admins WHERE email = 'admin@bookingapp.local'");
    $seedOpen = $seed && $seed['status'] === 'active' && password_verify('Admin@12345', $seed['password_hash']);
    $add('Default admin password', $seedOpen ? 'fail' : 'ok', $seedOpen ? 'admin@bookingapp.local still uses the published seed password.' : 'The published seed password does not work.',
        'Log in as admin@bookingapp.local and change the password (or deactivate the account).');
    $add('PHP version', version_compare(PHP_VERSION, '8.1', '>=') ? 'ok' : 'fail', PHP_VERSION, 'Use PHP 8.1 or newer.');
    $add('Image processing (GD)', extension_loaded('gd') ? 'ok' : 'fail', extension_loaded('gd') ? 'GD is enabled.' : 'GD is missing — photo uploads cannot be re-encoded.',
        'Enable extension=gd in php.ini and restart the web server.');
    $add('Upload limits', ini_bytes(ini_get('upload_max_filesize')) >= 3 * 1024 * 1024 && ini_bytes(ini_get('post_max_size')) >= 8 * 1024 * 1024 ? 'ok' : 'warn',
        'upload_max_filesize = ' . ini_get('upload_max_filesize') . ', post_max_size = ' . ini_get('post_max_size'), 'Need at least 3M per file and 8M per request.');
    $writable = is_writable(UPLOAD_PATH) && is_writable(UPLOAD_PATH . '/private') && is_writable(LOG_PATH);
    $add('Writable folders', $writable ? 'ok' : 'fail', 'uploads/, uploads/private/, logs/', 'The web server must be able to write these three folders (and nothing else).');
    $dbTz = (string) $db->getValue("SELECT TIME_FORMAT(TIMEDIFF(NOW(), UTC_TIMESTAMP()), '%H:%i')");
    $tzOk = date_default_timezone_get() === APP_TIMEZONE && ('+' . $dbTz === DB_TIMEZONE || $dbTz === DB_TIMEZONE);
    $add('Time zone', $tzOk ? 'ok' : 'warn', 'PHP ' . date_default_timezone_get() . ', database ' . $dbTz, 'PHP and MySQL must both use ' . APP_TIMEZONE . '.');
    $add('Maintenance mode', setting('maintenance_mode', '0') === '1' ? 'warn' : 'ok', setting('maintenance_mode', '0') === '1' ? 'On — visitors see the maintenance page.' : 'Off',
        'Switch it off under Settings → General when the site should be public.');
    $add('Site name', setting('site_name', 'Booking App') === 'Booking App' ? 'warn' : 'ok', setting('site_name', 'Booking App'), 'Set the real name under Settings → General.');
    $starter = (int) $db->getValue("SELECT COUNT(*) FROM pages WHERE slug IN ('terms','privacy') AND content LIKE '%Starter text%'");
    $add('Legal pages', $starter ? 'warn' : 'ok', $starter ? 'Terms / Privacy still contain the starter text.' : 'Terms and Privacy have been edited.',
        'Have a lawyer review Terms and Privacy for your jurisdiction (Website → Pages).');
    $add('Email & WhatsApp delivery', 'warn', 'Messages are written to logs/mail.log only (Phase 13: owner\'s third-party integration).',
        'Connect the integration in functions/mail.php before launch — password resets depend on it.');
    return $c;
}
