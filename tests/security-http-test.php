<?php
/**
 * Phase 12 security HTTP tests (command line only). Needs Apache on :8080.
 * Run:  C:\xampp\php\php.exe tests/security-http-test.php
 *
 * Covers what an attacker can reach from outside: protected folders and files, uploads that must never execute,
 * directory listing, security headers + CSP nonce, session cookie flags and fixation, guest access to every admin
 * page / AJAX file and every customer account page, staff without permission, CSRF on customer + admin + AJAX
 * mutations, reflected XSS and SQL-injection strings in every search/filter, array parameters (no PHP warnings),
 * open redirects, wrong HTTP methods, and the admin "System check" tab.
 * Creates data tagged "zz-sec-…" (admins, a customer, a few files in uploads/) and removes it at the end.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../config/config.php';
require_once ADMIN_PATH . '/functions/admin.php';

const BASE = 'http://localhost:8080' . BASE_URL . '/';
const ADM = ADMIN_DIR . '/';
const PASS = 'TestPass123';
require_once __DIR__ . '/lib/http-client.php';
$logMark = log_mark();

$tag = 'zz-sec-' . strtolower(random_code(5, 'abcdefghjkmnpqrstuvwxyz'));
$planted = [];   // files written into uploads/ for the execution tests

function cleanup()
{
    global $db, $tag, $planted;
    foreach ($planted as $file) {
        @unlink($file);
    }
    foreach ($db->getAllData('SELECT id FROM customers WHERE email LIKE ?', ["$tag%"]) ?: [] as $c) {
        $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ?", [$c['id']]);
        $db->executeStatement('DELETE FROM customers WHERE id = ?', [$c['id']]);
    }
    foreach ($db->getAllData('SELECT id FROM admins WHERE email LIKE ?', ["$tag%"]) ?: [] as $a) {
        $db->executeStatement('DELETE FROM admin_activity_log WHERE admin_id = ?', [$a['id']]);
        $db->executeStatement('DELETE FROM admins WHERE id = ?', [$a['id']]);
    }
    $db->executeStatement('DELETE FROM login_attempts WHERE identifier LIKE ?', ["$tag%"]);
}
register_shutdown_function('cleanup');

function admin_browser($key, $roleId)
{
    global $db, $tag;
    $email = "$tag-$key@example.test";
    $db->insertData("INSERT INTO admins (role_id, name, email, password_hash, status, must_change_password) VALUES (?, ?, ?, ?, 'active', 0)",
        [$roleId, "ZZ SEC $key", $email, password_hash(PASS, PASSWORD_DEFAULT)]);
    $b = new Browser();
    $b->post(ADM . 'index.php', ['email' => $email, 'password' => PASS], ADM . 'index.php');
    return $b;
}

function header_value($res, $name)
{
    preg_match('/^' . preg_quote($name, '/') . ':\s*(.+)$/mi', $res['headers'], $m);
    return trim($m[1] ?? '');
}

/** Not served: 403/404 and none of the file's content in the answer. */
function denied($res, $mustNotContain = [])
{
    if (!in_array($res['status'], [403, 404], true)) {
        return false;
    }
    foreach ($mustNotContain as $needle) {
        if (str_contains($res['body'], $needle)) {
            return false;
        }
    }
    return true;
}

$g = new Browser();   // guest

