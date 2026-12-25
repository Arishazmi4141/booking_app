<?php
/**
 * One booking (permission "bookings"): details, customer, provider, location, history, payments, admin note and
 * actions — confirm, cancel (reason), reschedule (?reschedule=1&date=Y-m-d shows the provider's free times,
 * re-validated on save), mark completed / no-show (after the start time).
 * The rules live in functions/booking.php part 3; this page only collects input, logs activity and shows results.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('bookings');

$id = int_param('id');
$b = admin_find_booking($id);
if (!$b) {
    flash('error', 'Booking not found.');
    redirect(admin_url('bookings.php'));
}
$self = admin_url('booking-view.php?id=' . $id);

if (is_post()) {
    verify_csrf();
    $action = post('action');
    $back = $self;
    if (isset(ADMIN_BOOKING_ACTIONS[$action])) {
        $r = admin_update_booking_status($id, $action, admin_id(), post('reason'));
        if ($r['ok']) {
            log_activity('booking.' . $action, 'booking', $id, $b['booking_code'] . (post('reason') !== '' ? ' — ' . post('reason') : ''));
            $done = ['confirm' => 'confirmed', 'cancel' => 'cancelled', 'complete' => 'marked as completed', 'no_show' => 'marked as no-show'][$action];
            flash('success', 'Booking ' . $done . '. The customer has been notified.');
        } else {
            flash('error', $r['message']);
        }
    } elseif ($action === 'reschedule') {
        $date = post('date');
        $r = admin_reschedule_booking($id, $date, post('time'), admin_id(), post('note'));
        if ($r['ok']) {
            log_activity('booking.reschedule', 'booking', $id, $b['booking_code'] . ': ' . $b['start_at'] . ' → ' . $r['start_at']);
            flash('success', 'Booking moved to ' . booking_when_text($r['start_at']) . '. The customer has been notified.');
        } else {
            flash('error', $r['message']);
            $back = $self . '&reschedule=1' . (valid_date($date) ? '&date=' . $date : '');
        }
    } elseif (in_array($action, ['record_payment', 'record_refund', 'void_payment'], true)) {
        $back = $self . '#payments';
        if (!admin_can('payments')) {
            flash('error', 'You do not have permission to record payments.');
        } elseif ($action === 'void_payment') {
            $r = void_payment(int_param('payment_id', 'post'), post('reason'), admin_id());
            if ($r['ok']) {
                log_activity('payment.void', 'payment', (int) $r['payment']['id'], $b['booking_code'] . ': ' . post('reason'));
                flash('success', 'Entry voided. Payment status: ' . PAYMENT_STATUS_LABELS[$r['payment_status']] . '.');
            } else {
                flash('error', $r['message']);
            }
        } else {
            $kind = $action === 'record_refund' ? 'refund' : 'payment';
            $r = record_payment($id, $kind, [
                'amount' => post('amount'), 'method' => post('method'), 'transaction_ref' => post('transaction_ref'),
                'paid_at' => post('paid_at'), 'notes' => post('notes'),
            ], admin_id());
            if ($r['ok']) {
                log_activity('payment.' . $kind, 'payment', $r['payment_id'], $b['booking_code'] . ': ' . money(paise_to_decimal($r['amount'])));
                flash('success', ($kind === 'refund' ? 'Refund' : 'Payment') . ' recorded. Payment status: ' . PAYMENT_STATUS_LABELS[$r['payment_status']] . '. The customer has been notified.');
            } else {
                flash('error', $r['message']);
            }
        }
    } elseif ($action === 'save_note') {
        $note = mb_substr(post('admin_note'), 0, 2000);
        if ($db->updateData('UPDATE bookings SET admin_note = ? WHERE id = ?', [$note !== '' ? $note : null, $id]) !== false) {
            log_activity('booking.note', 'booking', $id, $b['booking_code']);
            flash('success', 'Internal note saved.');
        } else {
            flash('error', 'The note could not be saved. Please try again.');
        }
    } else {
        flash('error', 'Unknown action.');
    }
    redirect($back);
}

$can = [];
foreach (array_merge(array_keys(ADMIN_BOOKING_ACTIONS), ['reschedule']) as $a) {
    $can[$a] = admin_booking_action_check($b, $a);
}

// Reschedule panel (GET ?reschedule=1[&date=]).
$rescheduleOpen = get('reschedule') === '1' && $can['reschedule'][0];
$range = booking_date_range();
$rsDate = valid_date(get('date')) ? get('date') : substr($b['start_at'], 0, 10);
if (!booking_date_allowed($rsDate)) {
    $rsDate = $range['from'];
}
$rsSlots = $rescheduleOpen ? admin_reschedule_slots($b, $rsDate) : [];
$rsFree = count(array_filter($rsSlots, fn($s) => $s['available']));

$history = $db->getAllData(
    "SELECT h.*, a.name AS admin_name FROM booking_status_history h
     LEFT JOIN admins a ON h.changed_by_type = 'admin' AND a.id = h.changed_by_id
     WHERE h.booking_id = ? ORDER BY h.id", [$id]) ?: [];
$payments = $db->getAllData(
    'SELECT p.*, a.name AS admin_name FROM payments p LEFT JOIN admins a ON a.id = p.recorded_by WHERE p.booking_id = ? ORDER BY p.paid_at, p.id', [$id]) ?: [];
$payTotals = booking_payment_totals($id);
$dueNow = max(0, to_paise($b['total_amount']) - $payTotals['net']);
$canPayments = admin_can('payments');
$canPay = $canPayments && $b['status'] !== 'cancelled' && $dueNow > 0;
$canRefund = $canPayments && $payTotals['net'] > 0;
$customerAge = age_from_dob($b['customer_dob']);
$otherActive = (int) $db->getProductCount(
    "SELECT COUNT(*) FROM bookings WHERE customer_id = ? AND id <> ? AND status IN ('pending','confirmed') AND start_at >= NOW()", [$b['customer_id'], $id]);
$started = strtotime($b['start_at']) <= time();
$actionLabels = ['created' => 'Booking created', 'confirmed' => 'Confirmed', 'cancelled' => 'Cancelled', 'rescheduled' => 'Rescheduled',
    'completed' => 'Completed', 'no_show' => 'Marked as no-show', 'payment' => 'Payment updated', 'note' => 'Note'];
$methodLabels = PAYMENT_METHODS;

$pageTitle = 'Booking ' . $b['booking_code'];
$activeMenu = 'bookings';
$breadcrumbs = ['Bookings' => 'bookings.php', $b['booking_code'] => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Booking <span class="code"><?= e($b['booking_code']) ?></span></h1>
        <p><?= booking_status_badge($b['status']) ?> <?= booking_status_badge($b['payment_status'], true) ?>
            <span class="text-muted">Booked <?= e(format_datetime($b['created_at'])) ?></span></p>
    </div>
    <div class="actions">
        <?php if ($can['confirm'][0]): ?>
        <form method="post" data-confirm="Confirm this booking? The customer will be notified.">
            <?= csrf_field() ?><input type="hidden" name="action" value="confirm">
            <button class="btn btn-primary" type="submit"><i class="fa-solid fa-check" aria-hidden="true"></i> Confirm</button>
        </form>
        <?php endif; ?>
        <?php if ($can['reschedule'][0] && !$rescheduleOpen): ?>
        <a class="btn" href="<?= e($self . '&reschedule=1#reschedule') ?>"><i class="fa-regular fa-calendar" aria-hidden="true"></i> Reschedule</a>
        <?php endif; ?>
        <?php if ($can['complete'][0]): ?>
        <form method="post" data-confirm="Mark this booking as completed?">
            <?= csrf_field() ?><input type="hidden" name="action" value="complete">
            <button class="btn btn-success" type="submit"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Completed</button>
        </form>
        <?php endif; ?>
        <?php if ($can['no_show'][0]): ?>
        <form method="post" data-confirm="Mark this booking as a no-show? The customer will be told.">
            <?= csrf_field() ?><input type="hidden" name="action" value="no_show">
            <button class="btn" type="submit"><i class="fa-solid fa-user-slash" aria-hidden="true"></i> No-show</button>
        </form>
        <?php endif; ?>
        <?php if ($can['cancel'][0]): ?>
        <button class="btn btn-outline text-danger" type="button" data-modal-open="cancel-modal"><i class="fa-solid fa-ban" aria-hidden="true"></i> Cancel booking</button>
        <?php endif; ?>
    </div>
</div>

<?php if (in_array($b['status'], ACTIVE_BOOKING_STATUSES, true)): ?>
    <?php if (!(int) $b['provider_visible']): ?>
    <div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div class="alert-body"><strong>The provider is not live</strong> (status: <?= e($b['provider_status']) ?><?= (int) $b['provider_active'] ? '' : ', inactive' ?>). This booking cannot be confirmed or moved — cancel it and tell the customer.</div></div>
    <?php endif; ?>
    <?php if ($b['customer_status'] !== 'active'): ?>
    <div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div class="alert-body"><strong>The customer account is blocked.</strong> Cancel this booking.</div></div>
    <?php endif; ?>
    <?php if ($b['status'] === 'pending' && $started): ?>
    <div class="alert alert-info"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div class="alert-body">The start time has passed but the booking was never confirmed. Confirm it first if it took place, otherwise cancel it.</div></div>
    <?php elseif ($b['status'] === 'confirmed' && !$started): ?>
    <p class="text-sm text-muted">Completed / no-show can be recorded after the start time (<?= e(format_datetime($b['start_at'])) ?>).</p>
    <?php endif; ?>
<?php endif; ?>

<div class="detail-grid">
    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Booking</h2></div>
            <div class="card-body">
                <dl class="dl">
                    <dt>Service</dt><dd><?= e($b['service_name']) ?> (<?= e(duration_text((int) $b['duration_min'])) ?>)</dd>
                    <dt>Date</dt><dd><?= e(format_date($b['start_at'], 'l, j F Y')) ?></dd>
                    <dt>Time</dt><dd><?= e(format_time($b['start_at'], 'g:i A')) ?> – <?= e(format_time($b['end_at'], 'g:i A')) ?></dd>
                    <dt>Price</dt><dd><?= e(money($b['price'])) ?><?= (float) $b['total_amount'] !== (float) $b['price'] ? ' · total ' . e(money($b['total_amount'])) : '' ?> <small class="text-muted"><?= e($b['currency']) ?></small></dd>
                    <?php if ($b['confirmed_at']): ?><dt>Confirmed</dt><dd><?= e(format_datetime($b['confirmed_at'])) ?></dd><?php endif; ?>
                    <?php if ($b['completed_at']): ?><dt>Completed</dt><dd><?= e(format_datetime($b['completed_at'])) ?></dd><?php endif; ?>
                    <?php if ($b['cancelled_at']): ?><dt>Cancelled</dt><dd><?= e(format_datetime($b['cancelled_at'])) ?> by <?= e($b['cancelled_by'] === 'admin' ? 'staff' : 'the customer') ?><?php if ($b['cancel_reason']): ?><br><small class="text-muted"><?= e($b['cancel_reason']) ?></small><?php endif; ?></dd><?php endif; ?>
                    <dt>Customer note</dt><dd class="pre-line"><?= $b['customer_note'] !== null && $b['customer_note'] !== '' ? e($b['customer_note']) : '<span class="text-muted">—</span>' ?></dd>
                </dl>
            </div>
        </div>

        <?php if ($rescheduleOpen): ?>
        <div class="card" id="reschedule">
            <div class="card-header"><h2>Reschedule</h2><a class="btn btn-ghost btn-sm" href="<?= e($self) ?>">Close</a></div>
            <div class="card-body">
                <p class="text-sm text-muted">Same provider, service, duration, price and location. Only the provider's free times are offered — the same rules as a new booking (working hours, time off, <?= (int) booking_rules()['lead'] ?> h notice, buffer). The customer is notified.</p>
                <form class="filter-bar" method="get" action="<?= e(admin_url('booking-view.php')) ?>">
                    <input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="reschedule" value="1">
                    <div class="form-group">
                        <label class="form-label" for="rs-date">New date</label>
                        <input class="form-control" type="date" id="rs-date" name="date" value="<?= e($rsDate) ?>" min="<?= e($range['from']) ?>" max="<?= e($range['to']) ?>" required>
                    </div>
                    <div class="filter-actions"><button class="btn" type="submit">Show times</button></div>
                </form>
                <form method="post" data-loading>
                    <?= csrf_field() ?><input type="hidden" name="action" value="reschedule"><input type="hidden" name="date" value="<?= e($rsDate) ?>">
                    <fieldset>
                        <legend class="form-label"><?= e(format_date($rsDate, 'l, j F Y')) ?> — <?= (int) $rsFree ?> free time<?= $rsFree === 1 ? '' : 's' ?></legend>
                        <?php if ($rsSlots): ?>
                        <div class="slot-grid">
                            <?php foreach ($rsSlots as $s):
                                $current = $s['start_at'] === $b['start_at'];
                                $off = !$s['available'] || $current;
                            ?>
                            <label class="slot slot-radio<?= $off ? ' is-unavailable' : '' ?>"<?= $current ? ' title="Current time"' : '' ?>>
                                <input class="sr-only" type="radio" name="time" value="<?= e($s['time']) ?>" <?= $off ? 'disabled' : '' ?> required>
                                <?= e($s['label']) ?><?= $current ? ' <small>(now)</small>' : '' ?>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="slot-legend"><span><i></i> Free</span><span><i class="lg-unavailable"></i> Taken / current</span></div>
                        <?php else: ?>
                        <p class="text-sm text-muted mb-0">The provider has no bookable times on this date (day off, fully booked, too soon or outside the booking window). Try another date.</p>
                        <?php endif; ?>
                    </fieldset>
                    <?php if ($rsFree): ?>
                    <div class="form-group mt-4">
                        <label class="form-label" for="rs-note">Message to the customer <span class="text-muted">(optional)</span></label>
                        <input class="form-control" id="rs-note" name="note" maxlength="300" placeholder="e.g. The companion is unavailable at the original time">
                    </div>
                    <button class="btn btn-primary" type="submit"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i> Move booking</button>
                    <?php endif; ?>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header"><h2>Location</h2><span class="badge"><?= $b['location_type'] === 'company' ? 'Company branch' : "Customer's address" ?></span></div>
            <div class="card-body">
                <?php if ($b['branch_name']): ?><p class="mb-2"><strong><?= e($b['branch_name']) ?></strong><?= $b['branch_phone'] ? ' · ' . e($b['branch_phone']) : '' ?></p><?php endif; ?>
                <p class="mb-2"><?= e($b['address_text']) ?></p>
                <?php if ($b['address_instructions']): ?><p class="text-sm text-muted pre-line mb-2"><strong>Directions:</strong> <?= e($b['address_instructions']) ?></p><?php endif; ?>
                <?php if ($b['latitude'] !== null && $b['longitude'] !== null): ?>
                <a class="btn btn-sm btn-ghost" href="<?= e('https://www.openstreetmap.org/?mlat=' . (float) $b['latitude'] . '&mlon=' . (float) $b['longitude'] . '#map=17/' . (float) $b['latitude'] . '/' . (float) $b['longitude']) ?>" target="_blank" rel="noopener noreferrer"><i class="fa-solid fa-map-location-dot" aria-hidden="true"></i> Open map</a>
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
                        <?php if ($h['from_status'] !== $h['to_status']): ?> — <?= e(strtolower(BOOKING_STATUS_LABELS[$h['to_status']] ?? $h['to_status'])) ?><?php endif; ?>
                        <span class="when"><?= e(format_datetime($h['created_at'])) ?> · <?= e(match ($h['changed_by_type']) { 'admin' => $h['admin_name'] ?? 'Staff (removed)', 'customer' => 'Customer', default => 'System' }) ?></span>
                        <?php if ($h['note']): ?><div class="text-sm"><?= e($h['note']) ?></div><?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </div>

    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Customer</h2><?php if (admin_can('customers')): ?><a class="btn btn-ghost btn-sm" href="<?= e(admin_url('customer-view.php?id=' . (int) $b['customer_id'])) ?>">Profile</a><?php endif; ?></div>
            <div class="card-body">
                <dl class="dl">
                    <dt>Name</dt><dd><?= e($b['full_name']) ?><?= $b['customer_status'] !== 'active' ? ' ' . '<span class="badge badge-dot status-' . e($b['customer_status']) . '">' . e(ucfirst($b['customer_status'])) . '</span>' : '' ?></dd>
                    <dt>Phone</dt><dd><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $b['customer_phone'])) ?>"><?= e($b['customer_phone']) ?></a></dd>
                    <dt>Email</dt><dd><a href="mailto:<?= e($b['customer_email']) ?>"><?= e($b['customer_email']) ?></a></dd>
                    <dt>Age</dt><dd><?= $customerAge !== null ? (int) $customerAge : '—' ?></dd>
                    <dt>Other upcoming</dt><dd><a href="<?= e(admin_url('bookings.php?customer=' . (int) $b['customer_id'])) ?>"><?= (int) $otherActive ?> booking<?= $otherActive === 1 ? '' : 's' ?></a></dd>
                </dl>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2>Provider</h2><?php if (admin_can('providers')): ?><a class="btn btn-ghost btn-sm" href="<?= e(admin_url('provider-view.php?id=' . (int) $b['provider_id'])) ?>">Profile</a><?php endif; ?></div>
            <div class="card-body">
                <dl class="dl">
                    <dt>Name</dt><dd><?= e($b['display_name']) ?> <?= (int) $b['provider_visible'] ? '<span class="badge badge-dot status-approved">Live</span>' : '<span class="badge badge-dot status-suspended">Not live</span>' ?></dd>
                    <?php if ($b['provider_phone']): ?><dt>Phone</dt><dd><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $b['provider_phone'])) ?>"><?= e($b['provider_phone']) ?></a></dd><?php endif; ?>
                    <?php if ($b['provider_city']): ?><dt>City</dt><dd><?= e($b['provider_city']) ?></dd><?php endif; ?>
                    <dt>Schedule</dt><dd><a href="<?= e(admin_url('calendar.php?provider=' . (int) $b['provider_id'])) ?>">Calendar</a> · <a href="<?= e(admin_url('bookings.php?provider=' . (int) $b['provider_id'] . '&sort=start_asc')) ?>">Bookings</a></dd>
                </dl>
            </div>
        </div>

        <div class="card" id="payments">
            <div class="card-header"><h2>Payments</h2><?= booking_status_badge($b['payment_status'], true) ?></div>
            <div class="card-body">
                <?php if ($payments): ?>
                <ul class="list-plain">
                    <?php foreach ($payments as $p): ?>
                    <li class="list-row payment-row<?= $p['status'] === 'failed' ? ' is-void' : '' ?>">
                        <span class="grow"><strong><?= $p['status'] === 'refunded' ? '−' : '' ?><?= e(money($p['amount'])) ?></strong> · <?= e($methodLabels[$p['method']] ?? $p['method']) ?><?= $p['transaction_ref'] ? ' · ' . e($p['transaction_ref']) : '' ?>
                            <small><?= e(format_datetime($p['paid_at'])) ?><?= $p['admin_name'] ? ' · ' . e($p['admin_name']) : '' ?></small>
                            <?php if ($p['notes']): ?><small class="pre-line"><?= e($p['notes']) ?></small><?php endif; ?></span>
                        <span class="badge badge-dot status-<?= e($p['status']) ?>"><?= e(PAYMENT_ROW_LABELS[$p['status']] ?? $p['status']) ?></span>
                        <?php if ($canPayments && $p['status'] !== 'failed'): ?>
                        <details class="inline-action">
                            <summary class="btn btn-ghost btn-sm">Void</summary>
                            <form method="post" data-loading>
                                <?= csrf_field() ?><input type="hidden" name="action" value="void_payment"><input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>">
                                <label class="form-label" for="void-<?= (int) $p['id'] ?>">Why is this entry wrong?</label>
                                <input class="form-control" id="void-<?= (int) $p['id'] ?>" name="reason" minlength="3" maxlength="300" required placeholder="e.g. Entered twice / payment bounced">
                                <button class="btn btn-sm btn-danger mt-2" type="submit">Void entry</button>
                            </form>
                        </details>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
                <dl class="dl dl-compact mt-3">
                    <dt>Total</dt><dd><?= e(money($b['total_amount'])) ?></dd>
                    <dt>Paid</dt><dd><?= e(money(paise_to_decimal($payTotals['paid']))) ?><?= $payTotals['refunded'] ? ' · refunded ' . e(money(paise_to_decimal($payTotals['refunded']))) : '' ?></dd>
                    <dt>Balance due</dt><dd><strong><?= e(money(paise_to_decimal($b['status'] === 'cancelled' ? 0 : $dueNow))) ?></strong></dd>
                </dl>

                <?php if ($canPay || $canRefund): ?>
                <details class="payment-form mt-3"<?= $canPay && $b['status'] === 'completed' ? ' open' : '' ?>>
                    <summary class="btn btn-sm"><i class="fa-solid fa-plus" aria-hidden="true"></i> Record <?= $canPay ? 'payment' : '' ?><?= $canPay && $canRefund ? ' / ' : '' ?><?= $canRefund ? 'refund' : '' ?></summary>
                    <form method="post" class="mt-3" data-loading>
                        <?= csrf_field() ?>
                        <fieldset class="form-group">
                            <legend class="form-label">Type</legend>
                            <div class="cluster">
                                <?php if ($canPay): ?><label class="check"><input type="radio" name="action" value="record_payment" checked> <span>Payment received</span></label><?php endif; ?>
                                <?php if ($canRefund): ?><label class="check"><input type="radio" name="action" value="record_refund" <?= $canPay ? '' : 'checked' ?>> <span>Refund given</span></label><?php endif; ?>
                            </div>
                        </fieldset>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label" for="pay-amount">Amount (<?= e(setting('currency_symbol', '₹')) ?>)</label>
                                <input class="form-control" id="pay-amount" name="amount" inputmode="decimal" pattern="[0-9]{1,8}(\.[0-9]{1,2})?" required value="<?= e(paise_to_decimal($canPay ? $dueNow : $payTotals['net'])) ?>">
                                <p class="form-help">Due <?= e(money(paise_to_decimal($dueNow))) ?> · refundable <?= e(money(paise_to_decimal(max(0, $payTotals['net'])))) ?></p>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="pay-method">Method</label>
                                <select class="form-select" id="pay-method" name="method" required>
                                    <?php foreach (PAYMENT_METHODS as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label" for="pay-ref">Reference <span class="text-muted">(optional)</span></label>
                                <input class="form-control" id="pay-ref" name="transaction_ref" maxlength="100" placeholder="UPI / bank / card reference">
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="pay-at">Date &amp; time</label>
                                <input class="form-control" type="datetime-local" id="pay-at" name="paid_at" required value="<?= e(date('Y-m-d\TH:i')) ?>" max="<?= e(date('Y-m-d\TH:i', time() + 300)) ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="pay-notes">Note <span class="text-muted">(staff only)</span></label>
                            <input class="form-control" id="pay-notes" name="notes" maxlength="500">
                        </div>
                        <p class="text-sm text-muted">The customer gets a message about the payment or refund.</p>
                        <button class="btn btn-primary btn-sm" type="submit">Save</button>
                    </form>
                </details>
                <?php elseif (!$canPayments): ?>
                <p class="text-sm text-muted mb-0">Payments are recorded by staff with the Payments permission.</p>
                <?php elseif ($b['status'] === 'cancelled' && !$payTotals['net']): ?>
                <p class="text-sm text-muted mb-0">Cancelled booking — nothing to collect or refund.</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2>Internal note</h2></div>
            <form class="card-body" method="post">
                <?= csrf_field() ?><input type="hidden" name="action" value="save_note">
                <label class="sr-only" for="admin_note">Internal note</label>
                <textarea class="form-control" id="admin_note" name="admin_note" rows="4" maxlength="2000" placeholder="Only staff can see this note."><?= e((string) $b['admin_note']) ?></textarea>
                <button class="btn btn-sm mt-3" type="submit">Save note</button>
            </form>
        </div>
    </div>
</div>

<?php if ($can['cancel'][0]): ?>
<div class="modal" id="cancel-modal" hidden role="dialog" aria-modal="true" aria-labelledby="cancel-modal-title">
    <div class="modal-backdrop"></div>
    <form class="modal-dialog" method="post" tabindex="-1" data-loading>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="cancel">
        <div class="modal-header"><h2 id="cancel-modal-title">Cancel booking <?= e($b['booking_code']) ?></h2><button class="icon-btn" type="button" data-modal-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>
        <div class="modal-body">
            <p class="text-sm">The time becomes free again and the customer is notified with your reason. This cannot be undone.</p>
            <label class="form-label" for="cancel-reason">Reason <span class="text-danger">*</span> <span class="text-muted">(the customer sees this)</span></label>
            <textarea class="form-control" id="cancel-reason" name="reason" rows="3" minlength="3" maxlength="500" required></textarea>
        </div>
        <div class="modal-footer"><button class="btn btn-ghost" type="button" data-modal-close>Keep booking</button><button class="btn btn-danger" type="submit">Cancel booking</button></div>
    </form>
</div>
<?php endif; ?>
<?php include __DIR__ . '/include/footer.php'; ?>
