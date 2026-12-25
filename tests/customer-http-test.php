<?php
/**
 * Phase 7 customer account HTTP tests (command line only). Needs Apache on :8080.
 * Run:  C:\xampp\php\php.exe tests/customer-http-test.php
 *
 * Creates customers / admins / roles whose emails or names start with "zz-test" / "ZZ Test" and removes all of them
 * (plus uploaded photos, reset tokens, login attempts and notifications) at the end — also after a failure.
 * One request goes to the real OpenStreetMap search (text "Mumbai" only) to test the geocode proxy; if the
 * network is down that check accepts the "unavailable" answer.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../config/config.php';
require_once ADMIN_PATH . '/functions/admin.php';

const BASE = 'http://localhost:8080' . BASE_URL . '/';       // customer site
const ADM  = BASE_URL . '/' . ADMIN_DIR . '/';                // admin pages (root-relative)
const PASS = 'TestPass123';
require_once __DIR__ . '/lib/http-client.php';
$logMark = log_mark();

$tag = 'zz-test-' . strtolower(random_code(5, 'abcdefghjkmnpqrstuvwxyz'));
$hash = password_hash(PASS, PASSWORD_DEFAULT);
$created = ['admins' => [], 'roles' => []];
$mailLog = LOG_PATH . '/mail.log';

function cleanup()
{
    global $db, $tag, $created;
    foreach ($db->getAllData('SELECT id, photo FROM customers WHERE email LIKE ?', ["$tag%"]) ?: [] as $c) {
        if ($c['photo']) {
            delete_upload($c['photo']);
        }
        $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ?", [$c['id']]);
        $db->executeStatement("DELETE FROM password_resets WHERE user_type = 'customer' AND user_id = ?", [$c['id']]);
        $db->executeStatement("DELETE FROM admin_activity_log WHERE entity = 'customer' AND entity_id = ?", [$c['id']]);
        $db->executeStatement('DELETE FROM customers WHERE id = ?', [$c['id']]);
    }
    $db->executeStatement('DELETE FROM login_attempts WHERE identifier LIKE ?', ["$tag%"]);
    foreach ($created['admins'] as $id) {
        $db->executeStatement('DELETE FROM admin_activity_log WHERE admin_id = ?', [$id]);
        $db->executeStatement('DELETE FROM admins WHERE id = ?', [$id]);
    }
    foreach ($created['roles'] as $id) {
        $db->executeStatement('DELETE FROM roles WHERE id = ?', [$id]);
    }
}
register_shutdown_function('cleanup');

function cust($email)
{
    global $db;
    return $db->getData('SELECT * FROM customers WHERE email = ?', [$email]) ?: null;
}

function make_customer($name, $status = 'active', $dob = '1990-05-05')
{
    global $db, $tag, $hash;
    $email = "$tag-$name@example.test";
    $db->insertData('INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, status, age_confirmed_at, terms_accepted_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
        ["ZZ Test $name", $email, '9876543210', $hash, $dob, $status]);
    return cust($email);
}

function make_role($name, array $modules)
{
    global $db, $created;
    $id = (int) $db->insertData('INSERT INTO roles (name, is_super) VALUES (?, 0)', ["ZZ Test $name"]);
    foreach ($modules as $m) {
        $db->insertData('INSERT INTO role_permissions (role_id, module) VALUES (?, ?)', [$id, $m]);
    }
    $created['roles'][] = $id;
    return $id;
}

function make_admin($name, $roleId)
{
    global $db, $tag, $hash, $created;
    $email = "$tag-$name@example.test";
    $id = (int) $db->insertData("INSERT INTO admins (role_id, name, email, password_hash, status) VALUES (?, ?, ?, ?, 'active')", [$roleId, "ZZ Test $name", $email, $hash]);
    $created['admins'][] = $id;
    return $email;
}

function customer_login(Browser $b, $email, $password = PASS)
{
    return $b->post('login.php', ['email' => $email, 'password' => $password], 'login.php');
}

function admin_login(Browser $b, $email)
{
    $b->get(ADM . 'index.php');
    return $b->post(ADM . 'index.php', ['email' => $email, 'password' => PASS]);
}

/** The newest reset link for this email in logs/mail.log → raw token, or ''. */
function token_from_mail($email)
{
    global $mailLog;
    clearstatcache();
    $log = (string) @file_get_contents($mailLog);
    $pos = strrpos($log, "To: $email");
    if ($pos === false) {
        $pos = strrpos($log, $email);
    }
    if ($pos === false) {
        return '';
    }
    return preg_match('/reset-password\.php\?token=([a-f0-9]{64})/', substr($log, $pos), $m) ? $m[1] : '';
}

