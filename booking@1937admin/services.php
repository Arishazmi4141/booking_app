<?php
/**
 * Master service catalogue with default duration and price.
 * Providers offer these services with their own price/duration (provider-services.php, Phase 6).
 * A service used by any provider or booking cannot be deleted — deactivate it instead.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('catalog');

$errors = [];
$editId = int_param('edit');
$showForm = $editId > 0 || get('add') === '1';
$editing = $editId ? $db->getData('SELECT * FROM services WHERE id = ?', [$editId]) : null;
if ($editId && !$editing) {
    flash('error', 'Service not found.');
    redirect(admin_url('services.php'));
}

/** How many providers / bookings use the service. */
function service_usage($id)
{
    global $db;
    return $db->getProductCount('SELECT COUNT(*) FROM provider_services WHERE service_id = ?', [$id])
         + $db->getProductCount('SELECT COUNT(*) FROM bookings WHERE service_id = ?', [$id]);
}

if (is_post()) {
    verify_csrf();
    $action = post('action');
    $id = (int) post('id');
    $target = $id ? $db->getData('SELECT * FROM services WHERE id = ?', [$id]) : null;
    if ($id && !$target) {
        flash('error', 'Service not found.');
        redirect(admin_url('services.php'));
    }

    if ($action === 'save') {
        $name = post('name');
        $slug = $db->slug(post('slug') !== '' ? post('slug') : $name);
        $description = post('description');
        $duration = post('default_duration_min');
        $price = post('default_price');
        $sort = post('sort_order', '0');
        $status = post('status') === 'inactive' ? 'inactive' : 'active';

        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'Enter a name (up to 100 characters).';
        }
        if ($slug === '' || strlen($slug) > 120) {
            $errors['slug'] = 'Enter a slug using letters, numbers and dashes.';
        } elseif ($db->getProductCount('SELECT COUNT(*) FROM services WHERE slug = ? AND id <> ?', [$slug, $id]) > 0) {
            $errors['slug'] = 'Another service already uses this slug.';
        }
        if (mb_strlen($description) > 1000) {
            $errors['description'] = 'Keep the description under 1000 characters.';
        }
        if (!preg_match('/^\d{1,4}$/', $duration) || (int) $duration < 15 || (int) $duration > 1440) {
            $errors['default_duration_min'] = 'Enter a duration between 15 and 1440 minutes.';
        }
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $price)) {
            $errors['default_price'] = 'Enter a price such as 1500 or 1499.50.';
        }
        if (!preg_match('/^-?\d{1,4}$/', $sort)) {
            $errors['sort_order'] = 'Enter a whole number.';
        }

        if (!$errors) {
            $params = [$name, $slug, $description !== '' ? $description : null, (int) $duration, $price, (int) $sort, $status];
            if ($target) {
                $db->updateData('UPDATE services SET name = ?, slug = ?, description = ?, default_duration_min = ?, default_price = ?, sort_order = ?, status = ? WHERE id = ?', array_merge($params, [$id]));
                log_activity('service.update', 'service', $id, "$name — " . money($price) . ", {$duration} min");
            } else {
                $id = (int) $db->insertData('INSERT INTO services (name, slug, description, default_duration_min, default_price, sort_order, status) VALUES (?, ?, ?, ?, ?, ?, ?)', $params);
                log_activity('service.create', 'service', $id, "$name — " . money($price) . ", {$duration} min");
            }
            flash('success', "Service \"$name\" saved.");
            redirect(admin_url('services.php'));
        }
        $showForm = true;
        $editing = $target;
    } elseif ($action === 'toggle_status' && $target) {
        $new = $target['status'] === 'active' ? 'inactive' : 'active';
        $db->updateData('UPDATE services SET status = ? WHERE id = ?', [$new, $id]);
        log_activity('service.' . ($new === 'active' ? 'activate' : 'deactivate'), 'service', $id, $target['name']);
        flash('success', "\"{$target['name']}\" is now $new.");
        redirect(admin_url('services.php'));
    } elseif ($action === 'delete' && $target) {
        if (service_usage($id) > 0) {
            flash('error', "\"{$target['name']}\" is used by providers or bookings and cannot be deleted. Deactivate it instead.");
        } elseif ($db->executeStatement('DELETE FROM services WHERE id = ?', [$id])) {
            log_activity('service.delete', 'service', $id, $target['name']);
            flash('success', "Service \"{$target['name']}\" deleted.");
        } else {
            flash('error', 'The service could not be deleted.');
        }
        redirect(admin_url('services.php'));
    } else {
        redirect(admin_url('services.php'));
    }
}

$services = $db->getAllData(
    'SELECT s.*,
            (SELECT COUNT(*) FROM provider_services ps WHERE ps.service_id = s.id) AS provider_count,
            (SELECT COUNT(*) FROM bookings b WHERE b.service_id = s.id) AS booking_count
       FROM services s ORDER BY s.sort_order, s.name'
) ?: [];

if ($errors) {
    $values = ['name' => post('name'), 'slug' => post('slug'), 'description' => post('description'),
               'default_duration_min' => post('default_duration_min'), 'default_price' => post('default_price'),
               'sort_order' => post('sort_order'), 'status' => post('status')];
} elseif ($editing) {
    $values = $editing;
    $values['default_price'] = rtrim(rtrim($editing['default_price'], '0'), '.');
} else {
    $values = ['name' => '', 'slug' => '', 'description' => '', 'default_duration_min' => 60, 'default_price' => '',
               'sort_order' => count($services) + 1, 'status' => 'active'];
}

