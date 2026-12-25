<?php
/**
 * Customer detail (permission "customers"): account, age/terms record, booking history, saved addresses, actions.
 * Privacy (CLAUDE.md §10.1): saved addresses are shown only to admins who also have the "bookings" permission.
 * Block = immediate: the customer's sessions end on their next request (validate_customer_session()).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('customers');

$id = int_param('id');
$c = $db->getData('SELECT * FROM customers WHERE id = ?', [$id]);
if (!$c) {
    flash('error', 'Customer not found.');
    redirect(admin_url('customers.php'));
}
$self = admin_url('customer-view.php?id=' . $id);

if (is_post()) {
    verify_csrf();
    $action = post('action');
    if ($action === 'block' || $action === 'unblock') {
        $reason = mb_substr(post('reason'), 0, 500);
        $new = $action === 'block' ? 'blocked' : 'active';
        if ($c['status'] === $new) {
            flash('info', 'Nothing changed.');
        } elseif ($db->updateData('UPDATE customers SET status = ? WHERE id = ?', [$new, $id])) {
            log_activity('customer.' . $action, 'customer', $id, $reason ?: null);
            $msg = $action === 'block' ? 'Customer blocked — they are logged out and cannot log in or book.' : 'Customer unblocked.';
            flash('success', $msg);
            if ($action === 'block') {
                $open = (int) $db->getProductCount("SELECT COUNT(*) FROM bookings WHERE customer_id = ? AND status IN ('pending','confirmed') AND start_at >= NOW()", [$id]);
                if ($open) {
                    flash('warning', "This customer still has $open upcoming booking(s). Review them in Bookings.");
                }
            }
        }
    } elseif ($action === 'reset_link') {
        if ($c['status'] !== 'active') {
            flash('error', 'Unblock the customer first.');
        } else {
            $token = create_password_reset('customer', $id);
            if ($token === null) {
                flash('error', 'Too many reset links were sent in the last hour. Please try again later.');
            } else {
                $site = setting('site_name', 'Booking App');
                send_mail($c['email'], "$site: reset your password",
                    "Hello {$c['full_name']},\n\nOur support team sent you a link to choose a new password. It is valid for "
                    . PASSWORD_RESET_MINUTES . " minutes:\n\n" . absolute_url('reset-password.php?token=' . $token)
                    . "\n\nIf you did not ask for this, you can ignore this message.\n\n$site");
                log_activity('customer.reset_link', 'customer', $id);
                flash('success', 'A password reset link was sent to ' . $c['email'] . '.');
            }
        }
    } else {
        flash('error', 'Unknown action.');
    }
    redirect($self);
}

$stats = $db->getData(
    "SELECT COUNT(*) AS total, SUM(status = 'completed') AS completed, SUM(status = 'cancelled') AS cancelled,
            SUM(status IN ('pending','confirmed') AND start_at >= NOW()) AS upcoming,
            COALESCE(SUM(CASE WHEN status = 'completed' THEN total_amount END), 0) AS spent
     FROM bookings WHERE customer_id = ?", [$id]) ?: [];
$bookings = $db->getAllData(
    'SELECT b.id, b.booking_code, b.start_at, b.service_name, b.status, b.payment_status, b.total_amount, p.display_name
     FROM bookings b JOIN providers p ON p.id = b.provider_id WHERE b.customer_id = ? ORDER BY b.start_at DESC LIMIT 20', [$id]) ?: [];
$canSeeAddresses = admin_can('bookings');
$addresses = $canSeeAddresses ? ($db->getAllData('SELECT * FROM customer_addresses WHERE customer_id = ? ORDER BY is_default DESC, id DESC', [$id]) ?: []) : [];
$history = $db->getAllData(
    "SELECT l.action, l.details, l.created_at, a.name FROM admin_activity_log l LEFT JOIN admins a ON a.id = l.admin_id
     WHERE l.entity = 'customer' AND l.entity_id = ? ORDER BY l.id DESC LIMIT 10", [$id]) ?: [];
$age = age_from_dob($c['date_of_birth']);

$pageTitle = $c['full_name'];
$breadcrumbs = ['Customers' => 'customers.php', $c['full_name'] => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div class="provider-head">
        <?php if ($c['photo']): ?><img src="<?= e(upload_url($c['photo'])) ?>" alt=""><?php else: ?><span class="avatar avatar-lg" aria-hidden="true"><?= e(initials($c['full_name'])) ?></span><?php endif; ?>
        <div>
            <h1><?= e($c['full_name']) ?></h1>
            <p><span class="badge badge-dot status-<?= e($c['status']) ?>"><?= e(ucfirst($c['status'])) ?></span> Customer since <?= e(format_date($c['created_at'])) ?></p>
        </div>
    </div>
    <div class="actions">
        <?php if ($c['status'] === 'active'): ?>
        <form method="post" data-confirm="Send a password reset link to <?= e($c['email']) ?>?">
            <?= csrf_field() ?><input type="hidden" name="action" value="reset_link">
            <button class="btn" type="submit"><i class="fa-solid fa-key" aria-hidden="true"></i> Send reset link</button>
        </form>
        <button class="btn btn-outline text-danger" type="button" data-modal-open="block-modal"><i class="fa-solid fa-ban" aria-hidden="true"></i> Block</button>
        <?php else: ?>
        <form method="post" data-confirm="Unblock this customer? They can log in and book again.">
            <?= csrf_field() ?><input type="hidden" name="action" value="unblock">
            <button class="btn btn-primary" type="submit"><i class="fa-solid fa-unlock" aria-hidden="true"></i> Unblock</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<div class="stat-grid mb-5">
    <div class="stat-card"><span class="stat-icon"><i class="fa-regular fa-calendar" aria-hidden="true"></i></span><div><div class="stat-label">Bookings</div><div class="stat-value"><?= (int) ($stats['total'] ?? 0) ?></div></div></div>
    <div class="stat-card"><span class="stat-icon is-info"><i class="fa-regular fa-clock" aria-hidden="true"></i></span><div><div class="stat-label">Upcoming</div><div class="stat-value"><?= (int) ($stats['upcoming'] ?? 0) ?></div></div></div>
    <div class="stat-card"><span class="stat-icon is-success"><i class="fa-solid fa-check" aria-hidden="true"></i></span><div><div class="stat-label">Completed</div><div class="stat-value"><?= (int) ($stats['completed'] ?? 0) ?></div></div></div>
    <div class="stat-card"><span class="stat-icon is-gold"><i class="fa-solid fa-indian-rupee-sign" aria-hidden="true"></i></span><div><div class="stat-label">Spent (completed)</div><div class="stat-value"><?= e(money($stats['spent'] ?? 0)) ?></div></div></div>
</div>

<div class="detail-grid">
    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Booking history</h2><?php if (admin_can('bookings') && $bookings): ?><a class="btn btn-ghost btn-sm" href="<?= e(admin_url('bookings.php?customer=' . $id)) ?>">All bookings</a><?php else: ?><span class="text-sm text-muted">Latest 20</span><?php endif; ?></div>
            <?php if ($bookings): ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Code</th><th>Date</th><th>Provider</th><th>Service</th><th class="num">Amount</th><th>Status</th><th>Payment</th></tr></thead>
                <tbody>
                <?php foreach ($bookings as $b): ?>
                <tr>
                    <td><?= admin_can('bookings') ? '<a href="' . e(admin_url('booking-view.php?id=' . (int) $b['id'])) . '">' . e($b['booking_code']) . '</a>' : e($b['booking_code']) ?></td>
                    <td><?= e(format_datetime($b['start_at'])) ?></td>
                    <td><?= e($b['display_name']) ?></td>
                    <td><?= e($b['service_name']) ?></td>
                    <td class="num"><?= e(money($b['total_amount'])) ?></td>
                    <td><?= booking_status_badge($b['status']) ?></td>
                    <td><?= booking_status_badge($b['payment_status'], true) ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php else: ?>
            <div class="card-body"><p class="text-muted text-sm mb-0">No bookings yet.</p></div>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-header"><h2>Saved addresses</h2></div>
            <div class="card-body">
                <?php if (!$canSeeAddresses): ?>
                <p class="text-muted text-sm mb-0"><i class="fa-solid fa-lock" aria-hidden="true"></i> Customer addresses are visible only to staff with the Bookings permission.</p>
                <?php elseif ($addresses): ?>
                <ul class="checklist">
                    <?php foreach ($addresses as $a): ?>
                    <li><i class="fa-solid fa-location-dot ok" aria-hidden="true"></i><span><strong><?= e($a['label']) ?></strong><?= $a['is_default'] ? ' <span class="badge badge-primary">Default</span>' : '' ?><br><?= e(address_one_line($a)) ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <?php else: ?>
                <p class="text-muted text-sm mb-0">No saved addresses.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Account</h2></div>
            <div class="card-body">
                <dl class="dl">
                    <dt>Email</dt><dd><?= e($c['email']) ?></dd>
                    <dt>Phone</dt><dd><?= e($c['phone']) ?></dd>
                    <dt>Date of birth</dt><dd><?= e(format_date($c['date_of_birth'])) ?> (<?= $age !== null ? (int) $age : '—' ?> years)</dd>
                    <dt>18+ confirmed</dt><dd><?= e(format_datetime($c['age_confirmed_at'])) ?></dd>
                    <dt>Terms accepted</dt><dd><?= e(format_datetime($c['terms_accepted_at'])) ?></dd>
                    <dt>Last login</dt><dd><?= $c['last_login_at'] ? e(format_datetime($c['last_login_at'])) . ($c['last_login_ip'] ? '<br><small class="text-muted">IP ' . e($c['last_login_ip']) . '</small>' : '') : 'Never' ?></dd>
                </dl>
            </div>
        </div>
        <div class="card">
            <div class="card-header"><h2>Admin history</h2></div>
            <div class="card-body">
                <?php if ($history): ?>
                <ul class="timeline">
                    <?php foreach ($history as $h): ?>
                    <li><strong><?= e(ucfirst(str_replace(['customer.', '_'], ['', ' '], $h['action']))) ?></strong>
                        <span class="when"><?= e($h['name'] ?? 'System') ?> · <?= e(format_datetime($h['created_at'])) ?></span>
                        <?php if ($h['details']): ?><div><?= e($h['details']) ?></div><?php endif; ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php else: ?>
                <p class="text-muted text-sm mb-0">No admin actions yet.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if ($c['status'] === 'active'): ?>
<div class="modal" id="block-modal" hidden role="dialog" aria-modal="true" aria-labelledby="block-modal-title">
    <div class="modal-backdrop"></div>
    <form class="modal-dialog" method="post" tabindex="-1">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="block">
        <div class="modal-header"><h2 id="block-modal-title">Block customer</h2><button class="icon-btn" type="button" data-modal-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>
        <div class="modal-body">
            <p class="text-sm">The customer is logged out immediately and cannot log in or book. Existing bookings are not changed.</p>
            <label class="form-label" for="block-reason">Reason (internal note)</label>
            <textarea class="form-control" id="block-reason" name="reason" rows="3" maxlength="500"></textarea>
        </div>
        <div class="modal-footer"><button class="btn btn-ghost" type="button" data-modal-close>Cancel</button><button class="btn btn-danger" type="submit">Block customer</button></div>
    </form>
</div>
<?php endif; ?>
<?php include __DIR__ . '/include/footer.php'; ?>