$jpg = sys_get_temp_dir() . '/zz-test-me.jpg';
$img = imagecreatetruecolor(300, 300);
imagefill($img, 0, 0, imagecolorallocate($img, 40, 120, 160));
imagejpeg($img, $jpg, 90);
imagedestroy($img);
$fake = sys_get_temp_dir() . '/zz-test-fake.jpg';
file_put_contents($fake, "<?php system('dir'); ?>");

$adult = '1992-03-15';
$minor = date('Y-m-d', strtotime('-17 years'));
$justAdult = date('Y-m-d', strtotime('-' . minimum_age() . ' years'));
$reg = fn(array $over = []) => array_merge([
    'full_name' => 'ZZ Test Rahul', 'email' => "$tag-rahul@example.test", 'phone' => '+91 98200 11111', 'date_of_birth' => $adult,
    'password' => PASS, 'password_confirm' => PASS, 'age_confirm' => '1', 'terms' => '1', 'website' => '',
], $over);

// ---------------------------------------------------------------------------------------------
echo "== Guests ==\n";
$g = new Browser();
foreach (['dashboard.php', 'profile.php', 'addresses.php', 'notifications.php'] as $p) {
    check("guest → login: $p", redirects_to($g->get($p), 'login.php'));
}
$r = $g->request('GET', 'ajax/geocode.php?q=Mumbai', [], ['X-Requested-With: XMLHttpRequest']);
check('geocode proxy needs login (401 JSON)', $r['status'] === 401 && str_contains($r['body'], '"success":false'));
$r = $g->get('logout.php');
check('GET logout does nothing harmful (redirect)', redirects_to($r, 'index.php'));
$r = $g->get('login.php');
check('login page loads with noindex', $r['status'] === 200 && str_contains($r['body'], 'noindex'));

echo "\n== Registration ==\n";
$b = new Browser();
$r = $b->get('register.php');
check('register page loads', $r['status'] === 200 && str_contains($r['body'], 'Create your account'));
$r = $b->post('register.php', $reg(['date_of_birth' => $minor]), 'register.php');
check('17-year-old rejected, no account', str_contains($r['body'], 'or older to create an account') && !cust("$tag-rahul@example.test"));
$r = $b->post('register.php', $reg(['date_of_birth' => date('Y-m-d', strtotime($justAdult . ' +1 day'))]), 'register.php');
check('one day short of ' . minimum_age() . ' rejected', str_contains($r['body'], 'or older to create an account'));
$r = $b->post('register.php', $reg(['date_of_birth' => date('Y-m-d', strtotime('+1 day'))]), 'register.php');
check('future date of birth rejected', str_contains($r['body'], 'Enter your date of birth'));
$r = $b->post('register.php', $reg(['age_confirm' => '', 'terms' => '']), 'register.php');
check('18+ confirmation and terms are required', str_contains($r['body'], 'confirm that you are') && str_contains($r['body'], 'accept the Terms'));
$r = $b->post('register.php', $reg(['password' => 'short', 'password_confirm' => 'short', 'email' => 'bad', 'phone' => '12', 'full_name' => 'A']), 'register.php');
check('weak password, bad email/phone/name all reported', substr_count($r['body'], 'class="form-error"') >= 4 && !cust("$tag-rahul@example.test"));
$r = $b->post('register.php', $reg(['password_confirm' => 'Different123']), 'register.php');
check('password confirmation must match', str_contains($r['body'], 'do not match'));
$r = $b->post('register.php', $reg(['website' => 'http://spam.example']), 'register.php');
check('honeypot: bot gets no account', redirects_to($r, 'login.php') && !cust("$tag-rahul@example.test"));
$r = $b->request('POST', 'register.php', $reg());
check('POST without CSRF → 403', $r['status'] === 403 && !cust("$tag-rahul@example.test"));

