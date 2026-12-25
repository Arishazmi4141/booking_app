<?php
/**
 * Customer in-app notifications: list (newest first, paginated), open (marks read, follows the link),
 * mark all as read. Every query is scoped to the logged-in customer.
 */
require_once __DIR__ . '/config/config.php';
require_customer();

$cid = customer_id();
$self = url('notifications.php');

/** A stored notification link is a site-relative page such as 'booking-details.php?code=BK…'. Anything else is ignored. */
function notification_target($link)
{
    return is_string($link) && preg_match('#^[a-z0-9\-]+\.php(\?[A-Za-z0-9_\-=&%.]*)?$#', $link) ? url($link) : null;
}

if (is_post()) {
    verify_csrf();
    $action = post('action');
    if ($action === 'read_all') {
        $db->updateData("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE recipient_type = 'customer' AND recipient_id = ? AND is_read = 0", [$cid]);
        flash('success', 'All notifications marked as read.');
        redirect($self);
    }
    if ($action === 'open') {
        $n = $db->getData("SELECT id, link, is_read FROM notifications WHERE id = ? AND recipient_type = 'customer' AND recipient_id = ?", [(int) post('id'), $cid]);
        if ($n) {
            if (!$n['is_read']) {
                $db->updateData('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ?', [$n['id']]);
            }
            redirect(notification_target($n['link']) ?? $self);
        }
    }
    redirect($self);
}

$total = (int) $db->getProductCount("SELECT COUNT(*) FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ?", [$cid]);
$pager = paginate($total, 15, int_param('page') ?: 1);
$items = $db->getAllData(
    "SELECT id, type, title, message, link, is_read, created_at FROM notifications
     WHERE recipient_type = 'customer' AND recipient_id = ? ORDER BY id DESC LIMIT {$pager['per_page']} OFFSET {$pager['offset']}", [$cid]) ?: [];

$pageTitle = 'Notifications';
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container">
        <h1>Notifications</h1>
        <p>Updates about your bookings and your account.</p>
    </div>
</section>

<section class="section-sm pt-0">
    <div class="container">
        <?php include __DIR__ . '/include/account-nav.php'; ?>
        <div class="card">
            <div class="card-header">
                <h2 class="h4"><?= (int) $total ?> notification<?= $total === 1 ? '' : 's' ?></h2>
                <?php if (customer_unread_notifications()): ?>
                <form method="post" action="<?= e($self) ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="read_all">
                    <button class="btn btn-sm btn-ghost" type="submit"><i class="fa-solid fa-check-double" aria-hidden="true"></i> Mark all as read</button>
                </form>
                <?php endif; ?>
            </div>
            <?php if ($items): ?>
            <ul class="item-list">
                <?php foreach ($items as $n): ?>
                <li class="<?= $n['is_read'] ? '' : 'is-unread' ?>">
                    <div class="item-main">
                        <div class="item-title"><?= e($n['title']) ?><?php if (!$n['is_read']): ?><span class="sr-only"> (unread)</span><?php endif; ?></div>
                        <?php if ($n['message']): ?><div class="item-meta"><?= e($n['message']) ?></div><?php endif; ?>
                        <div class="item-meta text-xs"><?= e(format_datetime($n['created_at'])) ?></div>
                    </div>
                    <?php if (notification_target($n['link']) || !$n['is_read']): ?>
                    <div class="item-actions">
                        <form method="post" action="<?= e($self) ?>">
                            <?= csrf_field() ?><input type="hidden" name="action" value="open"><input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
                            <button class="btn btn-sm btn-outline" type="submit"><?= notification_target($n['link']) ? 'View' : 'Mark read' ?></button>
                        </form>
                    </div>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php else: ?>
            <div class="empty-state">
                <div class="empty-icon"><i class="fa-regular fa-bell" aria-hidden="true"></i></div>
                <h3>No notifications</h3>
                <p>Booking confirmations and other updates will appear here.</p>
            </div>
            <?php endif; ?>
        </div>
        <?= pagination_html($pager, 'notifications.php') ?>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
