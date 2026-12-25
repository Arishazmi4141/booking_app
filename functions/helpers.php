<?php
/**
 * General helper functions used by customer and admin pages.
 * Loaded automatically by config/config.php.
 */

// ---------------------------------------------------------------------------
// Output escaping
// ---------------------------------------------------------------------------
/** Escape a value for safe HTML output. Use for EVERY dynamic value echoed into HTML. */
function e($value)
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// ---------------------------------------------------------------------------
// URLs & redirects
// ---------------------------------------------------------------------------
/** Site URL, e.g. url('providers.php?category=female') → /booking_app/providers.php?category=female */
function url($path = '')
{
    return BASE_URL . '/' . ltrim($path, '/');
}

/** Admin URL, e.g. admin_url('bookings.php'). */
function admin_url($path = '')
{
    return BASE_URL . '/' . ADMIN_DIR . '/' . ltrim($path, '/');
}

/** Absolute URL for emails, e.g. absolute_url('reset-password.php?token=…'). Uses APP_ORIGIN, never the Host header. */
function absolute_url($path = '')
{
    return rtrim(APP_ORIGIN, '/') . url($path);
}

/** Static file URL with a cache-busting version based on the file's modified time. */
function asset($path)
{
    $path = ltrim($path, '/');
    $file = ROOT_PATH . '/' . $path;
    $version = is_file($file) ? filemtime($file) : '1';
    return url($path) . '?v=' . $version;
}

/** Public URL of an uploaded file stored as a path relative to /uploads (e.g. 'providers/ab12.webp'). */
function upload_url($relativePath, $placeholder = 'images/placeholder-avatar.svg')
{
    if (!$relativePath) {
        return url($placeholder);
    }
    return url('uploads/' . ltrim($relativePath, '/'));
}

/** Redirect and stop. Accepts a site-relative path ('login.php') or an absolute path/URL. */
function redirect($path)
{
    if (!preg_match('#^(https?://|/)#i', $path)) {
        $path = url($path);
    }
    header('Location: ' . $path);
    exit;
}

/** Only allow redirects back into this site (prevents open-redirect attacks). */
function safe_redirect_target($target, $default = 'dashboard.php')
{
    $target = (string) $target;
    // Must be a local path inside the project; reject protocol-relative (//host), backslashes and newlines.
    if ($target === '' || !str_starts_with($target, BASE_URL . '/') || preg_match('#//|\\\\|[\r\n]#', $target)) {
        return url($default);
    }
    return $target;
}

// ---------------------------------------------------------------------------
// Request helpers
// ---------------------------------------------------------------------------
function is_post()
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
}

/** True for requests sent by our fetch() helper (js/main.js sets X-Requested-With). */
function is_ajax()
{
    return strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
}