$pageTitle = 'Services';
$breadcrumbs = ['Catalogue' => null, 'Services' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Services &amp; pricing</h1>
        <p>The master list of services. Each provider can offer a service at their own price and duration.</p>
    </div>
    <div class="actions"><a class="btn btn-primary" href="<?= e(admin_url('services.php?add=1')) ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add service</a></div>
</div>

<?php if ($showForm): ?>
<div class="card mb-5">
    <div class="card-header"><h2><?= $editing ? 'Edit service: ' . e($editing['name']) : 'New service' ?></h2></div>
    <form class="card-body" method="post" action="<?= e(admin_url('services.php' . ($editing ? '?edit=' . (int) $editing['id'] : '?add=1'))) ?>" data-loading novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="name">Name <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'name') ?>" id="name" name="name" value="<?= e($values['name']) ?>" maxlength="100" required<?= field_aria($errors, 'name') ?>>
                <?= field_error($errors, 'name') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="slug">Slug</label>
                <input class="form-control<?= invalid_class($errors, 'slug') ?>" id="slug" name="slug" value="<?= e($values['slug']) ?>" maxlength="120"<?= field_aria($errors, 'slug') ?>>
                <div class="form-help">Leave blank to create it from the name.</div>
                <?= field_error($errors, 'slug') ?>
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="description">Description</label>
            <textarea class="form-control<?= invalid_class($errors, 'description') ?>" id="description" name="description" maxlength="1000" rows="3"<?= field_aria($errors, 'description') ?>><?= e($values['description']) ?></textarea>
            <div class="form-help">Keep it factual and non-explicit — it is shown publicly.</div>
            <?= field_error($errors, 'description') ?>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="default_duration_min">Default duration (minutes) <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'default_duration_min') ?>" id="default_duration_min" name="default_duration_min" type="number" min="15" max="1440" step="5" value="<?= e($values['default_duration_min']) ?>" required<?= field_aria($errors, 'default_duration_min') ?>>
                <?= field_error($errors, 'default_duration_min') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="default_price">Default price (<?= e(setting('currency_symbol', '₹')) ?>) <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'default_price') ?>" id="default_price" name="default_price" inputmode="decimal" value="<?= e($values['default_price']) ?>" required<?= field_aria($errors, 'default_price') ?>>
                <?= field_error($errors, 'default_price') ?>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="sort_order">Display order</label>
                <input class="form-control<?= invalid_class($errors, 'sort_order') ?>" id="sort_order" name="sort_order" type="number" value="<?= e($values['sort_order']) ?>"<?= field_aria($errors, 'sort_order') ?>>
                <?= field_error($errors, 'sort_order') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="status">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="active" <?= $values['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $values['status'] === 'inactive' ? 'selected' : '' ?>>Inactive (cannot be booked)</option>
                </select>
            </div>
        </div>
        <div class="form-actions">
            <a class="btn btn-ghost" href="<?= e(admin_url('services.php')) ?>">Cancel</a>
            <button class="btn btn-primary" type="submit">Save service</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Service</th><th class="num">Duration</th><th class="num">Default price</th><th class="num">Providers</th><th>Status</th><th class="actions">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($services as $s): $used = (int) $s['provider_count'] + (int) $s['booking_count']; ?>
                <tr>
                    <td><strong><?= e($s['name']) ?></strong>
                        <?php if ($s['description']): ?><br><small class="text-muted"><?= e(str_limit($s['description'], 90)) ?></small><?php endif; ?></td>
                    <td class="num"><?= (int) $s['default_duration_min'] ?> min</td>
                    <td class="num"><?= e(money($s['default_price'])) ?></td>
                    <td class="num"><?= (int) $s['provider_count'] ?></td>
                    <td><span class="badge badge-dot status-<?= e($s['status']) ?>"><?= e(ucfirst($s['status'])) ?></span></td>
                    <td class="actions"><span class="table-actions">
                        <a class="btn btn-icon btn-sm" href="<?= e(admin_url('services.php?edit=' . (int) $s['id'])) ?>" title="Edit" aria-label="Edit <?= e($s['name']) ?>"><i class="fa-regular fa-pen-to-square" aria-hidden="true"></i></a>
                        <form method="post" data-confirm="<?= $s['status'] === 'active' ? 'Deactivate' : 'Activate' ?> &quot;<?= e($s['name']) ?>&quot;?">
                            <?= csrf_field() ?><input type="hidden" name="action" value="toggle_status"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                            <button class="btn btn-icon btn-sm" type="submit" title="<?= $s['status'] === 'active' ? 'Deactivate' : 'Activate' ?>" aria-label="<?= $s['status'] === 'active' ? 'Deactivate' : 'Activate' ?> <?= e($s['name']) ?>"><i class="fa-regular <?= $s['status'] === 'active' ? 'fa-eye-slash' : 'fa-eye' ?>" aria-hidden="true"></i></button>
                        </form>
                        <form method="post" data-confirm="Delete the service &quot;<?= e($s['name']) ?>&quot;? This cannot be undone.">
                            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                            <button class="btn btn-icon btn-sm" type="submit" title="<?= $used ? 'In use — deactivate instead' : 'Delete' ?>" aria-label="Delete <?= e($s['name']) ?>" <?= $used ? 'disabled' : '' ?>><i class="fa-regular fa-trash-can" aria-hidden="true"></i></button>
                        </form>
                    </span></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$services): ?>
                <tr><td colspan="6" class="text-center text-muted">No services yet.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
