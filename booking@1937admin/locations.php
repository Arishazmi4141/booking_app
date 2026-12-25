<?php
/**
 * Company locations (branches) customers can choose instead of their own address.
 * Exactly one active location can be the default (pre-selected in the booking form).
 * A location used by any booking cannot be deleted — deactivate it instead.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('locations');

$errors = [];
$editId = int_param('edit');
$showForm = $editId > 0 || get('add') === '1';
$editing = $editId ? $db->getData('SELECT * FROM company_locations WHERE id = ?', [$editId]) : null;
if ($editId && !$editing) {
    flash('error', 'Location not found.');
    redirect(admin_url('locations.php'));
}

/** Make $id the only default location (in a transaction). */
function make_default_location($id)
{
    global $db;
    $db->startTransaction();
    $db->updateData('UPDATE company_locations SET is_default = 0 WHERE is_default = 1 AND id <> ?', [$id]);
    $db->updateData("UPDATE company_locations SET is_default = 1 WHERE id = ? AND status = 'active'", [$id]);
    $db->commitTransaction();
}

if (is_post()) {
    verify_csrf();
    $action = post('action');
    $id = (int) post('id');
    $target = $id ? $db->getData('SELECT * FROM company_locations WHERE id = ?', [$id]) : null;
    if ($id && !$target) {
        flash('error', 'Location not found.');
        redirect(admin_url('locations.php'));
    }

    if ($action === 'save') {
        $v = [
            'name'         => post('name'),
            'address_line' => post('address_line'),
            'city'         => post('city'),
            'state'        => post('state'),
            'postal_code'  => post('postal_code'),
            'country'      => post('country') !== '' ? post('country') : 'India',
            'latitude'     => post('latitude'),
            'longitude'    => post('longitude'),
            'phone'        => post('phone'),
            'status'       => post('status') === 'inactive' ? 'inactive' : 'active',
        ];
        $makeDefault = post('is_default') === '1';

        if ($v['name'] === '' || mb_strlen($v['name']) > 100)                  { $errors['name'] = 'Enter a name (up to 100 characters).'; }
        if ($v['address_line'] === '' || mb_strlen($v['address_line']) > 255)  { $errors['address_line'] = 'Enter the street address (up to 255 characters).'; }
        if ($v['city'] === '' || mb_strlen($v['city']) > 100)                  { $errors['city'] = 'Enter the city.'; }
        if (mb_strlen($v['state']) > 100)                                      { $errors['state'] = 'Too long.'; }
        if ($v['postal_code'] !== '' && !preg_match('/^[A-Za-z0-9 -]{3,12}$/', $v['postal_code'])) { $errors['postal_code'] = 'Enter a valid PIN / postal code.'; }
        if (mb_strlen($v['country']) > 60)                                     { $errors['country'] = 'Too long.'; }
        if ($v['phone'] !== '' && !valid_phone($v['phone']))                   { $errors['phone'] = 'Enter a valid phone number.'; }

        $hasLat = $v['latitude'] !== '';
        $hasLng = $v['longitude'] !== '';
        if ($hasLat !== $hasLng) {
            $errors['latitude'] = 'Enter both latitude and longitude, or pick the point on the map.';
        } elseif ($hasLat) {
            if (!is_numeric($v['latitude']) || (float) $v['latitude'] < -90 || (float) $v['latitude'] > 90) {
                $errors['latitude'] = 'Latitude must be between -90 and 90.';
            }
            if (!is_numeric($v['longitude']) || (float) $v['longitude'] < -180 || (float) $v['longitude'] > 180) {
                $errors['longitude'] = 'Longitude must be between -180 and 180.';
            }
        }
        if ($makeDefault && $v['status'] !== 'active') {
            $errors['is_default'] = 'Only an active location can be the default.';
        }

        if (!$errors) {
            $params = [
                $v['name'], $v['address_line'], $v['city'], $v['state'] ?: null, $v['postal_code'] ?: null, $v['country'],
                $hasLat ? round((float) $v['latitude'], 7) : null, $hasLng ? round((float) $v['longitude'], 7) : null,
                $v['phone'] ?: null, $v['status'],
            ];
            if ($target) {
                $db->updateData(
                    'UPDATE company_locations SET name = ?, address_line = ?, city = ?, state = ?, postal_code = ?, country = ?,
                            latitude = ?, longitude = ?, phone = ?, status = ? WHERE id = ?',
                    array_merge($params, [$id])
                );
                log_activity('location.update', 'company_location', $id, $v['name']);
            } else {
                $id = (int) $db->insertData(
                    'INSERT INTO company_locations (name, address_line, city, state, postal_code, country, latitude, longitude, phone, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    $params
                );
                log_activity('location.create', 'company_location', $id, $v['name']);
            }
            // Default handling: an inactive location can never stay default; the first active location becomes default.
            if ($v['status'] !== 'active') {
                $db->updateData('UPDATE company_locations SET is_default = 0 WHERE id = ?', [$id]);
            } elseif ($makeDefault || !$db->getProductCount("SELECT COUNT(*) FROM company_locations WHERE is_default = 1 AND status = 'active'")) {
                make_default_location($id);
            }
            flash('success', "Location \"{$v['name']}\" saved.");
            redirect(admin_url('locations.php'));
        }
        $showForm = true;
        $editing = $target;
    } elseif ($action === 'make_default' && $target) {
        if ($target['status'] !== 'active') {
            flash('error', 'Activate the location before making it the default.');
        } else {
            make_default_location($id);
            log_activity('location.default', 'company_location', $id, $target['name']);
            flash('success', "\"{$target['name']}\" is now the default location.");
        }
        redirect(admin_url('locations.php'));
    } elseif ($action === 'toggle_status' && $target) {
        $new = $target['status'] === 'active' ? 'inactive' : 'active';
        $db->updateData('UPDATE company_locations SET status = ?, is_default = IF(? = \'inactive\', 0, is_default) WHERE id = ?', [$new, $new, $id]);
        log_activity('location.' . ($new === 'active' ? 'activate' : 'deactivate'), 'company_location', $id, $target['name']);
        $msg = "\"{$target['name']}\" is now $new.";
        if ($new === 'inactive' && (int) $target['is_default']) {
            $msg .= ' It was the default — choose a new default location.';
        }
        flash('success', $msg);
        redirect(admin_url('locations.php'));
    } elseif ($action === 'delete' && $target) {
        $used = $db->getProductCount('SELECT COUNT(*) FROM bookings WHERE company_location_id = ?', [$id]);
        if ($used > 0) {
            flash('error', "\"{$target['name']}\" is used by $used booking(s) and cannot be deleted. Deactivate it instead.");
        } elseif ($db->executeStatement('DELETE FROM company_locations WHERE id = ?', [$id])) {
            log_activity('location.delete', 'company_location', $id, $target['name']);
            flash('success', "Location \"{$target['name']}\" deleted.");
        } else {
            flash('error', 'The location could not be deleted.');
        }
        redirect(admin_url('locations.php'));
    } else {
        redirect(admin_url('locations.php'));
    }
}

