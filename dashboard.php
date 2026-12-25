<?php
/** Customer dashboard: welcome, booking counts, upcoming bookings, latest notifications, quick links. */
require_once __DIR__ . '/config/config.php';
require_customer();

$cid = customer_id();
$me = $db->getData('SELECT full_name, created_at FROM customers WHERE id = ?', [$cid]);
$counts = $db->getData(
    "SELECT
        SUM(status IN ('pending','confirmed') AND start_at >= NOW()) AS upcoming,
        SUM(status = 'completed') AS completed,
        SUM(status = 'cancelled') AS cancelled,
        COUNT(*) AS total
     FROM bookings WHERE customer_id = ?", [$cid]) ?: [];
$upcoming = $db->getAllData(
    "SELECT b.booking_code, b.start_at, b.service_name, b.status, b.total_amount, b.location_type, p.display_name, p.photo
     FROM bookings b JOIN providers p ON p.id = b.provider_id
     WHERE b.customer_id = ? AND b.status IN ('pending','confirmed') AND b.start_at >= NOW()
     ORDER BY b.start_at LIMIT 5", [$cid]) ?: [];
$notifications = $db->getAllData(
    "SELECT id, title, message, link, is_read, created_at FROM notifications
     WHERE recipient_type = 'customer' AND recipient_id = ? ORDER BY id DESC LIMIT 5", [$cid]) ?: [];
$firstName = explode(' ', trim($me['full_name']))[0];

$pageTitle = 'Dashboard';
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container">
        <h1>Hello, <?= e($firstName) ?></h1>
        <p>Member since <?= e(format_date($me['created_at'], 'M Y')) ?>. Manage your bookings and account here.</p>
    </div>
</section>

<section class="section-sm pt-0">
    <div class="container">
        <?php include __DIR__ . '/include/account-nav.php'; ?>

        <div class="grid grid-4 stat-row">
            <div class="stat-card"><span class="stat-icon"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i></span><div><div class="stat-label">Upcoming</div><div class="stat-value"><?= (int) ($counts['upcoming'] ?? 0) ?></div></div></div>
            <div class="stat-card"><span class="stat-icon"><i class="fa-solid fa-check" aria-hidden="true"></i></span><div><div class="stat-label">Completed</div><div class="stat-value"><?= (int) ($counts['completed'] ?? 0) ?></div></div></div>
            <div class="stat-card"><span class="stat-icon"><i class="fa-solid fa-xmark" aria-hidden="true"></i></span><div><div class="stat-label">Cancelled</div><div class="stat-value"><?= (int) ($counts['cancelled'] ?? 0) ?></div></div></div>
            <div class="stat-card"><span class="stat-icon is-gold"><i class="fa-regular fa-bell" aria-hidden="true"></i></span><div><div class="stat-label">Unread</div><div class="stat-value"><?= customer_unread_notifications() ?></div></div></div>
        </div>

        <div class="layout-sidebar mt-5">
            <div class="card">
                <div class="card-header"><h2 class="h4">Upcoming bookings</h2><a class="text-sm" href="<?= e(url('my-bookings.php')) ?>">View all</a></div>
                <?php if ($upcoming): ?>
                <ul class="item-list">
                    <?php foreach ($upcoming as $b): ?>
                    <li>
                        <img class="avatar" src="<?= e(upload_url($b['photo'])) ?>" alt="">
                        <div class="item-main">
                            <a class="item-title" href="<?= e(url('booking-details.php?code=' . urlencode($b['booking_code']))) ?>"><?= e($b['display_name']) ?> · <?= e($b['service_name']) ?></a>
                            <div class="item-meta"><?= e(format_datetime($b['start_at'], 'D, d M Y · h:i A')) ?> · <?= e($b['booking_code']) ?></div>
                        </div>
                        <span class="badge badge-dot status-<?= e($b['status']) ?>"><?= e(ucfirst($b['status'])) ?></span>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php else: ?>
                <div class="empty-state">
                    <div class="empty-icon"><i class="fa-regular fa-calendar" aria-hidden="true"></i></div>
                    <h3>No upcoming bookings</h3>
                    <p>Browse verified companions and choose a time that suits you.</p>
                    <a class="btn btn-primary" href="<?= e(url('book.php')) ?>">Book now</a>
                </div>
                <?php endif; ?>
            </div>

            <div class="stack">
                <div class="card">
                    <div class="card-header"><h2 class="h4">Notifications</h2><a class="text-sm" href="<?= e(url('notifications.php')) ?>">View all</a></div>
                    <?php if ($notifications): ?>
                    <ul class="item-list">
                        <?php foreach ($notifications as $n): ?>
                        <li class="<?= $n['is_read'] ? '' : 'is-unread' ?>">
                            <div class="item-main">
                                <div class="item-title"><?= e($n['title']) ?></div>
                                <?php if ($n['message']): ?><div class="item-meta"><?= e(str_limit($n['message'], 90)) ?></div><?php endif; ?>
                                <div class="item-meta"><?= e(format_datetime($n['created_at'])) ?></div>
                            </div>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php else: ?>
                    <div class="card-body"><p class="text-sm text-muted mb-0">No notifications yet.</p></div>
                    <?php endif; ?>
                </div>
                <div class="card">
                    <div class="card-header"><h2 class="h4">Quick links</h2></div>
                    <ul class="item-list quick-links">
                        <li><a href="<?= e(url('book.php')) ?>"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Browse companions</a></li>
                        <li><a href="<?= e(url('my-bookings.php')) ?>"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i> My bookings</a></li>
                        <li><a href="<?= e(url('addresses.php')) ?>"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> Saved addresses</a></li>
                        <li><a href="<?= e(url('profile.php')) ?>"><i class="fa-regular fa-user" aria-hidden="true"></i> Profile &amp; password</a></li>
                        <li><a href="<?= e(url('report.php')) ?>"><i class="fa-solid fa-shield-heart" aria-hidden="true"></i> Report a safety concern</a></li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
