<?php
/**
 * Phase 8 public browsing HTTP tests (command line only). Needs Apache on :8080.
 * Run:  C:\xampp\php\php.exe tests/browse-http-test.php
 *
 * Covers: home, category selection, provider listing + every filter + pagination + AJAX endpoint, provider profile,
 * visibility rule (only approved + active + ID-verified + adult providers ever appear), private data never shown,
 * XSS escaping, CMS pages + HTML sanitizer, contact form, safety report form, 404 page.
 * Creates providers / customers / pages / messages tagged "zz-test-…" and removes all of them at the end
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

$tag = 'zz-test-' . strtolower(random_code(5, 'abcdefghjkmnpqrstuvwxyz'));
$origFeatured = setting('home_show_featured', '1');

function cleanup()
{
    global $db, $tag, $origFeatured;
    $db->executeStatement("UPDATE settings SET setting_value = ? WHERE setting_key = 'home_show_featured'", [$origFeatured]);
    $pids = array_column($db->getAllData('SELECT id FROM providers WHERE slug LIKE ?', ["$tag%"]) ?: [], 'id');
    $cids = array_column($db->getAllData('SELECT id FROM customers WHERE email LIKE ?', ["$tag%"]) ?: [], 'id');
    foreach ($cids as $cid) {
        foreach ($db->getAllData('SELECT id FROM safety_reports WHERE customer_id = ?', [$cid]) ?: [] as $rep) {
            $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND type = 'safety_report' AND link = ?", ['safety-reports.php?id=' . $rep['id']]);
        }
        $db->executeStatement('DELETE FROM safety_reports WHERE customer_id = ?', [$cid]);
        $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ?", [$cid]);
        $db->executeStatement('DELETE FROM bookings WHERE customer_id = ?', [$cid]);
    }
    foreach ($pids as $pid) {
        $db->executeStatement('DELETE FROM providers WHERE id = ?', [$pid]);   // photos/services/hours/time off cascade
    }
    foreach ($cids as $cid) {
        $db->executeStatement('DELETE FROM customers WHERE id = ?', [$cid]);
    }
    $db->executeStatement('DELETE FROM login_attempts WHERE identifier LIKE ?', ["$tag%"]);
    $db->executeStatement('DELETE FROM contact_messages WHERE email LIKE ?', ["$tag%"]);
    $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND type IN ('contact_message', 'safety_report') AND message LIKE ?", ['%ZZ %']);
    $db->executeStatement('DELETE FROM pages WHERE slug LIKE ?', ["$tag%"]);
}
register_shutdown_function('cleanup');

$catId = [];
foreach ($db->getAllData('SELECT id, slug FROM categories') as $c) {
    $catId[$c['slug']] = (int) $c['id'];
}
$svc = $db->getAllData("SELECT id, name FROM services WHERE status = 'active' ORDER BY sort_order, id LIMIT 2");

/** A provider (visible by default). $over overrides columns. */
function make_provider($key, $name, $cat, array $over = [])
{
    global $db, $tag, $catId;
    $row = array_merge([
        'category_id' => $catId[$cat], 'display_name' => $name, 'slug' => "$tag-$key", 'date_of_birth' => '1995-05-10',
        'email' => "$tag-$key@private.test", 'phone' => '9999911111', 'city' => 'Mumbai', 'short_bio' => "Short bio of $name",
        'bio' => "Long bio of $name", 'languages' => 'English, Hindi', 'status' => 'approved', 'is_active' => 1, 'is_featured' => 0,
        'id_verified' => 1, 'id_document_type' => 'passport', 'id_document_last4' => '4321', 'id_document_file' => 'private/documents/zz.webp',
        'consent_signed_at' => date('Y-m-d H:i:s'), 'approved_at' => date('Y-m-d H:i:s'),
    ], $over);
    $cols = implode(', ', array_keys($row));
    $marks = implode(', ', array_fill(0, count($row), '?'));
    $id = (int) $db->insertData("INSERT INTO providers ($cols) VALUES ($marks)", array_values($row));
    if (!$id) {
        exit("Could not create provider $key: " . $db->getError() . "\n");
    }
    return $id;
}
function add_service($pid, $serviceId, $price, $minutes)
{
    global $db;
    $db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, ?, ?)', [$pid, $serviceId, $price, $minutes]);
}
function all_week($pid)
{
    global $db;
    for ($d = 0; $d <= 6; $d++) {
        $db->insertData("INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, ?, '00:00', '23:59')", [$pid, $d]);
    }
}
function json_of($res)
{
    return json_decode($res['body'], true) ?: [];
}
/** Position of a needle in a haystack (PHP_INT_MAX if missing) — for order checks. */
function at_pos($haystack, $needle)
{
    $p = strpos($haystack, $needle);
    return $p === false ? PHP_INT_MAX : $p;
}

