<?php
/**
 * Customer session helpers. (Admin auth lives in booking@1937admin/include/auth.php.)
 * Loaded automatically by config/config.php.
 *
 * The session stores the customer's id/name/email plus a fingerprint of the password hash.
 * validate_customer_session() (called by config.php on every request) re-reads the row: a blocked or deleted
 * account, or a password changed elsewhere (reset, other device), ends the session immediately.
 */

/** Logged-in customer ['id', 'name', 'email'] or null. */
function current_customer()
{
    return $_SESSION['customer'] ?? null;
}

function customer_id()
{
    return (int) ($_SESSION['customer']['id'] ?? 0);
}

function is_customer_logged_in()
{
    return customer_id() > 0;
}

/** Short fingerprint of the password hash: changes whenever the password changes. Never the hash itself. */
function password_fingerprint($passwordHash)
{
    return substr(hash('sha256', 'session|' . $passwordHash), 0, 20);
}

/** Call after a successful password check. Regenerates the session id (prevents session fixation). */
function login_customer_session(array $customer)
{
    session_regenerate_id(true);
    refresh_customer_session($customer);
    purge_old_security_rows();
    // New session → new CSRF token.
    unset($_SESSION['csrf_token']);
}

/** Update the session copy after the customer changed their name, email or password. Needs full_name, email, password_hash. */
function refresh_customer_session(array $customer)
{
    $_SESSION['customer'] = [
        'id'    => (int) $customer['id'],
        'name'  => (string) $customer['full_name'],
        'email' => (string) $customer['email'],
        'pw'    => password_fingerprint((string) $customer['password_hash']),
    ];
}

/**
 * Re-check the logged-in customer against the database (called once per request by config.php).
 * Ends the session if the account is gone, blocked, or its password changed since login.
 */
function validate_customer_session()
{
    global $db;
    if (empty($_SESSION['customer']['id'])) {
        return;
    }
    $row = $db->getData('SELECT id, full_name, email, photo, password_hash, status FROM customers WHERE id = ?', [(int) $_SESSION['customer']['id']]);
    $valid = $row && $row['status'] === 'active'
        && hash_equals(password_fingerprint($row['password_hash']), (string) ($_SESSION['customer']['pw'] ?? ''));
    if (!$valid) {
        logout_customer();
        flash('warning', ($row && $row['status'] !== 'active')
            ? 'Your account has been blocked. Please contact us if you think this is a mistake.'
            : 'Your session has ended. Please log in again.');
        return;
    }
    // Keep the displayed name/email current (e.g. changed by an admin).
    $_SESSION['customer']['name'] = $row['full_name'];
    $_SESSION['customer']['email'] = $row['email'];
    $_SESSION['customer']['photo'] = $row['photo'];
}

/** Log the customer out but keep an admin session (if the same browser is logged into admin). */
function logout_customer()
{
    unset($_SESSION['customer'], $_SESSION['intended_url']);
    session_regenerate_id(true);
    unset($_SESSION['csrf_token']);
}

/**
 * Protect a customer page/AJAX file. Guests are sent to login and returned here afterwards.
 */
function require_customer()
{
    if (is_customer_logged_in()) {
        return;
    }
    if (is_ajax()) {
        json_response(false, 'Please log in to continue.', ['login_url' => url('login.php')], 401);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $_SESSION['intended_url'] = $_SERVER['REQUEST_URI'] ?? '';
    }
    flash('info', 'Please log in to continue.');
    redirect('login.php');
}

/** Where to send the customer after login (the page they wanted, or the dashboard). */
function intended_url($default = 'dashboard.php')
{
    $target = $_SESSION['intended_url'] ?? '';
    unset($_SESSION['intended_url']);
    return safe_redirect_target($target, $default);
}

/* -----------------------------------------------------------------------------
 * Password reset tokens (customers and admins, table password_resets)
 * The emailed token is 64 random hex chars; only its sha256 hash is stored.
 * Valid for PASSWORD_RESET_MINUTES, single use. Max PASSWORD_RESET_PER_HOUR requests per account.
 * ---------------------------------------------------------------------------*/
const PASSWORD_RESET_MINUTES  = 60;
const PASSWORD_RESET_PER_HOUR = 3;

/**
 * Create a reset token for the account and return the raw token (to put in the email link),
 * or null if the hourly limit is reached. $userType: 'customer' | 'admin'.
 */
function create_password_reset($userType, $userId)
{
    global $db;
    $recent = $db->getProductCount(
        'SELECT COUNT(*) FROM password_resets WHERE user_type = ? AND user_id = ? AND created_at >= ?',
        [$userType, $userId, date('Y-m-d H:i:s', time() - 3600)]
    );
    if ($recent >= PASSWORD_RESET_PER_HOUR) {
        return null;
    }
    $token = bin2hex(random_bytes(32));
    $db->insertData(
        'INSERT INTO password_resets (user_type, user_id, token_hash, expires_at) VALUES (?, ?, ?, ?)',
        [$userType, $userId, hash('sha256', $token), date('Y-m-d H:i:s', time() + PASSWORD_RESET_MINUTES * 60)]
    );
    return $token;
}

/** The unused, unexpired reset row for this raw token, or null. */
function find_password_reset($userType, $token)
{
    global $db;
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $row = $db->getData(
        'SELECT * FROM password_resets
          WHERE token_hash = ? AND user_type = ? AND used_at IS NULL AND expires_at > NOW()',
        [hash('sha256', $token), $userType]
    );
    return $row ?: null;
}

/** Mark every open reset token of the account as used (after a successful reset or password change). */
function invalidate_password_resets($userType, $userId)
{
    global $db;
    $db->updateData(
        'UPDATE password_resets SET used_at = NOW() WHERE user_type = ? AND user_id = ? AND used_at IS NULL',
        [$userType, $userId]
    );
}
