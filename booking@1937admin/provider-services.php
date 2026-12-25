<?php
/**
 * Services & pricing for one provider: which catalogue services they offer, at what price and duration.
 * Empty price/duration on "add" = the catalogue defaults. A service with bookings cannot be removed — deactivate it.
 * Existing bookings keep their own snapshot (service name, price, duration), so changes never alter them.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('providers');

$id = int_param('id');
$provider = $db->getData('SELECT id, display_name, status FROM providers WHERE id = ?', [$id]);
if (!$provider) {
    flash('error', 'Provider not found.');
    redirect(admin_url('providers.php'));
}
$self = admin_url('provider-services.php?id=' . $id);
$errors = [];
$editId = int_param('edit');

/** Bookings that used this provider + service (any status). */
function provider_service_bookings($providerId, $serviceId)
{
    global $db;
    return (int) $db->getProductCount('SELECT COUNT(*) FROM bookings WHERE provider_id = ? AND service_id = ?', [$providerId, $serviceId]);
}

function valid_price_input($v)
{
    return (bool) preg_match('/^\d{1,8}(\.\d{1,2})?$/', (string) $v);
}

function valid_duration_input($v)
{
    return preg_match('/^\d{1,4}$/', (string) $v) && (int) $v >= 15 && (int) $v <= 1440;
}

if (is_post()) {
    verify_csrf();
    $action = post('action');
    $row = null;
    if ($action !== 'add') {
        $row = $db->getData(
            'SELECT ps.*, s.name FROM provider_services ps JOIN services s ON s.id = ps.service_id WHERE ps.id = ? AND ps.provider_id = ?',
            [(int) post('ps_id'), $id]
        );
        if (!$row) {
            flash('error', 'Service not found for this provider.');
            redirect($self);
        }
    }

    if ($action === 'add') {
        $service = $db->getData("SELECT * FROM services WHERE id = ? AND status = 'active'", [(int) post('service_id')]);
        $price = post('price');
        $duration = post('duration_min');
        if (!$service) {
            $errors['service_id'] = 'Choose an active service from the catalogue.';
        } elseif ($db->getProductCount('SELECT COUNT(*) FROM provider_services WHERE provider_id = ? AND service_id = ?', [$id, $service['id']]) > 0) {
            $errors['service_id'] = 'This provider already offers that service.';
        }
        if ($price !== '' && !valid_price_input($price)) {
            $errors['price'] = 'Enter a price such as 1500 or 1499.50.';
        }
        if ($duration !== '' && !valid_duration_input($duration)) {
            $errors['duration_min'] = 'Enter 15–1440 minutes.';
        }
        if (!$errors) {
            $price = $price !== '' ? $price : $service['default_price'];
            $duration = $duration !== '' ? (int) $duration : (int) $service['default_duration_min'];
            $db->insertData('INSERT INTO provider_services (provider_id, service_id, price, duration_min) VALUES (?, ?, ?, ?)', [$id, $service['id'], $price, $duration]);
            log_activity('provider.service_add', 'provider', $id, "{$service['name']} — " . money($price) . ", $duration min");
            flash('success', "“{$service['name']}” added.");
            redirect($self);
        }
    } elseif ($action === 'update') {
        $price = post('price');
        $duration = post('duration_min');
        if (!valid_price_input($price)) {
            $errors['price'] = 'Enter a price such as 1500 or 1499.50.';
        }
        if (!valid_duration_input($duration)) {
            $errors['duration_min'] = 'Enter 15–1440 minutes.';
        }
        if (!$errors) {
            $db->updateData('UPDATE provider_services SET price = ?, duration_min = ? WHERE id = ?', [$price, (int) $duration, $row['id']]);
            log_activity('provider.service_update', 'provider', $id, "{$row['name']} — " . money($price) . ", $duration min");
            flash('success', "“{$row['name']}” updated. Existing bookings keep their original price and duration.");
            redirect($self);
        }
        $editId = (int) $row['id'];
    } elseif ($action === 'toggle') {
        $new = $row['status'] === 'active' ? 'inactive' : 'active';
        $db->updateData('UPDATE provider_services SET status = ? WHERE id = ?', [$new, $row['id']]);
        log_activity('provider.service_' . ($new === 'active' ? 'activate' : 'deactivate'), 'provider', $id, $row['name']);
        flash('success', "“{$row['name']}” is now $new.");
        redirect($self);
    } elseif ($action === 'remove') {
        if (provider_service_bookings($id, $row['service_id']) > 0) {
            flash('error', "“{$row['name']}” has bookings and cannot be removed. Deactivate it instead.");
        } else {
            $db->executeStatement('DELETE FROM provider_services WHERE id = ?', [$row['id']]);
            log_activity('provider.service_remove', 'provider', $id, $row['name']);
            flash('success', "“{$row['name']}” removed.");
        }
        redirect($self);
    } else {
        flash('error', 'Unknown action.');
        redirect($self);
    }
}

