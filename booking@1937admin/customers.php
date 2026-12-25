<?php
/** Customer list: search (name, email, phone), status tabs, pagination. Details/actions in customer-view.php. */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('customers');

$status = in_array(get('status'), ['active', 'blocked'], true) ? get('status') : '';
$q = mb_substr(get('q'), 0, 100);

$where = [];
$params = [];
if ($status !== '') {
    $where[] = 'c.status = ?';
    $params[] = $status;
}
if ($q !== '') {
    $where[] = '(c.full_name LIKE ? OR c.email LIKE ? OR c.phone LIKE ?)';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    array_push($params, $like, $like, $like);
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$total = $db->getProductCount("SELECT COUNT(*) FROM customers c $whereSql", $params);
$pager = paginate($total, 20, int_param('page') ?: 1);
$customers = $db->getAllData(
    "SELECT c.id, c.full_name, c.email, c.phone, c.photo, c.date_of_birth, c.status, c.created_at, c.last_login_at,
            (SELECT COUNT(*) FROM bookings b WHERE b.customer_id = c.id) AS booking_count
       FROM customers c $whereSql
      ORDER BY c.created_at DESC
      LIMIT {$pager['per_page']} OFFSET {$pager['offset']}", $params) ?: [];

$counts = ['' => $db->getProductCount('SELECT COUNT(*) FROM customers')];
foreach ($db->getAllData('SELECT status, COUNT(*) AS n FROM customers GROUP BY status') ?: [] as $row) {
    $counts[$row['status']] = (int) $row['n'];
}
$filters = ['status' => $status, 'q' => $q];

$pageTitle = 'Customers';
$breadcrumbs = ['Operations' => null, 'Customers' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Customers</h1>
        <p>Registered adult customers. Block an account to end its sessions and stop new bookings immediately.</p>
    </div>
</div>

<div class="tabs" role="navigation" aria-label="Filter by status">
    <?php foreach (['' => 'All', 'active' => 'Active', 'blocked' => 'Blocked'] as $key => $label): ?>
    <a class="tab <?= $status === $key ? 'is-active' : '' ?>" href="<?= e(admin_url('customers.php' . ($key !== '' ? '?status=' . $key : ''))) ?>" <?= $status === $key ? 'aria-current="page"' : '' ?>>
        <?= e($label) ?> <span class="badge"><?= (int) ($counts[$key] ?? 0) ?></span>
    </a>
    <?php endforeach; ?>
</div>

<form class="filter-bar" method="get" action="<?= e(admin_url('customers.php')) ?>">
    <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
    <div class="form-group grow">
        <label class="form-label" for="q">Search</label>
        <input class="form-control" id="q" name="q" value="<?= e($q) ?>" placeholder="Name, email or phone">
    </div>
    <div class="filter-actions">
        <button class="btn btn-primary" type="submit">Search</button>
        <a class="btn btn-ghost" href="<?= e(admin_url('customers.php')) ?>">Reset</a>
    </div>
</form>

<div class="card">
    <?php if ($customers): ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Customer</th><th>Phone</th><th class="num">Age</th><th class="num">Bookings</th><th>Joined</th><th>Last login</th><th>Status</th><th class="actions">View</th></tr></thead>
            <tbody>
            <?php foreach ($customers as $c): ?>
                <tr>
                    <td><div class="cell-user">
                        <?php if ($c['photo']): ?><img class="table-thumb" src="<?= e(upload_url($c['photo'])) ?>" alt=""><?php else: ?><span class="avatar" aria-hidden="true"><?= e(initials($c['full_name'])) ?></span><?php endif; ?>
                        <div><a href="<?= e(admin_url('customer-view.php?id=' . (int) $c['id'])) ?>"><strong><?= e($c['full_name']) ?></strong></a><small><?= e($c['email']) ?></small></div>
                    </div></td>
                    <td><?= e($c['phone']) ?></td>
                    <td class="num"><?= (int) age_from_dob($c['date_of_birth']) ?></td>
                    <td class="num"><?= (int) $c['booking_count'] ?></td>
                    <td><?= e(format_date($c['created_at'])) ?></td>
                    <td><?= $c['last_login_at'] ? e(format_datetime($c['last_login_at'])) : '—' ?></td>
                    <td><span class="badge badge-dot status-<?= e($c['status']) ?>"><?= e(ucfirst($c['status'])) ?></span></td>
                    <td class="actions"><a class="btn btn-icon btn-sm" href="<?= e(admin_url('customer-view.php?id=' . (int) $c['id'])) ?>" title="View" aria-label="View <?= e($c['full_name']) ?>"><i class="fa-regular fa-eye" aria-hidden="true"></i></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="empty-state">
        <div class="empty-icon"><i class="fa-solid fa-users" aria-hidden="true"></i></div>
        <h3><?= !array_filter($filters) ? 'No customers yet' : 'No customers match' ?></h3>
        <p><?= !array_filter($filters) ? 'Customers appear here when they create an account on the website.' : 'Try a different search.' ?></p>
    </div>
    <?php endif; ?>
</div>
<div class="mt-4"><?= pagination_html($pager, admin_url('customers.php'), $filters) ?></div>
<?php include __DIR__ . '/include/footer.php'; ?>
