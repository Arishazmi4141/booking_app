<?php
/**
 * Phase 3 database tests (command line only).
 * Run:  C:\xampp\php\php.exe tests/database-test.php
 * Everything runs inside one transaction that is ROLLED BACK at the end — no test data is left behind.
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
    $condition ? $passed++ : $failed++;
    echo ($condition ? '  PASS  ' : '  FAIL  ') . $label . "\n";
}

/** Run SQL directly; returns true on success, or the SQLSTATE/driver error message on failure. */
function try_sql($sql, $params = [])
{
    global $db;
    try {
        $db->conn->prepare($sql)->execute($params);
        return true;
    } catch (PDOException $e) {
        return $e->getMessage();
    }
}
function fails_with($result, $needle)
{
    return $result !== true && stripos($result, $needle) !== false;
}

$pdo = $db->conn;

echo "\n== Structure ==\n";
$expected = ['admin_activity_log', 'admins', 'booking_status_history', 'bookings', 'categories', 'company_locations',
    'contact_messages', 'customer_addresses', 'customers', 'login_attempts', 'notifications', 'pages', 'password_resets',
    'payments', 'provider_availability', 'provider_photos', 'provider_services', 'provider_time_off', 'providers',
    'role_permissions', 'roles', 'safety_reports', 'services', 'settings'];
$tables = array_column($db->getAllData(
    "SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME", [DB_NAME]), 't');
