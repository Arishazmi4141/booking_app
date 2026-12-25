<?php
/**
 * Phase 11 admin HTTP tests (command line only). Needs Apache on :8080.
 * Run:  C:\xampp\php\php.exe tests/admin-modules-http-test.php
 *
 * Covers payments (booking page + ledger, record / refund / void, CSV, two admins paying the full balance at the same
 * moment → exactly one payment), dashboard charts, reports.php (ranges, every CSV section, CSV-injection safety),
 * safety-reports.php (list order, review, quick suspend + cancel bookings, quick block), CMS pages (create, sanitise,
 * draft, core page rules, delete), homepage.php and messages.php, plus permissions, CSRF and XSS escaping.
 * Creates data tagged "zz-am-…" and removes it at the end (also after a failure); real settings, the FAQ page and
 * notifications that were unread before the run are restored.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
require_once __DIR__ . '/../config/config.php';
require_once ADMIN_PATH . '/functions/admin.php';
require_once ADMIN_PATH . '/functions/reports.php';

const BASE = 'http://localhost:8080' . BASE_URL . '/' . ADMIN_DIR . '/';
const SITE = BASE_URL . '/';
const PASS = 'TestPass123';
require_once __DIR__ . '/lib/http-client.php';
$logMark = log_mark();

$tag = 'zz-am-' . strtolower(random_code(5, 'abcdefghjkmnpqrstuvwxyz'));
$unreadBefore = array_map('intval', array_column($db->getAllData("SELECT id FROM notifications WHERE recipient_type = 'admin' AND is_read = 0") ?: [], 'id'));
$settingsBefore = $db->getAllData("SELECT setting_key, setting_value FROM settings WHERE setting_group = 'homepage'") ?: [];
$faqBefore = $db->getData("SELECT * FROM pages WHERE slug = 'faq'");

function cleanup()
{
    global $db, $tag, $unreadBefore, $settingsBefore, $faqBefore;
    foreach ($db->getAllData('SELECT id FROM customers WHERE email LIKE ?', ["$tag%"]) ?: [] as $c) {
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
    $db->executeStatement('DELETE FROM company_locations WHERE name = ?', ["ZZ AM $tag"]);
    $db->executeStatement('DELETE FROM pages WHERE slug LIKE ?', ["$tag%"]);
    foreach ($db->getAllData('SELECT id FROM contact_messages WHERE email LIKE ?', ["$tag%"]) ?: [] as $m) {
        $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND link = ?", ['messages.php?id=' . $m['id']]);
        $db->executeStatement('DELETE FROM contact_messages WHERE id = ?', [$m['id']]);
    }
    foreach ($settingsBefore as $s) {
        $db->executeStatement('UPDATE settings SET setting_value = ? WHERE setting_key = ?', [$s['setting_value'], $s['setting_key']]);
    }
    if ($faqBefore) {
        $db->executeStatement('UPDATE pages SET title = ?, content = ?, meta_description = ?, status = ?, show_in_footer = ?, sort_order = ?, updated_at = ? WHERE id = ?',
            [$faqBefore['title'], $faqBefore['content'], $faqBefore['meta_description'], $faqBefore['status'], $faqBefore['show_in_footer'], $faqBefore['sort_order'], $faqBefore['updated_at'], $faqBefore['id']]);
    }
    if ($unreadBefore) {
        $in = implode(',', array_fill(0, count($unreadBefore), '?'));
        $db->executeStatement("UPDATE notifications SET is_read = 0, read_at = NULL WHERE id IN ($in)", $unreadBefore);
    }
}
register_shutdown_function('cleanup');

function make_admin($key, $roleId)
{
    global $db, $tag;
    $email = "$tag-$key@example.test";
    $db->insertData("INSERT INTO admins (role_id, name, email, password_hash, status, must_change_password) VALUES (?, ?, ?, ?, 'active', 0)",
        [$roleId, "ZZ AM $key", $email, password_hash(PASS, PASSWORD_DEFAULT)]);
    $b = new Browser();
    $b->login($email, PASS);
    return $b;
}
function make_customer($key, $name)
{
    global $db, $tag;
    $email = "$tag-$key@example.test";
    $db->insertData("INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at) VALUES (?, ?, '9876500000', 'x', '1990-01-01', NOW(), NOW())",
        [$name, $email]);
    return (int) $db->getValue('SELECT id FROM customers WHERE email = ?', [$email]);
}
function book($cid, $time)
{
    global $P, $svc, $L, $D;
    $r = create_booking($cid, ['provider_id' => $P, 'service_id' => $svc['id'], 'date' => $D, 'time' => $time, 'location_type' => 'company', 'company_location_id' => $L, 'consent' => '1']);
    return $r['ok'] ? $r['booking'] : null;
}
function pay_status($id)
{
    global $db;
    return $db->getValue('SELECT payment_status FROM bookings WHERE id = ?', [$id]);
}
function is_csv($r)
{
    return $r['status'] === 200 && (bool) preg_match('#^Content-Type:\s*text/csv#mi', $r['headers']) && str_starts_with($r['body'], "\xEF\xBB\xBF");
}

// ---------------------------------------------------------------------------
echo "\n== Test data ==\n";
$cat = (int) $db->getValue("SELECT id FROM categories WHERE slug = 'female'");
$svc = $db->getData("SELECT id, name FROM services WHERE status = 'active' ORDER BY sort_order, id LIMIT 1");
$P = (int) $db->insertData(
    "INSERT INTO providers (category_id, display_name, slug, phone, date_of_birth, status, is_active, is_featured, id_verified, id_document_type, id_document_last4,
        id_document_file, consent_signed_at, approved_at) VALUES (?, ?, ?, '9123456780', '1991-01-01', 'approved', 1, 1, 1, 'passport', '4321', 'private/documents/am.webp', NOW(), NOW())",
    [$cat, 'ZZ AM Provider', "$tag-p"]);
for ($d = 0; $d <= 6; $d++) {
    $db->insertData("INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, ?, '00:00', '23:59')", [$P, $d]);
}
$db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, 2500, 60)', [$P, $svc['id']]);
$L = (int) $db->insertData("INSERT INTO company_locations (name, address_line, city, status) VALUES (?, '9 Test Road', 'Mumbai', 'active')", ["ZZ AM $tag"]);
$C1 = make_customer('c1', '=HYPERLINK("http://evil.example") <b>Bold</b>');
$C2 = make_customer('c2', 'ZZ AM Second');
$D = date('Y-m-d', strtotime('+3 days'));
$b1 = book($C1, '10:00');
$b2 = book($C1, '12:00');
$b3 = book($C2, '15:00');
$superRole = (int) $db->getValue('SELECT id FROM roles WHERE is_super = 1 ORDER BY id LIMIT 1');
$managerRole = (int) $db->getValue("SELECT id FROM roles WHERE name = 'Manager'");
$staffRole = (int) $db->getValue("SELECT id FROM roles WHERE name = 'Booking Staff'");
$sa = make_admin('super', $superRole);
$sb = make_admin('super2', $superRole);
$mg = make_admin('manager', $managerRole);
$st = make_admin('staff', $staffRole);
check('test data created', $P && $L && $C1 && $C2 && $b1 && $b2 && $b3 && $managerRole && $staffRole);

// ---------------------------------------------------------------------------
echo "\n== Access ==\n";
$pagesToCheck = ['payments.php', 'reports.php', 'safety-reports.php', 'pages.php', 'page-edit.php', 'homepage.php', 'messages.php'];
$g = new Browser();
foreach ($pagesToCheck as $page) {
    check("guest: $page → admin login", redirects_to($g->get($page), 'index.php'));
}
foreach ($pagesToCheck as $page) {
    check("Booking Staff: $page → 403", $st->get($page)['status'] === 403);
}
foreach ($pagesToCheck as $page) {
    check("Manager: $page → 200", $mg->get($page)['status'] === 200);
}
$sv = $st->get('booking-view.php?id=' . $b1['id'])['body'];
check('Booking Staff sees payments read-only on the booking (no record form)', str_contains($sv, 'Balance due') && !str_contains($sv, 'name="action" value="record_payment"'));
$st->post('booking-view.php?id=' . $b1['id'], ['action' => 'record_payment', 'amount' => '100', 'method' => 'cash', 'paid_at' => date('Y-m-d\TH:i')]);
check('Booking Staff: POST record_payment → refused, nothing stored', !(int) $db->getValue('SELECT COUNT(*) FROM payments WHERE booking_id = ?', [$b1['id']]));
$side = $st->get('dashboard.php')['body'];
check('sidebar hides Payments / Reports / Safety / Pages for Booking Staff', !str_contains($side, 'payments.php') && !str_contains($side, 'reports.php')
    && !str_contains($side, 'safety-reports.php') && !str_contains($side, 'pages.php'));

// ---------------------------------------------------------------------------
echo "\n== Payments on the booking page ==\n";
$view = 'booking-view.php?id=' . $b1['id'];
$r = $sa->get($view);
check('record form shown with the balance as default amount', str_contains($r['body'], 'value="record_payment"') && str_contains($r['body'], 'value="2500.00"'));
$r = $sa->request('POST', $view, ['action' => 'record_payment', 'amount' => '1000', 'method' => 'upi', 'paid_at' => date('Y-m-d\TH:i')]);
check('POST without CSRF token → 403, nothing stored', $r['status'] === 403 && !(int) $db->getValue('SELECT COUNT(*) FROM payments WHERE booking_id = ?', [$b1['id']]));
$r = $sa->post($view, ['action' => 'record_payment', 'amount' => '1000', 'method' => 'upi', 'transaction_ref' => '<script>alert(1)</script>', 'paid_at' => date('Y-m-d\TH:i'), 'notes' => 'first'], $view);
check('record ₹1,000 → redirect to #payments, partially paid', redirects_to($r, '#payments') && pay_status($b1['id']) === 'partially_paid');
$page = $sa->follow()['body'];
check('success message + payment listed, reference escaped', str_contains($page, 'Payment recorded') && str_contains($page, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($page, '<script>alert(1)'));
check('activity logged (payment.payment)', (bool) $db->getValue("SELECT id FROM admin_activity_log WHERE action = 'payment.payment' AND entity_id = (SELECT MAX(id) FROM payments WHERE booking_id = ?)", [$b1['id']]));
$r = $sa->post($view, ['action' => 'record_payment', 'amount' => '5000', 'method' => 'upi', 'paid_at' => date('Y-m-d\TH:i')], $view);
check('over the balance → error message, nothing stored', str_contains($sa->follow()['body'], 'more than the balance due') && (int) $db->getValue('SELECT COUNT(*) FROM payments WHERE booking_id = ?', [$b1['id']]) === 1);
$r = $sa->post($view, ['action' => 'record_refund', 'amount' => '200', 'method' => 'cash', 'paid_at' => date('Y-m-d\TH:i')], $view);
check('refund ₹200 → still partially paid, refund row', pay_status($b1['id']) === 'partially_paid'
    && (bool) $db->getValue("SELECT id FROM payments WHERE booking_id = ? AND status = 'refunded' AND amount = 200", [$b1['id']]));
$refundId = (int) $db->getValue("SELECT id FROM payments WHERE booking_id = ? AND status = 'refunded'", [$b1['id']]);
$sa->post($view, ['action' => 'void_payment', 'payment_id' => $refundId, 'reason' => 'Refund was not sent'], $view);
check('void the refund from the booking page → failed + reason', $db->getValue('SELECT status FROM payments WHERE id = ?', [$refundId]) === 'failed'
    && str_contains((string) $db->getValue('SELECT notes FROM payments WHERE id = ?', [$refundId]), 'Refund was not sent'));

echo "\n== Two admins pay the full balance at the same moment ==\n";
$v2 = 'booking-view.php?id=' . $b2['id'];
$sa->get($v2);
$sb->get($v2);
$h1 = $sa->post_handle($v2, ['action' => 'record_payment', 'amount' => '2500', 'method' => 'cash', 'paid_at' => date('Y-m-d\TH:i')]);
$h2 = $sb->post_handle($v2, ['action' => 'record_payment', 'amount' => '2500', 'method' => 'upi', 'paid_at' => date('Y-m-d\TH:i')]);
$mh = curl_multi_init();
curl_multi_add_handle($mh, $h1);
curl_multi_add_handle($mh, $h2);
do {
    curl_multi_exec($mh, $running);
    curl_multi_select($mh, 0.05);
} while ($running);
curl_multi_close($mh);
check('exactly one payment stored, booking paid (never ₹5,000)', (int) $db->getValue("SELECT COUNT(*) FROM payments WHERE booking_id = ? AND status = 'paid'", [$b2['id']]) === 1
    && (float) $db->getValue("SELECT SUM(amount) FROM payments WHERE booking_id = ? AND status = 'paid'", [$b2['id']]) === 2500.0 && pay_status($b2['id']) === 'paid');

// ---------------------------------------------------------------------------
echo "\n== Payments ledger ==\n";
$r = $mg->get('payments.php?q=' . rawurlencode($b1['booking_code']));
check('ledger: search by booking code, voided entry shown as Voided', $r['status'] === 200 && str_contains($r['body'], $b1['booking_code']) && str_contains($r['body'], 'Voided'));
check('ledger: customer name escaped', str_contains($r['body'], '&lt;b&gt;Bold&lt;/b&gt;') && !str_contains($r['body'], '<b>Bold</b>'));
$r = $mg->get('payments.php?status=failed&q=' . rawurlencode($b2['booking_code']));
check('ledger: type tab filters (booking 2 has no voided rows)', str_contains($r['body'], 'No entries match'));
$mg->get('payments.php');
$r = $mg->post('payments.php', ['action' => 'record_payment', 'booking_code' => 'BK000000-ZZZZ', 'amount' => '10', 'method' => 'cash', 'paid_at' => date('Y-m-d\TH:i')]);
check('record by unknown code → back to the form with an error', redirects_to($r, 'record=1') && str_contains($mg->follow()['body'], 'No booking with code'));
$mg->get('payments.php');
$r = $mg->post('payments.php', ['action' => 'record_payment', 'booking_code' => strtolower($b3['booking_code']), 'amount' => '2500', 'method' => 'card', 'paid_at' => date('Y-m-d\TH:i')]);
check('record by code (lower case accepted) → paid', pay_status($b3['id']) === 'paid');
$p3 = (int) $db->getValue("SELECT id FROM payments WHERE booking_id = ? AND status = 'paid'", [$b3['id']]);
$mg->get('payments.php');
$mg->post('payments.php', ['action' => 'void_payment', 'payment_id' => $p3, 'reason' => 'Card declined']);
check('void from the ledger → unpaid again', pay_status($b3['id']) === 'unpaid' && $db->getValue('SELECT status FROM payments WHERE id = ?', [$p3]) === 'failed');
$r = $mg->get('payments.php?export=csv&q=' . rawurlencode($b1['booking_code']));
check('CSV export: text/csv with BOM and header row', is_csv($r) && str_contains($r['body'], 'Date,Booking,Customer,Provider,Type,Method,Amount'));
check('CSV export: formula in a name is neutralised', str_contains($r['body'], "\"'=HYPERLINK(\"\"http://evil.example\"\") <b>Bold</b>\"") && !preg_match('/,=HYPERLINK/', $r['body']));
check('CSV export: signed amounts (payment +1000, voided refund counts 0)', str_contains($r['body'], 'Payment,UPI,1000.00,1000.00') && str_contains($r['body'], 'Voided,Cash,200.00,0.00'));

// ---------------------------------------------------------------------------
echo "\n== Dashboard + reports ==\n";
$dash = $sa->get('dashboard.php')['body'];
check('dashboard: two charts with data tables, Chart.js loaded', substr_count($dash, 'data-chart=') === 2 && str_contains($dash, 'chart.js/chart.min.js')
    && str_contains($dash, 'js/charts.js') && substr_count($dash, 'Data table') === 2);
$netToday = report_revenue(date('Y-m-d'), date('Y-m-d'))[date('Y-m-d')]['net'];
check('dashboard: today\'s revenue is net (payments − refunds) and matches the report', str_contains($dash, 'Today ' . money($netToday)));
$r = $mg->get('reports.php');
check('reports: default = last 30 days, charts + every section', $r['status'] === 200 && str_contains($r['body'], 'chip-active') && str_contains($r['body'], 'Last 30 days')
    && substr_count($r['body'], 'data-chart=') === 2 && str_contains($r['body'], 'By provider') && str_contains($r['body'], 'Top services'));
$r = $mg->get("reports.php?from=$D&to=" . date('Y-m-d'));
check('reports: custom range swapped when reversed, provider row shown', str_contains($r['body'], format_date(date('Y-m-d'), 'j M Y') . ' – ' . format_date($D, 'j M Y'))
    && str_contains($r['body'], 'ZZ AM Provider'));
$r = $mg->get('reports.php?from=2020-01-01&to=' . date('Y-m-d'));
check('reports: ranges over 2 years are shortened (monthly chart)', str_contains($r['body'], 'shortened') && str_contains($r['body'], 'Net revenue by month'));
$r = $mg->get('reports.php?preset=7d&from=bad');
check('reports: invalid dates fall back to the preset', $r['status'] === 200 && (bool) preg_match('#chip chip-active" href="[^"]*preset=7d"#', $r['body']));
foreach (['revenue_day', 'revenue_month', 'status', 'provider', 'category', 'service'] as $section) {
    check("reports CSV: $section", is_csv($mg->get("reports.php?from=$D&to=$D&export=$section")));
}
$csv = $mg->get("reports.php?from=$D&to=$D&export=provider")['body'];
check('reports CSV provider row: 3 bookings, booked value, collected = net paid', str_contains($csv, '"ZZ AM Provider",3,0,0,0,7500.00,3500.00'), substr($csv, 0, 300));
check('reports: unknown CSV section → 404', $mg->get('reports.php?export=nope')['status'] === 404);

// ---------------------------------------------------------------------------
echo "\n== Safety reports ==\n";
$rLow = (int) $db->insertData("INSERT INTO safety_reports (customer_id, provider_id, booking_id, reason, details) VALUES (?, ?, NULL, 'other', 'zz low priority')", [$C2, $P]);
$rRed = (int) $db->insertData("INSERT INTO safety_reports (customer_id, provider_id, booking_id, reason, details) VALUES (?, ?, ?, 'coercion_or_trafficking', ?)",
    [$C1, $P, $b1['id'], 'zz <img src=x onerror=alert(1)> she seemed scared']);
$list = $mg->get('safety-reports.php?q=zz')['body'];
check('list: red flag first, marked, details escaped', strpos($list, '#' . $rRed) < strpos($list, '#' . $rLow) && str_contains($list, 'Red flag')
    && str_contains($list, '&lt;img src=x') && !str_contains($list, '<img src=x'));
$list = $mg->get('safety-reports.php?reason=other&q=zz')['body'];
check('list: reason filter', str_contains($list, '#' . $rLow) && !str_contains($list, '#' . $rRed . '<'));
$det = $mg->get('safety-reports.php?id=' . $rRed)['body'];
check('detail: escalation box (112 / 1098), suspend form, booking link', str_contains($det, '112') && str_contains($det, '1098')
    && str_contains($det, 'value="suspend_provider"') && str_contains($det, 'booking-view.php?id=' . $b1['id']));
$self = 'safety-reports.php?id=' . $rRed;
$mg->post($self, ['action' => 'update', 'status' => 'hacked', 'admin_note' => 'x'], $self);
check('invalid status refused', $db->getValue('SELECT status FROM safety_reports WHERE id = ?', [$rRed]) === 'open');
$mg->post($self, ['action' => 'suspend_provider', 'reason' => 'Possible coercion', 'cancel_bookings' => '1'], $self);
check('quick suspend: provider suspended + inactive, hidden from the website', $db->getValue('SELECT status FROM providers WHERE id = ?', [$P]) === 'suspended'
    && !(int) $db->getValue('SELECT is_active FROM providers WHERE id = ?', [$P])
    && !$db->getValue('SELECT id FROM providers p WHERE p.id = ? AND ' . visible_providers_sql('p'), [$P]));
check('quick suspend: all 3 upcoming bookings cancelled with a neutral message', (int) $db->getValue("SELECT COUNT(*) FROM bookings WHERE provider_id = ? AND status = 'cancelled' AND cancel_reason LIKE '%no longer available%'", [$P]) === 3);
check('quick suspend: report moved to reviewing, activity logged', $db->getValue('SELECT status FROM safety_reports WHERE id = ?', [$rRed]) === 'reviewing'
    && (bool) $db->getValue("SELECT id FROM admin_activity_log WHERE action = 'provider.suspend' AND entity_id = ? AND details LIKE ?", [$P, "Safety report #$rRed%"]));
$mg->post($self, ['action' => 'update', 'status' => 'resolved', 'admin_note' => 'Police informed, case 42'], $self);
check('review saved: resolved, note, handled by + at', (bool) $db->getValue("SELECT id FROM safety_reports WHERE id = ? AND status = 'resolved' AND admin_note = 'Police informed, case 42' AND handled_by IS NOT NULL AND handled_at IS NOT NULL", [$rRed]));
check('reporter gets a neutral "reviewed" notification', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND title = 'Your safety report has been reviewed'", [$C1]));
check('resolved report leaves the "Needs action" tab', !str_contains($mg->get('safety-reports.php?q=zz')['body'], '#' . $rRed . '<'));
$self2 = 'safety-reports.php?id=' . $rLow;
$mg->post($self2, ['action' => 'block_customer', 'reason' => 'x'], $self2);
check('block needs a reason', $db->getValue('SELECT status FROM customers WHERE id = ?', [$C2]) === 'active');
$mg->post($self2, ['action' => 'block_customer', 'reason' => 'False reports'], $self2);
check('quick block: customer blocked', $db->getValue('SELECT status FROM customers WHERE id = ?', [$C2]) === 'blocked');
check('safety report not found → back to list', redirects_to($mg->get('safety-reports.php?id=999999999'), 'safety-reports.php'));

// ---------------------------------------------------------------------------
echo "\n== CMS pages ==\n";
$list = $mg->get('pages.php')['body'];
check('pages list: core pages marked, their delete button disabled', substr_count($list, '>Core<') === 5 && str_contains($list, 'Core pages cannot be deleted'));
$terms = (int) $db->getValue("SELECT id FROM pages WHERE slug = 'terms'");
$mg->get('pages.php');
$mg->post('pages.php', ['action' => 'delete', 'id' => $terms]);
check('core page delete refused', (bool) $db->getValue('SELECT id FROM pages WHERE id = ?', [$terms]));
$form = ['title' => 'ZZ Refunds <i>', 'content' => '<h2>Refunds</h2><p onclick="x()">Paid <strong>back</strong> <script>alert(1)</script><a href="javascript:alert(1)">bad</a></p><ul><li>One</li></ul><img src=x onerror=alert(1)>',
    'meta_description' => 'Refund rules', 'status' => 'published', 'show_in_footer' => '1', 'sort_order' => '50'];
$mg->post('page-edit.php', ['slug' => 'Bad Slug!'] + $form, 'page-edit.php');
check('invalid address → error, nothing saved', str_contains($mg->last['body'], 'lowercase letters') && !$db->getValue('SELECT id FROM pages WHERE title = ?', ['ZZ Refunds <i>']));
$mg->post('page-edit.php', ['slug' => 'terms'] + $form, 'page-edit.php');
check('address already used → error', str_contains($mg->last['body'], 'already uses this address'));
$mg->post('page-edit.php', ['slug' => "$tag-refunds", 'content' => '<p><br></p>'] + $form, 'page-edit.php');
check('empty text → error', str_contains($mg->last['body'], 'needs some text'));
$r = $mg->post('page-edit.php', ['slug' => "$tag-refunds"] + $form, 'page-edit.php');
$new = $db->getData('SELECT * FROM pages WHERE slug = ?', ["$tag-refunds"]);
check('page created → redirect to its editor', $new && redirects_to($r, 'page-edit.php?id=' . $new['id']));
check('content sanitised on save (no script, handlers, javascript: links or images; lists kept)', $new && !str_contains($new['content'], 'script') && !str_contains($new['content'], 'onclick')
    && !str_contains($new['content'], 'javascript:') && !str_contains($new['content'], '<img') && str_contains($new['content'], '<ul><li>One</li></ul>') && str_contains($new['content'], '<strong>back</strong>'));
$pub = $g->get(SITE . "page.php?slug=$tag-refunds");
check('published page visible on the website, title escaped, in the footer', $pub['status'] === 200 && str_contains($pub['body'], 'ZZ Refunds &lt;i&gt;')
    && str_contains($pub['body'], "page.php?slug=$tag-refunds"));
$edit = 'page-edit.php?id=' . $new['id'];
$mg->post($edit, ['status' => 'draft', 'slug' => 'changed'] + $form, $edit);
check('draft: hidden from the website (404), address cannot change', $g->get(SITE . "page.php?slug=$tag-refunds")['status'] === 404
    && $db->getValue('SELECT slug FROM pages WHERE id = ?', [$new['id']]) === "$tag-refunds");
$faqId = (int) $faqBefore['id'];
$faqEdit = 'page-edit.php?id=' . $faqId;
$r = $mg->get($faqEdit);
check('FAQ editor: Quill loaded with textarea fallback + FAQ hint', str_contains($r['body'], 'quill/quill.js') && str_contains($r['body'], 'data-rich-editor') && str_contains($r['body'], 'Heading 3'));
$mg->post($faqEdit, ['title' => $faqBefore['title'], 'content' => $faqBefore['content'], 'meta_description' => (string) $faqBefore['meta_description'],
    'status' => 'draft', 'show_in_footer' => '1', 'sort_order' => (string) $faqBefore['sort_order']], $faqEdit);
check('core page cannot be unpublished', $db->getValue('SELECT status FROM pages WHERE id = ?', [$faqId]) === 'published');
check('homepage FAQ teaser still works after saving through the editor', count(faq_items($db->getValue('SELECT content FROM pages WHERE id = ?', [$faqId]), 4)) >= 1);
$mg->get('pages.php');
$mg->post('pages.php', ['action' => 'delete', 'id' => $new['id']]);
check('custom page deleted', !$db->getValue('SELECT id FROM pages WHERE id = ?', [$new['id']]));

// ---------------------------------------------------------------------------
echo "\n== Homepage ==\n";
$r = $mg->get('homepage.php');
check('homepage editor: current texts + featured list with the test provider (hidden: suspended)', str_contains($r['body'], 'value="' . e(setting('hero_title')) . '"')
    && str_contains($r['body'], 'ZZ AM Provider') && str_contains($r['body'], 'Hidden'));
$mg->post('homepage.php', ['hero_title' => 'ZZ hero, <b>now</b>', 'hero_subtitle' => 'ZZ sub', 'home_show_featured' => '1', 'home_featured_limit' => '99'], 'homepage.php');
check('limit over 24 → error, nothing saved', str_contains($mg->last['body'], 'from 1 to 24') && $db->getValue("SELECT setting_value FROM settings WHERE setting_key = 'hero_title'") !== 'ZZ hero, <b>now</b>');
$mg->post('homepage.php', ['hero_title' => 'ZZ hero, <b>now</b>', 'hero_subtitle' => 'ZZ sub', 'home_featured_limit' => '4'], 'homepage.php');
check('saved: title, subtitle, featured off, limit 4', $db->getValue("SELECT setting_value FROM settings WHERE setting_key = 'hero_title'") === 'ZZ hero, <b>now</b>'
    && $db->getValue("SELECT setting_value FROM settings WHERE setting_key = 'home_show_featured'") === '0'
    && $db->getValue("SELECT setting_value FROM settings WHERE setting_key = 'home_featured_limit'") === '4');
$home = $g->get(SITE)['body'];
check('home page shows the new hero escaped', str_contains($home, 'ZZ hero,') && str_contains($home, '&lt;b&gt;now&lt;/b&gt;') && str_contains($home, 'ZZ sub'));

// ---------------------------------------------------------------------------
echo "\n== Messages ==\n";
$m1 = (int) $db->insertData("INSERT INTO contact_messages (name, email, phone, subject, message, ip) VALUES (?, ?, '9000000000', 'ZZ question', ?, '127.0.0.1')",
    ['ZZ <script>x</script> Sender', "$tag-m1@example.test", "Hello\n<img src=x onerror=alert(1)>"]);
$db->insertData("INSERT INTO notifications (recipient_type, recipient_id, type, title, link) VALUES ('admin', NULL, 'contact_message', 'ZZ message', ?)", ['messages.php?id=' . $m1]);
$r = $mg->get('messages.php?q=ZZ+question');
check('unread tab lists it, escaped', str_contains($r['body'], 'ZZ question') && str_contains($r['body'], '&lt;script&gt;x&lt;/script&gt;') && !str_contains($r['body'], '<script>x</script>'));
$r = $mg->get('messages.php?id=' . $m1);
check('open: text escaped, reply link, marked read (+ its notification)', str_contains($r['body'], '&lt;img src=x') && str_contains($r['body'], 'mailto:' . "$tag-m1@example.test" . '?subject=Re')
    && (int) $db->getValue('SELECT is_read FROM contact_messages WHERE id = ?', [$m1]) === 1
    && (int) $db->getValue("SELECT is_read FROM notifications WHERE link = ?", ['messages.php?id=' . $m1]) === 1);
check('read message leaves the unread tab, stays under All', !str_contains($mg->get('messages.php?q=ZZ+question')['body'], 'ZZ question</span>')
    && str_contains($mg->get('messages.php?tab=all&q=ZZ+question')['body'], 'ZZ question'));
$mg->get('messages.php?id=' . $m1);
$mg->post('messages.php', ['action' => 'unread', 'id' => $m1]);
check('mark unread', (int) $db->getValue('SELECT is_read FROM contact_messages WHERE id = ?', [$m1]) === 0);
$r = $mg->request('POST', 'messages.php', ['action' => 'delete', 'id' => $m1]);
check('delete without CSRF → 403', $r['status'] === 403 && (bool) $db->getValue('SELECT id FROM contact_messages WHERE id = ?', [$m1]));
$mg->get('messages.php');
$mg->post('messages.php', ['action' => 'delete', 'id' => $m1]);
check('delete → message and its notification gone, logged', !$db->getValue('SELECT id FROM contact_messages WHERE id = ?', [$m1])
    && !$db->getValue('SELECT id FROM notifications WHERE link = ?', ['messages.php?id=' . $m1])
    && (bool) $db->getValue("SELECT id FROM admin_activity_log WHERE action = 'message.delete' AND entity_id = ?", [$m1]));

// ---------------------------------------------------------------------------
$phpErrors = php_errors_since($logMark);
check('no PHP warnings/notices in logs/php-error.log during the run', !$phpErrors, implode(' | ', array_slice($phpErrors, 0, 3)));
echo "\nResult: $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
