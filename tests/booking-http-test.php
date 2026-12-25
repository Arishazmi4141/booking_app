<?php
/**
 * Phase 9 booking HTTP tests (command line only). Needs Apache on :8080.
 * Run:  C:\xampp\php\php.exe tests/booking-http-test.php
 *
 * Covers the wizard page, ajax/get-available-dates.php, ajax/get-slots.php, ajax/create-booking.php (incl.
 * CONCURRENT requests for one slot → exactly one booking), auto-confirm, success page, My bookings, booking details,
 * cancel (owner only, cut-off), ID tampering, XSS. Creates data tagged "zz-bh-…" and removes it at the end
 * (also after a failure).
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../config/config.php';

const BASE = 'http://localhost:8080' . BASE_URL . '/';
const PASS = 'TestPass123';
require_once __DIR__ . '/lib/http-client.php';
$logMark = log_mark();

$tag = 'zz-bh-' . strtolower(random_code(5, 'abcdefghjkmnpqrstuvwxyz'));
$origAuto = setting('auto_confirm_bookings', '0');
const AJAX = ['X-Requested-With: XMLHttpRequest', 'Accept: application/json'];

function cleanup()
{
    global $db, $tag, $origAuto;
    $db->executeStatement("UPDATE settings SET setting_value = ? WHERE setting_key = 'auto_confirm_bookings'", [$origAuto]);
    $cids = array_column($db->getAllData('SELECT id FROM customers WHERE email LIKE ?', ["$tag%"]) ?: [], 'id');
    foreach ($cids as $cid) {
        foreach ($db->getAllData('SELECT id FROM bookings WHERE customer_id = ?', [$cid]) ?: [] as $b) {
            $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND link = ?", ['booking-view.php?id=' . $b['id']]);
            foreach ($db->getAllData('SELECT id FROM safety_reports WHERE booking_id = ?', [$b['id']]) ?: [] as $rep) {
                $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND link = ?", ['safety-reports.php?id=' . $rep['id']]);
            }
        }
        $db->executeStatement('DELETE FROM safety_reports WHERE customer_id = ?', [$cid]);
        $db->executeStatement('DELETE FROM bookings WHERE customer_id = ?', [$cid]);
        $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ?", [$cid]);
        $db->executeStatement('DELETE FROM customers WHERE id = ?', [$cid]);
    }
    $db->executeStatement('DELETE FROM login_attempts WHERE identifier LIKE ?', ["$tag%"]);
    $db->executeStatement('DELETE FROM providers WHERE slug LIKE ?', ["$tag%"]);
    $db->executeStatement('DELETE FROM company_locations WHERE name LIKE ?', ['ZZ BH %']);
}
register_shutdown_function('cleanup');

$cat = (int) $db->getValue("SELECT id FROM categories WHERE slug = 'female'");
$svc = $db->getAllData("SELECT id, name FROM services WHERE status = 'active' ORDER BY sort_order, id LIMIT 2");

function make_provider($key, array $over = [])
{
    global $db, $tag, $cat;
    $row = array_merge(['category_id' => $cat, 'display_name' => "ZZ BH $key", 'slug' => "$tag-$key", 'date_of_birth' => '1993-03-03', 'status' => 'approved',
        'is_active' => 1, 'id_verified' => 1, 'id_document_type' => 'passport', 'id_document_last4' => '2222', 'id_document_file' => 'private/documents/bh.webp',
        'consent_signed_at' => date('Y-m-d H:i:s'), 'approved_at' => date('Y-m-d H:i:s')], $over);
    $id = (int) $db->insertData('INSERT INTO providers (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
    for ($d = 0; $d <= 6; $d++) {
        $db->insertData("INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, ?, '00:00', '23:59')", [$id, $d]);
    }
    return $id;
}
function make_customer($key, $dob = '1990-01-01')
{
    global $db, $tag;
    $email = "$tag-$key@example.test";
    $db->insertData("INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at) VALUES (?, ?, '9876543210', ?, ?, NOW(), NOW())",
        ["ZZ BH $key", $email, password_hash(PASS, PASSWORD_DEFAULT), $dob]);
    return ['id' => (int) $db->getValue('SELECT id FROM customers WHERE email = ?', [$email]), 'email' => $email];
}
function logged_in(array $c)
{
    $b = new Browser();
    $b->post('login.php', ['email' => $c['email'], 'password' => PASS], 'login.php');
    return $b;
}
function json_of($res)
{
    return json_decode($res['body'], true) ?: [];
}

// ---------------------------------------------------------------------------
echo "\n== Test data ==\n";
$P = make_provider('main', ['city' => 'Mumbai']);
$db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 2000, 60), (?, ?, 4500, 120)', [$P, $svc[0]['id'], $P, $svc[1]['id']]);
$NOSVC = make_provider('nosvc');
$HID = make_provider('hidden', ['status' => 'suspended']);
$db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 1000, 60)', [$HID, $svc[0]['id']]);
$L = (int) $db->insertData("INSERT INTO company_locations (name, address_line, city, latitude, longitude, phone, status) VALUES ('ZZ BH Lounge', '5 Test Road', 'Mumbai', 19.07, 72.87, '02212345678', 'active')");
$D = date('Y-m-d', strtotime('+3 days'));
$offDay = date('Y-m-d', strtotime('+6 days'));
$db->insertData('INSERT INTO provider_time_off (provider_id, off_date) VALUES (?, ?)', [$P, $offDay]);
$c1 = make_customer('c1');
$c2 = make_customer('c2');
check('test data created', $P && $NOSVC && $HID && $L && $c1['id'] && $c2['id']);
$base = ['provider_id' => $P, 'service_id' => $svc[0]['id'], 'date' => $D, 'time' => '10:00', 'location_type' => 'company', 'company_location_id' => $L, 'consent' => '1'];

// ---------------------------------------------------------------------------
echo "\n== Wizard page ==\n";
$g = new Browser();
check('guest → login page', redirects_to($g->get("booking.php?provider=$P&service=" . $svc[0]['id']), 'login.php'));
$r = $g->post('login.php', ['email' => $c1['email'], 'password' => PASS], 'login.php');
check('after login → back to the booking page', redirects_to($r, "booking.php?provider=$P"));
$b1 = logged_in($c1);
$page = $b1->get("booking.php?provider=$P&service=" . $svc[0]['id']);
check('wizard page 200, noindex, 5 steps', $page['status'] === 200 && str_contains($page['body'], 'noindex') && substr_count($page['body'], 'data-step="') === 5);
check('services, prices and branch listed', str_contains($page['body'], e($svc[1]['name'])) && str_contains($page['body'], money(4500)) && str_contains($page['body'], 'ZZ BH Lounge'));
check('page config: pre-selected service + endpoints', str_contains($page['body'], '"preService":"' . $svc[0]['id'] . '"') && str_contains($page['body'], 'get-slots.php'));
check('consent checkbox and cancellation policy shown', str_contains($page['body'], 'name="consent"') && str_contains($page['body'], 'Cancellation policy'));
check('hidden (suspended) provider → 404', $b1->get("booking.php?provider=$HID")['status'] === 404);
check('missing / bad provider id → 404', $b1->get('booking.php')['status'] === 404 && $b1->get('booking.php?provider=abc')['status'] === 404);
check('provider without services → friendly message', str_contains($b1->get("booking.php?provider=$NOSVC")['body'], 'No bookable services yet'));

// ---------------------------------------------------------------------------
echo "\n== Dates & slots ==\n";
$j = json_of($g2 = (new Browser())->request('GET', "ajax/get-available-dates.php?provider=$P&service=" . $svc[0]['id'], [], AJAX));
check('dates: guest → 401 with login link', $g2['status'] === 401 && str_contains($j['data']['login_url'] ?? '', 'login.php'));
$j = json_of($b1->request('GET', "ajax/get-available-dates.php?provider=$P&service=" . $svc[0]['id'], [], AJAX));
$byDate = array_column($j['data']['dates'] ?? [], 'free', 'date');
check('dates: whole booking window returned', count($byDate) === booking_rules()['window'] && array_key_first($byDate) === date('Y-m-d'));
check('dates: day off → 0 free, normal day → free times', ($byDate[$offDay] ?? -1) === 0 && ($byDate[$D] ?? 0) > 40);
check('dates: service the provider does not offer → 422', $b1->request('GET', "ajax/get-available-dates.php?provider=$P&service=999999", [], AJAX)['status'] === 422);
check('dates: hidden provider → 404', $b1->request('GET', "ajax/get-available-dates.php?provider=$HID&service=" . $svc[0]['id'], [], AJAX)['status'] === 404);
$j = json_of($b1->request('GET', "ajax/get-slots.php?provider=$P&service=" . $svc[0]['id'] . "&date=$D", [], AJAX));
$slots = [];
foreach ($j['data']['groups'] ?? [] as $grp) {
    foreach ($grp['slots'] as $s) {
        $slots[$s['time']] = $s['available'];
    }
}
check('slots: grouped Morning/Afternoon/Evening, 10:00 free', count($j['data']['groups'] ?? []) === 3 && ($slots['10:00'] ?? false) === true);
check('slots: date outside the window → 422', $b1->request('GET', "ajax/get-slots.php?provider=$P&service=" . $svc[0]['id'] . '&date=' . date('Y-m-d', strtotime('+200 days')), [], AJAX)['status'] === 422);
check('slots: POST → 405', $b1->request('POST', 'ajax/get-slots.php', [], AJAX)['status'] === 405);

// ---------------------------------------------------------------------------
echo "\n== Create booking ==\n";
check('create: GET → 405', $b1->request('GET', 'ajax/create-booking.php', [], AJAX)['status'] === 405);
check('create: without CSRF token → 403', $b1->request('POST', 'ajax/create-booking.php', $base, AJAX)['status'] === 403);
check('create: guest → 401', (new Browser())->request('POST', 'ajax/create-booking.php', $base, AJAX)['status'] === 401);
$b1->get("booking.php?provider=$P");
$tok1 = $b1->token();   // keep it: later responses are JSON without a token
$r = $b1->request('POST', 'ajax/create-booking.php', ['consent' => ''] + $base + ['csrf_token' => $tok1], AJAX);
check('create: missing consent → 422 with step "review"', $r['status'] === 422 && (json_of($r)['data']['step'] ?? '') === 'review');
$r = $b1->request('POST', 'ajax/create-booking.php', ['customer_note' => '<script>alert(1)</script> Hello'] + $base + ['csrf_token' => $tok1], AJAX);
$j = json_of($r);
$bk = $db->getData('SELECT * FROM bookings WHERE customer_id = ? ORDER BY id DESC LIMIT 1', [$c1['id']]);
check('create: success → code + redirect to the success page', $r['status'] === 200 && ($j['success'] ?? false) && $bk && ($j['data']['booking_code'] ?? '') === $bk['booking_code']
    && str_contains($j['data']['redirect'] ?? '', 'booking-success.php?code=' . $bk['booking_code']));
check('create: mail written for the customer', str_contains((string) file_get_contents(LOG_PATH . '/mail.log'), 'Subject: Booking received — ' . $bk['booking_code']));
$r = $b1->request('POST', 'ajax/create-booking.php', $base + ['csrf_token' => $tok1], AJAX);
check('create: same slot again → 409, step "time"', $r['status'] === 409 && (json_of($r)['data']['step'] ?? '') === 'time');
$j = json_of($b1->request('GET', "ajax/get-slots.php?provider=$P&service=" . $svc[0]['id'] . "&date=$D", [], AJAX));
$slots = [];
foreach ($j['data']['groups'] ?? [] as $grp) {
    foreach ($grp['slots'] as $s) {
        $slots[$s['time']] = $s['available'];
    }
}
check('slots: booked time and buffer now shown unavailable (09:30–11:00), 11:30 free', $slots['10:00'] === false && $slots['09:30'] === false && $slots['11:00'] === false && $slots['11:30'] === true);
$r = $b1->request('POST', 'ajax/create-booking.php', ['location_type' => 'customer', 'address_id' => '', 'address_line' => 'abc', 'city' => '', 'time' => '13:00'] + $base + ['csrf_token' => $tok1], AJAX);
$j = json_of($r);
check('create: incomplete new address → 422, step location, field errors', $r['status'] === 422 && ($j['data']['step'] ?? '') === 'location' && isset($j['data']['fields']['address_line'], $j['data']['fields']['city']));

$db->executeStatement("UPDATE settings SET setting_value = '1' WHERE setting_key = 'auto_confirm_bookings'");
$b2 = logged_in($c2);
$b2->get("booking.php?provider=$P");
$j = json_of($b2->request('POST', 'ajax/create-booking.php', ['time' => '15:00'] + $base + ['csrf_token' => $b2->token()], AJAX));
$auto = $db->getData('SELECT * FROM bookings WHERE customer_id = ? ORDER BY id DESC LIMIT 1', [$c2['id']]);
check('auto-confirm on → booking confirmed immediately', ($j['data']['status'] ?? '') === 'confirmed' && $auto['status'] === 'confirmed' && $auto['confirmed_at'] !== null);
$db->executeStatement("UPDATE settings SET setting_value = '0' WHERE setting_key = 'auto_confirm_bookings'");

// ---------------------------------------------------------------------------
echo "\n== Concurrency (CLAUDE.md §7.4) ==\n";
$racers = [];
for ($i = 1; $i <= 8; $i++) {
    $racers[] = logged_in(make_customer("race$i"));
}
foreach ($racers as $rb) {
    $rb->get("booking.php?provider=$P");    // CSRF token for each session
}
$fire = function (array $handles) {
    $mh = curl_multi_init();
    foreach ($handles as $h) {
        curl_multi_add_handle($mh, $h);
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh);
        }
    } while ($running && $status === CURLM_OK);
    $codes = [];
    foreach ($handles as $h) {
        $codes[] = curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($mh, $h);
    }
    curl_multi_close($mh);
    return $codes;
};
$codes = $fire(array_map(fn($rb) => $rb->post_handle('ajax/create-booking.php', ['time' => '18:00'] + $base, AJAX), $racers));
sort($codes);
$won = (int) $db->getValue("SELECT COUNT(*) FROM bookings WHERE provider_id = ? AND start_at = ? AND status IN ('pending','confirmed')", [$P, "$D 18:00:00"]);
check('8 customers book the same slot at the same moment → exactly 1 succeeds, 7 get 409', $codes === array_merge([200], array_fill(0, 7, 409)) && $won === 1, implode(',', $codes) . " / rows $won");
$codes = $fire(array_map(fn($rb) => $rb->post_handle('ajax/create-booking.php', ['time' => '19:30'] + $base, AJAX), [$racers[0], $racers[0], $racers[0]]));
sort($codes);
$won = (int) $db->getValue("SELECT COUNT(*) FROM bookings WHERE provider_id = ? AND start_at = ? AND status IN ('pending','confirmed')", [$P, "$D 19:30:00"]);
check('one customer double/triple-submits → exactly 1 booking', $codes[0] === 200 && $codes[1] === 409 && $codes[2] === 409 && $won === 1, implode(',', $codes));
$codes = $fire([
    $racers[1]->post_handle('ajax/create-booking.php', ['time' => '21:00'] + $base, AJAX),
    $racers[2]->post_handle('ajax/create-booking.php', ['time' => '21:30'] + $base, AJAX),   // overlaps 21:00–22:00 (+ buffer)
]);
sort($codes);
check('overlapping (not identical) times at the same moment → only 1 succeeds', $codes === [200, 409], implode(',', $codes));

// ---------------------------------------------------------------------------
echo "\n== Success, My bookings, details ==\n";
$code = $bk['booking_code'];
$s = $b1->get('booking-success.php?code=' . $code);
check('success page: code, status, branch', $s['status'] === 200 && str_contains($s['body'], $code) && str_contains($s['body'], 'Awaiting confirmation') && str_contains($s['body'], 'ZZ BH Lounge'));
check("success page of another customer's booking → 404", $b2->get('booking-success.php?code=' . $code)['status'] === 404);
$my = $b1->get('my-bookings.php')['body'];
check('My bookings: upcoming tab lists it', str_contains($my, $code) && str_contains($my, 'ZZ BH main'));
check("My bookings: never another customer's booking", !str_contains($my, $auto['booking_code']));
$db->updateData("UPDATE bookings SET status = 'completed' WHERE id = ?", [$auto['id']]);
check('My bookings: completed booking in the Past tab', str_contains($b2->get('my-bookings.php?tab=past')['body'], $auto['booking_code']) && !str_contains($b2->get('my-bookings.php')['body'], $auto['booking_code']));
$det = $b1->get('booking-details.php?code=' . $code);
check('details: 200 with history, branch phone, payment status, cancel form', $det['status'] === 200 && str_contains($det['body'], 'Booking created') && str_contains($det['body'], '02212345678')
    && str_contains($det['body'], 'Unpaid') && str_contains($det['body'], 'name="action" value="cancel"'));
check('details: print receipt + report link', str_contains($det['body'], 'data-print') && str_contains($det['body'], 'report.php?booking=' . $bk['id']));
check('details: customer note escaped (XSS)', str_contains($det['body'], '&lt;script&gt;alert(1)&lt;/script&gt; Hello') && !str_contains($det['body'], '<script>alert(1)'));
check("details: another customer's booking → 404 (ID tampering)", $b2->get('booking-details.php?code=' . $code)['status'] === 404);
check('details: malformed code → 404', $b1->get('booking-details.php?code=' . urlencode("' OR 1=1 --"))['status'] === 404);
check('dashboard lists the upcoming booking', str_contains($b1->get('dashboard.php')['body'], 'booking-details.php?code=' . $code));
check('report form pre-filled from the booking', str_contains($b1->get('report.php?booking=' . $bk['id'])['body'], $code));

// ---------------------------------------------------------------------------
echo "\n== Cancel ==\n";
$r = $b1->request('POST', 'booking-details.php?code=' . $code, ['action' => 'cancel']);
check('cancel without CSRF → 403', $r['status'] === 403 && $db->getValue('SELECT status FROM bookings WHERE id = ?', [$bk['id']]) === 'pending');
$b2->get('my-bookings.php');
$r = $b2->request('POST', 'booking-details.php?code=' . $code, ['action' => 'cancel', 'csrf_token' => $b2->token()]);
check("another customer cannot cancel it (404, unchanged)", $r['status'] === 404 && $db->getValue('SELECT status FROM bookings WHERE id = ?', [$bk['id']]) === 'pending');
$r = $b1->post('booking-details.php?code=' . $code, ['action' => 'cancel', 'reason' => 'Plans changed'], 'booking-details.php?code=' . $code);
check('owner cancels → redirect + "cancelled" message', redirects_to($r, 'booking-details.php?code=' . $code) && str_contains($b1->follow()['body'], 'has been cancelled'));
$c = $db->getData('SELECT * FROM bookings WHERE id = ?', [$bk['id']]);
check('status cancelled by customer with reason + history', $c['status'] === 'cancelled' && $c['cancelled_by'] === 'customer' && $c['cancel_reason'] === 'Plans changed'
    && (bool) $db->getValue("SELECT id FROM booking_status_history WHERE booking_id = ? AND action = 'cancelled'", [$bk['id']]));
$after = $b1->get('booking-details.php?code=' . $code)['body'];
check('details after cancel: no cancel form, reason shown', !str_contains($after, 'value="cancel"') && str_contains($after, 'Plans changed'));
check('cancelled booking in the Cancelled tab', str_contains($b1->get('my-bookings.php?tab=cancelled')['body'], $code));
$j = json_of($b1->request('GET', "ajax/get-slots.php?provider=$P&service=" . $svc[0]['id'] . "&date=$D", [], AJAX));
$free10 = null;
foreach ($j['data']['groups'] ?? [] as $grp) {
    foreach ($grp['slots'] as $s) {
        if ($s['time'] === '10:00') {
            $free10 = $s['available'];
        }
    }
}
check('the cancelled time is free again', $free10 === true);

$soonCode = 'BK' . date('ymd') . '-ZZ' . random_code(2, 'ABCDEFGHJKMNPQRSTUVWXYZ23456789');
$db->insertData("INSERT INTO bookings (booking_code, customer_id, provider_id, service_id, service_name, duration_min, start_at, end_at, location_type, company_location_id, address_text, price, total_amount, status)
    VALUES (?, ?, ?, ?, 'Soon', 60, ?, ?, 'company', ?, 'ZZ BH Lounge', 2000, 2000, 'confirmed')",
    [$soonCode, $c1['id'], $P, $svc[0]['id'], date('Y-m-d H:i:00', strtotime('+3 hours')), date('Y-m-d H:i:00', strtotime('+4 hours')), $L]);
$det = $b1->get('booking-details.php?code=' . $soonCode)['body'];
check('inside the cut-off: no cancel form, explanation + contact link', !str_contains($det, 'value="cancel"') && str_contains($det, 'hours before the start'));
$r = $b1->post('booking-details.php?code=' . $soonCode, ['action' => 'cancel'], 'booking-details.php?code=' . $soonCode);
check('inside the cut-off: forced POST refused, still confirmed', $r['status'] === 200 && str_contains($r['body'], 'hours before the start')
    && $db->getValue('SELECT status FROM bookings WHERE booking_code = ?', [$soonCode]) === 'confirmed');

// ---------------------------------------------------------------------------
$phpErrors = php_errors_since($logMark);
check('no PHP warnings/notices in logs/php-error.log during the run', !$phpErrors, implode(' | ', array_slice($phpErrors, 0, 3)));

echo "\nResult: $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
