<?php
/**
 * Phase 2 foundation tests (command line only).
 * Run:  C:\xampp\php\php.exe -d extension=gd tests/foundation-test.php
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../config/config.php';

$passed = 0;
$failed = 0;
function check($label, $condition)
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label\n";
    }
}

echo "\n== Database ==\n";
check('connected to ' . DB_NAME, $db->isConnected());
check('MySQL session timezone is ' . DB_TIMEZONE, $db->getValue('SELECT @@session.time_zone') === DB_TIMEZONE);
check('MySQL NOW() matches PHP time (±5s)', abs(strtotime($db->getValue('SELECT NOW()')) - time()) <= 5);
check('prepared statement with parameter', $db->getValue('SELECT ? + 1', [41]) == 42);
check('SQL injection string treated as data', $db->getValue('SELECT ?', ["' OR 1=1 --"]) === "' OR 1=1 --");
check('bad SQL returns false (no fatal)', $db->getData('SELECT * FROM table_that_does_not_exist') === false);
check('bad SQL error is recorded', str_contains((string) $db->getError(), 'table_that_does_not_exist'));
check('setting() returns the default for an unknown key', setting('missing_key', 'x') === 'x');

echo "\n== Escaping & URLs ==\n";
check('e() escapes HTML/quotes', e('<script>"x"&\'</script>') === '&lt;script&gt;&quot;x&quot;&amp;&#039;&lt;/script&gt;');
check('e() handles null', e(null) === '');
check('url()', url('login.php') === '/booking_app/login.php');
check('admin_url()', admin_url('dashboard.php') === '/booking_app/booking@1937admin/dashboard.php');
check('upload_url() placeholder', upload_url('') === '/booking_app/images/placeholder-avatar.svg');
check('safe redirect: local path kept', safe_redirect_target('/booking_app/booking.php?provider=3') === '/booking_app/booking.php?provider=3');
check('safe redirect: external URL rejected', safe_redirect_target('https://evil.com') === '/booking_app/dashboard.php');
check('safe redirect: protocol-relative rejected', safe_redirect_target('//evil.com') === '/booking_app/dashboard.php');
check('safe redirect: //evil inside path rejected', safe_redirect_target('/booking_app//evil.com') === '/booking_app/dashboard.php');
check('safe redirect: other site path rejected', safe_redirect_target('/phpmyadmin/') === '/booking_app/dashboard.php');

echo "\n== Validation ==\n";
check('valid_email ok', valid_email('user@example.com'));
check('valid_email bad', !valid_email('user@'));
check('valid_phone ok (+91 98765 43210)', valid_phone('+91 98765 43210'));
check('valid_phone bad (abc)', !valid_phone('abc123'));
check('valid_phone bad (too short)', !valid_phone('12345'));
check('valid_date ok', valid_date('2026-02-28'));
check('valid_date rejects 2026-02-30', !valid_date('2026-02-30'));
check('valid_date rejects 17/12/2026', !valid_date('17/12/2026'));
check('valid_time ok 09:30', valid_time('09:30'));
check('valid_time rejects 24:00', !valid_time('24:00'));
check('valid_password ok', valid_password('secret123'));
check('valid_password rejects letters only', !valid_password('secretsecret'));
check('valid_password rejects short', !valid_password('ab1'));

echo "\n== Age verification ==\n";
$exactly18 = (new DateTime('today'))->modify('-18 years')->format('Y-m-d');
$oneDayShort = (new DateTime('today'))->modify('-18 years +1 day')->format('Y-m-d');
check("is_adult: exactly 18 today ($exactly18)", is_adult($exactly18));
check("is_adult: 18 tomorrow ($oneDayShort) rejected", !is_adult($oneDayShort));
check('is_adult: future date rejected', !is_adult('2099-01-01'));
check('is_adult: invalid date rejected', !is_adult('not-a-date'));
check('age_from_dob 2000-01-01', age_from_dob('2000-01-01') === (int) date('Y') - 2000 - (date('md') < '0101' ? 1 : 0));

echo "\n== Misc helpers ==\n";
check('random_code length 4', strlen(random_code(4)) === 4);
check('random_code has no ambiguous chars', !preg_match('/[01IOL]/', implode('', array_map(fn() => random_code(8), range(1, 200)))));
$p = paginate(53, 12, 9);
check('paginate clamps page (53 items, 12/page → 5 pages)', $p['pages'] === 5 && $p['page'] === 5 && $p['offset'] === 48);
check('str_limit', str_limit('Hello wonderful world', 5) === 'Hello…');
check('dbClass::slug', $db->slug('  Hello, World -- Test ') === 'hello-world-test');

echo "\n== CSRF ==\n";
$_SESSION = [];
$token = csrf_token();
check('token is 64 hex chars', (bool) preg_match('/^[a-f0-9]{64}$/', $token));
check('token stable within session', csrf_token() === $token);
$_POST['csrf_token'] = $token;
check('valid token accepted (POST field)', csrf_is_valid());
$_POST['csrf_token'] = 'wrong';
check('wrong token rejected', !csrf_is_valid());
unset($_POST['csrf_token']);
$_SERVER['HTTP_X_CSRF_TOKEN'] = $token;
check('valid token accepted (header)', csrf_is_valid());
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
check('missing token rejected', !csrf_is_valid());
check('csrf_field contains token', str_contains(csrf_field(), $token));

echo "\n== Uploads ==\n";
$tmp = sys_get_temp_dir() . '/bk_test_' . bin2hex(random_bytes(4));
mkdir($tmp);
$created = [];

if (!function_exists('imagewebp')) {
    check('GD available (run with -d extension=gd)', false);
} else {
    // Real JPEG 3000x2000 → should be resized to 1600 wide and saved as webp
    $img = imagecreatetruecolor(3000, 2000);
    imagefill($img, 0, 0, imagecolorallocate($img, 139, 30, 79));
    imagejpeg($img, "$tmp/photo.jpg", 90);
    imagedestroy($img);
    $r = process_image("$tmp/photo.jpg", 'tests-tmp');
    $created[] = $r['path'];
    check('valid JPEG accepted', $r['success']);
    if ($r['success']) {
        $saved = UPLOAD_PATH . '/' . $r['path'];
        $size = getimagesize($saved);
        check('saved as webp with random name', (bool) preg_match('#^tests-tmp/[a-f0-9]{32}\.webp$#', $r['path']));
        check('resized to max 1600px', $size[0] === 1600 && $size[1] === 1067);
        check('saved MIME is image/webp', upload_detect_mime($saved) === 'image/webp');
    }

    // PNG with transparency
    $img = imagecreatetruecolor(200, 200);
    imagesavealpha($img, true);
    imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
    imagepng($img, "$tmp/logo.png");
    imagedestroy($img);
    $r = process_image("$tmp/logo.png", 'tests-tmp');
    $created[] = $r['path'];
    check('valid PNG accepted', $r['success']);

    // PHP code disguised as an image
    file_put_contents("$tmp/shell.jpg", "<?php echo 'test-payload'; ?>");
    $r = process_image("$tmp/shell.jpg", 'tests-tmp');
    check('PHP file renamed .jpg rejected', !$r['success']);

    // Polyglot: valid JPEG with PHP appended → accepted but payload stripped by re-encoding
    $img = imagecreatetruecolor(50, 50);
    imagejpeg($img, "$tmp/poly.jpg");
    imagedestroy($img);
    file_put_contents("$tmp/poly.jpg", "<?php echo 'pwned'; ?>", FILE_APPEND);
    $r = process_image("$tmp/poly.jpg", 'tests-tmp');
    $created[] = $r['path'];
    check('JPEG+PHP polyglot: payload removed after re-encode',
        $r['success'] && !str_contains(file_get_contents(UPLOAD_PATH . '/' . $r['path']), '<?php'));

    // GIF not allowed
    $img = imagecreatetruecolor(20, 20);
    imagegif($img, "$tmp/anim.gif");
    imagedestroy($img);
    check('GIF rejected', !process_image("$tmp/anim.gif", 'tests-tmp')['success']);

    // Path traversal in sub-folder
    check('sub-folder traversal rejected', !process_image("$tmp/logo.png", '../../evil')['success']);

    // Private documents
    file_put_contents("$tmp/id.pdf", "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    $r = store_private_document("$tmp/id.pdf", 'tests-tmp');
    $created[] = $r['path'];
    check('PDF document stored in private folder', $r['success'] && str_starts_with($r['path'], 'private/tests-tmp/'));
    file_put_contents("$tmp/fake.pdf", "<?php echo 1; ?>");
    check('fake PDF rejected', !store_private_document("$tmp/fake.pdf", 'tests-tmp')['success']);
}

check('upload_abs_path blocks ../', upload_abs_path('../config/config.php') === null);
check('delete_upload refuses ../', delete_upload('../config/config.php') === false && is_file(ROOT_PATH . '/config/config.php'));

// Clean up test files
foreach (array_filter($created) as $path) {
    delete_upload($path);
}
@rmdir(UPLOAD_PATH . '/tests-tmp');
@rmdir(UPLOAD_PATH . '/private/tests-tmp');
array_map('unlink', glob("$tmp/*"));
rmdir($tmp);
check('test uploads cleaned up', !is_dir(UPLOAD_PATH . '/tests-tmp') && !is_dir(UPLOAD_PATH . '/private/tests-tmp'));

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
