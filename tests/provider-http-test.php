<?php
/**
 * Phase 6 provider-management HTTP tests (command line only). Needs Apache on :8080.
 * Run:  C:\xampp\php\php.exe tests/provider-http-test.php
 *
 * Creates temporary admins, providers, a service, a customer and a booking (names/emails start with "zz-test" /
 * "ZZ Test") and deletes all of them — plus every uploaded file — at the end, also after a failure.
 * Note: test "DB CHECK" deliberately triggers one SQL error, which is written to logs/php-error.log.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../config/config.php';
require_once ADMIN_PATH . '/functions/admin.php';

const BASE = 'http://localhost:8080' . BASE_URL . '/' . ADMIN_DIR . '/';
const SITE = BASE_URL . '/';   // public pages are requested with a root-relative path
const PASS = 'TestPass123';
require_once __DIR__ . '/lib/http-client.php';
$logMark = log_mark();

// ---------------------------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------------------------
$tag = 'zz-test-' . strtolower(random_code(5, 'abcdefghjkmnpqrstuvwxyz'));
$hash = password_hash(PASS, PASSWORD_DEFAULT);
$superRoleId = (int) $db->getValue('SELECT id FROM roles WHERE is_super = 1 ORDER BY id LIMIT 1');
$staffRoleId = (int) $db->getValue("SELECT id FROM roles WHERE name = 'Booking Staff'");
$categoryId = (int) $db->getValue("SELECT id FROM categories WHERE status = 'active' ORDER BY sort_order LIMIT 1");
$created = ['admins' => [], 'customers' => []];

function make_admin($name, $roleId)
{
    global $db, $tag, $hash, $created;
    $email = "$tag-$name@example.test";
    $id = (int) $db->insertData('INSERT INTO admins (role_id, name, email, password_hash, status) VALUES (?, ?, ?, ?, ?)', [$roleId, "ZZ Test $name", $email, $hash, 'active']);
    $created['admins'][] = $id;
    return ['id' => $id, 'email' => $email];
}

function cleanup()
{
    global $db, $tag, $created;
    $providers = $db->getAllData('SELECT * FROM providers WHERE email LIKE ? OR display_name LIKE ?', ["$tag%", 'ZZ Test%']) ?: [];
    foreach ($providers as $p) {
        $db->executeStatement('DELETE FROM bookings WHERE provider_id = ?', [$p['id']]);
        delete_provider_files($p);
        $db->executeStatement('DELETE FROM providers WHERE id = ?', [$p['id']]);
        $db->executeStatement("DELETE FROM admin_activity_log WHERE entity = 'provider' AND entity_id = ?", [$p['id']]);
        $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND link = ?", ['provider-view.php?id=' . $p['id']]);
    }
    foreach ($created['customers'] as $cid) {
        $db->executeStatement('DELETE FROM bookings WHERE customer_id = ?', [$cid]);
        $db->executeStatement('DELETE FROM customers WHERE id = ?', [$cid]);
    }
    $db->executeStatement("DELETE FROM services WHERE slug LIKE 'zz-test%'");
    $ids = $created['admins'];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $db->executeStatement("DELETE FROM admin_activity_log WHERE admin_id IN ($in)", $ids);
        $db->executeStatement("DELETE FROM admins WHERE id IN ($in)", $ids);
    }
    $db->executeStatement('DELETE FROM login_attempts WHERE identifier LIKE ?', ["$tag%"]);
}
register_shutdown_function('cleanup');

function prov($id)
{
    global $db;
    return $db->getData('SELECT * FROM providers WHERE id = ?', [$id]);
}

function is_visible($id)
{
    global $db;
    return (int) $db->getProductCount('SELECT COUNT(*) FROM providers p WHERE p.id = ? AND ' . visible_providers_sql('p'), [$id]) === 1;
}

function last_log($action, $providerId)
{
    global $db;
    return (int) $db->getProductCount("SELECT COUNT(*) FROM admin_activity_log WHERE action = ? AND entity = 'provider' AND entity_id = ?", [$action, $providerId]) > 0;
}

/** Count files in an uploads sub-folder (to detect orphans). */
function upload_count($dir)
{
    clearstatcache();
    return count(glob(UPLOAD_PATH . '/' . $dir . '/*') ?: []);
}

