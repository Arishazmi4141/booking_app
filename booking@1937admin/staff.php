<?php
/**
 * Staff accounts: list, add, edit, activate/deactivate, reset password.
 * Rules: only super admins can create/edit super admin accounts or give the super role;
 * nobody can deactivate or change the role of their own account; the last active super admin is protected.
 * New accounts and reset passwords get a temporary password that must be changed at first login.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('staff');

$me = current_admin();
$roles = $db->getAllData('SELECT id, name, is_super FROM roles ORDER BY is_super DESC, name') ?: [];
$roleById = array_column($roles, null, 'id');

/** Can the current admin manage this account? Non-super staff managers can only manage accounts whose role
 *  is not super and has no permission they lack themselves (prevents taking over a higher account). */
function can_manage_staff(array $target, array $me)
{
    return $me['is_super'] || (!(int) $target['is_super'] && role_within_my_permissions($target['role_id'], $me));
}

/** True if every permission of the role is also one of my permissions (stops staff managers granting more than they have). */
function role_within_my_permissions($roleId, array $me)
{
    global $db;
    $modules = array_column($db->getAllData('SELECT module FROM role_permissions WHERE role_id = ?', [(int) $roleId]) ?: [], 'module');
    return !array_diff($modules, $me['permissions']);
}

function find_staff($id)
{
    global $db;
    return $db->getData('SELECT a.*, r.is_super, r.name AS role_name FROM admins a JOIN roles r ON r.id = a.role_id WHERE a.id = ?', [(int) $id]);
}

$errors = [];
$editId = int_param('edit');
$showForm = $editId > 0 || get('add') === '1';
$editing = $editId ? find_staff($editId) : null;
if ($editId && (!$editing || !can_manage_staff($editing, $me))) {
    flash('error', 'That staff account was not found or you cannot edit it.');
    redirect(admin_url('staff.php'));
}

if (is_post()) {
    verify_csrf();
    $action = post('action');
    $id = (int) post('id');
    $target = $id ? find_staff($id) : null;

    if ($id && (!$target || !can_manage_staff($target, $me))) {
        flash('error', 'That staff account was not found or you cannot change it.');
        redirect(admin_url('staff.php'));
    }

    if ($action === 'save') {
        $name   = post('name');
        $email  = strtolower(post('email'));
        $phone  = post('phone');
        $roleId = (int) post('role_id');
        $role   = $roleById[$roleId] ?? null;

        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'Please enter a name (up to 100 characters).';
        }
        if (!valid_email($email) || mb_strlen($email) > 150) {
            $errors['email'] = 'Please enter a valid email address.';
        } elseif ($db->getProductCount('SELECT COUNT(*) FROM admins WHERE email = ? AND id <> ?', [$email, $id]) > 0) {
            $errors['email'] = 'Another admin account already uses this email.';
        }
        if ($phone !== '' && !valid_phone($phone)) {
            $errors['phone'] = 'Please enter a valid phone number.';
        }
        if (!$role) {
            $errors['role_id'] = 'Please choose a role.';
        } elseif ((int) $role['is_super'] && !$me['is_super']) {
            $errors['role_id'] = 'Only a super admin can give the Super Admin role.';
        } elseif (!$me['is_super'] && !role_within_my_permissions($roleId, $me)) {
            $errors['role_id'] = 'You can only give roles whose permissions you also have.';
        } elseif ($target && (int) $target['id'] === (int) $me['id'] && $roleId !== (int) $target['role_id']) {
            $errors['role_id'] = 'You cannot change your own role.';
        } elseif ($target && (int) $target['is_super'] && !(int) $role['is_super'] && $target['status'] === 'active'
            && active_super_admin_count((int) $target['id']) === 0) {
            $errors['role_id'] = 'This is the last active super admin — the role cannot be changed.';
        }

        if (!$errors) {
            if ($target) {
                $db->updateData('UPDATE admins SET name = ?, email = ?, phone = ?, role_id = ? WHERE id = ?',
                    [$name, $email, $phone !== '' ? $phone : null, $roleId, $target['id']]);
                log_activity('staff.update', 'admin', $target['id'], "Role: {$role['name']}");
                flash('success', "Staff account \"$name\" updated.");
            } else {
                $temp = temporary_password();
                $newId = $db->insertData(
                    'INSERT INTO admins (role_id, name, email, phone, password_hash, status, must_change_password) VALUES (?, ?, ?, ?, ?, \'active\', 1)',
                    [$roleId, $name, $email, $phone !== '' ? $phone : null, password_hash($temp, PASSWORD_DEFAULT)]
                );
                log_activity('staff.create', 'admin', $newId, "Role: {$role['name']}");
                flash('success', "Staff account created. Temporary password for $email: $temp — share it securely; it must be changed at first login. It will not be shown again.");
            }
            redirect(admin_url('staff.php'));
        }
        $showForm = true;
        $editing = $target;
    } elseif ($action === 'toggle_status' && $target) {
        $newStatus = $target['status'] === 'active' ? 'inactive' : 'active';
        if ((int) $target['id'] === (int) $me['id']) {
            flash('error', 'You cannot deactivate your own account.');
        } elseif ($newStatus === 'inactive' && (int) $target['is_super'] && active_super_admin_count((int) $target['id']) === 0) {
            flash('error', 'This is the last active super admin and cannot be deactivated.');
        } else {
            $db->updateData('UPDATE admins SET status = ? WHERE id = ?', [$newStatus, $target['id']]);
            log_activity('staff.' . ($newStatus === 'active' ? 'activate' : 'deactivate'), 'admin', $target['id']);
            flash('success', "\"{$target['name']}\" is now " . $newStatus . '.');
        }
        redirect(admin_url('staff.php'));
    } elseif ($action === 'reset_password' && $target) {
        if ((int) $target['id'] === (int) $me['id']) {
            flash('error', 'Change your own password from your profile page.');
        } else {
            $temp = temporary_password();
            $db->updateData('UPDATE admins SET password_hash = ?, must_change_password = 1 WHERE id = ?',
                [password_hash($temp, PASSWORD_DEFAULT), $target['id']]);
            invalidate_password_resets('admin', (int) $target['id']);
            log_activity('staff.password_reset', 'admin', $target['id']);
            flash('success', "New temporary password for {$target['email']}: $temp — share it securely; it must be changed at next login. It will not be shown again.");
        }
        redirect(admin_url('staff.php'));
    } else {
        redirect(admin_url('staff.php'));
    }
}

