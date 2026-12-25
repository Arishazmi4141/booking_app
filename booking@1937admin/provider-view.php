<?php
/**
 * Provider detail + all status actions.
 * Safety rules (also enforced by DB CHECK constraints):
 *  - "Verify ID" needs an uploaded document + type + last 4 and an adult date of birth.
 *  - "Approve" needs every item of provider_approval_checks() (adult, document, verified, consent).
 *  - An approved provider cannot lose its verification: suspend first.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('providers');

$id = int_param('id');
$p = $db->getData('SELECT p.*, c.name AS category_name FROM providers p JOIN categories c ON c.id = p.category_id WHERE p.id = ?', [$id]);
if (!$p) {
    flash('error', 'Provider not found.');
    redirect(admin_url('providers.php'));
}
$self = admin_url('provider-view.php?id=' . $id);
$bookingCount = (int) $db->getProductCount('SELECT COUNT(*) FROM bookings WHERE provider_id = ?', [$id]);

/** Tell the provider about a decision (only if we have their email). Goes through the single send_mail() hook. */
function provider_mail(array $p, $subject, $body)
{
    if (!empty($p['email'])) {
        send_mail($p['email'], $subject, "Hello {$p['display_name']},\n\n$body\n\n— " . setting('site_name', 'Booking App'));
    }
}

if (is_post()) {
    verify_csrf();
    $action = post('action');
    $now = date('Y-m-d H:i:s');

    switch ($action) {
        case 'verify_id':
            if (empty($p['id_document_file']) || empty($p['id_document_type']) || empty($p['id_document_last4'])) {
                flash('error', 'Upload the ID document and enter its type and last 4 characters first.');
            } elseif (!is_adult($p['date_of_birth'], minimum_age())) {
                flash('error', 'The date of birth is under the minimum age. The ID cannot be verified.');
            } elseif ((int) $p['id_verified'] === 1) {
                flash('info', 'The ID is already verified.');
            } else {
                $db->updateData('UPDATE providers SET id_verified = 1, id_verified_by = ?, id_verified_at = ? WHERE id = ?', [admin_id(), $now, $id]);
                log_activity('provider.verify_id', 'provider', $id);
                flash('success', 'ID marked as verified.');
            }
            break;

        case 'unverify_id':
            if ($p['status'] === 'approved') {
                flash('error', 'An approved provider must stay verified. Suspend the provider first.');
            } else {
                $db->updateData('UPDATE providers SET id_verified = 0, id_verified_by = NULL, id_verified_at = NULL WHERE id = ?', [$id]);
                log_activity('provider.unverify_id', 'provider', $id);
                flash('success', 'ID verification removed.');
            }
            break;

        case 'approve':
            if ($p['status'] === 'approved') {
                flash('info', 'The provider is already approved.');
            } elseif (!provider_can_be_approved($p)) {
                flash('error', 'Approval is blocked: complete every item of the verification checklist first.');
            } else {
                $db->updateData(
                    "UPDATE providers SET status = 'approved', is_active = 1, approved_by = ?, approved_at = ?, rejection_reason = NULL WHERE id = ?",
                    [admin_id(), $now, $id]
                );
                log_activity($p['status'] === 'suspended' ? 'provider.reinstate' : 'provider.approve', 'provider', $id);
                provider_mail($p, 'Your profile has been approved', 'Your profile has been verified and approved. It is now visible to customers.');
                flash('success', $p['status'] === 'suspended' ? 'Provider reinstated and active again.' : 'Provider approved and active.');
            }
            break;

        case 'reject':
        case 'suspend':
            $reason = post('reason');
            $target = $action === 'reject' ? 'rejected' : 'suspended';
            $allowedFrom = $action === 'reject' ? ['pending', 'suspended'] : ['approved'];
            if (!in_array($p['status'], $allowedFrom, true)) {
                flash('error', 'This action is not possible for a provider with status “' . $p['status'] . '”.');
            } elseif ($action === 'reject' && $reason === '') {
                flash('error', 'Enter the reason for the rejection.');
            } elseif (mb_strlen($reason) > 500) {
                flash('error', 'The reason must be at most 500 characters.');
            } else {
                $db->updateData('UPDATE providers SET status = ?, is_active = 0, rejection_reason = ? WHERE id = ?', [$target, $reason ?: null, $id]);
                log_activity('provider.' . $action, 'provider', $id, $reason ?: null);
                if ($action === 'reject') {
                    provider_mail($p, 'About your application', "We could not approve your profile.\nReason: $reason");
                }
                flash('success', $action === 'reject' ? 'Provider rejected.' : 'Provider suspended — hidden from the website immediately.');
                if ($action === 'suspend') {
                    $open = (int) $db->getProductCount("SELECT COUNT(*) FROM bookings WHERE provider_id = ? AND status IN ('pending','confirmed') AND start_at >= NOW()", [$id]);
                    if ($open) {
                        flash('warning', "This provider still has $open upcoming booking(s). Review them in Bookings.");
                    }
                }
            }
            break;

        case 'activate':
        case 'deactivate':
            if ($action === 'activate' && $p['status'] !== 'approved') {
                flash('error', 'Only approved providers can be activated.');
            } else {
                $db->updateData('UPDATE providers SET is_active = ? WHERE id = ?', [$action === 'activate' ? 1 : 0, $id]);
                log_activity('provider.' . $action, 'provider', $id);
                flash('success', $action === 'activate' ? 'Provider activated.' : 'Provider deactivated (hidden from the website).');
            }
            break;

        case 'feature':
        case 'unfeature':
            $db->updateData('UPDATE providers SET is_featured = ? WHERE id = ?', [$action === 'feature' ? 1 : 0, $id]);
            log_activity('provider.' . $action, 'provider', $id);
            flash('success', $action === 'feature' ? 'Provider will be featured on the homepage while visible.' : 'Removed from the homepage.');
            break;

        case 'delete':
            if (!in_array($p['status'], ['pending', 'rejected'], true) || $bookingCount > 0) {
                flash('error', 'Only pending or rejected providers without bookings can be deleted. Deactivate or suspend instead.');
                break;
            }
            $photos = $db->getAllData('SELECT file FROM provider_photos WHERE provider_id = ?', [$id]) ?: [];
            // One statement: photos, services, hours and time off are removed by ON DELETE CASCADE.
            if (!$db->executeStatement('DELETE FROM providers WHERE id = ?', [$id])) {
                flash('error', 'The provider could not be deleted.');
                break;
            }
            foreach ($photos as $row) {
                delete_upload($row['file']);
            }
            foreach ([$p['photo'], $p['id_document_file']] as $file) {
                if ($file) {
                    delete_upload($file);
                }
            }
            log_activity('provider.delete', 'provider', $id, $p['display_name']);
            flash('success', 'Provider “' . $p['display_name'] . '” deleted.');
            redirect(admin_url('providers.php'));

        default:
            flash('error', 'Unknown action.');
    }
    redirect($self);
}

