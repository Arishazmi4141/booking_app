<?php
/**
 * Customer account sub-navigation (dashboard, bookings, profile, addresses, notifications).
 * Include inside .container on logged-in account pages, after the page heading.
 */
$accountLinks = [
    'dashboard.php'     => ['Dashboard', 'fa-solid fa-gauge'],
    'my-bookings.php'   => ['My bookings', 'fa-regular fa-calendar-check'],
    'profile.php'       => ['Profile', 'fa-regular fa-user'],
    'addresses.php'     => ['Addresses', 'fa-solid fa-location-dot'],
    'notifications.php' => ['Notifications', 'fa-regular fa-bell'],
];
$unreadCount = customer_unread_notifications();
?>
<nav class="tabs account-nav" aria-label="My account">
    <?php foreach ($accountLinks as $file => [$label, $icon]): ?>
    <a class="tab<?= is_current_page($file) ? ' is-active' : '' ?>" href="<?= e(url($file)) ?>"<?= is_current_page($file) ? ' aria-current="page"' : '' ?>>
        <i class="<?= e($icon) ?>" aria-hidden="true"></i> <?= e($label) ?>
        <?php if ($file === 'notifications.php' && $unreadCount): ?><span class="badge badge-primary"><?= (int) $unreadCount ?></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
</nav>