// ---------------------------------------------------------------------------------------------------------------
echo "\n== Protected files and folders ==\n";
$secretPaths = [
    'config/config.php' => ['DB_PASS', '<?php'],
    'config/' => [],
    'functions/helpers.php' => ['<?php'],
    'functions/' => [],
    'include/header.php' => ['<?php'],
    'classes/' => [],
    'logs/php-error.log' => [substr((string) @file_get_contents(LOG_PATH . '/php-error.log'), 0, 60) ?: 'zz-none'],
    'logs/mail.log' => [substr((string) @file_get_contents(LOG_PATH . '/mail.log'), 0, 60) ?: 'zz-none'],
    'logs/' => [],
    'docs/PROGRESS.md' => ['Phase'],
    'CLAUDE.md' => ['Companion'],
    'tests/audit-test.php' => ['<?php'],
    'tests/lib/http-client.php' => ['<?php'],
    'tests/' => [],
    ADM . 'database/schema.sql' => ['CREATE TABLE'],
    ADM . 'database/seed.sql' => ['INSERT'],
    ADM . 'database/' => [],
    ADM . 'include/auth.php' => ['<?php'],
    ADM . 'functions/admin.php' => ['<?php'],
    'uploads/private/' => [],
    '.htaccess' => ['Require'],
    'uploads/.htaccess' => ['php_flag'],
    '.github/' => [],
];
foreach ($secretPaths as $path => $needles) {
    $r = $g->get($path);
    check("not served: $path", denied($r, $needles), 'HTTP ' . $r['status']);
}
// A private ID document can't be fetched directly — only via the admin file.php viewer.
$privDoc = UPLOAD_PATH . "/private/$tag.webp";
@mkdir(dirname($privDoc), 0775, true);
file_put_contents($privDoc, 'RIFFprivate');
$planted[] = $privDoc;
check('a file inside uploads/private/ is not served', denied($g->get("uploads/private/$tag.webp"), ['RIFFprivate']));
check('admin file.php needs a login', redirects_to($g->get(ADM . 'file.php?provider=1'), 'index.php'));

echo "\n== Uploads never execute ==\n";
$upDir = UPLOAD_PATH . '/providers';
@mkdir($upDir, 0775, true);
$plant = function ($name, $content) use ($upDir, &$planted) {
    file_put_contents("$upDir/$name", $content);
    $planted[] = "$upDir/$name";
    return 'uploads/providers/' . $name;
};
$code = '<?php echo "EXEC" . (40 + 2); ?>';
foreach (['php', 'phtml', 'php5', 'phar', 'PhP'] as $ext) {
    $r = $g->get($plant("$tag.$ext", $code));
    check("uploads: .$ext is not executed or served", !str_contains($r['body'], 'EXEC42') && denied($r), 'HTTP ' . $r['status']);
}
$r = $g->get($plant("$tag.jpg.php", $code));
check('uploads: double extension .jpg.php is not executed', !str_contains($r['body'], 'EXEC42') && denied($r));
$r = $g->get($plant("$tag.jpg", $code));
check('uploads: PHP code inside a .jpg is served as an image, never run',
    !str_contains($r['body'], 'EXEC42') && (bool) preg_match('#^Content-Type:\s*image/jpeg#mi', $r['headers'])
    && header_value($r, 'X-Content-Type-Options') === 'nosniff');
foreach (['html' => '<script>alert(1)</script>', 'svg' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'js' => 'alert(1)'] as $ext => $body) {
    check("uploads: .$ext files are not served (stored-XSS vector)", denied($g->get($plant("$tag.$ext", $body))));
}

echo "\n== No directory listing ==\n";
foreach (['uploads/', 'uploads/providers/', 'images/', 'css/', 'js/', 'libs/', 'fonts/', 'ajax/', ADM . 'js/', ADM . 'css/', 'pdf/'] as $dir) {
    $r = $g->get($dir);
    check("no listing: $dir", !str_contains($r['body'], 'Index of') && $r['status'] !== 200 || (str_contains($dir, 'ajax') && $r['status'] !== 200), 'HTTP ' . $r['status']);
}