$locations = $db->getAllData(
    'SELECT l.*, (SELECT COUNT(*) FROM bookings b WHERE b.company_location_id = l.id) AS booking_count
       FROM company_locations l ORDER BY l.status, l.is_default DESC, l.name'
) ?: [];

$fields = ['name', 'address_line', 'city', 'state', 'postal_code', 'country', 'latitude', 'longitude', 'phone', 'status'];
if ($errors) {
    $values = [];
    foreach ($fields as $f) {
        $values[$f] = post($f);
    }
    $values['is_default'] = post('is_default') === '1' ? 1 : 0;
} elseif ($editing) {
    $values = $editing;
} else {
    $values = array_fill_keys($fields, '');
    $values['country'] = 'India';
    $values['status'] = 'active';
    $values['is_default'] = $locations ? 0 : 1;
}

$pageTitle = 'Company locations';
$breadcrumbs = ['Catalogue' => null, 'Locations' => null];
if ($showForm) {
    $extraCss = ['libs/leaflet/leaflet.css'];
    $extraJs = ['libs/leaflet/leaflet.js', 'js/map-picker.js'];
}
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Company locations</h1>
        <p>Branches customers can choose as the meeting place. The default location is pre-selected in the booking form.</p>
    </div>
    <div class="actions"><a class="btn btn-primary" href="<?= e(admin_url('locations.php?add=1')) ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add location</a></div>
</div>

