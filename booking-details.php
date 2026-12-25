<?php
/**
 * One booking of the logged-in customer (booking-details.php?code=…): details, location, status history, payments,
 * cancel (within the cancellation policy), printable receipt, report link.
 * Ownership: find_customer_booking() always adds AND customer_id = ? — another customer's code is a plain 404.
 */
require_once __DIR__ . '/config/config.php';
require_customer();

$cid = customer_id();
$b = find_customer_booking($cid, get('code'));
if (!$b) {
    not_found();
}
$self = 'booking-details.php?code=' . urlencode($b['booking_code']);
$cancelError = '';

if (is_post()) {
    verify_csrf();
    if (post('action') === 'cancel') {
        $result = customer_cancel_booking($cid, (int) $b['id'], post('reason'));
        if ($result['ok']) {
            flash('success', 'Your booking ' . $b['booking_code'] . ' has been cancelled.');
            redirect($self);
        }
        $cancelError = $result['message'];
        $b = find_customer_booking($cid, $b['booking_code']);
    }
}

[$canCancel, $cancelWhy] = booking_cancel_check($b);
$history = $db->getAllData('SELECT action, from_status, to_status, note, changed_by_type, created_at FROM booking_status_history WHERE booking_id = ? ORDER BY id', [$b['id']]) ?: [];
$payments = $db->getAllData("SELECT amount, method, status, paid_at FROM payments WHERE booking_id = ? AND status <> 'failed' ORDER BY paid_at, id", [$b['id']]) ?: [];   // voided entries are staff-only
$paid = 0.0;
foreach ($payments as $p) {
    $paid += $p['status'] === 'paid' ? (float) $p['amount'] : ($p['status'] === 'refunded' ? -(float) $p['amount'] : 0);
}
$providerVisible = (bool) find_visible_provider($b['provider_id']);
$actionLabels = ['created' => 'Booking created', 'confirmed' => 'Confirmed', 'cancelled' => 'Cancelled', 'rescheduled' => 'Rescheduled',
    'completed' => 'Completed', 'no_show' => 'Marked as no-show', 'payment' => 'Payment updated', 'note' => 'Note added'];
