<?php
/**
 * Phase 12 end-to-end integration test (command line only). Needs Apache on :8080.
 * Run:  C:\xampp\php\php.exe tests/integration-http-test.php
 *
 * One complete journey through the real pages, the way people use the site:
 *   customer registers (18+) → browses category / listing / profile → picks a date and a free slot → books →
 *   booking-staff admin sees the notification and confirms → manager records the payment (reports + customer page) →
 *   customer cancels → manager refunds → customer books again and files a red-flag safety report →
 *   manager suspends the provider from the report (upcoming bookings cancelled, customer told, profile hidden) →
 *   manager blocks the customer (logged out at once, cannot log in) → activity log + mail log checked.
 * Creates data tagged "zz-it-…" and removes it at the end (also after a failure).
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../config/config.php';
require_once ADMIN_PATH . '/functions/admin.php';
require_once ADMIN_PATH . '/functions/reports.php';

const BASE = 'http://localhost:8080' . BASE_URL . '/';
const ADM = ADMIN_DIR . '/';
const PASS = 'TestPass123';
const AJAX = ['X-Requested-With: XMLHttpRequest', 'Accept: application/json'];
require_once __DIR__ . '/lib/http-client.php';
$logMark = log_mark();

$tag = 'zz-it-' . strtolower(random_code(5, 'abcdefghjkmnpqrstuvwxyz'));
$origAuto = setting('auto_confirm_bookings', '0');
$mailMark = is_file(LOG_PATH . '/mail.log') ? filesize(LOG_PATH . '/mail.log') : 0;

function cleanup()
{
    global $db, $tag, $origAuto;
    $db->executeStatement("UPDATE settings SET setting_value = ? WHERE setting_key = 'auto_confirm_bookings'", [$origAuto]);
    foreach ($db->getAllData('SELECT id FROM customers WHERE email LIKE ?', ["$tag%"]) ?: [] as $c) {
        foreach ($db->getAllData('SELECT id FROM safety_reports WHERE customer_id = ?', [$c['id']]) ?: [] as $rep) {
            $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND link = ?", ['safety-reports.php?id=' . $rep['id']]);
        }
        $db->executeStatement('DELETE FROM safety_reports WHERE customer_id = ?', [$c['id']]);
        foreach ($db->getAllData('SELECT id FROM bookings WHERE customer_id = ?', [$c['id']]) ?: [] as $b) {
            $db->executeStatement('DELETE FROM payments WHERE booking_id = ?', [$b['id']]);
            $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND link = ?", ['booking-view.php?id=' . $b['id']]);
        }
        $db->executeStatement('DELETE FROM bookings WHERE customer_id = ?', [$c['id']]);
        $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ?", [$c['id']]);
        $db->executeStatement('DELETE FROM customers WHERE id = ?', [$c['id']]);
    }
    foreach ($db->getAllData('SELECT id FROM admins WHERE email LIKE ?', ["$tag%"]) ?: [] as $a) {
        $db->executeStatement('DELETE FROM admin_activity_log WHERE admin_id = ?', [$a['id']]);
        $db->executeStatement('DELETE FROM admins WHERE id = ?', [$a['id']]);
    }
    $db->executeStatement('DELETE FROM login_attempts WHERE identifier LIKE ?', ["$tag%"]);
    $db->executeStatement('DELETE FROM providers WHERE slug LIKE ?', ["$tag%"]);
    $db->executeStatement('DELETE FROM company_locations WHERE name = ?', ["ZZ IT Lounge $tag"]);
}
register_shutdown_function('cleanup');

function admin_browser($key, $roleName)
{
    global $db, $tag;
    $roleId = (int) $db->getValue('SELECT id FROM roles WHERE name = ?', [$roleName]);
    $email = "$tag-$key@example.test";
    $db->insertData("INSERT INTO admins (role_id, name, email, password_hash, status, must_change_password) VALUES (?, ?, ?, ?, 'active', 0)",
        [$roleId, "ZZ IT $key", $email, password_hash(PASS, PASSWORD_DEFAULT)]);
    $b = new Browser();
    $b->post(ADM . 'index.php', ['email' => $email, 'password' => PASS], ADM . 'index.php');
    return [$b, (int) $db->getValue('SELECT id FROM admins WHERE email = ?', [$email])];
}
function json_of($res)
{
    return json_decode($res['body'], true) ?: [];
}
function booking_row($code)
{
    global $db;
    return $db->getData('SELECT * FROM bookings WHERE booking_code = ?', [$code]);
}
function customer_has_notification($cid, $titleStart)
{
    global $db;
    return (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND title LIKE ?", [$cid, $titleStart . '%']);
}
/** First free slot on $date for the service, via the public AJAX endpoint. */
function first_free_slot(Browser $b, $pid, $sid, $date, $after = '00:00')
{
    $j = json_of($b->request('GET', "ajax/get-slots.php?provider=$pid&service=$sid&date=$date", [], AJAX));
    foreach ($j['data']['groups'] ?? [] as $grp) {
        foreach ($grp['slots'] as $s) {
            if ($s['available'] && $s['time'] >= $after) {
                return $s['time'];
            }
        }
    }
    return null;
}