$rows = $db->getAllData(
    'SELECT ps.*, s.name, s.status AS catalog_status, s.default_price, s.default_duration_min,
            (SELECT COUNT(*) FROM bookings b WHERE b.provider_id = ps.provider_id AND b.service_id = ps.service_id) AS booking_count
     FROM provider_services ps JOIN services s ON s.id = ps.service_id
     WHERE ps.provider_id = ? ORDER BY s.sort_order, s.name', [$id]) ?: [];
$available = $db->getAllData(
    "SELECT id, name, default_price, default_duration_min FROM services
     WHERE status = 'active' AND id NOT IN (SELECT service_id FROM provider_services WHERE provider_id = ?) ORDER BY sort_order, name", [$id]) ?: [];

$pageTitle = 'Services — ' . $provider['display_name'];
$activeMenu = 'providers';
$breadcrumbs = ['Providers' => 'providers.php', $provider['display_name'] => 'provider-view.php?id=' . $id, 'Services' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Services &amp; pricing</h1>
        <p><?= e($provider['display_name']) ?> — choose services from the catalogue and set this provider’s own price and duration.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(admin_url('provider-view.php?id=' . $id)) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to provider</a>
        <a class="btn" href="<?= e(admin_url('provider-availability.php?id=' . $id)) ?>"><i class="fa-regular fa-clock" aria-hidden="true"></i> Availability</a>
    </div>
</div>

<div class="detail-grid">
    <div class="card">
        <div class="card-header"><h2>Offered services</h2><span class="text-sm text-muted"><?= count($rows) ?></span></div>
        <?php if ($rows): ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Service</th><th>Duration</th><th>Price</th><th>Status</th><th>Bookings</th><th class="text-right">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): $isEdit = $editId === (int) $r['id']; ?>
                <tr>
                    <td><strong><?= e($r['name']) ?></strong><?php if ($r['catalog_status'] !== 'active'): ?><div class="text-xs text-danger">Catalogue service inactive — not bookable</div><?php endif; ?></td>
                    <?php if ($isEdit): ?>
                    <td colspan="2">
                        <form id="edit-form" class="d-flex flex-wrap gap-2" method="post" action="<?= e($self) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="update"><input type="hidden" name="ps_id" value="<?= (int) $r['id'] ?>">
                            <label class="sr-only" for="edit-duration">Duration (minutes)</label>
                            <input class="form-control<?= invalid_class($errors, 'duration_min') ?>" id="edit-duration" name="duration_min" inputmode="numeric" value="<?= e($errors ? post('duration_min') : $r['duration_min']) ?>" size="5"<?= field_aria($errors, 'duration_min') ?>>
                            <label class="sr-only" for="edit-price">Price</label>
                            <input class="form-control<?= invalid_class($errors, 'price') ?>" id="edit-price" name="price" inputmode="decimal" value="<?= e($errors ? post('price') : $r['price']) ?>" size="8"<?= field_aria($errors, 'price') ?>>
                            <?= field_error($errors, 'duration_min') ?><?= field_error($errors, 'price') ?>
                        </form>
                    </td>
                    <?php else: ?>
                    <td><?= (int) $r['duration_min'] ?> min</td>
                    <td><?= e(money($r['price'])) ?></td>
                    <?php endif; ?>
                    <td><span class="badge badge-dot status-<?= e($r['status']) ?>"><?= e(ucfirst($r['status'])) ?></span></td>
                    <td><?= (int) $r['booking_count'] ?></td>
                    <td class="table-actions text-right">
                        <?php if ($isEdit): ?>
                        <button class="btn btn-sm btn-primary" type="submit" form="edit-form">Save</button>
                        <a class="btn btn-sm btn-ghost" href="<?= e($self) ?>">Cancel</a>
                        <?php else: ?>
                        <a class="btn btn-icon btn-sm" href="<?= e($self . '&edit=' . (int) $r['id']) ?>" title="Edit price and duration" aria-label="Edit <?= e($r['name']) ?>"><i class="fa-regular fa-pen-to-square" aria-hidden="true"></i></a>
                        <form method="post" action="<?= e($self) ?>">
                            <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="ps_id" value="<?= (int) $r['id'] ?>">
                            <button class="btn btn-icon btn-sm" type="submit" title="<?= $r['status'] === 'active' ? 'Deactivate' : 'Activate' ?>" aria-label="<?= $r['status'] === 'active' ? 'Deactivate' : 'Activate' ?> <?= e($r['name']) ?>"><i class="fa-solid <?= $r['status'] === 'active' ? 'fa-toggle-on' : 'fa-toggle-off' ?>" aria-hidden="true"></i></button>
                        </form>
                        <?php if ((int) $r['booking_count'] === 0): ?>
                        <form method="post" action="<?= e($self) ?>" data-confirm="Remove “<?= e($r['name']) ?>” from this provider?">
                            <?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="ps_id" value="<?= (int) $r['id'] ?>">
                            <button class="btn btn-icon btn-sm" type="submit" title="Remove" aria-label="Remove <?= e($r['name']) ?>"><i class="fa-regular fa-trash-can" aria-hidden="true"></i></button>
                        </form>
                        <?php else: ?>
                        <button class="btn btn-icon btn-sm" type="button" disabled title="Has bookings — deactivate instead" aria-label="Remove (not possible: has bookings)"><i class="fa-regular fa-trash-can" aria-hidden="true"></i></button>
                        <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-solid fa-tags" aria-hidden="true"></i></div>
            <h3>No services yet</h3>
            <p>Add at least one service — customers book a provider for a specific service.</p>
        </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-header"><h2>Add a service</h2></div>
        <div class="card-body">
            <?php if ($available): ?>
            <form method="post" action="<?= e($self) ?>" data-loading novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <div class="form-group">
                    <label class="form-label" for="service_id">Service <span class="req">*</span></label>
                    <select class="form-select<?= invalid_class($errors, 'service_id') ?>" id="service_id" name="service_id" required<?= field_aria($errors, 'service_id') ?>>
                        <option value="">Choose…</option>
                        <?php foreach ($available as $s): ?>
                        <option value="<?= (int) $s['id'] ?>" <?= (int) post('service_id') === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?> — <?= e(money($s['default_price'])) ?>, <?= (int) $s['default_duration_min'] ?> min</option>
                        <?php endforeach; ?>
                    </select>
                    <?= field_error($errors, 'service_id') ?>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="price">Price</label>
                        <input class="form-control<?= invalid_class($errors, 'price') ?>" id="price" name="price" inputmode="decimal" value="<?= e(post('price')) ?>" placeholder="Default"<?= field_aria($errors, 'price') ?>>
                        <?= field_error($errors, 'price') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="duration_min">Duration (min)</label>
                        <input class="form-control<?= invalid_class($errors, 'duration_min') ?>" id="duration_min" name="duration_min" inputmode="numeric" value="<?= e(post('duration_min')) ?>" placeholder="Default"<?= field_aria($errors, 'duration_min') ?>>
                        <?= field_error($errors, 'duration_min') ?>
                    </div>
                </div>
                <p class="form-help">Leave price or duration empty to use the catalogue default.</p>
                <button class="btn btn-primary btn-block" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add service</button>
            </form>
            <?php else: ?>
            <p class="text-sm text-muted mb-0">Every active catalogue service is already added. Create more in <a href="<?= e(admin_url('services.php')) ?>">Services &amp; pricing</a>.</p>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