$super = make_admin('super', $superRoleId);
$staff = make_admin('staff', $staffRoleId);

// Test files
$tmpDir = sys_get_temp_dir();
$jpg = "$tmpDir/zz-test-face.jpg";
$img = imagecreatetruecolor(400, 500);
imagefill($img, 0, 0, imagecolorallocate($img, 180, 60, 100));
imagejpeg($img, $jpg, 90);
imagedestroy($img);
$pdf = "$tmpDir/zz-test-id.pdf";
file_put_contents($pdf, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj 3 0 obj<</Type/Page/MediaBox[0 0 200 200]/Parent 2 0 R>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
$fake = "$tmpDir/zz-test-shell.jpg";
file_put_contents($fake, "<?php echo 'pwned'; ?>");
$adultDob = date('Y-m-d', strtotime('-25 years'));
$minorDob = date('Y-m-d', strtotime('-17 years'));
$justAdult = date('Y-m-d', strtotime('-' . minimum_age() . ' years'));   // birthday today

$form = fn(array $over = []) => array_merge([
    'action' => 'save', 'display_name' => 'ZZ Test Asha', 'slug' => '', 'category_id' => $categoryId, 'date_of_birth' => $adultDob,
    'email' => "$tag-asha@example.test", 'phone' => '+91 98765 43210', 'city' => 'Mumbai', 'languages' => 'English, Hindi',
    'short_bio' => 'Friendly and well travelled.', 'bio' => 'Loves art galleries.', 'id_document_type' => 'passport',
    'id_document_last4' => 'A1B2', 'consent' => '1',
], $over);

// ---------------------------------------------------------------------------------------------
echo "== Access control ==\n";
$guest = new Browser();
foreach (['providers.php', 'provider-form.php', 'provider-view.php?id=1', 'provider-services.php?id=1', 'provider-availability.php?id=1', 'file.php?provider=1'] as $page) {
    check("guest is sent to login: $page", redirects_to($guest->get($page), 'index.php'));
}
$sb = new Browser();
$sb->login($staff['email'], PASS);
foreach (['providers.php', 'provider-form.php', 'provider-view.php?id=1', 'provider-services.php?id=1', 'provider-availability.php?id=1', 'file.php?provider=1'] as $page) {
    check("staff without 'providers' permission gets 403: $page", $sb->get($page)['status'] === 403);
}

$b = new Browser();
$b->login($super['email'], PASS);
$r = $b->get('providers.php');
check('providers list loads (200)', $r['status'] === 200 && str_contains($r['body'], 'Providers'));
check('new provider form loads', $b->get('provider-form.php')['status'] === 200);

echo "\n== Add provider: age, validation, uploads ==\n";
$r = $b->post('provider-form.php', $form(['date_of_birth' => $minorDob]), 'provider-form.php');
check('under-18 date of birth is rejected', $r['status'] === 200 && str_contains($r['body'], 'can never be created'));
check('…and no provider row was created', !$db->getValue('SELECT id FROM providers WHERE email = ?', ["$tag-asha@example.test"]));
$r = $b->post('provider-form.php', $form(['date_of_birth' => date('Y-m-d', strtotime($justAdult . ' +1 day'))]), 'provider-form.php');
check('one day short of ' . minimum_age() . ' is rejected', str_contains($r['body'], 'can never be created'));
$r = $b->post('provider-form.php', $form(['display_name' => '', 'email' => 'nope', 'id_document_last4' => '12', 'category_id' => 999999]), 'provider-form.php');
check('missing name / bad email / bad last4 / bad category all reported', substr_count($r['body'], 'class="form-error"') >= 4);
$photosBefore = upload_count('providers');
$r = $b->post('provider-form.php', $form(['photo' => new CURLFile($fake, 'image/jpeg', 'x.jpg')]), 'provider-form.php');
check('a PHP file renamed to .jpg is rejected as photo, nothing created', str_contains($r['body'], 'Only JPG, PNG or WEBP') && !$db->getValue('SELECT id FROM providers WHERE email = ?', ["$tag-asha@example.test"]));
$r = $b->post('provider-form.php', $form(['photo' => new CURLFile($jpg, 'image/jpeg', 'face.jpg'), 'id_document' => new CURLFile($fake, 'application/pdf', 'id.pdf')]), 'provider-form.php');
check('invalid ID document rejected and the uploaded photo is not left behind', str_contains($r['body'], 'Only JPG, PNG, WEBP or PDF') && upload_count('providers') === $photosBefore);

$r = $b->post('provider-form.php', $form(['date_of_birth' => $justAdult, 'photo' => new CURLFile($jpg, 'image/jpeg', 'face.jpg'), 'id_document' => new CURLFile($pdf, 'application/pdf', 'id.pdf')]), 'provider-form.php');
$pid = (int) $db->getValue('SELECT id FROM providers WHERE email = ?', ["$tag-asha@example.test"]);
$p = prov($pid);
check('valid provider (exactly ' . minimum_age() . ' today) is created → redirect to view', $pid > 0 && redirects_to($r, 'provider-view.php?id=' . $pid));
check('new provider is pending, inactive, unverified, source admin', $p['status'] === 'pending' && !$p['is_active'] && !$p['id_verified'] && $p['source'] === 'admin' && (int) $p['created_by'] === $super['id']);
check('consent timestamp recorded', !empty($p['consent_signed_at']));
check('slug generated from the name', $p['slug'] === 'zz-test-asha' || str_starts_with($p['slug'], 'zz-test-asha-'));
check('photo stored as random WebP in uploads/providers/', preg_match('#^providers/[a-f0-9]{32}\.webp$#', (string) $p['photo']) && file_now(UPLOAD_PATH . '/' . $p['photo']));
check('ID document (PDF) stored in uploads/private/', preg_match('#^private/documents/[a-f0-9]{32}\.pdf$#', (string) $p['id_document_file']) && file_now(UPLOAD_PATH . '/' . $p['id_document_file']));
check('only the last 4 ID characters are stored', $p['id_document_last4'] === 'A1B2');
check('activity logged: provider.create', last_log('provider.create', $pid));
check('pending provider is not publicly visible', !is_visible($pid));

echo "\n== Private ID document ==\n";
$direct = $guest->get(BASE_URL . '/uploads/' . $p['id_document_file']);
check('direct URL to uploads/private/ is denied (403/404)', in_array($direct['status'], [403, 404], true), 'status ' . $direct['status']);
$r = $b->get('file.php?provider=' . $pid);
check('file.php serves the document to an admin with permission', $r['status'] === 200 && str_starts_with($r['body'], '%PDF-'));
check('file.php sends no-store + nosniff + correct type', stripos($r['headers'], 'Cache-Control: no-store') !== false && stripos($r['headers'], 'nosniff') !== false && stripos($r['headers'], 'application/pdf') !== false);
check('document views are logged', last_log('provider.document_view', $pid));
check('file.php for a provider without a document → 404', $b->get('file.php?provider=999999')['status'] === 404);

echo "\n== Verification & approval rules ==\n";
$r = $b->post('provider-view.php?id=' . $pid, ['action' => 'approve'], 'provider-view.php?id=' . $pid);
check('approve is blocked while the ID is not verified', prov($pid)['status'] === 'pending');
$page = $b->get('provider-view.php?id=' . $pid)['body'];
check('view shows the blocked message and a disabled Approve button', str_contains($page, 'Approval is blocked') && preg_match('/<button[^>]+disabled[^>]*>\s*<i class="fa-solid fa-lock"/', $page));
$b->post('provider-view.php?id=' . $pid, ['action' => 'verify_id'], 'provider-view.php?id=' . $pid);
$p = prov($pid);
check('verify ID sets verified + verifier + time', (int) $p['id_verified'] === 1 && (int) $p['id_verified_by'] === $super['id'] && $p['id_verified_at']);
$b->post('provider-view.php?id=' . $pid, ['action' => 'approve'], 'provider-view.php?id=' . $pid);
$p = prov($pid);
check('approve works once verified → approved + active + approver', $p['status'] === 'approved' && (int) $p['is_active'] === 1 && (int) $p['approved_by'] === $super['id']);
check('approved + active + verified + adult → publicly visible', is_visible($pid));
check('activity logged: verify_id + approve', last_log('provider.verify_id', $pid) && last_log('provider.approve', $pid));

$b->post('provider-view.php?id=' . $pid, ['action' => 'unverify_id'], 'provider-view.php?id=' . $pid);
check('removing verification of an approved provider is refused', (int) prov($pid)['id_verified'] === 1);
$ok = $db->updateData('UPDATE providers SET id_verified = 0 WHERE id = ?', [$pid]);
check('DB CHECK: an approved provider cannot be unverified even with direct SQL', $ok === false && (int) prov($pid)['id_verified'] === 1);
$ok = $db->updateData("UPDATE providers SET status = 'approved', consent_signed_at = NULL WHERE id = ?", [$pid]);
check('DB CHECK: approved requires a consent timestamp', $ok === false && prov($pid)['consent_signed_at'] !== null);

$b->post('provider-form.php?id=' . $pid, $form(['id_document_last4' => 'ZZZZ', 'id_document_type' => 'pan', 'consent' => '']), 'provider-form.php?id=' . $pid);
$p = prov($pid);
check('editing an approved provider cannot change ID data or consent (locked)', $p['id_document_last4'] === 'A1B2' && $p['id_document_type'] === 'passport' && (int) $p['id_verified'] === 1 && $p['consent_signed_at']);

// Underage safety net: even if a wrong DOB reached the DB, the visibility rule hides the profile.
$db->executeStatement('UPDATE providers SET date_of_birth = ? WHERE id = ?', [$minorDob, $pid]);
check('visibility rule hides an approved provider whose DOB is under 18', !is_visible($pid));
$db->executeStatement('UPDATE providers SET date_of_birth = ? WHERE id = ?', [$adultDob, $pid]);

echo "\n== Suspend / reinstate / activate / feature ==\n";
$b->post('provider-view.php?id=' . $pid, ['action' => 'suspend', 'reason' => 'Safety review'], 'provider-view.php?id=' . $pid);
$p = prov($pid);
check('suspend → suspended, inactive, hidden, reason kept', $p['status'] === 'suspended' && !$p['is_active'] && !is_visible($pid) && $p['rejection_reason'] === 'Safety review');
$b->post('provider-view.php?id=' . $pid, ['action' => 'approve'], 'provider-view.php?id=' . $pid);
check('reinstate → approved and visible again', prov($pid)['status'] === 'approved' && is_visible($pid) && last_log('provider.reinstate', $pid));
$b->post('provider-view.php?id=' . $pid, ['action' => 'deactivate'], 'provider-view.php?id=' . $pid);
check('deactivate hides the provider', !is_visible($pid));
$b->post('provider-view.php?id=' . $pid, ['action' => 'activate'], 'provider-view.php?id=' . $pid);
check('activate shows it again', is_visible($pid));
$b->post('provider-view.php?id=' . $pid, ['action' => 'feature'], 'provider-view.php?id=' . $pid);
check('feature toggle', (int) prov($pid)['is_featured'] === 1);
$b->post('provider-view.php?id=' . $pid, ['action' => 'delete'], 'provider-view.php?id=' . $pid);
check('an approved provider cannot be deleted', (bool) prov($pid));
$r = $b->request('POST', 'provider-view.php?id=' . $pid, ['action' => 'suspend']);
check('POST without CSRF token → 403, nothing changed', $r['status'] === 403 && prov($pid)['status'] === 'approved');

echo "\n== Gallery ==\n";
$r = $b->post('provider-form.php?id=' . $pid, ['action' => 'gallery_upload', 'photos[0]' => new CURLFile($jpg, 'image/jpeg', 'g1.jpg'), 'photos[1]' => new CURLFile($jpg, 'image/jpeg', 'g2.jpg'), 'photos[2]' => new CURLFile($fake, 'image/jpeg', 'g3.jpg')], 'provider-form.php?id=' . $pid);
$gallery = $db->getAllData('SELECT * FROM provider_photos WHERE provider_id = ? ORDER BY id', [$pid]) ?: [];
check('2 valid gallery photos saved, the fake one rejected', count($gallery) === 2 && file_now(UPLOAD_PATH . '/' . $gallery[0]['file']));
$b->post('provider-form.php?id=' . $pid, ['action' => 'gallery_delete', 'photo_id' => $gallery[0]['id']], 'provider-form.php?id=' . $pid);
check('removing a gallery photo deletes row and file', !$db->getValue('SELECT id FROM provider_photos WHERE id = ?', [$gallery[0]['id']]) && !file_now(UPLOAD_PATH . '/' . $gallery[0]['file']));

echo "\n== Services & pricing ==\n";
$svcId = (int) $db->insertData("INSERT INTO services (name, slug, default_duration_min, default_price, status) VALUES ('ZZ Test Dinner', ?, 120, 3000, 'active')", ["$tag-dinner"]);
$sp = 'provider-services.php?id=' . $pid;
check('services page loads', $b->get($sp)['status'] === 200);
$b->post($sp, ['action' => 'add', 'service_id' => $svcId, 'price' => '', 'duration_min' => ''], $sp);
$ps = $db->getData('SELECT * FROM provider_services WHERE provider_id = ? AND service_id = ?', [$pid, $svcId]);
check('empty price/duration use catalogue defaults', $ps && (float) $ps['price'] === 3000.0 && (int) $ps['duration_min'] === 120);
$r = $b->post($sp, ['action' => 'add', 'service_id' => $svcId, 'price' => '1', 'duration_min' => '60'], $sp);
check('the same service cannot be added twice', str_contains($r['body'], 'already offers that service'));
$r = $b->post($sp, ['action' => 'update', 'ps_id' => $ps['id'], 'price' => '-5', 'duration_min' => '10'], $sp);
check('negative price and 10-minute duration are rejected', str_contains($r['body'], 'Enter 15–1440 minutes') && (float) $db->getValue('SELECT price FROM provider_services WHERE id = ?', [$ps['id']]) === 3000.0);
$b->post($sp, ['action' => 'update', 'ps_id' => $ps['id'], 'price' => '2499.50', 'duration_min' => '90'], $sp);
$ps = $db->getData('SELECT * FROM provider_services WHERE id = ?', [$ps['id']]);
check('price/duration override saved', (float) $ps['price'] === 2499.5 && (int) $ps['duration_min'] === 90);
$b->post($sp, ['action' => 'toggle', 'ps_id' => $ps['id']], $sp);
check('service can be deactivated', $db->getValue('SELECT status FROM provider_services WHERE id = ?', [$ps['id']]) === 'inactive');
$b->post($sp, ['action' => 'toggle', 'ps_id' => $ps['id']], $sp);

// A booking for this provider + service blocks removing the service and deleting the provider.
$cid = (int) $db->insertData('INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
    ['ZZ Test Customer', "$tag-cust@example.test", '9876543210', $hash, $adultDob]);
$created['customers'][] = $cid;
$start = date('Y-m-d 14:00:00', strtotime('+3 days'));
$db->insertData("INSERT INTO bookings (booking_code, customer_id, provider_id, service_id, service_name, duration_min, start_at, end_at, location_type, address_text, price, total_amount)
    VALUES (?, ?, ?, ?, 'ZZ Test Dinner', 90, ?, ?, 'customer', 'Test address', 2499.50, 2499.50)", ['ZZ' . strtoupper(random_code(8)), $cid, $pid, $svcId, $start, date('Y-m-d H:i:s', strtotime($start) + 5400)]);
$r = $b->post($sp, ['action' => 'remove', 'ps_id' => $ps['id']], $sp);
check('a service with bookings cannot be removed', (bool) $db->getValue('SELECT id FROM provider_services WHERE id = ?', [$ps['id']]));
$b->post('provider-view.php?id=' . $pid, ['action' => 'suspend', 'reason' => ''], 'provider-view.php?id=' . $pid);
$suspendPage = $b->follow()['body'];
$b->post('provider-view.php?id=' . $pid, ['action' => 'reject', 'reason' => 'Test'], 'provider-view.php?id=' . $pid);
$b->post('provider-view.php?id=' . $pid, ['action' => 'delete'], 'provider-view.php?id=' . $pid);
check('a rejected provider WITH bookings cannot be deleted', (bool) prov($pid));
check('suspending a provider with upcoming bookings shows a warning', str_contains($suspendPage, 'upcoming booking(s)'));

echo "\n== Availability ==\n";
$av = 'provider-availability.php?id=' . $pid;
check('availability page loads', $b->get($av)['status'] === 200);
$b->post($av, ['action' => 'add_hours', 'days' => [1, 2], 'start_time' => '10:00', 'end_time' => '18:00'], $av);
check('hours added for Monday + Tuesday', (int) $db->getProductCount('SELECT COUNT(*) FROM provider_availability WHERE provider_id = ?', [$pid]) === 2);
$r = $b->post($av, ['action' => 'add_hours', 'days' => [1, 3], 'start_time' => '17:00', 'end_time' => '20:00'], $av);
check('overlapping hours rejected — nothing added (not even the free Wednesday)', str_contains($r['body'], 'overlap existing hours on Monday') && (int) $db->getProductCount('SELECT COUNT(*) FROM provider_availability WHERE provider_id = ?', [$pid]) === 2);
$r = $b->post($av, ['action' => 'add_hours', 'days' => [4], 'start_time' => '18:00', 'end_time' => '09:00'], $av);
check('end before start rejected', str_contains($r['body'], 'must be after the start time'));
$r = $b->post($av, ['action' => 'add_hours', 'days' => [9], 'start_time' => '25:00', 'end_time' => '09:00'], $av);
check('invalid day / time rejected', str_contains($r['body'], 'Choose at least one day') && str_contains($r['body'], 'Enter a start time'));
$b->post($av, ['action' => 'add_hours', 'days' => [1], 'start_time' => '18:00', 'end_time' => '22:00'], $av);
check('touching window (18:00 after 10:00–18:00) is allowed', (int) $db->getProductCount('SELECT COUNT(*) FROM provider_availability WHERE provider_id = ? AND day_of_week = 1', [$pid]) === 2);
$row = $db->getData('SELECT id FROM provider_availability WHERE provider_id = ? AND day_of_week = 2', [$pid]);
$b->post($av, ['action' => 'toggle_hours', 'row_id' => $row['id']], $av);
check('hours can be paused', $db->getValue('SELECT status FROM provider_availability WHERE id = ?', [$row['id']]) === 'inactive');
$b->post($av, ['action' => 'delete_hours', 'row_id' => $row['id']], $av);
check('hours can be removed', !$db->getValue('SELECT id FROM provider_availability WHERE id = ?', [$row['id']]));

$r = $b->post($av, ['action' => 'add_off', 'off_date' => date('Y-m-d', strtotime('-1 day')), 'full_day' => '1'], $av);
check('time off in the past is rejected', str_contains($r['body'], 'cannot be in the past'));
$b->post($av, ['action' => 'add_off', 'off_date' => date('Y-m-d', strtotime('+3 days')), 'full_day' => '1', 'reason' => 'Holiday'], $av);
$off = $db->getData('SELECT * FROM provider_time_off WHERE provider_id = ? ORDER BY id DESC', [$pid]);
check('whole-day time off stored with NULL times', $off && $off['start_time'] === null && $off['end_time'] === null);
$r = $b->follow();
check('time off over an existing booking shows a warning', str_contains($r['body'], 'fall inside this time off'));
$r = $b->post($av, ['action' => 'add_off', 'off_date' => date('Y-m-d', strtotime('+4 days')), 'off_start' => '15:00', 'off_end' => '12:00'], $av);
check('partial time off with end before start is rejected', str_contains($r['body'], 'must be after the start time'));
$b->post($av, ['action' => 'add_off', 'off_date' => date('Y-m-d', strtotime('+4 days')), 'off_start' => '12:00', 'off_end' => '15:00'], $av);
check('partial time off stored', (bool) $db->getValue('SELECT id FROM provider_time_off WHERE provider_id = ? AND start_time = ?', [$pid, '12:00:00']));
$b->post($av, ['action' => 'delete_off', 'row_id' => $off['id']], $av);
check('time off can be removed', !$db->getValue('SELECT id FROM provider_time_off WHERE id = ?', [$off['id']]));

echo "\n== Re-uploading the ID resets verification; delete ==\n";
$p2form = $form(['display_name' => 'ZZ Test Bina', 'email' => "$tag-bina@example.test", 'photo' => new CURLFile($jpg, 'image/jpeg', 'b.jpg'), 'id_document' => new CURLFile($jpg, 'image/jpeg', 'id.jpg')]);
$b->post('provider-form.php', $p2form, 'provider-form.php');
$p2 = (int) $db->getValue('SELECT id FROM providers WHERE email = ?', ["$tag-bina@example.test"]);
check('image ID document stored as WebP in uploads/private/', preg_match('#^private/documents/[a-f0-9]{32}\.webp$#', (string) prov($p2)['id_document_file']));
$b->post('provider-view.php?id=' . $p2, ['action' => 'verify_id'], 'provider-view.php?id=' . $p2);
$oldDoc = prov($p2)['id_document_file'];
$b->post('provider-form.php?id=' . $p2, array_merge($form(['display_name' => 'ZZ Test Bina', 'email' => "$tag-bina@example.test"]), ['id_document' => new CURLFile($pdf, 'application/pdf', 'new.pdf')]), 'provider-form.php?id=' . $p2);
$p = prov($p2);
check('a new ID document resets verification and deletes the old file', (int) $p['id_verified'] === 0 && $p['id_verified_by'] === null && $p['id_document_file'] !== $oldDoc && !file_now(UPLOAD_PATH . '/' . $oldDoc));
$b->post('provider-view.php?id=' . $p2, ['action' => 'verify_id'], 'provider-view.php?id=' . $p2);
$b->post('provider-form.php?id=' . $p2, $form(['display_name' => 'ZZ Test Bina', 'email' => "$tag-bina@example.test", 'id_document_last4' => 'Q9Q9']), 'provider-form.php?id=' . $p2);
check('changing the ID last 4 also resets verification', (int) prov($p2)['id_verified'] === 0);
$r = $b->post('provider-view.php?id=' . $p2, ['action' => 'reject', 'reason' => ''], 'provider-view.php?id=' . $p2);
check('reject without a reason is refused', prov($p2)['status'] === 'pending');
$b->post('provider-view.php?id=' . $p2, ['action' => 'reject', 'reason' => 'Document unreadable'], 'provider-view.php?id=' . $p2);
check('reject with reason → rejected + reason stored', prov($p2)['status'] === 'rejected' && prov($p2)['rejection_reason'] === 'Document unreadable');
check('rejection message goes through send_mail() (mail.log)', str_contains((string) @file_get_contents(LOG_PATH . '/mail.log'), "$tag-bina@example.test"));
$files = prov($p2);
$b->post('provider-view.php?id=' . $p2, ['action' => 'delete'], 'provider-view.php?id=' . $p2);
check('a rejected provider without bookings is deleted with all files', !prov($p2) && !file_now(UPLOAD_PATH . '/' . $files['photo']) && !file_now(UPLOAD_PATH . '/' . $files['id_document_file']));

echo "\n== XSS & list ==\n";
$b->post('provider-form.php?id=' . $pid, $form(['display_name' => 'ZZ Test <script>alert(1)</script>', 'short_bio' => '"><img src=x onerror=alert(1)>']), 'provider-form.php?id=' . $pid);
$list = $b->get('providers.php?q=' . urlencode('ZZ Test'))['body'];
$view = $b->get('provider-view.php?id=' . $pid)['body'];
check('names are escaped in the list and the view', !str_contains($list . $view, '<script>alert(1)') && str_contains($list, '&lt;script&gt;'));
check('bio is escaped', !str_contains($view, '<img src=x') && str_contains($view, '&lt;img src=x'));
check('search finds the provider; SQL in the search is harmless', str_contains($list, 'ZZ Test') && $b->get("providers.php?q=" . urlencode("' OR 1=1 -- "))['status'] === 200);
check('status filter tab works', $b->get('providers.php?status=rejected')['status'] === 200);

echo "\n== Public application (become-provider.php) ==\n";
$pub = new Browser();
$apply = SITE . 'become-provider.php';
$r = $pub->get($apply);
check('application page loads with consent declaration', $r['status'] === 200 && str_contains($r['body'], 'of my own free will'));
$app = fn(array $over = []) => array_merge([
    'display_name' => 'ZZ Test Applicant', 'category_id' => $categoryId, 'date_of_birth' => $adultDob, 'email' => "$tag-app@example.test",
    'phone' => '9876501234', 'city' => 'Pune', 'languages' => 'English', 'short_bio' => 'Calm and kind.', 'bio' => '',
    'id_document_type' => 'aadhaar', 'id_document_last4' => '4321', 'consent' => '1', 'terms' => '1', 'website' => '',
    'photo' => new CURLFile($jpg, 'image/jpeg', 'me.jpg'), 'id_document' => new CURLFile($pdf, 'application/pdf', 'id.pdf'),
], $over);
$appCount = fn() => (int) $db->getProductCount("SELECT COUNT(*) FROM providers WHERE email LIKE ?", ["$tag-app%"]);
$privBefore = upload_count('private/documents');
$photosBefore = upload_count('providers');

$r = $pub->post($apply, $app(['date_of_birth' => $minorDob]), $apply);
check('under-18 applicant rejected, nothing stored, no files left', str_contains($r['body'], 'or older to apply') && $appCount() === 0 && upload_count('providers') === $photosBefore);
$r = $pub->post($apply, $app(['consent' => '', 'terms' => '']), $apply);
check('consent + terms are required', str_contains($r['body'], 'confirm the declaration') && str_contains($r['body'], 'accept the Terms') && $appCount() === 0);
$r = $pub->post($apply, $app(['id_document' => new CURLFile($fake, 'application/pdf', 'id.pdf')]), $apply);
check('fake ID document rejected and the photo is not left behind', str_contains($r['body'], 'Only JPG, PNG, WEBP or PDF') && $appCount() === 0 && upload_count('providers') === $photosBefore);
$r = $pub->post($apply, $app(['website' => 'http://spam.example']), $apply);
check('honeypot: bot submission pretends success but stores nothing', redirects_to($r, 'become-provider.php') && $appCount() === 0);
$r = $pub->request('POST', $apply, ['display_name' => 'x']);
check('application without CSRF token → 403', $r['status'] === 403);

$notesBefore = (int) $db->getProductCount("SELECT COUNT(*) FROM notifications WHERE type = 'provider_application'");
$r = $pub->post($apply, $app(), $apply);
$a = $db->getData('SELECT * FROM providers WHERE email = ?', ["$tag-app@example.test"]);
check('valid application → redirect (PRG) and a pending provider row', redirects_to($r, 'become-provider.php') && $a && $a['status'] === 'pending');
check('application row: source=application, inactive, unverified, consent recorded', $a['source'] === 'application' && !$a['is_active'] && !$a['id_verified'] && $a['consent_signed_at'] && $a['created_by'] === null);
check('application files: public photo + private document', str_starts_with((string) $a['photo'], 'providers/') && str_starts_with((string) $a['id_document_file'], 'private/documents/') && upload_count('private/documents') === $privBefore + 1);
check('success message shown once after redirect', str_contains($pub->follow()['body'], 'Application received') && !str_contains($pub->get($apply)['body'], 'Application received'));
check('admins are notified', (int) $db->getProductCount("SELECT COUNT(*) FROM notifications WHERE type = 'provider_application'") === $notesBefore + 1);
check('applicant confirmation goes through send_mail()', str_contains((string) @file_get_contents(LOG_PATH . '/mail.log'), "$tag-app@example.test"));
check('the application is not publicly visible', !is_visible((int) $a['id']));
$r = $pub->post($apply, $app(), $apply);
check('a second open application with the same email is refused', str_contains($r['body'], 'already an application') && $appCount() === 1);
$pub->post($apply, $app(['email' => "$tag-app2@example.test"]), $apply);
$pub->post($apply, $app(['email' => "$tag-app3@example.test"]), $apply);
$r = $pub->post($apply, $app(['email' => "$tag-app4@example.test"]), $apply);
check('more than 3 applications per session per hour are refused', str_contains($r['body'], 'Too many applications') && $appCount() === 3);
check('sidebar shows the pending-providers badge', preg_match('#providers\.php"[^>]*>.*?<span class="badge">\d+</span>#s', $b->get('dashboard.php')['body']) === 1);

@unlink($jpg);
@unlink($pdf);
@unlink($fake);
$phpErrors = php_errors_since($logMark);
check('no PHP warnings/notices in logs/php-error.log during the run', !$phpErrors, implode(' | ', array_slice($phpErrors, 0, 3)));

echo "\nResult: $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
