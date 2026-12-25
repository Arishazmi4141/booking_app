<?php
/**
 * Phase 11 tests (command line only, no Apache needed): payment rules (functions/payments.php), report queries
 * (booking@1937admin/functions/reports.php) cross-checked with direct SQL, CSV cell safety, and
 * admin_cancel_upcoming_bookings(). Creates rows tagged "zz-pt-…" and removes them at the end (also after a failure).
 * Run:  C:\xampp\php\php.exe tests/payments-test.php
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../config/config.php';
require_once ADMIN_PATH . '/functions/admin.php';
require_once ADMIN_PATH . '/functions/reports.php';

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

$tag = 'zz-pt-' . strtolower(random_code(5, 'abcdefghjkmnpqrstuvwxyz'));
function cleanup()
{
    global $db, $tag;
    foreach ($db->getAllData('SELECT id FROM customers WHERE email LIKE ?', ["$tag%"]) ?: [] as $c) {
        foreach ($db->getAllData('SELECT id FROM bookings WHERE customer_id = ?', [$c['id']]) ?: [] as $b) {
            $db->executeStatement('DELETE FROM payments WHERE booking_id = ?', [$b['id']]);
            $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND link = ?", ['booking-view.php?id=' . $b['id']]);
        }
        $db->executeStatement('DELETE FROM bookings WHERE customer_id = ?', [$c['id']]);
        $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ?", [$c['id']]);
        $db->executeStatement('DELETE FROM customers WHERE id = ?', [$c['id']]);
    }
    $db->executeStatement('DELETE FROM providers WHERE slug LIKE ?', ["$tag%"]);
    $db->executeStatement('DELETE FROM company_locations WHERE name = ?', ["ZZ PT $tag"]);
}
register_shutdown_function('cleanup');

function err_of($r)
{
    return $r['ok'] ? 'ok' : ($r['status'] . ' ' . $r['message']);
}

// ---------------------------------------------------------------------------
echo "\n== Amounts, status, dates, CSV (pure) ==\n";
check('"1499.5" → 149950 paise', payment_amount_paise('1499.5') === 149950);
check('"1,500" and "₹ 2,500.00" accepted', payment_amount_paise('1,500') === 150000 && payment_amount_paise('₹ 2,500.00') === 250000);
check('0, negative, 3 decimals, text, empty → rejected', payment_amount_paise('0') === null && payment_amount_paise('-5') === null
    && payment_amount_paise('1.234') === null && payment_amount_paise('abc') === null && payment_amount_paise('') === null && payment_amount_paise('1e3') === null);
check('0.01 is the smallest amount', payment_amount_paise('0.01') === 1 && payment_amount_paise('0.00') === null);
check('to_paise / paise_to_decimal round-trip', to_paise('2500.10') === 250010 && paise_to_decimal(250010) === '2500.10');
check('status: nothing paid → unpaid', payment_status_for(0, 250000, 0) === 'unpaid');
check('status: part paid → partially_paid', payment_status_for(100000, 250000, 0) === 'partially_paid');
check('status: all paid → paid', payment_status_for(250000, 250000, 0) === 'paid');
check('status: all refunded → refunded', payment_status_for(0, 250000, 250000) === 'refunded');
check('status: partly refunded → partially_paid', payment_status_for(150000, 250000, 100000) === 'partially_paid');
$now = strtotime('2026-12-17 15:00:00');
check('date: datetime-local format accepted', payment_datetime('2026-12-17T14:30', $now) === '2026-12-17 14:30:00');
check('date: 4 minutes ahead allowed (clock drift), 10 minutes ahead rejected',
    payment_datetime('2026-12-17 15:04', $now) !== null && payment_datetime('2026-12-17 15:10', $now) === null);
check('date: impossible / garbage / too old rejected', payment_datetime('2026-02-30 10:00', $now) === null
    && payment_datetime('yesterday', $now) === null && payment_datetime('2020-01-01 10:00', $now) === null);
check('CSV: formulas neutralised', csv_cell('=HYPERLINK("x")') === "'=HYPERLINK(\"x\")" && csv_cell('+1+1') === "'+1+1"
    && csv_cell('@SUM(A1)') === "'@SUM(A1)" && csv_cell('-2+3') === "'-2+3");
check('CSV: numbers and plain text unchanged', csv_cell('-1500.00') === '-1500.00' && csv_cell('2500') === '2500' && csv_cell('Asha Rao') === 'Asha Rao');

// ---------------------------------------------------------------------------
echo "\n== Test data ==\n";
$cat = (int) $db->getValue("SELECT id FROM categories WHERE slug = 'female'");
$svc = $db->getData("SELECT id, name FROM services WHERE status = 'active' ORDER BY sort_order, id LIMIT 1");
$P = (int) $db->insertData(
    "INSERT INTO providers (category_id, display_name, slug, phone, date_of_birth, status, is_active, id_verified, id_document_type, id_document_last4,
        id_document_file, consent_signed_at, approved_at) VALUES (?, ?, ?, '9123456780', '1992-02-02', 'approved', 1, 1, 'passport', '1234', 'private/documents/pt.webp', NOW(), NOW())",
    [$cat, 'ZZ PT Provider', "$tag-p"]);
for ($d = 0; $d <= 6; $d++) {
    $db->insertData("INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, ?, '00:00', '23:59')", [$P, $d]);
}
$db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 2500, 60)', [$P, $svc['id']]);
$L = (int) $db->insertData("INSERT INTO company_locations (name, address_line, city, status) VALUES (?, '1 Test Road', 'Mumbai', 'active')", ["ZZ PT $tag"]);
$email = "$tag-c@example.test";
$db->insertData("INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at) VALUES ('ZZ PT Customer', ?, '9876500000', 'x', '1990-01-01', NOW(), NOW())", [$email]);
$C = (int) $db->getValue('SELECT id FROM customers WHERE email = ?', [$email]);
$D = date('Y-m-d', strtotime('+3 days'));
$book = fn($time) => create_booking($C, ['provider_id' => $P, 'service_id' => $svc['id'], 'date' => $D, 'time' => $time, 'location_type' => 'company', 'company_location_id' => $L, 'consent' => '1']);
$r1 = $book('10:00');
$r2 = $book('13:00');
$r3 = $book('16:00');
check('3 bookings created (₹2,500 each)', $r1['ok'] && $r2['ok'] && $r3['ok'], err_of($r1) . ' ' . err_of($r2) . ' ' . err_of($r3));
$B1 = $r1['booking']['id'];
$B2 = $r2['booking']['id'];
$B3 = $r3['booking']['id'];
$at = date('Y-m-d\TH:i');
$pay = fn($bid, $amount, $method = 'upi', $kind = 'payment', $extra = []) => record_payment($bid, $kind, $extra + ['amount' => $amount, 'method' => $method, 'transaction_ref' => 'zz-ref', 'paid_at' => $at, 'notes' => ''], 0);
$pstatus = fn($bid) => $db->getValue('SELECT payment_status FROM bookings WHERE id = ?', [$bid]);

$revBefore = report_revenue(date('Y-m-d'), date('Y-m-d'))[date('Y-m-d')];

// ---------------------------------------------------------------------------
echo "\n== Payments ==\n";
check('new booking is unpaid', $pstatus($B1) === 'unpaid');
foreach (['0' => 'zero', 'abc' => 'text', '1.234' => '3 decimals'] as $bad => $label) {
    $r = $pay($B1, $bad);
    check("amount $label → 422", !$r['ok'] && $r['status'] === 422 && isset($r['fields']['amount']), err_of($r));
}
$r = $pay($B1, '100', 'bitcoin');
check('unknown method → 422', !$r['ok'] && isset($r['fields']['method']));
$r = $pay($B1, '100', 'upi', 'payment', ['paid_at' => date('Y-m-d\TH:i', strtotime('+1 day'))]);
check('future date → 422', !$r['ok'] && isset($r['fields']['paid_at']));
$r = $pay($B1, '100', 'upi', 'payment', ['paid_at' => date('Y-m-d\TH:i', strtotime('-2 days'))]);
check('date before the booking was made → 422', !$r['ok'] && isset($r['fields']['paid_at']), err_of($r));
$r = $pay($B1, '100', 'upi', 'payment', ['transaction_ref' => str_repeat('x', 101)]);
check('reference over 100 characters → 422', !$r['ok'] && isset($r['fields']['transaction_ref']));
$r = $pay($B1, '100', 'upi', 'gift');
check('unknown payment type → rejected', !$r['ok']);
check('nothing was stored by the rejected attempts', !(int) $db->getValue('SELECT COUNT(*) FROM payments WHERE booking_id = ?', [$B1]));

$p1 = $pay($B1, '1000');
check('₹1,000 by UPI → partially paid', $p1['ok'] && $p1['payment_status'] === 'partially_paid' && $pstatus($B1) === 'partially_paid', err_of($p1));
check('stored as a paid row with reference', (bool) $db->getValue("SELECT id FROM payments WHERE id = ? AND status = 'paid' AND amount = 1000 AND method = 'upi' AND transaction_ref = 'zz-ref'", [$p1['payment_id'] ?? 0]));
check('status history "payment" entry', (bool) $db->getValue("SELECT id FROM booking_status_history WHERE booking_id = ? AND action = 'payment' AND note LIKE 'Payment of%'", [$B1]));
check('customer notified (payment_received)', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND type = 'payment_received'", [$C]));
$r = $pay($B1, '1500.01');
check('more than the balance due (₹1,500) → 422', !$r['ok'] && $r['status'] === 422, err_of($r));
$p2 = $pay($B1, '1500', 'cash');
check('remaining ₹1,500 cash → paid', $p2['ok'] && $pstatus($B1) === 'paid', err_of($p2));
$r = $pay($B1, '1');
check('fully paid → further payment refused (409)', !$r['ok'] && $r['status'] === 409);
$r = $pay($B1, '2500.01', 'upi', 'refund');
check('refund above amount paid → 422', !$r['ok'] && $r['status'] === 422);
$f1 = $pay($B1, '500', 'upi', 'refund');
check('refund ₹500 → partially paid, stored as refunded row', $f1['ok'] && $pstatus($B1) === 'partially_paid'
    && $db->getValue('SELECT status FROM payments WHERE id = ?', [$f1['payment_id'] ?? 0]) === 'refunded', err_of($f1));
check('customer notified (payment_refunded)', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND type = 'payment_refunded'", [$C]));
check('totals: paid 2500, refunded 500, net 2000', booking_payment_totals($B1) === ['paid' => 250000, 'refunded' => 50000, 'net' => 200000]);

echo "\n== Void ==\n";
$r = void_payment($p1['payment_id'], 'x', 0);
check('void needs a reason (3+ characters)', !$r['ok'] && $r['status'] === 422);
$v1 = void_payment($p1['payment_id'], 'Entered twice', 0);
check('void ₹1,000 payment → net 1000, partially paid', $v1['ok'] && booking_payment_totals($B1)['net'] === 100000 && $pstatus($B1) === 'partially_paid', err_of($v1));
check('voided row kept as "failed" with the reason in its notes', (bool) $db->getValue("SELECT id FROM payments WHERE id = ? AND status = 'failed' AND notes LIKE '%[Voided: Entered twice]%'", [$p1['payment_id']]));
$r = void_payment($p1['payment_id'], 'Again', 0);
check('voiding twice → 409', !$r['ok'] && $r['status'] === 409);
$f2 = $pay($B1, '1000', 'cash', 'refund');
check('refund the remaining ₹1,000 → refunded', $f2['ok'] && $pstatus($B1) === 'refunded', err_of($f2));
$r = void_payment($p2['payment_id'], 'Bounced', 0);
check('voiding a payment that would leave more refunded than paid → 409', !$r['ok'] && $r['status'] === 409 && $pstatus($B1) === 'refunded');
$v2 = void_payment($f2['payment_id'], 'Refund not sent', 0);
check('void the refund → back to partially paid (net 1000)', $v2['ok'] && $pstatus($B1) === 'partially_paid' && booking_payment_totals($B1)['net'] === 100000);
check('unknown payment id → 404', void_payment(999999999, 'Missing', 0)['status'] === 404);
check('customer page hides voided rows (query excludes failed)', !(int) $db->getValue("SELECT COUNT(*) FROM payments WHERE booking_id = ? AND status <> 'failed' AND id = ?", [$B1, $p1['payment_id']]));

echo "\n== Cancelled bookings ==\n";
$q = $pay($B2, '500');
$c = admin_update_booking_status($B2, 'cancel', 0, 'Customer asked');
check('₹500 paid, then booking cancelled', $q['ok'] && $c['ok']);
$r = $pay($B2, '100');
check('no new payments on a cancelled booking (409)', !$r['ok'] && $r['status'] === 409);
$f3 = $pay($B2, '500', 'upi', 'refund');
check('refund on a cancelled booking allowed → refunded', $f3['ok'] && $pstatus($B2) === 'refunded', err_of($f3));

// ---------------------------------------------------------------------------
echo "\n== Reports (cross-checked with direct SQL) ==\n";
$today = date('Y-m-d');
$revAfter = report_revenue($today, $today)[$today];
// Test rows today: paid 1000 (voided) + 1500 + 500 = 2000 active paid; refunds 500 + 1000 (voided) + 500 = 1000 active.
check('revenue today grew by exactly the test rows: received +2000, refunded +1000',
    abs(($revAfter['received'] - $revBefore['received']) - 2000) < 0.001 && abs(($revAfter['refunded'] - $revBefore['refunded']) - 1000) < 0.001,
    json_encode([$revBefore, $revAfter]));
$direct = $db->getData("SELECT SUM(CASE WHEN status='paid' THEN amount ELSE 0 END) r, SUM(CASE WHEN status='refunded' THEN amount ELSE 0 END) f
    FROM payments WHERE DATE(paid_at) = CURDATE()");
check('revenue today = direct SQL (voided rows excluded)', abs($revAfter['received'] - (float) $direct['r']) < 0.001
    && abs($revAfter['refunded'] - (float) $direct['f']) < 0.001 && abs($revAfter['net'] - ((float) $direct['r'] - (float) $direct['f'])) < 0.001);
$from30 = date('Y-m-d', strtotime('-29 days'));
$days = report_revenue($from30, $today);
check('30-day revenue has 30 days, zero-filled, oldest first', count($days) === 30 && array_key_first($days) === $from30 && array_key_last($days) === $today);
$months = report_revenue(date('Y-01-01'), $today, 'month');
$directYear = (float) $db->getValue("SELECT COALESCE(SUM(CASE status WHEN 'paid' THEN amount WHEN 'refunded' THEN -amount END), 0) FROM payments WHERE status IN ('paid','refunded') AND paid_at >= ? AND paid_at < ?",
    [date('Y-01-01') . ' 00:00:00', report_end($today)]);
check('monthly net this year = direct SQL', abs(array_sum(array_column($months, 'net')) - $directYear) < 0.001 && count($months) === (int) date('n'));
$nb = report_new_bookings($today, $today);
check('new bookings today = direct SQL', $nb[$today] === (int) $db->getValue('SELECT COUNT(*) FROM bookings WHERE DATE(created_at) = CURDATE()'));
$st = report_bookings_by_status($D, $D);
$directSt = $db->getAllData('SELECT status, COUNT(*) n FROM bookings WHERE DATE(start_at) = ? GROUP BY status', [$D]) ?: [];
$okSt = count($st) === count(BOOKING_STATUSES);
foreach ($directSt as $row) {
    $okSt = $okSt && $st[$row['status']]['count'] === (int) $row['n'];
}
check('bookings by status = direct SQL (every status present)', $okSt && array_sum(array_column($st, 'count')) === (int) array_sum(array_column($directSt, 'n')));
$rows = array_values(array_filter(report_bookings_by('provider', $D, $D), fn($r) => (int) $r['id'] === $P));
check('by provider: 3 bookings, 1 cancelled, booked value 5000 (cancelled left out), collected 1000',
    $rows && (int) $rows[0]['bookings'] === 3 && (int) $rows[0]['cancelled'] === 1 && abs((float) $rows[0]['booked_value'] - 5000) < 0.001
    && abs((float) $rows[0]['collected'] - 1000) < 0.001, json_encode($rows));
$catRows = array_values(array_filter(report_bookings_by('category', $D, $D), fn($r) => (int) $r['id'] === $cat));
check('by category includes the test bookings', $catRows && (int) $catRows[0]['bookings'] >= 3);
$svcRows = array_values(array_filter(report_bookings_by('service', $D, $D), fn($r) => (int) $r['id'] === (int) $svc['id']));
check('by service includes the test bookings', $svcRows && (int) $svcRows[0]['bookings'] >= 3);
check('unknown dimension → empty', report_bookings_by('nope', $D, $D) === []);
check('presets: 7d = 7 days ending today; last month = whole month',
    report_preset_range('7d', $now) === ['2026-12-11', '2026-12-17'] && report_preset_range('last_month', $now) === ['2026-11-01', '2026-11-30']
    && report_preset_range('this_year', $now) === ['2026-01-01', '2026-12-17'] && report_preset_range('junk', $now) === ['2026-11-18', '2026-12-17']);

// ---------------------------------------------------------------------------
echo "\n== Cancel upcoming bookings (safety quick action) ==\n";
$res = admin_cancel_upcoming_bookings('provider', $P, 0, 'Your companion is no longer available.');
check('provider: the remaining 2 upcoming bookings cancelled', count($res['cancelled']) === 2 && !$res['failed']
    && $db->getValue('SELECT status FROM bookings WHERE id = ?', [$B3]) === 'cancelled' && $db->getValue('SELECT status FROM bookings WHERE id = ?', [$B1]) === 'cancelled');
check('customer told with the neutral reason', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND type = 'booking_cancelled' AND message LIKE '%no longer available%'", [$C]));
check('unknown target → nothing', admin_cancel_upcoming_bookings('admin', 1, 0, 'x') === ['cancelled' => [], 'failed' => []]);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
