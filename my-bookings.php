<?php
/**
 * Customer booking history with tabs: Upcoming (pending/confirmed, not started yet), Past (completed, no-show, or
 * start time passed) and Cancelled. Only the logged-in customer's bookings (WHERE customer_id = ?).
 */
require_once __DIR__ . '/config/config.php';
require_customer();

const MY_BOOKINGS_PER_PAGE = 10;
$cid = customer_id();
$tabs = [
    'upcoming'  => ['Upcoming', "b.status IN ('pending','confirmed') AND b.start_at >= NOW()", 'b.start_at ASC'],
    'past'      => ['Past', "(b.status IN ('completed','no_show') OR (b.status IN ('pending','confirmed') AND b.start_at < NOW()))", 'b.start_at DESC'],
    'cancelled' => ['Cancelled', "b.status = 'cancelled'", 'b.start_at DESC'],
];
$tab = array_key_exists(get('tab'), $tabs) ? get('tab') : 'upcoming';

$counts = [];
foreach ($tabs as $key => [$label, $where]) {
    $counts[$key] = (int) $db->getValue("SELECT COUNT(*) FROM bookings b WHERE b.customer_id = ? AND $where", [$cid]);
}
$pager = paginate($counts[$tab], MY_BOOKINGS_PER_PAGE, (int) get('page', 1));
$rows = $counts[$tab] ? ($db->getAllData(
    "SELECT b.booking_code, b.service_name, b.duration_min, b.start_at, b.end_at, b.status, b.payment_status, b.total_amount,
            b.location_type, p.display_name, p.photo
     FROM bookings b JOIN providers p ON p.id = b.provider_id
     WHERE b.customer_id = ? AND {$tabs[$tab][1]} ORDER BY {$tabs[$tab][2]} LIMIT {$pager['per_page']} OFFSET {$pager['offset']}",
    [$cid]
) ?: []) : [];

$pageTitle = 'My bookings';
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container">
        <h1>My bookings</h1>
        <p>Your booking history. Open a booking to see its details, status history or to cancel it.</p>
    </div>
</section>
<section class="section pt-0">
    <div class="container">
        <?php include __DIR__ . '/include/account-nav.php'; ?>

        <nav class="tabs" aria-label="Booking lists">
            <?php foreach ($tabs as $key => [$label]): ?>
            <a class="tab<?= $tab === $key ? ' is-active' : '' ?>" href="<?= e(url('my-bookings.php?tab=' . $key)) ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>>
                <?= e($label) ?> <span class="badge<?= $tab === $key ? ' badge-primary' : '' ?>"><?= (int) $counts[$key] ?></span>
            </a>
            <?php endforeach; ?>
        </nav>

        <?php if (!$rows): ?>
        <div class="card empty-state">
            <div class="empty-icon"><i class="fa-regular fa-calendar" aria-hidden="true"></i></div>
            <h3><?= $tab === 'upcoming' ? 'No upcoming bookings' : ($tab === 'past' ? 'No past bookings yet' : 'Nothing cancelled') ?></h3>
            <p><?= $tab === 'upcoming' ? 'Find a verified companion and book a time that suits you.' : 'Bookings will appear here.' ?></p>
            <?php if ($tab === 'upcoming'): ?><a class="btn btn-primary" href="<?= e(url('book.php')) ?>">Browse companions</a><?php endif; ?>
        </div>
        <?php else: ?>
        <div class="card">
            <ul class="item-list booking-list">
                <?php foreach ($rows as $b): $link = url('booking-details.php?code=' . urlencode($b['booking_code'])); ?>
                <li>
                    <img class="avatar avatar-lg" src="<?= e(upload_url($b['photo'])) ?>" alt="">
                    <div class="item-main">
                        <a class="item-title" href="<?= e($link) ?>"><?= e($b['display_name']) ?> · <?= e($b['service_name']) ?></a>
                        <div class="item-meta">
                            <i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= e(format_date($b['start_at'], 'D j M Y')) ?>, <?= e(format_time($b['start_at'], 'g:i A')) ?> – <?= e(format_time($b['end_at'], 'g:i A')) ?>
                            · <?= $b['location_type'] === 'company' ? 'Our branch' : 'Your address' ?>
                            · <span class="nowrap"><?= e($b['booking_code']) ?></span>
                        </div>
                        <div class="cluster mt-2"><?= booking_status_badge($b['status']) ?> <?= booking_status_badge($b['payment_status'], true) ?></div>
                    </div>
                    <div class="item-actions booking-list-end">
                        <span class="price"><?= e(money($b['total_amount'])) ?></span>
                        <a class="btn btn-sm btn-outline" href="<?= e($link) ?>">Details</a>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?= pagination_html($pager, 'my-bookings.php', ['tab' => $tab]) ?>
        <?php endif; ?>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
