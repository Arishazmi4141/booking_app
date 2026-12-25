<?php
/**
 * Phase 12 static code audit (command line only, no Apache or database needed).
 * Reads the project's own PHP/JS files and fails when a security rule from CLAUDE.md §9/§10 is broken:
 * guards on every admin page and AJAX file, login on customer account pages, CSRF on every POST handler and form,
 * no unescaped echoes, no request data concatenated into SQL, no dangerous functions, CSP-safe markup (no inline
 * handlers/styles, nonce on inline scripts), rel="noopener" on new-tab links, audit log on admin writes,
 * protected folders, no leftovers (dev pages, old credentials, debug output) and a syntax check of every file.
 * Run:  C:\xampp\php\php.exe tests/audit-test.php
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

$root = realpath(__DIR__ . '/..');
$adminDir = 'booking@1937admin';

$passed = 0;
$failed = 0;
function check($label, $condition, $extra = '')
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label" . ($extra !== '' ? "  [$extra]" : '') . "\n";
    }
}

/** Project files (relative paths, forward slashes) with the given extension — third-party and test code excluded. */
function project_files($ext)
{
    global $root;
    $skip = '#^(libs|fonts|\.github|tests|uploads|logs|cgi-bin)/#';
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        if (!preg_match($skip, $rel) && strtolower($file->getExtension()) === $ext) {
            $out[] = $rel;
        }
    }
    sort($out);
    return $out;
}

function src($rel)
{
    global $root;
    return (string) file_get_contents($root . '/' . $rel);
}

/** "file:line" for every line of $rel matching $regex (optionally ignoring lines that match $unless). */
function matching_lines($rel, $regex, $unless = null)
{
    $hits = [];
    foreach (preg_split('/\R/', src($rel)) as $i => $line) {
        if (preg_match($regex, $line) && ($unless === null || !preg_match($unless, $line))) {
            $hits[] = $rel . ':' . ($i + 1);
        }
    }
    return $hits;
}

$php = project_files('php');
$js = array_values(array_filter(project_files('js'), fn($f) => !str_starts_with($f, 'libs/')));
$pages = array_values(array_filter($php, fn($f) => !preg_match('#(^|/)(functions|include|config|classes|database)/#', $f)));
echo 'Auditing ' . count($php) . ' PHP files (' . count($pages) . ' pages/endpoints) and ' . count($js) . " JS files\n";

// ---------------------------------------------------------------------------------------------------------------
echo "\n[1] Admin pages and AJAX: auth guard + permission\n";
$adminPublic = ['index.php', 'forgot-password.php', 'reset-password.php', 'logout.php'];   // login-type pages
$adminAnyRole = ['change-password.php', 'profile.php'];                                    // every admin, own account
$missingAuth = $missingPerm = [];
foreach ($pages as $f) {
    if (!str_starts_with($f, $adminDir . '/')) {
        continue;
    }
    $name = substr($f, strlen($adminDir) + 1);
    if (in_array($name, $adminPublic, true)) {
        continue;
    }
    $s = src($f);
    if (!preg_match("#require_once __DIR__ \\. '(/\\.\\.)?/include/auth\\.php'#", $s)) {
        $missingAuth[] = $f;
    }
    if (!in_array($name, $adminAnyRole, true) && !preg_match("/require_permission\\('[a-z_]+'\\)/", $s)) {
        $missingPerm[] = $f;
    }
}
check('every admin page / AJAX file includes include/auth.php', !$missingAuth, implode(', ', $missingAuth));
check('every admin page / AJAX file (except own-account pages) calls require_permission()', !$missingPerm, implode(', ', $missingPerm));
foreach ($adminPublic as $name) {
    check("public admin page $name does NOT include the guard (would loop on login)",
        !str_contains(src("$adminDir/$name"), "/include/auth.php'"));
}
$authSrc = src("$adminDir/include/auth.php");
check('admin include/auth.php calls require_admin()', str_contains($authSrc, 'require_admin()'));