$r = $b->post('register.php', $reg(['full_name' => 'ZZ Test <b>Rahul</b>', 'email' => strtoupper("$tag-rahul@example.test"), 'date_of_birth' => $justAdult]), 'register.php');
$c1 = cust("$tag-rahul@example.test");
check('valid registration (exactly ' . minimum_age() . ' today) → dashboard', redirects_to($r, 'dashboard.php') && $c1);
check('email stored lower-case, status active', $c1 && $c1['email'] === "$tag-rahul@example.test" && $c1['status'] === 'active');
check('18+ confirmation + terms timestamps stored', $c1 && $c1['age_confirmed_at'] && $c1['terms_accepted_at']);
check('password stored as bcrypt hash, not plain text', $c1 && str_starts_with($c1['password_hash'], '$2y$') && password_verify(PASS, $c1['password_hash']));
$dash = $b->follow();
check('logged in after registering; name escaped on dashboard', $dash['status'] === 200 && str_contains($dash['body'], 'Hello, ZZ') && !str_contains($dash['body'], '<b>Rahul</b>'));
check('welcome message went through send_mail()', str_contains((string) file_get_contents($mailLog), "$tag-rahul@example.test"));
check('register page redirects when already logged in', redirects_to($b->get('register.php'), 'dashboard.php'));

$b2 = new Browser();
$r = $b2->post('register.php', $reg(), 'register.php');
check('duplicate email refused', str_contains($r['body'], 'already exists'));

// Session limit: 3 accounts per browser session per hour
$b3 = new Browser();
foreach (['r1', 'r2', 'r3'] as $n) {
    $b3->post('register.php', $reg(['email' => "$tag-$n@example.test"]), 'register.php');
    $b3->post('logout.php', [], 'dashboard.php');
}
$r = $b3->post('register.php', $reg(['email' => "$tag-r4@example.test"]), 'register.php');
check('4th account from the same session in an hour refused', str_contains($r['body'], 'Too many accounts') && !cust("$tag-r4@example.test") && cust("$tag-r3@example.test"));

echo "\n== Login / logout / sessions ==\n";
$active = make_customer('active');
$blocked = make_customer('blocked', 'blocked');
$l = new Browser();
$r = customer_login($l, $active['email'], 'WrongPass99');
$wrong = $r['body'];
$r = customer_login($l, "$tag-nobody@example.test", 'WrongPass99');
check('wrong password and unknown email give the same message', str_contains($wrong, 'Incorrect email or password') && str_contains($r['body'], 'Incorrect email or password'));
$r = customer_login($l, $blocked['email']);
check('blocked account cannot log in', str_contains($r['body'], 'has been blocked') && redirects_to($l->get('dashboard.php'), 'login.php'));
$l->get('addresses.php');                                  // remembered as the intended page
$guestSid = $l->cookie('BKSESSID');
$r = customer_login($l, strtoupper($active['email']));
check('login (email case-insensitive) returns to the page that was requested', redirects_to($r, 'addresses.php'));
check('last login time recorded', (bool) cust($active['email'])['last_login_at']);
check('login issues a new session id (no session fixation)', $guestSid !== '' && $l->cookie('BKSESSID') !== $guestSid);
$r = $l->request('POST', 'logout.php', []);
check('logout without CSRF → 403 and still logged in', $r['status'] === 403 && $l->get('dashboard.php')['status'] === 200);
$l->post('logout.php', [], 'dashboard.php');
check('logout (POST + CSRF) ends the session', redirects_to($l->get('dashboard.php'), 'login.php'));