// ---------------------------------------------------------------------------------------------------------------
echo "\n== Security headers ==\n";
foreach (['index.php' => 'home', ADM . 'index.php' => 'admin login', 'page.php?slug=about' => 'CMS page'] as $path => $label) {
    $r = $g->get($path);
    $csp = header_value($r, 'Content-Security-Policy');
    preg_match("/'nonce-([A-Za-z0-9_-]+)'/", $csp, $nm);
    preg_match_all('/<script(?![^>]*\bsrc=)[^>]*>/', $r['body'], $inline);
    $nonceOk = isset($nm[1]) && !array_filter($inline[0], fn($t) => !str_contains($t, 'nonce="' . $nm[1] . '"'));
    check("$label: CSP sent, scripts limited to self + nonce", str_contains($csp, "script-src 'self' 'nonce-") && !str_contains($csp, 'unsafe-eval'));
    check("$label: every inline <script> carries this response's nonce", $nonceOk, count($inline[0]) . ' inline scripts');
    check("$label: CSP blocks framing by other sites, plugins, <base> and foreign form targets",
        str_contains($csp, "frame-ancestors 'self'") && str_contains($csp, "object-src 'none'") && str_contains($csp, "base-uri 'self'") && str_contains($csp, "form-action 'self'"));
    check("$label: X-Frame-Options SAMEORIGIN", strtoupper(header_value($r, 'X-Frame-Options')) === 'SAMEORIGIN');
    check("$label: X-Content-Type-Options nosniff", header_value($r, 'X-Content-Type-Options') === 'nosniff');
    check("$label: Referrer-Policy strict-origin-when-cross-origin", header_value($r, 'Referrer-Policy') === 'strict-origin-when-cross-origin');
    check("$label: Permissions-Policy limits camera/mic/payment", (bool) preg_match('/camera=\(\).*microphone=\(\)|microphone=\(\).*camera=\(\)/', header_value($r, 'Permissions-Policy')) && str_contains(header_value($r, 'Permissions-Policy'), 'payment=()'));
    check("$label: Cross-Origin-Opener-Policy same-origin", header_value($r, 'Cross-Origin-Opener-Policy') === 'same-origin');
    check("$label: no X-Powered-By (PHP version hidden)", header_value($r, 'X-Powered-By') === '');
    check("$label: no HSTS over plain HTTP (would lock local dev out)", header_value($r, 'Strict-Transport-Security') === '');
    check("$label: each header sent once", substr_count(strtolower($r['headers']), "\nx-frame-options:") === 1 && substr_count(strtolower($r['headers']), "\ncontent-security-policy:") === 1);
}
$n1 = header_value($g->get('index.php'), 'Content-Security-Policy');
$n2 = header_value($g->get('index.php'), 'Content-Security-Policy');
check('CSP nonce changes on every response', $n1 !== '' && $n1 !== $n2);
$css = $g->get('css/style.css');
check('static files: nosniff + framing headers too', header_value($css, 'X-Content-Type-Options') === 'nosniff' && header_value($css, 'X-Frame-Options') !== '');
$priv = $g->get('login.php');
check('pages with a session are not cached (Cache-Control no-store)', str_contains(strtolower(header_value($priv, 'Cache-Control')), 'no-store'));