// ---------------------------------------------------------------------------------------------------------------
echo "\n[2] Customer pages and AJAX that need a login call require_customer()\n";
$customerOnly = ['addresses.php', 'booking-details.php', 'booking-success.php', 'booking.php', 'dashboard.php',
    'my-bookings.php', 'notifications.php', 'profile.php', 'report.php',
    'ajax/create-booking.php', 'ajax/geocode.php', 'ajax/get-available-dates.php', 'ajax/get-slots.php'];
foreach ($customerOnly as $f) {
    check("$f calls require_customer()", (bool) preg_match('/^\s*require_customer\(\);/m', src($f)));
}
// Owner scoping: customer booking lookups always filter by the logged-in customer.
check('find_customer_booking() filters by customer_id', (bool) preg_match('/function find_customer_booking.*?customer_id = \?/s', src('functions/booking.php')));

// ---------------------------------------------------------------------------------------------------------------
echo "\n[3] CSRF: every POST handler verifies the token, every POST form carries it\n";
$noVerify = $formGap = [];
foreach ($pages as $f) {
    $s = src($f);
    $handlesPost = preg_match('/is_post\(\)|===\s*\'POST\'|\$_POST\b|\bpost\(\'|post_raw\(/', $s);
    if ($handlesPost && !str_contains($s, 'verify_csrf()')) {
        $noVerify[] = $f;
    }
}
foreach ($php as $f) {
    $forms = preg_match_all('/<form\b[^>]*method="post"/i', src($f));
    $tokens = substr_count(src($f), 'csrf_field()');
    if ($forms > $tokens) {
        $formGap[] = "$f ($forms forms, $tokens tokens)";
    }
}
check('every file that handles POST calls verify_csrf()', !$noVerify, implode(', ', $noVerify));
check('every method="post" form has csrf_field()', !$formGap, implode(', ', $formGap));
$getForms = [];
foreach ($php as $f) {
    $getForms = array_merge($getForms, matching_lines($f, '/<form\b/i', '/\smethod="(get|post)"/i'));   // one <form …> per line
}
check('no <form> without an explicit method (avoids accidental GET submits of private data)', !$getForms, implode(', ', $getForms));
$sec = src('functions/security.php');
check('csrf_is_valid() compares with hash_equals()', (bool) preg_match('/function csrf_is_valid.*?hash_equals/s', $sec));
check('verify_csrf() answers 403', (bool) preg_match('/function verify_csrf.*?403/s', $sec));

// ---------------------------------------------------------------------------------------------------------------
echo "\n[4] XSS: no unescaped variable output\n";
$raw = [];
foreach ($php as $f) {
    $raw = array_merge($raw, matching_lines($f, '/<\?=\s*\$[A-Za-z_][\w\[\]\'"\->]*\s*;?\s*\?>/'));
    $raw = array_merge($raw, matching_lines($f, '/\b(echo|print)\s+\$(?!this)/'));
}
check('no raw <?= $var ?> / echo $var (use e() or (int))', !$raw, implode(', ', array_slice($raw, 0, 10)));
$jsHtml = [];
foreach ($js as $f) {
    $jsHtml = array_merge($jsHtml, matching_lines($f, '/\.innerHTML\s*=|insertAdjacentHTML|document\.write|\beval\(|new Function\(/',
        "/innerHTML\s*=\s*''|\/\/ server-rendered, escaped HTML/"));
}
check('JS never writes HTML from data (only the escaped server-rendered listing)', !$jsHtml, implode(', ', $jsHtml));
check('e() uses htmlspecialchars with ENT_QUOTES + UTF-8',
    (bool) preg_match("/function e\\(.*?return htmlspecialchars\\(.*ENT_QUOTES.*'UTF-8'\\);/s", src('functions/helpers.php')));
check('window.PAGE JSON is encoded with JSON_HEX_TAG (customer + admin)',
    str_contains(src('include/header.php'), 'JSON_HEX_TAG') && str_contains(src("$adminDir/include/header.php"), 'JSON_HEX_TAG'));