<?php if ($showForm): ?>
<div class="card mb-5">
    <div class="card-header"><h2><?= $editing ? 'Edit location: ' . e($editing['name']) : 'New location' ?></h2></div>
    <form class="card-body" method="post" action="<?= e(admin_url('locations.php' . ($editing ? '?edit=' . (int) $editing['id'] : '?add=1'))) ?>" data-loading novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
        <div class="grid grid-2">
            <div>
                <div class="form-group">
                    <label class="form-label" for="name">Location name <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'name') ?>" id="name" name="name" value="<?= e($values['name']) ?>" maxlength="100" required placeholder="e.g. Bandra Lounge"<?= field_aria($errors, 'name') ?>>
                    <?= field_error($errors, 'name') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="address_line">Street address <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'address_line') ?>" id="address_line" name="address_line" value="<?= e($values['address_line']) ?>" maxlength="255" required<?= field_aria($errors, 'address_line') ?>>
                    <?= field_error($errors, 'address_line') ?>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="city">City <span class="req">*</span></label>
                        <input class="form-control<?= invalid_class($errors, 'city') ?>" id="city" name="city" value="<?= e($values['city']) ?>" maxlength="100" required<?= field_aria($errors, 'city') ?>>
                        <?= field_error($errors, 'city') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="state">State</label>
                        <input class="form-control<?= invalid_class($errors, 'state') ?>" id="state" name="state" value="<?= e($values['state']) ?>" maxlength="100"<?= field_aria($errors, 'state') ?>>
                        <?= field_error($errors, 'state') ?>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="postal_code">PIN code</label>
                        <input class="form-control<?= invalid_class($errors, 'postal_code') ?>" id="postal_code" name="postal_code" value="<?= e($values['postal_code']) ?>" maxlength="12"<?= field_aria($errors, 'postal_code') ?>>
                        <?= field_error($errors, 'postal_code') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="country">Country</label>
                        <input class="form-control<?= invalid_class($errors, 'country') ?>" id="country" name="country" value="<?= e($values['country']) ?>" maxlength="60"<?= field_aria($errors, 'country') ?>>
                        <?= field_error($errors, 'country') ?>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="phone">Phone</label>
                        <input class="form-control<?= invalid_class($errors, 'phone') ?>" id="phone" name="phone" type="tel" value="<?= e($values['phone']) ?>" maxlength="20"<?= field_aria($errors, 'phone') ?>>
                        <?= field_error($errors, 'phone') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="status">Status</label>
                        <select class="form-select" id="status" name="status">
                            <option value="active" <?= $values['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="inactive" <?= $values['status'] === 'inactive' ? 'selected' : '' ?>>Inactive (hidden from customers)</option>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label class="check"><input type="checkbox" name="is_default" value="1" <?= (int) $values['is_default'] ? 'checked' : '' ?>> Default location (pre-selected for customers)</label>
                    <?= field_error($errors, 'is_default') ?>
                </div>
            </div>

            <div>
                <div class="form-group" data-map-picker data-lat-input="#latitude" data-lng-input="#longitude" data-country="in"
                     data-fill='{"address":"#address_line","city":"#city","state":"#state","postcode":"#postal_code"}'>
                    <label class="form-label" for="map-query">Map position</label>
                    <div class="map-search">
                        <input class="form-control" id="map-query" type="search" data-map-query placeholder="Search an address or place" autocomplete="off">
                        <button class="btn" type="button" data-map-search><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><span class="sr-only">Search</span></button>
                        <button class="btn" type="button" data-map-locate title="Use my current location"><i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i><span class="sr-only">Use my current location</span></button>
                    </div>
                    <ul class="map-results" data-map-results aria-live="polite"></ul>
                    <div class="map-picker" data-map></div>
                    <div class="form-help">Search, then click the map or drag the pin to the exact entrance.</div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="latitude">Latitude</label>
                        <input class="form-control<?= invalid_class($errors, 'latitude') ?>" id="latitude" name="latitude" inputmode="decimal" value="<?= e($values['latitude']) ?>"<?= field_aria($errors, 'latitude') ?>>
                        <?= field_error($errors, 'latitude') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="longitude">Longitude</label>
                        <input class="form-control<?= invalid_class($errors, 'longitude') ?>" id="longitude" name="longitude" inputmode="decimal" value="<?= e($values['longitude']) ?>"<?= field_aria($errors, 'longitude') ?>>
                        <?= field_error($errors, 'longitude') ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="form-actions">
            <a class="btn btn-ghost" href="<?= e(admin_url('locations.php')) ?>">Cancel</a>
            <button class="btn btn-primary" type="submit">Save location</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <?php if ($locations): ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Location</th><th>Address</th><th>Map</th><th>Status</th><th class="actions">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($locations as $l): $lid = (int) $l['id']; ?>
                <tr>
                    <td><strong><?= e($l['name']) ?></strong><?= (int) $l['is_default'] ? ' <span class="badge badge-gold">Default</span>' : '' ?>
                        <?php if ($l['phone']): ?><br><small class="text-muted"><?= e($l['phone']) ?></small><?php endif; ?></td>
                    <td><?= e($l['address_line']) ?><br><small class="text-muted"><?= e(implode(', ', array_filter([$l['city'], $l['state'], $l['postal_code']]))) ?></small></td>
                    <td>
                        <?php if ($l['latitude'] !== null): ?>
                        <a href="https://www.openstreetmap.org/?mlat=<?= e($l['latitude']) ?>&amp;mlon=<?= e($l['longitude']) ?>#map=17/<?= e($l['latitude']) ?>/<?= e($l['longitude']) ?>" target="_blank" rel="noopener noreferrer" class="text-sm">View <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                        <?php else: ?><span class="text-muted text-sm">Not set</span><?php endif; ?>
                    </td>
                    <td><span class="badge badge-dot status-<?= e($l['status']) ?>"><?= e(ucfirst($l['status'])) ?></span></td>
                    <td class="actions"><span class="table-actions">
                        <a class="btn btn-icon btn-sm" href="<?= e(admin_url('locations.php?edit=' . $lid)) ?>" title="Edit" aria-label="Edit <?= e($l['name']) ?>"><i class="fa-regular fa-pen-to-square" aria-hidden="true"></i></a>
                        <?php if (!(int) $l['is_default'] && $l['status'] === 'active'): ?>
                        <form method="post">
                            <?= csrf_field() ?><input type="hidden" name="action" value="make_default"><input type="hidden" name="id" value="<?= (int) $lid ?>">
                            <button class="btn btn-icon btn-sm" type="submit" title="Make default" aria-label="Make <?= e($l['name']) ?> the default"><i class="fa-regular fa-star" aria-hidden="true"></i></button>
                        </form>
                        <?php endif; ?>
                        <form method="post" data-confirm="<?= $l['status'] === 'active' ? 'Deactivate' : 'Activate' ?> &quot;<?= e($l['name']) ?>&quot;?">
                            <?= csrf_field() ?><input type="hidden" name="action" value="toggle_status"><input type="hidden" name="id" value="<?= (int) $lid ?>">
                            <button class="btn btn-icon btn-sm" type="submit" title="<?= $l['status'] === 'active' ? 'Deactivate' : 'Activate' ?>" aria-label="<?= $l['status'] === 'active' ? 'Deactivate' : 'Activate' ?> <?= e($l['name']) ?>"><i class="fa-regular <?= $l['status'] === 'active' ? 'fa-eye-slash' : 'fa-eye' ?>" aria-hidden="true"></i></button>
                        </form>
                        <form method="post" data-confirm="Delete &quot;<?= e($l['name']) ?>&quot;? This cannot be undone.">
                            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $lid ?>">
                            <button class="btn btn-icon btn-sm" type="submit" title="<?= (int) $l['booking_count'] ? 'In use — deactivate instead' : 'Delete' ?>" aria-label="Delete <?= e($l['name']) ?>" <?= (int) $l['booking_count'] ? 'disabled' : '' ?>><i class="fa-regular fa-trash-can" aria-hidden="true"></i></button>
                        </form>
                    </span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="empty-state">
        <div class="empty-icon"><i class="fa-solid fa-location-dot" aria-hidden="true"></i></div>
        <h3>No locations yet</h3>
        <p>Add at least one branch so customers can choose to meet at a company location.</p>
        <a class="btn btn-primary" href="<?= e(admin_url('locations.php?add=1')) ?>">Add location</a>
    </div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