$lock = make_customer('lockme');
$lb = new Browser();
for ($i = 0; $i < 5; $i++) {
    customer_login($lb, $lock['email'], 'WrongPass99');
}
$r = customer_login($lb, $lock['email']);
check('5 failed logins lock the account (even the right password is refused)', str_contains($r['body'], 'Too many') && redirects_to($lb->get('dashboard.php'), 'login.php'));

// Blocking a logged-in customer ends their session on the next request
$s = new Browser();
customer_login($s, $active['email']);
check('customer logged in', $s->get('dashboard.php')['status'] === 200);
$db->updateData("UPDATE customers SET status = 'blocked' WHERE id = ?", [$active['id']]);
$r = $s->get('dashboard.php');
check('blocked while logged in → logged out on the next request', redirects_to($r, 'login.php') && str_contains($s->follow()['body'], 'has been blocked'));
$db->updateData("UPDATE customers SET status = 'active' WHERE id = ?", [$active['id']]);

echo "\n== Forgot / reset password ==\n";
$f = new Browser();
$before = (int) $db->getProductCount("SELECT COUNT(*) FROM password_resets WHERE user_type = 'customer'");
$r = $f->post('forgot-password.php', ['email' => "$tag-nobody@example.test"], 'forgot-password.php');
$unknownMsg = $f->follow()['body'];
$f->post('forgot-password.php', ['email' => $blocked['email']], 'forgot-password.php');
check('unknown + blocked emails: generic answer, no token created', str_contains($unknownMsg, 'If an account exists') && (int) $db->getProductCount("SELECT COUNT(*) FROM password_resets WHERE user_type = 'customer'") === $before);
$f->post('forgot-password.php', ['email' => $active['email']], 'forgot-password.php');
$token = token_from_mail($active['email']);
check('reset link sent through send_mail() (64-hex token, absolute URL)', strlen($token) === 64 && str_contains((string) file_get_contents($mailLog), APP_ORIGIN . BASE_URL . '/reset-password.php?token='));
check('only the SHA-256 of the token is stored', (bool) $db->getValue('SELECT id FROM password_resets WHERE token_hash = ?', [hash('sha256', $token)]) && !$db->getValue('SELECT id FROM password_resets WHERE token_hash = ?', [$token]));
check('invalid token → "link not valid"', str_contains($f->get('reset-password.php?token=' . str_repeat('a', 64))['body'], 'Link not valid'));
$r = $f->get('reset-password.php?token=' . $token);
check('valid token shows the form', str_contains($r['body'], 'Choose a new password'));
$r = $f->post('reset-password.php', ['token' => $token, 'password' => 'weak', 'password_confirm' => 'weak'], 'reset-password.php?token=' . $token);
check('weak new password rejected', str_contains($r['body'], 'at least one letter and one number'));
$other = new Browser();
customer_login($other, $active['email']);               // another device logged in with the old password
$f->post('reset-password.php', ['token' => $token, 'password' => 'NewPass456', 'password_confirm' => 'NewPass456'], 'reset-password.php?token=' . $token);
check('reset works: new password logs in, old does not', redirects_to(customer_login(new Browser(), $active['email'], 'NewPass456'), 'dashboard.php') && str_contains(customer_login(new Browser(), $active['email'])['body'], 'Incorrect'));
check('the used token cannot be used again', str_contains($f->get('reset-password.php?token=' . $token)['body'], 'Link not valid'));
check('other devices are logged out after a reset', redirects_to($other->get('dashboard.php'), 'login.php'));
$f->post('forgot-password.php', ['email' => $active['email']], 'forgot-password.php');
$t2 = token_from_mail($active['email']);
$db->updateData('UPDATE password_resets SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE token_hash = ?', [hash('sha256', $t2)]);
check('expired token rejected', str_contains($f->get('reset-password.php?token=' . $t2)['body'], 'Link not valid'));
$f->post('forgot-password.php', ['email' => $active['email']], 'forgot-password.php');
$f->post('forgot-password.php', ['email' => $active['email']], 'forgot-password.php');
check('max 3 reset links per hour per account', (int) $db->getProductCount("SELECT COUNT(*) FROM password_resets WHERE user_type = 'customer' AND user_id = ?", [$active['id']]) === 3);
$db->updateData('UPDATE customers SET password_hash = ? WHERE id = ?', [$hash, $active['id']]);   // back to PASS

