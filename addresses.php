<?php
/**
 * Customer saved addresses: list, add, edit, delete, set default. Map picker (Leaflet) with address search through
 * our own proxy (ajax/geocode.php). Deleting an address never changes past bookings (they keep a snapshot).
 */
require_once __DIR__ . '/config/config.php';
require_customer();

$cid = customer_id();
$self = url('addresses.php');
$errors = [];
$editId = int_param('edit');
$editing = $editId ? find_customer_address($cid, $editId) : null;
if ($editId && !$editing) {
    flash('error', 'Address not found.');
    redirect($self);
}
$count = (int) $db->getProductCount('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ?', [$cid]);
$showForm = $editing || get('add') === '1';

if (is_post()) {
    verify_csrf();
    $action = post('action');
    $id = (int) post('id');
    $target = $id ? find_customer_address($cid, $id) : null;
    if ($id && !$target) {                       // another customer's id, or already deleted
        flash('error', 'Address not found.');
        redirect($self);
    }

    if ($action === 'save') {
        $v = address_input($_POST);
        $errors = validate_address($v);
        if (!$target && $count >= CUSTOMER_MAX_ADDRESSES) {
            $errors['form'] = 'You can save up to ' . CUSTOMER_MAX_ADDRESSES . ' addresses. Delete one first.';
        }
        if (!$errors) {
            $d = address_db_values($v);
            if ($target) {
                $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($d)));
                $ok = $db->updateData("UPDATE customer_addresses SET $sets WHERE id = ? AND customer_id = ?", array_merge(array_values($d), [$id, $cid]));
            } else {
                $cols = implode(', ', array_keys($d));
                $id = (int) $db->insertData("INSERT INTO customer_addresses (customer_id, $cols) VALUES (?" . str_repeat(', ?', count($d)) . ')', array_merge([$cid], array_values($d)));
                $ok = $id > 0;
            }
            if ($ok) {
                if (post('is_default') === '1' || $count === 0) {
                    set_default_address($cid, $id);
                }
                ensure_default_address($cid);
                flash('success', $target ? 'Address updated.' : 'Address saved.');
                redirect($self);
            }
            $errors['form'] = 'The address could not be saved. Please try again.';
        }
        $showForm = true;
    } elseif ($action === 'default' && $target) {
        set_default_address($cid, $id);
        flash('success', '“' . $target['label'] . '” is now your default address.');
        redirect($self);
    } elseif ($action === 'delete' && $target) {
        $db->executeStatement('DELETE FROM customer_addresses WHERE id = ? AND customer_id = ?', [$id, $cid]);
        ensure_default_address($cid);
        flash('success', 'Address deleted.');
        redirect($self);
    } else {
        flash('error', 'Unknown action.');
        redirect($self);
    }
}

$addresses = $db->getAllData('SELECT * FROM customer_addresses WHERE customer_id = ? ORDER BY is_default DESC, id DESC', [$cid]) ?: [];
$values = $errors ? address_input($_POST) : ($editing ? array_map(fn($x) => (string) $x, $editing) : address_input([]));
$isDefaultChecked = $errors ? post('is_default') === '1' : ($editing ? (bool) $editing['is_default'] : $count === 0);

$pageTitle = 'Saved addresses';
$noIndex = true;
if ($showForm) {
    $extraCss = ['libs/leaflet/leaflet.css'];
    $extraJs = ['libs/leaflet/leaflet.js', 'js/map-picker.js'];
}
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container">
        <h1>Saved addresses</h1>
        <p>Save the places where you would like to meet, so booking is quicker. Only you and our booking team can see them.</p>
    </div>
</section>