// ---------------------------------------------------------------------------
echo "\n== HTML sanitizer (clean_html) ==\n";
check('script tags removed with their content', clean_html('<p>Hi</p><script>alert(1)</script>') === '<p>Hi</p>');
check('event handler attributes removed', clean_html('<p onclick="x()">Hi</p>') === '<p>Hi</p>');
check('javascript: links lose their href', !str_contains(clean_html('<a href="javascript:alert(1)">x</a>'), 'javascript'));
check('obfuscated "java script:" link removed too', !str_contains(clean_html("<a href=\"java\tscript:alert(1)\">x</a>"), 'href'));
check('data: link removed', !str_contains(clean_html('<a href="data:text/html;base64,xx">x</a>'), 'href'));
check('https link kept with rel=noopener', clean_html('<a href="https://example.com">x</a>') === '<a href="https://example.com" rel="noopener noreferrer nofollow">x</a>');
check('relative and mailto links kept', str_contains(clean_html('<a href="page.php?slug=faq">f</a><a href="mailto:a@b.c">m</a>'), 'href="page.php?slug=faq"') && str_contains(clean_html('<a href="mailto:a@b.c">m</a>'), 'mailto:'));
check('unknown tags unwrapped, text kept', clean_html('<div><font color="red">Hello</font></div>') === 'Hello');
check('iframe / style / svg dropped', clean_html('<iframe src="x"></iframe><style>p{}</style><svg onload="x"></svg>ok') === 'ok');
check('img removed (no images in CMS text)', clean_html('<p><img src="x" onerror="alert(1)">t</p>') === '<p>t</p>');
check('editor classes kept, other classes removed', clean_html('<p class="ql-align-center">a</p><p class="evil">b</p>') === '<p class="ql-align-center">a</p><p>b</p>');
check('comments removed', clean_html('<p>a<!-- secret --></p>') === '<p>a</p>');
check('UTF-8 text survives (₹, Hindi)', clean_html('<p>₹500 नमस्ते</p>') === '<p>₹500 नमस्ते</p>');
check('empty input → empty string', clean_html('') === '' && clean_html('   ') === '');
$faq = faq_items('<h3>Q1?</h3><p>A1.</p><h3>Q2?</h3><p>A2 part one.</p><p>part two.</p><h2>Other</h2><p>x</p>');
check('faq_items: questions with answers', count($faq) === 2 && $faq[0] === ['q' => 'Q1?', 'a' => 'A1.'] && $faq[1]['a'] === 'A2 part one. part two.');
check('duration_text', duration_text(30) === '30 min' && duration_text(60) === '1 hour' && duration_text(90) === '1 h 30 min' && duration_text(120) === '2 hours');

