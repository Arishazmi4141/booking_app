<?php
/** Booking confirmation page: code, status, summary. Only the customer who owns the booking can open it. */
require_once __DIR__ . '/config/config.php';
require_customer();

$b = find_customer_booking(customer_id(), get('code'));
if (!$b) {
    not_found();
}

$pageTitle = 'Booking ' . $b['booking_code'];
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="section">
    <div class="container container-narrow">
        <div class="card card-body text-center">
            <div class="success-icon"><i class="fa-solid fa-check" aria-hidden="true"></i></div>
            <h1 class="h2"><?= $b['status'] === 'confirmed' ? 'Your booking is confirmed' : 'Booking received' ?></h1>
            <p class="text-muted"><?= $b['status'] === 'confirmed'
                ? 'Everything is set. We have sent the details to your email.'
                : 'Thank you! Our team will confirm it shortly — you will see the status change in My bookings and get a notification.' ?></p>
            <p class="text-muted mb-2">Your booking code</p>
            <span class="booking-code"><?= e($b['booking_code']) ?></span>
            <div class="mt-4"><?= booking_status_badge($b['status']) ?></div>
        </div>

        <div class="summary-card mt-5">
            <div class="summary-head">
                <img src="<?= e(upload_url($b['provider_photo'])) ?>" alt="" width="56" height="56">
                <div><strong><?= e($b['display_name']) ?></strong><span class="text-xs text-muted"><?= e($b['service_name']) ?> · <?= e(duration_text((int) $b['duration_min'])) ?></span></div>
            </div>
            <ul class="summary-list">
                <li><span>Date</span><span><?= e(format_date($b['start_at'], 'l j F Y')) ?></span></li>
                <li><span>Time</span><span><?= e(format_time($b['start_at'], 'g:i A')) ?> – <?= e(format_time($b['end_at'], 'g:i A')) ?></span></li>
                <li><span>Location</span><span><?= e($b['address_text']) ?></span></li>
            </ul>
            <div class="summary-total"><span class="fw-600">Total</span><span class="price"><?= e(money($b['total_amount'])) ?></span></div>
        </div>

        <div class="cluster justify-center mt-5">
            <a class="btn btn-primary" href="<?= e(url('booking-details.php?code=' . urlencode($b['booking_code']))) ?>">View booking</a>
            <a class="btn btn-outline" href="<?= e(url('my-bookings.php')) ?>">My bookings</a>
        </div>
        <p class="text-center text-sm text-muted mt-4">Free cancellation up to <?= (int) setting('cancellation_cutoff_hours', '6') ?> hours before the start, from the booking page.</p>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
