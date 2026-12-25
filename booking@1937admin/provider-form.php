<?php
/**
 * Add / edit a provider: profile, main photo, gallery, identity document and consent.
 * Safety: the date of birth must make the provider at least minimum_age() (never below 18) — underage profiles
 * can never be saved. Verification data (ID document, consent) is locked while the provider is approved:
 * suspend first to change it. A new ID document always resets "ID verified".
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('providers');

$id = int_param('id');
$provider = $id ? $db->getData('SELECT * FROM providers WHERE id = ?', [$id]) : null;
if ($id && !$provider) {
    flash('error', 'Provider not found.');
    redirect(admin_url('providers.php'));
}
$locked = $provider && $provider['status'] === 'approved';   // verification fields read-only
$categories = $db->getAllData('SELECT id, name, status FROM categories ORDER BY sort_order, name') ?: [];
$categoryIds = array_map('intval', array_column($categories, 'id'));
$errors = [];
$action = post('action', 'save');

if (is_post() && $action === 'gallery_upload' && $provider) {
    verify_csrf();
    $files = $_FILES['photos'] ?? null;
    $existing = $db->getProductCount('SELECT COUNT(*) FROM provider_photos WHERE provider_id = ?', [$id]);
    $added = 0;
    $failed = [];
    if ($files && is_array($files['name'])) {
        foreach ($files['name'] as $i => $name) {
            if ($name === '' || $files['error'][$i] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($existing + $added >= PROVIDER_MAX_GALLERY) {
                $failed[] = "$name: the gallery is full (" . PROVIDER_MAX_GALLERY . ' photos)';
                continue;
            }
            $one = ['name' => $name, 'type' => $files['type'][$i], 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]];
            $upload = upload_image($one, 'providers', 1600);
            if ($upload['success']) {
                $db->insertData('INSERT INTO provider_photos (provider_id, file, sort_order) VALUES (?, ?, ?)', [$id, $upload['path'], $existing + $added + 1]);
                $added++;
            } else {
                $failed[] = "$name: " . $upload['error'];
            }
        }
    }
    if ($added) {
        log_activity('provider.gallery_add', 'provider', $id, "$added photo(s)");
        flash('success', "$added photo(s) added to the gallery.");
    }
    if ($failed) {
        flash('error', 'Not added — ' . implode('; ', $failed));
    }
    if (!$added && !$failed) {
        flash('error', 'Choose at least one photo.');
    }
    redirect(admin_url('provider-form.php?id=' . $id . '#gallery'));
}

if (is_post() && $action === 'gallery_delete' && $provider) {
    verify_csrf();
    $photo = $db->getData('SELECT * FROM provider_photos WHERE id = ? AND provider_id = ?', [(int) post('photo_id'), $id]);
    if ($photo) {
        $db->executeStatement('DELETE FROM provider_photos WHERE id = ?', [$photo['id']]);
        delete_upload($photo['file']);
        log_activity('provider.gallery_delete', 'provider', $id);
        flash('success', 'Photo removed from the gallery.');
    }
    redirect(admin_url('provider-form.php?id=' . $id . '#gallery'));
}

if (is_post() && $action === 'save') {
    verify_csrf();
    $v = [
        'display_name' => post('display_name'),
        'slug'         => post('slug'),
        'category_id'  => (int) post('category_id'),
        'date_of_birth'=> post('date_of_birth'),
        'email'        => strtolower(post('email')),
        'phone'        => post('phone'),
        'city'         => post('city'),
        'languages'    => post('languages'),
        'short_bio'    => post('short_bio'),
        'bio'          => post('bio'),
        'is_featured'  => post('is_featured') === '1' ? 1 : 0,
    ];
    if ($v['display_name'] === '' || mb_strlen($v['display_name']) > 100) { $errors['display_name'] = 'Enter a display name (up to 100 characters).'; }
    if (!in_array($v['category_id'], $categoryIds, true))                 { $errors['category_id'] = 'Choose a category.'; }
    if (!valid_date($v['date_of_birth'])) {
        $errors['date_of_birth'] = 'Enter a valid date of birth.';
    } elseif (!is_adult($v['date_of_birth'], minimum_age())) {
        $errors['date_of_birth'] = 'Providers must be ' . minimum_age() . ' or older. Profiles of minors can never be created.';
    }
    if ($v['email'] !== '' && (!valid_email($v['email']) || mb_strlen($v['email']) > 150)) { $errors['email'] = 'Enter a valid email address.'; }
    if ($v['phone'] !== '' && !valid_phone($v['phone']))                  { $errors['phone'] = 'Enter a valid phone number.'; }
    if (mb_strlen($v['city']) > 100)                                      { $errors['city'] = 'Too long (max 100).'; }
    if (mb_strlen($v['languages']) > 255)                                 { $errors['languages'] = 'Too long (max 255).'; }
    if (mb_strlen($v['short_bio']) > 255)                                 { $errors['short_bio'] = 'Keep it under 255 characters.'; }
    if (mb_strlen($v['bio']) > 5000)                                      { $errors['bio'] = 'Keep it under 5000 characters.'; }

    $slug = $v['slug'] !== '' ? $db->slug($v['slug']) : '';
    if ($v['slug'] !== '' && ($slug === '' || strlen($slug) > 120)) {
        $errors['slug'] = 'Use letters, numbers and dashes.';
    } elseif ($slug !== '' && $db->getProductCount('SELECT COUNT(*) FROM providers WHERE slug = ? AND id <> ?', [$slug, $id]) > 0) {
        $errors['slug'] = 'Another provider already uses this slug.';
    }

    // Verification fields (ignored while approved — they are locked).
    $docType  = $locked ? $provider['id_document_type'] : (post('id_document_type') ?: null);
    $docLast4 = $locked ? $provider['id_document_last4'] : strtoupper(post('id_document_last4'));
    $consent  = $locked ? true : post('consent') === '1';
    if (!$locked) {
        if ($docType !== null && !array_key_exists($docType, PROVIDER_ID_TYPES)) { $errors['id_document_type'] = 'Choose a document type.'; }
        if ($docLast4 !== '' && !valid_id_last4($docLast4))                      { $errors['id_document_last4'] = 'Enter exactly the last 4 letters/digits of the ID number.'; }
    }

    // Files are processed only when everything else is valid (no orphan files).
    $newPhoto = null;
    $newDoc = null;
    if (!$errors && !empty($_FILES['photo']['name'])) {
        $up = upload_image($_FILES['photo'], 'providers', 1200);
        $up['success'] ? $newPhoto = $up['path'] : $errors['photo'] = $up['error'];
    }
    if (!$errors && !$locked && !empty($_FILES['id_document']['name'])) {
        $up = upload_private_document($_FILES['id_document']);
        $up['success'] ? $newDoc = $up['path'] : $errors['id_document'] = $up['error'];
    }
    if ($errors && $newPhoto) {
        delete_upload($newPhoto);
        $newPhoto = null;
    }

    if (!$errors) {
        $photo = $newPhoto ?? ($provider['photo'] ?? null);
        if (!$newPhoto && post('remove_photo') === '1') {
            $photo = null;
        }
        $docFile = $newDoc ?? ($provider['id_document_file'] ?? null);
        // Any change to the identity document means it must be checked again.
        $docChanged = !$provider || $newDoc !== null
            || $docType !== $provider['id_document_type'] || $docLast4 !== (string) $provider['id_document_last4'];
        $idVerified = ($provider && !$docChanged) ? (int) $provider['id_verified'] : 0;
        $consentAt = null;
        if ($consent) {
            $consentAt = !empty($provider['consent_signed_at']) ? $provider['consent_signed_at'] : date('Y-m-d H:i:s');
        }
        $fields = [
            'category_id' => $v['category_id'], 'display_name' => $v['display_name'],
            'email' => $v['email'] ?: null, 'phone' => $v['phone'] ?: null, 'date_of_birth' => $v['date_of_birth'],
            'short_bio' => $v['short_bio'] ?: null, 'bio' => $v['bio'] ?: null, 'languages' => $v['languages'] ?: null,
            'city' => $v['city'] ?: null, 'photo' => $photo, 'is_featured' => $v['is_featured'],
            'id_document_type' => $docType, 'id_document_last4' => $docLast4 ?: null, 'id_document_file' => $docFile,
            'id_verified' => $idVerified, 'consent_signed_at' => $consentAt,
        ];
        if ($provider && $docChanged && (int) $provider['id_verified'] === 1) {
            $fields['id_verified_by'] = null;
            $fields['id_verified_at'] = null;
        }
        if ($provider) {
            $fields['slug'] = $slug !== '' ? $slug : $provider['slug'];
            $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($fields)));
            $ok = $db->updateData("UPDATE providers SET $sets WHERE id = ?", array_merge(array_values($fields), [$id]));
        } else {
            $fields['slug'] = $slug !== '' ? $slug : unique_provider_slug($v['display_name']);
            $fields += ['status' => 'pending', 'is_active' => 0, 'source' => 'admin', 'created_by' => admin_id()];
            $cols = implode(', ', array_keys($fields));
            $marks = implode(', ', array_fill(0, count($fields), '?'));
            $id = (int) $db->insertData("INSERT INTO providers ($cols) VALUES ($marks)", array_values($fields));
            $ok = $id > 0;
        }

        if ($ok) {
            if ($provider && $newPhoto && $provider['photo']) {
                delete_upload($provider['photo']);
            } elseif ($provider && $photo === null && $provider['photo']) {
                delete_upload($provider['photo']);
            }
            if ($provider && $newDoc && $provider['id_document_file']) {
                delete_upload($provider['id_document_file']);
            }
            $note = $provider ? ($docChanged && (int) $provider['id_verified'] === 1 ? 'ID details changed — verification reset' : null) : 'Created (pending)';
            log_activity($provider ? 'provider.update' : 'provider.create', 'provider', $id, $note);
            flash('success', $provider
                ? 'Provider saved.' . ($note ? ' The ID details changed, so the ID must be verified again.' : '')
                : 'Provider created with status “pending”. Verify the ID and approve them from this page.');
            redirect(admin_url('provider-view.php?id=' . $id));
        }
        // Save failed (should not happen after validation): remove files uploaded in this request.
        foreach ([$newPhoto, $newDoc] as $f) {
            if ($f) {
                delete_upload($f);
            }
        }
        $errors['form'] = 'The provider could not be saved. Please try again.';
    }
}

// Values shown in the form
if ($errors) {
    $val = $_POST;
    $val['consent'] = post('consent') === '1' || $locked;
    $val['is_featured'] = post('is_featured') === '1';
} elseif ($provider) {
    $val = $provider;
    $val['consent'] = !empty($provider['consent_signed_at']);
} else {
    $val = ['display_name' => '', 'slug' => '', 'category_id' => 0, 'date_of_birth' => '', 'email' => '', 'phone' => '', 'city' => '',
            'languages' => '', 'short_bio' => '', 'bio' => '', 'is_featured' => 0, 'id_document_type' => '', 'id_document_last4' => '', 'consent' => false];
}
$fv = fn($k) => (string) ($val[$k] ?? '');
$gallery = $provider ? ($db->getAllData('SELECT * FROM provider_photos WHERE provider_id = ? ORDER BY sort_order, id', [$id]) ?: []) : [];
$maxDob = date('Y-m-d', strtotime('-' . minimum_age() . ' years'));

$pageTitle = $provider ? 'Edit ' . $provider['display_name'] : 'Add provider';
$activeMenu = 'providers';
$breadcrumbs = ['Providers' => 'providers.php'] + ($provider ? [$provider['display_name'] => 'provider-view.php?id=' . $id, 'Edit' => null] : ['Add' => null]);
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1><?= $provider ? 'Edit ' . e($provider['display_name']) : 'Add provider' ?></h1>
        <p><?= $provider ? 'Status: ' . e(ucfirst($provider['status'])) : 'New providers start as “pending”. Verify their ID and consent, then approve them.' ?></p>
    </div>
    <?php if ($provider): ?>
    <div class="actions">
        <a class="btn" href="<?= e(admin_url('provider-view.php?id=' . $id)) ?>"><i class="fa-regular fa-eye" aria-hidden="true"></i> View</a>
        <a class="btn" href="<?= e(admin_url('provider-services.php?id=' . $id)) ?>"><i class="fa-solid fa-tags" aria-hidden="true"></i> Services</a>
        <a class="btn" href="<?= e(admin_url('provider-availability.php?id=' . $id)) ?>"><i class="fa-regular fa-clock" aria-hidden="true"></i> Availability</a>
    </div>
    <?php endif; ?>
</div>

<?php if ($errors): ?>
<div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($errors['form'] ?? 'Please correct the highlighted fields. Nothing was saved.') ?></div></div>
<?php endif; ?>

<form method="post" action="<?= e(admin_url('provider-form.php' . ($provider ? '?id=' . $id : ''))) ?>" enctype="multipart/form-data" data-loading novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <div class="detail-grid">
        <div class="card">
            <div class="card-header"><h2>Profile</h2></div>
            <div class="card-body">
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="display_name">Display name <span class="req">*</span></label>
                        <input class="form-control<?= invalid_class($errors, 'display_name') ?>" id="display_name" name="display_name" value="<?= e($fv('display_name')) ?>" maxlength="100" required<?= field_aria($errors, 'display_name') ?>>
                        <?= field_error($errors, 'display_name') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="category_id">Category <span class="req">*</span></label>
                        <select class="form-select<?= invalid_class($errors, 'category_id') ?>" id="category_id" name="category_id" required<?= field_aria($errors, 'category_id') ?>>
                            <option value="">Choose…</option>
                            <?php foreach ($categories as $c): ?>
                            <option value="<?= (int) $c['id'] ?>" <?= (int) $fv('category_id') === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?><?= $c['status'] !== 'active' ? ' (inactive)' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= field_error($errors, 'category_id') ?>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="date_of_birth">Date of birth <span class="req">*</span></label>
                        <input class="form-control<?= invalid_class($errors, 'date_of_birth') ?>" id="date_of_birth" name="date_of_birth" type="date" max="<?= e($maxDob) ?>" value="<?= e($fv('date_of_birth')) ?>" required<?= field_aria($errors, 'date_of_birth') ?>>
                        <div class="form-help">Private. Must be <?= minimum_age() ?>+ — check it against the ID document.</div>
                        <?= field_error($errors, 'date_of_birth') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="city">City</label>
                        <input class="form-control<?= invalid_class($errors, 'city') ?>" id="city" name="city" value="<?= e($fv('city')) ?>" maxlength="100"<?= field_aria($errors, 'city') ?>>
                        <?= field_error($errors, 'city') ?>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="email">Email (private)</label>
                        <input class="form-control<?= invalid_class($errors, 'email') ?>" id="email" name="email" type="email" value="<?= e($fv('email')) ?>" maxlength="150"<?= field_aria($errors, 'email') ?>>
                        <?= field_error($errors, 'email') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="phone">Phone (private)</label>
                        <input class="form-control<?= invalid_class($errors, 'phone') ?>" id="phone" name="phone" type="tel" value="<?= e($fv('phone')) ?>" maxlength="20"<?= field_aria($errors, 'phone') ?>>
                        <?= field_error($errors, 'phone') ?>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label" for="languages">Languages</label>
                        <input class="form-control<?= invalid_class($errors, 'languages') ?>" id="languages" name="languages" value="<?= e($fv('languages')) ?>" maxlength="255" placeholder="English, Hindi"<?= field_aria($errors, 'languages') ?>>
                        <?= field_error($errors, 'languages') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="slug">Profile URL slug</label>
                        <input class="form-control<?= invalid_class($errors, 'slug') ?>" id="slug" name="slug" value="<?= e($fv('slug')) ?>" maxlength="120"<?= field_aria($errors, 'slug') ?>>
                        <div class="form-help">Leave blank to create it from the name.</div>
                        <?= field_error($errors, 'slug') ?>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="short_bio">Short description</label>
                    <input class="form-control<?= invalid_class($errors, 'short_bio') ?>" id="short_bio" name="short_bio" value="<?= e($fv('short_bio')) ?>" maxlength="255"<?= field_aria($errors, 'short_bio') ?>>
                    <div class="form-help">Shown on listing cards (2 lines). Keep all text factual and non-explicit.</div>
                    <?= field_error($errors, 'short_bio') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="bio">About</label>
                    <textarea class="form-control<?= invalid_class($errors, 'bio') ?>" id="bio" name="bio" rows="6" maxlength="5000"<?= field_aria($errors, 'bio') ?>><?= e($fv('bio')) ?></textarea>
                    <?= field_error($errors, 'bio') ?>
                </div>
                <div class="form-group">
                    <label class="check"><input type="checkbox" name="is_featured" value="1" <?= (int) $fv('is_featured') ? 'checked' : '' ?>> Feature on the homepage (only shown while the provider is publicly visible)</label>
                </div>
            </div>
        </div>

        <div class="stack">
            <div class="card">
                <div class="card-header"><h2>Main photo</h2></div>
                <div class="card-body">
                    <img class="upload-preview mb-3" src="<?= e(upload_url($provider['photo'] ?? null)) ?>" alt="<?= $provider ? 'Current photo' : 'No photo yet' ?>">
                    <input class="form-control<?= invalid_class($errors, 'photo') ?>" id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" aria-label="Main photo"<?= field_aria($errors, 'photo') ?>>
                    <div class="form-help">Portrait (4:5) works best. JPG, PNG or WEBP up to 3 MB. Non-explicit only.</div>
                    <?= field_error($errors, 'photo') ?>
                    <?php if (!empty($provider['photo'])): ?>
                    <label class="check mt-2"><input type="checkbox" name="remove_photo" value="1"> Remove photo</label>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h2>Identity &amp; consent</h2><?php if ($locked): ?><span class="badge badge-success">Locked</span><?php endif; ?></div>
                <div class="card-body">
                    <?php if ($locked): ?>
                    <p class="text-sm text-muted">This provider is approved, so the verification data cannot be changed. Suspend the provider first if the ID or consent must be updated.</p>
                    <dl class="dl">
                        <dt>Document</dt><dd><?= e(PROVIDER_ID_TYPES[$provider['id_document_type']] ?? '—') ?> ••••<?= e($provider['id_document_last4']) ?></dd>
                        <dt>Consent</dt><dd><?= e(format_datetime($provider['consent_signed_at'])) ?></dd>
                    </dl>
                    <?php else: ?>
                    <div class="form-group">
                        <label class="form-label" for="id_document_type">ID document type</label>
                        <select class="form-select<?= invalid_class($errors, 'id_document_type') ?>" id="id_document_type" name="id_document_type"<?= field_aria($errors, 'id_document_type') ?>>
                            <option value="">Choose…</option>
                            <?php foreach (PROVIDER_ID_TYPES as $k => $label): ?>
                            <option value="<?= e($k) ?>" <?= $fv('id_document_type') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= field_error($errors, 'id_document_type') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="id_document_last4">Last 4 characters of the ID number</label>
                        <input class="form-control<?= invalid_class($errors, 'id_document_last4') ?>" id="id_document_last4" name="id_document_last4" value="<?= e($fv('id_document_last4')) ?>" maxlength="4" autocomplete="off"<?= field_aria($errors, 'id_document_last4') ?>>
                        <div class="form-help">Never store the full number.</div>
                        <?= field_error($errors, 'id_document_last4') ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="id_document">ID document scan</label>
                        <?php if (!empty($provider['id_document_file'])): ?>
                        <p class="text-sm"><a href="<?= e(admin_url('file.php?provider=' . $id)) ?>" target="_blank" rel="noopener"><i class="fa-regular fa-file" aria-hidden="true"></i> View current document</a></p>
                        <?php endif; ?>
                        <input class="form-control<?= invalid_class($errors, 'id_document') ?>" id="id_document" name="id_document" type="file" accept="image/jpeg,image/png,image/webp,application/pdf"<?= field_aria($errors, 'id_document') ?>>
                        <div class="form-help">Stored privately (never public). JPG, PNG, WEBP or PDF up to 5 MB. A new document resets “ID verified”.</div>
                        <?= field_error($errors, 'id_document') ?>
                    </div>
                    <div class="form-group">
                        <label class="check"><input type="checkbox" name="consent" value="1" <?= !empty($val['consent']) ? 'checked' : '' ?>> The provider has signed the consent declaration: they are an adult offering lawful companionship services voluntarily, without coercion.</label>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="form-actions">
        <a class="btn btn-ghost" href="<?= e($provider ? admin_url('provider-view.php?id=' . $id) : admin_url('providers.php')) ?>">Cancel</a>
        <button class="btn btn-primary" type="submit"><?= $provider ? 'Save changes' : 'Create provider' ?></button>
    </div>
</form>

<?php if ($provider): ?>
<div class="card mt-5" id="gallery">
    <div class="card-header"><h2>Gallery</h2><span class="text-sm text-muted"><?= count($gallery) ?> / <?= PROVIDER_MAX_GALLERY ?></span></div>
    <div class="card-body">
        <?php if ($gallery): ?>
        <div class="gallery-grid mb-4">
            <?php foreach ($gallery as $g): ?>
            <figure class="gallery-item">
                <img src="<?= e(upload_url($g['file'])) ?>" alt="Gallery photo">
                <form method="post" data-confirm="Remove this photo from the gallery?">
                    <?= csrf_field() ?><input type="hidden" name="action" value="gallery_delete"><input type="hidden" name="photo_id" value="<?= (int) $g['id'] ?>">
                    <button class="btn btn-icon btn-sm" type="submit" title="Remove" aria-label="Remove photo"><i class="fa-regular fa-trash-can" aria-hidden="true"></i></button>
                </form>
            </figure>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if (count($gallery) < PROVIDER_MAX_GALLERY): ?>
        <form class="d-flex flex-wrap gap-3 items-center" method="post" action="<?= e(admin_url('provider-form.php?id=' . $id)) ?>" enctype="multipart/form-data" data-loading>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="gallery_upload">
            <input class="form-control flex-1" name="photos[]" type="file" accept="image/jpeg,image/png,image/webp" multiple aria-label="Gallery photos">
            <button class="btn" type="submit"><i class="fa-solid fa-upload" aria-hidden="true"></i> Add photos</button>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<?php include __DIR__ . '/include/footer.php'; ?>