// ---------------------------------------------------------------------------
echo "\n== Test data ==\n";
$A = make_provider('asha', 'ZZ Asha', 'female', ['is_featured' => 1, 'photo' => 'providers/zz-main.webp']);
add_service($A, $svc[0]['id'], 2000, 60);
add_service($A, $svc[1]['id'], 5000, 120);
all_week($A);
$db->insertData("INSERT INTO provider_photos (provider_id, file, sort_order) VALUES (?, 'providers/zz-gallery-1.webp', 1), (?, 'providers/zz-gallery-2.webp', 2)", [$A, $A]);
$B = make_provider('bina', 'ZZ Bina', 'female', ['city' => 'Delhi']);
add_service($B, $svc[0]['id'], 1500, 60);
all_week($B);
$X = make_provider('xss', 'ZZ Xss <b>bold</b>', 'female', ['short_bio' => '<img src=x onerror=alert(1)>', 'city' => '"><script>alert(2)</script>']);
add_service($X, $svc[0]['id'], 3000, 60);
all_week($X);
$C = make_provider('chetan', 'ZZ Chetan', 'male', ['city' => 'Pune']);          // visible, but no services yet
$N = make_provider('noav', 'ZZ Noav', 'female');                                 // services but no working hours
add_service($N, $svc[0]['id'], 2500, 60);
$hidden = [
    'pending'   => make_provider('pending', 'ZZ Hidden Pending', 'female', ['status' => 'pending', 'approved_at' => null]),
    'suspended' => make_provider('suspended', 'ZZ Hidden Suspended', 'female', ['status' => 'suspended']),
    'inactive'  => make_provider('inactive', 'ZZ Hidden Inactive', 'female', ['is_active' => 0]),
    'minor'     => make_provider('minor', 'ZZ Hidden Minor', 'female', ['date_of_birth' => date('Y-m-d', strtotime('-17 years'))]),
    'unverified' => make_provider('unverified', 'ZZ Hidden Unverified', 'female', ['status' => 'rejected', 'id_verified' => 0, 'approved_at' => null]),
];
foreach ($hidden as $hid) {
    add_service($hid, $svc[0]['id'], 1000, 60);
    all_week($hid);
}
for ($i = 1; $i <= 13; $i++) {
    make_provider(sprintf('tg%02d', $i), sprintf('ZZ Tg %02d', $i), 'transgender');
}
$offDate = date('Y-m-d', strtotime('+5 days'));
$db->insertData('INSERT INTO provider_time_off (provider_id, off_date) VALUES (?, ?)', [$B, $offDate]);
check('test providers created', $A && $B && $X && $C && $N);
$hiddenNames = ['ZZ Hidden Pending', 'ZZ Hidden Suspended', 'ZZ Hidden Inactive', 'ZZ Hidden Minor', 'ZZ Hidden Unverified'];
$noHidden = fn($html) => !array_filter($hiddenNames, fn($n) => str_contains($html, $n));

$b = new Browser();

// ---------------------------------------------------------------------------
echo "\n== Home & categories ==\n";
$home = $b->get('index.php');
check('home page 200', $home['status'] === 200);
check('home: hero title + Book now link', str_contains($home['body'], '<em>on your terms</em>') && str_contains($home['body'], 'book.php'));
check('home: featured provider shown, non-featured not', str_contains($home['body'], 'ZZ Asha') && !str_contains($home['body'], 'ZZ Bina'));
check('home: no hidden provider anywhere', $noHidden($home['body']));
$femaleCount = (int) $db->getValue('SELECT COUNT(*) FROM providers p WHERE p.category_id = ? AND ' . visible_providers_sql('p'), [$catId['female']]);
check("home: category card shows the live count ($femaleCount female)", str_contains($home['body'], provider_count_text($femaleCount)));
check('home: how-it-works anchor + safety section', str_contains($home['body'], 'id="how-it-works"') && str_contains($home['body'], 'Identity checked'));
check('home: FAQ teaser built from the FAQ page', substr_count($home['body'], '<details class="faq-item">') >= 3 && str_contains($home['body'], 'How are companions verified?'));
check('home: guest sees the create-account CTA', str_contains($home['body'], 'Create your free account'));
$db->executeStatement("UPDATE settings SET setting_value = '0' WHERE setting_key = 'home_show_featured'");
check('home: featured section can be switched off in settings', !str_contains($b->get('index.php')['body'], 'ZZ Asha'));
$db->executeStatement("UPDATE settings SET setting_value = '1' WHERE setting_key = 'home_show_featured'");
$book = $b->get('book.php');
check('book.php: one card per active category linking to the listing', $book['status'] === 200
    && substr_count($book['body'], 'class="category-card"') === count(active_categories())
    && str_contains($book['body'], 'providers.php?category=female'));

// ---------------------------------------------------------------------------
echo "\n== Listing & visibility ==\n";
$list = $b->get('providers.php?category=female&q=ZZ');
check('listing 200', $list['status'] === 200);
check('listing shows visible female providers', str_contains($list['body'], 'ZZ Asha') && str_contains($list['body'], 'ZZ Bina') && str_contains($list['body'], 'ZZ Noav'));
check('listing never shows pending / suspended / inactive / under-18 / unverified', $noHidden($list['body']));
check('category filter: no male provider in female list', !str_contains($list['body'], 'ZZ Chetan'));
check('male list shows the male provider only', str_contains($b->get('providers.php?category=male&q=ZZ')['body'], 'ZZ Chetan')
    && !str_contains($b->last['body'], 'ZZ Asha'));
