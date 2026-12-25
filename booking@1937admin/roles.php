<?php
/**
 * Roles & permissions. Anyone with the `staff` permission can view; only super admins can change roles
 * (otherwise a staff manager could give their own role every permission).
 * The super role always has every permission and cannot be edited or deleted.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('staff');

$canEdit = is_super_admin();
$errors = [];
$editId = int_param('edit');
$showForm = $canEdit && ($editId > 0 || get('add') === '1');
$editing = null;
if ($editId) {
    $editing = $db->getData('SELECT * FROM roles WHERE id = ? AND is_super = 0', [$editId]);
    if (!$editing || !$canEdit) {
        flash('error', $canEdit ? 'That role cannot be edited.' : 'Only a super admin can change roles.');
        redirect(admin_url('roles.php'));
    }
}

if (is_post()) {
    verify_csrf();
    if (!$canEdit) {
        flash('error', 'Only a super admin can change roles.');
        redirect(admin_url('roles.php'));
    }
    $action = post('action');
    $id = (int) post('id');
    $target = $id ? $db->getData('SELECT * FROM roles WHERE id = ? AND is_super = 0', [$id]) : null;
    if ($id && !$target) {
        flash('error', 'That role cannot be changed.');
        redirect(admin_url('roles.php'));
    }

    if ($action === 'save') {
        $name = post('name');
        $description = post('description');
        $modules = $_POST['modules'] ?? [];
        $modules = is_array($modules) ? array_values(array_intersect(array_keys(ADMIN_MODULES), $modules)) : [];

        if ($name === '' || mb_strlen($name) > 60) {
            $errors['name'] = 'Please enter a role name (up to 60 characters).';
        } elseif ($db->getProductCount('SELECT COUNT(*) FROM roles WHERE name = ? AND id <> ?', [$name, $id]) > 0) {
            $errors['name'] = 'A role with this name already exists.';
        }
        if (mb_strlen($description) > 255) {
            $errors['description'] = 'Keep the description under 255 characters.';
        }
        if (!$modules) {
            $errors['modules'] = 'Choose at least one section this role can access.';
        }

        if (!$errors) {
            // The DB helper returns false on an SQL error (it does not throw), so check every step.
            $db->startTransaction();
            if ($target) {
                $ok = $db->updateData('UPDATE roles SET name = ?, description = ? WHERE id = ?', [$name, $description ?: null, $id]);
                $roleId = $id;
            } else {
                $roleId = (int) $db->insertData('INSERT INTO roles (name, description, is_super) VALUES (?, ?, 0)', [$name, $description ?: null]);
                $ok = $roleId > 0;
            }
            $ok = $ok && $db->executeStatement('DELETE FROM role_permissions WHERE role_id = ?', [$roleId]);
            foreach ($modules as $module) {
                $ok = $ok && $db->insertData('INSERT INTO role_permissions (role_id, module) VALUES (?, ?)', [$roleId, $module]) !== false;
            }
            if (!$ok) {
                $db->rollbackTransaction();
                flash('error', 'The role could not be saved. Please try again.');
                redirect(admin_url('roles.php'));
            }
            $db->commitTransaction();
            log_activity($target ? 'role.update' : 'role.create', 'role', $roleId, 'Permissions: ' . implode(', ', $modules));
            flash('success', "Role \"$name\" saved.");
            redirect(admin_url('roles.php'));
        }
        $showForm = true;
        $editing = $target;
    } elseif ($action === 'delete' && $target) {
        $inUse = $db->getProductCount('SELECT COUNT(*) FROM admins WHERE role_id = ?', [$id]);
        if ($inUse > 0) {
            flash('error', "\"{$target['name']}\" is assigned to $inUse staff account(s). Move them to another role first.");
        } else {
            $db->executeStatement('DELETE FROM roles WHERE id = ?', [$id]);   // role_permissions rows cascade
            log_activity('role.delete', 'role', $id, $target['name']);
            flash('success', "Role \"{$target['name']}\" deleted.");
        }
        redirect(admin_url('roles.php'));
    } else {
        redirect(admin_url('roles.php'));
    }
}

$roles = $db->getAllData(
    'SELECT r.*, (SELECT COUNT(*) FROM admins a WHERE a.role_id = r.id) AS staff_count
       FROM roles r ORDER BY r.is_super DESC, r.name'
) ?: [];
$permRows = $db->getAllData('SELECT role_id, module FROM role_permissions') ?: [];
$perms = [];
foreach ($permRows as $p) {
    $perms[(int) $p['role_id']][] = $p['module'];
}

if ($errors) {
    $values = ['name' => post('name'), 'description' => post('description'),
               'modules' => is_array($_POST['modules'] ?? null) ? $_POST['modules'] : []];
} elseif ($editing) {
    $values = ['name' => $editing['name'], 'description' => (string) $editing['description'], 'modules' => $perms[(int) $editing['id']] ?? []];
} else {
    $values = ['name' => '', 'description' => '', 'modules' => []];
}

$pageTitle = 'Roles & permissions';
$breadcrumbs = ['Administration' => null, 'Roles' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Roles &amp; permissions</h1>
        <p>Each staff account has one role. A role decides which sections of the admin panel the person can open.</p>
    </div>
    <?php if ($canEdit): ?>
    <div class="actions"><a class="btn btn-primary" href="<?= e(admin_url('roles.php?add=1')) ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add role</a></div>
    <?php endif; ?>
</div>

<?php if (!$canEdit): ?>
<div class="alert alert-info"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div class="alert-body">You can view roles. Only a super admin can change them.</div></div>
<?php endif; ?>

<?php if ($showForm): ?>
<div class="card mb-5">
    <div class="card-header"><h2><?= $editing ? 'Edit role: ' . e($editing['name']) : 'New role' ?></h2></div>
    <form class="card-body" method="post" action="<?= e(admin_url('roles.php' . ($editing ? '?edit=' . (int) $editing['id'] : '?add=1'))) ?>" data-loading novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="name">Role name <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'name') ?>" id="name" name="name" value="<?= e($values['name']) ?>" maxlength="60" required<?= field_aria($errors, 'name') ?>>
                <?= field_error($errors, 'name') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="description">Description</label>
                <input class="form-control<?= invalid_class($errors, 'description') ?>" id="description" name="description" value="<?= e($values['description']) ?>" maxlength="255"<?= field_aria($errors, 'description') ?>>
                <?= field_error($errors, 'description') ?>
            </div>
        </div>
        <fieldset class="form-group">
            <legend class="form-label">Sections this role can access <span class="req">*</span></legend>
            <div class="check-grid">
                <?php foreach (ADMIN_MODULES as $key => $label): ?>
                <label class="check"><input type="checkbox" name="modules[]" value="<?= e($key) ?>" <?= in_array($key, $values['modules'], true) ? 'checked' : '' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div>
            <?= field_error($errors, 'modules') ?>
        </fieldset>
        <div class="form-actions">
            <a class="btn btn-ghost" href="<?= e(admin_url('roles.php')) ?>">Cancel</a>
            <button class="btn btn-primary" type="submit">Save role</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Role</th><th>Access</th><th class="num">Staff</th><?php if ($canEdit): ?><th class="actions">Actions</th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($roles as $r): $rid = (int) $r['id']; ?>
                <tr>
                    <td><strong><?= e($r['name']) ?></strong><?php if ($r['description']): ?><br><small class="text-muted"><?= e($r['description']) ?></small><?php endif; ?></td>
                    <td>
                        <?php if ((int) $r['is_super']): ?>
                            <span class="badge badge-gold"><i class="fa-solid fa-crown" aria-hidden="true"></i> Everything</span>
                        <?php elseif (empty($perms[$rid])): ?>
                            <span class="text-muted">No access</span>
                        <?php else: ?>
                            <span class="chip-list"><?php foreach ($perms[$rid] as $m): ?><span class="badge"><?= e(ADMIN_MODULES[$m] ?? $m) ?></span> <?php endforeach; ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="num"><?= (int) $r['staff_count'] ?></td>
                    <?php if ($canEdit): ?>
                    <td class="actions">
                        <?php if (!(int) $r['is_super']): ?>
                        <span class="table-actions">
                            <a class="btn btn-icon btn-sm" href="<?= e(admin_url('roles.php?edit=' . $rid)) ?>" title="Edit" aria-label="Edit <?= e($r['name']) ?>"><i class="fa-regular fa-pen-to-square" aria-hidden="true"></i></a>
                            <form method="post" data-confirm="Delete the role &quot;<?= e($r['name']) ?>&quot;?">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $rid ?>">
                                <button class="btn btn-icon btn-sm" type="submit" title="Delete" aria-label="Delete <?= e($r['name']) ?>" <?= (int) $r['staff_count'] ? 'disabled' : '' ?>><i class="fa-regular fa-trash-can" aria-hidden="true"></i></button>
                            </form>
                        </span>
                        <?php else: ?><small class="text-muted">Protected</small><?php endif; ?>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