// ---------------------------------------------------------------------------------------------------------------
echo "\n== Set-up: one verified provider, a branch, three staff members ==\n";
$db->executeStatement("UPDATE settings SET setting_value = '0' WHERE setting_key = 'auto_confirm_bookings'");
$cat = $db->getData("SELECT id, slug, name FROM categories WHERE slug = 'female'");
$svc = $db->getData("SELECT id, name FROM services WHERE status = 'active' ORDER BY sort_order, id LIMIT 1");
$name = 'ZZ IT Ananya ' . strtoupper(substr($tag, -5));
$slug = "$tag-ananya";
$P = (int) $db->insertData(
    "INSERT INTO providers (category_id, display_name, slug, phone, email, date_of_birth, short_bio, city, status, is_active, id_verified, id_document_type,
        id_document_last4, id_document_file, id_verified_at, consent_signed_at, approved_at) VALUES (?, ?, ?, '9123400001', ?, '1994-04-04',
        'Warm conversation and city walks.', 'Pune', 'approved', 1, 1, 'passport', '7788', 'private/documents/it.webp', NOW(), NOW(), NOW())",
    [$cat['id'], $name, $slug, "$tag-ananya@example.test"]);
for ($d = 0; $d <= 6; $d++) {
    $db->insertData("INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, ?, '09:00', '21:00')", [$P, $d]);
}
$db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 3000, 60)', [$P, $svc['id']]);
$L = (int) $db->insertData("INSERT INTO company_locations (name, address_line, city, state, postal_code, latitude, longitude, phone, status) VALUES (?, '12 MG Road', 'Pune', 'Maharashtra', '411001', 18.52, 73.85, '02012345678', 'active')",
    ["ZZ IT Lounge $tag"]);
[$staff, $staffId] = admin_browser('staff', 'Booking Staff');
[$mgr, $mgrId] = admin_browser('manager', 'Manager');
check('provider, branch, Booking Staff + Manager accounts ready', $P && $L && $staffId && $mgrId
    && $staff->get(ADM . 'dashboard.php')['status'] === 200 && $mgr->get(ADM . 'dashboard.php')['status'] === 200);
$D = date('Y-m-d', strtotime('+4 days'));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== 1. Customer registers (18+) ==\n";
$cust = new Browser();
$email = "$tag-priya@example.test";
$r = $cust->post('register.php', ['full_name' => 'ZZ IT Priya', 'email' => $email, 'phone' => '+91 98200 22222',
    'date_of_birth' => date('Y-m-d', strtotime('-17 years')), 'password' => PASS, 'password_confirm' => PASS, 'age_confirm' => '1', 'terms' => '1', 'website' => ''], 'register.php');
check('under-18 date of birth is refused', $r['status'] === 200 && !$db->getValue('SELECT id FROM customers WHERE email = ?', [$email]));
$r = $cust->post('register.php', ['full_name' => 'ZZ IT Priya', 'email' => $email, 'phone' => '+91 98200 22222',
    'date_of_birth' => '1996-06-06', 'password' => PASS, 'password_confirm' => PASS, 'age_confirm' => '1', 'terms' => '1', 'website' => ''], 'register.php');
$c = $db->getData('SELECT * FROM customers WHERE email = ?', [$email]);
$cid = (int) ($c['id'] ?? 0);
check('adult registers and lands on the dashboard (logged in)', redirects_to($r, 'dashboard.php') && $cust->get('dashboard.php')['status'] === 200);
check('stored: hashed password, 18+ confirmation and terms timestamps', $c && password_verify(PASS, $c['password_hash']) && $c['password_hash'] !== PASS
    && $c['age_confirmed_at'] !== null && $c['terms_accepted_at'] !== null && $c['status'] === 'active');