<section class="section-sm pt-0">
    <div class="container">
        <?php include __DIR__ . '/include/account-nav.php'; ?>

        <?php if ($showForm): ?>
        <div class="card mb-5">
            <div class="card-header"><h2 class="h4"><?= $editing ? 'Edit address' : 'Add an address' ?></h2></div>
            <div class="card-body">
                <?php if ($errors): ?>
                <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($errors['form'] ?? $errors['map'] ?? 'Please correct the highlighted fields.') ?></div></div>
                <?php endif; ?>
                <form method="post" action="<?= e($self . ($editing ? '?edit=' . (int) $editing['id'] : '?add=1')) ?>" data-loading novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save">
                    <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
                    <input type="hidden" id="latitude" name="latitude" value="<?= e($values['latitude']) ?>">
                    <input type="hidden" id="longitude" name="longitude" value="<?= e($values['longitude']) ?>">
                    <div class="grid grid-2">
                        <div>
                            <div class="form-group" data-map-picker data-lat-input="#latitude" data-lng-input="#longitude" data-country="in"
                                 data-geocode-url="<?= e(url('ajax/geocode.php')) ?>"
                                 data-fill='{"address":"#address_line","city":"#city","state":"#state","postcode":"#postal_code"}'>
                                <label class="form-label" for="map-query">Find the place on the map</label>
                                <div class="map-search">
                                    <input class="form-control" id="map-query" type="search" data-map-query placeholder="Search an address, area or landmark" autocomplete="off">
                                    <button class="btn btn-outline" type="button" data-map-search><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Search</button>
                                    <button class="btn btn-ghost" type="button" data-map-locate><i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i> My location</button>
                                </div>
                                <ul class="map-results" data-map-results aria-live="polite"></ul>
                                <div class="map-picker" data-map></div>
                                <div class="form-help">Optional, but it helps us find you. Click the map or drag the pin to the exact entrance.</div>
                            </div>
                        </div>
                        <div>
                            <div class="form-row">
                                <div class="form-group">
                                    <label class="form-label" for="label">Label</label>
                                    <input class="form-control<?= invalid_class($errors, 'label') ?>" id="label" name="label" value="<?= e($values['label']) ?>" maxlength="50" list="label-options"<?= field_aria($errors, 'label') ?>>
                                    <datalist id="label-options"><option value="Home"><option value="Work"><option value="Hotel"><option value="Other"></datalist>
                                    <?= field_error($errors, 'label') ?>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="postal_code">PIN code</label>
                                    <input class="form-control<?= invalid_class($errors, 'postal_code') ?>" id="postal_code" name="postal_code" value="<?= e($values['postal_code']) ?>" maxlength="12" inputmode="numeric" autocomplete="postal-code"<?= field_aria($errors, 'postal_code') ?>>
                                    <?= field_error($errors, 'postal_code') ?>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="address_line">House / flat, building, street <span class="req">*</span></label>
                                <input class="form-control<?= invalid_class($errors, 'address_line') ?>" id="address_line" name="address_line" value="<?= e($values['address_line']) ?>" maxlength="255" autocomplete="street-address" required<?= field_aria($errors, 'address_line') ?>>
                                <?= field_error($errors, 'address_line') ?>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="landmark">Landmark</label>
                                <input class="form-control<?= invalid_class($errors, 'landmark') ?>" id="landmark" name="landmark" value="<?= e($values['landmark']) ?>" maxlength="150"<?= field_aria($errors, 'landmark') ?>>
                                <?= field_error($errors, 'landmark') ?>
                            </div>
                            <div class="form-row">
                                <div class="form-group">
                                    <label class="form-label" for="city">City <span class="req">*</span></label>
                                    <input class="form-control<?= invalid_class($errors, 'city') ?>" id="city" name="city" value="<?= e($values['city']) ?>" maxlength="100" autocomplete="address-level2" required<?= field_aria($errors, 'city') ?>>
                                    <?= field_error($errors, 'city') ?>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="state">State</label>
                                    <input class="form-control<?= invalid_class($errors, 'state') ?>" id="state" name="state" value="<?= e($values['state']) ?>" maxlength="100" autocomplete="address-level1"<?= field_aria($errors, 'state') ?>>
                                    <?= field_error($errors, 'state') ?>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="instructions">Directions for the companion</label>
                                <textarea class="form-control<?= invalid_class($errors, 'instructions') ?>" id="instructions" name="instructions" rows="3" maxlength="500" placeholder="e.g. Gate 2, ask for me at reception"<?= field_aria($errors, 'instructions') ?>><?= e($values['instructions']) ?></textarea>
                                <?= field_error($errors, 'instructions') ?>
                            </div>
                            <div class="form-group">
                                <label class="check"><input type="checkbox" name="is_default" value="1" <?= $isDefaultChecked ? 'checked' : '' ?>> Use as my default address</label>
                            </div>
                        </div>
                    </div>
                    <div class="form-actions">
                        <a class="btn btn-ghost" href="<?= e($self) ?>">Cancel</a>
                        <button class="btn btn-primary" type="submit"><?= $editing ? 'Save changes' : 'Save address' ?></button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($addresses): ?>
        <div class="d-flex justify-between items-center flex-wrap gap-3 mb-4">
            <p class="text-sm text-muted mb-0"><?= count($addresses) ?> of <?= CUSTOMER_MAX_ADDRESSES ?> addresses saved</p>
            <?php if (!$showForm && count($addresses) < CUSTOMER_MAX_ADDRESSES): ?>
            <a class="btn btn-primary" href="<?= e($self . '?add=1') ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add address</a>
            <?php endif; ?>
        </div>
        <div class="grid grid-3">
            <?php foreach ($addresses as $a): ?>
            <div class="card address-card">
                <div class="card-body">
                    <div class="d-flex justify-between items-center gap-2 mb-2">
                        <strong><i class="fa-solid fa-location-dot text-primary" aria-hidden="true"></i> <?= e($a['label']) ?></strong>
                        <?php if ($a['is_default']): ?><span class="badge badge-primary">Default</span><?php endif; ?>
                    </div>
                    <address><?= e(address_one_line($a)) ?></address>
                    <?php if ($a['instructions']): ?><p class="text-sm text-muted mt-2 mb-0"><?= e($a['instructions']) ?></p><?php endif; ?>
                    <?php if ($a['latitude'] === null): ?><p class="text-xs text-muted mt-2 mb-0"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> No map pin</p><?php endif; ?>
                </div>
                <div class="card-footer">
                    <a class="btn btn-sm btn-outline" href="<?= e($self . '?edit=' . (int) $a['id']) ?>"><i class="fa-regular fa-pen-to-square" aria-hidden="true"></i> Edit</a>
                    <?php if (!$a['is_default']): ?>
                    <form method="post" action="<?= e($self) ?>">
                        <?= csrf_field() ?><input type="hidden" name="action" value="default"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                        <button class="btn btn-sm btn-ghost" type="submit">Make default</button>
                    </form>
                    <?php endif; ?>
                    <form method="post" action="<?= e($self) ?>" data-confirm="Delete the address “<?= e($a['label']) ?>”? Past bookings are not affected.">
                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                        <button class="btn btn-sm btn-ghost text-danger" type="submit" aria-label="Delete <?= e($a['label']) ?>"><i class="fa-regular fa-trash-can" aria-hidden="true"></i> Delete</button>
                    </form>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php elseif (!$showForm): ?>
        <div class="card">
            <div class="empty-state">
                <div class="empty-icon"><i class="fa-solid fa-location-dot" aria-hidden="true"></i></div>
                <h3>No saved addresses</h3>
                <p>Add a home, hotel or work address to book faster. You can also meet at one of our company locations instead.</p>
                <a class="btn btn-primary" href="<?= e($self . '?add=1') ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add address</a>
            </div>
        </div>
        <?php endif; ?>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