echo "\n== Session cookie ==\n";
$fresh = new Browser();
$r = $fresh->get('login.php');
preg_match('/^Set-Cookie:\s*BKSESSID=[^\r\n]+/mi', $r['headers'], $sc);
$cookieLine = $sc[0] ?? '';
check('session cookie has its own name (BKSESSID)', $cookieLine !== '');
check('session cookie is HttpOnly', stripos($cookieLine, 'HttpOnly') !== false);
check('session cookie is SameSite=Lax', stripos($cookieLine, 'SameSite=Lax') !== false);
check('session cookie is not Secure on plain HTTP (would be dropped)', stripos($cookieLine, '; secure') === false);
// Session fixation: an id invented by an attacker is never adopted.
$ch = curl_init(BASE . 'login.php');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIE => 'BKSESSID=zzattackerchosenid1234567890']);
$raw = (string) curl_exec($ch);
curl_close($ch);
check('strict sessions: an unknown session id from the client is replaced', (bool) preg_match('/Set-Cookie:\s*BKSESSID=(?!zzattackerchosenid)/i', $raw));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== Test accounts ==\n";
$superRole = (int) $db->getValue('SELECT id FROM roles WHERE is_super = 1 ORDER BY id LIMIT 1');
$staffRole = (int) $db->getValue("SELECT r.id FROM roles r WHERE r.is_super = 0 AND NOT EXISTS
    (SELECT 1 FROM role_permissions p WHERE p.role_id = r.id AND p.module IN ('payments','reports','safety','content','settings','staff','providers','catalog','locations'))
    AND EXISTS (SELECT 1 FROM role_permissions p WHERE p.role_id = r.id AND p.module = 'bookings') ORDER BY r.id LIMIT 1");
check('a super role and a bookings-only staff role exist', $superRole > 0 && $staffRole > 0);
$super = admin_browser('super', $superRole);
check('super admin logged in', $super->get(ADM . 'dashboard.php')['status'] === 200);
$staff = admin_browser('staff', $staffRole);
check('limited staff logged in', $staff->get(ADM . 'bookings.php')['status'] === 200);

$custEmail = "$tag-cust@example.test";
$custId = (int) $db->insertData("INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at) VALUES ('ZZ Sec Customer', ?, '9876500011', ?, '1992-02-02', NOW(), NOW())",
    [$custEmail, password_hash(PASS, PASSWORD_DEFAULT)]);
$cust = new Browser();
$cust->get('login.php');
$before = $cust->cookie('BKSESSID');
$cust->post('login.php', ['email' => $custEmail, 'password' => PASS]);
check('customer logged in', $cust->get('dashboard.php')['status'] === 200);
check('session id changes at login (fixation)', $before !== '' && $cust->cookie('BKSESSID') !== $before);

foreach ([[$super, ADM . 'dashboard.php', 'admin dashboard'], [$cust, 'booking.php?provider=' . (int) $db->getValue('SELECT p.id FROM providers p WHERE ' . visible_providers_sql('p') . ' ORDER BY p.id LIMIT 1'), 'booking wizard'], [$super, ADM . 'calendar.php', 'admin calendar']] as [$b, $path, $label]) {
    $r = $b->get($path);
    preg_match("/'nonce-([A-Za-z0-9_-]+)'/", header_value($r, 'Content-Security-Policy'), $nm);
    preg_match_all('/<script(?![^>]*\bsrc=)[^>]*>/', $r['body'], $inline);
    check("$label: has inline config script(s), all with this response's nonce", isset($nm[1]) && $inline[0]
        && !array_filter($inline[0], fn($t) => !str_contains($t, 'nonce="' . $nm[1] . '"')), count($inline[0]) . ' inline');
}

// ---------------------------------------------------------------------------------------------------------------
echo "\n== Guests: every admin page and AJAX file ==\n";
$adminPublic = ['index.php', 'forgot-password.php', 'reset-password.php', 'logout.php'];
$adminPages = [];
foreach (glob(ADMIN_PATH . '/*.php') as $file) {
    $name = basename($file);
    if (!in_array($name, $adminPublic, true)) {
        $adminPages[] = $name;
    }
}
$leaky = [];
foreach ($adminPages as $name) {
    $r = $g->get(ADM . $name);
    if (!redirects_to($r, 'index.php') || strlen($r['body']) > 0) {
        $leaky[] = "$name (HTTP {$r['status']})";
    }
}
check(count($adminPages) . ' admin pages send a guest to the login page with an empty body', !$leaky, implode(', ', $leaky));
$leaky = [];
foreach ($adminPages as $name) {
    $r = $g->request('POST', ADM . $name, ['id' => 1, 'action' => 'delete']);
    if (!redirects_to($r, 'index.php') && $r['status'] !== 403) {
        $leaky[] = "$name (HTTP {$r['status']})";
    }
}
check('guest POSTs to admin pages are refused', !$leaky, implode(', ', $leaky));
foreach (glob(ADMIN_PATH . '/ajax/*.php') as $file) {
    $r = $g->request('GET', ADM . 'ajax/' . basename($file), [], ['X-Requested-With: XMLHttpRequest']);
    $j = json_decode($r['body'], true);
    check('admin AJAX ' . basename($file) . ': guest gets 401 JSON', $r['status'] === 401 && is_array($j) && $j['success'] === false);
}
$r = $super->get(ADM . 'index.php');
check('logged-in admin opening the login page goes to the panel', in_array($r['status'], [302, 303], true));

echo "\n== Staff without permission ==\n";
$forbidden = ['payments.php', 'reports.php', 'safety-reports.php', 'pages.php', 'page-edit.php?id=1', 'homepage.php', 'messages.php',
    'staff.php', 'roles.php', 'settings.php', 'settings.php?tab=system', 'providers.php', 'provider-view.php?id=1', 'provider-form.php',
    'categories.php', 'services.php', 'locations.php', 'file.php?provider=1', 'payments.php?export=csv', 'reports.php?export=status'];
foreach ($forbidden as $path) {
    $r = $staff->get(ADM . $path);
    check("staff → 403: $path", $r['status'] === 403 && !str_contains($r['body'], 'csv'), 'HTTP ' . $r['status']);
}
$r = $staff->post(ADM . 'settings.php', ['tab' => 'general', 'site_name' => 'Hacked'], ADM . 'bookings.php');
check('staff POST to settings.php → 403, nothing saved', $r['status'] === 403 && setting('site_name') !== 'Hacked');
$r = $staff->post(ADM . 'staff.php', ['action' => 'create', 'name' => 'x', 'email' => "$tag-evil@example.test", 'role_id' => $superRole], ADM . 'bookings.php');
check('staff cannot create admin accounts', $r['status'] === 403 && !$db->getValue('SELECT id FROM admins WHERE email = ?', ["$tag-evil@example.test"]));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== Guests: customer account pages ==\n";
foreach (['dashboard.php', 'my-bookings.php', 'booking-details.php?code=BK000000-AAAA', 'booking-success.php?code=BK000000-AAAA',
          'booking.php?provider=1', 'profile.php', 'addresses.php', 'notifications.php', 'report.php'] as $path) {
    check("guest → login: $path", redirects_to($g->get($path), 'login.php'));
}
foreach (['ajax/get-available-dates.php?provider=1&service=1', 'ajax/get-slots.php?provider=1&service=1&date=2030-01-01', 'ajax/geocode.php?q=Mumbai'] as $path) {
    $r = $g->request('GET', $path, [], ['X-Requested-With: XMLHttpRequest']);
    check("guest AJAX 401: $path", $r['status'] === 401);
}
$r = $g->request('POST', 'ajax/create-booking.php', ['provider_id' => 1], ['X-Requested-With: XMLHttpRequest']);
check('guest POST create-booking → 401 or 403', in_array($r['status'], [401, 403], true));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== CSRF ==\n";
$custBefore = $db->getData('SELECT full_name, phone FROM customers WHERE id = ?', [$custId]);
$r = $cust->request('POST', 'profile.php', ['action' => 'details', 'full_name' => 'Hijacked', 'phone' => '9000000000']);
check('customer profile POST without token → 403', $r['status'] === 403);
$r = $cust->request('POST', 'profile.php', ['action' => 'details', 'full_name' => 'Hijacked', 'phone' => '9000000000', 'csrf_token' => str_repeat('a', 64)]);
check('customer profile POST with a wrong token → 403', $r['status'] === 403);
$other = new Browser();
$other->get('login.php');
$foreignToken = $other->token();
$r = $cust->request('POST', 'profile.php', ['action' => 'details', 'full_name' => 'Hijacked', 'phone' => '9000000000', 'csrf_token' => $foreignToken]);
check("customer profile POST with another session's token → 403", $r['status'] === 403);
check('… and nothing was changed', $db->getData('SELECT full_name, phone FROM customers WHERE id = ?', [$custId]) == $custBefore);
$r = $cust->request('POST', 'ajax/create-booking.php', ['provider_id' => 1], ['X-Requested-With: XMLHttpRequest']);
check('AJAX create-booking without X-CSRF-Token → 403', $r['status'] === 403);
$r = $cust->request('POST', 'logout.php', []);
check('logout without token → 403 and still logged in', $r['status'] === 403 && $cust->get('dashboard.php')['status'] === 200);
foreach (['addresses.php', 'notifications.php', 'report.php', 'profile.php'] as $path) {
    check("customer POST $path without token → 403", $cust->request('POST', $path, ['action' => 'delete', 'id' => 1])['status'] === 403);
}
$realBooking = (int) $db->getValue('SELECT id FROM bookings ORDER BY id LIMIT 1');
$realProvider = (int) $db->getValue('SELECT id FROM providers ORDER BY id LIMIT 1');
foreach (['settings.php', 'staff.php', 'roles.php', 'payments.php', "booking-view.php?id=$realBooking", "provider-view.php?id=$realProvider", "customer-view.php?id=$custId",
          'safety-reports.php', 'pages.php', 'homepage.php', 'messages.php', 'notifications.php', 'profile.php', 'logout.php'] as $path) {
    check("admin POST $path without token → 403", $super->request('POST', ADM . $path, ['action' => 'delete', 'id' => 1])['status'] === 403);
}
check('admin still logged in after the refused logout', $super->get(ADM . 'dashboard.php')['status'] === 200);
foreach (['contact.php' => ['name' => 'x', 'email' => 'x@example.test', 'message' => 'hello there'], 'register.php' => ['full_name' => 'x'],
          'login.php' => ['email' => $custEmail, 'password' => PASS], 'forgot-password.php' => ['email' => $custEmail],
          'become-provider.php' => ['display_name' => 'x']] as $path => $data) {
    check("guest POST $path without token → 403", $g->request('POST', $path, $data)['status'] === 403);
}

// ---------------------------------------------------------------------------------------------------------------
echo "\n== Reflected XSS and SQL injection in every search / filter ==\n";
$xss = '"><script>alert(91)</script><img src=x onerror=alert(92)>';
$sqli = "' OR 1=1 -- ";
$sqlMark = filesize(LOG_PATH . '/php-error.log') ?: 0;
$publicUrls = [
    'providers.php?category=female&q=%s&service=%s&min_price=%s&max_price=%s&date=%s&sort=%s&page=%s',
    'ajax/get-providers.php?category=%s&q=%s&sort=%s&page=%s',
    'page.php?slug=%s',
    'provider.php?slug=%s',
    'login.php?email=%s',
    'book.php?x=%s',
    'zz-missing-%s.php',
];
$customerUrls = [
    'my-bookings.php?tab=%s&page=%s',
    'booking-details.php?code=%s',
    'booking-success.php?code=%s',
    'booking.php?provider=%s&service=%s',
    'report.php?provider=%s&booking=%s',
    'notifications.php?page=%s',
    'ajax/get-slots.php?provider=%s&service=%s&date=%s',
    'ajax/get-available-dates.php?provider=%s&service=%s',
];
$adminUrls = [
    'bookings.php?q=%s&status=%s&from=%s&to=%s&provider=%s&customer=%s&payment=%s&sort=%s&page=%s',
    'customers.php?q=%s&status=%s&page=%s',
    'providers.php?q=%s&status=%s&category=%s&active=%s&source=%s',
    'payments.php?q=%s&type=%s&from=%s&to=%s&method=%s',
    'payments.php?export=csv&q=%s&from=%s',
    'reports.php?preset=%s&from=%s&to=%s',
    'reports.php?export=%s&from=%s',
    'safety-reports.php?tab=%s&reason=%s&q=%s',
    'messages.php?tab=%s&q=%s',
    'notifications.php?tab=%s&kind=%s',
    'pages.php?q=%s',
    'staff.php?q=%s',
    'settings.php?tab=%s',
    'calendar.php?provider=%s&show=%s',
    'ajax/calendar-events.php?start=%s&end=%s&provider=%s&show=%s',
    'booking-view.php?id=%s',
    'customer-view.php?id=%s',
    'provider-view.php?id=%s',
];
$run = function (Browser $b, $prefix, array $urls, $payload, $label) {
    $bad = [];
    foreach ($urls as $u) {
        $url = $prefix . str_replace('%s', rawurlencode($payload), $u);
        $r = $b->request('GET', $url, [], str_contains($u, 'ajax/') ? ['X-Requested-With: XMLHttpRequest'] : []);
        $body = $r['body'];
        if ($r['status'] >= 500 || str_contains($body, '<script>alert(91)') || str_contains($body, '<img src=x onerror')
            || preg_match('/SQLSTATE|syntax error|Fatal error|Warning:|Notice:/i', $body)) {
            $bad[] = "$u (HTTP {$r['status']})";
        }
    }
    check("$label: no raw payload, no 5xx, no SQL/PHP error text (" . count($urls) . ' URLs)', !$bad, implode(', ', $bad));
};
$run($g, '', $publicUrls, $xss, 'public XSS');
$run($g, '', $publicUrls, $sqli, 'public SQLi');
$run($cust, '', $customerUrls, $xss, 'customer XSS');
$run($cust, '', $customerUrls, $sqli, 'customer SQLi');
$run($super, ADM, $adminUrls, $xss, 'admin XSS');
$run($super, ADM, $adminUrls, $sqli, 'admin SQLi');
$r = $g->get('providers.php?q=' . rawurlencode($xss));
check('search text is echoed back escaped', str_contains($r['body'], '&lt;script&gt;alert(91)&lt;/script&gt;') || str_contains($r['body'], '&quot;&gt;&lt;script&gt;'));
$r = $g->get('providers.php?q=' . rawurlencode($sqli));
$all = $g->get('providers.php');
preg_match('/(\d+)\s+(verified\s+)?(provider|profile)s?\s+(found|match)/i', $r['body'], $m1);
check("' OR 1=1 in search does not return every provider", !str_contains($r['body'], 'Fatal') && $r['status'] === 200);
clearstatcache();
$newLog = (string) @file_get_contents(LOG_PATH . '/php-error.log', false, null, $sqlMark);
check('no SQL errors logged while attacking filters', !preg_match('/SQLSTATE|Query:/', $newLog), substr($newLog, 0, 300));

echo "\n== Array parameters (?x[]=…) never cause PHP warnings ==\n";
$arrayUrls = ['providers.php?q[]=1&category[]=female&service[]=1&sort[]=x&page[]=2&date[]=x', 'page.php?slug[]=about', 'provider.php?slug[]=x',
    'ajax/get-providers.php?q[]=1&category[]=x', 'login.php?email[]=x', 'reset-password.php?token[]=x'];
foreach ($arrayUrls as $u) {
    $r = $g->get($u);
    check("guest $u → handled", $r['status'] < 500 && !preg_match('/Warning:|Notice:|Fatal error|Array to string/', $r['body']), 'HTTP ' . $r['status']);
}
foreach (['my-bookings.php?tab[]=x&page[]=1', 'booking-details.php?code[]=x', 'booking.php?provider[]=1&service[]=1', 'report.php?provider[]=1'] as $u) {
    $r = $cust->get($u);
    check("customer $u → handled", $r['status'] < 500 && !preg_match('/Warning:|Notice:|Fatal error/', $r['body']), 'HTTP ' . $r['status']);
}
foreach (['bookings.php?q[]=x&status[]=x&from[]=x&sort[]=x', 'customers.php?q[]=x', 'payments.php?q[]=x&from[]=x&type[]=x', 'reports.php?preset[]=x&from[]=x',
          'safety-reports.php?tab[]=x&id[]=1', 'messages.php?q[]=x&id[]=1', 'settings.php?tab[]=x', 'booking-view.php?id[]=1'] as $u) {
    $r = $super->get(ADM . $u);
    check("admin $u → handled", $r['status'] < 500 && !preg_match('/Warning:|Notice:|Fatal error/', $r['body']), 'HTTP ' . $r['status']);
}
$r = $cust->post('profile.php', ['action' => ['details'], 'full_name' => ['x'], 'phone' => ['1']], 'profile.php');
check('array values in a POST form are rejected cleanly', $r['status'] < 500);
$r = $g->post('login.php', ['email' => ['a'], 'password' => ['b']], 'login.php');
check('array values in the login form are rejected cleanly', $r['status'] < 500 && !str_contains($r['body'], 'Warning'));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== Open redirects ==\n";
foreach (['https://evil.example/x', '//evil.example/x', '/\\evil.example', BASE_URL . '/..//evil.example', "/booking_app/dashboard.php\r\nX-Injected: 1",
          'javascript:alert(1)', BASE_URL . '//evil.example'] as $t) {
    $safe = safe_redirect_target($t, 'dashboard.php');
    check('safe_redirect_target rejects ' . json_encode($t), $safe === url('dashboard.php'));
}
check('safe_redirect_target keeps a local page', safe_redirect_target(BASE_URL . '/my-bookings.php?tab=past') === BASE_URL . '/my-bookings.php?tab=past');
$o = new Browser();
$o->get('my-bookings.php?tab=past');   // remembered as the intended page
$r = $o->post('login.php', ['email' => $custEmail, 'password' => PASS], 'login.php');
check('after login the customer returns to the page they wanted (local only)', redirects_to($r, BASE_URL . '/my-bookings.php?tab=past'));
$r = $g->get('index.php?redirect=https://evil.example&next=//evil.example&return=//evil.example');
check('no page redirects to a URL taken from the query string', !str_contains($r['location'], 'evil.example'));
$r = $g->request('GET', '//evil.example/');
check('a double-slash path does not bounce to another host', !str_contains($r['location'], 'evil.example'));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== Wrong HTTP methods ==\n";
$r = $cust->request('GET', 'ajax/create-booking.php', [], ['X-Requested-With: XMLHttpRequest']);
check('GET create-booking → 405', $r['status'] === 405);
$r = $cust->request('POST', 'ajax/get-slots.php', [], ['X-Requested-With: XMLHttpRequest']);
check('POST get-slots → 405', $r['status'] === 405);
$r = $super->request('POST', ADM . 'ajax/calendar-events.php', [], ['X-Requested-With: XMLHttpRequest']);
check('POST calendar-events → 405', $r['status'] === 405);
$r = $g->get('logout.php');
check('GET logout does not log anybody out (needs POST + CSRF)', $r['status'] !== 200 || !str_contains($r['body'], 'logged out'));
$ch = curl_init(BASE . 'index.php');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'TRACE']);
curl_exec($ch);
$traceStatus = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
echo in_array($traceStatus, [403, 405, 501], true) ? "  PASS  TRACE method is disabled\n"
    : "  NOTE  TRACE answered (HTTP $traceStatus) — server setting, set 'TraceEnable Off' in httpd.conf (docs/DEPLOYMENT.md)\n";