echo "\n== Profile ==\n";
$p = new Browser();
customer_login($p, $active['email']);
$details = fn(array $over = []) => array_merge(['form' => 'details', 'full_name' => 'ZZ Test Active', 'phone' => '9876500000', 'email' => $active['email'], 'current_password' => ''], $over);
$p->post('profile.php', $details(['full_name' => 'ZZ Test Renamed', 'date_of_birth' => '2015-01-01']), 'profile.php');
$row = cust($active['email']);
check('name + phone updated; date of birth cannot be changed', $row['full_name'] === 'ZZ Test Renamed' && $row['phone'] === '9876500000' && $row['date_of_birth'] === '1990-05-05');
check('header shows the new name', str_contains($p->get('profile.php')['body'], 'ZZ Test Renamed'));
$newEmail = "$tag-moved@example.test";
$r = $p->post('profile.php', $details(['email' => $newEmail]), 'profile.php');
check('changing email without the password is refused', str_contains($r['body'], 'current password to change your email') && cust($active['email']));
$r = $p->post('profile.php', $details(['email' => $blocked['email'], 'current_password' => PASS]), 'profile.php');
check("another customer's email cannot be taken", str_contains($r['body'], 'Another account already uses'));
$p->post('profile.php', $details(['email' => $newEmail, 'current_password' => PASS]), 'profile.php');
check('email changed with the right password; old address is told', (bool) cust($newEmail) && str_contains((string) file_get_contents($mailLog), 'your email address was changed'));
check('still logged in after the email change', $p->get('dashboard.php')['status'] === 200);
$active = cust($newEmail);
$details = fn(array $over = []) => array_merge(['form' => 'details', 'full_name' => 'ZZ Test Active', 'phone' => '9876500000', 'email' => $newEmail, 'current_password' => ''], $over);

$r = $p->post('profile.php', $details(['photo' => new CURLFile($fake, 'image/jpeg', 'x.jpg')]), 'profile.php');
check('PHP disguised as JPG rejected as profile photo', str_contains($r['body'], 'Only JPG, PNG or WEBP') && cust($newEmail)['photo'] === null);
$p->post('profile.php', $details(['photo' => new CURLFile($jpg, 'image/jpeg', 'me.jpg')]), 'profile.php');
$photo1 = cust($newEmail)['photo'];
check('photo saved as WebP in uploads/customers/', (bool) preg_match('#^customers/[a-f0-9]{32}\.webp$#', (string) $photo1) && file_now(UPLOAD_PATH . '/' . $photo1));
check('header avatar shows the photo', str_contains($p->get('dashboard.php')['body'], e(upload_url($photo1))));
$p->post('profile.php', $details(['photo' => new CURLFile($jpg, 'image/jpeg', 'me2.jpg')]), 'profile.php');
$photo2 = cust($newEmail)['photo'];
check('new photo replaces + deletes the old file', $photo2 !== $photo1 && !file_now(UPLOAD_PATH . '/' . $photo1) && file_now(UPLOAD_PATH . '/' . $photo2));
$p->post('profile.php', ['form' => 'remove_photo'], 'profile.php');
check('remove photo deletes the file', cust($newEmail)['photo'] === null && !file_now(UPLOAD_PATH . '/' . $photo2));

$p2 = new Browser();
customer_login($p2, $newEmail);
$r = $p->post('profile.php', ['form' => 'password', 'current_password_pw' => 'Wrong12345', 'password' => 'Changed789', 'password_confirm' => 'Changed789'], 'profile.php');
check('password change needs the current password', str_contains($r['body'], 'current password is not correct'));
$p->post('profile.php', ['form' => 'password', 'current_password_pw' => PASS, 'password' => 'Changed789', 'password_confirm' => 'Changed789'], 'profile.php');
check('password changed; this device stays logged in', password_verify('Changed789', cust($newEmail)['password_hash']) && $p->get('dashboard.php')['status'] === 200);
check('other devices are logged out after a password change', redirects_to($p2->get('dashboard.php'), 'login.php'));
$db->updateData('UPDATE customers SET password_hash = ? WHERE id = ?', [$hash, $active['id']]);
$p = new Browser();
customer_login($p, $newEmail);