// ---------------------------------------------------------------------------------------------------------------
echo "\n== 2. Browse: category → listing → profile ==\n";
$r = $cust->get('book.php');
check('category page lists ' . $cat['name'], $r['status'] === 200 && str_contains($r['body'], 'providers.php?category=' . $cat['slug']));
$r = $cust->get('providers.php?category=' . $cat['slug'] . '&q=' . rawurlencode($name));
check('listing shows the verified provider', $r['status'] === 200 && str_contains($r['body'], e($name)) && str_contains($r['body'], "provider.php?slug=$slug"));
$r = $cust->get("provider.php?slug=$slug");
check('profile shows service, price and Book now', $r['status'] === 200 && str_contains($r['body'], e($svc['name'])) && str_contains($r['body'], '3,000')
    && str_contains($r['body'], "booking.php?provider=$P"));
check('profile never shows private provider data', !str_contains($r['body'], '9123400001') && !str_contains($r['body'], "$tag-ananya@example.test")
    && !str_contains($r['body'], '1994-04-04') && !str_contains($r['body'], '7788'));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== 3. Book: date → slot → branch → confirm ==\n";
$page = $cust->get("booking.php?provider=$P&service=" . $svc['id']);
$tok = $cust->token();
check('booking wizard opens', $page['status'] === 200 && str_contains($page['body'], 'data-booking-form') && str_contains($page['body'], e("ZZ IT Lounge $tag")));
$j = json_of($cust->request('GET', "ajax/get-available-dates.php?provider=$P&service=" . $svc['id'], [], AJAX));
check("date $D is offered with free slots", (bool) array_filter($j['data']['dates'] ?? [], fn($d) => $d['date'] === $D && $d['free'] > 0));
$time1 = first_free_slot($cust, $P, $svc['id'], $D, '11:00');
check('a free slot is offered', $time1 !== null, (string) $time1);
$r = $cust->request('POST', 'ajax/create-booking.php', ['provider_id' => $P, 'service_id' => $svc['id'], 'date' => $D, 'time' => $time1,
    'location_type' => 'company', 'company_location_id' => $L, 'consent' => '1', 'customer_note' => 'First visit', 'csrf_token' => $tok], AJAX);
$j = json_of($r);
$code1 = $j['data']['booking_code'] ?? '';
$b1 = $code1 ? booking_row($code1) : null;
check('booking created (pending, ₹3,000, snapshot of branch address)', $r['status'] === 200 && $b1 && $b1['status'] === 'pending'
    && (float) $b1['total_amount'] === 3000.0 && str_contains((string) $b1['address_text'], '12 MG Road') && (int) $b1['customer_id'] === $cid);
