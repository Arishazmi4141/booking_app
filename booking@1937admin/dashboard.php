<?php
/**
 * Admin dashboard: live counts, 30-day charts (new bookings, net revenue), today's schedule, latest bookings.
 * Revenue = payments − refunds by payment date (same definition as reports.php — see functions/reports.php).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_once __DIR__ . '/functions/reports.php';
require_permission('dashboard');

$today = date('Y-m-d');
$monthStart = date('Y-m-01');

$netSql = "SELECT COALESCE(SUM(CASE status WHEN 'paid' THEN amount WHEN 'refunded' THEN -amount END), 0) FROM payments WHERE status IN ('paid','refunded')";
$stats = [
    'customers'        => $db->getProductCount('SELECT COUNT(*) FROM customers'),
    'providers'        => $db->getProductCount('SELECT COUNT(*) FROM providers'),
    'providers_live'   => $db->getProductCount('SELECT COUNT(*) FROM providers p WHERE ' . visible_providers_sql('p')),
    'pending'          => $db->getProductCount("SELECT COUNT(*) FROM providers WHERE status = 'pending'"),
    'bookings'         => $db->getProductCount('SELECT COUNT(*) FROM bookings'),
    'today'            => $db->getProductCount("SELECT COUNT(*) FROM bookings WHERE DATE(start_at) = ? AND status IN ('pending','confirmed','completed')", [$today]),
    'upcoming'         => $db->getProductCount("SELECT COUNT(*) FROM bookings WHERE start_at > NOW() AND status IN ('pending','confirmed')"),
    'awaiting'         => $db->getProductCount("SELECT COUNT(*) FROM bookings WHERE status = 'pending'"),
    'completed'        => $db->getProductCount("SELECT COUNT(*) FROM bookings WHERE status = 'completed'"),
    'cancelled'        => $db->getProductCount("SELECT COUNT(*) FROM bookings WHERE status = 'cancelled'"),
    'revenue_today'    => (float) $db->getValue($netSql . ' AND paid_at >= ?', [$today . ' 00:00:00']),
    'revenue_month'    => (float) $db->getValue($netSql . ' AND paid_at >= ?', [$monthStart . ' 00:00:00']),
    'revenue_total'    => (float) $db->getValue($netSql),
    'open_reports'     => $db->getProductCount("SELECT COUNT(*) FROM safety_reports WHERE status IN ('open','reviewing')"),
];

$todaySchedule = $db->getAllData(
    "SELECT b.id, b.booking_code, b.start_at, b.end_at, b.status, b.service_name, p.display_name, c.full_name
       FROM bookings b
       JOIN providers p ON p.id = b.provider_id
       JOIN customers c ON c.id = b.customer_id
      WHERE DATE(b.start_at) = ? AND b.status IN ('pending','confirmed','completed')
      ORDER BY b.start_at
      LIMIT 12",
    [$today]
) ?: [];

$latest = $db->getAllData(
    "SELECT b.id, b.booking_code, b.start_at, b.status, b.payment_status, b.total_amount, b.service_name,
            p.display_name, c.full_name
       FROM bookings b
       JOIN providers p ON p.id = b.provider_id
       JOIN customers c ON c.id = b.customer_id
      ORDER BY b.created_at DESC
      LIMIT 8"
) ?: [];

// 30-day charts (today included).
$chartFrom = date('Y-m-d', strtotime('-29 days'));
$newBookings = report_new_bookings($chartFrom, $today);
$revenueDays = report_revenue($chartFrom, $today);
$dayLabel = fn($d) => date('j M', strtotime($d));
$bookingPoints = [];
$revenuePoints = [];
foreach ($newBookings as $d => $n) {
    $bookingPoints[$dayLabel($d)] = $n;
    $revenuePoints[$dayLabel($d)] = $revenueDays[$d]['net'];
}

$admin = current_admin();
$canBookings = admin_can('bookings');
/** Booking code, linked to the booking when the admin may open bookings. */
$codeLink = function ($b) use ($canBookings) {
    return $canBookings
        ? '<a class="code" href="' . e(admin_url('booking-view.php?id=' . (int) $b['id'])) . '">' . e($b['booking_code']) . '</a>'
        : '<span class="code">' . e($b['booking_code']) . '</span>';
};
$pageTitle = 'Dashboard';
$menuBadges = ['providers' => $stats['pending'], 'safety' => $stats['open_reports']];
$extraJs = ['libs/chart.js/chart.min.js', ADMIN_DIR . '/js/charts.js'];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Hello, <?= e(strtok($admin['name'], ' ')) ?></h1>
        <p><?= e(format_date($today)) ?> · Here is what is happening today.</p>
    </div>
</div>

