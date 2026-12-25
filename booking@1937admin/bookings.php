<?php
/**
 * Bookings list (permission "bookings"): status tabs, search (code, customer, provider), filters (dates, provider,
 * customer, payment), sort, 20 per page, quick "Confirm" for pending bookings. Details/actions in booking-view.php.
 * The top-bar search sends ?q= here; an exact booking code opens that booking directly.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('bookings');

const BOOKING_SORTS = [
    'newest'     => ['label' => 'Newest booked',      'sql' => 'b.created_at DESC, b.id DESC'],
    'start_asc'  => ['label' => 'Start time (soonest)', 'sql' => 'b.start_at ASC, b.id ASC'],
    'start_desc' => ['label' => 'Start time (latest)',  'sql' => 'b.start_at DESC, b.id DESC'],
];

$f = [
    'status'   => in_array(get('status'), BOOKING_STATUSES, true) ? get('status') : '',
    'q'        => mb_substr(trim(get('q')), 0, 100),
    'from'     => valid_date(get('from')) ? get('from') : '',
    'to'       => valid_date(get('to')) ? get('to') : '',
    'provider' => int_param('provider') ?: '',
    'customer' => int_param('customer') ?: '',
    'payment'  => isset(PAYMENT_STATUS_LABELS[get('payment')]) ? get('payment') : '',
    'sort'     => isset(BOOKING_SORTS[get('sort')]) ? get('sort') : 'newest',
];
if ($f['from'] && $f['to'] && $f['from'] > $f['to']) {
    [$f['from'], $f['to']] = [$f['to'], $f['from']];
}
$query = array_filter($f, fn($v, $k) => $v !== '' && !($k === 'sort' && $v === 'newest'), ARRAY_FILTER_USE_BOTH);
$self = admin_url('bookings.php' . ($query ? '?' . http_build_query($query) : ''));

// Quick confirm from the list.
if (is_post()) {
    verify_csrf();
    if (post('action') === 'confirm') {
        $r = admin_update_booking_status(int_param('id', 'post'), 'confirm', admin_id());
        if ($r['ok']) {
            log_activity('booking.confirm', 'booking', $r['booking']['id'], $r['booking']['booking_code']);
            flash('success', 'Booking ' . $r['booking']['booking_code'] . ' confirmed. The customer has been notified.');
        } else {
            flash('error', $r['message']);
        }
    }
    redirect($self);
}

// An exact booking code in the search box → open it.
if ($f['q'] !== '' && preg_match('/^BK\d{6}-[A-Z0-9]{4}$/i', $f['q'])) {
    $found = $db->getValue('SELECT id FROM bookings WHERE booking_code = ?', [strtoupper($f['q'])]);
    if ($found) {
        redirect(admin_url('booking-view.php?id=' . (int) $found));
    }
}

$where = [];
$params = [];
if ($f['q'] !== '') {
    $like = '%' . addcslashes($f['q'], '%_\\') . '%';
    $where[] = '(b.booking_code LIKE ? OR c.full_name LIKE ? OR c.email LIKE ? OR c.phone LIKE ? OR p.display_name LIKE ?)';
    array_push($params, $like, $like, $like, $like, $like);
}
if ($f['from']) {
    $where[] = 'b.start_at >= ?';
    $params[] = $f['from'] . ' 00:00:00';
}
if ($f['to']) {
    $where[] = 'b.start_at < ?';
    $params[] = date('Y-m-d', strtotime($f['to'] . ' +1 day')) . ' 00:00:00';
}
foreach (['provider' => 'b.provider_id', 'customer' => 'b.customer_id', 'payment' => 'b.payment_status'] as $key => $col) {
    if ($f[$key] !== '') {
        $where[] = "$col = ?";
        $params[] = $f[$key];
    }
}
$baseWhere = $where;           // without the status tab → used for the tab counts
$baseParams = $params;
if ($f['status'] !== '') {
    $where[] = 'b.status = ?';
    $params[] = $f['status'];
}
$from = 'FROM bookings b JOIN customers c ON c.id = b.customer_id JOIN providers p ON p.id = b.provider_id';
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$total = (int) $db->getProductCount("SELECT COUNT(*) $from $whereSql", $params);
$pager = paginate($total, 20, int_param('page') ?: 1);
$bookings = $db->getAllData(
    "SELECT b.id, b.booking_code, b.start_at, b.end_at, b.status, b.payment_status, b.total_amount, b.service_name, b.location_type,
            b.created_at, c.id AS customer_id, c.full_name, c.phone AS customer_phone, p.id AS provider_id, p.display_name
     $from $whereSql ORDER BY " . BOOKING_SORTS[$f['sort']]['sql'] . " LIMIT {$pager['per_page']} OFFSET {$pager['offset']}",
    $params
) ?: [];

$counts = array_fill_keys(array_merge([''], BOOKING_STATUSES), 0);
$baseSql = $baseWhere ? 'WHERE ' . implode(' AND ', $baseWhere) : '';
foreach ($db->getAllData("SELECT b.status, COUNT(*) AS n $from $baseSql GROUP BY b.status", $baseParams) ?: [] as $row) {
    $counts[$row['status']] = (int) $row['n'];
    $counts[''] += (int) $row['n'];
}

$providers = $db->getAllData('SELECT id, display_name FROM providers ORDER BY display_name') ?: [];
$customerName = $f['customer'] !== '' ? $db->getValue('SELECT full_name FROM customers WHERE id = ?', [$f['customer']]) : null;
$hasFilters = (bool) array_diff_key($query, ['status' => 1, 'sort' => 1]);

$pageTitle = 'Bookings';
$breadcrumbs = ['Operations' => null, 'Bookings' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Bookings</h1>
        <p>Every booking made on the website. Open a booking to confirm, reschedule, cancel or record the outcome.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(admin_url('calendar.php')) ?>"><i class="fa-regular fa-calendar-days" aria-hidden="true"></i> Calendar</a>
    </div>
</div>

<div class="tabs" role="navigation" aria-label="Filter by status">
    <?php foreach (['' => 'All'] + BOOKING_STATUS_LABELS as $key => $label):
        $tabQuery = array_diff_key($query, ['status' => 1, 'page' => 1]) + ($key !== '' ? ['status' => $key] : []);
    ?>
    <a class="tab <?= $f['status'] === $key ? 'is-active' : '' ?>" href="<?= e(admin_url('bookings.php' . ($tabQuery ? '?' . http_build_query($tabQuery) : ''))) ?>" <?= $f['status'] === $key ? 'aria-current="page"' : '' ?>>
        <?= e($key === 'pending' ? 'Pending' : $label) ?> <span class="badge"><?= (int) $counts[$key] ?></span>
    </a>
    <?php endforeach; ?>
</div>

<form class="filter-bar" method="get" action="<?= e(admin_url('bookings.php')) ?>">
    <?php if ($f['status'] !== ''): ?><input type="hidden" name="status" value="<?= e($f['status']) ?>"><?php endif; ?>
    <?php if ($f['customer'] !== ''): ?><input type="hidden" name="customer" value="<?= (int) $f['customer'] ?>"><?php endif; ?>
    <div class="form-group grow">
        <label class="form-label" for="bq">Search</label>
        <input class="form-control" id="bq" name="q" value="<?= e($f['q']) ?>" maxlength="100" placeholder="Booking code, customer name / email / phone, provider">
    </div>
    <div class="form-group">
        <label class="form-label" for="from">From</label>
        <input class="form-control" type="date" id="from" name="from" value="<?= e($f['from']) ?>">
    </div>
    <div class="form-group">
        <label class="form-label" for="to">To</label>
        <input class="form-control" type="date" id="to" name="to" value="<?= e($f['to']) ?>">
    </div>
    <div class="form-group">
        <label class="form-label" for="provider">Provider</label>
        <select class="form-select" id="provider" name="provider">
            <option value="">All providers</option>
            <?php foreach ($providers as $p): ?>
            <option value="<?= (int) $p['id'] ?>" <?= (string) $f['provider'] === (string) $p['id'] ? 'selected' : '' ?>><?= e($p['display_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-group">
        <label class="form-label" for="payment">Payment</label>
        <select class="form-select" id="payment" name="payment">
            <option value="">Any</option>
            <?php foreach (PAYMENT_STATUS_LABELS as $key => $label): ?>
            <option value="<?= e($key) ?>" <?= $f['payment'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-group">
        <label class="form-label" for="sort">Sort</label>
        <select class="form-select" id="sort" name="sort">
            <?php foreach (BOOKING_SORTS as $key => $s): ?>
            <option value="<?= e($key) ?>" <?= $f['sort'] === $key ? 'selected' : '' ?>><?= e($s['label']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="filter-actions">
        <button class="btn btn-primary" type="submit">Filter</button>
        <a class="btn btn-ghost" href="<?= e(admin_url('bookings.php')) ?>">Reset</a>
    </div>
</form>

<?php if ($customerName): ?>
<p class="text-sm mb-4">
    <span class="chip"><i class="fa-regular fa-user" aria-hidden="true"></i> Customer: <?= e($customerName) ?></span>
    <a class="text-sm" href="<?= e(admin_url('bookings.php' . (($q2 = array_diff_key($query, ['customer' => 1, 'page' => 1])) ? '?' . http_build_query($q2) : ''))) ?>">Show all customers</a>
</p>
<?php endif; ?>

<div class="card">
    <?php if ($bookings): ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Code</th><th>When</th><th>Customer</th><th>Provider &amp; service</th><th>Where</th><th class="num">Amount</th><th>Status</th><th>Payment</th><th class="actions">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($bookings as $b):
                $view = admin_url('booking-view.php?id=' . (int) $b['id']);
            ?>
                <tr>
                    <td><a class="code" href="<?= e($view) ?>"><?= e($b['booking_code']) ?></a><br><small class="text-muted">Booked <?= e(format_date($b['created_at'], 'j M')) ?></small></td>
                    <td class="nowrap"><?= e(format_date($b['start_at'], 'D j M Y')) ?><br><small class="text-muted"><?= e(format_time($b['start_at'], 'g:i A')) ?> – <?= e(format_time($b['end_at'], 'g:i A')) ?></small></td>
                    <td><?= e($b['full_name']) ?><br><small class="text-muted"><?= e($b['customer_phone']) ?></small></td>
                    <td><?= e($b['display_name']) ?><br><small class="text-muted"><?= e($b['service_name']) ?></small></td>
                    <td><?= $b['location_type'] === 'company' ? '<i class="fa-solid fa-building" aria-hidden="true"></i> Branch' : '<i class="fa-solid fa-house" aria-hidden="true"></i> Customer' ?></td>
                    <td class="num"><?= e(money($b['total_amount'])) ?></td>
                    <td><?= booking_status_badge($b['status']) ?></td>
                    <td><?= booking_status_badge($b['payment_status'], true) ?></td>
                    <td class="actions"><div class="table-actions">
                        <?php if ($b['status'] === 'pending'): ?>
                        <form method="post" action="<?= e($self) ?>" data-confirm="Confirm booking <?= e($b['booking_code']) ?>? The customer will be notified.">
                            <?= csrf_field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                            <button class="btn btn-icon btn-sm" type="submit" title="Confirm" aria-label="Confirm <?= e($b['booking_code']) ?>"><i class="fa-solid fa-check" aria-hidden="true"></i></button>
                        </form>
                        <?php endif; ?>
                        <a class="btn btn-icon btn-sm" href="<?= e($view) ?>" title="View" aria-label="View <?= e($b['booking_code']) ?>"><i class="fa-regular fa-eye" aria-hidden="true"></i></a>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="empty-state">
        <div class="empty-icon"><i class="fa-regular fa-calendar" aria-hidden="true"></i></div>
        <h3><?= $hasFilters || $f['status'] !== '' ? 'No bookings match' : 'No bookings yet' ?></h3>
        <p><?= $hasFilters || $f['status'] !== '' ? 'Try other filters or reset them.' : 'Bookings made on the website will appear here.' ?></p>
    </div>
    <?php endif; ?>
</div>
<div class="mt-4"><?= pagination_html($pager, admin_url('bookings.php'), $query) ?></div>
<?php include __DIR__ . '/include/footer.php'; ?>
