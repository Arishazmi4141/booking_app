<?php
/**
 * Phase 5 admin HTTP tests (command line only). Talks to the running Apache like a browser does.
 * Run:  C:\xampp\php\php.exe tests/admin-http-test.php
 *
 * Creates temporary admins/roles/catalogue rows whose emails/names start with "zz-test" / "ZZ Test",
 * restores every setting it changes, and deletes everything it created at the end (also after a failure).
 * The seeded admin account is never used or modified.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../config/config.php';
require_once ADMIN_PATH . '/functions/admin.php';

const BASE = 'http://localhost:8080' . BASE_URL . '/' . ADMIN_DIR . '/';
const PASS = 'TestPass123';

require_once __DIR__ . '/lib/http-client.php';
$logMark = log_mark();

// ---------------------------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------------------------
$tag = 'zz-test-' . strtolower(random_code(5, 'abcdefghjkmnpqrstuvwxyz'));
$superRoleId = (int) $db->getValue('SELECT id FROM roles WHERE is_super = 1 ORDER BY id LIMIT 1');
$staffRoleId = (int) $db->getValue("SELECT id FROM roles WHERE name = 'Booking Staff'");
$managerRoleId = (int) $db->getValue("SELECT id FROM roles WHERE name = 'Manager'");
$hash = password_hash(PASS, PASSWORD_DEFAULT);
$created = ['admins' => [], 'roles' => [], 'categories' => [], 'services' => [], 'locations' => []];
$originalSettings = [];
foreach ($db->getAllData('SELECT setting_key, setting_value FROM settings') as $row) {
    $originalSettings[$row['setting_key']] = $row['setting_value'];
}
$mailLog = LOG_PATH . '/mail.log';

function make_admin($name, $roleId, $mustChange = 0, $status = 'active')
{
    global $db, $tag, $hash, $created;
    $email = "$tag-$name@example.test";
    $id = (int) $db->insertData(
        'INSERT INTO admins (role_id, name, email, password_hash, status, must_change_password) VALUES (?, ?, ?, ?, ?, ?)',
        [$roleId, "ZZ Test $name", $email, $hash, $status, $mustChange]
    );
    $created['admins'][] = $id;
    return ['id' => $id, 'email' => $email];
}

function cleanup()
{
    global $db, $tag, $created, $originalSettings;
    // Uploaded files created by the tests (also when a test failed half-way).
    foreach ($db->getAllData("SELECT photo FROM admins WHERE email LIKE ? AND photo IS NOT NULL", ["$tag%"]) ?: [] as $row) {
        delete_upload($row['photo']);
    }
    foreach ($db->getAllData("SELECT image FROM categories WHERE slug LIKE 'zz-test%' AND image IS NOT NULL") ?: [] as $row) {
        delete_upload($row['image']);
    }
    $logoNow = (string) $db->getValue("SELECT setting_value FROM settings WHERE setting_key = 'site_logo'");
    if ($logoNow !== '' && $logoNow !== (string) ($originalSettings['site_logo'] ?? '')) {
        delete_upload($logoNow);
    }
    $ids = array_merge($created['admins'], array_column($db->getAllData('SELECT id FROM admins WHERE email LIKE ?', ["$tag%"]) ?: [], 'id'));
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $db->executeStatement("DELETE FROM admin_activity_log WHERE admin_id IN ($in)", $ids);
        $db->executeStatement("DELETE FROM password_resets WHERE user_type = 'admin' AND user_id IN ($in)", $ids);
        $db->executeStatement("DELETE FROM admins WHERE id IN ($in)", $ids);
    }
    $db->executeStatement("DELETE FROM login_attempts WHERE identifier LIKE ?", ["$tag%"]);
    $db->executeStatement("DELETE FROM roles WHERE name LIKE 'ZZ Test%' AND is_super = 0");
    $db->executeStatement("DELETE FROM categories WHERE slug LIKE 'zz-test%'");
    $db->executeStatement("DELETE FROM services WHERE slug LIKE 'zz-test%'");
    $db->executeStatement("DELETE FROM company_locations WHERE name LIKE 'ZZ Test%'");
    foreach ($originalSettings as $k => $v) {
        $db->executeStatement('UPDATE settings SET setting_value = ? WHERE setting_key = ?', [$v, $k]);
    }
}
register_shutdown_function('cleanup');

$super   = make_admin('super', $superRoleId);
$staff   = make_admin('staff', $staffRoleId);
$forced  = make_admin('forced', $managerRoleId, 1);
$off     = make_admin('inactive', $staffRoleId, 0, 'inactive');
$lockme  = make_admin('lockme', $staffRoleId);

// A non-super "staff manager" role: may open staff + dashboard only.
$mgrRoleId = (int) $db->insertData("INSERT INTO roles (name, is_super) VALUES ('ZZ Test StaffMgr', 0)");
$db->insertData("INSERT INTO role_permissions (role_id, module) VALUES (?, 'staff'), (?, 'dashboard')", [$mgrRoleId, $mgrRoleId]);
$staffMgr = make_admin('staffmgr', $mgrRoleId);

// ---------------------------------------------------------------------------------------------
echo "\n== Access without login ==\n";
$b = new Browser();
foreach (['dashboard.php', 'staff.php', 'settings.php', 'categories.php', 'profile.php'] as $page) {
    check("$page redirects guests to login", redirects_to($b->get($page), 'index.php'));
}
$r = $b->request('GET', 'staff.php', [], ['X-Requested-With: XMLHttpRequest']);
check('AJAX request without login → 401 JSON', $r['status'] === 401 && str_contains($r['body'], '"login_url"'));
check('include/ folder is not reachable (403)', $b->get('include/auth.php')['status'] === 403);
check('functions/ folder is not reachable (403)', $b->get('functions/admin.php')['status'] === 403);
check('logout via GET does nothing harmful (redirect)', redirects_to($b->get('logout.php'), 'dashboard.php'));

echo "\n== Login ==\n";
$b = new Browser();
$r = $b->get('index.php');
check('login page loads with CSRF token', $r['status'] === 200 && $b->token() !== '');
check('login page sends X-Frame-Options', stripos($r['headers'], 'X-Frame-Options: SAMEORIGIN') !== false);
check('login page is noindex', str_contains($r['body'], 'noindex'));
$r = $b->request('POST', 'index.php', ['email' => $super['email'], 'password' => PASS]);
check('POST without CSRF token → 403', $r['status'] === 403 && str_contains($r['body'], 'Session expired'));
$r = $b->login($super['email'], 'WrongPass999');
check('wrong password → generic error', $r['status'] === 200 && str_contains($r['body'], 'Incorrect email or password'));
$r = $b->login("$tag-nobody@example.test", 'WrongPass999');
check('unknown email → same generic error', $r['status'] === 200 && str_contains($r['body'], 'Incorrect email or password'));
$r = $b->login($off['email'], PASS);
check('inactive account cannot log in', $r['status'] === 200 && str_contains($r['body'], 'inactive'));
$r = $b->login(strtoupper($super['email']), PASS);
check('correct login (email case-insensitive) → redirect to dashboard', redirects_to($r, 'dashboard.php'), $r['status'] . ' ' . $r['location']);
check('last_login_at recorded', $db->getValue('SELECT last_login_at FROM admins WHERE id = ?', [$super['id']]) !== null);
check('login written to activity log', $db->getProductCount("SELECT COUNT(*) FROM admin_activity_log WHERE admin_id = ? AND action = 'auth.login'", [$super['id']]) === 1);
$r = $b->get('dashboard.php');
check('dashboard loads after login', $r['status'] === 200 && str_contains($r['body'], 'Hello, ZZ'));
check('visiting login page while logged in → dashboard', redirects_to($b->get('index.php'), 'dashboard.php'));

echo "\n== Every Phase 5 page loads for a super admin ==\n";
$pages = ['dashboard.php', 'profile.php', 'staff.php', 'staff.php?add=1', 'staff.php?edit=' . $staff['id'], 'roles.php',
          'roles.php?add=1', 'roles.php?edit=' . $mgrRoleId, 'settings.php', 'settings.php?tab=booking', 'settings.php?tab=email',
          'categories.php', 'categories.php?add=1', 'services.php', 'services.php?add=1', 'locations.php', 'locations.php?add=1'];
foreach ($pages as $page) {
    $r = $b->get($page);
    check("$page → 200", $r['status'] === 200 && str_contains($r['body'], '</html>') && !preg_match('/(Warning|Notice|Fatal error|Deprecated)<\/b>:/', $r['body']), (string) $r['status']);
}
$r = $b->get('dashboard.php');
foreach (['Settings', 'Staff', 'Roles', 'Categories', 'Services', 'Locations'] as $label) {
    check("super admin sidebar shows $label", str_contains($r['body'], "<span>$label</span>"));
}

echo "\n== Logout ==\n";
$r = $b->post('logout.php', [], 'dashboard.php');
check('POST logout → login page', redirects_to($r, 'index.php'));
check('after logout the dashboard needs login again', redirects_to($b->get('dashboard.php'), 'index.php'));
$r = $b->request('POST', 'logout.php', ['csrf_token' => 'wrong']);
check('logout with a wrong CSRF token → 403', $r['status'] === 403 && str_contains($r['body'], 'Session expired'));

echo "\n== Return to the requested page after login ==\n";
$b = new Browser();
$b->get('services.php');
$r = $b->login($super['email'], PASS);
check('login redirects back to services.php', redirects_to($r, 'services.php'), $r['location']);
$b2 = new Browser();
$b2->get('index.php');
$b2->post('index.php', ['email' => $super['email'], 'password' => PASS]);
check('normal login goes to the dashboard', redirects_to($b2->last, 'dashboard.php'));

echo "\n== Login lockout ==\n";
$lb = new Browser();
for ($i = 0; $i < LOGIN_MAX_FAILURES; $i++) {
    $lb->login($lockme['email'], 'WrongPass999');
}
$r = $lb->login($lockme['email'], PASS);
check('after ' . LOGIN_MAX_FAILURES . ' failures even the right password is refused', $r['status'] === 200 && str_contains($r['body'], 'Too many failed login attempts'));
check('lockout is per account: other admins can still log in', redirects_to((new Browser())->login($staff['email'], PASS), 'dashboard.php'));
$db->executeStatement('UPDATE login_attempts SET created_at = created_at - INTERVAL 16 MINUTE WHERE identifier = ?', [$lockme['email']]);
check('lock expires after ' . LOGIN_LOCK_MINUTES . ' minutes', redirects_to($lb->login($lockme['email'], PASS), 'dashboard.php'));
$lb2 = new Browser();
for ($i = 0; $i < LOGIN_MAX_FAILURES - 1; $i++) {
    $lb2->login($lockme['email'], 'WrongPass999');
}
check('a successful login resets the failure count (4 new failures still allowed)', redirects_to($lb2->login($lockme['email'], PASS), 'dashboard.php'));

echo "\n== Permissions (Booking Staff role) ==\n";
$sb = new Browser();
$sb->login($staff['email'], PASS);
check('staff can open the dashboard', $sb->get('dashboard.php')['status'] === 200);
$side = $sb->last['body'];
check('sidebar hides Settings/Staff/Categories for staff', !str_contains($side, '<span>Settings</span>') && !str_contains($side, '<span>Staff</span>') && !str_contains($side, '<span>Categories</span>'));
check('sidebar shows Bookings for staff', str_contains($side, '<span>Bookings</span>'));
foreach (['staff.php', 'roles.php', 'settings.php', 'categories.php', 'services.php', 'locations.php'] as $page) {
    $r = $sb->get($page);
    check("$page → 403 for staff", $r['status'] === 403 && str_contains($r['body'], 'Access denied'));
}
$r = $sb->post('settings.php?tab=general', ['form' => 'general', 'site_name' => 'Hacked'], 'dashboard.php');
check('POST to settings without permission → 403 and nothing saved', $r['status'] === 403 && setting_db('site_name') === $originalSettings['site_name']);
$r = $sb->request('POST', 'categories.php', ['action' => 'save', 'name' => 'x', 'csrf_token' => $sb->token()], ['X-Requested-With: XMLHttpRequest']);
check('AJAX POST without permission → 403 JSON', $r['status'] === 403 && str_contains($r['body'], '"success":false'));
check('staff can open own profile', $sb->get('profile.php')['status'] === 200);

echo "\n== Deactivation takes effect immediately ==\n";
$db->updateData("UPDATE admins SET status = 'inactive' WHERE id = ?", [$staff['id']]);
$r = $sb->get('dashboard.php');
check('deactivated admin is logged out on next request', redirects_to($r, 'index.php'));
check('…and the login page explains why', str_contains($sb->follow()['body'], 'not active'));
$db->updateData("UPDATE admins SET status = 'active' WHERE id = ?", [$staff['id']]);

echo "\n== Idle timeout (" . ADMIN_IDLE_MINUTES . " minutes) ==\n";
$ib = new Browser();
$ib->login($staff['email'], PASS);
$ib->get('dashboard.php');
$sessFile = rtrim(ini_get('session.save_path'), '/\\') . '/sess_' . $ib->cookie('BKSESSID');
$data = is_file($sessFile) ? file_get_contents($sessFile) : '';
check('session file found', $data !== '' && str_contains($data, 'last_activity'));
$old = time() - (ADMIN_IDLE_MINUTES * 60 + 5);
file_put_contents($sessFile, preg_replace('/s:13:"last_activity";i:\d+;/', 's:13:"last_activity";i:' . $old . ';', $data));
$r = $ib->get('dashboard.php');
check('idle session is logged out on the next request', redirects_to($r, 'index.php'));
check('…with an inactivity message', str_contains($ib->follow()['body'], 'minutes of inactivity'));
check('…and the session no longer opens admin pages', redirects_to($ib->get('dashboard.php'), 'index.php'));

echo "\n== Removing a permission takes effect immediately ==\n";
$mb = new Browser();
$mb->login($staffMgr['email'], PASS);
check('staff manager can open staff.php', $mb->get('staff.php')['status'] === 200);
$db->executeStatement("DELETE FROM role_permissions WHERE role_id = ? AND module = 'staff'", [$mgrRoleId]);
check('after removing the permission → 403 on next request', $mb->get('staff.php')['status'] === 403);
$db->insertData("INSERT INTO role_permissions (role_id, module) VALUES (?, 'staff')", [$mgrRoleId]);

echo "\n== Forced password change ==\n";
$fb = new Browser();
$r = $fb->login($forced['email'], PASS);
$r = $fb->get('dashboard.php');
check('account with temporary password is sent to change-password.php', redirects_to($r, 'change-password.php'));
check('other pages are blocked too', redirects_to($fb->get('profile.php'), 'change-password.php'));
$r = $fb->post('change-password.php', ['current_password' => 'nope', 'password' => 'NewPass456', 'password_confirm' => 'NewPass456'], 'change-password.php');
check('wrong current password rejected', $r['status'] === 200 && str_contains($r['body'], 'current password is not correct'));
$r = $fb->post('change-password.php', ['current_password' => PASS, 'password' => PASS, 'password_confirm' => PASS], 'change-password.php');
check('same password rejected', str_contains($r['body'], 'different from the current'));
$r = $fb->post('change-password.php', ['current_password' => PASS, 'password' => 'short', 'password_confirm' => 'short'], 'change-password.php');
check('weak password rejected', str_contains($r['body'], '8–72 characters'));
$r = $fb->post('change-password.php', ['current_password' => PASS, 'password' => 'NewPass456', 'password_confirm' => 'NewPass457'], 'change-password.php');
check('mismatched confirmation rejected', str_contains($r['body'], 'do not match'));
$r = $fb->post('change-password.php', ['current_password' => PASS, 'password' => 'NewPass456', 'password_confirm' => 'NewPass456'], 'change-password.php');
check('valid change → redirect into the panel', redirects_to($r, 'dashboard.php'), $r['location']);
check('must_change_password cleared', (int) $db->getValue('SELECT must_change_password FROM admins WHERE id = ?', [$forced['id']]) === 0);
check('dashboard now opens', $fb->get('dashboard.php')['status'] === 200);
check('new password works for login', redirects_to((new Browser())->login($forced['email'], 'NewPass456'), 'dashboard.php'));

echo "\n== Forgot / reset password ==\n";
$rb = new Browser();
$sizeBefore = is_file($mailLog) ? filesize($mailLog) : 0;
$r = $rb->post('forgot-password.php', ['email' => "$tag-nobody@example.test"], 'forgot-password.php');
check('unknown email → same success message (no account enumeration)', redirects_to($r, 'forgot-password.php') && str_contains($rb->follow()['body'], 'If that email belongs'));
clearstatcache();
check('…and no email is written for it', (is_file($mailLog) ? filesize($mailLog) : 0) === $sizeBefore);
$r = $rb->post('forgot-password.php', ['email' => 'not-an-email'], 'forgot-password.php');
check('invalid email format → validation error', $r['status'] === 200 && str_contains($r['body'], 'valid email'));
$r = $rb->post('forgot-password.php', ['email' => $staff['email']], 'forgot-password.php');
check('known email → same message', redirects_to($r, 'forgot-password.php'));
clearstatcache();
$newMail = substr((string) file_get_contents($mailLog), $sizeBefore);
preg_match('#reset-password\.php\?token=([a-f0-9]{64})#', $newMail, $m);
$token = $m[1] ?? '';
check('reset email written to logs/mail.log with a 64-char token', $token !== '' && str_contains($newMail, 'To: ' . $staff['email']));
check('reset link uses APP_ORIGIN', str_contains($newMail, APP_ORIGIN . BASE_URL . '/' . ADMIN_DIR . '/reset-password.php?token='));
check('only the token hash is stored', $db->getProductCount('SELECT COUNT(*) FROM password_resets WHERE token_hash = ?', [$token]) === 0
    && $db->getProductCount('SELECT COUNT(*) FROM password_resets WHERE token_hash = ?', [hash('sha256', $token)]) === 1);
check('invalid token shows "Link not valid"', str_contains($rb->get('reset-password.php?token=' . str_repeat('a', 64))['body'], 'Link not valid'));
$r = $rb->get('reset-password.php?token=' . $token);
check('valid token shows the new-password form', str_contains($r['body'], 'Choose a new password'));
$r = $rb->post('reset-password.php', ['token' => $token, 'password' => 'Reset789x', 'password_confirm' => 'Reset789y']);
check('mismatched passwords rejected', str_contains($r['body'], 'do not match'));
$r = $rb->post('reset-password.php', ['token' => $token, 'password' => 'Reset789x', 'password_confirm' => 'Reset789x']);
check('valid reset → login page', redirects_to($r, 'index.php'));
check('new password works', redirects_to((new Browser())->login($staff['email'], 'Reset789x'), 'dashboard.php'));
check('old password no longer works', (new Browser())->login($staff['email'], PASS)['status'] === 200);
check('token cannot be used twice', str_contains($rb->get('reset-password.php?token=' . $token)['body'], 'Link not valid'));
$db->executeStatement("DELETE FROM password_resets WHERE user_type = 'admin' AND user_id = ?", [$staff['id']]);
$t2 = create_password_reset('admin', $staff['id']);
$db->executeStatement('UPDATE password_resets SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE token_hash = ?', [hash('sha256', $t2)]);
check('expired token is refused', str_contains($rb->get('reset-password.php?token=' . $t2)['body'], 'Link not valid'));
create_password_reset('admin', $staff['id']);
create_password_reset('admin', $staff['id']);
check('max ' . PASSWORD_RESET_PER_HOUR . ' reset requests per hour', create_password_reset('admin', $staff['id']) === null);
$db->updateData('UPDATE admins SET password_hash = ? WHERE id = ?', [$hash, $staff['id']]);

echo "\n== Profile ==\n";
$pb = new Browser();
$pb->login($super['email'], PASS);
$r = $pb->post('profile.php', ['form' => 'details', 'name' => 'ZZ Test Super <b>X</b>', 'phone' => '+91 98765 43210', 'email' => $super['email']], 'profile.php');
check('profile details saved', redirects_to($r, 'profile.php') && $db->getValue('SELECT name FROM admins WHERE id = ?', [$super['id']]) === 'ZZ Test Super <b>X</b>');
check('name with HTML is shown escaped', str_contains($pb->follow()['body'], 'ZZ Test Super &lt;b&gt;X&lt;/b&gt;'));
$r = $pb->post('profile.php', ['form' => 'details', 'name' => 'ZZ Test Super', 'phone' => '', 'email' => "$tag-super2@example.test"], 'profile.php');
check('changing email without password rejected', $r['status'] === 200 && str_contains($r['body'], 'current password to change your email'));
$r = $pb->post('profile.php', ['form' => 'details', 'name' => 'ZZ Test Super', 'phone' => '', 'email' => $staff['email'], 'current_password' => PASS], 'profile.php');
check('email already used by another admin rejected', str_contains($r['body'], 'already uses this email'));
$r = $pb->post('profile.php', ['form' => 'details', 'name' => 'ZZ Test Super', 'phone' => '', 'email' => "$tag-super2@example.test", 'current_password' => PASS], 'profile.php');
check('email change with password saved', redirects_to($r, 'profile.php') && $db->getValue('SELECT email FROM admins WHERE id = ?', [$super['id']]) === "$tag-super2@example.test");
$super['email'] = "$tag-super2@example.test";
$r = $pb->post('profile.php', ['form' => 'password', 'current_password_pw' => 'wrong', 'password' => 'Another111', 'password_confirm' => 'Another111'], 'profile.php');
check('password change with wrong current password rejected', str_contains($r['body'], 'current password is not correct'));
$other = new Browser();
$other->login("$tag-super2@example.test", PASS);
check('second session of the same admin open', $other->get('dashboard.php')['status'] === 200);
$r = $pb->post('profile.php', ['form' => 'password', 'current_password_pw' => PASS, 'password' => 'Another111', 'password_confirm' => 'Another111'], 'profile.php');
check('password changed', redirects_to($r, 'profile.php') && password_verify('Another111', $db->getValue('SELECT password_hash FROM admins WHERE id = ?', [$super['id']])));
check('session still valid after password change', $pb->get('dashboard.php')['status'] === 200);
check('password change logs out the other session of that admin', redirects_to($other->get('dashboard.php'), 'index.php')
    && str_contains($other->follow()['body'], 'password was changed'));
$db->updateData('UPDATE admins SET password_hash = ? WHERE id = ?', [$hash, $super['id']]);
check('password reset in the database also ends the session', redirects_to($pb->get('dashboard.php'), 'index.php'));
$pb->login("$tag-super2@example.test", PASS);

echo "\n== Categories ==\n";
$r = $pb->post('categories.php?add=1', ['action' => 'save', 'name' => 'ZZ Test <script>alert(1)</script>', 'slug' => 'zz-test-cat', 'description' => "It's fine", 'sort_order' => '9', 'status' => 'active'], 'categories.php?add=1');
$catId = (int) $db->getValue("SELECT id FROM categories WHERE slug = 'zz-test-cat'");
check('category created', redirects_to($r, 'categories.php') && $catId > 0);
$list = $pb->get('categories.php')['body'];
check('category name with <script> is escaped in the list', str_contains($list, 'ZZ Test &lt;script&gt;') && !str_contains($list, '<script>alert(1)'));
$r = $pb->post('categories.php?add=1', ['action' => 'save', 'name' => 'ZZ Test dup', 'slug' => 'zz-test-cat', 'sort_order' => '1', 'status' => 'active'], 'categories.php?add=1');
check('duplicate slug rejected', $r['status'] === 200 && str_contains($r['body'], 'already uses this slug'));
$r = $pb->post('categories.php?add=1', ['action' => 'save', 'name' => '', 'slug' => '', 'sort_order' => 'abc', 'status' => 'active'], 'categories.php?add=1');
check('empty name / bad order rejected', str_contains($r['body'], 'Enter a name') && str_contains($r['body'], 'whole number'));
$r = $pb->post('categories.php?edit=' . $catId, ['action' => 'save', 'id' => $catId, 'name' => 'ZZ Test Renamed', 'slug' => 'zz-test-cat', 'sort_order' => '9', 'status' => 'active'], 'categories.php');
check('category renamed', $db->getValue('SELECT name FROM categories WHERE id = ?', [$catId]) === 'ZZ Test Renamed');
$pb->post('categories.php', ['action' => 'toggle_status', 'id' => $catId], 'categories.php');
check('category deactivated', $db->getValue('SELECT status FROM categories WHERE id = ?', [$catId]) === 'inactive');
$usedCat = (int) $db->getValue("SELECT id FROM categories WHERE slug = 'female'");
$db->insertData("INSERT INTO providers (category_id, display_name, slug, date_of_birth, status, source) VALUES (?, 'ZZ Test Prov', ?, '1990-01-01', 'pending', 'admin')", [$catId, "$tag-prov"]);
$pb->post('categories.php', ['action' => 'delete', 'id' => $catId], 'categories.php');
check('category used by a provider cannot be deleted', $db->getProductCount('SELECT COUNT(*) FROM categories WHERE id = ?', [$catId]) === 1 && str_contains($pb->follow()['body'], 'cannot be deleted'));
$db->executeStatement('DELETE FROM providers WHERE slug = ?', ["$tag-prov"]);
$pb->post('categories.php', ['action' => 'delete', 'id' => $catId], 'categories.php');
check('unused category deleted', $db->getProductCount('SELECT COUNT(*) FROM categories WHERE id = ?', [$catId]) === 0);
$r = $pb->post('categories.php', ['action' => 'delete', 'id' => $catId, 'csrf_token' => 'bad']);
check('delete with bad CSRF token → 403', $r['status'] === 403 && str_contains($r['body'], 'Session expired'));

echo "\n== Services ==\n";
$r = $pb->post('services.php?add=1', ['action' => 'save', 'name' => "ZZ Test O'Brien tour", 'slug' => 'zz-test-svc', 'default_duration_min' => '10', 'default_price' => '12.345', 'sort_order' => '1', 'status' => 'active'], 'services.php?add=1');
check('duration < 15 and price with 3 decimals rejected', str_contains($r['body'], 'between 15 and 1440') && str_contains($r['body'], 'price such as'));
$r = $pb->post('services.php?add=1', ['action' => 'save', 'name' => "ZZ Test O'Brien tour", 'slug' => '', 'default_duration_min' => '90', 'default_price' => '1499.50', 'sort_order' => '1', 'status' => 'active'], 'services.php?add=1');
$svc = $db->getData("SELECT * FROM services WHERE slug LIKE 'zz-test-obrien%'");
check('service created (slug generated from name, quote stored safely)', redirects_to($r, 'services.php') && $svc && $svc['name'] === "ZZ Test O'Brien tour");
check('price and duration stored exactly', $svc && $svc['default_price'] === '1499.50' && (int) $svc['default_duration_min'] === 90);
check('list shows formatted price', str_contains($pb->get('services.php')['body'], money(1499.5)));
$pb->post('services.php', ['action' => 'toggle_status', 'id' => $svc['id']], 'services.php');
check('service deactivated', $db->getValue('SELECT status FROM services WHERE id = ?', [$svc['id']]) === 'inactive');
$pb->post('services.php', ['action' => 'delete', 'id' => $svc['id']], 'services.php');
check('unused service deleted', $db->getProductCount('SELECT COUNT(*) FROM services WHERE id = ?', [$svc['id']]) === 0);

echo "\n== Locations ==\n";
$hadDefault = (int) $db->getValue('SELECT id FROM company_locations WHERE is_default = 1 LIMIT 1');
$base = ['action' => 'save', 'address_line' => '12 Hill Road', 'city' => 'Mumbai', 'state' => 'Maharashtra', 'postal_code' => '400050', 'country' => 'India', 'phone' => '', 'status' => 'active'];
$r = $pb->post('locations.php?add=1', $base + ['name' => 'ZZ Test A', 'latitude' => '95', 'longitude' => '72.8'], 'locations.php?add=1');
check('latitude out of range rejected', str_contains($r['body'], 'between -90 and 90'));
$r = $pb->post('locations.php?add=1', $base + ['name' => 'ZZ Test A', 'latitude' => '19.0596', 'longitude' => ''], 'locations.php?add=1');
check('only one coordinate rejected', str_contains($r['body'], 'Enter both latitude and longitude'));
$r = $pb->post('locations.php?add=1', $base + ['name' => 'ZZ Test A', 'latitude' => '19.0596123', 'longitude' => '72.8295456', 'is_default' => '1'], 'locations.php?add=1');
$locA = (int) $db->getValue("SELECT id FROM company_locations WHERE name = 'ZZ Test A'");
check('location A created as default with coordinates', $locA > 0 && $db->getValue('SELECT latitude FROM company_locations WHERE id = ?', [$locA]) === '19.0596123'
    && (int) $db->getValue('SELECT is_default FROM company_locations WHERE id = ?', [$locA]) === 1);
$pb->post('locations.php?add=1', $base + ['name' => 'ZZ Test B', 'latitude' => '', 'longitude' => ''], 'locations.php?add=1');
$locB = (int) $db->getValue("SELECT id FROM company_locations WHERE name = 'ZZ Test B'");
check('location B created without coordinates, not default', $locB > 0 && (int) $db->getValue('SELECT is_default FROM company_locations WHERE id = ?', [$locB]) === 0);
$pb->post('locations.php', ['action' => 'make_default', 'id' => $locB], 'locations.php');
check('make default → exactly one default (B)', $db->getProductCount('SELECT COUNT(*) FROM company_locations WHERE is_default = 1') === 1
    && (int) $db->getValue('SELECT is_default FROM company_locations WHERE id = ?', [$locB]) === 1);
$pb->post('locations.php', ['action' => 'toggle_status', 'id' => $locB], 'locations.php');
check('deactivating the default removes its default flag', $db->getValue('SELECT CONCAT(status, is_default) FROM company_locations WHERE id = ?', [$locB]) === 'inactive0');
$pb->post('locations.php', ['action' => 'make_default', 'id' => $locB], 'locations.php');
check('inactive location cannot be made default', (int) $db->getValue('SELECT is_default FROM company_locations WHERE id = ?', [$locB]) === 0);
$r = $pb->post('locations.php?edit=' . $locB, array_merge($base, ['id' => $locB, 'name' => 'ZZ Test B', 'latitude' => '', 'longitude' => '', 'status' => 'inactive', 'is_default' => '1']), 'locations.php');
check('saving inactive + default rejected', str_contains($r['body'], 'Only an active location can be the default'));
check('location page loads Leaflet + map picker', str_contains($pb->get('locations.php?edit=' . $locA)['body'], 'js/map-picker.js'));
$pb->post('locations.php', ['action' => 'delete', 'id' => $locA], 'locations.php');
$pb->post('locations.php', ['action' => 'delete', 'id' => $locB], 'locations.php');
check('unused locations deleted', $db->getProductCount("SELECT COUNT(*) FROM company_locations WHERE name LIKE 'ZZ Test%'") === 0);
if ($hadDefault) {
    $db->updateData('UPDATE company_locations SET is_default = 1 WHERE id = ?', [$hadDefault]);
}

echo "\n== Staff management (super admin) ==\n";
$r = $pb->post('staff.php?add=1', ['action' => 'save', 'name' => 'ZZ Test New', 'email' => "$tag-new@example.test", 'phone' => '', 'role_id' => $staffRoleId], 'staff.php?add=1');
$body = $pb->follow()['body'];
preg_match('/Temporary password for [^:]+: ([A-Za-z0-9]{12})/', $body, $m);
$temp = $m[1] ?? '';
$newId = (int) $db->getValue('SELECT id FROM admins WHERE email = ?', ["$tag-new@example.test"]);
check('staff account created with a one-time temporary password', $newId > 0 && $temp !== '');
check('temporary password is not shown again', !str_contains($pb->get('staff.php')['body'], $temp));
check('new account must change password', (int) $db->getValue('SELECT must_change_password FROM admins WHERE id = ?', [$newId]) === 1);
$nb = new Browser();
$nb->login("$tag-new@example.test", $temp);
check('new staff can log in with the temporary password → forced change', redirects_to($nb->get('dashboard.php'), 'change-password.php'));
$r = $pb->post('staff.php?add=1', ['action' => 'save', 'name' => 'ZZ Test Dup', 'email' => "$tag-new@example.test", 'role_id' => $staffRoleId], 'staff.php?add=1');
check('duplicate email rejected', str_contains($r['body'], 'already uses this email'));
$pb->post('staff.php', ['action' => 'toggle_status', 'id' => $super['id']], 'staff.php');
check('cannot deactivate own account', $db->getValue('SELECT status FROM admins WHERE id = ?', [$super['id']]) === 'active' && str_contains($pb->follow()['body'], 'cannot deactivate your own'));
$r = $pb->post('staff.php?edit=' . $super['id'], ['action' => 'save', 'id' => $super['id'], 'name' => 'ZZ Test Super', 'email' => $super['email'], 'role_id' => $staffRoleId], 'staff.php');
check('cannot change own role', str_contains($r['body'], 'cannot change your own role'));
$pb->post('staff.php', ['action' => 'toggle_status', 'id' => $newId], 'staff.php');
check('deactivate another account', $db->getValue('SELECT status FROM admins WHERE id = ?', [$newId]) === 'inactive');
$pb->post('staff.php', ['action' => 'reset_password', 'id' => $staff['id']], 'staff.php');
$body = $pb->follow()['body'];
preg_match('/New temporary password for [^:]+: ([A-Za-z0-9]{12})/', $body, $m);
check('reset password gives a temporary password and forces a change', !empty($m[1])
    && password_verify($m[1], $db->getValue('SELECT password_hash FROM admins WHERE id = ?', [$staff['id']]))
    && (int) $db->getValue('SELECT must_change_password FROM admins WHERE id = ?', [$staff['id']]) === 1);
$db->updateData('UPDATE admins SET password_hash = ?, must_change_password = 0 WHERE id = ?', [$hash, $staff['id']]);
check('staff actions written to activity log', $db->getProductCount("SELECT COUNT(*) FROM admin_activity_log WHERE admin_id = ? AND action IN ('staff.create','staff.deactivate','staff.password_reset')", [$super['id']]) === 3);

echo "\n== Last super admin protection ==\n";
$super2 = make_admin('supertwo', $superRoleId);
check('active_super_admin_count() excludes the given admin', active_super_admin_count($super['id']) === active_super_admin_count(0) - 1);
$s2 = new Browser();
$s2->login($super2['email'], PASS);
$s2->post('staff.php', ['action' => 'toggle_status', 'id' => $super['id']], 'staff.php');
check('a super admin can deactivate another super admin while one remains', $db->getValue('SELECT status FROM admins WHERE id = ?', [$super['id']]) === 'inactive');
$db->updateData("UPDATE admins SET status = 'active' WHERE id = ?", [$super['id']]);
// Make super2 the only active super admin, then try to demote / deactivate it.
$otherIds = array_map('intval', array_column($db->getAllData("SELECT a.id FROM admins a JOIN roles r ON r.id = a.role_id WHERE r.is_super = 1 AND a.status = 'active' AND a.id <> ?", [$super2['id']]) ?: [], 'id'));
$db->executeStatement("UPDATE admins SET status = 'inactive' WHERE id IN (" . implode(',', $otherIds) . ')');
check('only one active super admin now', active_super_admin_count($super2['id']) === 0);
$r = $s2->post('staff.php?edit=' . $super2['id'], ['action' => 'save', 'id' => $super2['id'], 'name' => 'ZZ Test supertwo', 'email' => $super2['email'], 'role_id' => $staffRoleId], 'staff.php');
check('the last super admin cannot drop the super role', str_contains($r['body'], 'cannot change your own role') && (int) $db->getValue('SELECT role_id FROM admins WHERE id = ?', [$super2['id']]) === $superRoleId);
$s2->post('staff.php', ['action' => 'toggle_status', 'id' => $super2['id']], 'staff.php');
check('the last super admin cannot be deactivated', $db->getValue('SELECT status FROM admins WHERE id = ?', [$super2['id']]) === 'active');
$db->executeStatement("UPDATE admins SET status = 'active' WHERE id IN (" . implode(',', $otherIds) . ')');

echo "\n== Non-super staff manager limits ==\n";
$mb = new Browser();
$mb->login($staffMgr['email'], PASS);
$r = $mb->get('roles.php');
check('staff manager can view roles read-only', $r['status'] === 200 && str_contains($r['body'], 'Only a super admin can change them') && !str_contains($r['body'], 'Add role'));
$r = $mb->post('roles.php', ['action' => 'save', 'id' => $mgrRoleId, 'name' => 'ZZ Test StaffMgr', 'modules' => array_keys(ADMIN_MODULES)], 'roles.php');
check('staff manager cannot give their own role more permissions', $db->getProductCount('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?', [$mgrRoleId]) === 2);
$r = $mb->get('staff.php?edit=' . $super['id']);
check('staff manager cannot open a super admin account', redirects_to($r, 'staff.php'));
$r = $mb->post('staff.php', ['action' => 'reset_password', 'id' => $super['id']], 'staff.php');
check('staff manager cannot reset a super admin password', password_verify(PASS, $db->getValue('SELECT password_hash FROM admins WHERE id = ?', [$super['id']])));
$r = $mb->post('staff.php?add=1', ['action' => 'save', 'name' => 'ZZ Test Esc', 'email' => "$tag-esc@example.test", 'role_id' => $superRoleId], 'staff.php?add=1');
check('staff manager cannot create a super admin', str_contains($r['body'], 'Only a super admin can give'));
$r = $mb->post('staff.php?add=1', ['action' => 'save', 'name' => 'ZZ Test Esc', 'email' => "$tag-esc@example.test", 'role_id' => $managerRoleId], 'staff.php?add=1');
check('staff manager cannot give a role with more permissions than their own', str_contains($r['body'], 'whose permissions you also have'));
$r = $mb->post('staff.php?add=1', ['action' => 'save', 'name' => 'ZZ Test Ok', 'email' => "$tag-ok@example.test", 'role_id' => $mgrRoleId], 'staff.php?add=1');
check('staff manager can create an account with a role within their permissions', redirects_to($r, 'staff.php'));
check('staff manager cannot edit a Manager account (more permissions)', redirects_to($mb->get('staff.php?edit=' . $forced['id']), 'staff.php'));

echo "\n== Roles (super admin) ==\n";
$r = $pb->post('roles.php?add=1', ['action' => 'save', 'name' => 'ZZ Test Viewer', 'description' => 'Reports only'], 'roles.php?add=1');
check('role without any section rejected', str_contains($r['body'], 'at least one section'));
$r = $pb->post('roles.php?add=1', ['action' => 'save', 'name' => 'ZZ Test Viewer', 'description' => 'Reports only', 'modules' => ['reports', 'dashboard', 'not_a_module']], 'roles.php?add=1');
$viewerId = (int) $db->getValue("SELECT id FROM roles WHERE name = 'ZZ Test Viewer'");
$mods = array_column($db->getAllData('SELECT module FROM role_permissions WHERE role_id = ? ORDER BY module', [$viewerId]) ?: [], 'module');
check('role created with only valid modules', $viewerId > 0 && $mods === ['dashboard', 'reports'], implode(',', $mods));
$r = $pb->post('roles.php?add=1', ['action' => 'save', 'name' => 'ZZ Test Viewer', 'modules' => ['reports']], 'roles.php?add=1');
check('duplicate role name rejected', str_contains($r['body'], 'already exists'));
$pb->post('roles.php?edit=' . $viewerId, ['action' => 'save', 'id' => $viewerId, 'name' => 'ZZ Test Viewer', 'modules' => ['reports']], 'roles.php');
check('role permissions updated', $db->getProductCount('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?', [$viewerId]) === 1);
$r = $pb->post('roles.php', ['action' => 'save', 'id' => $superRoleId, 'name' => 'Hacked', 'modules' => ['reports']], 'roles.php');
check('super role cannot be edited', $db->getValue('SELECT name FROM roles WHERE id = ?', [$superRoleId]) !== 'Hacked');
$pb->post('roles.php', ['action' => 'delete', 'id' => $staffRoleId], 'roles.php');
check('role in use cannot be deleted', $db->getProductCount('SELECT COUNT(*) FROM roles WHERE id = ?', [$staffRoleId]) === 1);
$pb->post('roles.php', ['action' => 'delete', 'id' => $viewerId], 'roles.php');
check('unused role deleted (permissions cascade)', $db->getProductCount('SELECT COUNT(*) FROM roles WHERE id = ?', [$viewerId]) === 0
    && $db->getProductCount('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?', [$viewerId]) === 0);

echo "\n== Settings ==\n";
$r = $pb->post('settings.php?tab=booking', ['form' => 'booking', 'slot_interval_min' => '20', 'booking_buffer_min' => '500', 'min_lead_time_hours' => '2',
    'booking_window_days' => '30', 'cancellation_cutoff_hours' => '6', 'min_age' => '16'], 'settings.php?tab=booking');
check('invalid booking rules rejected (interval, buffer, age < 18)', str_contains($r['body'], 'Choose 15, 30, 45 or 60') && str_contains($r['body'], 'Enter 0–120') && str_contains($r['body'], 'Must be 18 or higher'));
check('…and nothing was saved', setting_db('min_age') === $originalSettings['min_age'] && setting_db('booking_buffer_min') === $originalSettings['booking_buffer_min']);
$r = $pb->post('settings.php?tab=booking', ['form' => 'booking', 'slot_interval_min' => '45', 'booking_buffer_min' => '10', 'min_lead_time_hours' => '3',
    'booking_window_days' => '60', 'cancellation_cutoff_hours' => '12', 'min_age' => '21', 'auto_confirm_bookings' => '1'], 'settings.php?tab=booking');
check('valid booking rules saved', redirects_to($r, 'settings.php?tab=booking') && setting_db('slot_interval_min') === '45' && setting_db('min_age') === '21' && setting_db('auto_confirm_bookings') === '1');
$r = $pb->post('settings.php?tab=general', ['form' => 'general', 'site_name' => 'ZZ Test Site', 'site_tagline' => '', 'site_email' => 'bad', 'site_phone' => '', 'site_address' => '',
    'currency_code' => 'RUPEES', 'currency_symbol' => '₹'], 'settings.php?tab=general');
check('invalid email + currency code rejected', str_contains($r['body'], 'valid email') && str_contains($r['body'], '3-letter ISO code'));
$r = $pb->post('settings.php?tab=general', ['form' => 'general', 'site_name' => 'ZZ Test Site', 'site_tagline' => 'Tag', 'site_email' => 'hello@example.test', 'site_phone' => '',
    'site_address' => '', 'currency_code' => 'inr', 'currency_symbol' => '₹'], 'settings.php?tab=general');
check('general settings saved (currency code upper-cased)', setting_db('site_name') === 'ZZ Test Site' && setting_db('currency_code') === 'INR' && setting_db('currency_symbol') === '₹');
check('new site name appears in the admin panel', str_contains($pb->get('dashboard.php')['body'], 'ZZ Test Site'));
$r = $pb->post('settings.php?tab=email', ['form' => 'email', 'mail_from_name' => '', 'mail_from_email' => 'bad'], 'settings.php?tab=email');
check('empty sender name / invalid sender email rejected', str_contains($r['body'], 'Enter a sender name') && str_contains($r['body'], 'valid email'));
$r = $pb->post('settings.php?tab=email', ['form' => 'email', 'mail_from_name' => 'ZZ Sender', 'mail_from_email' => 'No-Reply@Example.test', 'smtp_pass' => 'S3cret!pw'], 'settings.php?tab=email');
check('sender details saved (email lower-cased); unknown fields ignored', setting_db('mail_from_name') === 'ZZ Sender' && setting_db('mail_from_email') === 'no-reply@example.test'
    && $db->getProductCount("SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'smtp%'") === 0);
check('email tab explains delivery comes in the final phase', str_contains($pb->get('settings.php?tab=email')['body'], 'connected in the final phase'));
clearstatcache();
$before = is_file($mailLog) ? filesize($mailLog) : 0;
$pb->post('settings.php?tab=email', ['form' => 'test_email'], 'settings.php?tab=email');
clearstatcache();
$logged = substr(file_get_contents($mailLog), $before);
check('test message written to mail.log with the saved sender', str_contains($logged, 'To: ' . $super['email']) && str_contains($logged, 'From: ZZ Sender <no-reply@example.test>'));
check('settings changes logged', $db->getProductCount("SELECT COUNT(*) FROM admin_activity_log WHERE admin_id = ? AND action = 'settings.update'", [$super['id']]) === 3);

echo "\n== Maintenance mode ==\n";
$pb->post('settings.php?tab=general', ['form' => 'general', 'site_name' => 'ZZ Test Site', 'site_tagline' => '', 'site_email' => 'hello@example.test', 'site_phone' => '',
    'site_address' => '', 'currency_code' => 'INR', 'currency_symbol' => '₹', 'maintenance_mode' => '1'], 'settings.php?tab=general');
check('maintenance mode switched on', setting_db('maintenance_mode') === '1');
$guest = new Browser();
$r = $guest->get('http://localhost:8080' . BASE_URL . '/page.php?slug=about');
check('public page → 503 maintenance page for visitors', $r['status'] === 503 && str_contains($r['body'], 'right back'));
$r = $guest->request('GET', 'http://localhost:8080' . BASE_URL . '/page.php?slug=about', [], ['X-Requested-With: XMLHttpRequest']);
check('public AJAX → 503 JSON', $r['status'] === 503 && str_contains($r['body'], '"success":false'));
check('admin login page still works during maintenance', $guest->get('index.php')['status'] === 200);
check('logged-in admin can still view the public site', $pb->get('http://localhost:8080' . BASE_URL . '/page.php?slug=about')['status'] === 200);
$db->updateData("UPDATE settings SET setting_value = '0' WHERE setting_key = 'maintenance_mode'");
check('public page back after switching off', $guest->get('http://localhost:8080' . BASE_URL . '/page.php?slug=about')['status'] === 200);

echo "\n== Image uploads (GD) ==\n";
check('GD with WebP is available to Apache-side code', function_exists('imagewebp'));
$tmpDir = sys_get_temp_dir();
$jpg = "$tmpDir/zz-test-photo.jpg";
$img = imagecreatetruecolor(900, 1200);
imagefill($img, 0, 0, imagecolorallocate($img, 139, 30, 79));
imagejpeg($img, $jpg, 90);
imagedestroy($img);
$png = "$tmpDir/zz-test-logo.png";
$img = imagecreatetruecolor(600, 600);
imagesavealpha($img, true);
imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
imagefilledellipse($img, 300, 300, 400, 400, imagecolorallocate($img, 201, 162, 77));
imagepng($img, $png);
imagedestroy($img);
$fake = "$tmpDir/zz-test-shell.jpg";
file_put_contents($fake, "<?php echo 'owned'; ?>");

// Admin profile photo
$pb->get('profile.php');
$r = $pb->post('profile.php', ['form' => 'details', 'name' => 'ZZ Test Super', 'phone' => '', 'email' => $super['email'],
    'photo' => new CURLFile($fake, 'image/jpeg', 'shell.jpg')]);
check('profile: a PHP file renamed to .jpg is rejected', $r['status'] === 200 && str_contains($r['body'], 'Only JPG, PNG or WEBP'));
$r = $pb->post('profile.php', ['form' => 'details', 'name' => 'ZZ Test Super', 'phone' => '', 'email' => $super['email'],
    'photo' => new CURLFile($jpg, 'image/jpeg', 'me.jpg')], 'profile.php');
$photo = (string) $db->getValue('SELECT photo FROM admins WHERE id = ?', [$super['id']]);
$photoPath = UPLOAD_PATH . '/' . $photo;
$size = $photo ? @getimagesize($photoPath) : false;
check('profile: JPEG saved as WebP in uploads/admins/ with a random name', redirects_to($r, 'profile.php') && preg_match('#^admins/[a-f0-9]{32}\.webp$#', $photo) && $size && $size['mime'] === 'image/webp', $photo);
check('profile: photo resized to max 600px', $size && max($size[0], $size[1]) === 600);
check('profile: photo is publicly served', (new Browser())->get('http://localhost:8080' . BASE_URL . '/uploads/' . $photo)['status'] === 200);
check('topbar shows the photo', str_contains($pb->get('dashboard.php')['body'], 'uploads/' . $photo));
$pb->post('profile.php', ['form' => 'remove_photo'], 'profile.php');
check('profile: remove photo clears the column and deletes the file', $db->getValue('SELECT photo FROM admins WHERE id = ?', [$super['id']]) === null && !file_now($photoPath));

// Site logo
$general = ['form' => 'general', 'site_name' => 'ZZ Test Site', 'site_tagline' => '', 'site_email' => 'hello@example.test', 'site_phone' => '',
    'site_address' => '', 'currency_code' => 'INR', 'currency_symbol' => '₹'];
$r = $pb->post('settings.php?tab=general', $general + ['site_logo' => new CURLFile($fake, 'image/png', 'logo.png')], 'settings.php?tab=general');
check('logo: fake image rejected, nothing saved', str_contains($r['body'], 'Only JPG, PNG or WEBP') && setting_db('site_logo') === $originalSettings['site_logo']);
$r = $pb->post('settings.php?tab=general', $general + ['site_logo' => new CURLFile($png, 'image/png', 'logo.png')], 'settings.php?tab=general');
$logo = (string) setting_db('site_logo');
check('logo: PNG saved as WebP in uploads/site/', redirects_to($r, 'settings.php') && preg_match('#^site/[a-f0-9]{32}\.webp$#', $logo) && file_now(UPLOAD_PATH . '/' . $logo));
$li = imagecreatefromwebp(UPLOAD_PATH . '/' . $logo);
check('logo: transparency kept and resized to 400px', $li && imagesx($li) === 400 && (imagecolorat($li, 0, 0) >> 24 & 0x7F) === 127);
check('logo: shown in the admin sidebar', str_contains($pb->get('dashboard.php')['body'], 'class="brand-logo" src="' . BASE_URL . '/uploads/' . $logo));
check('logo: shown on the admin login page', str_contains((new Browser())->get('index.php')['body'], 'uploads/' . $logo));
$r = $pb->post('settings.php?tab=general', $general + ['site_logo' => new CURLFile($png, 'image/png', 'logo2.png')], 'settings.php?tab=general');
$logo2 = (string) setting_db('site_logo');
check('logo: replacing it deletes the old file', $logo2 !== $logo && file_now(UPLOAD_PATH . '/' . $logo2) && !file_now(UPLOAD_PATH . '/' . $logo));
$pb->post('settings.php?tab=general', $general + ['remove_logo' => '1'], 'settings.php?tab=general');
check('logo: remove clears the setting and deletes the file', setting_db('site_logo') === '' && !file_now(UPLOAD_PATH . '/' . $logo2));
check('without a logo the letter mark is shown again', str_contains($pb->get('dashboard.php')['body'], 'class="brand-mark"'));

// Category image
$cat = ['action' => 'save', 'name' => 'ZZ Test Img', 'slug' => 'zz-test-img', 'description' => '', 'sort_order' => '9', 'status' => 'active'];
$r = $pb->post('categories.php?add=1', $cat + ['image' => new CURLFile($fake, 'image/jpeg', 'x.jpg')], 'categories.php?add=1');
check('category: fake image rejected and category not created', str_contains($r['body'], 'Only JPG, PNG or WEBP') && !$db->getValue("SELECT id FROM categories WHERE slug = 'zz-test-img'"));
$pb->post('categories.php?add=1', $cat + ['image' => new CURLFile($jpg, 'image/jpeg', 'c.jpg')], 'categories.php?add=1');
$c = $db->getData("SELECT id, image FROM categories WHERE slug = 'zz-test-img'");
check('category: created with image in uploads/categories/', $c && preg_match('#^categories/[a-f0-9]{32}\.webp$#', (string) $c['image']) && file_now(UPLOAD_PATH . '/' . $c['image']));
check('category: thumbnail shown in the list', str_contains($pb->get('categories.php')['body'], 'uploads/' . $c['image']));
$pb->post('categories.php?edit=' . $c['id'], $cat + ['id' => $c['id'], 'image' => new CURLFile($jpg, 'image/jpeg', 'c2.jpg')], 'categories.php?edit=' . $c['id']);
$newImg = (string) $db->getValue('SELECT image FROM categories WHERE id = ?', [$c['id']]);
check('category: replacing the image deletes the old file', $newImg !== $c['image'] && !file_now(UPLOAD_PATH . '/' . $c['image']) && file_now(UPLOAD_PATH . '/' . $newImg));
$pb->post('categories.php?edit=' . $c['id'], $cat + ['id' => $c['id'], 'remove_image' => '1'], 'categories.php?edit=' . $c['id']);
check('category: remove image', $db->getValue('SELECT image FROM categories WHERE id = ?', [$c['id']]) === null && !file_now(UPLOAD_PATH . '/' . $newImg));
$pb->post('categories.php?edit=' . $c['id'], $cat + ['id' => $c['id'], 'image' => new CURLFile($jpg, 'image/jpeg', 'c3.jpg')], 'categories.php?edit=' . $c['id']);
$img3 = (string) $db->getValue('SELECT image FROM categories WHERE id = ?', [$c['id']]);
$pb->post('categories.php', ['action' => 'delete', 'id' => $c['id']], 'categories.php');
check('category: deleting it deletes its image file', !file_now(UPLOAD_PATH . '/' . $img3) && !$db->getValue('SELECT id FROM categories WHERE id = ?', [$c['id']]));
@unlink($jpg); @unlink($png); @unlink($fake);

echo "\n== Activity log never stores passwords ==\n";
check('no password or temporary password in admin_activity_log', $db->getProductCount(
    "SELECT COUNT(*) FROM admin_activity_log WHERE details LIKE ? OR details LIKE ? OR details LIKE ?", ['%' . PASS . '%', '%S3cret%', '%' . $temp . '%']) === 0);

/** Read a setting directly from the DB (setting() caches per request). */
function setting_db($key)
{
    global $db;
    return $db->getValue('SELECT setting_value FROM settings WHERE setting_key = ?', [$key]);
}

$phpErrors = php_errors_since($logMark);
check('no PHP warnings/notices in logs/php-error.log during the run', !$phpErrors, implode(' | ', array_slice($phpErrors, 0, 3)));

echo "\nResult: $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
