<?php
/**
 * Admin notifications (permission "notifications"): new bookings, cancellations, provider applications, safety reports,
 * contact messages. Tabs Unread / All, filter by kind, open (marks read + follows the link), mark one / all as read.
 * Most notifications are addressed to all admins (recipient_id NULL), so they work like a shared team inbox:
 * once one staff member has read one, it is read for everybody.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('notifications');

const ADMIN_NOTIFICATION_KINDS = [
    'booking'  => ['label' => 'Bookings',      'icon' => 'fa-calendar-check', 'like' => 'booking%'],
    'provider' => ['label' => 'Providers',     'icon' => 'fa-user-tie',       'like' => 'provider%'],
    'safety'   => ['label' => 'Safety',        'icon' => 'fa-shield-halved',  'like' => 'safety%'],
    'contact'  => ['label' => 'Messages',      'icon' => 'fa-envelope',       'like' => 'contact%'],
];

/** A stored link is an admin page such as 'booking-view.php?id=5'. Anything else is ignored. */
function admin_notification_target($link)
{
    return is_string($link) && preg_match('#^[a-z0-9\-]+\.php(\?[A-Za-z0-9_\-=&%.]*)?$#', $link) ? admin_url($link) : null;
}

$aid = admin_id();
$mine = "recipient_type = 'admin' AND (recipient_id IS NULL OR recipient_id = ?)";
$tab = get('tab') === 'all' ? 'all' : 'unread';
$kind = isset(ADMIN_NOTIFICATION_KINDS[get('kind')]) ? get('kind') : '';
$query = array_filter(['tab' => $tab === 'all' ? 'all' : '', 'kind' => $kind]);
$self = admin_url('notifications.php' . ($query ? '?' . http_build_query($query) : ''));

if (is_post()) {
    verify_csrf();
    $action = post('action');
    if ($action === 'read_all') {
        $n = $db->executeStatement("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE $mine AND is_read = 0", [$aid]);
        flash('success', 'All notifications marked as read.');
    } elseif ($action === 'open' || $action === 'read') {
        $n = $db->getData("SELECT id, link, is_read FROM notifications WHERE id = ? AND $mine", [int_param('id', 'post'), $aid]);
        if ($n && !$n['is_read']) {
            $db->updateData('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ?', [$n['id']]);
        }
        if ($n && $action === 'open' && ($target = admin_notification_target($n['link']))) {
            redirect($target);
        }
    }
    redirect($self);
}

$where = $mine . ($tab === 'unread' ? ' AND is_read = 0' : '');
$params = [$aid];
if ($kind !== '') {
    $where .= ' AND type LIKE ?';
    $params[] = ADMIN_NOTIFICATION_KINDS[$kind]['like'];
}
$total = (int) $db->getProductCount("SELECT COUNT(*) FROM notifications WHERE $where", $params);
$pager = paginate($total, 20, int_param('page') ?: 1);
$notes = $db->getAllData(
    "SELECT id, type, title, message, link, is_read, created_at FROM notifications WHERE $where
     ORDER BY id DESC LIMIT {$pager['per_page']} OFFSET {$pager['offset']}", $params) ?: [];
$unread = admin_unread_notifications();

$kindOf = function ($type) {
    foreach (ADMIN_NOTIFICATION_KINDS as $k) {
        if (str_starts_with($type, rtrim($k['like'], '%'))) {
            return $k;
        }
    }
    return ['label' => 'Other', 'icon' => 'fa-bell'];
};

$pageTitle = 'Notifications';
$breadcrumbs = ['Insights' => null, 'Notifications' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Notifications</h1>
        <p>A shared inbox for the whole team: when one person reads a notification it is marked read for everyone.</p>
    </div>
    <?php if ($unread): ?>
    <div class="actions">
        <form method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="read_all">
            <button class="btn" type="submit"><i class="fa-solid fa-check-double" aria-hidden="true"></i> Mark all as read</button>
        </form>
    </div>
    <?php endif; ?>
</div>

<div class="tabs" role="navigation" aria-label="Notifications">
    <?php foreach (['unread' => 'Unread', 'all' => 'All'] as $key => $label):
        $q = array_filter(['tab' => $key === 'all' ? 'all' : '', 'kind' => $kind]);
    ?>
    <a class="tab <?= $tab === $key ? 'is-active' : '' ?>" href="<?= e(admin_url('notifications.php' . ($q ? '?' . http_build_query($q) : ''))) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>>
        <?= e($label) ?><?php if ($key === 'unread'): ?> <span class="badge"><?= (int) $unread ?></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
</div>

<div class="chip-list mb-4" aria-label="Filter by kind">
    <a class="chip<?= $kind === '' ? ' chip-active' : '' ?>" href="<?= e(admin_url('notifications.php' . ($tab === 'all' ? '?tab=all' : ''))) ?>" <?= $kind === '' ? 'aria-current="page"' : '' ?>>Everything</a>
    <?php foreach (ADMIN_NOTIFICATION_KINDS as $key => $k): ?>
    <a class="chip<?= $kind === $key ? ' chip-active' : '' ?>" href="<?= e(admin_url('notifications.php?' . http_build_query(array_filter(['tab' => $tab === 'all' ? 'all' : '', 'kind' => $key])))) ?>" <?= $kind === $key ? 'aria-current="page"' : '' ?>><i class="fa-solid <?= e($k['icon']) ?>" aria-hidden="true"></i> <?= e($k['label']) ?></a>
    <?php endforeach; ?>
</div>

<div class="card">
    <?php if ($notes): ?>
    <ul class="list-plain notification-list">
        <?php foreach ($notes as $n):
            $k = $kindOf($n['type']);
            $urgent = str_contains($n['title'], 'URGENT');
        ?>
        <li class="list-row<?= $n['is_read'] ? '' : ' is-unread' ?>">
            <span class="stat-icon<?= $urgent ? ' is-danger' : '' ?>"><i class="fa-solid <?= e($k['icon']) ?>" aria-hidden="true"></i></span>
            <span class="grow">
                <strong><?= e($n['title']) ?></strong><?php if (!$n['is_read']): ?> <span class="badge badge-primary">New</span><?php endif; ?>
                <?php if ($n['message']): ?><span class="d-block text-sm"><?= e($n['message']) ?></span><?php endif; ?>
                <small><?= e($k['label']) ?> · <?= e(format_datetime($n['created_at'])) ?></small>
            </span>
            <span class="table-actions">
                <?php if (admin_notification_target($n['link'])): ?>
                <form method="post" action="<?= e($self) ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="open"><input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
                    <button class="btn btn-sm" type="submit">Open</button>
                </form>
                <?php endif; ?>
                <?php if (!$n['is_read']): ?>
                <form method="post" action="<?= e($self) ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="read"><input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
                    <button class="btn btn-icon btn-sm" type="submit" title="Mark as read" aria-label="Mark as read"><i class="fa-solid fa-check" aria-hidden="true"></i></button>
                </form>
                <?php endif; ?>
            </span>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php else: ?>
    <div class="empty-state">
        <div class="empty-icon"><i class="fa-regular fa-bell" aria-hidden="true"></i></div>
        <h3><?= $tab === 'unread' ? 'All caught up' : 'No notifications' ?></h3>
        <p><?= $tab === 'unread' ? 'There are no unread notifications.' : 'New bookings, cancellations, applications and reports will appear here.' ?></p>
    </div>
    <?php endif; ?>
</div>
<div class="mt-4"><?= pagination_html($pager, admin_url('notifications.php'), $query) ?></div>
<?php include __DIR__ . '/include/footer.php'; ?>
