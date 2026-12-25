<?php
/**
 * Safety reports (permission "safety"). Customers file them on report.php.
 *  - List: status tabs (default "Needs action" = open + reviewing), red flags first, reason filter, search.
 *  - Detail (?id=): the report, who/what it is about, status + internal note (handled_by / handled_at),
 *    quick suspend of the provider and quick block of the reporting customer — each can also cancel that person's
 *    upcoming bookings (customers are told neutrally; the safety reason is never shown to them).
 * Red flags (SAFETY_RED_FLAGS): possible minor, coercion/trafficking or immediate danger → suspend first, then
 * escalate to the authorities per the escalation box. Reports are never deleted (audit trail).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('safety');

const SAFETY_CANCEL_MESSAGE = 'Your companion is no longer available for this booking. We are sorry for the inconvenience.';

$id = int_param('id');
$report = null;
if ($id) {
    $report = $db->getData(
        'SELECT r.*, c.full_name, c.email AS customer_email, c.phone AS customer_phone, c.status AS customer_status,
                p.display_name, p.status AS provider_status, p.is_active AS provider_active, p.city AS provider_city,
                b.booking_code, b.start_at AS booking_start, b.status AS booking_status, a.name AS handler_name
           FROM safety_reports r
           JOIN customers c ON c.id = r.customer_id
           LEFT JOIN providers p ON p.id = r.provider_id
           LEFT JOIN bookings b ON b.id = r.booking_id
           LEFT JOIN admins a ON a.id = r.handled_by
          WHERE r.id = ?', [$id]);
    if (!$report) {
        flash('error', 'Safety report not found.');
        redirect(admin_url('safety-reports.php'));
    }
}
$self = admin_url('safety-reports.php?id=' . $id);

if (is_post()) {
    verify_csrf();   // every POST, even one for a missing report
}
if (is_post() && $report) {
    $action = post('action');
    $adminId = admin_id();
    if ($action === 'update') {
        $status = post('status');
        $note = post('admin_note');
        if (!isset(SAFETY_STATUS_LABELS[$status])) {
            flash('error', 'Choose a valid status.');
        } elseif (mb_strlen($note) > 5000) {
            flash('error', 'The note must be at most 5000 characters.');
        } elseif ($db->updateData('UPDATE safety_reports SET status = ?, admin_note = ?, handled_by = ?, handled_at = NOW() WHERE id = ?',
            [$status, $note !== '' ? $note : null, $adminId, $id]) !== false) {
            log_activity('safety.update', 'safety_report', $id, $report['status'] . ' → ' . $status);
            if ($status !== $report['status'] && in_array($status, ['resolved', 'dismissed'], true)) {
                notify_customer($report['customer_id'], 'safety_report', 'Your safety report has been reviewed',
                    'Thank you for telling us. Our safety team has reviewed your report. If you need anything else, please contact us.');
            }
            flash('success', 'Report updated.');
        } else {
            flash('error', 'The report could not be saved. Please try again.');
        }
    } elseif ($action === 'suspend_provider' || $action === 'block_customer') {
        $reason = trim(post('reason'));
        $isProvider = $action === 'suspend_provider';
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            flash('error', 'Enter an internal reason (3–500 characters).');
            redirect($self);
        }
        if ($isProvider) {
            if (!$report['provider_id']) {
                flash('error', 'This report is not about a provider.');
                redirect($self);
            }
            if (in_array($report['provider_status'], ['suspended', 'rejected'], true)) {
                flash('info', 'The provider is already ' . $report['provider_status'] . ' and not visible on the website.');
            } else {
                // pending/approved → suspended + inactive: hidden from the website at once (visible_providers_sql()).
                $ok = $db->updateData("UPDATE providers SET status = 'suspended', is_active = 0, rejection_reason = ? WHERE id = ?",
                    ['Safety report #' . $id . ': ' . $reason, $report['provider_id']]) !== false;
                if (!$ok) {
                    flash('error', 'The provider could not be suspended. Please try again.');
                    redirect($self);
                }
                log_activity('provider.suspend', 'provider', (int) $report['provider_id'], 'Safety report #' . $id . ': ' . $reason);
                flash('success', $report['display_name'] . ' is suspended and hidden from the website.');
            }
        } else {
            if ($report['customer_status'] === 'blocked') {
                flash('info', 'The customer is already blocked.');
            } elseif ($db->updateData("UPDATE customers SET status = 'blocked' WHERE id = ?", [$report['customer_id']]) !== false) {
                log_activity('customer.block', 'customer', (int) $report['customer_id'], 'Safety report #' . $id . ': ' . $reason);
                flash('success', $report['full_name'] . ' is blocked and logged out.');
            } else {
                flash('error', 'The customer could not be blocked. Please try again.');
                redirect($self);
            }
        }
        if (post('cancel_bookings') === '1') {
            $res = admin_cancel_upcoming_bookings($isProvider ? 'provider' : 'customer',
                $isProvider ? $report['provider_id'] : $report['customer_id'], $adminId, SAFETY_CANCEL_MESSAGE);
            if ($res['cancelled']) {
                log_activity('booking.cancel', 'safety_report', $id, 'Safety report #' . $id . ': ' . implode(', ', $res['cancelled']));
                flash('success', count($res['cancelled']) . ' upcoming booking(s) cancelled: ' . implode(', ', $res['cancelled']) . '.');
            }
            if ($res['failed']) {
                flash('error', 'Could not cancel: ' . implode(', ', $res['failed']) . '. Cancel them from the booking page.');
            }
        }
        if ($report['status'] === 'open') {
            $db->updateData("UPDATE safety_reports SET status = 'reviewing', handled_by = ?, handled_at = NOW() WHERE id = ?", [$adminId, $id]);
        }
    } else {
        flash('error', 'Unknown action.');
    }
    redirect($self);
}

/* ---------------------------------------------------------------- detail view */
if ($report) {
    $redFlag = in_array($report['reason'], SAFETY_RED_FLAGS, true);
    $upcoming = fn($col, $val) => (int) $db->getProductCount(
        "SELECT COUNT(*) FROM bookings WHERE $col = ? AND status IN ('pending','confirmed') AND start_at >= NOW()", [$val]);
    $providerUpcoming = $report['provider_id'] ? $upcoming('provider_id', $report['provider_id']) : 0;
    $customerUpcoming = $upcoming('customer_id', $report['customer_id']);
    $otherReports = $report['provider_id'] ? (int) $db->getProductCount(
        'SELECT COUNT(*) FROM safety_reports WHERE provider_id = ? AND id <> ?', [$report['provider_id'], $id]) : 0;

    $pageTitle = 'Safety report #' . $id;
    $activeMenu = 'safety';
    $breadcrumbs = ['Safety reports' => 'safety-reports.php', '#' . $id => null];
    include __DIR__ . '/include/header.php';
    ?>
<div class="admin-page-head">
    <div>
        <h1>Safety report #<?= (int) $id ?></h1>
        <p><span class="badge badge-dot status-<?= e($report['status']) ?>"><?= e(SAFETY_STATUS_LABELS[$report['status']]) ?></span>
            <?php if ($redFlag): ?><span class="badge badge-danger"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Red flag</span><?php endif; ?>
            <span class="text-muted">Received <?= e(format_datetime($report['created_at'])) ?></span></p>
    </div>
</div>

<?php if ($redFlag && in_array($report['status'], ['open', 'reviewing'], true)): ?>
<div class="alert alert-danger">
    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
    <div class="alert-body">
        <strong>Red flag — act now.</strong>
        <ol class="escalation-steps">
            <li>Suspend the provider below (hides the profile immediately) and cancel their upcoming bookings.</li>
            <li>If anyone may be in danger, may be under 18, or may not be acting freely, contact the police on <strong>112</strong>. For a child at risk you can also call <strong>Childline 1098</strong>.</li>
            <li>Keep every record: this report, the booking, the provider's ID document and the activity log. Do not delete accounts.</li>
            <li>Record what you did and who you contacted in the internal note.</li>
        </ol>
    </div>
</div>
<?php endif; ?>

<div class="detail-grid">
    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Report</h2></div>
            <div class="card-body">
                <dl class="dl">
                    <dt>Reason</dt><dd><?= e(SAFETY_REPORT_REASONS[$report['reason']] ?? $report['reason']) ?></dd>
                    <dt>About</dt><dd><?= $report['provider_id'] ? e($report['display_name']) : '<span class="text-muted">General report (no provider)</span>' ?></dd>
                    <?php if ($report['booking_code']): ?>
                    <dt>Booking</dt><dd><?php if (admin_can('bookings')): ?><a class="code" href="<?= e(admin_url('booking-view.php?id=' . (int) $report['booking_id'])) ?>"><?= e($report['booking_code']) ?></a><?php else: ?><span class="code"><?= e($report['booking_code']) ?></span><?php endif; ?>
                        · <?= e(format_datetime($report['booking_start'])) ?> <?= booking_status_badge($report['booking_status']) ?></dd>
                    <?php endif; ?>
                    <dt>Details</dt><dd class="pre-line"><?= e($report['details']) ?></dd>
                    <?php if ($report['handled_at']): ?><dt>Last handled</dt><dd><?= e(format_datetime($report['handled_at'])) ?> · <?= e($report['handler_name'] ?? 'Staff (removed)') ?></dd><?php endif; ?>
                </dl>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2>Review</h2></div>
            <form class="card-body" method="post" data-loading>
                <?= csrf_field() ?><input type="hidden" name="action" value="update">
                <div class="form-group">
                    <label class="form-label" for="sr-status">Status</label>
                    <select class="form-select" id="sr-status" name="status">
                        <?php foreach (SAFETY_STATUS_LABELS as $k => $label): ?><option value="<?= e($k) ?>" <?= $report['status'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    </select>
                    <p class="form-help">Resolved / dismissed sends the customer a short “your report has been reviewed” message (no details).</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="sr-note">Internal note</label>
                    <textarea class="form-control" id="sr-note" name="admin_note" rows="6" maxlength="5000" placeholder="What was checked, who was contacted, decisions made. Staff only."><?= e((string) $report['admin_note']) ?></textarea>
                </div>
                <button class="btn btn-primary" type="submit">Save</button>
            </form>
        </div>
    </div>

    <div class="stack">
        <?php if ($report['provider_id']): ?>
        <div class="card">
            <div class="card-header"><h2>Provider</h2><?php if (admin_can('providers')): ?><a class="btn btn-ghost btn-sm" href="<?= e(admin_url('provider-view.php?id=' . (int) $report['provider_id'])) ?>">Profile</a><?php endif; ?></div>
            <div class="card-body">
                <dl class="dl">
                    <dt>Name</dt><dd><?= e($report['display_name']) ?></dd>
                    <dt>Status</dt><dd><span class="badge badge-dot status-<?= e($report['provider_status']) ?>"><?= e(ucfirst($report['provider_status'])) ?></span><?= (int) $report['provider_active'] ? '' : ' <small class="text-muted">inactive</small>' ?></dd>
                    <dt>Upcoming bookings</dt><dd><?= (int) $providerUpcoming ?></dd>
                    <dt>Other reports</dt><dd><a href="<?= e(admin_url('safety-reports.php?status=all&provider=' . (int) $report['provider_id'])) ?>"><?= (int) $otherReports ?></a></dd>
                </dl>
                <?php if (!in_array($report['provider_status'], ['suspended', 'rejected'], true)): ?>
                <form class="mt-4 danger-zone" method="post" data-confirm="Suspend <?= e($report['display_name']) ?> now? The profile disappears from the website immediately." data-loading>
                    <?= csrf_field() ?><input type="hidden" name="action" value="suspend_provider">
                    <label class="form-label" for="sp-reason">Reason <span class="text-muted">(internal)</span></label>
                    <input class="form-control" id="sp-reason" name="reason" minlength="3" maxlength="500" required value="<?= e(SAFETY_REPORT_REASONS[$report['reason']] ?? '') ?>">
                    <?php if ($providerUpcoming): ?>
                    <label class="check mt-2"><input type="checkbox" name="cancel_bookings" value="1" <?= $redFlag ? 'checked' : '' ?>> <span>Also cancel their <?= (int) $providerUpcoming ?> upcoming booking<?= $providerUpcoming === 1 ? '' : 's' ?> (customers get a neutral “no longer available” message)</span></label>
                    <?php endif; ?>
                    <button class="btn btn-danger btn-sm mt-3" type="submit"><i class="fa-solid fa-ban" aria-hidden="true"></i> Suspend provider</button>
                </form>
                <?php else: ?>
                <p class="text-sm text-muted mt-3 mb-0">Not visible on the website. Reinstating is done on the provider's page after review.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header"><h2>Reported by</h2><?php if (admin_can('customers')): ?><a class="btn btn-ghost btn-sm" href="<?= e(admin_url('customer-view.php?id=' . (int) $report['customer_id'])) ?>">Profile</a><?php endif; ?></div>
            <div class="card-body">
                <dl class="dl">
                    <dt>Name</dt><dd><?= e($report['full_name']) ?> <?= $report['customer_status'] !== 'active' ? '<span class="badge badge-dot status-blocked">Blocked</span>' : '' ?></dd>
                    <dt>Email</dt><dd><a href="mailto:<?= e($report['customer_email']) ?>"><?= e($report['customer_email']) ?></a></dd>
                    <dt>Phone</dt><dd><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $report['customer_phone'])) ?>"><?= e($report['customer_phone']) ?></a></dd>
                </dl>
                <?php if ($report['customer_status'] === 'active'): ?>
                <details class="mt-4">
                    <summary class="btn btn-ghost btn-sm text-danger">Block this customer…</summary>
                    <form class="mt-3 danger-zone" method="post" data-confirm="Block <?= e($report['full_name']) ?>? They are logged out at once and cannot log in or book." data-loading>
                        <?= csrf_field() ?><input type="hidden" name="action" value="block_customer">
                        <p class="text-sm">Only for abusive or false reports, or if the customer is the danger.</p>
                        <label class="form-label" for="bc-reason">Reason <span class="text-muted">(internal)</span></label>
                        <input class="form-control" id="bc-reason" name="reason" minlength="3" maxlength="500" required>
                        <?php if ($customerUpcoming): ?>
                        <label class="check mt-2"><input type="checkbox" name="cancel_bookings" value="1"> <span>Also cancel their <?= (int) $customerUpcoming ?> upcoming booking<?= $customerUpcoming === 1 ? '' : 's' ?></span></label>
                        <?php endif; ?>
                        <button class="btn btn-danger btn-sm mt-3" type="submit">Block customer</button>
                    </form>
                </details>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php
    include __DIR__ . '/include/footer.php';
    exit;
}