$staff = $db->getAllData(
    'SELECT a.id, a.role_id, a.name, a.email, a.phone, a.status, a.last_login_at, a.must_change_password, a.photo,
            r.name AS role_name, r.is_super
       FROM admins a JOIN roles r ON r.id = a.role_id
      ORDER BY a.status, r.is_super DESC, a.name'
) ?: [];

$values = $errors
    ? ['name' => post('name'), 'email' => post('email'), 'phone' => post('phone'), 'role_id' => (int) post('role_id')]
    : ($editing
        ? ['name' => $editing['name'], 'email' => $editing['email'], 'phone' => (string) $editing['phone'], 'role_id' => (int) $editing['role_id']]
        : ['name' => '', 'email' => '', 'phone' => '', 'role_id' => 0]);

$pageTitle = 'Staff';
$breadcrumbs = ['Administration' => null, 'Staff' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Staff</h1>
        <p>Admin accounts and their roles. Permissions are managed per role on the <a href="<?= e(admin_url('roles.php')) ?>">Roles</a> page.</p>
    </div>
    <div class="actions">
        <a class="btn btn-primary" href="<?= e(admin_url('staff.php?add=1')) ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add staff</a>
    </div>
</div>

<?php if ($showForm): ?>
<div class="card mb-5">
    <div class="card-header"><h2><?= $editing ? 'Edit ' . e($editing['name']) : 'New staff account' ?></h2></div>
    <form class="card-body" method="post" action="<?= e(admin_url('staff.php' . ($editing ? '?edit=' . (int) $editing['id'] : '?add=1'))) ?>" data-loading novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="name">Full name <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'name') ?>" id="name" name="name" value="<?= e($values['name']) ?>" maxlength="100" required<?= field_aria($errors, 'name') ?>>
                <?= field_error($errors, 'name') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="email">Email <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'email') ?>" id="email" name="email" type="email" value="<?= e($values['email']) ?>" maxlength="150" required<?= field_aria($errors, 'email') ?>>
                <?= field_error($errors, 'email') ?>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label" for="phone">Phone</label>
                <input class="form-control<?= invalid_class($errors, 'phone') ?>" id="phone" name="phone" type="tel" value="<?= e($values['phone']) ?>" maxlength="20"<?= field_aria($errors, 'phone') ?>>
                <?= field_error($errors, 'phone') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="role_id">Role <span class="req">*</span></label>
                <select class="form-select<?= invalid_class($errors, 'role_id') ?>" id="role_id" name="role_id" required<?= field_aria($errors, 'role_id') ?>>
                    <option value="">Choose a role…</option>
                    <?php foreach ($roles as $r):
                        if (!$me['is_super'] && ((int) $r['is_super'] || !role_within_my_permissions($r['id'], $me))) { continue; } ?>
                    <option value="<?= (int) $r['id'] ?>" <?= $values['role_id'] === (int) $r['id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= field_error($errors, 'role_id') ?>
            </div>
        </div>
        <?php if (!$editing): ?>
        <p class="form-help">A temporary password is generated and shown once after saving. The person must change it at first login.</p>
        <?php endif; ?>
        <div class="form-actions">
            <a class="btn btn-ghost" href="<?= e(admin_url('staff.php')) ?>">Cancel</a>
            <button class="btn btn-primary" type="submit"><?= $editing ? 'Save changes' : 'Create account' ?></button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Name</th><th>Role</th><th>Status</th><th>Last login</th><th class="actions">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($staff as $s):
                $isMe = (int) $s['id'] === (int) $me['id'];
                $manageable = can_manage_staff($s, $me);
            ?>
                <tr>
                    <td>
                        <strong><?= e($s['name']) ?></strong><?= $isMe ? ' <span class="badge badge-primary">You</span>' : '' ?><br>
                        <small class="text-muted"><?= e($s['email']) ?></small>
                    </td>
                    <td><?= e($s['role_name']) ?><?= (int) $s['is_super'] ? ' <i class="fa-solid fa-crown text-accent" title="All permissions" aria-label="All permissions"></i>' : '' ?></td>
                    <td>
                        <span class="badge badge-dot status-<?= e($s['status']) ?>"><?= e(ucfirst($s['status'])) ?></span>
                        <?php if ((int) $s['must_change_password']): ?><br><small class="text-muted">Temporary password</small><?php endif; ?>
                    </td>
                    <td><?= $s['last_login_at'] ? e(format_datetime($s['last_login_at'])) : '<span class="text-muted">Never</span>' ?></td>
                    <td class="actions">
                        <?php if ($manageable): ?>
                        <span class="table-actions">
                            <a class="btn btn-icon btn-sm" href="<?= e(admin_url('staff.php?edit=' . (int) $s['id'])) ?>" title="Edit" aria-label="Edit <?= e($s['name']) ?>"><i class="fa-regular fa-pen-to-square" aria-hidden="true"></i></a>
                            <?php if (!$isMe): ?>
                            <form method="post" data-confirm="Generate a new temporary password for <?= e($s['name']) ?>? Their current password will stop working.">
                                <?= csrf_field() ?><input type="hidden" name="action" value="reset_password"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                                <button class="btn btn-icon btn-sm" type="submit" title="Reset password" aria-label="Reset password for <?= e($s['name']) ?>"><i class="fa-solid fa-key" aria-hidden="true"></i></button>
                            </form>
                            <form method="post" data-confirm="<?= $s['status'] === 'active' ? 'Deactivate' : 'Activate' ?> <?= e($s['name']) ?>?">
                                <?= csrf_field() ?><input type="hidden" name="action" value="toggle_status"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                                <button class="btn btn-icon btn-sm" type="submit" title="<?= $s['status'] === 'active' ? 'Deactivate' : 'Activate' ?>" aria-label="<?= $s['status'] === 'active' ? 'Deactivate' : 'Activate' ?> <?= e($s['name']) ?>"><i class="fa-solid <?= $s['status'] === 'active' ? 'fa-user-slash' : 'fa-user-check' ?>" aria-hidden="true"></i></button>
                            </form>
                            <?php endif; ?>
                        </span>
                        <?php else: ?>
                        <small class="text-muted">No access</small>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