/** Trimmed string from $_POST (never an array). */
function post($key, $default = '')
{
    $value = $_POST[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

/** Untrimmed string from $_POST (passwords: spaces are part of the password). */
function post_raw($key)
{
    $value = $_POST[$key] ?? "";
    return is_string($value) ? $value : "";
}

/** Trimmed string from $_GET (never an array). */
function get($key, $default = '')
{
    $value = $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

/** Positive integer from $_GET/$_POST, or 0. */
function int_param($key, $source = 'get')
{
    $value = $source === 'post' ? ($_POST[$key] ?? 0) : ($_GET[$key] ?? 0);
    return (is_scalar($value) && ctype_digit((string) $value)) ? (int) $value : 0;
}

function client_ip()
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

// ---------------------------------------------------------------------------
// Responses & flash messages
// ---------------------------------------------------------------------------
/** Send a JSON response in the standard format and stop. */
function json_response($success, $message = '', $data = [], $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => (bool) $success,
        'message' => (string) $message,
        'data'    => $data,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);   // < > & as \u003C… (never forms a tag)
    exit;
}

/** Store a one-time message shown on the next page load. Types: success, error, warning, info. */
function flash($type, $message)
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/** Get and clear all flash messages. */
function get_flashes()
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

// ---------------------------------------------------------------------------
// Settings (key/value table `settings`, cached per request)
// ---------------------------------------------------------------------------
function setting($key, $default = null)
{
    static $cache = null;
    global $db;
    if ($cache === null) {
        $cache = [];
        $rows = $db->getAllData('SELECT setting_key, setting_value FROM settings');
        foreach ($rows ?: [] as $row) {
            $cache[$row['setting_key']] = $row['setting_value'];
        }
    }
    return array_key_exists($key, $cache) ? $cache[$key] : $default;
}

// ---------------------------------------------------------------------------
// Formatting
// ---------------------------------------------------------------------------
function money($amount)
{
    // Whole amounts without decimals (₹3,000), others with two (₹1,499.50)
    $amount = round((float) $amount, 2);
    $decimals = floor($amount) == $amount ? 0 : 2;
    return setting('currency_symbol', '₹') . number_format($amount, $decimals);
}

function format_date($value, $format = 'd M Y')
{
    if (!$value) {
        return '';
    }
    $ts = strtotime((string) $value);
    return $ts ? date($format, $ts) : '';
}

function format_time($value, $format = 'h:i A')
{
    return format_date($value, $format);
}

function format_datetime($value, $format = 'd M Y, h:i A')
{
    return format_date($value, $format);
}

/** Shorten text to $limit characters (multibyte safe). */
function str_limit($text, $limit = 100, $end = '…')
{
    $text = trim((string) $text);
    return mb_strlen($text) > $limit ? rtrim(mb_substr($text, 0, $limit)) . $end : $text;
}

// ---------------------------------------------------------------------------
// Validation
// ---------------------------------------------------------------------------
function valid_email($email)
{
    return strlen((string) $email) <= 150 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/** 7–15 digits, optional leading +, spaces/dashes allowed. */
function valid_phone($phone)
{
    return (bool) preg_match('/^\+?[0-9][0-9\s\-]{5,18}[0-9]$/', (string) $phone)
        && strlen(preg_replace('/\D/', '', (string) $phone)) >= 7
        && strlen(preg_replace('/\D/', '', (string) $phone)) <= 15;
}

/** Strict date check in the given format (default Y-m-d). */
function valid_date($value, $format = 'Y-m-d')
{
    $d = DateTime::createFromFormat('!' . $format, (string) $value);
    return $d !== false && $d->format($format) === $value;
}

/** Strict time check: HH:MM or HH:MM:SS (24h). */
function valid_time($value)
{
    return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', (string) $value);
}

/** Password rule: 8–72 chars with at least one letter and one number. */
function valid_password($password)
{
    $password = (string) $password;
    return strlen($password) >= 8 && strlen($password) <= 72
        && preg_match('/[A-Za-z]/', $password) && preg_match('/\d/', $password);
}

/** Age in full years from a Y-m-d date of birth, or null if invalid/future. */
function age_from_dob($dob)
{
    if (!valid_date((string) $dob)) {
        return null;
    }
    $birth = new DateTime($dob);
    $today = new DateTime('today');
    if ($birth > $today) {
        return null;
    }
    return $birth->diff($today)->y;
}

/** True only if the date of birth gives an age of at least $minAge (default 18). */
function is_adult($dob, $minAge = 18)
{
    $age = age_from_dob($dob);
    return $age !== null && $age >= $minAge;
}

// ---------------------------------------------------------------------------
// Shared layout data (cached per request)
// ---------------------------------------------------------------------------
/** Active gender categories, ordered — used by header/footer/home/book pages. */
function active_categories()
{
    static $rows = null;
    global $db;
    if ($rows === null) {
        $rows = $db->getAllData(
            "SELECT id, name, slug, description, image FROM categories WHERE status = 'active' ORDER BY sort_order, name"
        ) ?: [];
    }
    return $rows;
}

/** Font Awesome icon for a category slug. */
function category_icon($slug)
{
    return ['male' => 'fa-mars', 'female' => 'fa-venus', 'transgender' => 'fa-transgender'][$slug] ?? 'fa-user';
}

/** Published CMS pages flagged for the footer. */
function footer_pages()
{
    static $rows = null;
    global $db;
    if ($rows === null) {
        $rows = $db->getAllData(
            "SELECT slug, title FROM pages WHERE status = 'published' AND show_in_footer = 1 ORDER BY sort_order, title"
        ) ?: [];
    }
    return $rows;
}

/** Up to two initials for avatar placeholders, e.g. "Asha Rao" → "AR". */
function initials($name)
{
    $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
    $letters = '';
    foreach (array_slice($parts, 0, 2) as $part) {
        $letters .= mb_strtoupper(mb_substr($part, 0, 1));
    }
    return $letters ?: '?';
}

/** True if the current script is $file (for active navigation links). */
function is_current_page($file)
{
    return basename($_SERVER['SCRIPT_NAME'] ?? '') === $file;
}

// ---------------------------------------------------------------------------
// Misc
// ---------------------------------------------------------------------------
/** Cryptographically secure random code from an alphabet (default: no ambiguous characters). */
function random_code($length = 4, $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789')
{
    $code = '';
    $max = strlen($alphabet) - 1;
    for ($i = 0; $i < $length; $i++) {
        $code .= $alphabet[random_int(0, $max)];
    }
    return $code;
}

/** Pagination numbers: returns ['page', 'per_page', 'offset', 'total', 'pages']. */
function paginate($total, $perPage = 12, $page = 1)
{
    $total = max(0, (int) $total);
    $perPage = max(1, (int) $perPage);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, (int) $page), $pages);
    return [
        'page'     => $page,
        'per_page' => $perPage,
        'offset'   => ($page - 1) * $perPage,
        'total'    => $total,
        'pages'    => $pages,
    ];
}

// ---------------------------------------------------------------------------
// Form error display. $errors = ['field' => 'message', ...] built by the page's validation.
// ---------------------------------------------------------------------------
/** ' is-invalid' when the field has an error (append to the input's class). */
function invalid_class(array $errors, $field)
{
    return isset($errors[$field]) ? ' is-invalid' : '';
}

/** The error message element for a field ('' when there is no error). id = "<field>-error" for aria-describedby. */
function field_error(array $errors, $field)
{
    if (!isset($errors[$field])) {
        return '';
    }
    return '<div class="form-error" id="' . e($field) . '-error">' . e($errors[$field]) . '</div>';
}

/** aria attributes for an input with an error. */
function field_aria(array $errors, $field)
{
    return isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="' . e($field) . '-error"' : '';
}

// ---------------------------------------------------------------------------
// Provider visibility (CLAUDE.md §10.1) — the ONLY definition of "publicly visible provider".
// ---------------------------------------------------------------------------
/** SQL condition for providers that may be shown publicly / booked. $alias = table alias used in the query. */
function visible_providers_sql($alias = 'p')
{
    $a = preg_replace('/[^a-z_]/i', '', $alias);
    $minAge = max(18, (int) setting('min_age', '18'));   // never below 18, even if the setting is changed
    return "($a.status = 'approved' AND $a.is_active = 1 AND $a.id_verified = 1"
        . " AND $a.date_of_birth <= CURDATE() - INTERVAL $minAge YEAR)";
}

/** Brand mark for headers/sidebars: the uploaded site logo (Settings → General) or the first letter of the site name. */
function brand_mark_html()
{
    $logo = (string) setting('site_logo', '');
    if ($logo !== '') {
        return '<img class="brand-logo" src="' . e(upload_url($logo)) . '" alt="" width="36" height="36">';
    }
    return '<span class="brand-mark" aria-hidden="true">' . e(mb_substr((string) setting('site_name', 'Booking App'), 0, 1)) . '</span>';
}

/**
 * Pagination links for a paginate() result. $query = the current filters (kept in every link).
 * Usage: <?= pagination_html($pager, 'providers.php', ['status' => $status]) ?>  ($path is passed to url() / used as is if it starts with '/')
 */
function pagination_html(array $pager, $path, array $query = [])
{
    if ($pager['pages'] <= 1) {
        return '';
    }
    $base = str_starts_with($path, '/') ? $path : url($path);
    $query = array_filter($query, fn($v) => $v !== '' && $v !== null);
    $link = function ($page) use ($base, $query) {
        return $base . '?' . http_build_query($query + ['page' => $page]);
    };
    $cur = $pager['page'];
    $html = '<nav aria-label="Pagination"><ul class="pagination">';
    $html .= $cur > 1 ? '<li><a href="' . e($link($cur - 1)) . '" aria-label="Previous page">&laquo;</a></li>' : '<li><span class="is-disabled">&laquo;</span></li>';
    $from = max(1, $cur - 2);
    $to = min($pager['pages'], $cur + 2);
    if ($from > 1) {
        $html .= '<li><a href="' . e($link(1)) . '">1</a></li>' . ($from > 2 ? '<li><span class="is-disabled">…</span></li>' : '');
    }
    for ($i = $from; $i <= $to; $i++) {
        $html .= $i === $cur ? '<li><span class="is-active" aria-current="page">' . $i . '</span></li>' : '<li><a href="' . e($link($i)) . '">' . $i . '</a></li>';
    }
    if ($to < $pager['pages']) {
        $html .= ($to < $pager['pages'] - 1 ? '<li><span class="is-disabled">…</span></li>' : '') . '<li><a href="' . e($link($pager['pages'])) . '">' . $pager['pages'] . '</a></li>';
    }
    $html .= $cur < $pager['pages'] ? '<li><a href="' . e($link($cur + 1)) . '" aria-label="Next page">&raquo;</a></li>' : '<li><span class="is-disabled">&raquo;</span></li>';
    return $html . '</ul></nav>';
}

/** Stop with the "Page not found" page (HTTP 404). Use for unknown slugs/ids on public pages. */
function not_found()
{
    if (is_ajax()) {
        json_response(false, 'Not found.', [], 404);
    }
    http_response_code(404);
    require ROOT_PATH . '/404.php';
    exit;
}

/** Service length for people: 30 → "30 min", 60 → "1 hour", 90 → "1 h 30 min", 120 → "2 hours". */
function duration_text($minutes)
{
    $minutes = max(0, (int) $minutes);
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    if ($h === 0) {
        return $m . ' min';
    }
    if ($m === 0) {
        return $h . ($h === 1 ? ' hour' : ' hours');
    }
    return $h . ' h ' . $m . ' min';
}