// ---------------------------------------------------------------------------------------------------------------
echo "\n[5] SQL: request data never concatenated into a query\n";
$sqlConcat = [];
$sqlWord = '/\b(SELECT|INSERT INTO|UPDATE|DELETE FROM|WHERE|ORDER BY|GROUP BY|LIMIT|VALUES)\b/';
foreach ($php as $f) {
    foreach (preg_split('/\R/', src($f)) as $i => $line) {
        if (preg_match($sqlWord, $line)
            && preg_match('/\$_(GET|POST|REQUEST|COOKIE|SERVER)\b|[.{]\s*(get|post|post_raw)\(/', $line)) {
            $sqlConcat[] = "$f:" . ($i + 1);
        }
    }
}
check('no $_GET/$_POST/get()/post() inside SQL text', !$sqlConcat, implode(', ', $sqlConcat));
$cfg = src('config/config.php');
check('PDO uses real prepared statements (EMULATE_PREPARES false)', (bool) preg_match('/ATTR_EMULATE_PREPARES\s*=>\s*false/', $cfg));
check('PDO throws internally (ERRMODE_EXCEPTION)', str_contains($cfg, 'ERRMODE_EXCEPTION'));
check('strict SQL mode forced per connection', str_contains($cfg, 'STRICT_TRANS_TABLES') || str_contains($cfg, 'STRICT_ALL_TABLES'));
$dynamicOrder = [];
foreach ($php as $f) {
    $dynamicOrder = array_merge($dynamicOrder, matching_lines($f, '/ORDER BY[^"\']*["\']\s*\.\s*\$(?!orderSql|sortSql|order\b|orderBy|sorts?\[)/'));
}
check('dynamic ORDER BY only from whitelisted variables', !$dynamicOrder, implode(', ', $dynamicOrder));

// ---------------------------------------------------------------------------------------------------------------
echo "\n[6] Dangerous functions and debug leftovers\n";
$danger = [];
$allowed = ['ajax/geocode.php:md5', 'config/config.php:addslashes', 'config/config.php:exec'];   // cache key; legacy unused helper; PDO ->exec
foreach ($php as $f) {
    foreach (preg_split('/\R/', src($f)) as $i => $line) {
        if (preg_match_all('/(?<![\w$])(->)?(eval|exec|shell_exec|system|passthru|popen|proc_open|pcntl_exec|assert|create_function|unserialize|extract|parse_str|phpinfo|md5|sha1|rand|mt_rand|uniqid|var_dump|var_export|print_r|debug_zval_dump|addslashes|base64_decode|move_uploaded_file|copy|file_get_contents|fsockopen|curl_exec)\s*\(/', $line, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $fn = $hit[2];
                $key = "$f:$fn";
                if (in_array($key, $allowed, true)) {
                    continue;
                }
                // File/network functions are fine in the few places built for them.
                if ($fn === 'move_uploaded_file' && $f === 'functions/upload.php') continue;
                if ($fn === 'copy' && $f === 'functions/upload.php') continue;
                if ($fn === 'file_get_contents' && in_array($f, ['ajax/geocode.php', 'functions/upload.php', "$adminDir/file.php"], true)) continue;
                if ($fn === 'curl_exec' && $f === 'ajax/geocode.php') continue;
                if ($hit[1] === '->' && $fn === 'exec' && $f === 'config/config.php') continue;
                $danger[] = "$f:" . ($i + 1) . " $fn()";
            }
        }
    }
}
check('no eval/exec/shell/unserialize/extract/weak hashes/weak random/debug output', !$danger, implode(', ', $danger));
$includeVar = [];
foreach ($php as $f) {
    $includeVar = array_merge($includeVar, matching_lines($f, '/\b(include|require)(_once)?\s*\(?\s*\$/'));
}
check('no include/require of a variable path', !$includeVar, implode(', ', $includeVar));
check('nobody calls the legacy $db->addStr()', !array_filter($php, fn($f) => $f !== 'config/config.php' && str_contains(src($f), 'addStr(')));
$consoleLogs = [];
foreach ($js as $f) {
    $consoleLogs = array_merge($consoleLogs, matching_lines($f, '/console\.(log|debug|dir|table)\(/'));
}
check('no console.log/debug left in our JS', !$consoleLogs, implode(', ', $consoleLogs));
check('random_code() uses random_int (cryptographically secure)', (bool) preg_match('/function random_code.*?random_int/s', src('functions/helpers.php')));
check('passwords hashed with password_hash(PASSWORD_DEFAULT)', substr_count(implode("\n", array_map('src', $php)), 'PASSWORD_DEFAULT') >= 4);
$pwCompare = [];
foreach ($php as $f) {
    $pwCompare = array_merge($pwCompare, matching_lines($f, '/password_hash[\'"]?\]?\s*(===|==|!=)/'));
}
check('password hashes never compared with == (only password_verify)', !$pwCompare, implode(', ', $pwCompare));