check('card: from-price, service chips, Book now', str_contains($list['body'], money(2000)) && str_contains($list['body'], e($svc[0]['name']))
    && str_contains($list['body'], 'booking.php?provider=' . $A));
check('card: availability badge from real slots', (str_contains($list['body'], 'Available today') || str_contains($list['body'], 'Next: ')));
check('card: provider with services but no hours → "Fully booked for now"', str_contains($list['body'], 'Fully booked for now'));
$male = $b->get('providers.php?category=male&q=ZZ')['body'];
check('card: provider without services → no Book now, "Bookings opening soon"', str_contains($male, 'Bookings opening soon') && !str_contains($male, 'booking.php?provider=' . $C));
check('XSS: provider name / bio / city are escaped', str_contains($list['body'], 'ZZ Xss &lt;b&gt;bold&lt;/b&gt;')
    && !str_contains($list['body'], '<img src=x') && !str_contains($list['body'], '<script>alert(2)'));
check('private data never in the listing (email, phone, DOB, ID)', !str_contains($list['body'], '@private.test') && !str_contains($list['body'], '9999911111')
    && !str_contains($list['body'], '1995-05-10') && !str_contains($list['body'], '4321'));

echo "\n-- filters --\n";
$f = $b->get('providers.php?category=female&q=ZZ&service=' . $svc[1]['id'])['body'];
check('service filter: only providers offering it', str_contains($f, 'ZZ Asha') && !str_contains($f, 'ZZ Bina') && str_contains($f, money(5000)));
$f = $b->get('providers.php?category=female&q=ZZ&max=1800')['body'];
check('max price 1800 → Bina (1500) only', str_contains($f, 'ZZ Bina') && !str_contains($f, 'ZZ Asha'));
$f = $b->get('providers.php?category=female&q=ZZ&min=4000')['body'];
check('min price 4000 → Asha (5000 service) only', str_contains($f, 'ZZ Asha') && !str_contains($f, 'ZZ Bina'));
$f = $b->get('providers.php?category=female&q=ZZ&min=1800&max=1000')['body'];
check('min > max is swapped (1000–1800 → Bina)', str_contains($f, 'ZZ Bina') && !str_contains($f, 'ZZ Asha'));
$f = $b->get('providers.php?category=female&q=Delhi')['body'];
check('search by city', str_contains($f, 'ZZ Bina') && !str_contains($f, 'ZZ Asha'));
$f = $b->get("providers.php?category=female&q=ZZ&date=$offDate")['body'];
check('available-on-date: provider with that day off is excluded', str_contains($f, 'ZZ Asha') && !str_contains($f, 'ZZ Bina'));
check('available-on-date: provider without hours is excluded', !str_contains($f, 'ZZ Noav') && str_contains($f, 'Free on '));
$f = $b->get('providers.php?category=female&q=ZZ&date=' . date('Y-m-d', strtotime('+400 days')))['body'];
check('date outside the booking window is ignored', str_contains($f, 'ZZ Bina') && str_contains($f, 'ZZ Noav'));
$f = $b->get('providers.php?category=female&q=ZZ&sort=price_asc')['body'];
check('sort price low → high (Bina 1500, Asha 2000, Xss 3000)', at_pos($f, 'ZZ Bina') < at_pos($f, 'ZZ Asha') && at_pos($f, 'ZZ Asha') < at_pos($f, 'ZZ Xss'));
$f = $b->get('providers.php?category=female&q=ZZ&sort=price_desc')['body'];
check('sort price high → low', at_pos($f, 'ZZ Xss') < at_pos($f, 'ZZ Asha') && at_pos($f, 'ZZ Asha') < at_pos($f, 'ZZ Bina'));
$f = $b->get('providers.php?category=female&q=ZZ&sort=name')['body'];
check('sort by name', at_pos($f, 'ZZ Asha') < at_pos($f, 'ZZ Bina') && at_pos($f, 'ZZ Bina') < at_pos($f, 'ZZ Noav'));
$r = $b->get('providers.php?category=' . urlencode("female' OR 1=1 -- ") . '&q=' . urlencode("%' OR '1'='1") . '&service=1%20OR%201=1&sort=' . urlencode('id; DROP TABLE x') . '&min=abc&page=-5');
check('SQL injection in every filter is harmless (200, nothing leaks)', $r['status'] === 200 && $noHidden($r['body']) && str_contains($r['body'], 'No companions found'));
$f = $b->get('providers.php?category=female&q=' . urlencode('ZZ Nobody Here'))['body'];
check('no match → empty state with "Clear filters"', str_contains($f, 'No companions found') && str_contains($f, 'Clear filters'));