sort($tables);
sort($expected);
check('all 24 tables exist', $tables === $expected);
check('all tables are InnoDB + utf8mb4_unicode_ci', 0 === $db->getProductCount(
    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND (ENGINE <> 'InnoDB' OR TABLE_COLLATION <> 'utf8mb4_unicode_ci')", [DB_NAME]));
check('26 foreign keys', 26 === $db->getProductCount(
    "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ?", [DB_NAME]));
check('every foreign-key column is indexed', 0 === $db->getProductCount(
    "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE k
     WHERE k.TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL
       AND NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS s
                       WHERE s.TABLE_SCHEMA = k.TABLE_SCHEMA AND s.TABLE_NAME = k.TABLE_NAME
                         AND s.COLUMN_NAME = k.COLUMN_NAME AND s.SEQ_IN_INDEX = 1)", [DB_NAME]));
check('app connection uses strict SQL mode', str_contains((string) $db->getValue('SELECT @@session.sql_mode'), 'STRICT_ALL_TABLES'));

echo "\n== Seed data ==\n";
check('3 roles, Super Admin is_super', $db->getProductCount('SELECT COUNT(*) FROM roles') === 3
    && $db->getValue('SELECT is_super FROM roles WHERE id = 1') == 1);
check('15 role permissions', $db->getProductCount('SELECT COUNT(*) FROM role_permissions') === 15);
$admin = $db->getData('SELECT * FROM admins WHERE id = 1');
// The seeded admin starts with Admin@12345 + forced change. Once the owner has changed it, the old password must not work.
check('default super admin exists (Super Admin role)', $admin && $admin['role_id'] == 1);
check($admin && $admin['must_change_password'] == 1 ? 'seed admin still on the seed password, forced to change it'
        : 'seed admin password was changed — Admin@12345 no longer works',
    $admin && ($admin['must_change_password'] == 1 ? password_verify('Admin@12345', $admin['password_hash']) : !password_verify('Admin@12345', $admin['password_hash'])));
check('categories: male, female, transgender', array_column($db->getAllData('SELECT slug FROM categories ORDER BY sort_order'), 'slug') === ['male', 'female', 'transgender']);
check('6 services', $db->getProductCount('SELECT COUNT(*) FROM services') === 6);
check('22 settings', $db->getProductCount('SELECT COUNT(*) FROM settings') === 22);
check('setting() reads ₹ correctly', setting('currency_symbol') === '₹');
check('money() formats whole amounts', money(1500) === '₹1,500');
check('money() formats decimals', money(1499.5) === '₹1,499.50');
check('5 CMS pages', array_column($db->getAllData('SELECT slug FROM pages ORDER BY sort_order'), 'slug') === ['about', 'terms', 'privacy', 'safety', 'faq']);
// Read seed.sql itself (the live database may already hold real providers/customers/bookings).
check('no sample providers/customers/bookings in seed.sql', !preg_match('/INSERT\s+(IGNORE\s+)?INTO\s+`?(providers|customers|bookings)\b/i',
    (string) file_get_contents(ADMIN_PATH . '/database/seed.sql')));

// Row count before the test transaction (real data may exist) — must be the same after the rollback.
const DB_TEST_ROWS = "SELECT (SELECT COUNT(*) FROM providers) + (SELECT COUNT(*) FROM customers) + (SELECT COUNT(*) FROM bookings)
    + (SELECT COUNT(*) FROM company_locations) + (SELECT COUNT(*) FROM notifications) + (SELECT COUNT(*) FROM payments)";
$rowsBefore = (int) $db->getProductCount(DB_TEST_ROWS);
// ---------------------------------------------------------------------------
$pdo->beginTransaction();
// ---------------------------------------------------------------------------

echo "\n== Strict mode & basic constraints ==\n";
check('too-long text is rejected (not truncated)', fails_with(try_sql(
    "INSERT INTO categories (name, slug) VALUES (?, 'x-long')", [str_repeat('A', 61)]), 'too long'));
check('invalid ENUM value rejected', fails_with(try_sql(
    "INSERT INTO categories (name, slug, status) VALUES ('X', 'x-enum', 'deleted')"), 'truncated'));
check('duplicate category slug rejected', fails_with(try_sql(
    "INSERT INTO categories (name, slug) VALUES ('Male 2', 'male')"), 'Duplicate'));
check('service duration < 15 min rejected', fails_with(try_sql(
    "INSERT INTO services (name, slug, default_duration_min) VALUES ('Bad', 'bad-svc', 5)"), 'chk_services_duration'));
check('negative service price rejected', fails_with(try_sql(
    "INSERT INTO services (name, slug, default_price) VALUES ('Bad', 'bad-price', -1)"), 'chk_services_price'));

echo "\n== Provider safety rules (database level) ==\n";
$cat = $db->getValue("SELECT id FROM categories WHERE slug = 'female'");
check('pending provider can be created', true === try_sql(
    "INSERT INTO providers (category_id, display_name, slug, date_of_birth) VALUES (?, 'Test Provider', 'test-provider', '1995-05-10')", [$cat]));
$pid = (int) $pdo->lastInsertId();
check('approve WITHOUT id verification → rejected', fails_with(try_sql(
    "UPDATE providers SET status = 'approved' WHERE id = ?", [$pid]), 'chk_providers_approved_needs_checks'));
check('mark id_verified WITHOUT document → rejected', fails_with(try_sql(
    "UPDATE providers SET id_verified = 1 WHERE id = ?", [$pid]), 'chk_providers_verified_needs_document'));
check('verify with document → ok', true === try_sql(
    "UPDATE providers SET id_verified = 1, id_document_type = 'passport', id_document_file = 'private/documents/x.pdf', id_verified_by = 1, id_verified_at = NOW() WHERE id = ?", [$pid]));
check('approve WITHOUT consent → rejected', fails_with(try_sql(
    "UPDATE providers SET status = 'approved' WHERE id = ?", [$pid]), 'chk_providers_approved_needs_checks'));
check('approve with verification + consent → ok', true === try_sql(
    "UPDATE providers SET consent_signed_at = NOW(), status = 'approved', is_active = 1, approved_by = 1, approved_at = NOW() WHERE id = ?", [$pid]));
check('deleting a category in use is blocked (FK RESTRICT)', fails_with(try_sql(
    "DELETE FROM categories WHERE id = ?", [$cat]), 'foreign key'));

echo "\n== Provider services / availability ==\n";
$sid = (int) $db->getValue("SELECT id FROM services WHERE slug = 'dinner-companion'");
check('provider service added', true === try_sql(
    "INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 3200, 120)", [$pid, $sid]));
$psid = (int) $pdo->lastInsertId();
check('same service twice for one provider rejected', fails_with(try_sql(
    "INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 1000, 60)", [$pid, $sid]), 'Duplicate'));
check('availability day 7 rejected', fails_with(try_sql(
    "INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, 7, '10:00', '18:00')", [$pid]), 'chk_provider_availability_day'));
check('availability end before start rejected', fails_with(try_sql(
    "INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, 1, '18:00', '10:00')", [$pid]), 'chk_provider_availability_range'));
check('valid availability added', true === try_sql(
    "INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, 1, '10:00', '18:00')", [$pid]));
check('time-off with only start_time rejected', fails_with(try_sql(
    "INSERT INTO provider_time_off (provider_id, off_date, start_time) VALUES (?, '2027-01-04', '10:00')", [$pid]), 'chk_provider_time_off_range'));
check('full-day time-off added', true === try_sql(
    "INSERT INTO provider_time_off (provider_id, off_date) VALUES (?, '2027-01-04')", [$pid]));

echo "\n== Customers & locations ==\n";
check('customer created', true === try_sql(
    "INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at)
     VALUES ('Test Customer', 'test.customer@example.com', '+919876543210', 'x', '1990-01-01', NOW(), NOW())"));
$cid = (int) $pdo->lastInsertId();
check('duplicate customer email rejected', fails_with(try_sql(
    "INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at)
     VALUES ('Other', 'test.customer@example.com', '1', 'x', '1990-01-01', NOW(), NOW())"), 'Duplicate'));
check('customer without age confirmation rejected', fails_with(try_sql(
    "INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, terms_accepted_at)
     VALUES ('NoAge', 'noage@example.com', '1', 'x', '1990-01-01', NOW())"), 'age_confirmed_at'));
check('latitude 91 rejected', fails_with(try_sql(
    "INSERT INTO company_locations (name, address_line, city, latitude, longitude) VALUES ('Bad', 'x', 'y', 91, 10)"), 'chk_company_locations_lat'));
check('company location added', true === try_sql(
    "INSERT INTO company_locations (name, address_line, city, latitude, longitude, is_default) VALUES ('Main Branch', 'MG Road', 'Bengaluru', 12.9756, 77.6050, 1)"));
$lid = (int) $pdo->lastInsertId();

echo "\n== Bookings & double-booking guard ==\n";
$book = function ($code, $start, $end, $type = 'company', $location = null) use ($cid, $pid, $sid, $lid) {
    return try_sql(
        "INSERT INTO bookings (booking_code, customer_id, provider_id, service_id, service_name, duration_min, start_at, end_at,
                               location_type, company_location_id, address_text, price, total_amount)
         VALUES (?, ?, ?, ?, 'Dinner Companion', 120, ?, ?, ?, ?, 'MG Road, Bengaluru', 3200, 3200)",
        [$code, $cid, $pid, $sid, $start, $end, $type, $type === 'company' ? ($location ?? $lid) : null]);
};
check('booking A created (pending)', true === $book('BKTEST-0001', '2027-01-11 19:00:00', '2027-01-11 21:00:00'));
$bidA = (int) $pdo->lastInsertId();
check('slot_lock = 1 for pending booking (computed)', $db->getValue('SELECT slot_lock FROM bookings WHERE id = ?', [$bidA]) == 1);
check('duplicate booking code rejected', fails_with($book('BKTEST-0001', '2027-01-12 19:00:00', '2027-01-12 21:00:00'), 'uq_bookings_code'));
check('SAME provider + SAME start time while active → rejected', fails_with(
    $book('BKTEST-0002', '2027-01-11 19:00:00', '2027-01-11 20:00:00'), 'uq_bookings_provider_slot'));
// MariaDB silently ignores writes to a generated column — the value must stay computed from status.
try_sql('UPDATE bookings SET slot_lock = NULL WHERE id = ?', [$bidA]);
check('slot_lock cannot be changed by hand (stays 1 while pending)', $db->getValue('SELECT slot_lock FROM bookings WHERE id = ?', [$bidA]) == 1);
check('end before start rejected', fails_with($book('BKTEST-0003', '2027-01-13 21:00:00', '2027-01-13 19:00:00'), 'chk_bookings_time'));
check('company booking without location rejected', fails_with(try_sql(
    "INSERT INTO bookings (booking_code, customer_id, provider_id, service_id, service_name, duration_min, start_at, end_at, location_type, address_text, price, total_amount)
     VALUES ('BKTEST-0004', ?, ?, ?, 'X', 60, '2027-01-14 10:00', '2027-01-14 11:00', 'company', 'x', 1, 1)", [$cid, $pid, $sid]), 'chk_bookings_location'));
check('customer-location booking without company location → ok', true === $book('BKTEST-0005', '2027-01-15 10:00:00', '2027-01-15 12:00:00', 'customer'));
check('confirmed booking still locks the slot', true === try_sql("UPDATE bookings SET status = 'confirmed' WHERE id = ?", [$bidA])
    && fails_with($book('BKTEST-0006', '2027-01-11 19:00:00', '2027-01-11 21:00:00'), 'uq_bookings_provider_slot'));
check('cancel booking A → slot_lock becomes NULL', true === try_sql(
    "UPDATE bookings SET status = 'cancelled', cancelled_by = 'customer', cancelled_at = NOW() WHERE id = ?", [$bidA])
    && $db->getValue('SELECT slot_lock FROM bookings WHERE id = ?', [$bidA]) === null);
check('cancelled slot can be booked again', true === $book('BKTEST-0007', '2027-01-11 19:00:00', '2027-01-11 21:00:00'));
$bidB = (int) $pdo->lastInsertId();
check('two cancelled bookings at same slot allowed (history kept)', true === try_sql(
    "UPDATE bookings SET status = 'cancelled' WHERE id = ?", [$bidB]) && true === $book('BKTEST-0008', '2027-01-11 19:00:00', '2027-01-11 21:00:00'));
check('company location used by a booking cannot be deleted', fails_with(try_sql(
    'DELETE FROM company_locations WHERE id = ?', [$lid]), 'foreign key'));
check('provider with bookings cannot be deleted', fails_with(try_sql(
    'DELETE FROM providers WHERE id = ?', [$pid]), 'foreign key'));
check('customer with bookings cannot be deleted', fails_with(try_sql(
    'DELETE FROM customers WHERE id = ?', [$cid]), 'foreign key'));

echo "\n== History, payments, notifications, reports ==\n";
check('status history row added', true === try_sql(
    "INSERT INTO booking_status_history (booking_id, action, from_status, to_status, changed_by_type, changed_by_id) VALUES (?, 'cancelled', 'confirmed', 'cancelled', 'customer', ?)", [$bidA, $cid]));
check('payment amount 0 rejected', fails_with(try_sql(
    "INSERT INTO payments (booking_id, amount, method, paid_at) VALUES (?, 0, 'cash', NOW())", [$bidA]), 'chk_payments_amount'));
check('payment recorded', true === try_sql(
    "INSERT INTO payments (booking_id, amount, method, paid_at, recorded_by) VALUES (?, 3200, 'upi', NOW(), 1)", [$bidA]));
check('booking with payments cannot be deleted', fails_with(try_sql('DELETE FROM bookings WHERE id = ?', [$bidA]), 'foreign key'));
check('notification for all admins (recipient_id NULL)', true === try_sql(
    "INSERT INTO notifications (recipient_type, type, title) VALUES ('admin', 'booking_new', 'New booking')"));
check('safety report with invalid reason rejected', fails_with(try_sql(
    "INSERT INTO safety_reports (customer_id, provider_id, reason, details) VALUES (?, ?, 'spam', 'x')", [$cid, $pid]), 'truncated'));
check('safety report saved', true === try_sql(
    "INSERT INTO safety_reports (customer_id, provider_id, reason, details) VALUES (?, ?, 'underage_suspicion', 'Test')", [$cid, $pid]));

echo "\n== Visibility rule ==\n";
$visibleSql = "SELECT COUNT(*) FROM providers WHERE id = ? AND status = 'approved' AND is_active = 1 AND id_verified = 1
               AND date_of_birth <= CURDATE() - INTERVAL 18 YEAR";
check('approved + active + verified + adult provider is visible', $db->getProductCount($visibleSql, [$pid]) === 1);
try_sql('UPDATE providers SET is_active = 0 WHERE id = ?', [$pid]);
check('deactivated provider is hidden', $db->getProductCount($visibleSql, [$pid]) === 0);
try_sql("UPDATE providers SET is_active = 1, date_of_birth = CURDATE() - INTERVAL 18 YEAR + INTERVAL 1 DAY WHERE id = ?", [$pid]);
check('provider who turns 18 tomorrow is hidden', $db->getProductCount($visibleSql, [$pid]) === 0);

echo "\n== Cascades ==\n";
check('customer address cascades on customer delete (address-only customer)', true === try_sql(
    "INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at)
     VALUES ('Temp', 'temp@example.com', '1234567', 'x', '1990-01-01', NOW(), NOW())"));
$tmpCid = (int) $pdo->lastInsertId();
try_sql("INSERT INTO customer_addresses (customer_id, address_line, city) VALUES (?, 'x', 'y')", [$tmpCid]);
try_sql('DELETE FROM customers WHERE id = ?', [$tmpCid]);
check('…address deleted with customer', $db->getProductCount('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ?', [$tmpCid]) === 0);

// ---------------------------------------------------------------------------
$pdo->rollBack();
// ---------------------------------------------------------------------------
echo "\n== Clean-up ==\n";
check('rollback left no test data (row count unchanged)', $rowsBefore === (int) $db->getProductCount(DB_TEST_ROWS));

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