// ---------------------------------------------------------------------------------------------------------------
echo "\n[7] Content-Security-Policy friendly markup\n";
$inlineHandlers = $inlineStyles = $bareScripts = $jsUrls = [];
foreach ($php as $f) {
    $inlineHandlers = array_merge($inlineHandlers, matching_lines($f, '/<[a-z][^>]*\son[a-z]+\s*=\s*["\']/i'));
    $inlineStyles = array_merge($inlineStyles, matching_lines($f, '/<[a-z][^>]*\sstyle\s*=\s*["\']/i'));
    $bareScripts = array_merge($bareScripts, matching_lines($f, '/<script(?![^>]*\bsrc=)(?![^>]*csp_nonce_attr\(\))[^>]*>/i', '#^\s*(\*|//|/\*)#'));
    $jsUrls = array_merge($jsUrls, matching_lines($f, '/href\s*=\s*["\']\s*javascript:/i'));
}
foreach ($js as $f) {
    $inlineHandlers = array_merge($inlineHandlers, matching_lines($f, '/\son(click|load|error|submit|change|input|mouse\w+)=\\\\?["\']/i'));
    $inlineStyles = array_merge($inlineStyles, matching_lines($f, '/<[a-z][^>\']*\sstyle=\\\\?["\']/i'));
}
check('no inline event handlers (onclick=… is blocked by the CSP)', !$inlineHandlers, implode(', ', $inlineHandlers));
check('no style="…" attributes in our markup', !$inlineStyles, implode(', ', $inlineStyles));
check('every inline <script> carries the CSP nonce', !$bareScripts, implode(', ', $bareScripts));
check('no javascript: links', !$jsUrls, implode(', ', $jsUrls));
check('CSP has no unsafe-inline / unsafe-eval for scripts',
    (bool) preg_match("/script-src 'self' 'nonce-/", $sec) && !preg_match("/script-src[^;\n]*unsafe-(inline|eval)/", $sec));
check('CSP forbids plugins, base-uri and foreign form targets',
    str_contains($sec, "object-src 'none'") && str_contains($sec, "base-uri 'self'") && str_contains($sec, "form-action 'self'"));

// ---------------------------------------------------------------------------------------------------------------
echo "\n[8] Links that open a new tab use rel=\"noopener\"\n";
$blank = [];
foreach (array_merge($php, $js) as $f) {
    $blank = array_merge($blank, matching_lines($f, '/target=\\\\?["\']_blank/', '/rel=\\\\?["\'][^"\']*noopener/'));
}
check('every target="_blank" has rel="noopener"', !$blank, implode(', ', $blank));
check('CMS sanitiser forces rel="noopener noreferrer nofollow" on links', str_contains(src('functions/content.php'), 'noopener noreferrer nofollow'));

// ---------------------------------------------------------------------------------------------------------------
echo "\n[9] Admin writes are written to the activity log\n";
$noLog = [];
$logExempt = ['forgot-password.php' => 'sends a link only', 'notifications.php' => 'read/unread state only',
              'logout.php' => null];
