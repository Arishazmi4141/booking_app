<?php
/**
 * Contact form messages (permission "content"), from contact.php.
 * List with Unread / All tabs and search; ?id= opens one (marks it — and its admin notification — read),
 * mark as unread, reply by email (mailto: opens the staff member's own mail program), delete (confirm).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('content');

$tab = get('tab') === 'all' ? 'all' : 'unread';
$q = mb_substr(trim(get('q')), 0, 100);
$query = array_filter(['tab' => $tab === 'all' ? 'all' : '', 'q' => $q]);
$listUrl = admin_url('messages.php' . ($query ? '?' . http_build_query($query) : ''));

if (is_post()) {
    verify_csrf();
    $msg = $db->getData('SELECT id, email FROM contact_messages WHERE id = ?', [int_param('id', 'post')]);
    $action = post('action');
    if (!$msg) {
        flash('error', 'Message not found.');
    } elseif ($action === 'unread') {
        $db->updateData('UPDATE contact_messages SET is_read = 0 WHERE id = ?', [$msg['id']]);
        flash('success', 'Marked as unread.');
    } elseif ($action === 'delete') {
        if ($db->executeStatement('DELETE FROM contact_messages WHERE id = ?', [$msg['id']]) !== false) {
            $db->executeStatement("DELETE FROM notifications WHERE recipient_type = 'admin' AND type = 'contact_message' AND link = ?", ['messages.php?id=' . (int) $msg['id']]);
            log_activity('message.delete', 'contact_message', (int) $msg['id'], $msg['email']);
            flash('success', 'Message deleted.');
        } else {
            flash('error', 'The message could not be deleted. Please try again.');
        }
    } else {
        flash('error', 'Unknown action.');
    }
    redirect($listUrl);
}

$id = int_param('id');
$message = $id ? $db->getData('SELECT * FROM contact_messages WHERE id = ?', [$id]) : null;
if ($id && !$message) {
    flash('error', 'Message not found.');
    redirect(admin_url('messages.php'));
}
if ($message && !(int) $message['is_read']) {
    $db->updateData('UPDATE contact_messages SET is_read = 1 WHERE id = ?', [$id]);
    $db->updateData("UPDATE notifications SET is_read = 1 WHERE recipient_type = 'admin' AND type = 'contact_message' AND link = ?", ['messages.php?id=' . $id]);
}

$where = [];
$params = [];
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where[] = '(name LIKE ? OR email LIKE ? OR phone LIKE ? OR subject LIKE ? OR message LIKE ?)';
    array_push($params, $like, $like, $like, $like, $like);
}
$baseSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$counts = ['unread' => 0, 'all' => 0];
foreach ($db->getAllData("SELECT is_read, COUNT(*) AS n FROM contact_messages $baseSql GROUP BY is_read", $params) ?: [] as $row) {
    $counts['all'] += (int) $row['n'];
    if (!(int) $row['is_read']) {
        $counts['unread'] = (int) $row['n'];
    }
}
if ($tab === 'unread') {
    $where[] = 'is_read = 0';
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$total = (int) $db->getProductCount("SELECT COUNT(*) FROM contact_messages $whereSql", $params);
$pager = paginate($total, 20, int_param('page') ?: 1);
$messages = $db->getAllData(
    "SELECT id, name, email, subject, message, is_read, created_at FROM contact_messages $whereSql
     ORDER BY created_at DESC, id DESC LIMIT {$pager['per_page']} OFFSET {$pager['offset']}", $params) ?: [];

$pageTitle = $message ? 'Message from ' . $message['name'] : 'Messages';
$activeMenu = 'messages';
$breadcrumbs = $message ? ['Messages' => 'messages.php', $message['name'] => null] : ['Website' => null, 'Messages' => null];
include __DIR__ . '/include/header.php';
?>
<?php if ($message):
    $replySubject = 'Re: ' . ($message['subject'] ?: 'Your message to ' . setting('site_name', 'us'));
    $replyBody = "\n\n---\nOn " . format_datetime($message['created_at']) . ", " . $message['name'] . " wrote:\n" . $message['message'];
?>
<div class="admin-page-head">
    <div>
        <h1><?= e($message['subject'] ?: '(No subject)') ?></h1>
        <p>From <strong><?= e($message['name']) ?></strong> · <?= e(format_datetime($message['created_at'])) ?></p>
    </div>
    <div class="actions">
        <a class="btn btn-primary" href="<?= e('mailto:' . $message['email'] . '?subject=' . rawurlencode($replySubject) . '&body=' . rawurlencode(mb_substr($replyBody, 0, 1500))) ?>"><i class="fa-solid fa-reply" aria-hidden="true"></i> Reply by email</a>
        <form method="post" action="<?= e(admin_url('messages.php')) ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="unread"><input type="hidden" name="id" value="<?= (int) $message['id'] ?>">
            <button class="btn" type="submit"><i class="fa-regular fa-envelope" aria-hidden="true"></i> Mark unread</button>
        </form>
        <form method="post" action="<?= e(admin_url('messages.php')) ?>" data-confirm="Delete this message permanently? This cannot be undone.">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $message['id'] ?>">
            <button class="btn btn-outline text-danger" type="submit"><i class="fa-regular fa-trash-can" aria-hidden="true"></i> Delete</button>
        </form>
    </div>
</div>
<div class="detail-grid">
    <div class="card"><div class="card-body pre-line message-text"><?= e($message['message']) ?></div></div>
    <div class="card">
        <div class="card-header"><h2>Sender</h2></div>
        <div class="card-body">
            <dl class="dl">
                <dt>Name</dt><dd><?= e($message['name']) ?></dd>
                <dt>Email</dt><dd><a href="mailto:<?= e($message['email']) ?>"><?= e($message['email']) ?></a></dd>
                <?php if ($message['phone']): ?><dt>Phone</dt><dd><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $message['phone'])) ?>"><?= e($message['phone']) ?></a></dd><?php endif; ?>
                <?php if ($message['ip']): ?><dt>IP address</dt><dd><?= e($message['ip']) ?></dd><?php endif; ?>
            </dl>
            <p class="text-sm text-muted mt-3 mb-0">Contact details were typed by the sender and are not verified. Never share customer or provider data in a reply.</p>
        </div>
    </div>
</div>
<p class="mt-4"><a href="<?= e(admin_url('messages.php')) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> All messages</a></p>
<?php else: ?>
<div class="admin-page-head">
    <div>
        <h1>Messages</h1>
        <p>Messages sent with the website's contact form.</p>
    </div>
</div>

<div class="tabs" role="navigation" aria-label="Filter messages">
    <?php foreach (['unread' => 'Unread', 'all' => 'All'] as $key => $label):
        $tabQuery = array_filter(['tab' => $key === 'all' ? 'all' : '', 'q' => $q]);
    ?>
    <a class="tab <?= $tab === $key ? 'is-active' : '' ?>" href="<?= e(admin_url('messages.php' . ($tabQuery ? '?' . http_build_query($tabQuery) : ''))) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?> <span class="badge"><?= (int) $counts[$key] ?></span></a>
    <?php endforeach; ?>
</div>

<form class="filter-bar" method="get" action="<?= e(admin_url('messages.php')) ?>">
    <?php if ($tab === 'all'): ?><input type="hidden" name="tab" value="all"><?php endif; ?>
    <div class="form-group grow">
        <label class="form-label" for="mq">Search</label>
        <input class="form-control" id="mq" name="q" value="<?= e($q) ?>" maxlength="100" placeholder="Name, email, phone, subject or text">
    </div>
    <div class="filter-actions">
        <button class="btn btn-primary" type="submit">Search</button>
        <a class="btn btn-ghost" href="<?= e(admin_url('messages.php')) ?>">Reset</a>
    </div>
</form>

<div class="card">
    <?php if ($messages): ?>
    <ul class="list-plain message-list">
        <?php foreach ($messages as $m): ?>
        <li class="list-row<?= (int) $m['is_read'] ? '' : ' is-unread' ?>">
            <a class="grow" href="<?= e(admin_url('messages.php?id=' . (int) $m['id'])) ?>">
                <strong><?= e($m['name']) ?><?= (int) $m['is_read'] ? '' : ' <span class="sr-only">(unread)</span>' ?></strong>
                <span class="message-subject"><?= e($m['subject'] ?: '(No subject)') ?></span>
                <small><?= e(str_limit($m['message'], 140)) ?></small>
            </a>
            <span class="text-sm text-muted nowrap"><?= e(format_datetime($m['created_at'])) ?></span>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php else: ?>
    <div class="empty-state">
        <div class="empty-icon"><i class="fa-regular fa-envelope-open" aria-hidden="true"></i></div>
        <h3><?= $q !== '' ? 'No messages match' : ($tab === 'unread' ? 'All caught up' : 'No messages yet') ?></h3>
        <p><?= $q !== '' ? 'Try another search.' : ($tab === 'unread' ? 'There are no unread messages.' : 'Messages from the contact form will appear here.') ?></p>
    </div>
    <?php endif; ?>
</div>
<div class="mt-4"><?= pagination_html($pager, admin_url('messages.php'), $query) ?></div>
<?php endif; ?>
<?php include __DIR__ . '/include/footer.php'; ?>
