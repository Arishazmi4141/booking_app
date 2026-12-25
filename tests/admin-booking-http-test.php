<?php
/**
 * Phase 10 admin booking HTTP tests (command line only). Needs Apache on :8080.
 * Run:  C:\xampp\php\php.exe tests/admin-booking-http-test.php
 *
 * Covers bookings.php (tabs, search, filters, quick confirm), booking-view.php (confirm, cancel, reschedule, completed,
 * no-show, internal note), calendar.php + ajax/calendar-events.php, admin notifications.php, permissions (guest,
 * staff without the bookings module), CSRF, XSS, and two admins moving two bookings into the same slot at the same
 * moment (exactly one wins). Creates data tagged "zz-ab-…" and removes it at the end (also after a failure);
 * notifications that were unread before the run are made unread again.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../config/config.php';
require_once ADMIN_PATH . '/functions/admin.php';

const BASE = 'http://localhost:8080' . BASE_URL . '/' . ADMIN_DIR . '/';
const SITE = BASE_URL . '/';
const PASS = 'TestPass123';
const AJAX = ['X-Requested-With: XMLHttpRequest', 'Accept: application/json'];
require_once __DIR__ . '/lib/http-client.php';
$logMark = log_mark();

$tag = 'zz-ab-' . strtolower(random_code(5, 'abcdefghjkmnpqrstuvwxyz'));
$unreadBefore = array_map('intval', array_column($db->getAllData("SELECT id FROM notifications WHERE recipient_type = 'admin' AND is_read = 0") ?: [], 'id'));

function cleanup()
{
    global $db, $tag, $unreadBefore;
    $cids = array_column($db->getAllData('SELECT id FROM customers WHERE email LIKE ?', ["$tag%"]) ?: [], 'id');
    foreach ($cids as $cid) {
        foreach ($db->getAllData('SELECT id FROM bookings WHERE customer_id = ?', [$cid]) ?: [] as $b) {
            $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND link = ?", ['booking-view.php?id=' . $b['id']]);
        }
        $db->executeStatement('DELETE FROM bookings WHERE customer_id = ?', [$cid]);
        $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ?", [$cid]);
        $db->executeStatement('DELETE FROM customers WHERE id = ?', [$cid]);
    }
    $aids = array_column($db->getAllData('SELECT id FROM admins WHERE email LIKE ?', ["$tag%"]) ?: [], 'id');
    foreach ($aids as $aid) {
        $db->executeStatement('DELETE FROM admin_activity_log WHERE admin_id = ?', [$aid]);
        $db->executeStatement('DELETE FROM admins WHERE id = ?', [$aid]);
    }
    $db->executeStatement('DELETE FROM roles WHERE name LIKE ? AND is_super = 0', ["ZZ AB %"]);
    $db->executeStatement('DELETE FROM login_attempts WHERE identifier LIKE ?', ["$tag%"]);
    $db->executeStatement('DELETE FROM providers WHERE slug LIKE ?', ["$tag%"]);
    $db->executeStatement("DELETE FROM company_locations WHERE name LIKE 'ZZ AB %'");
    if ($unreadBefore) {   // "mark all as read" must not change real notifications permanently
        $in = implode(',', array_fill(0, count($unreadBefore), '?'));
        $db->executeStatement("UPDATE notifications SET is_read = 0, read_at = NULL WHERE id IN ($in)", $unreadBefore);
    }
}
register_shutdown_function('cleanup');

function make_provider($key)
{
    global $db, $tag, $cat, $svc;
    $id = (int) $db->insertData(
        "INSERT INTO providers (category_id, display_name, slug, phone, date_of_birth, status, is_active, id_verified, id_document_type, id_document_last4,
            id_document_file, consent_signed_at, approved_at) VALUES (?, ?, ?, '9123456780', '1993-03-03', 'approved', 1, 1, 'passport', '3333', 'private/documents/ab.webp', NOW(), NOW())",
        [$cat, "ZZ AB $key", "$tag-$key"]);
    for ($d = 0; $d <= 6; $d++) {
        $db->insertData("INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, ?, '00:00', '23:59')", [$id, $d]);
    }
    $db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 2500, 60)', [$id, $svc['id']]);
    return $id;
}
function make_customer($key, $name = null)
{
    global $db, $tag;
    $email = "$tag-$key@example.test";
    $db->insertData("INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at) VALUES (?, ?, '9876500000', ?, '1990-01-01', NOW(), NOW())",
        [$name ?? "ZZ AB $key", $email, password_hash(PASS, PASSWORD_DEFAULT)]);
    return ['id' => (int) $db->getValue('SELECT id FROM customers WHERE email = ?', [$email]), 'email' => $email];
}
function make_admin($key, $roleId)
{
    global $db, $tag;
    $email = "$tag-$key@example.test";
    $db->insertData('INSERT INTO admins (role_id, name, email, password_hash, status, must_change_password) VALUES (?, ?, ?, ?, \'active\', 0)',
        [$roleId, "ZZ AB $key", $email, password_hash(PASS, PASSWORD_DEFAULT)]);
    $b = new Browser();
    $b->login($email, PASS);
    return $b;
}
function book($cid, $pid, $date, $time)
{
    global $L, $svc;
    $r = create_booking($cid, ['provider_id' => $pid, 'service_id' => $svc['id'], 'date' => $date, 'time' => $time, 'location_type' => 'company', 'company_location_id' => $L, 'consent' => '1']);
    return $r['ok'] ? $r['booking'] : null;
}
function json_of($res)
{
    return json_decode($res['body'], true) ?: [];
}
function status_of($id)
{
    global $db;
    return $db->getValue('SELECT status FROM bookings WHERE id = ?', [$id]);
}

// ---------------------------------------------------------------------------
echo "\n== Test data ==\n";
$cat = (int) $db->getValue("SELECT id FROM categories WHERE slug = 'female'");
$svc = $db->getData("SELECT id, name FROM services WHERE status = 'active' ORDER BY sort_order, id LIMIT 1");
$P = make_provider('main');
$P2 = make_provider('second');
$L = (int) $db->insertData("INSERT INTO company_locations (name, address_line, city, latitude, longitude, phone, status) VALUES ('ZZ AB Lounge', '7 Test Road', 'Mumbai', 19.07, 72.87, '02287654321', 'active')");
$c1 = make_customer('c1', 'ZZ AB <script>alert(1)</script> One');
$c2 = make_customer('c2');
$D = date('Y-m-d', strtotime('+4 days'));
$D2 = date('Y-m-d', strtotime('+5 days'));
$b1 = book($c1['id'], $P, $D, '10:00');
$b2 = book($c2['id'], $P, $D, '12:00');
$b3 = book($c2['id'], $P2, $D, '15:00');
$past = (int) $db->insertData(
    "INSERT INTO bookings (booking_code, customer_id, provider_id, service_id, service_name, duration_min, start_at, end_at, location_type, company_location_id, address_text, price, total_amount, status)
     VALUES (?, ?, ?, ?, ?, 60, ?, ?, 'company', ?, 'ZZ AB Lounge', 2500, 2500, 'confirmed')",
    ['BKZZPAST-' . random_code(4), $c1['id'], $P, $svc['id'], $svc['name'], date('Y-m-d H:i:00', strtotime('-3 hours')), date('Y-m-d H:i:00', strtotime('-2 hours')), $L]);
$superRole = (int) $db->getValue('SELECT id FROM roles WHERE is_super = 1 ORDER BY id LIMIT 1');
$staffRole = (int) $db->getValue("SELECT id FROM roles WHERE name = 'Booking Staff'");
$noBookRole = (int) $db->insertData("INSERT INTO roles (name, is_super) VALUES ('ZZ AB NoBookings', 0)");
$db->insertData("INSERT INTO role_permissions (role_id, module) VALUES (?, 'dashboard'), (?, 'customers')", [$noBookRole, $noBookRole]);
$sa = make_admin('super', $superRole);
$st = make_admin('staff', $staffRole);
$nb = make_admin('nobook', $noBookRole);
check('test data created', $P && $P2 && $L && $c1['id'] && $c2['id'] && $b1 && $b2 && $b3 && $past && $noBookRole);

// ---------------------------------------------------------------------------
echo "\n== Access ==\n";
$g = new Browser();
foreach (['bookings.php', 'booking-view.php?id=' . $b1['id'], 'calendar.php', 'notifications.php'] as $page) {
    check("guest: $page → admin login", redirects_to($g->get($page), 'index.php'));
}
$r = $g->request('GET', "ajax/calendar-events.php?start=$D&end=$D2", [], AJAX);
check('guest: calendar events → 401 JSON', $r['status'] === 401 && (json_of($r)['success'] ?? true) === false);
foreach (['bookings.php', 'booking-view.php?id=' . $b1['id'], 'calendar.php', 'notifications.php'] as $page) {
    check("staff without Bookings/Notifications: $page → 403", $nb->get($page)['status'] === 403);
}
check('staff without Bookings: calendar events → 403 JSON', $nb->request('GET', "ajax/calendar-events.php?start=$D&end=$D2", [], AJAX)['status'] === 403);
$r = $nb->request('POST', 'booking-view.php?id=' . $b1['id'], ['action' => 'confirm', 'csrf_token' => $nb->token()]);
check('staff without Bookings: POST confirm → 403, unchanged', $r['status'] === 403 && status_of($b1['id']) === 'pending');
$dash = $nb->get('dashboard.php')['body'];
check('no Bookings permission: no top-bar booking search, no bell, codes not linked', !str_contains($dash, 'name="q" placeholder="Search booking code')
    && !str_contains($dash, 'notifications.php') && !str_contains($dash, 'booking-view.php'));
$cv = $nb->get('customer-view.php?id=' . $c1['id'])['body'];
check('customer page without Bookings: booking codes not linked', str_contains($cv, $b1['booking_code']) && !str_contains($cv, 'booking-view.php'));
check('Booking Staff role: bookings + calendar + notifications open', $st->get('bookings.php')['status'] === 200 && $st->get('calendar.php')['status'] === 200 && $st->get('notifications.php')['status'] === 200);
$sv = $st->get('booking-view.php?id=' . $b1['id'])['body'];
check('Booking Staff: no link to the provider page (no Providers permission)', str_contains($sv, 'ZZ AB main') && !str_contains($sv, 'provider-view.php'));

// ---------------------------------------------------------------------------
echo "\n== Bookings list ==\n";
$list = $sa->get('bookings.php');
check('list 200 with all test bookings', $list['status'] === 200 && str_contains($list['body'], $b1['booking_code']) && str_contains($list['body'], $b2['booking_code']) && str_contains($list['body'], $b3['booking_code']));
check('customer name escaped (XSS)', str_contains($list['body'], 'ZZ AB &lt;script&gt;alert(1)&lt;/script&gt; One') && !str_contains($list['body'], '<script>alert(1)'));
check('sidebar shows the pending-bookings badge', (bool) preg_match('#bookings\.php"[^>]*>.*?<span class="badge">\d+</span>#s', $list['body']));
$r = $sa->get('bookings.php?status=pending&q=' . urlencode($tag));
check('pending tab + search by customer email', str_contains($r['body'], $b1['booking_code']) && str_contains($r['body'], $b2['booking_code']) && !str_contains($r['body'], 'BKZZPAST'));
$r = $sa->get('bookings.php?q=' . urlencode($tag) . '&provider=' . $P2);
check('provider filter', str_contains($r['body'], $b3['booking_code']) && !str_contains($r['body'], $b1['booking_code']) && !str_contains($r['body'], $b2['booking_code']));
$r = $sa->get('bookings.php?q=ZZ+AB+second');
check('search by provider name', str_contains($r['body'], $b3['booking_code']) && !str_contains($r['body'], $b1['booking_code']));
$r = $sa->get('bookings.php?customer=' . $c1['id']);
check('customer filter + chip', str_contains($r['body'], $b1['booking_code']) && !str_contains($r['body'], $b2['booking_code']) && str_contains($r['body'], 'Customer: ZZ AB &lt;script&gt;'));
$r = $sa->get("bookings.php?q=" . urlencode($tag) . "&from=$D2&to=$D2");
check('date range filter (no bookings on that day)', !str_contains($r['body'], $b1['booking_code']) && str_contains($r['body'], 'No bookings match'));
$r = $sa->get("bookings.php?q=" . urlencode($tag) . "&from=$D2&to=$D");
check('swapped date range still works', str_contains($r['body'], $b1['booking_code']));
$r = $sa->get('bookings.php?q=' . urlencode($tag) . '&payment=paid');
check('payment filter', !str_contains($r['body'], $b1['booking_code']));
$r = $sa->get('bookings.php?q=' . urlencode("' OR 1=1 -- ") . '&sort=start_asc;DROP&status=x&provider=abc');
check('SQL injection / bad filter values harmless', $r['status'] === 200 && str_contains($r['body'], 'No bookings match'));
check('exact code in search → opens the booking', redirects_to($sa->get('bookings.php?q=' . strtolower($b2['booking_code'])), 'booking-view.php?id=' . $b2['id']));
$r = $sa->request('POST', 'bookings.php?status=pending', ['action' => 'confirm', 'id' => $b1['id']]);
check('quick confirm without CSRF → 403', $r['status'] === 403 && status_of($b1['id']) === 'pending');
$sa->get('bookings.php?status=pending');
$r = $sa->post('bookings.php?status=pending', ['action' => 'confirm', 'id' => $b1['id']]);
check('quick confirm → confirmed, back to the same list', redirects_to($r, 'bookings.php?status=pending') && status_of($b1['id']) === 'confirmed');
check('quick confirm logged in admin_activity_log', (bool) $db->getValue("SELECT id FROM admin_activity_log WHERE action = 'booking.confirm' AND entity = 'booking' AND entity_id = ?", [$b1['id']]));

// ---------------------------------------------------------------------------
echo "\n== Booking view & actions ==\n";
$v = $sa->get('booking-view.php?id=' . $b2['id']);
check('view: code, customer contact, provider phone, branch, history', $v['status'] === 200 && str_contains($v['body'], $b2['booking_code']) && str_contains($v['body'], '9876500000')
    && str_contains($v['body'], '9123456780') && str_contains($v['body'], 'ZZ AB Lounge') && str_contains($v['body'], 'Booking created'));
check('view (pending, future): Confirm + Reschedule + Cancel, no Completed', str_contains($v['body'], 'value="confirm"') && str_contains($v['body'], 'reschedule=1')
    && str_contains($v['body'], 'cancel-modal') && !str_contains($v['body'], 'value="complete"'));
check('unknown booking id → back to the list', redirects_to($sa->get('booking-view.php?id=999999999'), 'bookings.php'));
$r = $sa->post('booking-view.php?id=' . $b2['id'], ['action' => 'cancel', 'reason' => ''], 'booking-view.php?id=' . $b2['id']);
check('cancel without reason → refused, unchanged', redirects_to($r, 'booking-view.php?id=' . $b2['id']) && str_contains($sa->follow()['body'], 'give a reason') && status_of($b2['id']) === 'pending');
$r = $sa->post('booking-view.php?id=' . $b2['id'], ['action' => 'confirm']);
check('confirm → confirmed + message', redirects_to($r, 'booking-view.php') && str_contains($sa->follow()['body'], 'Booking confirmed') && status_of($b2['id']) === 'confirmed');
$v = $sa->get('booking-view.php?id=' . $b2['id'])['body'];
check('confirmed future booking: no Confirm, Completed not yet possible', !str_contains($v, 'value="confirm"') && !str_contains($v, 'value="complete"') && str_contains($v, 'after the start time'));
check('history shows the admin who confirmed', str_contains($v, 'ZZ AB super'));

echo "\n-- reschedule --\n";
$r = $sa->get('booking-view.php?id=' . $b2['id'] . "&reschedule=1&date=$D");
check('reschedule panel: date form + time radios, current time marked, taken time disabled', $r['status'] === 200 && str_contains($r['body'], 'name="time" value="15:00"')
    && str_contains($r['body'], '(now)') && (bool) preg_match('#value="10:00"\s+disabled#', $r['body']));
$r = $sa->post('booking-view.php?id=' . $b2['id'], ['action' => 'reschedule', 'date' => $D, 'time' => '10:00']);
check('move onto another booking → error, panel stays open', redirects_to($r, 'reschedule=1') && str_contains($sa->follow()['body'], 'clashes') && $db->getValue('SELECT start_at FROM bookings WHERE id = ?', [$b2['id']]) === "$D 12:00:00");
$r = $sa->post('booking-view.php?id=' . $b2['id'], ['action' => 'reschedule', 'date' => $D, 'time' => '16:00', 'note' => 'Moved <b>by</b> request']);
check('move to 16:00 → saved + message', redirects_to($r, 'booking-view.php?id=' . $b2['id']) && str_contains($sa->follow()['body'], 'Booking moved')
    && $db->getValue('SELECT start_at FROM bookings WHERE id = ?', [$b2['id']]) === "$D 16:00:00");
check('history note escaped', str_contains($sa->get('booking-view.php?id=' . $b2['id'])['body'], 'Moved &lt;b&gt;by&lt;/b&gt; request'));
check('reschedule logged', (bool) $db->getValue("SELECT id FROM admin_activity_log WHERE action = 'booking.reschedule' AND entity_id = ?", [$b2['id']]));
check('customer notified + message logged', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND type = 'booking_rescheduled'", [$c2['id']])
    && str_contains((string) file_get_contents(LOG_PATH . '/mail.log'), 'Booking rescheduled — ' . $b2['booking_code']));
$cb = new Browser();
$cb->post(SITE . 'login.php', ['email' => $c2['email'], 'password' => PASS], SITE . 'login.php');
$det = $cb->get(SITE . 'booking-details.php?code=' . $b2['booking_code'])['body'];
check('customer sees the new time + "Rescheduled" in the history', str_contains($det, '4:00 PM') && str_contains($det, 'Rescheduled'));

echo "\n-- internal note --\n";
$r = $sa->post('booking-view.php?id=' . $b2['id'], ['action' => 'save_note', 'admin_note' => 'VIP <img src=x onerror=alert(1)> guest']);
check('note saved', redirects_to($r, 'booking-view.php') && $db->getValue('SELECT admin_note FROM bookings WHERE id = ?', [$b2['id']]) === 'VIP <img src=x onerror=alert(1)> guest');
check('note escaped in the admin page', str_contains($sa->get('booking-view.php?id=' . $b2['id'])['body'], 'VIP &lt;img src=x onerror=alert(1)&gt; guest'));
check('note never shown to the customer', !str_contains($cb->get(SITE . 'booking-details.php?code=' . $b2['booking_code'])['body'], 'VIP'));

echo "\n-- cancel / completed / no-show --\n";
$sa->get('booking-view.php?id=' . $b2['id']);
$r = $sa->post('booking-view.php?id=' . $b2['id'], ['action' => 'cancel', 'reason' => 'Companion unwell']);
check('cancel with reason → cancelled by admin', redirects_to($r, 'booking-view.php') && status_of($b2['id']) === 'cancelled'
    && $db->getValue('SELECT cancelled_by FROM bookings WHERE id = ?', [$b2['id']]) === 'admin');
$det = $cb->get(SITE . 'booking-details.php?code=' . $b2['booking_code'])['body'];
check('customer sees "by our team" and the reason', str_contains($det, 'by our team') && str_contains($det, 'Companion unwell'));
$v = $sa->get('booking-view.php?id=' . $b2['id'])['body'];
check('cancelled: no action buttons left', !str_contains($v, 'value="confirm"') && !str_contains($v, 'cancel-modal') && !str_contains($v, 'reschedule=1'));
$r = $sa->post('booking-view.php?id=' . $b2['id'], ['action' => 'confirm']);
check('forced confirm of a cancelled booking → refused', str_contains($sa->follow()['body'], 'Only bookings that are') && status_of($b2['id']) === 'cancelled');
$v = $sa->get('booking-view.php?id=' . $past)['body'];
check('past confirmed booking: Completed + No-show offered', str_contains($v, 'value="complete"') && str_contains($v, 'value="no_show"'));
$r = $sa->post('booking-view.php?id=' . $past, ['action' => 'complete']);
check('mark completed', redirects_to($r, 'booking-view.php') && status_of($past) === 'completed');
$r = $sa->post('booking-view.php?id=' . $past, ['action' => 'no_show']);
check('no-show after completed → refused', status_of($past) === 'completed');
$r = $sa->request('POST', 'booking-view.php?id=' . $b3['id'], ['action' => 'cancel', 'reason' => 'x x x']);
check('booking action without CSRF → 403', $r['status'] === 403 && status_of($b3['id']) === 'pending');
$r = $sa->post('booking-view.php?id=' . $b3['id'], ['action' => 'explode'], 'booking-view.php?id=' . $b3['id']);
check('unknown action → error, unchanged', str_contains($sa->follow()['body'], 'Unknown action') && status_of($b3['id']) === 'pending');

// ---------------------------------------------------------------------------
echo "\n== Two admins move two bookings into the same slot at the same moment ==\n";
$m1 = book($c1['id'], $P, $D2, '09:00');
$m2 = book($c2['id'], $P, $D2, '11:00');
$sb = make_admin('super2', $superRole);
$sa->get('booking-view.php?id=' . $m1['id']);
$sb->get('booking-view.php?id=' . $m2['id']);
$h1 = $sa->post_handle('booking-view.php?id=' . $m1['id'], ['action' => 'reschedule', 'date' => $D2, 'time' => '14:00']);
$h2 = $sb->post_handle('booking-view.php?id=' . $m2['id'], ['action' => 'reschedule', 'date' => $D2, 'time' => '14:00']);
$mh = curl_multi_init();
curl_multi_add_handle($mh, $h1);
curl_multi_add_handle($mh, $h2);
do {
    curl_multi_exec($mh, $running);
    curl_multi_select($mh, 0.05);
} while ($running);
curl_multi_close($mh);
$at14 = (int) $db->getValue("SELECT COUNT(*) FROM bookings WHERE provider_id = ? AND start_at = ? AND status IN ('pending','confirmed')", [$P, "$D2 14:00:00"]);
$moved = (int) $db->getValue("SELECT COUNT(*) FROM booking_status_history WHERE booking_id IN (?, ?) AND action = 'rescheduled'", [$m1['id'], $m2['id']]);
check('exactly one booking moved to 14:00, the other kept its time', $at14 === 1 && $moved === 1
    && (int) $db->getValue('SELECT COUNT(*) FROM bookings WHERE id IN (?, ?) AND start_at IN (?, ?)', [$m1['id'], $m2['id'], "$D2 09:00:00", "$D2 11:00:00"]) === 1);

// ---------------------------------------------------------------------------
echo "\n== Calendar ==\n";
$r = $sa->get('calendar.php?provider=' . $P);
check('calendar page: FullCalendar + events URL + provider pre-selected', $r['status'] === 200 && str_contains($r['body'], 'fullcalendar/index.global.min.js')
    && str_contains($r['body'], 'calendar-events.php') && (bool) preg_match('#value="' . $P . '"\s+selected#', $r['body']));
$from = date('Y-m-d', strtotime('-1 day'));
$to = date('Y-m-d', strtotime('+10 days'));
$j = json_of($sa->request('GET', "ajax/calendar-events.php?start={$from}T00:00:00Z&end={$to}T00:00:00Z&provider=$P", [], AJAX));
$ev = [];
foreach ($j['data']['events'] ?? [] as $e) {
    $ev[$e['id']] = $e;
}
check('events: active bookings of the provider with link + status class', ($j['success'] ?? false) && isset($ev[$b1['id']]) && $ev[$b1['id']]['classNames'] === ['ev-confirmed']
    && str_ends_with($ev[$b1['id']]['url'], 'booking-view.php?id=' . $b1['id']) && $ev[$b1['id']]['start'] === "{$D}T10:00:00");
check('events: cancelled and other providers hidden by default', !isset($ev[$b2['id']]) && !isset($ev[$b3['id']]) && !isset($ev[$past]));
$j = json_of($sa->request('GET', "ajax/calendar-events.php?start=$from&end=$to&provider=$P&show=all", [], AJAX));
$ids = array_column($j['data']['events'] ?? [], 'id');
check('events: show=all includes cancelled + completed', in_array($b2['id'], $ids, true) && in_array($past, $ids, true));
check('events: bad range → 422, > 100 days → 422', $sa->request('GET', 'ajax/calendar-events.php?start=x&end=y', [], AJAX)['status'] === 422
    && $sa->request('GET', "ajax/calendar-events.php?start=2026-01-01&end=2026-12-31", [], AJAX)['status'] === 422);
check('events: POST → 405', $sa->request('POST', 'ajax/calendar-events.php', [], AJAX)['status'] === 405);

// ---------------------------------------------------------------------------
echo "\n== Notifications ==\n";
$nid = (int) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'admin' AND link = ?", ['booking-view.php?id=' . $b3['id']]);
$r = $sa->get('notifications.php');
check('unread tab lists the new-booking notification', $nid && str_contains($r['body'], 'New booking ' . $b3['booking_code']));
check('kind filter: bookings shown, providers hides them', str_contains($sa->get('notifications.php?kind=booking')['body'], $b3['booking_code'])
    && !str_contains($sa->get('notifications.php?kind=provider')['body'], $b3['booking_code']));
$r = $sa->request('POST', 'notifications.php', ['action' => 'open', 'id' => $nid]);
check('open without CSRF → 403', $r['status'] === 403);
$sa->get('notifications.php');
$r = $sa->post('notifications.php', ['action' => 'open', 'id' => $nid]);
check('open → marked read and sent to the booking', redirects_to($r, 'booking-view.php?id=' . $b3['id']) && (int) $db->getValue('SELECT is_read FROM notifications WHERE id = ?', [$nid]) === 1);
check('read notification leaves the unread tab, stays under All', !str_contains($sa->get('notifications.php')['body'], 'New booking ' . $b3['booking_code'])
    && str_contains($sa->get('notifications.php?tab=all')['body'], 'New booking ' . $b3['booking_code']));
$nid2 = (int) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'admin' AND link = ?", ['booking-view.php?id=' . $m1['id']]);
$sa->get('notifications.php');
$sa->post('notifications.php', ['action' => 'read', 'id' => $nid2]);
check('mark one as read', (int) $db->getValue('SELECT is_read FROM notifications WHERE id = ?', [$nid2]) === 1);
$sa->get('notifications.php');
$sa->post('notifications.php', ['action' => 'read_all']);
check('mark all as read', !$db->getValue("SELECT COUNT(*) FROM notifications WHERE recipient_type = 'admin' AND is_read = 0 AND link LIKE 'booking-view.php?id=%' AND link IN (?, ?)",
    ['booking-view.php?id=' . $b1['id'], 'booking-view.php?id=' . $m2['id']]));
$db->executeStatement("UPDATE notifications SET link = 'https://evil.example/x' WHERE id = ?", [$nid]);
$sa->get('notifications.php?tab=all');
$r = $sa->post('notifications.php?tab=all', ['action' => 'open', 'id' => $nid]);
check('a foreign link is never followed', redirects_to($r, 'notifications.php') && !str_contains($r['location'], 'evil'));
$db->executeStatement('UPDATE notifications SET link = ? WHERE id = ?', ['booking-view.php?id=' . $b3['id'], $nid]);

// ---------------------------------------------------------------------------
echo "\n== Links from other pages ==\n";
$dash = $sa->get('dashboard.php')['body'];
check('dashboard: booking codes link to the booking, "View all" + awaiting link', str_contains($dash, 'booking-view.php?id=') && str_contains($dash, 'bookings.php?status=pending'));
check('customer page: "All bookings" link', str_contains($sa->get('customer-view.php?id=' . $c1['id'])['body'], 'bookings.php?customer=' . $c1['id']));
$pv = $sa->get('provider-view.php?id=' . $P)['body'];
check('provider page: bookings + calendar links, linked codes', str_contains($pv, 'bookings.php?provider=' . $P) && str_contains($pv, 'calendar.php?provider=' . $P) && str_contains($pv, 'booking-view.php?id='));

// ---------------------------------------------------------------------------
$phpErrors = php_errors_since($logMark);
check('no PHP warnings/notices in logs/php-error.log during the run', !$phpErrors, implode(' | ', array_slice($phpErrors, 0, 3)));
echo "\nResult: $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
