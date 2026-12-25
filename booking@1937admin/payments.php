<?php
/**
 * Payments ledger (permission "payments"): every payment, refund and voided entry, with filters, totals,
 * CSV export (?export=csv, same filters), "record a payment / refund" by booking code and void with a reason.
 * The money rules live in functions/payments.php (record_payment(), void_payment()).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('payments');

$f = [
    'status' => isset(PAYMENT_ROW_LABELS[get('status')]) ? get('status') : '',
    'q'      => mb_substr(trim(get('q')), 0, 100),
    'from'   => valid_date(get('from')) ? get('from') : '',
    'to'     => valid_date(get('to')) ? get('to') : '',
    'method' => isset(PAYMENT_METHODS[get('method')]) ? get('method') : '',
];
if ($f['from'] && $f['to'] && $f['from'] > $f['to']) {
    [$f['from'], $f['to']] = [$f['to'], $f['from']];
}
$query = array_filter($f, fn($v) => $v !== '');
$self = admin_url('payments.php' . ($query ? '?' . http_build_query($query) : ''));

if (is_post()) {
    verify_csrf();
    $action = post('action');
    if ($action === 'void_payment') {
        $r = void_payment(int_param('payment_id', 'post'), post('reason'), admin_id());
        if ($r['ok']) {
            log_activity('payment.void', 'payment', (int) $r['payment']['id'], $r['booking']['booking_code'] . ': ' . post('reason'));
            flash('success', 'Entry voided. Booking ' . $r['booking']['booking_code'] . ' is now “' . PAYMENT_STATUS_LABELS[$r['payment_status']] . '”.');
        } else {
            flash('error', $r['message']);
        }
        redirect($self);
    }
    if (in_array($action, ['record_payment', 'record_refund'], true)) {
        $code = strtoupper(trim(post('booking_code')));
        $bookingId = preg_match('/^BK\d{6}-[A-Z0-9]{4}$/', $code) ? (int) $db->getValue('SELECT id FROM bookings WHERE booking_code = ?', [$code]) : 0;
        if (!$bookingId) {
            flash('error', 'No booking with code “' . $code . '” was found.');
            redirect(admin_url('payments.php?record=1'));
        }
        $kind = $action === 'record_refund' ? 'refund' : 'payment';
        $r = record_payment($bookingId, $kind, [
            'amount' => post('amount'), 'method' => post('method'), 'transaction_ref' => post('transaction_ref'),
            'paid_at' => post('paid_at'), 'notes' => post('notes'),
        ], admin_id());
        if ($r['ok']) {
            log_activity('payment.' . $kind, 'payment', $r['payment_id'], $code . ': ' . money(paise_to_decimal($r['amount'])));
            flash('success', ($kind === 'refund' ? 'Refund' : 'Payment') . ' recorded for ' . $code . '. Payment status: ' . PAYMENT_STATUS_LABELS[$r['payment_status']] . '.');
            redirect(admin_url('payments.php'));
        }
        flash('error', $r['message']);
        redirect(admin_url('payments.php?record=1&code=' . rawurlencode($code)));
    }
    flash('error', 'Unknown action.');
    redirect($self);
}

$where = [];
$params = [];
if ($f['q'] !== '') {
    $like = '%' . addcslashes($f['q'], '%_\\') . '%';
    $where[] = '(b.booking_code LIKE ? OR c.full_name LIKE ? OR pm.transaction_ref LIKE ?)';
    array_push($params, $like, $like, $like);
}
if ($f['from']) {
    $where[] = 'pm.paid_at >= ?';
    $params[] = $f['from'] . ' 00:00:00';
}
if ($f['to']) {
    $where[] = 'pm.paid_at < ?';
    $params[] = date('Y-m-d', strtotime($f['to'] . ' +1 day')) . ' 00:00:00';
}
if ($f['method']) {
    $where[] = 'pm.method = ?';
    $params[] = $f['method'];
}
$baseSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';   // without the status tab (totals + tab counts)
$baseParams = $params;
if ($f['status']) {
    $where[] = 'pm.status = ?';
    $params[] = $f['status'];
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$from = 'FROM payments pm JOIN bookings b ON b.id = pm.booking_id JOIN customers c ON c.id = b.customer_id
         JOIN providers p ON p.id = b.provider_id LEFT JOIN admins a ON a.id = pm.recorded_by';
$select = 'SELECT pm.*, b.booking_code, b.payment_status, c.full_name, p.display_name, a.name AS admin_name';

if (get('export') === 'csv') {
    $rows = $db->getAllData("$select $from $whereSql ORDER BY pm.paid_at DESC, pm.id DESC LIMIT 20000", $params) ?: [];
    log_activity('payment.export', 'payment', null, count($rows) . ' rows');
    csv_download('payments-' . date('Y-m-d') . '.csv',
        ['Date', 'Booking', 'Customer', 'Provider', 'Type', 'Method', 'Amount', 'Signed amount', 'Reference', 'Recorded by', 'Notes'],
        array_map(fn($r) => [
            $r['paid_at'], $r['booking_code'], $r['full_name'], $r['display_name'], PAYMENT_ROW_LABELS[$r['status']],
            PAYMENT_METHODS[$r['method']] ?? $r['method'], $r['amount'],
            $r['status'] === 'paid' ? $r['amount'] : ($r['status'] === 'refunded' ? '-' . $r['amount'] : '0.00'),
            $r['transaction_ref'], $r['admin_name'], $r['notes'],
        ], $rows));
}

$total = (int) $db->getProductCount("SELECT COUNT(*) $from $whereSql", $params);
$pager = paginate($total, 25, int_param('page') ?: 1);
$rows = $db->getAllData("$select $from $whereSql ORDER BY pm.paid_at DESC, pm.id DESC LIMIT {$pager['per_page']} OFFSET {$pager['offset']}", $params) ?: [];

$sums = ['paid' => 0, 'refunded' => 0, 'failed' => 0];
$counts = ['' => 0, 'paid' => 0, 'refunded' => 0, 'failed' => 0];
foreach ($db->getAllData("SELECT pm.status, COUNT(*) AS n, SUM(pm.amount) AS s $from $baseSql GROUP BY pm.status", $baseParams) ?: [] as $row) {
    $sums[$row['status']] = to_paise($row['s']);
    $counts[$row['status']] = (int) $row['n'];
    $counts[''] += (int) $row['n'];
}
$hasFilters = (bool) array_diff_key($query, ['status' => 1]);
$canBookings = admin_can('bookings');
$recordOpen = get('record') === '1';
$recordCode = preg_match('/^BK\d{6}-[A-Z0-9]{4}$/i', get('code')) ? strtoupper(get('code')) : '';
$exportQuery = $query + ['export' => 'csv'];

$pageTitle = 'Payments';
$breadcrumbs = ['Operations' => null, 'Payments' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Payments</h1>
        <p>Money received and refunded, recorded by staff. Voided entries stay visible for the audit trail but count as zero.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(admin_url('payments.php?' . http_build_query($exportQuery))) ?>"><i class="fa-solid fa-file-csv" aria-hidden="true"></i> Export CSV</a>
    </div>
</div>

<div class="stat-grid stat-grid-3">
    <div class="stat-card"><span class="stat-icon is-success"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i></span>
        <div><div class="stat-label">Received</div><div class="stat-value"><?= e(money(paise_to_decimal($sums['paid']))) ?></div>
        <div class="stat-note"><?= (int) $counts['paid'] ?> payment<?= $counts['paid'] === 1 ? '' : 's' ?><?= $hasFilters ? ' (filtered)' : '' ?></div></div></div>
    <div class="stat-card"><span class="stat-icon is-info"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></span>
        <div><div class="stat-label">Refunded</div><div class="stat-value"><?= e(money(paise_to_decimal($sums['refunded']))) ?></div>
        <div class="stat-note"><?= (int) $counts['refunded'] ?> refund<?= $counts['refunded'] === 1 ? '' : 's' ?></div></div></div>
    <div class="stat-card"><span class="stat-icon is-gold"><i class="fa-solid fa-indian-rupee-sign" aria-hidden="true"></i></span>
        <div><div class="stat-label">Net revenue</div><div class="stat-value"><?= e(money(paise_to_decimal($sums['paid'] - $sums['refunded']))) ?></div>
        <div class="stat-note"><?= (int) $counts['failed'] ?> voided entr<?= $counts['failed'] === 1 ? 'y' : 'ies' ?> not counted</div></div></div>
</div>

<details class="card record-card mb-4"<?= $recordOpen ? ' open' : '' ?>>
    <summary class="card-header"><h2><i class="fa-solid fa-plus" aria-hidden="true"></i> Record a payment or refund</h2><span class="text-sm text-muted">by booking code</span></summary>
    <form class="card-body" method="post" action="<?= e(admin_url('payments.php')) ?>" data-loading>
        <?= csrf_field() ?>
        <fieldset class="form-group">
            <legend class="form-label">Type</legend>
            <div class="cluster">
                <label class="check"><input type="radio" name="action" value="record_payment" checked> <span>Payment received</span></label>
                <label class="check"><input type="radio" name="action" value="record_refund"> <span>Refund given</span></label>
            </div>
        </fieldset>
        <div class="form-row form-row-3">
            <div class="form-group">
                <label class="form-label" for="r-code">Booking code</label>
                <input class="form-control" id="r-code" name="booking_code" required maxlength="20" placeholder="BK261217-7QXM" value="<?= e($recordCode) ?>" autocapitalize="characters">
            </div>
            <div class="form-group">
                <label class="form-label" for="r-amount">Amount (<?= e(setting('currency_symbol', '₹')) ?>)</label>
                <input class="form-control" id="r-amount" name="amount" inputmode="decimal" pattern="[0-9]{1,8}(\.[0-9]{1,2})?" required>
                <p class="form-help">A payment cannot exceed the balance due; a refund cannot exceed what was paid.</p>
            </div>
            <div class="form-group">
                <label class="form-label" for="r-method">Method</label>
                <select class="form-select" id="r-method" name="method" required>
                    <?php foreach (PAYMENT_METHODS as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="form-row form-row-3">
            <div class="form-group">
                <label class="form-label" for="r-ref">Reference <span class="text-muted">(optional)</span></label>
                <input class="form-control" id="r-ref" name="transaction_ref" maxlength="100">
            </div>
            <div class="form-group">
                <label class="form-label" for="r-at">Date &amp; time</label>
                <input class="form-control" type="datetime-local" id="r-at" name="paid_at" required value="<?= e(date('Y-m-d\TH:i')) ?>" max="<?= e(date('Y-m-d\TH:i', time() + 300)) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="r-notes">Note <span class="text-muted">(staff only)</span></label>
                <input class="form-control" id="r-notes" name="notes" maxlength="500">
            </div>
        </div>
        <button class="btn btn-primary" type="submit">Save</button>
        <span class="text-sm text-muted">The customer gets a message about it.</span>
    </form>
</details>

<div class="tabs" role="navigation" aria-label="Filter by type">
    <?php foreach (['' => 'All'] + PAYMENT_ROW_LABELS as $key => $label):
        $tabQuery = array_diff_key($query, ['status' => 1]) + ($key !== '' ? ['status' => $key] : []);
    ?>
    <a class="tab <?= $f['status'] === $key ? 'is-active' : '' ?>" href="<?= e(admin_url('payments.php' . ($tabQuery ? '?' . http_build_query($tabQuery) : ''))) ?>" <?= $f['status'] === $key ? 'aria-current="page"' : '' ?>>
        <?= e(['' => 'All', 'paid' => 'Payments', 'refunded' => 'Refunds', 'failed' => 'Voided'][$key]) ?> <span class="badge"><?= (int) $counts[$key] ?></span>
    </a>
    <?php endforeach; ?>
</div>

<form class="filter-bar" method="get" action="<?= e(admin_url('payments.php')) ?>">
    <?php if ($f['status'] !== ''): ?><input type="hidden" name="status" value="<?= e($f['status']) ?>"><?php endif; ?>
    <div class="form-group grow">
        <label class="form-label" for="pq">Search</label>
        <input class="form-control" id="pq" name="q" value="<?= e($f['q']) ?>" maxlength="100" placeholder="Booking code, customer name, reference">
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
        <label class="form-label" for="method">Method</label>
        <select class="form-select" id="method" name="method">
            <option value="">All methods</option>
            <?php foreach (PAYMENT_METHODS as $key => $label): ?>
            <option value="<?= e($key) ?>" <?= $f['method'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="filter-actions">
        <button class="btn btn-primary" type="submit">Filter</button>
        <a class="btn btn-ghost" href="<?= e(admin_url('payments.php')) ?>">Reset</a>
    </div>
</form>

<div class="card">
    <?php if ($rows): ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Date</th><th>Booking</th><th>Customer / provider</th><th>Type</th><th>Method</th><th class="num">Amount</th><th>Recorded by</th><th class="actions">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr class="<?= $r['status'] === 'failed' ? 'is-void' : '' ?>">
                    <td class="nowrap"><?= e(format_date($r['paid_at'], 'j M Y')) ?><br><small class="text-muted"><?= e(format_time($r['paid_at'], 'g:i A')) ?></small></td>
                    <td><?php if ($canBookings): ?><a class="code" href="<?= e(admin_url('booking-view.php?id=' . (int) $r['booking_id'] . '#payments')) ?>"><?= e($r['booking_code']) ?></a><?php else: ?><span class="code"><?= e($r['booking_code']) ?></span><?php endif; ?>
                        <br><?= booking_status_badge($r['payment_status'], true) ?></td>
                    <td><?= e($r['full_name']) ?><br><small class="text-muted"><?= e($r['display_name']) ?></small></td>
                    <td><span class="badge badge-dot status-<?= e($r['status']) ?>"><?= e(PAYMENT_ROW_LABELS[$r['status']]) ?></span></td>
                    <td><?= e(PAYMENT_METHODS[$r['method']] ?? $r['method']) ?><?php if ($r['transaction_ref']): ?><br><small class="text-muted"><?= e($r['transaction_ref']) ?></small><?php endif; ?></td>
                    <td class="num nowrap"><?= $r['status'] === 'refunded' ? '−' : '' ?><?= e(money($r['amount'])) ?></td>
                    <td><?= e($r['admin_name'] ?? '—') ?><?php if ($r['notes']): ?><br><small class="text-muted"><?= e(str_limit($r['notes'], 80)) ?></small><?php endif; ?></td>
                    <td class="actions">
                        <?php if ($r['status'] !== 'failed'): ?>
                        <details class="inline-action">
                            <summary class="btn btn-ghost btn-sm">Void</summary>
                            <form method="post" action="<?= e($self) ?>" data-loading>
                                <?= csrf_field() ?><input type="hidden" name="action" value="void_payment"><input type="hidden" name="payment_id" value="<?= (int) $r['id'] ?>">
                                <label class="form-label" for="void-<?= (int) $r['id'] ?>">Reason</label>
                                <input class="form-control" id="void-<?= (int) $r['id'] ?>" name="reason" minlength="3" maxlength="300" required placeholder="Entered twice / bounced">
                                <button class="btn btn-sm btn-danger mt-2" type="submit">Void entry</button>
                            </form>
                        </details>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="empty-state">
        <div class="empty-icon"><i class="fa-solid fa-indian-rupee-sign" aria-hidden="true"></i></div>
        <h3><?= $hasFilters || $f['status'] !== '' ? 'No entries match' : 'No payments yet' ?></h3>
        <p><?= $hasFilters || $f['status'] !== '' ? 'Try other filters or reset them.' : 'Record a payment above, or from a booking\'s page.' ?></p>
    </div>
    <?php endif; ?>
</div>
<div class="mt-4"><?= pagination_html($pager, admin_url('payments.php'), $query) ?></div>
<?php include __DIR__ . '/include/footer.php'; ?>