echo "\n== Addresses ==\n";
$addr = fn(array $over = []) => array_merge(['action' => 'save', 'label' => 'Home', 'address_line' => '12 Marine Drive, Flat 4B', 'landmark' => 'Near the park',
    'city' => 'Mumbai', 'state' => 'Maharashtra', 'postal_code' => '400020', 'latitude' => '18.9432000', 'longitude' => '72.8236000', 'instructions' => 'Gate 2'], $over);
check('addresses page loads (empty state)', str_contains($p->get('addresses.php')['body'], 'No saved addresses'));
check('add form loads the map picker with the geocode proxy', str_contains($p->get('addresses.php?add=1')['body'], 'data-geocode-url'));
$r = $p->post('addresses.php?add=1', $addr(['address_line' => '', 'city' => '', 'postal_code' => '!!']), 'addresses.php?add=1');
check('missing street/city and bad PIN rejected', substr_count($r['body'], 'class="form-error"') >= 3);
$r = $p->post('addresses.php?add=1', $addr(['longitude' => '']), 'addresses.php?add=1');
check('latitude without longitude rejected', str_contains($r['body'], 'Pick the point on the map again'));
$r = $p->post('addresses.php?add=1', $addr(['latitude' => '123', 'longitude' => '72']), 'addresses.php?add=1');
check('out-of-range coordinates rejected', str_contains($r['body'], 'map position is not valid'));
check('…nothing saved by the invalid attempts', (int) $db->getProductCount('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ?', [$active['id']]) === 0);
$p->post('addresses.php?add=1', $addr(['label' => '<script>x</script>']), 'addresses.php?add=1');
$a1 = $db->getData('SELECT * FROM customer_addresses WHERE customer_id = ? ORDER BY id DESC', [$active['id']]);
check('first address saved with coordinates and becomes the default', $a1 && (int) $a1['is_default'] === 1 && (float) $a1['latitude'] === 18.9432 && $a1['postal_code'] === '400020');
check('address label is escaped', !str_contains($p->get('addresses.php')['body'], '<script>x</script>'));
$p->post('addresses.php?add=1', $addr(['label' => 'Hotel', 'latitude' => '', 'longitude' => '', 'is_default' => '1']), 'addresses.php?add=1');
$a2 = $db->getData('SELECT * FROM customer_addresses WHERE customer_id = ? ORDER BY id DESC', [$active['id']]);
check('second address without a map pin is allowed; made default', $a2['latitude'] === null && (int) $a2['is_default'] === 1);
check('exactly one default address', (int) $db->getProductCount('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ? AND is_default = 1', [$active['id']]) === 1);
$p->post('addresses.php?edit=' . $a1['id'], $addr(['id' => $a1['id'], 'label' => 'Home', 'city' => 'Navi Mumbai']), 'addresses.php?edit=' . $a1['id']);
check('edit saves changes', $db->getValue('SELECT city FROM customer_addresses WHERE id = ?', [$a1['id']]) === 'Navi Mumbai');
$p->post('addresses.php', ['action' => 'default', 'id' => $a1['id']], 'addresses.php');
check('make default switches the default', (int) $db->getValue('SELECT is_default FROM customer_addresses WHERE id = ?', [$a1['id']]) === 1 && (int) $db->getValue('SELECT is_default FROM customer_addresses WHERE id = ?', [$a2['id']]) === 0);
$p->post('addresses.php', ['action' => 'delete', 'id' => $a1['id']], 'addresses.php');
check('deleting the default makes the remaining address default', !$db->getValue('SELECT id FROM customer_addresses WHERE id = ?', [$a1['id']]) && (int) $db->getValue('SELECT is_default FROM customer_addresses WHERE id = ?', [$a2['id']]) === 1);