/* ---------------------------------------------------------------- list view */
$tabs = ['active' => 'Needs action'] + SAFETY_STATUS_LABELS + ['all' => 'All'];
$f = [
    'status'   => isset($tabs[get('status')]) ? get('status') : 'active',
    'reason'   => isset(SAFETY_REPORT_REASONS[get('reason')]) ? get('reason') : '',
    'q'        => mb_substr(trim(get('q')), 0, 100),
    'provider' => int_param('provider') ?: '',
];
$query = array_filter($f, fn($v, $k) => $v !== '' && !($k === 'status' && $v === 'active'), ARRAY_FILTER_USE_BOTH);

$where = [];
$params = [];
if ($f['reason']) {
    $where[] = 'r.reason = ?';
    $params[] = $f['reason'];
}
if ($f['provider'] !== '') {
    $where[] = 'r.provider_id = ?';
    $params[] = $f['provider'];
}
if ($f['q'] !== '') {
    $like = '%' . addcslashes($f['q'], '%_\\') . '%';
    $where[] = '(c.full_name LIKE ? OR c.email LIKE ? OR p.display_name LIKE ? OR b.booking_code LIKE ? OR r.details LIKE ?)';
    array_push($params, $like, $like, $like, $like, $like);
}
$from = 'FROM safety_reports r JOIN customers c ON c.id = r.customer_id LEFT JOIN providers p ON p.id = r.provider_id
         LEFT JOIN bookings b ON b.id = r.booking_id';
$baseSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$counts = array_fill_keys(array_keys($tabs), 0);
foreach ($db->getAllData("SELECT r.status, COUNT(*) AS n $from $baseSql GROUP BY r.status", $params) ?: [] as $row) {
    $counts[$row['status']] = (int) $row['n'];
    $counts['all'] += (int) $row['n'];
}
$counts['active'] = $counts['open'] + $counts['reviewing'];
if ($f['status'] === 'active') {
    $where[] = "r.status IN ('open','reviewing')";
} elseif ($f['status'] !== 'all') {
    $where[] = 'r.status = ?';
    $params[] = $f['status'];
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$redList = "'" . implode("','", SAFETY_RED_FLAGS) . "'";   // constants, not user input
$total = (int) $db->getProductCount("SELECT COUNT(*) $from $whereSql", $params);
$pager = paginate($total, 20, int_param('page') ?: 1);
$reports = $db->getAllData(
    "SELECT r.id, r.reason, r.status, r.details, r.created_at, r.provider_id, c.full_name, p.display_name, b.booking_code,
            (r.reason IN ($redList)) AS red_flag
     $from $whereSql
     ORDER BY (r.status IN ('open','reviewing')) DESC, red_flag DESC, r.created_at DESC
     LIMIT {$pager['per_page']} OFFSET {$pager['offset']}", $params) ?: [];
$providerName = $f['provider'] !== '' ? $db->getValue('SELECT display_name FROM providers WHERE id = ?', [$f['provider']]) : null;

$pageTitle = 'Safety reports';
$activeMenu = 'safety';
$breadcrumbs = ['Operations' => null, 'Safety reports' => null];
$menuBadges = ['safety' => $counts['active']];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Safety reports</h1>
        <p>Reports from customers. Red flags (possible minor, coercion or immediate danger) are listed first — handle them before anything else.</p>
    </div>
</div>

<div class="tabs" role="navigation" aria-label="Filter by status">
    <?php foreach ($tabs as $key => $label):
        $tabQuery = array_diff_key($query, ['status' => 1, 'page' => 1]) + ($key !== 'active' ? ['status' => $key] : []);
    ?>
    <a class="tab <?= $f['status'] === $key ? 'is-active' : '' ?>" href="<?= e(admin_url('safety-reports.php' . ($tabQuery ? '?' . http_build_query($tabQuery) : ''))) ?>" <?= $f['status'] === $key ? 'aria-current="page"' : '' ?>>
        <?= e($label) ?> <span class="badge"><?= (int) $counts[$key] ?></span>
    </a>
    <?php endforeach; ?>
</div>

<form class="filter-bar" method="get" action="<?= e(admin_url('safety-reports.php')) ?>">
    <?php if ($f['status'] !== 'active'): ?><input type="hidden" name="status" value="<?= e($f['status']) ?>"><?php endif; ?>
    <?php if ($f['provider'] !== ''): ?><input type="hidden" name="provider" value="<?= (int) $f['provider'] ?>"><?php endif; ?>
    <div class="form-group grow">
        <label class="form-label" for="sq">Search</label>
        <input class="form-control" id="sq" name="q" value="<?= e($f['q']) ?>" maxlength="100" placeholder="Customer, provider, booking code, text">
    </div>
    <div class="form-group">
        <label class="form-label" for="reason">Reason</label>
        <select class="form-select" id="reason" name="reason">
            <option value="">All reasons</option>
            <?php foreach (SAFETY_REPORT_REASONS as $key => $label): ?>
            <option value="<?= e($key) ?>" <?= $f['reason'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="filter-actions">
        <button class="btn btn-primary" type="submit">Filter</button>
        <a class="btn btn-ghost" href="<?= e(admin_url('safety-reports.php')) ?>">Reset</a>
    </div>
</form>

<?php if ($providerName): ?>
<p class="text-sm mb-4"><span class="chip"><i class="fa-solid fa-user-tie" aria-hidden="true"></i> Provider: <?= e($providerName) ?></span>
    <a href="<?= e(admin_url('safety-reports.php' . (($q2 = array_diff_key($query, ['provider' => 1])) ? '?' . http_build_query($q2) : ''))) ?>">Show all providers</a></p>
<?php endif; ?>

<div class="card">
    <?php if ($reports): ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>#</th><th>Received</th><th>Reason</th><th>About</th><th>Reported by</th><th>Status</th><th class="actions">Open</th></tr></thead>
            <tbody>
            <?php foreach ($reports as $r):
                $view = admin_url('safety-reports.php?id=' . (int) $r['id']);
            ?>
                <tr class="<?= $r['red_flag'] && in_array($r['status'], ['open', 'reviewing'], true) ? 'is-urgent' : '' ?>">
                    <td><a href="<?= e($view) ?>">#<?= (int) $r['id'] ?></a></td>
                    <td class="nowrap"><?= e(format_datetime($r['created_at'])) ?></td>
                    <td><?php if ($r['red_flag']): ?><span class="badge badge-danger"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Red flag</span><br><?php endif; ?>
                        <?= e(SAFETY_REPORT_REASONS[$r['reason']] ?? $r['reason']) ?><br><small class="text-muted"><?= e(str_limit($r['details'], 90)) ?></small></td>
                    <td><?= $r['display_name'] !== null ? e($r['display_name']) : '<span class="text-muted">General</span>' ?><?= $r['booking_code'] ? '<br><small class="code">' . e($r['booking_code']) . '</small>' : '' ?></td>
                    <td><?= e($r['full_name']) ?></td>
                    <td><span class="badge badge-dot status-<?= e($r['status']) ?>"><?= e(SAFETY_STATUS_LABELS[$r['status']]) ?></span></td>
                    <td class="actions"><a class="btn btn-icon btn-sm" href="<?= e($view) ?>" title="Open" aria-label="Open report #<?= (int) $r['id'] ?>"><i class="fa-regular fa-eye" aria-hidden="true"></i></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="empty-state">
        <div class="empty-icon"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i></div>
        <h3><?= $f['status'] === 'active' && !$query ? 'Nothing needs action' : 'No reports match' ?></h3>
        <p><?= $f['status'] === 'active' && !$query ? 'New safety reports from customers will appear here.' : 'Try another tab or reset the filters.' ?></p>
    </div>
    <?php endif; ?>
</div>
<div class="mt-4"><?= pagination_html($pager, admin_url('safety-reports.php'), $query) ?></div>
<?php include __DIR__ . '/include/footer.php'; ?>