echo "\n-- pagination --\n";
$p1 = $b->get('providers.php?category=transgender&q=ZZ+Tg&sort=name')['body'];
check('page 1: 12 cards, link to page 2', substr_count($p1, 'class="provider-card"') === 12 && str_contains($p1, 'page=2') && !str_contains($p1, 'ZZ Tg 13'));
$p2 = $b->get('providers.php?category=transgender&q=ZZ+Tg&sort=name&page=2')['body'];
check('page 2: the 13th provider, filters kept in links', substr_count($p2, 'class="provider-card"') === 1 && str_contains($p2, 'ZZ Tg 13') && str_contains($p2, 'sort=name'));
check('filtered pages are noindex, plain category page is indexable', str_contains($p2, 'noindex') && str_contains($b->get('providers.php?category=female')['body'], 'content="index, follow"'));

echo "\n-- AJAX endpoint --\n";
$j = json_of($b->request('GET', 'ajax/get-providers.php?category=female&q=ZZ&max=1800', [], ['X-Requested-With: XMLHttpRequest']));
check('ajax: success + html + total + summary', ($j['success'] ?? false) === true && ($j['data']['total'] ?? 0) === 1 && str_contains($j['data']['html'] ?? '', 'ZZ Bina') && ($j['data']['summary'] ?? '') === '1 companion');
check('ajax: normalised query returned for the URL', ($j['data']['query'] ?? []) === ['category' => 'female', 'max' => '1800', 'q' => 'ZZ']);
$j = json_of($b->get('ajax/get-providers.php?category=transgender&q=ZZ+Tg&sort=name&page=2'));
check('ajax: pagination', str_contains($j['data']['html'] ?? '', 'ZZ Tg 13') && ($j['data']['query']['page'] ?? 0) === 2);
$raw = $b->get('ajax/get-providers.php?category=female&q=ZZ')['body'];
check('ajax: never returns hidden providers or private data', $noHidden($raw) && !str_contains($raw, 'private.test') && !str_contains($raw, '1995-05-10'));
check('ajax: XSS escaped inside the JSON html', !str_contains(json_of($b->get('ajax/get-providers.php?category=female&q=Xss'))['data']['html'] ?? '<b>', '<b>bold'));
check('ajax: POST → 405', $b->request('POST', 'ajax/get-providers.php', ['x' => 1])['status'] === 405);

// ---------------------------------------------------------------------------
echo "\n== Provider profile ==\n";
$prof = $b->get("provider.php?slug=$tag-asha");
check('profile 200', $prof['status'] === 200);
check('profile: name, verified badge, age, city, languages, bio', str_contains($prof['body'], 'ZZ Asha') && str_contains($prof['body'], 'ID verified')
    && str_contains($prof['body'], age_from_dob('1995-05-10') . ' years') && str_contains($prof['body'], 'English, Hindi') && str_contains($prof['body'], 'Long bio of ZZ Asha'));
check('profile: services with price, duration and Book now per service', str_contains($prof['body'], money(5000)) && str_contains($prof['body'], '2 hours')
    && str_contains($prof['body'], e("booking.php?provider=$A&service=" . $svc[1]['id'])));
