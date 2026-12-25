<?php
/**
 * Safety report (CLAUDE.md §10.1): a logged-in customer reports a provider, one of their own bookings, or a general
 * concern → safety_reports (status open) + admin notification (red flags marked URGENT). Reviewed by admins in
 * safety-reports.php (Phase 11). report.php?provider=ID / ?booking=ID pre-fills what the report is about.
 * Limits: a provider must be publicly visible or one the customer has booked; a booking must be the customer's own;
 * max 5 reports per customer per 24 hours.
 */
require_once __DIR__ . '/config/config.php';
require_customer();

const REPORTS_PER_DAY = 5;

$cid = customer_id();
$errors = [];

/** The booking this customer may report, or null. */
function report_booking($bookingId, $cid)
{
    global $db;
    if ($bookingId < 1) {
        return null;
    }
    return $db->getData(
        'SELECT b.id, b.booking_code, b.provider_id, p.display_name FROM bookings b JOIN providers p ON p.id = b.provider_id
         WHERE b.id = ? AND b.customer_id = ?',
        [$bookingId, $cid]
    ) ?: null;
}

/** The provider this customer may report (visible, or booked by them before), or null. */
function report_provider($providerId, $cid)
{
    global $db;
    if ($providerId < 1) {
        return null;
    }
    return $db->getData(
        'SELECT p.id, p.display_name FROM providers p WHERE p.id = ? AND (' . visible_providers_sql('p') . '
            OR EXISTS (SELECT 1 FROM bookings b WHERE b.provider_id = p.id AND b.customer_id = ?))',
        [$providerId, $cid]
    ) ?: null;
}

$source = is_post() ? 'post' : 'get';
$booking = report_booking(int_param('booking', $source), $cid);
$provider = $booking ? report_provider((int) $booking['provider_id'], $cid) : report_provider(int_param('provider', $source), $cid);
if ($booking && !$provider) {
    // A booking with a provider who has since been removed from the site: still reportable through the booking.
    $provider = ['id' => (int) $booking['provider_id'], 'display_name' => $booking['display_name']];
}
$v = ['reason' => '', 'details' => ''];

if (is_post()) {
    verify_csrf();
    $v['reason'] = post('reason');
    $v['details'] = post('details');

    $recent = (int) $db->getValue('SELECT COUNT(*) FROM safety_reports WHERE customer_id = ? AND created_at > NOW() - INTERVAL 1 DAY', [$cid]);
    if ($recent >= REPORTS_PER_DAY) {
        $errors['form'] = 'You have sent several reports today. Our team is reviewing them — if this is urgent, please contact us directly or call 112 in an emergency.';
    }
    if (!array_key_exists($v['reason'], SAFETY_REPORT_REASONS)) {
        $errors['reason'] = 'Please choose what the report is about.';
    }
    if (mb_strlen($v['details']) < 20 || mb_strlen($v['details']) > 3000) {
        $errors['details'] = 'Please describe what happened in 20–3000 characters.';
    }

    if (!$errors) {
        $id = $db->insertData(
            'INSERT INTO safety_reports (customer_id, provider_id, booking_id, reason, details) VALUES (?, ?, ?, ?, ?)',
            [$cid, $provider['id'] ?? null, $booking['id'] ?? null, $v['reason'], $v['details']]
        );
        if ($id) {
            $urgent = in_array($v['reason'], SAFETY_RED_FLAGS, true);
            notify_admins(
                'safety_report',
                ($urgent ? 'URGENT safety report: ' : 'Safety report: ') . SAFETY_REPORT_REASONS[$v['reason']],
                ($provider ? 'About ' . $provider['display_name'] : 'General report') . ($booking ? ' · booking ' . $booking['booking_code'] : ''),
                'safety-reports.php?id=' . (int) $id
            );
            notify_customer($cid, 'safety_report', 'We received your safety report', 'Thank you. Our safety team will review it and may contact you by email.');
            $_SESSION['report_sent'] = true;
            redirect('report.php');
        }
        $errors['form'] = 'Sorry, your report could not be sent. Please try again.';
    }
}

$sent = !empty($_SESSION['report_sent']);
unset($_SESSION['report_sent']);

$pageTitle = 'Report a concern';
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container container-narrow">
        <h1>Report a safety concern</h1>
        <p>Reports go straight to our safety team and are kept confidential. The person you report is not told who reported them.</p>
    </div>
</section>

<section class="section pt-0">
    <div class="container container-narrow">
        <div class="alert alert-error" role="note">
            <i class="fa-solid fa-phone" aria-hidden="true"></i>
            <div class="alert-body"><strong>In an emergency</strong>If you or someone else is in immediate danger, call <strong>112</strong> (police / emergency services) first.</div>
        </div>

        <?php if ($sent): ?>
        <div class="card card-body text-center mt-5">
            <div class="success-icon"><i class="fa-solid fa-check" aria-hidden="true"></i></div>
            <h2>Thank you for telling us</h2>
            <p class="text-muted">Our safety team reviews every report. Serious concerns — for example a possible minor or someone not acting freely — are handled first and may lead to the profile being suspended immediately.</p>
            <div class="cluster justify-center">
                <a class="btn btn-primary" href="<?= e(url('dashboard.php')) ?>">Go to my dashboard</a>
                <a class="btn btn-outline" href="<?= e(url('report.php')) ?>">Send another report</a>
            </div>
        </div>
        <?php else: ?>
        <form class="form-card mt-5" method="post" action="<?= e(url('report.php')) ?>" data-loading novalidate>
            <?= csrf_field() ?>
            <?php if ($provider): ?><input type="hidden" name="provider" value="<?= (int) $provider['id'] ?>"><?php endif; ?>
            <?php if ($booking): ?><input type="hidden" name="booking" value="<?= (int) $booking['id'] ?>"><?php endif; ?>
            <?php if (isset($errors['form'])): ?>
            <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($errors['form']) ?></div></div>
            <?php endif; ?>

            <div class="form-group">
                <span class="form-label">About</span>
                <p class="mb-0">
                    <?php if ($provider): ?>
                        <strong><?= e($provider['display_name']) ?></strong><?= $booking ? ' — booking <strong>' . e($booking['booking_code']) . '</strong>' : '' ?>
                    <?php else: ?>
                        A general concern (not about a specific profile). To report a profile, use the <em>Report this profile</em> link on it.
                    <?php endif; ?>
                </p>
            </div>
            <div class="form-group">
                <label class="form-label" for="reason">What is the report about? <span class="req">*</span></label>
                <select class="form-select<?= invalid_class($errors, 'reason') ?>" id="reason" name="reason" required<?= field_aria($errors, 'reason') ?>>
                    <option value="">Choose…</option>
                    <?php foreach (SAFETY_REPORT_REASONS as $key => $label): ?>
                    <option value="<?= e($key) ?>"<?= $v['reason'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= field_error($errors, 'reason') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="details">What happened? <span class="req">*</span></label>
                <textarea class="form-control<?= invalid_class($errors, 'details') ?>" id="details" name="details" rows="7" maxlength="3000" required<?= field_aria($errors, 'details') ?>><?= e($v['details']) ?></textarea>
                <?= field_error($errors, 'details') ?>
                <div class="form-help">Please include dates, times and anything that will help us understand. 20–3000 characters.</div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit"><i class="fa-solid fa-flag" aria-hidden="true"></i> Send report</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
