<?php
/** Provider list with status tabs, search and filters. */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('providers');

$status   = in_array(get('status'), PROVIDER_STATUSES, true) ? get('status') : '';
$q        = mb_substr(get('q'), 0, 100);
$category = int_param('category');
$active   = in_array(get('active'), ['1', '0'], true) ? get('active') : '';
$source   = in_array(get('source'), ['admin', 'application'], true) ? get('source') : '';

$where = [];
$params = [];
if ($status !== '') {
    $where[] = 'p.status = ?';
    $params[] = $status;
}
if ($q !== '') {
    $where[] = '(p.display_name LIKE ? OR p.city LIKE ? OR p.email LIKE ? OR p.phone LIKE ?)';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($category) {
    $where[] = 'p.category_id = ?';
    $params[] = $category;
}
if ($active !== '') {
    $where[] = 'p.is_active = ?';
    $params[] = (int) $active;
}
if ($source !== '') {
    $where[] = 'p.source = ?';
    $params[] = $source;
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$total = $db->getProductCount("SELECT COUNT(*) FROM providers p $whereSql", $params);
$pager = paginate($total, 20, int_param('page') ?: 1);
$providers = $db->getAllData(
    "SELECT p.*, c.name AS category_name, " . visible_providers_sql('p') . " AS is_visible,
            (SELECT COUNT(*) FROM provider_services ps WHERE ps.provider_id = p.id AND ps.status = 'active') AS service_count
       FROM providers p JOIN categories c ON c.id = p.category_id
       $whereSql
      ORDER BY FIELD(p.status, 'pending', 'approved', 'suspended', 'rejected'), p.created_at DESC
      LIMIT {$pager['per_page']} OFFSET {$pager['offset']}",
    $params
) ?: [];

$counts = ['' => $db->getProductCount('SELECT COUNT(*) FROM providers')];
foreach ($db->getAllData('SELECT status, COUNT(*) AS n FROM providers GROUP BY status') ?: [] as $row) {
    $counts[$row['status']] = (int) $row['n'];
}
$categories = $db->getAllData('SELECT id, name FROM categories ORDER BY sort_order, name') ?: [];
$filters = ['status' => $status, 'q' => $q, 'category' => $category ?: '', 'active' => $active, 'source' => $source];

$pageTitle = 'Providers';
$breadcrumbs = ['Operations' => null, 'Providers' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Providers</h1>
        <p>Only approved, active, ID-verified providers aged <?= minimum_age() ?>+ are shown on the website.</p>
    </div>
    <div class="actions"><a class="btn btn-primary" href="<?= e(admin_url('provider-form.php')) ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add provider</a></div>
</div>

<div class="tabs" role="navigation" aria-label="Filter by status">
    <?php foreach (['' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'suspended' => 'Suspended', 'rejected' => 'Rejected'] as $key => $label): ?>
    <a class="tab <?= $status === $key ? 'is-active' : '' ?>" href="<?= e(admin_url('providers.php' . ($key !== '' ? '?status=' . $key : ''))) ?>" <?= $status === $key ? 'aria-current="page"' : '' ?>>
        <?= e($label) ?> <span class="badge <?= $key === 'pending' && !empty($counts['pending']) ? 'badge-warning' : '' ?>"><?= (int) ($counts[$key] ?? 0) ?></span>
    </a>
    <?php endforeach; ?>
</div>

<form class="filter-bar" method="get" action="<?= e(admin_url('providers.php')) ?>">
    <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
    <div class="form-group grow">
        <label class="form-label" for="q">Search</label>
        <input class="form-control" id="q" name="q" value="<?= e($q) ?>" placeholder="Name, city, email or phone">
    </div>
    <div class="form-group">
        <label class="form-label" for="category">Category</label>
        <select class="form-select" id="category" name="category">
            <option value="">All</option>
            <?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $category === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
        </select>
    </div>
    <div class="form-group">
        <label class="form-label" for="active">Active</label>
        <select class="form-select" id="active" name="active">
            <option value="">Any</option>
            <option value="1" <?= $active === '1' ? 'selected' : '' ?>>Active</option>
            <option value="0" <?= $active === '0' ? 'selected' : '' ?>>Inactive</option>
        </select>
    </div>
    <div class="form-group">
        <label class="form-label" for="source">Source</label>
        <select class="form-select" id="source" name="source">
            <option value="">Any</option>
            <option value="application" <?= $source === 'application' ? 'selected' : '' ?>>Website application</option>
            <option value="admin" <?= $source === 'admin' ? 'selected' : '' ?>>Added by admin</option>
        </select>
    </div>
    <div class="filter-actions">
        <button class="btn btn-primary" type="submit">Filter</button>
        <a class="btn btn-ghost" href="<?= e(admin_url('providers.php')) ?>">Reset</a>
    </div>
</form>

<div class="card">
    <?php if ($providers): ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Provider</th><th>Category</th><th class="num">Age</th><th>Status</th><th>On website</th><th class="num">Services</th><th>Added</th><th class="actions">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($providers as $p): ?>
                <tr>
                    <td><div class="cell-user">
                        <img class="table-thumb" src="<?= e(upload_url($p['photo'])) ?>" alt="">
                        <div><a href="<?= e(admin_url('provider-view.php?id=' . (int) $p['id'])) ?>"><strong><?= e($p['display_name']) ?></strong></a>
                        <small><?= e($p['city'] ?: '—') ?><?= (int) $p['is_featured'] ? ' · <i class="fa-solid fa-star text-accent" aria-label="Featured"></i>' : '' ?></small></div>
                    </div></td>
                    <td><?= e($p['category_name']) ?></td>
                    <td class="num"><?= (int) age_from_dob($p['date_of_birth']) ?></td>
                    <td><span class="badge badge-dot status-<?= e($p['status']) ?>"><?= e(ucfirst($p['status'])) ?></span>
                        <?php if (!(int) $p['id_verified']): ?><br><small class="text-muted">ID not verified</small><?php endif; ?></td>
                    <td><?= (int) $p['is_visible'] ? '<span class="badge badge-success">Visible</span>' : '<span class="badge">Hidden</span>' ?></td>
                    <td class="num"><?= (int) $p['service_count'] ?></td>
                    <td><?= e(format_date($p['created_at'])) ?><br><small class="text-muted"><?= $p['source'] === 'application' ? 'Application' : 'Admin' ?></small></td>
                    <td class="actions"><span class="table-actions">
                        <a class="btn btn-icon btn-sm" href="<?= e(admin_url('provider-view.php?id=' . (int) $p['id'])) ?>" title="View" aria-label="View <?= e($p['display_name']) ?>"><i class="fa-regular fa-eye" aria-hidden="true"></i></a>
                        <a class="btn btn-icon btn-sm" href="<?= e(admin_url('provider-form.php?id=' . (int) $p['id'])) ?>" title="Edit" aria-label="Edit <?= e($p['display_name']) ?>"><i class="fa-regular fa-pen-to-square" aria-hidden="true"></i></a>
                    </span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="empty-state">
        <div class="empty-icon"><i class="fa-solid fa-user-tie" aria-hidden="true"></i></div>
        <h3><?= $total === 0 && !array_filter($filters) ? 'No providers yet' : 'No providers match' ?></h3>
        <p><?= !array_filter($filters) ? 'Add a provider, or wait for applications from the “Become a companion” page.' : 'Try a different search or filter.' ?></p>
    </div>
    <?php endif; ?>
</div>
<div class="mt-4"><?= pagination_html($pager, '/' . ltrim(admin_url('providers.php'), '/'), $filters) ?></div>
<?php include __DIR__ . '/include/footer.php'; ?>