// Another customer must not see or change these addresses (ID tampering)
$intruder = make_customer('intruder');
$x = new Browser();
customer_login($x, $intruder['email']);
check("other customer's address: edit page → not found", redirects_to($x->get('addresses.php?edit=' . $a2['id']), 'addresses.php') && !str_contains($x->follow()['body'], 'Marine Drive'));
$x->post('addresses.php', ['action' => 'delete', 'id' => $a2['id']], 'addresses.php');
$x->post('addresses.php', $addr(['id' => $a2['id'], 'city' => 'Hacked']), 'addresses.php');
check("other customer's address cannot be deleted or overwritten", $db->getValue('SELECT city FROM customer_addresses WHERE id = ?', [$a2['id']]) === 'Mumbai');
for ($i = 0; $i < CUSTOMER_MAX_ADDRESSES - 1; $i++) {
    $db->insertData("INSERT INTO customer_addresses (customer_id, label, address_line, city) VALUES (?, 'Bulk', 'Some street 1', 'Pune')", [$active['id']]);
}
$r = $p->post('addresses.php?add=1', $addr(), 'addresses.php?add=1');
check('max ' . CUSTOMER_MAX_ADDRESSES . ' addresses per customer', str_contains($r['body'], 'up to ' . CUSTOMER_MAX_ADDRESSES . ' addresses'));

echo "\n== Address search proxy ==\n";
$r = $p->request('GET', 'ajax/geocode.php?q=ab', [], ['X-Requested-With: XMLHttpRequest']);
check('too-short search → 422', $r['status'] === 422);
$r = $p->request('GET', 'ajax/geocode.php?q=Mumbai&countrycodes=in', [], ['X-Requested-With: XMLHttpRequest']);
$json = json_decode($r['body'], true);
check('search returns JSON results (or a clean "unavailable" when offline)', ($r['status'] === 200 && $json['success'] && isset($json['data']['results'])) || $r['status'] === 502, 'status ' . $r['status']);
$r = $p->request('GET', 'ajax/geocode.php?q=Pune+station', [], ['X-Requested-With: XMLHttpRequest']);
check('second search within 1 second → 429 (rate limit)', $r['status'] === 429);

echo "\n== Notifications ==\n";
notify_customer($active['id'], 'test', 'ZZ Test booking update', 'Your booking was confirmed', 'dashboard.php');
notify_customer($active['id'], 'test', 'ZZ Test bad link', null, 'https://evil.example/phish');
$otherNote = (int) notify_customer($intruder['id'], 'test', 'ZZ Test private note', null, null);
$page = $p->get('notifications.php')['body'];
check('notifications listed; bell shows 2 unread', str_contains($page, 'ZZ Test booking update') && str_contains($page, '(2 unread)') && !str_contains($page, 'ZZ Test private note'));
$nid = (int) $db->getValue("SELECT id FROM notifications WHERE recipient_id = ? AND title = 'ZZ Test booking update'", [$active['id']]);
$r = $p->post('notifications.php', ['action' => 'open', 'id' => $nid], 'notifications.php');
check('open → marked read and follows the link', redirects_to($r, 'dashboard.php') && (int) $db->getValue('SELECT is_read FROM notifications WHERE id = ?', [$nid]) === 1);
$bad = (int) $db->getValue("SELECT id FROM notifications WHERE recipient_id = ? AND title = 'ZZ Test bad link'", [$active['id']]);
$r = $p->post('notifications.php', ['action' => 'open', 'id' => $bad], 'notifications.php');
check('a link to another site is never followed', redirects_to($r, 'notifications.php') && !str_contains($r['location'], 'evil'));
$p->post('notifications.php', ['action' => 'open', 'id' => $otherNote], 'notifications.php');
check("another customer's notification cannot be marked read", (int) $db->getValue('SELECT is_read FROM notifications WHERE id = ?', [$otherNote]) === 0);
notify_customer($active['id'], 'test', 'ZZ Test third', null, null);
$p->post('notifications.php', ['action' => 'read_all'], 'notifications.php');
check('mark all as read', (int) $db->getProductCount("SELECT COUNT(*) FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND is_read = 0", [$active['id']]) === 0);
check('dashboard shows stats, empty bookings and notifications', str_contains($p->get('dashboard.php')['body'], 'No upcoming bookings'));