check('profile: gallery thumbnails (main + 2)', substr_count($prof['body'], 'data-gallery-src=') === 3);
check('profile: weekly hours for all 7 days', substr_count($prof['body'], '12:00 AM – 11:59 PM') === 7);
check('profile: 14-day availability strip', substr_count($prof['body'], 'class="date-chip') === 14 && str_contains($prof['body'], e("booking.php?provider=$A&date=")));
check('profile: report link', str_contains($prof['body'], "report.php?provider=$A"));
check('profile: private data never shown (email, phone, DOB, ID)', !str_contains($prof['body'], '@private.test') && !str_contains($prof['body'], '9999911111')
    && !str_contains($prof['body'], '1995-05-10') && !str_contains($prof['body'], 'zz.webp') && !str_contains($prof['body'], '4321'));
$bina = $b->get("provider.php?slug=$tag-bina")['body'];
check("profile: day off shows as unavailable in the strip ($offDate)", (bool) preg_match('/<span class="date-chip is-off"[^>]*aria-label="' . preg_quote(date('l j F', strtotime($offDate)), '/') . '/', $bina));
$xss = $b->get("provider.php?slug=$tag-xss")['body'];
check('profile: XSS escaped', str_contains($xss, 'ZZ Xss &lt;b&gt;bold&lt;/b&gt;') && !str_contains($xss, '<img src=x') && !str_contains($xss, '<script>alert(2)'));
check('profile without services: friendly message, no Book now', str_contains($b->get("provider.php?slug=$tag-chetan")['body'], 'Services will be listed here soon'));
foreach ($hidden as $key => $hid) {
    $r = $b->get("provider.php?slug=$tag-$key");
    check("hidden provider ($key) → 404 without the name", $r['status'] === 404 && !str_contains($r['body'], 'ZZ Hidden'));
}
check('unknown / malformed slug → 404', $b->get('provider.php?slug=nobody-here')['status'] === 404 && $b->get('provider.php?slug=' . urlencode("x' OR 1=1"))['status'] === 404);

// ---------------------------------------------------------------------------
echo "\n== CMS pages ==\n";
foreach (['about', 'terms', 'privacy', 'safety', 'faq'] as $slug) {
    $r = $b->get("page.php?slug=$slug");
    check("page $slug → 200 with content", $r['status'] === 200 && str_contains($r['body'], 'cms-content'));
}
check('privacy page mentions the OpenStreetMap address search', str_contains($b->get('page.php?slug=privacy')['body'], 'OpenStreetMap'));
$db->insertData("INSERT INTO pages (slug, title, content, status) VALUES (?, 'ZZ Draft', '<p>secret draft</p>', 'draft')", ["$tag-draft"]);
check('draft page → 404', $b->get("page.php?slug=$tag-draft")['status'] === 404);
$db->insertData("INSERT INTO pages (slug, title, content, status) VALUES (?, 'ZZ <i>Evil</i>', ?, 'published')",
    ["$tag-evil", '<p onclick="steal()">Hello</p><script>alert(1)</script><a href="javascript:alert(2)">x</a><iframe src="https://evil.test"></iframe>']);
$evil = $b->get("page.php?slug=$tag-evil")['body'];
check('CMS HTML sanitised on output (no script / onclick / javascript: / iframe)', str_contains($evil, '<p>Hello</p>') && !str_contains($evil, 'alert(1)')
    && !str_contains($evil, 'onclick') && !str_contains($evil, 'javascript:') && !str_contains($evil, '<iframe'));
check('CMS title escaped', str_contains($evil, 'ZZ &lt;i&gt;Evil&lt;/i&gt;'));
check('unknown page → 404', $b->get('page.php?slug=nothing-here')['status'] === 404);

// ---------------------------------------------------------------------------
echo "\n== 404 ==\n";
$r = $b->get('no-such-page.php');
check('missing file → friendly 404 page', $r['status'] === 404 && str_contains($r['body'], 'find that page'));
check('protected folders still 403', $b->get('config/config.php')['status'] === 403);

// ---------------------------------------------------------------------------
echo "\n== Contact form ==\n";
$cb = new Browser();
check('contact page 200', $cb->get('contact.php')['status'] === 200);
$msg = ['name' => 'ZZ Contact', 'email' => "$tag-contact@example.test", 'phone' => '', 'subject' => 'Question', 'message' => 'Hello, I have a question about bookings.'];
$r = $cb->request('POST', 'contact.php', $msg);
check('POST without CSRF → 403, nothing saved', $r['status'] === 403 && !$db->getValue('SELECT id FROM contact_messages WHERE email = ?', ["$tag-contact@example.test"]));
$r = $cb->post('contact.php', ['message' => 'short'] + $msg, 'contact.php');
check('invalid message → form again with error, nothing saved', $r['status'] === 200 && str_contains($r['body'], '10–5000 characters')
    && !$db->getValue('SELECT id FROM contact_messages WHERE email = ?', ["$tag-contact@example.test"]));
