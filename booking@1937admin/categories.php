<?php
/**
 * Gender categories (Male / Female / Transgender …): edit name, URL slug, description, order, status.
 * A category used by any provider cannot be deleted — deactivate it instead.
 * Optional card image (re-encoded to WebP in uploads/categories/).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('catalog');

$errors = [];
$editId = int_param('edit');
$showForm = $editId > 0 || get('add') === '1';
$editing = $editId ? $db->getData('SELECT * FROM categories WHERE id = ?', [$editId]) : null;
if ($editId && !$editing) {
    flash('error', 'Category not found.');
    redirect(admin_url('categories.php'));
}

if (is_post()) {
    verify_csrf();
    $action = post('action');
    $id = (int) post('id');
    $target = $id ? $db->getData('SELECT * FROM categories WHERE id = ?', [$id]) : null;
    if ($id && !$target) {
        flash('error', 'Category not found.');
        redirect(admin_url('categories.php'));
    }

    if ($action === 'save') {
        $name = post('name');
        $slug = $db->slug(post('slug') !== '' ? post('slug') : $name);
        $description = post('description');
        $sort = post('sort_order', '0');
        $status = post('status') === 'inactive' ? 'inactive' : 'active';

        if ($name === '' || mb_strlen($name) > 60) {
            $errors['name'] = 'Enter a name (up to 60 characters).';
        }
        if ($slug === '' || strlen($slug) > 80) {
            $errors['slug'] = 'Enter a URL slug using letters, numbers and dashes.';
        } elseif ($db->getProductCount('SELECT COUNT(*) FROM categories WHERE slug = ? AND id <> ?', [$slug, $id]) > 0) {
            $errors['slug'] = 'Another category already uses this slug.';
        }
        if (mb_strlen($description) > 500) {
            $errors['description'] = 'Keep the description under 500 characters.';
        }
        if (!preg_match('/^-?\d{1,4}$/', $sort)) {
            $errors['sort_order'] = 'Enter a whole number.';
        }

        // Image: uploaded only when the rest is valid (no orphan files); "remove" clears it.
        $oldImage = (string) ($target['image'] ?? '');
        $image = $oldImage;
        if (!$errors && !empty($_FILES['image']['name'])) {
            $upload = upload_image($_FILES['image'], 'categories', 1200);
            if ($upload['success']) {
                $image = $upload['path'];
            } else {
                $errors['image'] = $upload['error'];
            }
        } elseif (post('remove_image') === '1') {
            $image = '';
        }

        if (!$errors) {
            $params = [$name, $slug, $description !== '' ? $description : null, $image !== '' ? $image : null, (int) $sort, $status];
            if ($target) {
                $db->updateData('UPDATE categories SET name = ?, slug = ?, description = ?, image = ?, sort_order = ?, status = ? WHERE id = ?', array_merge($params, [$id]));
                log_activity('category.update', 'category', $id, $name);
            } else {
                $id = (int) $db->insertData('INSERT INTO categories (name, slug, description, image, sort_order, status) VALUES (?, ?, ?, ?, ?, ?)', $params);
                log_activity('category.create', 'category', $id, $name);
            }
            if ($oldImage !== '' && $oldImage !== $image) {
                delete_upload($oldImage);
            }
            flash('success', "Category \"$name\" saved.");
            redirect(admin_url('categories.php'));
        }
        $showForm = true;
        $editing = $target;
    } elseif ($action === 'toggle_status' && $target) {
        $new = $target['status'] === 'active' ? 'inactive' : 'active';
        $db->updateData('UPDATE categories SET status = ? WHERE id = ?', [$new, $id]);
        log_activity('category.' . ($new === 'active' ? 'activate' : 'deactivate'), 'category', $id, $target['name']);
        flash('success', "\"{$target['name']}\" is now $new.");
        redirect(admin_url('categories.php'));
    } elseif ($action === 'delete' && $target) {
        $used = $db->getProductCount('SELECT COUNT(*) FROM providers WHERE category_id = ?', [$id]);
        if ($used > 0) {
            flash('error', "\"{$target['name']}\" is used by $used provider(s) and cannot be deleted. Deactivate it instead.");
        } elseif ($db->executeStatement('DELETE FROM categories WHERE id = ?', [$id])) {
            if ($target['image']) {
                delete_upload($target['image']);
            }
            log_activity('category.delete', 'category', $id, $target['name']);
            flash('success', "Category \"{$target['name']}\" deleted.");
        } else {
            flash('error', 'The category could not be deleted.');
        }
        redirect(admin_url('categories.php'));
    } else {
        redirect(admin_url('categories.php'));
    }
}

$categories = $db->getAllData(
    'SELECT c.*, (SELECT COUNT(*) FROM providers p WHERE p.category_id = c.id) AS provider_count
       FROM categories c ORDER BY c.sort_order, c.name'
) ?: [];

if ($errors) {
    $values = ['name' => post('name'), 'slug' => post('slug'), 'description' => post('description'), 'sort_order' => post('sort_order'), 'status' => post('status')];
} elseif ($editing) {
    $values = $editing;
} else {
    $values = ['name' => '', 'slug' => '', 'description' => '', 'sort_order' => count($categories) + 1, 'status' => 'active'];
}

$pageTitle = 'Categories';
$breadcrumbs = ['Catalogue' => null, 'Categories' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Categories</h1>
        <p>Customers choose one of these first when browsing companions. Only active categories are shown on the website.</p>
    </div>
    <div class="actions"><a class="btn btn-primary" href="<?= e(admin_url('categories.php?add=1')) ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add category</a></div>
</div>

<?php if ($showForm): ?>
<div class="card mb-5">
    <div class="card-header"><h2><?= $editing ? 'Edit category: ' . e($editing['name']) : 'New category' ?></h2></div>
    <form class="card-body" method="post" action="<?= e(admin_url('categories.php' . ($editing ? '?edit=' . (int) $editing['id'] : '?add=1'))) ?>" enctype="multipart/form-data" data-loading novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="name">Name <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'name') ?>" id="name" name="name" value="<?= e($values['name']) ?>" maxlength="60" required<?= field_aria($errors, 'name') ?>>
                <?= field_error($errors, 'name') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="slug">URL slug</label>
                <input class="form-control<?= invalid_class($errors, 'slug') ?>" id="slug" name="slug" value="<?= e($values['slug']) ?>" maxlength="80" pattern="[a-z0-9-]+"<?= field_aria($errors, 'slug') ?>>
                <div class="form-help">Used in links (providers.php?category=<em>slug</em>). Leave blank to create it from the name. Changing it breaks old links.</div>
                <?= field_error($errors, 'slug') ?>
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="description">Description</label>
            <textarea class="form-control<?= invalid_class($errors, 'description') ?>" id="description" name="description" maxlength="500" rows="3"<?= field_aria($errors, 'description') ?>><?= e($values['description']) ?></textarea>
            <?= field_error($errors, 'description') ?>
        </div>
        <div class="form-group">
            <label class="form-label" for="image">Card image</label>
            <div class="d-flex flex-wrap gap-4 items-center">
                <?php if (!empty($editing['image'])): ?>
                <img class="table-thumb thumb-lg" src="<?= e(upload_url($editing['image'])) ?>" alt="Current image">
                <?php endif; ?>
                <div class="flex-1">
                    <input class="form-control<?= invalid_class($errors, 'image') ?>" id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp"<?= field_aria($errors, 'image') ?>>
                    <div class="form-help">Shown on the “Browse companions” cards. Landscape works best. JPG, PNG or WEBP up to 3 MB. Keep it non-explicit.</div>
                    <?= field_error($errors, 'image') ?>
                    <?php if (!empty($editing['image'])): ?>
                    <label class="check mt-2"><input type="checkbox" name="remove_image" value="1"> Remove the image</label>
                    <?php endif; ?>
                </div>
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
                    <option value="active" <?= $values['status'] === 'active' ? 'selected' : '' ?>>Active (shown on website)</option>
                    <option value="inactive" <?= $values['status'] === 'inactive' ? 'selected' : '' ?>>Inactive (hidden)</option>
                </select>
            </div>
        </div>
        <div class="form-actions">
            <a class="btn btn-ghost" href="<?= e(admin_url('categories.php')) ?>">Cancel</a>
            <button class="btn btn-primary" type="submit">Save category</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Order</th><th>Category</th><th>Slug</th><th class="num">Providers</th><th>Status</th><th class="actions">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($categories as $c): ?>
                <tr>
                    <td><?= (int) $c['sort_order'] ?></td>
                    <td><div class="cell-user">
                        <?php if ($c['image']): ?><img class="table-thumb" src="<?= e(upload_url($c['image'])) ?>" alt=""><?php else: ?><span class="table-thumb thumb-icon"><i class="fa-solid <?= e(category_icon($c['slug'])) ?>" aria-hidden="true"></i></span><?php endif; ?>
                        <div><strong><?= e($c['name']) ?></strong>
                        <?php if ($c['description']): ?><br><small class="text-muted"><?= e(str_limit($c['description'], 90)) ?></small><?php endif; ?></div>
                    </div></td>
                    <td><span class="code"><?= e($c['slug']) ?></span></td>
                    <td class="num"><?= (int) $c['provider_count'] ?></td>
                    <td><span class="badge badge-dot status-<?= e($c['status']) ?>"><?= e(ucfirst($c['status'])) ?></span></td>
                    <td class="actions"><span class="table-actions">
                        <a class="btn btn-icon btn-sm" href="<?= e(admin_url('categories.php?edit=' . (int) $c['id'])) ?>" title="Edit" aria-label="Edit <?= e($c['name']) ?>"><i class="fa-regular fa-pen-to-square" aria-hidden="true"></i></a>
                        <form method="post" data-confirm="<?= $c['status'] === 'active' ? 'Hide' : 'Show' ?> &quot;<?= e($c['name']) ?>&quot; on the website?">
                            <?= csrf_field() ?><input type="hidden" name="action" value="toggle_status"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                            <button class="btn btn-icon btn-sm" type="submit" title="<?= $c['status'] === 'active' ? 'Deactivate' : 'Activate' ?>" aria-label="<?= $c['status'] === 'active' ? 'Deactivate' : 'Activate' ?> <?= e($c['name']) ?>"><i class="fa-regular <?= $c['status'] === 'active' ? 'fa-eye-slash' : 'fa-eye' ?>" aria-hidden="true"></i></button>
                        </form>
                        <form method="post" data-confirm="Delete the category &quot;<?= e($c['name']) ?>&quot;? This cannot be undone.">
                            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                            <button class="btn btn-icon btn-sm" type="submit" title="<?= (int) $c['provider_count'] ? 'In use — deactivate instead' : 'Delete' ?>" aria-label="Delete <?= e($c['name']) ?>" <?= (int) $c['provider_count'] ? 'disabled' : '' ?>><i class="fa-regular fa-trash-can" aria-hidden="true"></i></button>
                        </form>
                    </span></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$categories): ?>
                <tr><td colspan="6" class="text-center text-muted">No categories yet.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
