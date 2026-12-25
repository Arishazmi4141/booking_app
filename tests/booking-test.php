<?php
/**
 * Booking engine tests — slot generation (CLAUDE.md §7.3, §12). Command line only.
 * Run:  C:\xampp\php\php.exe tests/booking-test.php
 * Part 1 tests the pure slot builder with a fixed clock. Part 2 uses the database inside one transaction that is
 * ROLLED BACK at the end. Part 3 (Phase 9) calls create_booking() / customer_cancel_booking() — they run their own
 * transactions, so it writes real rows tagged "zz-bt-" and deletes them at the end (also after a failure).
 * Concurrent requests for one slot are tested over HTTP in tests/booking-http-test.php.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../config/config.php';

$passed = 0;
$failed = 0;
function check($label, $condition, $extra = '')
{
    global $passed, $failed;
    $condition ? $passed++ : $failed++;
    echo ($condition ? '  PASS  ' : '  FAIL  ') . $label . ($condition || $extra === '' ? '' : "  [$extra]") . "\n";
}
function times(array $slots, $onlyAvailable = null)
{
    $out = [];
    foreach ($slots as $s) {
        if ($onlyAvailable === null || $s['available'] === $onlyAvailable) {
            $out[] = $s['time'];
        }
    }
    return $out;
}

// ===========================================================================
echo "\n== Part 1: slot builder (fixed clock) ==\n";
// 2027-01-11 is a Monday (weekday 1). "Now" = the day before, so lead time doesn't matter unless a test sets it.
$date = '2027-01-11';
$now = strtotime('2027-01-10 08:00:00');
$rules = ['interval' => 30, 'buffer' => 0, 'lead' => 2, 'window' => 30];
$base = ['hours' => [1 => [[600, 840]]], 'time_off' => [], 'bookings' => []];   // Monday 10:00–14:00

$s = build_slots($date, 60, $base, $rules, $now);
check('10:00–14:00, 60 min, every 30 min → 7 slots 10:00 … 13:00', times($s) === ['10:00', '10:30', '11:00', '11:30', '12:00', '12:30', '13:00'], implode(',', times($s)));
check('slot fields: label, start_at, end_at, available', $s[0]['label'] === '10:00 AM' && $s[0]['start_at'] === '2027-01-11 10:00:00'
    && $s[0]['end_at'] === '2027-01-11 11:00:00' && $s[0]['available'] === true);
check('last slot ends exactly at closing time', end($s)['end_at'] === '2027-01-11 14:00:00');
check('duration = whole window → 1 slot', times(build_slots($date, 240, $base, $rules, $now)) === ['10:00']);
check('duration longer than window → no slots', build_slots($date, 241, $base, $rules, $now) === []);
check('day without working hours → no slots', build_slots('2027-01-12', 60, $base, $rules, $now) === []);
check('duration 0 → no slots', build_slots($date, 0, $base, $rules, $now) === []);

$two = ['hours' => [1 => [[600, 720], [900, 1020]]], 'time_off' => [], 'bookings' => []];
check('two windows (10–12, 15–17) → slots from each window', times(build_slots($date, 60, $two, $rules, $now)) === ['10:00', '10:30', '11:00', '15:00', '15:30', '16:00']);
check('interval 15 → 10:00, 10:15 … 11:00', times(build_slots($date, 60, $two, ['interval' => 15] + $rules, $now)) === ['10:00', '10:15', '10:30', '10:45', '11:00', '15:00', '15:15', '15:30', '15:45', '16:00']);

echo "\n-- time off --\n";
check('whole day off → no slots', build_slots($date, 60, ['time_off' => [$date => [[0, 1440]]]] + $base, $rules, $now) === []);
$off = build_slots($date, 60, ['time_off' => [$date => [[660, 720]]]] + $base, $rules, $now);   // off 11:00–12:00
check('off 11:00–12:00 removes overlapping starts, keeps touching ones (10:00, 12:00)', times($off) === ['10:00', '12:00', '12:30', '13:00'], implode(',', times($off)));
check('time off on another date has no effect', count(build_slots($date, 60, ['time_off' => ['2027-01-12' => [[0, 1440]]]] + $base, $rules, $now)) === 7);

echo "\n-- minimum notice (lead time) --\n";
$lead = build_slots($date, 60, $base, $rules, strtotime('2027-01-11 09:30:00'));   // now 09:30 + 2 h = 11:30
check('now 09:30 + 2 h notice → first slot 11:30 (exact boundary allowed)', times($lead) === ['11:30', '12:00', '12:30', '13:00'], implode(',', times($lead)));
check('lead 0, now 10:15 → slots from 10:30 (6)', times(build_slots($date, 60, $base, ['lead' => 0] + $rules, strtotime('2027-01-11 10:15:00'))) === ['10:30', '11:00', '11:30', '12:00', '12:30', '13:00']);
check('date in the past (relative to now) → nothing', build_slots($date, 60, $base, $rules, strtotime('2027-01-12 08:00:00')) === []);

echo "\n-- bookings & buffer --\n";
$booked = ['bookings' => [[strtotime('2027-01-11 11:00'), strtotime('2027-01-11 12:00')]]] + $base;
$b0 = build_slots($date, 60, $booked, $rules, $now);
check('buffer 0: slots touching a booking stay available (10:00, 12:00)', times($b0, true) === ['10:00', '12:00', '12:30', '13:00'], implode(',', times($b0, true)));
check('buffer 0: overlapping slots are unavailable (10:30, 11:00, 11:30)', times($b0, false) === ['10:30', '11:00', '11:30']);
check('unavailable slots are still returned (so the UI can show them disabled)', count($b0) === 7);
$oneMin = ['bookings' => [[strtotime('2027-01-11 10:59'), strtotime('2027-01-11 11:59')]]] + $base;
check('1-minute overlap → the 10:00 slot is rejected', !build_slots($date, 60, $oneMin, $rules, $now)[0]['available']);
$b15 = build_slots($date, 60, $booked, ['buffer' => 15] + $rules, $now);
check('buffer 15: 10:00 (ends 11:00) and 12:00 (starts 12:00) also blocked', times($b15, false) === ['10:00', '10:30', '11:00', '11:30', '12:00'], implode(',', times($b15, false)));
check('buffer 15: 12:30 is free again (booking end 12:00 + 15 min ≤ 12:30)', times($b15, true) === ['12:30', '13:00']);
$prev = ['bookings' => [[strtotime('2027-01-10 23:00'), strtotime('2027-01-11 10:20')]]] + $base;
check('booking that started the day before still blocks the morning', times(build_slots($date, 60, $prev, $rules, $now), false) === ['10:00']);

// ===========================================================================
echo "\n== Part 2: database (transaction, rolled back) ==\n";
$pdo = $db->conn;
$pdo->beginTransaction();

$cat = (int) $db->getValue("SELECT id FROM categories WHERE slug = 'female'");
$svc = $db->getAllData("SELECT id, name FROM services WHERE status = 'active' ORDER BY id LIMIT 2");
$pid = (int) $db->insertData(
    "INSERT INTO providers (category_id, display_name, slug, date_of_birth, city, status, is_active, id_verified,
        id_document_type, id_document_last4, id_document_file, id_verified_at, consent_signed_at, approved_at)
     VALUES (?, 'Slot Test', 'slot-test-zz', '1995-05-10', 'Mumbai', 'approved', 1, 1, 'passport', '1234', 'private/documents/x.webp', NOW(), NOW(), NOW())",
    [$cat]
);
$other = (int) $db->insertData(
    "INSERT INTO providers (category_id, display_name, slug, date_of_birth, status, is_active, id_verified,
        id_document_type, id_document_last4, id_document_file, id_verified_at, consent_signed_at, approved_at)
     VALUES (?, 'Other Test', 'other-test-zz', '1990-01-01', 'approved', 1, 1, 'passport', '9999', 'private/documents/y.webp', NOW(), NOW(), NOW())",
    [$cat]
);
check('test providers created', $pid > 0 && $other > 0);
for ($d = 0; $d <= 6; $d++) {
    $db->insertData("INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, ?, '10:00', '18:00')", [$pid, $d]);
    $db->insertData("INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, ?, '10:00', '18:00')", [$other, $d]);
}
$db->insertData("INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time, status) VALUES (?, 1, '19:00', '22:00', 'inactive')", [$pid]);
$db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 2500, 60)', [$pid, $svc[0]['id']]);
$db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 4000, 120)', [$pid, $svc[1]['id']]);
$cid = (int) $db->insertData(
    "INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at)
     VALUES ('Slot Customer', 'slot-customer@example.com', '9876543210', 'x', '1990-01-01', NOW(), NOW())"
);

$r = ['interval' => 30, 'buffer' => 15, 'lead' => 2, 'window' => 30];
$day = date('Y-m-d', strtotime('+3 days'));
$slots = provider_slots($pid, 60, $day, null, $r);
check('10:00–18:00, 60 min → 15 slots, all free', count($slots) === 15 && times($slots, false) === [], count($slots));
$wd = (int) date('w', strtotime($day));
check('inactive working hours are ignored', !in_array('19:00', times($slots), true));

$bid = (int) $db->insertData(
    "INSERT INTO bookings (booking_code, customer_id, provider_id, service_id, service_name, duration_min, start_at, end_at,
        location_type, address_text, price, total_amount, status)
     VALUES ('BKTEST-0001', ?, ?, ?, 'Test', 60, ?, ?, 'customer', 'Test address', 2500, 2500, 'pending')",
    [$cid, $pid, $svc[0]['id'], "$day 12:00:00", "$day 13:00:00"]
);
check('test booking created', $bid > 0);
$slots = provider_slots($pid, 60, $day, null, $r);
check('pending booking 12:00–13:00 (+15 min buffer) blocks 11:00 … 13:00', times($slots, false) === ['11:00', '11:30', '12:00', '12:30', '13:00'], implode(',', times($slots, false)));
check('another provider is not affected', times(provider_slots($other, 60, $day, null, $r), false) === []);
$db->updateData("UPDATE bookings SET status = 'confirmed' WHERE id = ?", [$bid]);
check('confirmed booking blocks too', count(times(provider_slots($pid, 60, $day, null, $r), false)) === 5);
$db->updateData("UPDATE bookings SET status = 'cancelled' WHERE id = ?", [$bid]);
check('cancelled booking frees the slots', times(provider_slots($pid, 60, $day, null, $r), false) === []);
$db->updateData("UPDATE bookings SET status = 'no_show' WHERE id = ?", [$bid]);
check('no-show booking does not block', times(provider_slots($pid, 60, $day, null, $r), false) === []);
$db->updateData("UPDATE bookings SET status = 'pending' WHERE id = ?", [$bid]);

$db->insertData("INSERT INTO provider_time_off (provider_id, off_date, start_time, end_time) VALUES (?, ?, '15:00', '16:00')", [$pid, $day]);
$slots = provider_slots($pid, 60, $day, null, $r);
check('time off 15:00–16:00 removes 14:30, 15:00, 15:30', !array_intersect(['14:30', '15:00', '15:30'], times($slots)) && in_array('16:00', times($slots), true));
$day2 = date('Y-m-d', strtotime('+4 days'));
$db->insertData('INSERT INTO provider_time_off (provider_id, off_date) VALUES (?, ?)', [$pid, $day2]);
check('whole day off → no slots', provider_slots($pid, 60, $day2, null, $r) === []);

$free = provider_free_days($pid, 60, null, null, $r);
check('free-day map covers the whole window (30 days)', count($free) === 30 && array_key_first($free) === date('Y-m-d'));
check('free-day map: day off = 0, booked day = 15 − 5 − 3 = 7', $free[$day2] === 0 && $free[$day] === 7, $free[$day] . '/' . $free[$day2]);
check('free-day map limited to 14 days on request', count(provider_free_days($pid, 60, 14, null, $r)) === 14);
$next = provider_next_free_date($pid, 60, null, $r);
check('next free date = first day with a free slot', $next !== null && $next === array_key_first(array_filter($free)));

echo "\n-- booking window & bad input --\n";
check('today + window (day 31) is outside the window', provider_slots($pid, 60, date('Y-m-d', strtotime('+30 days')), null, $r) === []);
check('last day of the window (day 30) is bookable', count(provider_slots($pid, 60, date('Y-m-d', strtotime('+29 days')), null, $r)) > 0);
check('yesterday → no slots', provider_slots($pid, 60, date('Y-m-d', strtotime('-1 day')), null, $r) === []);
check('impossible date 2027-02-30 → no slots', provider_slots($pid, 60, '2027-02-30', null, $r) === []);
check('malformed date → no slots', provider_slots($pid, 60, "$day' OR 1=1", null, $r) === []);
check('booking_date_allowed accepts today', booking_date_allowed(date('Y-m-d'), $r));

echo "\n-- visibility --\n";
check('find_visible_provider → row with category', (find_visible_provider($pid)['category_slug'] ?? '') === 'female');
check('find_visible_provider_by_slug works', (int) (find_visible_provider_by_slug('slot-test-zz')['id'] ?? 0) === $pid);
check('find_visible_provider_by_slug rejects odd slugs', find_visible_provider_by_slug("x' OR 1=1 -- ") === null && find_visible_provider_by_slug(['a']) === null);
$db->updateData('UPDATE providers SET is_active = 0 WHERE id = ?', [$pid]);
check('inactive provider → hidden, no slots, no free days', find_visible_provider($pid) === null
    && provider_slots($pid, 60, $day, null, $r) === [] && provider_free_days($pid, 60, null, null, $r) === []);
$db->updateData("UPDATE providers SET is_active = 1, status = 'suspended' WHERE id = ?", [$pid]);
check('suspended provider → no slots', provider_slots($pid, 60, $day, null, $r) === []);
$db->updateData("UPDATE providers SET status = 'approved', date_of_birth = CURDATE() - INTERVAL 18 YEAR + INTERVAL 1 DAY WHERE id = ?", [$pid]);
check('provider under 18 → no slots', provider_slots($pid, 60, $day, null, $r) === []);
$db->updateData("UPDATE providers SET date_of_birth = '1995-05-10' WHERE id = ?", [$pid]);

echo "\n-- services --\n";
$active = provider_active_services($pid);
check('provider_active_services: 2 services, cheapest first', count($active) === 2 && (float) $active[0]['price'] === 2500.0);
$db->updateData("UPDATE services SET status = 'inactive' WHERE id = ?", [$svc[1]['id']]);
check('inactive master service is not bookable', count(provider_active_services($pid)) === 1);
$db->updateData("UPDATE provider_services SET status = 'inactive' WHERE provider_id = ? AND service_id = ?", [$pid, $svc[0]['id']]);
check('inactive provider service is not bookable', provider_active_services($pid) === []);

// ---------------------------------------------------------------------------
$pdo->rollBack();
// ---------------------------------------------------------------------------
echo "\n== Clean-up ==\n";
check('rollback left no test data', 0 === (int) $db->getValue(
    "SELECT (SELECT COUNT(*) FROM providers WHERE slug IN ('slot-test-zz', 'other-test-zz'))
          + (SELECT COUNT(*) FROM customers WHERE email = 'slot-customer@example.com')
          + (SELECT COUNT(*) FROM bookings WHERE booking_code = 'BKTEST-0001')"));
check('services restored by rollback', 0 === (int) $db->getValue("SELECT COUNT(*) FROM services WHERE status = 'inactive'"));

// ===========================================================================
echo "\n== Part 3: create & cancel bookings (real rows, removed at the end) ==\n";
// create_booking() opens its own transaction, so this part writes real rows tagged "zz-bt-" and deletes them after.
$origAuto = setting('auto_confirm_bookings', '0');
function bt_cleanup()
{
    global $db, $origAuto;
    $db->executeStatement("UPDATE settings SET setting_value = ? WHERE setting_key = 'auto_confirm_bookings'", [$origAuto]);
    $cids = array_column($db->getAllData("SELECT id FROM customers WHERE email LIKE 'zz-bt-%'") ?: [], 'id');
    foreach ($cids as $cid) {
        foreach ($db->getAllData('SELECT id FROM bookings WHERE customer_id = ?', [$cid]) ?: [] as $b) {
            $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND link = ?", ['booking-view.php?id=' . $b['id']]);
        }
        $db->executeStatement('DELETE FROM bookings WHERE customer_id = ?', [$cid]);
        $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ?", [$cid]);
        $db->executeStatement('DELETE FROM customers WHERE id = ?', [$cid]);
    }
    $db->executeStatement("DELETE FROM providers WHERE slug LIKE 'zz-bt-%'");
    $db->executeStatement("DELETE FROM company_locations WHERE name LIKE 'ZZ BT %'");
}
register_shutdown_function('bt_cleanup');
bt_cleanup();   // leftovers from an interrupted earlier run

function bt_provider($key, $start = '00:00', $end = '23:59')
{
    global $db, $cat;
    $id = (int) $db->insertData(
        "INSERT INTO providers (category_id, display_name, slug, date_of_birth, status, is_active, id_verified, id_document_type, id_document_last4,
            id_document_file, id_verified_at, consent_signed_at, approved_at)
         VALUES (?, ?, ?, '1994-04-04', 'approved', 1, 1, 'passport', '1111', 'private/documents/bt.webp', NOW(), NOW(), NOW())",
        [$cat, "ZZ BT $key", "zz-bt-$key"]
    );
    for ($d = 0; $d <= 6; $d++) {
        $db->insertData('INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, ?, ?, ?)', [$id, $d, $start, $end]);
    }
    return $id;
}
function bt_customer($key, $dob = '1990-01-01', $status = 'active')
{
    global $db;
    return (int) $db->insertData(
        "INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, status, age_confirmed_at, terms_accepted_at)
         VALUES (?, ?, '9876543210', 'x', ?, ?, NOW(), NOW())",
        ["ZZ BT $key", "zz-bt-$key@example.test", $dob, $status]
    );
}
function last_booking($cid)
{
    global $db;
    return $db->getData('SELECT * FROM bookings WHERE customer_id = ? ORDER BY id DESC LIMIT 1', [$cid]) ?: null;
}

$P = bt_provider('p');
$P2 = bt_provider('p2', '10:00', '18:00');
$P3 = bt_provider('p3');
$db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 2000, 60), (?, ?, 4500, 120)', [$P, $svc[0]['id'], $P, $svc[1]['id']]);
$db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 1500, 60)', [$P2, $svc[0]['id']]);
$db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 1500, 60)', [$P3, $svc[0]['id']]);
$L = (int) $db->insertData("INSERT INTO company_locations (name, address_line, city, state, postal_code, latitude, longitude, status) VALUES ('ZZ BT Lounge', '1 Test Road', 'Mumbai', 'Maharashtra', '400001', 19.0760000, 72.8777000, 'active')");
$L2 = (int) $db->insertData("INSERT INTO company_locations (name, address_line, city, status) VALUES ('ZZ BT Closed', '2 Test Road', 'Mumbai', 'inactive')");
$C1 = bt_customer('c1');
$C2 = bt_customer('c2');
$C3 = bt_customer('minor', date('Y-m-d', strtotime('-17 years')));
$C4 = bt_customer('blocked', '1990-01-01', 'blocked');
$C5 = bt_customer('c5');
$A1 = (int) $db->insertData("INSERT INTO customer_addresses (customer_id, label, address_line, landmark, city, postal_code, latitude, longitude, instructions, is_default)
    VALUES (?, 'Home', '12 Sea View Apartments', 'Near the park', 'Mumbai', '400050', 19.06, 72.83, 'Gate 2', 1)", [$C1]);
$A2 = (int) $db->insertData("INSERT INTO customer_addresses (customer_id, label, address_line, city, is_default) VALUES (?, 'Home', '99 Other Street', 'Pune', 1)", [$C2]);
check('part 3 test data created', $P && $P2 && $P3 && $L && $C1 && $C2 && $A1 && $A2);

$D = date('Y-m-d', strtotime('+3 days'));
$base = ['provider_id' => $P, 'service_id' => $svc[0]['id'], 'date' => $D, 'time' => '10:00', 'location_type' => 'company', 'company_location_id' => $L, 'consent' => '1'];

echo "\n-- input checks --\n";
$r = create_booking($C1, ['consent' => ''] + $base);
check('no consent → refused (step review)', !$r['ok'] && $r['step'] === 'review');
check('time not HH:MM → step time', create_booking($C1, ['time' => '10am'] + $base)['step'] === 'time');
check('bad location type → step location', create_booking($C1, ['location_type' => 'moon'] + $base)['step'] === 'location');
check('company booking without a branch → step location', create_booking($C1, ['company_location_id' => ''] + $base)['step'] === 'location');
check('note over 500 characters → refused', !create_booking($C1, ['customer_note' => str_repeat('x', 501)] + $base)['ok']);
check('date beyond the window → step date', create_booking($C1, ['date' => date('Y-m-d', strtotime('+60 days'))] + $base)['step'] === 'date');
check('date in the past → step date', create_booking($C1, ['date' => date('Y-m-d', strtotime('-1 day'))] + $base)['step'] === 'date');
check('time off the slot grid (10:15) → step time', create_booking($C1, ['time' => '10:15'] + $base)['step'] === 'time');
check('time outside working hours (P2, 19:00) → step time', create_booking($C1, ['provider_id' => $P2, 'time' => '19:00'] + $base)['step'] === 'time');
check("another provider's service (P2 has no service 2) → step service", create_booking($C1, ['provider_id' => $P2, 'service_id' => $svc[1]['id']] + $base)['step'] === 'service');
$db->updateData("UPDATE providers SET status = 'suspended' WHERE id = ?", [$P3]);
check('suspended provider → refused', create_booking($C1, ['provider_id' => $P3] + $base)['step'] === 'service');
check('customer under 18 → refused (403)', create_booking($C3, $base)['status'] === 403);
check('blocked customer → refused (403)', create_booking($C4, $base)['status'] === 403);
check('inactive branch → step location', create_booking($C1, ['company_location_id' => $L2] + $base)['step'] === 'location');
check("another customer's saved address → step location (no IDOR)", create_booking($C1, ['location_type' => 'customer', 'address_id' => $A2] + $base)['step'] === 'location');
$r = create_booking($C1, ['location_type' => 'customer', 'address_id' => '', 'address_line' => 'x', 'city' => ''] + $base);
check('new address incomplete → field errors (address_line, city)', !$r['ok'] && isset($r['fields']['address_line'], $r['fields']['city']));
check('nothing was saved by the refused attempts', !$db->getValue('SELECT COUNT(*) FROM bookings WHERE provider_id IN (?, ?, ?)', [$P, $P2, $P3]));

echo "\n-- successful bookings --\n";
$r = create_booking($C1, ['customer_note' => '<b>Hi</b> please call'] + $base);
$b1 = last_booking($C1);
check('company-branch booking created', $r['ok'] && $b1 && (int) $b1['id'] === $r['booking']['id']);
check('booking code format BKyymmdd-XXXX', (bool) preg_match('/^BK\d{6}-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}$/', $b1['booking_code']));
check('status pending (auto-confirm off), payment unpaid', $b1['status'] === 'pending' && $b1['payment_status'] === 'unpaid' && $b1['confirmed_at'] === null);
check('time + snapshot: 10:00–11:00, service name, price, total, currency', $b1['start_at'] === "$D 10:00:00" && $b1['end_at'] === "$D 11:00:00"
    && $b1['service_name'] === $svc[0]['name'] && (float) $b1['price'] === 2000.0 && (float) $b1['total_amount'] === 2000.0 && $b1['currency'] === 'INR');
check('branch snapshot: id, address text, coordinates', (int) $b1['company_location_id'] === $L && str_contains($b1['address_text'], 'ZZ BT Lounge') && (float) $b1['latitude'] === 19.076);
check('note stored as typed (escaped on output)', $b1['customer_note'] === '<b>Hi</b> please call');
$h = $db->getAllData('SELECT * FROM booking_status_history WHERE booking_id = ?', [$b1['id']]);
check('status history: one "created → pending" row by the customer', count($h) === 1 && $h[0]['action'] === 'created' && $h[0]['to_status'] === 'pending' && $h[0]['changed_by_type'] === 'customer' && (int) $h[0]['changed_by_id'] === $C1);
check('admin + customer notified', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'admin' AND type = 'booking_new' AND link = ?", ['booking-view.php?id=' . $b1['id']])
    && (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND link = ?", [$C1, 'booking-details.php?code=' . $b1['booking_code']]));

echo "\n-- double booking --\n";
$r = create_booking($C2, $base);
check('same provider + same time by another customer → 409 "just taken"', !$r['ok'] && $r['status'] === 409 && $r['step'] === 'time');
check('11:00 is inside the 15-min buffer → 409', create_booking($C2, ['time' => '11:00'] + $base)['status'] === 409);
check('9:30 (ends 10:30, overlaps) → 409', create_booking($C2, ['time' => '09:30'] + $base)['status'] === 409);
$r = create_booking($C2, ['time' => '11:30', 'location_type' => 'customer', 'address_id' => $A2] + $base);
$b2 = last_booking($C2);
check('11:30 (after end + buffer) → booked, saved address snapshot', $r['ok'] && (int) $b2['customer_address_id'] === $A2 && $b2['address_text'] === '99 Other Street, Pune' && $b2['location_type'] === 'customer');
check('customer already busy 10:00–11:00 → booking another provider at 10:30 refused', create_booking($C1, ['provider_id' => $P2, 'time' => '10:30'] + $base)['status'] === 409);
check('…but the same customer can book P2 at 12:00', create_booking($C1, ['provider_id' => $P2, 'time' => '12:00'] + $base)['ok']);
$dup = $db->insertData(
    "INSERT INTO bookings (booking_code, customer_id, provider_id, service_id, service_name, duration_min, start_at, end_at, location_type, address_text, price, total_amount, status)
     VALUES ('BKZZDUP-0001', ?, ?, ?, 'x', 60, ?, ?, 'customer', 'x', 1, 1, 'pending')", [$C5, $P, $svc[0]['id'], "$D 10:00:00", "$D 11:00:00"]);
check('database last-line guard: second active booking at the same start is rejected (unique key)', $dup === false && str_contains($db->getError(), 'uq_bookings_provider_slot'));

echo "\n-- addresses --\n";
$r = create_booking($C1, ['time' => '14:00', 'location_type' => 'customer', 'address_id' => $A1] + $base);
$b = last_booking($C1);
check('own saved address → id + full snapshot incl. directions', $r['ok'] && (int) $b['customer_address_id'] === $A1
    && $b['address_text'] === '12 Sea View Apartments, Near the park, Mumbai, 400050' && $b['address_instructions'] === 'Gate 2');
$new = ['location_type' => 'customer', 'address_id' => '', 'label' => 'Hotel', 'address_line' => '7 Marine Lines', 'landmark' => '', 'city' => 'Mumbai', 'state' => 'MH',
    'postal_code' => '400002', 'latitude' => '18.9440000', 'longitude' => '72.8230000', 'instructions' => 'Room 12'];
$r = create_booking($C5, ['time' => '16:00', 'save_address' => '1'] + $new + $base);
$b = last_booking($C5);
$saved = $db->getData('SELECT * FROM customer_addresses WHERE customer_id = ?', [$C5]);
check('new address + "save" → address saved (first = default) and linked', $r['ok'] && $saved && (int) $saved['is_default'] === 1 && (int) $b['customer_address_id'] === (int) $saved['id'] && (float) $b['latitude'] === 18.944);
$r = create_booking($C5, ['time' => '18:00', 'address_line' => '8 Marine Lines'] + $new + $base);
$b = last_booking($C5);
check('new address without "save" → not saved, booking keeps the snapshot', $r['ok'] && $b['customer_address_id'] === null && str_starts_with($b['address_text'], '8 Marine Lines')
    && (int) $db->getValue('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ?', [$C5]) === 1);

echo "\n-- settings & limits --\n";
// (auto-confirm is tested in tests/booking-http-test.php: setting() caches values for the whole CLI run)
$C6 = bt_customer('c6');
$made = 0;
foreach (['00:00', '01:30', '03:00', '04:30', '06:00'] as $t) {
    $made += create_booking($C6, ['date' => date('Y-m-d', strtotime('+4 days')), 'time' => $t] + $base)['ok'] ? 1 : 0;
}
$r = create_booking($C6, ['date' => date('Y-m-d', strtotime('+4 days')), 'time' => '08:00'] + $base);
check('max ' . MAX_OPEN_BOOKINGS . ' pending bookings per customer, the next is refused', $made === MAX_OPEN_BOOKINGS && !$r['ok'] && str_contains($r['message'], 'waiting for confirmation'));

echo "\n-- cancel --\n";
check('another customer cannot cancel it (404, unchanged)', customer_cancel_booking($C2, $b1['id'])['status'] === 404 && last_booking($C1)['status'] !== 'cancelled'
    && $db->getValue('SELECT status FROM bookings WHERE id = ?', [$b1['id']]) === 'pending');
$r = customer_cancel_booking($C1, $b1['id'], 'Change of plans');
$c = $db->getData('SELECT * FROM bookings WHERE id = ?', [$b1['id']]);
check('owner cancels → cancelled by customer, time + reason stored', $r['ok'] && $c['status'] === 'cancelled' && $c['cancelled_by'] === 'customer' && $c['cancelled_at'] !== null && $c['cancel_reason'] === 'Change of plans');
check('history row "cancelled" (pending → cancelled)', (bool) $db->getValue("SELECT id FROM booking_status_history WHERE booking_id = ? AND action = 'cancelled' AND from_status = 'pending' AND to_status = 'cancelled'", [$b1['id']]));
check('admin notified of the cancellation', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'admin' AND type = 'booking_cancelled' AND link = ?", ['booking-view.php?id=' . $b1['id']]));
check('cancelled booking frees the slot (10:00 bookable again)', create_booking($C2, $base)['ok']);
check('cancelling twice → refused', !customer_cancel_booking($C1, $b1['id'])['ok']);
$soon = (int) $db->insertData(
    "INSERT INTO bookings (booking_code, customer_id, provider_id, service_id, service_name, duration_min, start_at, end_at, location_type, address_text, price, total_amount, status)
     VALUES ('BKZZSOON-001', ?, ?, ?, 'x', 60, ?, ?, 'customer', 'x', 1, 1, 'confirmed')",
    [$C5, $P2, $svc[0]['id'], date('Y-m-d H:i:00', strtotime('+4 hours')), date('Y-m-d H:i:00', strtotime('+5 hours'))]);
$r = customer_cancel_booking($C5, $soon);
check('inside the cancellation cut-off (starts in 4 h, cut-off 6 h) → refused', !$r['ok'] && str_contains($r['message'], 'hours before the start'));
check('booking_cancel_check: completed → no', booking_cancel_check(['status' => 'completed', 'start_at' => date('Y-m-d H:i:s', strtotime('+3 days'))])[0] === false);
check('booking_cancel_check: exactly at the cut-off → still allowed', booking_cancel_check(['status' => 'pending', 'start_at' => '2027-01-11 16:00:00'], strtotime('2027-01-11 10:00:00'))[0] === true
    && booking_cancel_check(['status' => 'pending', 'start_at' => '2027-01-11 16:00:00'], strtotime('2027-01-11 10:00:01'))[0] === false);
check('find_customer_booking is scoped to the owner', find_customer_booking($C1, $b1['booking_code']) !== null && find_customer_booking($C2, $b1['booking_code']) === null
    && find_customer_booking($C1, "x' OR 1=1") === null);

bt_cleanup();
check('part 3 clean-up left nothing', 0 === (int) $db->getValue("SELECT (SELECT COUNT(*) FROM customers WHERE email LIKE 'zz-bt-%') + (SELECT COUNT(*) FROM providers WHERE slug LIKE 'zz-bt-%') + (SELECT COUNT(*) FROM company_locations WHERE name LIKE 'ZZ BT %')"));

// ===========================================================================
echo "\n== Part 4: admin actions — confirm / cancel / complete / no-show / reschedule ==\n";
$P = bt_provider('ap');
$P2 = bt_provider('ap2');
$P3 = bt_provider('ap3');
foreach ([$P, $P2, $P3] as $pid) {
    $db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 2000, 60)', [$pid, $svc[0]['id']]);
}
$L = (int) $db->insertData("INSERT INTO company_locations (name, address_line, city, status) VALUES ('ZZ BT Admin', '3 Test Road', 'Mumbai', 'active')");
$C1 = bt_customer('a1');
$C2 = bt_customer('a2');
$D = date('Y-m-d', strtotime('+3 days'));
$base = ['provider_id' => $P, 'service_id' => $svc[0]['id'], 'date' => $D, 'time' => '10:00', 'location_type' => 'company', 'company_location_id' => $L, 'consent' => '1'];
$b = create_booking($C1, $base)['booking'] ?? null;
$other = create_booking($C2, ['time' => '12:00'] + $base)['booking'] ?? null;
check('part 4 test data created', $P && $P2 && $P3 && $L && $C1 && $C2 && $b && $other);
$row = fn($id) => $db->getData('SELECT * FROM bookings WHERE id = ?', [$id]);
$hist = fn($id, $action) => $db->getData('SELECT * FROM booking_status_history WHERE booking_id = ? AND action = ? ORDER BY id DESC LIMIT 1', [$id, $action]);
$notified = fn($cid, $type) => (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND type = ?", [$cid, $type]);

echo "\n-- transitions --\n";
$fb = admin_find_booking($b['id']);
check('admin_find_booking: customer, provider and live flag', $fb && $fb['full_name'] === 'ZZ BT a1' && $fb['display_name'] === 'ZZ BT ap' && (int) $fb['provider_visible'] === 1);
check('pending: complete / no-show not allowed', !admin_booking_action_check($fb, 'complete')[0] && !admin_booking_action_check($fb, 'no_show')[0]);
check('unknown action refused', !admin_booking_action_check($fb, 'delete')[0] && !admin_update_booking_status($b['id'], 'delete', 0)['ok']);
check('missing booking → 404', admin_update_booking_status(999999999, 'confirm', 0)['status'] === 404);
$mailBefore = file_exists(LOG_PATH . '/mail.log') ? filesize(LOG_PATH . '/mail.log') : 0;
$r = admin_update_booking_status($b['id'], 'confirm', 0);
$x = $row($b['id']);
check('confirm: pending → confirmed, confirmed_at set', $r['ok'] && $x['status'] === 'confirmed' && $x['confirmed_at'] !== null);
$h = $hist($b['id'], 'confirmed');
check('confirm: history pending → confirmed by admin', $h && $h['from_status'] === 'pending' && $h['to_status'] === 'confirmed' && $h['changed_by_type'] === 'admin');
check('confirm: customer notified + message logged', $notified($C1, 'booking_confirmed')
    && str_contains((string) file_get_contents(LOG_PATH . '/mail.log', false, null, $mailBefore), 'Booking confirmed — ' . $b['booking_code']));
check('confirm twice → refused (409)', admin_update_booking_status($b['id'], 'confirm', 0)['status'] === 409);
check('complete before the start time → refused', !admin_update_booking_status($b['id'], 'complete', 0)['ok'] && $row($b['id'])['status'] === 'confirmed');

echo "\n-- reschedule --\n";
$slots = [];
foreach (admin_reschedule_slots(admin_find_booking($b['id']), $D) as $s) {
    $slots[$s['time']] = $s['available'];
}
check('slots: the booking does not block itself (10:00 free)', ($slots['10:00'] ?? null) === true);
check('slots: another booking blocks its time (12:00 taken), 15:00 free', ($slots['12:00'] ?? null) === false && ($slots['15:00'] ?? null) === true);
check('slots: date outside the window → none', admin_reschedule_slots(admin_find_booking($b['id']), date('Y-m-d', strtotime('+400 days'))) === []);
check('same time → refused', !admin_reschedule_booking($b['id'], $D, '10:00', 0)['ok']);
check("another booking's time → 409", admin_reschedule_booking($b['id'], $D, '12:00', 0)['status'] === 409);
check('off the slot grid (10:15) → 422', admin_reschedule_booking($b['id'], $D, '10:15', 0)['status'] === 422);
check('bad date / bad time → 422', admin_reschedule_booking($b['id'], 'tomorrow', '10:00', 0)['status'] === 422 && admin_reschedule_booking($b['id'], $D, '25:00', 0)['status'] === 422);
check('outside the booking window → 422', admin_reschedule_booking($b['id'], date('Y-m-d', strtotime('+400 days')), '10:00', 0)['status'] === 422);
check('past date → 422', admin_reschedule_booking($b['id'], date('Y-m-d', strtotime('-1 day')), '10:00', 0)['status'] === 422);
// The customer is busy elsewhere at 17:00 (booking with another provider).
$busy = create_booking($C1, ['provider_id' => $P2, 'time' => '17:00'] + $base);
check("customer's other booking at the new time → 409", $busy['ok'] && admin_reschedule_booking($b['id'], $D, '17:00', 0)['status'] === 409);
$r = admin_reschedule_booking($b['id'], $D, '15:00', 0, 'Provider asked to move it');
$x = $row($b['id']);
check('reschedule to 15:00 → moved, duration kept, status unchanged', $r['ok'] && $x['start_at'] === "$D 15:00:00" && $x['end_at'] === "$D 16:00:00" && $x['status'] === 'confirmed');
$h = $hist($b['id'], 'rescheduled');
check('reschedule: history row with old + new time and note', $h && $h['from_status'] === 'confirmed' && $h['to_status'] === 'confirmed'
    && str_contains($h['note'], 'From ') && str_contains($h['note'], '3:00 PM') && str_contains($h['note'], 'Provider asked'));
check('reschedule: customer notified', $notified($C1, 'booking_rescheduled'));
check('the old time (10:00) is free for others again', create_booking($C2, ['time' => '10:00'] + $base)['ok']);
$db->updateData("UPDATE providers SET status = 'suspended' WHERE id = ?", [$P]);
check('provider suspended → reschedule refused', !admin_reschedule_booking($b['id'], $D, '18:00', 0)['ok'] && $row($b['id'])['start_at'] === "$D 15:00:00");
check('provider suspended → confirm refused', admin_update_booking_status($other['id'], 'confirm', 0)['status'] === 409 && $row($other['id'])['status'] === 'pending');
$db->updateData("UPDATE providers SET status = 'approved' WHERE id = ?", [$P]);
$db->updateData("UPDATE customers SET status = 'blocked' WHERE id = ?", [$C2]);
check('customer blocked → confirm refused', !admin_update_booking_status($other['id'], 'confirm', 0)['ok']);
$db->updateData("UPDATE customers SET status = 'active' WHERE id = ?", [$C2]);

echo "\n-- cancel --\n";
check('cancel without a reason → 422', admin_update_booking_status($other['id'], 'cancel', 0, ' ')['status'] === 422 && $row($other['id'])['status'] === 'pending');
$r = admin_update_booking_status($other['id'], 'cancel', 0, 'Provider unavailable');
$x = $row($other['id']);
check('cancel: cancelled by admin with reason + time', $r['ok'] && $x['status'] === 'cancelled' && $x['cancelled_by'] === 'admin' && $x['cancel_reason'] === 'Provider unavailable' && $x['cancelled_at'] !== null);
check('cancel: history + customer notified', ($hist($other['id'], 'cancelled')['changed_by_type'] ?? '') === 'admin' && $notified($C2, 'booking_cancelled'));
check('cancel: the slot is free again (12:00)', create_booking($C2, ['time' => '12:00'] + $base)['ok']);
check('cancel again → refused', !admin_update_booking_status($other['id'], 'cancel', 0, 'again')['ok']);

echo "\n-- completed / no-show (after the start) --\n";
$past = function ($status, $hoursAgo) use ($db, $C1, $P3, $svc) {
    return (int) $db->insertData(
        "INSERT INTO bookings (booking_code, customer_id, provider_id, service_id, service_name, duration_min, start_at, end_at, location_type, address_text, price, total_amount, status)
         VALUES (?, ?, ?, ?, 'x', 60, ?, ?, 'customer', 'x', 1, 1, ?)",
        ['BKZZPAST-' . random_code(4), $C1, $P3, $svc[0]['id'], date('Y-m-d H:i:00', strtotime("-$hoursAgo hours")), date('Y-m-d H:i:00', strtotime('-' . ($hoursAgo - 1) . ' hours')), $status]);
};
$done = $past('confirmed', 3);
$r = admin_update_booking_status($done, 'complete', 0);
check('complete after the start → completed, completed_at set', $r['ok'] && $row($done)['status'] === 'completed' && $row($done)['completed_at'] !== null);
check('completed → no further changes (cancel / no-show / reschedule refused)', !admin_update_booking_status($done, 'cancel', 0, 'x x x')['ok']
    && !admin_update_booking_status($done, 'no_show', 0)['ok'] && !admin_reschedule_booking($done, $D, '09:00', 0)['ok']);
$ns = $past('confirmed', 5);
check('no-show after the start → no_show + customer told', admin_update_booking_status($ns, 'no_show', 0)['ok'] && $row($ns)['status'] === 'no_show' && $notified($C1, 'booking_no_show'));
$pend = $past('pending', 7);
check('pending in the past → must be confirmed before completing', !admin_update_booking_status($pend, 'complete', 0)['ok']
    && admin_update_booking_status($pend, 'confirm', 0)['ok'] && admin_update_booking_status($pend, 'complete', 0)['ok']);

bt_cleanup();
check('part 4 clean-up left nothing', 0 === (int) $db->getValue("SELECT (SELECT COUNT(*) FROM customers WHERE email LIKE 'zz-bt-%') + (SELECT COUNT(*) FROM providers WHERE slug LIKE 'zz-bt-%') + (SELECT COUNT(*) FROM company_locations WHERE name LIKE 'ZZ BT %')"));

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
