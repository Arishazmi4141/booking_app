<?php
/**
 * Contact form → contact_messages + admin notification (read in admin Messages, Phase 11).
 * Spam protection: CSRF, honeypot field, max 3 messages per session per hour, 5 per IP per hour, 100 per hour site-wide.
 */
require_once __DIR__ . '/config/config.php';

const CONTACT_PER_SESSION_HOUR = 3;
const CONTACT_PER_IP_HOUR      = 5;
const CONTACT_GLOBAL_HOUR      = 100;

$me = current_customer();
$errors = [];
$v = ['name' => $me['name'] ?? '', 'email' => $me['email'] ?? '', 'phone' => '', 'subject' => '', 'message' => ''];

if (is_post()) {
    verify_csrf();

    // Honeypot: pretend success so bots learn nothing.
    if (post('website') !== '') {
        flash('success', 'Thank you — your message has been sent. We will reply by email.');
        redirect('contact.php');
    }

    foreach (array_keys($v) as $k) {
        $v[$k] = post($k);
    }
    $v['email'] = mb_strtolower($v['email']);

    $recent = array_filter($_SESSION['contact_times'] ?? [], fn($t) => $t > time() - 3600);
    $_SESSION['contact_times'] = $recent;
    $ipCount = (int) $db->getValue('SELECT COUNT(*) FROM contact_messages WHERE ip = ? AND created_at > NOW() - INTERVAL 1 HOUR', [client_ip()]);
    $allCount = (int) $db->getValue('SELECT COUNT(*) FROM contact_messages WHERE created_at > NOW() - INTERVAL 1 HOUR');
    if (count($recent) >= CONTACT_PER_SESSION_HOUR || $ipCount >= CONTACT_PER_IP_HOUR || $allCount >= CONTACT_GLOBAL_HOUR) {
        $errors['form'] = 'Too many messages were sent recently. Please try again in an hour, or email us directly.';
    }

    if (mb_strlen($v['name']) < 2 || mb_strlen($v['name']) > 120) {
        $errors['name'] = 'Please enter your name (2–120 characters).';
    }
    if (!valid_email($v['email']) || mb_strlen($v['email']) > 150) {
        $errors['email'] = 'Please enter a valid email address.';
    }
    if ($v['phone'] !== '' && !valid_phone($v['phone'])) {
        $errors['phone'] = 'Please enter a valid phone number, or leave it empty.';
    }
    if (mb_strlen($v['subject']) > 150) {
        $errors['subject'] = 'The subject can be at most 150 characters.';
    }
    if (mb_strlen($v['message']) < 10 || mb_strlen($v['message']) > 5000) {
        $errors['message'] = 'Please write a message of 10–5000 characters.';
    }

    if (!$errors) {
        $id = $db->insertData(
            'INSERT INTO contact_messages (name, email, phone, subject, message, ip) VALUES (?, ?, ?, ?, ?, ?)',
            [$v['name'], $v['email'], $v['phone'] ?: null, $v['subject'] ?: null, $v['message'], client_ip()]
        );
        if ($id) {
            $_SESSION['contact_times'][] = time();
            notify_admins('contact_message', 'New contact message', 'From ' . $v['name'] . ($v['subject'] ? ': ' . $v['subject'] : ''), 'messages.php?id=' . (int) $id);
            flash('success', 'Thank you — your message has been sent. We will reply by email.');
            redirect('contact.php');
        }
        $errors['form'] = 'Sorry, your message could not be sent. Please try again.';
    }
}

$siteEmail = setting('site_email', '');
$sitePhone = setting('site_phone', '');
$siteAddress = setting('site_address', '');

$pageTitle = 'Contact us';
$pageDescription = 'Questions about bookings or your account? Send us a message.';
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container">
        <h1>Contact us</h1>
        <p>Questions about a booking, your account or becoming a companion? We usually reply within one working day.</p>
    </div>
</section>

<section class="section pt-0">
    <div class="container layout-sidebar">
        <form class="form-card" method="post" action="<?= e(url('contact.php')) ?>" data-loading novalidate>
            <?= csrf_field() ?>
            <div class="hp-field" aria-hidden="true">
                <label for="website">Leave this field empty</label>
                <input id="website" name="website" type="text" tabindex="-1" autocomplete="off">
            </div>
            <?php if (isset($errors['form'])): ?>
            <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($errors['form']) ?></div></div>
            <?php endif; ?>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="name">Your name <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'name') ?>" id="name" name="name" type="text" maxlength="120" required autocomplete="name" value="<?= e($v['name']) ?>"<?= field_aria($errors, 'name') ?>>
                    <?= field_error($errors, 'name') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="email">Email <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'email') ?>" id="email" name="email" type="email" maxlength="150" required autocomplete="email" value="<?= e($v['email']) ?>"<?= field_aria($errors, 'email') ?>>
                    <?= field_error($errors, 'email') ?>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="phone">Phone <span class="text-muted text-xs">(optional)</span></label>
                    <input class="form-control<?= invalid_class($errors, 'phone') ?>" id="phone" name="phone" type="tel" maxlength="20" autocomplete="tel" value="<?= e($v['phone']) ?>"<?= field_aria($errors, 'phone') ?>>
                    <?= field_error($errors, 'phone') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="subject">Subject <span class="text-muted text-xs">(optional)</span></label>
                    <input class="form-control<?= invalid_class($errors, 'subject') ?>" id="subject" name="subject" type="text" maxlength="150" value="<?= e($v['subject']) ?>"<?= field_aria($errors, 'subject') ?>>
                    <?= field_error($errors, 'subject') ?>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="message">Message <span class="req">*</span></label>
                <textarea class="form-control<?= invalid_class($errors, 'message') ?>" id="message" name="message" rows="6" maxlength="5000" required<?= field_aria($errors, 'message') ?>><?= e($v['message']) ?></textarea>
                <?= field_error($errors, 'message') ?>
                <div class="form-help">Please don&rsquo;t include passwords or ID numbers.</div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit"><i class="fa-regular fa-paper-plane" aria-hidden="true"></i> Send message</button>
            </div>
        </form>

        <aside class="stack">
            <div class="card card-body">
                <h2 class="h4">Other ways to reach us</h2>
                <ul class="footer-links contact-list">
                    <?php if ($siteEmail): ?><li><i class="fa-regular fa-envelope" aria-hidden="true"></i> <a href="mailto:<?= e($siteEmail) ?>"><?= e($siteEmail) ?></a></li><?php endif; ?>
                    <?php if ($sitePhone): ?><li><i class="fa-solid fa-phone" aria-hidden="true"></i> <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $sitePhone)) ?>"><?= e($sitePhone) ?></a></li><?php endif; ?>
                    <?php if ($siteAddress): ?><li><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= e($siteAddress) ?></li><?php endif; ?>
                    <li><i class="fa-regular fa-circle-question" aria-hidden="true"></i> <a href="<?= e(url('page.php?slug=faq')) ?>">Frequently asked questions</a></li>
                </ul>
            </div>
            <div class="card card-body">
                <h2 class="h4"><i class="fa-solid fa-flag text-danger" aria-hidden="true"></i> Safety concern?</h2>
                <p class="text-sm text-muted">To report a profile, a booking or anything that worries you, use the safety report form — it goes straight to our safety team.</p>
                <a class="btn btn-outline btn-sm" href="<?= e(url('report.php')) ?>">Report a concern</a>
                <p class="text-xs text-muted mt-3 mb-0">If someone is in immediate danger, call <strong>112</strong>.</p>
            </div>
        </aside>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