foreach ($pages as $f) {
    if (!str_starts_with($f, $adminDir . '/') || str_contains($f, '/ajax/')) {
        continue;
    }
    $name = substr($f, strlen($adminDir) + 1);
    $s = src($f);
    if (str_contains($s, 'verify_csrf()') && !array_key_exists($name, $logExempt)
        && !str_contains($s, 'log_activity(') && !str_contains($s, 'INSERT INTO admin_activity_log')) {
        $noLog[] = $f;
    }
}
check('every admin page that saves something writes admin_activity_log', !$noLog, implode(', ', $noLog));
check('admin logout is logged', str_contains(src("$adminDir/logout.php"), 'log_activity(') || str_contains(src("$adminDir/logout.php"), 'admin_activity_log'));
check('private ID document views are logged', str_contains(src("$adminDir/file.php"), 'log_activity('));

// ---------------------------------------------------------------------------------------------------------------
echo "\n[10] Protected folders, uploads, leftovers\n";
$denied = ['config', 'functions', 'classes', 'include', 'logs', 'docs', 'tests', 'uploads/private',
    "$adminDir/include", "$adminDir/functions", "$adminDir/database"];
foreach ($denied as $d) {
    $h = @file_get_contents("$root/$d/.htaccess");
    check("$d/.htaccess denies all web access", $h !== false && (bool) preg_match('/^\s*Require all denied/m', $h));
}
$up = (string) @file_get_contents("$root/uploads/.htaccess");
check('uploads/.htaccess turns PHP off and denies script/HTML/SVG files',
    str_contains($up, 'php_flag engine off') && (bool) preg_match('/FilesMatch.*php.*svg/i', $up) && str_contains($up, '-Indexes'));
$rootHt = (string) @file_get_contents("$root/.htaccess");
check('root .htaccess: no directory listing, sensitive extensions blocked, 404 page',
    str_contains($rootHt, '-Indexes') && (bool) preg_match('/sql\|log\|md/', $rootHt) && str_contains($rootHt, 'ErrorDocument 404'));
$badUploads = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/uploads", FilesystemIterator::SKIP_DOTS)) as $file) {
    if (!preg_match('/^(\.htaccess|index\.html|[a-z0-9_-]+\.(jpe?g|png|webp|pdf))$/i', $file->getFilename())) {
        $badUploads[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    }
}
check('uploads/ holds only images/PDFs with safe names', !$badUploads, implode(', ', array_slice($badUploads, 0, 5)));
check('dev-only UI kit pages are gone',
    !file_exists("$root/ui-kit.php") && !file_exists("$root/js/ui-kit.js") && !file_exists("$root/$adminDir/ui-kit.php"));
check('dev_only() helper is gone', !array_filter($php, fn($f) => str_contains(src($f), 'dev_only(')));
check('old production DB credentials are not in config.php', !str_contains($cfg, 'snajorgin'));
check('FCKeditor and old backups are gone', !is_dir("$root/$adminDir/fckeditor") && !glob("$root/$adminDir/database/backup/*.sql"));
check('display_errors is switched off outside development',
    (bool) preg_match("/ini_set\('display_errors',\s*(APP_ENV === 'development' \? '1' : '0'|'0')\)/", $cfg) || str_contains($cfg, "ini_set('display_errors', '0')"));
check('session cookie is HttpOnly + SameSite=Lax', str_contains($cfg, "'httponly' => true") && str_contains($cfg, "'samesite' => 'Lax'"));
check('session uses strict mode (no adopted session ids)', str_contains($cfg, 'session.use_strict_mode'));

// ---------------------------------------------------------------------------------------------------------------
echo "\n[11] Syntax check of every PHP file\n";
$lintErrors = [];
foreach (array_merge($php, array_map(fn($f) => "tests/$f", array_map('basename', glob("$root/tests/*.php")))) as $f) {
    $out = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg("$root/$f") . ' 2>&1', $out, $code);
    if ($code !== 0) {
        $lintErrors[] = $f;
    }
}
check('php -l passes for every project and test file', !$lintErrors, implode(', ', $lintErrors));

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