<div class="stat-grid">
    <div class="stat-card"><span class="stat-icon"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i></span>
        <div><div class="stat-label">Today's bookings</div><div class="stat-value"><?= (int) $stats['today'] ?></div>
        <div class="stat-note"><?= (int) $stats['upcoming'] ?> upcoming · <?= (int) $stats['awaiting'] ?> awaiting confirmation</div></div>
        <?php if ($canBookings): ?><a class="stat-link" href="<?= e(admin_url('bookings.php?status=pending&sort=start_asc')) ?>" aria-label="View bookings awaiting confirmation"><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a><?php endif; ?></div>
    <div class="stat-card"><span class="stat-icon is-gold"><i class="fa-solid fa-indian-rupee-sign" aria-hidden="true"></i></span>
        <div><div class="stat-label">Revenue this month</div><div class="stat-value"><?= e(money($stats['revenue_month'])) ?></div>
        <div class="stat-note">Today <?= e(money($stats['revenue_today'])) ?> · Total <?= e(money($stats['revenue_total'])) ?></div></div></div>
    <div class="stat-card"><span class="stat-icon is-success"><i class="fa-solid fa-user-check" aria-hidden="true"></i></span>
        <div><div class="stat-label">Live providers</div><div class="stat-value"><?= (int) $stats['providers_live'] ?></div>
        <div class="stat-note">of <?= (int) $stats['providers'] ?> total · <?= (int) $stats['customers'] ?> customers</div></div></div>
    <div class="stat-card"><span class="stat-icon is-warning"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i></span>
        <div><div class="stat-label">Pending approvals</div><div class="stat-value"><?= (int) $stats['pending'] ?></div>
        <div class="stat-note"><?= (int) $stats['open_reports'] ?> open safety report<?= $stats['open_reports'] === 1 ? '' : 's' ?></div></div>
        <?php if (admin_can('providers')): ?><a class="stat-link" href="<?= e(admin_url('providers.php?status=pending')) ?>" aria-label="View pending providers"><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a><?php endif; ?></div>
</div>

<div class="stat-grid">
    <div class="stat-card"><span class="stat-icon is-info"><i class="fa-solid fa-list-check" aria-hidden="true"></i></span>
        <div><div class="stat-label">All bookings</div><div class="stat-value"><?= (int) $stats['bookings'] ?></div></div></div>
    <div class="stat-card"><span class="stat-icon is-success"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></span>
        <div><div class="stat-label">Completed</div><div class="stat-value"><?= (int) $stats['completed'] ?></div></div></div>
    <div class="stat-card"><span class="stat-icon is-danger"><i class="fa-solid fa-ban" aria-hidden="true"></i></span>
        <div><div class="stat-label">Cancelled</div><div class="stat-value"><?= (int) $stats['cancelled'] ?></div></div></div>
    <div class="stat-card"><span class="stat-icon"><i class="fa-regular fa-clock" aria-hidden="true"></i></span>
        <div><div class="stat-label">Upcoming</div><div class="stat-value"><?= (int) $stats['upcoming'] ?></div></div></div>
</div>

<div class="chart-grid">
    <div class="card">
        <div class="card-header"><h2>New bookings · last 30 days</h2><span class="text-sm text-muted"><?= (int) array_sum($bookingPoints) ?> in total</span></div>
        <div class="card-body">
            <?= chart_canvas('chart-bookings', 'New bookings', $bookingPoints) ?>
            <details class="chart-data"><summary>Data table</summary>
                <div class="table-wrap"><table class="table table-sm"><thead><tr><th>Day</th><th class="num">Bookings</th></tr></thead><tbody>
                <?php foreach ($bookingPoints as $day => $n): ?><tr><td><?= e($day) ?></td><td class="num"><?= (int) $n ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            </details>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h2>Net revenue · last 30 days</h2><span class="text-sm text-muted"><?= e(money(array_sum($revenuePoints))) ?> in total</span></div>
        <div class="card-body">
            <?= chart_canvas('chart-revenue', 'Net revenue', $revenuePoints, 'money') ?>
            <details class="chart-data"><summary>Data table</summary>
                <div class="table-wrap"><table class="table table-sm"><thead><tr><th>Day</th><th class="num">Net revenue</th></tr></thead><tbody>
                <?php foreach ($revenuePoints as $day => $v): ?><tr><td><?= e($day) ?></td><td class="num"><?= e(money($v)) ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            </details>
        </div>
    </div>
</div>

<div class="dash-grid">
    <div class="card">
        <div class="card-header"><h2>Latest bookings</h2><?php if ($canBookings): ?><a class="btn btn-ghost btn-sm" href="<?= e(admin_url('bookings.php')) ?>">View all</a><?php endif; ?></div>
        <?php if ($latest): ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Code</th><th>Customer</th><th>Provider</th><th>Date</th><th>Status</th><th class="num">Amount</th></tr></thead>
                <tbody>
                <?php foreach ($latest as $b): ?>
                    <tr>
                        <td><?= $codeLink($b) ?></td>
                        <td><?= e($b['full_name']) ?></td>
                        <td><?= e($b['display_name']) ?><br><small class="text-muted"><?= e($b['service_name']) ?></small></td>
                        <td><?= e(format_datetime($b['start_at'])) ?></td>
                        <td><?= booking_status_badge($b['status']) ?></td>
                        <td class="num"><?= e(money($b['total_amount'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-regular fa-calendar" aria-hidden="true"></i></div>
            <h3>No bookings yet</h3>
            <p>New bookings from customers will appear here.</p>
        </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-header"><h2>Today's schedule</h2><?php if ($canBookings): ?><a class="btn btn-ghost btn-sm" href="<?= e(admin_url('calendar.php')) ?>">Calendar</a><?php endif; ?></div>
        <?php if ($todaySchedule): ?>
        <ul class="list-plain">
            <?php foreach ($todaySchedule as $b): ?>
            <li class="list-row">
                <span class="time-pill"><?= e(format_time($b['start_at'])) ?></span>
                <span class="grow"><strong><?= e($b['display_name']) ?> · <?= e($b['service_name']) ?></strong><small><?= e($b['full_name']) ?> · <?= $codeLink($b) ?></small></span>
                <?= booking_status_badge($b['status']) ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php else: ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-regular fa-sun" aria-hidden="true"></i></div>
            <h3>Nothing scheduled</h3>
            <p>There are no bookings for today.</p>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