check('the same slot is now shown unavailable', first_free_slot($cust, $P, $svc['id'], $D, $time1) !== $time1);
$r = $cust->get('booking-success.php?code=' . $code1);
check('success page shows the code', $r['status'] === 200 && str_contains($r['body'], $code1));
check('my bookings → Upcoming lists it', str_contains($cust->get('my-bookings.php')['body'], $code1));
check('customer notified (in-app)', customer_has_notification($cid, 'Booking received'));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== 4. Booking staff: notification → confirm ==\n";
$nid = (int) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'admin' AND link = ? ORDER BY id DESC LIMIT 1", ['booking-view.php?id=' . $b1['id']]);
check('admins got a "new booking" notification', $nid > 0);
check('it appears in the admin inbox', str_contains($staff->get(ADM . 'notifications.php')['body'], $code1));
$r = $staff->get(ADM . 'bookings.php?q=' . $code1);
check('searching the exact code opens the booking', redirects_to($r, 'booking-view.php?id=' . $b1['id']));
$view = 'booking-view.php?id=' . $b1['id'];
$r = $staff->get(ADM . $view);
check('booking page shows customer, provider and branch', $r['status'] === 200 && str_contains($r['body'], 'ZZ IT Priya') && str_contains($r['body'], e($name)) && str_contains($r['body'], 'First visit'));
check('booking staff cannot see payment controls', !str_contains($r['body'], 'value="record_payment"'));
$r = $staff->post(ADM . $view, ['action' => 'confirm'], ADM . $view);
check('staff confirms', redirects_to($r, 'booking-view.php') && booking_row($code1)['status'] === 'confirmed');
check('customer sees "Confirmed" + got a notification', str_contains($cust->get('booking-details.php?code=' . $code1)['body'], 'Confirmed') && customer_has_notification($cid, 'Booking confirmed'));
$r = $staff->post(ADM . $view, ['action' => 'record_payment', 'amount' => '3000', 'method' => 'cash', 'paid_at' => date('Y-m-d\TH:i')], ADM . $view);
check('booking staff cannot record a payment (no payments permission)', !$db->getValue('SELECT id FROM payments WHERE booking_id = ?', [$b1['id']]));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== 5. Manager records the payment ==\n";
$today = date('Y-m-d');
$netBefore = report_revenue($today, $today)[$today]['net'] ?? 0.0;
$r = $mgr->post(ADM . $view, ['action' => 'record_payment', 'amount' => '3000', 'method' => 'upi', 'transaction_ref' => 'UPI-IT-1', 'paid_at' => date('Y-m-d\TH:i')], ADM . $view);
$b1 = booking_row($code1);
check('payment saved → booking paid', redirects_to($r, 'booking-view.php') && $b1['payment_status'] === 'paid');
check("today's net revenue in reports went up by ₹3,000", abs((report_revenue($today, $today)[$today]['net'] ?? 0) - $netBefore - 3000) < 0.01);
$csv = $mgr->get(ADM . "reports.php?export=revenue_day&from=$today&to=$today");
check('reports CSV for today includes the payment', $csv['status'] === 200 && str_contains($csv['body'], $today));
$led = $mgr->get(ADM . 'payments.php?q=' . $code1);
check('payments ledger lists it', str_contains($led['body'], $code1) && str_contains($led['body'], 'UPI-IT-1'));
$det = $cust->get('booking-details.php?code=' . $code1)['body'];
check('customer sees the payment and "Paid"', str_contains($det, '3,000') && str_contains($det, 'Paid'));
check('customer notified about the payment', customer_has_notification($cid, 'Payment'));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== 6. Customer cancels, manager refunds ==\n";
$r = $cust->post('booking-details.php?code=' . $code1, ['action' => 'cancel', 'reason' => 'Travel plans changed'], 'booking-details.php?code=' . $code1);
$b1 = booking_row($code1);
check('customer cancels within the policy', $b1['status'] === 'cancelled' && $b1['cancelled_by'] === 'customer');
check('the slot is free again', first_free_slot($cust, $P, $svc['id'], $D, $time1) === $time1);
check('admins were told about the cancellation', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'admin' AND link = ? AND id > ?", [$view, $nid]));
$r = $mgr->post(ADM . $view, ['action' => 'record_payment', 'amount' => '10', 'method' => 'cash', 'paid_at' => date('Y-m-d\TH:i')], ADM . $view);
check('no new payment on a cancelled booking', (int) $db->getValue("SELECT COUNT(*) FROM payments WHERE booking_id = ? AND status = 'paid'", [$b1['id']]) === 1);
$r = $mgr->post(ADM . $view, ['action' => 'record_refund', 'amount' => '3000', 'method' => 'upi', 'paid_at' => date('Y-m-d\TH:i'), 'notes' => 'Full refund'], ADM . $view);
check('full refund → payment status "refunded"', booking_row($code1)['payment_status'] === 'refunded');
check("today's net revenue back where it was", abs((report_revenue($today, $today)[$today]['net'] ?? 0) - $netBefore) < 0.01);
check('customer sees the refund', str_contains($cust->get('booking-details.php?code=' . $code1)['body'], 'Refund'));
check('cancelled booking under the Cancelled tab', str_contains($cust->get('my-bookings.php?tab=cancelled')['body'], $code1));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== 7. Second booking, then a red-flag safety report ==\n";
$cust->get("booking.php?provider=$P");
$tok = $cust->token();
$D2 = date('Y-m-d', strtotime('+5 days'));
$time2 = first_free_slot($cust, $P, $svc['id'], $D2, '14:00');
$j = json_of($cust->request('POST', 'ajax/create-booking.php', ['provider_id' => $P, 'service_id' => $svc['id'], 'date' => $D2, 'time' => $time2,
    'location_type' => 'company', 'company_location_id' => $L, 'consent' => '1', 'csrf_token' => $tok], AJAX));
$code2 = $j['data']['booking_code'] ?? '';
check('second booking created', $code2 !== '' && booking_row($code2)['status'] === 'pending');
$r = $cust->post('report.php', ['booking' => booking_row($code2)['id'], 'reason' => 'coercion_or_trafficking',
    'details' => 'ZZ IT The companion seemed to be controlled by someone else during the call.'], 'report.php?booking=' . booking_row($code2)['id']);
$rep = $db->getData('SELECT * FROM safety_reports WHERE customer_id = ? ORDER BY id DESC LIMIT 1', [$cid]);
check('safety report saved, linked to provider and booking', redirects_to($r, 'report.php') && $rep && (int) $rep['provider_id'] === $P && $rep['reason'] === 'coercion_or_trafficking');
check('admins got an URGENT notification', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'admin' AND link = ? AND title LIKE '%URGENT%'", ['safety-reports.php?id=' . $rep['id']]));
$list = $mgr->get(ADM . 'safety-reports.php');
check('report is in "Needs action" with a red flag', str_contains($list['body'], 'safety-reports.php?id=' . $rep['id']));
check('booking staff cannot open safety reports', $staff->get(ADM . 'safety-reports.php?id=' . $rep['id'])['status'] === 403);

// ---------------------------------------------------------------------------------------------------------------
echo "\n== 8. Manager suspends the provider from the report ==\n";
$self = ADM . 'safety-reports.php?id=' . $rep['id'];
$r = $mgr->get($self);
check('review page offers the escalation box and quick suspend', str_contains($r['body'], 'value="suspend_provider"') && str_contains($r['body'], 'name="cancel_bookings"'));
$r = $mgr->post($self, ['action' => 'suspend_provider', 'reason' => 'Possible coercion — escalated', 'cancel_bookings' => '1'], $self);
check('provider suspended', $db->getValue('SELECT status FROM providers WHERE id = ?', [$P]) === 'suspended');
$b2 = booking_row($code2);
check('upcoming booking cancelled by admin', $b2['status'] === 'cancelled' && $b2['cancelled_by'] === 'admin');
check('customer told with a neutral message', customer_has_notification($cid, 'Booking cancelled')
    && !$db->getValue("SELECT id FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND message LIKE '%coercion%'", [$cid]));
check('profile now 404', $cust->get("provider.php?slug=$slug")['status'] === 404);
check('gone from the listing', !str_contains($cust->get('providers.php?category=' . $cat['slug'] . '&q=' . rawurlencode($name))['body'], "provider.php?slug=$slug"));
check('no dates or slots can be fetched for them', $cust->request('GET', "ajax/get-available-dates.php?provider=$P&service=" . $svc['id'], [], AJAX)['status'] === 404);
$cust->get("booking.php?provider=$P");
$r = $cust->request('POST', 'ajax/create-booking.php', ['provider_id' => $P, 'service_id' => $svc['id'], 'date' => $D2, 'time' => $time2,
    'location_type' => 'company', 'company_location_id' => $L, 'consent' => '1', 'csrf_token' => $tok], AJAX);
check('a direct booking request for them is refused', $r['status'] >= 400 && $r['status'] < 500 && !json_of($r)['success']);
$r = $mgr->post($self, ['action' => 'update', 'status' => 'resolved', 'admin_note' => 'Reported to police, ref ZZ-1'], $self);
$rep = $db->getData('SELECT * FROM safety_reports WHERE id = ?', [$rep['id']]);
check('report resolved with note, handled by the manager', $rep['status'] === 'resolved' && (int) $rep['handled_by'] === $mgrId && $rep['handled_at'] !== null);

// ---------------------------------------------------------------------------------------------------------------
echo "\n== 9. Manager blocks the customer ==\n";
$r = $mgr->post(ADM . "customer-view.php?id=$cid", ['action' => 'block', 'reason' => 'ZZ IT test block'], ADM . "customer-view.php?id=$cid");
check('customer blocked', $db->getValue('SELECT status FROM customers WHERE id = ?', [$cid]) === 'blocked');
check('their open session ends on the next request', redirects_to($cust->get('dashboard.php'), 'login.php'));
$again = new Browser();
$r = $again->post('login.php', ['email' => $email, 'password' => PASS], 'login.php');
check('they cannot log in again', !redirects_to($r, 'dashboard.php') && str_contains($r['body'], 'blocked'));

// ---------------------------------------------------------------------------------------------------------------
echo "\n== 10. Audit trail and outgoing messages ==\n";
$log = array_column($db->getAllData('SELECT action FROM admin_activity_log WHERE admin_id IN (?, ?)', [$staffId, $mgrId]) ?: [], 'action');
foreach (['booking.confirm', 'payment.payment', 'payment.refund', 'provider.suspend', 'booking.cancel', 'safety.update', 'customer.block', 'report.export'] as $a) {
    check("activity log has $a", in_array($a, $log, true), implode(',', array_unique($log)));
}
clearstatcache();
$mail = (string) @file_get_contents(LOG_PATH . '/mail.log', false, null, $mailMark);
check('booking e-mails went through send_mail() (logged)', substr_count($mail, $email) >= 3 && str_contains($mail, $code1));

$errs = php_errors_since($logMark);
check('no PHP warnings/notices/errors logged', !$errs, implode(' | ', array_slice($errs, 0, 3)));

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