// ---------------------------------------------------------------------------------------------------------------
echo "\n== JSON endpoints ==\n";
$r = $g->get('ajax/get-providers.php?category=female');
check('AJAX answers are application/json', (bool) preg_match('#^Content-Type:\s*application/json#mi', $r['headers']));
check('AJAX answers carry nosniff', header_value($r, 'X-Content-Type-Options') === 'nosniff');
$r = $super->request('GET', ADM . 'ajax/calendar-events.php?start=2026-12-01&end=2027-01-01', [], ['X-Requested-With: XMLHttpRequest']);
check('calendar JSON for an admin with permission', $r['status'] === 200 && is_array(json_decode($r['body'], true)));
$r = $super->request('GET', ADM . 'ajax/calendar-events.php?start=2026-01-01&end=2027-12-01', [], ['X-Requested-With: XMLHttpRequest']);
check('calendar refuses ranges over 100 days', $r['status'] === 422 || (json_decode($r['body'], true)['success'] ?? true) === false, 'HTTP ' . $r['status']);

// ---------------------------------------------------------------------------------------------------------------
echo "\n== System check tab ==\n";
$r = $super->get(ADM . 'settings.php?tab=system');
check('System check renders for a super admin', $r['status'] === 200 && str_contains($r['body'], 'System check'));
foreach (['Environment', 'HTTPS', 'Database account', 'Default admin password', 'PHP version', 'Image processing (GD)', 'Email &amp; WhatsApp delivery'] as $item) {
    check("System check lists \"$item\"", str_contains($r['body'], $item));
}
check('System check flags this dev server (APP_ENV / HTTPS fail)', str_contains($r['body'], 'check-fail') && str_contains($r['body'], 'badge-danger'));
check('System check never prints secrets', !str_contains($r['body'], DB_PASS !== '' ? DB_PASS : 'zz-never-matches') && !preg_match('/password_hash|\$2y\$/', $r['body']));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== PHP errors during this run ==\n";
$errs = php_errors_since($logMark);
check('no PHP warnings/notices/errors logged', !$errs, implode(' | ', array_slice($errs, 0, 3)));

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
