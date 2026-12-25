<?php
/**
 * Booking calendar (permission "bookings"): FullCalendar (libs/fullcalendar, v6 standard bundle — its CSS is built in)
 * with month / week / day / list views. Events come from ajax/calendar-events.php; clicking one opens booking-view.php.
 * Filters: provider, which statuses. Without JavaScript the page links to the bookings list instead.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('bookings');

$providers = $db->getAllData('SELECT id, display_name FROM providers ORDER BY display_name') ?: [];
$providerId = int_param('provider');
$providerIds = array_map('intval', array_column($providers, 'id'));
if (!in_array($providerId, $providerIds, true)) {
    $providerId = 0;
}

$pageTitle = 'Calendar';
$breadcrumbs = ['Bookings' => 'bookings.php', 'Calendar' => null];
$extraJs = ['libs/fullcalendar/index.global.min.js', ADMIN_DIR . '/js/calendar.js'];
$pageData = [
    'eventsUrl' => admin_url('ajax/calendar-events.php'),
    'now'       => date('Y-m-d\TH:i:s'),   // server time (Asia/Kolkata) — the calendar shows wall-clock times as stored
];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Calendar</h1>
        <p>All bookings by day and time. Click a booking to open it.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(admin_url('bookings.php?sort=start_asc&from=' . date('Y-m-d'))) ?>"><i class="fa-solid fa-list" aria-hidden="true"></i> List of upcoming</a>
    </div>
</div>

<form class="filter-bar calendar-filters" method="get" data-calendar-filters>
    <div class="form-group">
        <label class="form-label" for="cal-provider">Provider</label>
        <select class="form-select" id="cal-provider" name="provider">
            <option value="">All providers</option>
            <?php foreach ($providers as $p): ?>
            <option value="<?= (int) $p['id'] ?>" <?= $providerId === (int) $p['id'] ? 'selected' : '' ?>><?= e($p['display_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-group">
        <label class="form-label" for="cal-show">Show</label>
        <select class="form-select" id="cal-show" name="show">
            <option value="active">Pending &amp; confirmed</option>
            <option value="done">+ completed &amp; no-show</option>
            <option value="all">Everything (incl. cancelled)</option>
        </select>
    </div>
    <div class="calendar-legend" aria-hidden="true">
        <?php foreach (BOOKING_STATUS_LABELS as $key => $label): ?>
        <span><i class="ev-<?= e($key) ?>"></i><?= e($label) ?></span>
        <?php endforeach; ?>
    </div>
</form>

<div class="card">
    <div class="card-body">
        <div id="booking-calendar" class="booking-calendar" data-booking-calendar></div>
        <noscript><p>The calendar needs JavaScript. Use the <a href="<?= e(admin_url('bookings.php')) ?>">bookings list</a> instead.</p></noscript>
    </div>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