$checks = provider_approval_checks($p);
$canApprove = provider_can_be_approved($p);
$problems = provider_visibility_problems($p);
$age = age_from_dob($p['date_of_birth']);
$gallery = $db->getAllData('SELECT file FROM provider_photos WHERE provider_id = ? ORDER BY sort_order, id', [$id]) ?: [];
$services = $db->getAllData(
    'SELECT ps.price, ps.duration_min, ps.status, s.name FROM provider_services ps JOIN services s ON s.id = ps.service_id
     WHERE ps.provider_id = ? ORDER BY s.sort_order, s.name', [$id]) ?: [];
$hours = $db->getAllData("SELECT day_of_week, start_time, end_time FROM provider_availability WHERE provider_id = ? AND status = 'active' ORDER BY day_of_week, start_time", [$id]) ?: [];
$byDay = [];
foreach ($hours as $h) {
    $byDay[(int) $h['day_of_week']][] = short_time($h['start_time']) . '–' . short_time($h['end_time']);
}
$bookings = $db->getAllData(
    'SELECT b.id, b.booking_code, b.start_at, b.service_name, b.status, c.full_name FROM bookings b JOIN customers c ON c.id = b.customer_id
     WHERE b.provider_id = ? ORDER BY b.start_at DESC LIMIT 5', [$id]) ?: [];
$history = $db->getAllData(
    "SELECT l.action, l.details, l.created_at, a.name FROM admin_activity_log l LEFT JOIN admins a ON a.id = l.admin_id
     WHERE l.entity = 'provider' AND l.entity_id = ? ORDER BY l.id DESC LIMIT 12", [$id]) ?: [];
$verifier = $p['id_verified_by'] ? $db->getData('SELECT name FROM admins WHERE id = ?', [$p['id_verified_by']]) : null;
$approver = $p['approved_by'] ? $db->getData('SELECT name FROM admins WHERE id = ?', [$p['approved_by']]) : null;

$pageTitle = $p['display_name'];
$activeMenu = 'providers';
$breadcrumbs = ['Providers' => 'providers.php', $p['display_name'] => null];
include __DIR__ . '/include/header.php';

/** Small POST button form for a status action. */
function action_button($action, $label, $class = 'btn', $confirm = null, $icon = null)
{
    $html = '<form method="post"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field()
          . '<input type="hidden" name="action" value="' . e($action) . '">'
          . '<button class="' . e($class) . '" type="submit">' . ($icon ? '<i class="' . e($icon) . '" aria-hidden="true"></i> ' : '') . e($label) . '</button></form>';
    return $html;
}
?>
<div class="admin-page-head">
    <div class="provider-head">
        <img src="<?= e(upload_url($p['photo'])) ?>" alt="">
        <div>
            <h1><?= e($p['display_name']) ?></h1>
            <p>
                <span class="badge badge-dot status-<?= e($p['status']) ?>"><?= e(ucfirst($p['status'])) ?></span>
                <?php if (!$problems): ?><span class="badge badge-success">Visible on website</span><?php else: ?><span class="badge">Hidden</span><?php endif; ?>
                <?php if ($p['is_featured']): ?><span class="badge badge-gold"><i class="fa-solid fa-star" aria-hidden="true"></i> Featured</span><?php endif; ?>
            </p>
            <p><?= e($p['category_name']) ?> · <?= $age !== null ? (int) $age . ' yrs' : '—' ?><?= $p['city'] ? ' · ' . e($p['city']) : '' ?> · <?= $p['source'] === 'application' ? 'Applied online' : 'Added by admin' ?> <?= e(format_date($p['created_at'])) ?></p>
        </div>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(admin_url('provider-form.php?id=' . $id)) ?>"><i class="fa-regular fa-pen-to-square" aria-hidden="true"></i> Edit</a>
        <a class="btn" href="<?= e(admin_url('provider-services.php?id=' . $id)) ?>"><i class="fa-solid fa-tags" aria-hidden="true"></i> Services</a>
        <a class="btn" href="<?= e(admin_url('provider-availability.php?id=' . $id)) ?>"><i class="fa-regular fa-clock" aria-hidden="true"></i> Availability</a>
    </div>
</div>

<?php if ($p['rejection_reason'] && in_array($p['status'], ['rejected', 'suspended'], true)): ?>
<div class="alert alert-warning" role="status"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div class="alert-body"><strong><?= $p['status'] === 'rejected' ? 'Rejection' : 'Suspension' ?> reason:</strong> <?= e($p['rejection_reason']) ?></div></div>
<?php endif; ?>

<div class="detail-grid">
    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Profile</h2></div>
            <div class="card-body">
                <dl class="dl">
                    <dt>Date of birth</dt><dd><?= e(format_date($p['date_of_birth'])) ?> (<?= $age !== null ? (int) $age : '—' ?> years)</dd>
                    <dt>Email</dt><dd><?= $p['email'] ? e($p['email']) : '—' ?></dd>
                    <dt>Phone</dt><dd><?= $p['phone'] ? e($p['phone']) : '—' ?></dd>
                    <dt>Languages</dt><dd><?= $p['languages'] ? e($p['languages']) : '—' ?></dd>
                    <dt>Profile URL</dt><dd><?= e($p['slug']) ?></dd>
                    <dt>Short description</dt><dd><?= $p['short_bio'] ? e($p['short_bio']) : '—' ?></dd>
                    <dt>About</dt><dd><?= $p['bio'] ? nl2br(e($p['bio'])) : '—' ?></dd>
                </dl>
                <?php if ($gallery): ?>
                <div class="gallery-grid mt-4">
                    <?php foreach ($gallery as $g): ?><figure class="gallery-item"><img src="<?= e(upload_url($g['file'])) ?>" alt="Gallery photo"></figure><?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2>Services &amp; pricing</h2><a class="btn btn-sm" href="<?= e(admin_url('provider-services.php?id=' . $id)) ?>">Manage</a></div>
            <?php if ($services): ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Service</th><th>Duration</th><th>Price</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($services as $s): ?>
                <tr><td><?= e($s['name']) ?></td><td><?= (int) $s['duration_min'] ?> min</td><td><?= e(money($s['price'])) ?></td><td><span class="badge badge-dot status-<?= e($s['status']) ?>"><?= e(ucfirst($s['status'])) ?></span></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php else: ?>
            <div class="card-body"><p class="text-muted text-sm mb-0">No services yet — customers cannot book this provider until at least one active service is added.</p></div>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-header"><h2>Weekly hours</h2><a class="btn btn-sm" href="<?= e(admin_url('provider-availability.php?id=' . $id)) ?>">Manage</a></div>
            <div class="card-body">
                <?php if ($byDay): ?>
                <dl class="dl">
                    <?php foreach (DAY_NAMES as $d => $name): ?>
                    <dt><?= e($name) ?></dt><dd><?= isset($byDay[$d]) ? e(implode(', ', $byDay[$d])) : '<span class="text-muted">Off</span>' ?></dd>
                    <?php endforeach; ?>
                </dl>
                <?php else: ?>
                <p class="text-muted text-sm mb-0">No working hours set — no time slots can be booked.</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2>Recent bookings</h2><span class="text-sm text-muted"><?= (int) $bookingCount ?> total<?php if (admin_can('bookings')): ?> · <a href="<?= e(admin_url('bookings.php?provider=' . $id)) ?>">All</a> · <a href="<?= e(admin_url('calendar.php?provider=' . $id)) ?>">Calendar</a><?php endif; ?></span></div>
            <?php if ($bookings): ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Code</th><th>Date</th><th>Customer</th><th>Service</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($bookings as $b): ?>
                <tr><td><?= admin_can('bookings') ? '<a class="code" href="' . e(admin_url('booking-view.php?id=' . (int) $b['id'])) . '">' . e($b['booking_code']) . '</a>' : e($b['booking_code']) ?></td><td><?= e(format_datetime($b['start_at'])) ?></td><td><?= e($b['full_name']) ?></td><td><?= e($b['service_name']) ?></td><td><?= booking_status_badge($b['status']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php else: ?>
            <div class="card-body"><p class="text-muted text-sm mb-0">No bookings yet.</p></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Verification checklist</h2></div>
            <div class="card-body">
                <ul class="checklist">
                    <?php foreach ($checks as $c): ?>
                    <li><i class="fa-solid <?= $c['ok'] ? 'fa-circle-check ok' : 'fa-circle-xmark no' ?>" aria-hidden="true"></i><span><?= e($c['label']) ?><span class="sr-only"> — <?= $c['ok'] ? 'done' : 'missing' ?></span></span></li>
                    <?php endforeach; ?>
                </ul>
                <hr>
                <dl class="dl">
                    <dt>ID document</dt>
                    <dd>
                        <?= e(PROVIDER_ID_TYPES[$p['id_document_type']] ?? '—') ?><?= $p['id_document_last4'] ? ' ••••' . e($p['id_document_last4']) : '' ?>
                        <?php if ($p['id_document_file']): ?><br><a href="<?= e(admin_url('file.php?provider=' . $id)) ?>" target="_blank" rel="noopener"><i class="fa-regular fa-file" aria-hidden="true"></i> Open document</a><?php endif; ?>
                    </dd>
                    <dt>ID verified</dt><dd><?= $p['id_verified'] ? 'Yes — ' . e($verifier['name'] ?? 'removed admin') . ', ' . e(format_datetime($p['id_verified_at'])) : 'No' ?></dd>
                    <dt>Consent</dt><dd><?= $p['consent_signed_at'] ? e(format_datetime($p['consent_signed_at'])) : 'Not recorded' ?></dd>
                    <?php if ($p['approved_at']): ?><dt>Approved</dt><dd><?= e($approver['name'] ?? 'removed admin') ?>, <?= e(format_datetime($p['approved_at'])) ?></dd><?php endif; ?>
                </dl>
                <div class="d-flex flex-wrap gap-2 mt-4">
                    <?php if (!$p['id_verified']): ?>
                        <?php if ($p['id_document_file'] && $p['id_document_type'] && $p['id_document_last4'] && $checks['adult']['ok']): ?>
                        <?= action_button('verify_id', 'Mark ID verified', 'btn btn-sm btn-outline', 'Confirm you opened the document, the photo matches, the last 4 characters match and the date of birth on the ID matches ' . format_date($p['date_of_birth']) . '.', 'fa-solid fa-id-card') ?>
                        <?php else: ?>
                        <p class="text-sm text-muted mb-0">Upload the ID document (with type and last 4) on the <a href="<?= e(admin_url('provider-form.php?id=' . $id)) ?>">edit page</a> before verifying.</p>
                        <?php endif; ?>
                    <?php elseif ($p['status'] !== 'approved'): ?>
                        <?= action_button('unverify_id', 'Remove verification', 'btn btn-sm btn-ghost', 'Remove the ID verification?') ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2>Status &amp; visibility</h2></div>
            <div class="card-body">
                <?php if ($problems): ?>
                <p class="text-sm mb-3"><strong>Hidden from the website:</strong> <?= e(implode(' · ', $problems)) ?>.</p>
                <?php else: ?>
                <p class="text-sm mb-3 text-success"><i class="fa-solid fa-eye" aria-hidden="true"></i> Visible to customers.</p>
                <?php endif; ?>
                <div class="d-flex flex-wrap gap-2">
                    <?php if (in_array($p['status'], ['pending', 'rejected', 'suspended'], true)): ?>
                        <?php if ($canApprove): ?>
                        <?= action_button('approve', $p['status'] === 'suspended' ? 'Reinstate' : 'Approve', 'btn btn-sm btn-primary', 'Approve this provider and make the profile visible?', 'fa-solid fa-check') ?>
                        <?php else: ?>
                        <button class="btn btn-sm btn-primary" type="button" disabled title="Complete the verification checklist first"><i class="fa-solid fa-lock" aria-hidden="true"></i> <?= $p['status'] === 'suspended' ? 'Reinstate' : 'Approve' ?></button>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if (in_array($p['status'], ['pending', 'suspended'], true)): ?>
                    <button class="btn btn-sm btn-outline text-danger" type="button" data-modal-open="reject-modal"><i class="fa-solid fa-xmark" aria-hidden="true"></i> Reject</button>
                    <?php endif; ?>
                    <?php if ($p['status'] === 'approved'): ?>
                    <button class="btn btn-sm btn-outline text-danger" type="button" data-modal-open="suspend-modal"><i class="fa-solid fa-ban" aria-hidden="true"></i> Suspend</button>
                        <?= $p['is_active']
                            ? action_button('deactivate', 'Deactivate', 'btn btn-sm', 'Hide this provider from the website?')
                            : action_button('activate', 'Activate', 'btn btn-sm') ?>
                    <?php endif; ?>
                    <?= $p['is_featured'] ? action_button('unfeature', 'Unfeature', 'btn btn-sm btn-ghost', null, 'fa-regular fa-star') : action_button('feature', 'Feature', 'btn btn-sm btn-ghost', null, 'fa-solid fa-star') ?>
                </div>
                <?php if (in_array($p['status'], ['pending', 'rejected'], true)): ?>
                <hr>
                <?php if ($bookingCount === 0): ?>
                <?= action_button('delete', 'Delete provider', 'btn btn-sm btn-ghost text-danger', 'Delete this provider, the photos and the ID document permanently? This cannot be undone.', 'fa-regular fa-trash-can') ?>
                <?php else: ?>
                <button class="btn btn-sm btn-ghost" type="button" disabled title="Providers with bookings cannot be deleted">Delete provider</button>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2>History</h2></div>
            <div class="card-body">
                <?php if ($history): ?>
                <ul class="timeline">
                    <?php foreach ($history as $h): ?>
                    <li><strong><?= e(ucfirst(str_replace(['provider.', '_'], ['', ' '], $h['action']))) ?></strong>
                        <span class="when"><?= e($h['name'] ?? 'System') ?> · <?= e(format_datetime($h['created_at'])) ?></span>
                        <?php if ($h['details']): ?><div><?= e($h['details']) ?></div><?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php else: ?>
                <p class="text-muted text-sm mb-0">No admin actions yet.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php foreach (['reject' => ['Reject provider', 'Reason (required, sent to the provider if an email is on file)', true], 'suspend' => ['Suspend provider', 'Reason (internal note)', false]] as $key => [$title, $label, $required]): ?>
<div class="modal" id="<?= e($key) ?>-modal" hidden role="dialog" aria-modal="true" aria-labelledby="<?= e($key) ?>-modal-title">
    <div class="modal-backdrop"></div>
    <form class="modal-dialog" method="post" tabindex="-1">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= e($key) ?>">
        <div class="modal-header"><h2 id="<?= e($key) ?>-modal-title"><?= e($title) ?></h2><button class="icon-btn" type="button" data-modal-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></div>
        <div class="modal-body">
            <?php if ($key === 'suspend'): ?><p class="text-sm">The profile is hidden from the website immediately. Use this for any safety concern.</p><?php endif; ?>
            <label class="form-label" for="<?= e($key) ?>-reason"><?= e($label) ?></label>
            <textarea class="form-control" id="<?= e($key) ?>-reason" name="reason" rows="3" maxlength="500"<?= $required ? ' required' : '' ?>></textarea>
        </div>
        <div class="modal-footer"><button class="btn btn-ghost" type="button" data-modal-close>Cancel</button><button class="btn btn-danger" type="submit"><?= e($title) ?></button></div>
    </form>
</div>
<?php endforeach; ?>
<?php include __DIR__ . '/include/footer.php'; ?>