echo "\n== Admin: customers ==\n";
$super = make_admin('super', (int) $db->getValue('SELECT id FROM roles WHERE is_super = 1 LIMIT 1'));
$custOnly = make_admin('custonly', make_role('customers-only', ['dashboard', 'customers']));
$noCust = make_admin('nocust', make_role('no-customers', ['dashboard']));
$an = new Browser();
admin_login($an, $noCust);
check('staff without "customers" permission → 403 (list and detail)', $an->get(ADM . 'customers.php')['status'] === 403 && $an->get(ADM . 'customer-view.php?id=' . $active['id'])['status'] === 403);
$ac = new Browser();
admin_login($ac, $custOnly);
$view = $ac->get(ADM . 'customer-view.php?id=' . $active['id'])['body'];
check('customers-only staff sees the customer but NOT saved addresses', str_contains($view, 'ZZ Test Active') && !str_contains($view, 'Marine Drive') && str_contains($view, 'visible only to staff with the Bookings permission'));
$as = new Browser();
admin_login($as, $super);
$list = $as->get(ADM . 'customers.php?q=' . urlencode($tag))['body'];
check('admin list search finds test customers', str_contains($list, $newEmail) && str_contains($list, $intruder['email']));
check('status tab filter works', str_contains($as->get(ADM . 'customers.php?status=blocked&q=' . urlencode($tag))['body'], $blocked['email']));
check('SQL in search is harmless', $as->get(ADM . 'customers.php?q=' . urlencode("' OR 1=1 -- "))['status'] === 200);
$view = $as->get(ADM . 'customer-view.php?id=' . $active['id'])['body'];
check('super admin sees addresses, DOB/age and terms record', str_contains($view, 'Marine Drive') && str_contains($view, '18+ confirmed') && str_contains($view, 'Terms accepted'));
$cb = new Browser();
customer_login($cb, $intruder['email']);
$as->post(ADM . 'customer-view.php?id=' . $intruder['id'], ['action' => 'block', 'reason' => 'Abusive messages'], ADM . 'customer-view.php?id=' . $intruder['id']);
check('admin block → status blocked + reason logged', cust($intruder['email'])['status'] === 'blocked' && (bool) $db->getValue("SELECT id FROM admin_activity_log WHERE action = 'customer.block' AND entity_id = ? AND details = 'Abusive messages'", [$intruder['id']]));
check('blocked customer is logged out at once', redirects_to($cb->get('dashboard.php'), 'login.php'));
$as->post(ADM . 'customer-view.php?id=' . $intruder['id'], ['action' => 'unblock'], ADM . 'customer-view.php?id=' . $intruder['id']);
check('admin unblock', cust($intruder['email'])['status'] === 'active');
$as->post(ADM . 'customer-view.php?id=' . $intruder['id'], ['action' => 'reset_link'], ADM . 'customer-view.php?id=' . $intruder['id']);
$t3 = token_from_mail($intruder['email']);
check('admin can send a reset link (valid token, logged)', strlen($t3) === 64 && find_password_reset('customer', $t3) !== null && (bool) $db->getValue("SELECT id FROM admin_activity_log WHERE action = 'customer.reset_link' AND entity_id = ?", [$intruder['id']]));
$r = $as->request('POST', ADM . 'customer-view.php?id=' . $intruder['id'], ['action' => 'block']);
check('admin action without CSRF → 403', $r['status'] === 403 && cust($intruder['email'])['status'] === 'active');

@unlink($jpg);
@unlink($fake);
$phpErrors = php_errors_since($logMark);
check('no PHP warnings/notices in logs/php-error.log during the run', !$phpErrors, implode(' | ', array_slice($phpErrors, 0, 3)));

echo "\nResult: $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
