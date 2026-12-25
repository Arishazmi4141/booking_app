<?php
/**
 * Security helpers: CSRF protection and HTTP security headers.
 * Loaded automatically by config/config.php.
 *
 * Usage
 *   Forms:  <form method="post"> <?= csrf_field() ?> ... </form>
 *   Pages:  if (is_post()) { verify_csrf(); ... }
 *   AJAX:   js/main.js sends the token in the X-CSRF-Token header (read from <meta name="csrf-token">).
 */

/** Current session CSRF token (created on first use). */
function csrf_token()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Hidden input for HTML forms. */
function csrf_field()
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/** <meta> tag for the page <head>, read by JavaScript for AJAX requests. */
function csrf_meta()
{
    return '<meta name="csrf-token" content="' . e(csrf_token()) . '">';
}

/** True if the request carries the correct token (POST field or X-CSRF-Token header). */
function csrf_is_valid()
{
    $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent) && $sent !== '' && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $sent);
}

/** Stop the request if the CSRF token is missing or wrong. Call at the top of every POST handler. */
function verify_csrf()
{
    if (csrf_is_valid()) {
        return;
    }
    if (is_ajax()) {
        json_response(false, 'Your session has expired. Please refresh the page and try again.', [], 403);
    }
    http_response_code(403);   // (419 is not a standard code — Apache turns it into 500)
    exit('<h1>Session expired</h1><p>Please go back, refresh the page and try again.</p>');
}

/** Basic security headers for every PHP response (static files get them from .htaccess). */
/** True when the current request came over HTTPS. */
function request_is_https()
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

/**
 * Random nonce for this response, allowed by the Content-Security-Policy. The only inline <script> blocks
 * (window.PAGE config, the admin pre-paint sidebar snippet) carry it: <script<?= csp_nonce_attr() ?>>.
 */
function csp_nonce()
{
    static $nonce = null;
    if ($nonce === null) {
        $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }
    return $nonce;
}

function csp_nonce_attr()
{
    return ' nonce="' . csp_nonce() . '"';
}

/**
 * Content-Security-Policy (Phase 12). Scripts only from this site or with this response's nonce — an injected
 * <script> or onclick="" never runs. Styles allow inline because FullCalendar / SweetAlert2 inject <style>.
 * External hosts: OpenStreetMap tiles (Leaflet maps) and Nominatim (admin location search — customers go through
 * ajax/geocode.php).
 */
function content_security_policy()
{
    return implode('; ', [
        "default-src 'self'",
        "script-src 'self' 'nonce-" . csp_nonce() . "'",
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' data: blob: https://tile.openstreetmap.org https://*.tile.openstreetmap.org",
        "font-src 'self' data:",
        "connect-src 'self' https://nominatim.openstreetmap.org",
        "frame-src 'self'",
        "frame-ancestors 'self'",
        "form-action 'self'",
        "base-uri 'self'",
        "object-src 'none'",
    ]);
}

function send_security_headers()
{
    if (headers_sent()) {
        return;
    }
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(self), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Content-Security-Policy: ' . content_security_policy());
    if (request_is_https()) {
        header('Strict-Transport-Security: max-age=31536000');   // only ever sent over HTTPS
    }
    header_remove('X-Powered-By');
}

/**
 * Data minimisation (Phase 12): login attempts older than 30 days and password-reset tokens that expired more
 * than 7 days ago are deleted. Runs after every successful login (cheap: two indexed deletes).
 */
function purge_old_security_rows()
{
    global $db;
    $db->executeStatement('DELETE FROM login_attempts WHERE created_at < NOW() - INTERVAL 30 DAY');
    $db->executeStatement('DELETE FROM password_resets WHERE expires_at < NOW() - INTERVAL 7 DAY');
}

/* -----------------------------------------------------------------------------
 * Login rate limiting (table login_attempts)
 *   - max LOGIN_MAX_FAILURES failed logins per email within LOGIN_LOCK_MINUTES
 *     (counting only failures after the last successful login), and
 *   - max LOGIN_MAX_IP_FAILURES failures from one IP address in the same window
 *     (stops one machine from trying many different emails).
 * ---------------------------------------------------------------------------*/
const LOGIN_MAX_FAILURES    = 5;
const LOGIN_MAX_IP_FAILURES = 20;
const LOGIN_LOCK_MINUTES    = 15;

/** True if logins for this email (or from this IP) are temporarily locked. $userType: 'customer' | 'admin'. */
function login_is_locked($userType, $email)
{
    global $db;
    $email = strtolower(trim((string) $email));
    $since = date('Y-m-d H:i:s', time() - LOGIN_LOCK_MINUTES * 60);

    $lastSuccess = $db->getValue(
        'SELECT MAX(created_at) FROM login_attempts WHERE user_type = ? AND identifier = ? AND success = 1',
        [$userType, $email]
    );
    $from = ($lastSuccess && $lastSuccess > $since) ? $lastSuccess : $since;

    $byEmail = $db->getProductCount(
        'SELECT COUNT(*) FROM login_attempts WHERE user_type = ? AND identifier = ? AND success = 0 AND created_at >= ?',
        [$userType, $email, $from]
    );
    if ($byEmail >= LOGIN_MAX_FAILURES) {
        return true;
    }
    $byIp = $db->getProductCount(
        'SELECT COUNT(*) FROM login_attempts WHERE user_type = ? AND ip = ? AND success = 0 AND created_at >= ?',
        [$userType, client_ip(), $since]
    );
    return $byIp >= LOGIN_MAX_IP_FAILURES;
}

/** Record one login attempt. */
function record_login_attempt($userType, $email, $success)
{
    global $db;
    $db->insertData(
        'INSERT INTO login_attempts (user_type, identifier, ip, success) VALUES (?, ?, ?, ?)',
        [$userType, mb_substr(strtolower(trim((string) $email)), 0, 150), client_ip(), $success ? 1 : 0]
    );
}

/** Message shown when login_is_locked() is true. */
function login_locked_message()
{
    return 'Too many failed login attempts. Please wait ' . LOGIN_LOCK_MINUTES . ' minutes and try again, or reset your password.';
}

/**
 * Compare a password with a stored hash in roughly the same time whether or not the account exists,
 * so response timing does not reveal which emails are registered.
 */
function password_check($password, $hash)
{
    if ($hash === null || $hash === '') {
        password_verify($password, '$2y$10$.927hrktQU8yD2IkTsHb/.c05y5Gq0W8XqIjW4liT.6ybtXOILvi6'); // dummy work
        return false;
    }
    return password_verify($password, $hash);
}