$r = $cb->post('contact.php', ['email' => 'not-an-email', 'phone' => 'abc'] + $msg, 'contact.php');
check('invalid email and phone rejected', str_contains($r['body'], 'valid email') && str_contains($r['body'], 'valid phone'));
$r = $cb->post('contact.php', $msg, 'contact.php');
check('valid message → redirect + saved with IP', redirects_to($r, 'contact.php') && $db->getValue('SELECT ip FROM contact_messages WHERE email = ?', ["$tag-contact@example.test"]) !== null);
check('success message shown after redirect', str_contains($cb->follow()['body'], 'your message has been sent'));
check('admins notified', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'admin' AND type = 'contact_message' AND message LIKE ?", ['From ZZ Contact%']));
$r = $cb->post('contact.php', ['website' => 'http://spam.test'] + $msg, 'contact.php');
check('honeypot filled → pretend success, nothing saved', redirects_to($r, 'contact.php') && (int) $db->getValue('SELECT COUNT(*) FROM contact_messages WHERE email = ?', ["$tag-contact@example.test"]) === 1);
$cb->post('contact.php', $msg, 'contact.php');
$cb->post('contact.php', $msg, 'contact.php');
$r = $cb->post('contact.php', $msg, 'contact.php');
check('4th message in an hour from one visitor → refused', str_contains($r['body'], 'Too many messages') && (int) $db->getValue('SELECT COUNT(*) FROM contact_messages WHERE email = ?', ["$tag-contact@example.test"]) === 3);
$x = $cb->post('contact.php', ['name' => 'ZZ <script>x</script>', 'message' => 'tiny'] + $msg, 'contact.php');
check('typed values are escaped when the form is shown again', str_contains($x['body'], 'ZZ &lt;script&gt;x&lt;/script&gt;') && !str_contains($x['body'], 'ZZ <script>'));

// ---------------------------------------------------------------------------
echo "\n== Safety report ==\n";
$hash = password_hash(PASS, PASSWORD_DEFAULT);
$db->insertData("INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at) VALUES ('ZZ Reporter', ?, '9876543210', ?, '1990-01-01', NOW(), NOW())", ["$tag-reporter@example.test", $hash]);
$db->insertData("INSERT INTO customers (full_name, email, phone, password_hash, date_of_birth, age_confirmed_at, terms_accepted_at) VALUES ('ZZ Other', ?, '9876543210', ?, '1990-01-01', NOW(), NOW())", ["$tag-other@example.test", $hash]);
$rid = (int) $db->getValue('SELECT id FROM customers WHERE email = ?', ["$tag-reporter@example.test"]);
$oid = (int) $db->getValue('SELECT id FROM customers WHERE email = ?', ["$tag-other@example.test"]);
$bk = fn($cid, $code) => (int) $db->insertData(
    "INSERT INTO bookings (booking_code, customer_id, provider_id, service_id, service_name, duration_min, start_at, end_at, location_type, address_text, price, total_amount, status)
     VALUES (?, ?, ?, ?, 'Test', 60, ?, ?, 'customer', 'Test address', 2000, 2000, 'completed')",
    [$code, $cid, $A, $svc[0]['id'], date('Y-m-d 10:00:00', strtotime('-3 days')), date('Y-m-d 11:00:00', strtotime('-3 days'))]
);
$myBooking = $bk($rid, 'ZZ' . random_code(6));
$otherBooking = $bk($oid, 'ZZ' . random_code(6));

$g = new Browser();
check('guest → login page (report needs an account)', redirects_to($g->get("report.php?provider=$A"), 'login.php'));
$rb = new Browser();
$rb->post('login.php', ['email' => "$tag-reporter@example.test", 'password' => PASS], 'login.php');
$form = $rb->get("report.php?provider=$A");
check('report form shows the provider', $form['status'] === 200 && str_contains($form['body'], 'ZZ Asha') && str_contains($form['body'], '112'));
$r = $rb->request('POST', 'report.php', ['provider' => $A, 'reason' => 'harassment', 'details' => str_repeat('x', 30)]);
check('POST without CSRF → 403', $r['status'] === 403);
$r = $rb->post('report.php', ['provider' => $A, 'reason' => 'bogus', 'details' => 'too short'], "report.php?provider=$A");
check('invalid reason + short details rejected', str_contains($r['body'], 'choose what the report is about') && str_contains($r['body'], '20–3000 characters'));
$r = $rb->post('report.php', ['provider' => $A, 'reason' => 'underage_suspicion', 'details' => 'ZZ The person I met looked much younger than 18.'], "report.php?provider=$A");
$rep = $db->getData('SELECT * FROM safety_reports WHERE customer_id = ? ORDER BY id DESC LIMIT 1', [$rid]);
check('valid report → saved (open, provider linked)', redirects_to($r, 'report.php') && $rep && (int) $rep['provider_id'] === $A && $rep['status'] === 'open' && $rep['reason'] === 'underage_suspicion');
check('thank-you shown once after redirect', str_contains($rb->follow()['body'], 'Thank you for telling us') && !str_contains($rb->get('report.php')['body'], 'Thank you for telling us'));
check('red flag → URGENT admin notification', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'admin' AND type = 'safety_report' AND title LIKE 'URGENT%' AND message LIKE 'About ZZ Asha%'"));
check('customer gets a "we received it" notification', (bool) $db->getValue("SELECT id FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND type = 'safety_report'", [$rid]));
$rb->post('report.php', ['provider' => $hidden['pending'], 'reason' => 'other', 'details' => 'ZZ Report about a hidden provider id.'], 'report.php');
$last = $db->getData('SELECT reason, provider_id FROM safety_reports WHERE customer_id = ? ORDER BY id DESC LIMIT 1', [$rid]);
check('hidden provider id (never booked) → stored as a general report', $last && $last['reason'] === 'other' && $last['provider_id'] === null);
check('hidden provider name not revealed on the form', !str_contains($rb->get('report.php?provider=' . $hidden['pending'])['body'], 'ZZ Hidden'));
$rb->post('report.php', ['booking' => $myBooking, 'reason' => 'no_show', 'details' => 'ZZ The companion did not arrive at all.'], "report.php?booking=$myBooking");
$rep = $db->getData('SELECT * FROM safety_reports WHERE customer_id = ? ORDER BY id DESC LIMIT 1', [$rid]);
check('own booking → report linked to booking + its provider', (int) $rep['booking_id'] === $myBooking && (int) $rep['provider_id'] === $A);
$rb->post('report.php', ['booking' => $otherBooking, 'reason' => 'other', 'details' => 'ZZ Trying to attach another customer booking.'], 'report.php');
$rep = $db->getData('SELECT * FROM safety_reports WHERE customer_id = ? ORDER BY id DESC LIMIT 1', [$rid]);
check("another customer's booking is ignored (IDOR)", $rep['booking_id'] === null && $rep['provider_id'] === null);
check("another customer's booking code not shown on the form", !str_contains($rb->get("report.php?booking=$otherBooking")['body'], 'ZZ' . substr((string) $db->getValue('SELECT booking_code FROM bookings WHERE id = ?', [$otherBooking]), 2)));
$rb->post('report.php', ['reason' => 'other', 'details' => 'ZZ Fifth report of the day for the limit.'], 'report.php');
$r = $rb->post('report.php', ['reason' => 'other', 'details' => 'ZZ Sixth report of the day should be refused.'], 'report.php');
check('6th report in 24 h → refused', str_contains($r['body'], 'several reports today') && (int) $db->getValue('SELECT COUNT(*) FROM safety_reports WHERE customer_id = ?', [$rid]) === 5);

// ---------------------------------------------------------------------------
$phpErrors = php_errors_since($logMark);
check('no PHP warnings/notices in logs/php-error.log during the run', !$phpErrors, implode(' | ', array_slice($phpErrors, 0, 3)));

echo "\nResult: $passed passed, $failed failed\n";
exit($failed ? 1 : 0);