$byLabels = ['customer' => 'by you', 'admin' => 'by our team', 'system' => 'automatically'];
$methodLabels = ['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'online' => 'Online'];

$pageTitle = 'Booking ' . $b['booking_code'];
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container">
        <nav class="breadcrumb no-print" aria-label="Breadcrumb">
            <a href="<?= e(url('my-bookings.php')) ?>">My bookings</a><span aria-hidden="true">/</span><span aria-current="page"><?= e($b['booking_code']) ?></span>
        </nav>
        <div class="split">
            <div>
                <h1 class="mb-2">Booking <?= e($b['booking_code']) ?></h1>
                <div class="cluster"><?= booking_status_badge($b['status']) ?> <?= booking_status_badge($b['payment_status'], true) ?></div>
            </div>
            <div class="cluster no-print">
                <button class="btn btn-outline" type="button" data-print><i class="fa-solid fa-print" aria-hidden="true"></i> Print receipt</button>
                <a class="btn btn-ghost" href="<?= e(url('report.php?booking=' . (int) $b['id'])) ?>"><i class="fa-solid fa-flag" aria-hidden="true"></i> Report a problem</a>
            </div>
        </div>
    </div>
</section>

<section class="section pt-0">
    <div class="container layout-sidebar">
        <div class="stack">
            <?php if ($cancelError): ?>
            <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($cancelError) ?></div></div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header"><h2>Booking details</h2></div>
                <div class="card-body">
                    <div class="summary-head booking-provider">
                        <img src="<?= e(upload_url($b['provider_photo'])) ?>" alt="" width="56" height="56">
                        <div>
                            <?php if ($providerVisible): ?>
                            <strong><a href="<?= e(url('provider.php?slug=' . urlencode($b['provider_slug']))) ?>"><?= e($b['display_name']) ?></a></strong>
                            <?php else: ?>
                            <strong><?= e($b['display_name']) ?></strong>
                            <?php endif; ?>
                            <span class="text-xs text-muted"><?= e($b['service_name']) ?> · <?= e(duration_text((int) $b['duration_min'])) ?></span>
                        </div>
                    </div>
                    <ul class="summary-list p-0 mt-3">
                        <li><span>Date</span><span><?= e(format_date($b['start_at'], 'l j F Y')) ?></span></li>
                        <li><span>Time</span><span><?= e(format_time($b['start_at'], 'g:i A')) ?> – <?= e(format_time($b['end_at'], 'g:i A')) ?></span></li>
                        <li><span>Booked on</span><span><?= e(format_datetime($b['created_at'], 'j M Y, g:i A')) ?></span></li>
                        <?php if ($b['customer_note']): ?><li><span>Your note</span><span class="pre-line"><?= e($b['customer_note']) ?></span></li><?php endif; ?>
                        <?php if ($b['status'] === 'cancelled'): ?>
                        <li><span>Cancelled</span><span><?= e(format_datetime($b['cancelled_at'], 'j M Y, g:i A')) ?> <?= $b['cancelled_by'] === 'customer' ? 'by you' : 'by our team' ?></span></li>
                        <?php if ($b['cancel_reason']): ?><li><span>Reason</span><span><?= e($b['cancel_reason']) ?></span></li><?php endif; ?>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h2><?= $b['location_type'] === 'company' ? 'Meeting at our branch' : 'Meeting at your address' ?></h2></div>
                <div class="card-body">
                    <address class="booking-address"><?= e($b['address_text']) ?></address>
                    <?php if ($b['address_instructions']): ?><p class="text-sm text-muted mt-2 mb-0"><strong>Directions:</strong> <?= e($b['address_instructions']) ?></p><?php endif; ?>
                    <?php if ($b['location_type'] === 'company' && $b['branch_phone']): ?><p class="text-sm mt-2 mb-0"><i class="fa-solid fa-phone" aria-hidden="true"></i> <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $b['branch_phone'])) ?>"><?= e($b['branch_phone']) ?></a></p><?php endif; ?>
                    <?php if ($b['latitude'] !== null && $b['longitude'] !== null): ?>
                    <a class="btn btn-sm btn-ghost mt-3 no-print" href="<?= e('https://www.openstreetmap.org/?mlat=' . (float) $b['latitude'] . '&mlon=' . (float) $b['longitude'] . '#map=17/' . (float) $b['latitude'] . '/' . (float) $b['longitude']) ?>" target="_blank" rel="noopener noreferrer"><i class="fa-solid fa-map-location-dot" aria-hidden="true"></i> Open map</a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h2>Status history</h2></div>
                <div class="card-body">
                    <ul class="timeline">
                        <?php foreach ($history as $h): ?>
                        <li>
                            <strong><?= e($actionLabels[$h['action']] ?? ucfirst($h['action'])) ?></strong>
                            <?php if ($h['action'] === 'created'): ?> — <?= e(strtolower(BOOKING_STATUS_LABELS[$h['to_status']] ?? $h['to_status'])) ?><?php endif; ?>
                            <span class="when"><?= e(format_datetime($h['created_at'], 'j M Y, g:i A')) ?> · <?= e($byLabels[$h['changed_by_type']] ?? '') ?></span>
                            <?php if ($h['note'] && $h['changed_by_type'] !== 'admin'): ?><span class="when"><?= e($h['note']) ?></span><?php endif; ?>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>

        <aside class="stack">
            <div class="summary-card">
                <ul class="summary-list">
                    <li><span>Service</span><span><?= e($b['service_name']) ?></span></li>
                    <li><span>Price</span><span><?= e(money($b['price'])) ?></span></li>
                    <li><span>Payment</span><span><?= e(PAYMENT_STATUS_LABELS[$b['payment_status']] ?? $b['payment_status']) ?></span></li>
                    <?php foreach ($payments as $p): ?>
                    <li><span><?= e(format_date($p['paid_at'], 'j M')) ?> · <?= e($methodLabels[$p['method']] ?? $p['method']) ?><?= $p['status'] !== 'paid' ? ' (' . e($p['status']) . ')' : '' ?></span><span><?= $p['status'] === 'refunded' ? '−' : '' ?><?= e(money($p['amount'])) ?></span></li>
                    <?php endforeach; ?>
                    <?php if ($payments): ?><li><span>Paid so far</span><span><?= e(money(max(0, $paid))) ?></span></li><?php endif; ?>
                </ul>
                <div class="summary-total"><span class="fw-600">Total</span><span class="price"><?= e(money($b['total_amount'])) ?></span></div>
            </div>

            <?php if (in_array($b['status'], ACTIVE_BOOKING_STATUSES, true)): ?>
            <div class="card card-body no-print">
                <h2 class="h4">Cancel this booking</h2>
                <?php if ($canCancel): ?>
                <p class="text-sm text-muted">Free cancellation until <?= e(format_datetime(date('Y-m-d H:i:s', strtotime($b['start_at']) - (int) setting('cancellation_cutoff_hours', '6') * 3600), 'D j M, g:i A')) ?>.</p>
                <form method="post" action="<?= e(url($self)) ?>" data-confirm="Cancel booking <?= e($b['booking_code']) ?>? This cannot be undone." data-loading>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel">
                    <div class="form-group">
                        <label class="form-label" for="reason">Reason <span class="text-muted text-xs">(optional)</span></label>
                        <textarea class="form-control" id="reason" name="reason" rows="2" maxlength="500"></textarea>
                    </div>
                    <button class="btn btn-danger btn-block" type="submit">Cancel booking</button>
                </form>
                <?php else: ?>
                <p class="text-sm text-muted mb-0"><?= e($cancelWhy) ?> <a href="<?= e(url('contact.php')) ?>">Contact us</a></p>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <p class="print-only text-sm">Receipt printed <?= e(date('j M Y, g:i A')) ?> · <?= e(setting('site_name', 'Booking App')) ?></p>
        </aside>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
