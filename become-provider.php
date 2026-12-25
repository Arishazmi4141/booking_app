<?php
/**
 * Public provider application. Creates a provider with status "pending" (never visible until an admin verifies the
 * ID document, the 18+ age and the consent, then approves). Applicants must be adults (server-side DOB check).
 * Abuse protection: CSRF, honeypot field, per-session limit, one open application per email, global hourly cap.
 */
require_once __DIR__ . '/config/config.php';

const APPLICATIONS_PER_SESSION_HOUR = 3;
const APPLICATIONS_GLOBAL_HOUR      = 30;

$categories = $db->getAllData("SELECT id, name FROM categories WHERE status = 'active' ORDER BY sort_order, name") ?: [];
$categoryIds = array_map('intval', array_column($categories, 'id'));
$errors = [];
$minAge = minimum_age();

if (is_post()) {
    verify_csrf();

    // Honeypot: real people never see or fill this field. Pretend success so bots learn nothing.
    if (post('website') !== '') {
        $_SESSION['application_sent'] = true;
        redirect(url('become-provider.php'));
    }

    $recent = array_filter($_SESSION['application_times'] ?? [], fn($t) => $t > time() - 3600);
    $_SESSION['application_times'] = $recent;
    $globalCount = (int) $db->getProductCount("SELECT COUNT(*) FROM providers WHERE source = 'application' AND created_at > NOW() - INTERVAL 1 HOUR");
    if (count($recent) >= APPLICATIONS_PER_SESSION_HOUR || $globalCount >= APPLICATIONS_GLOBAL_HOUR) {
        $errors['form'] = 'Too many applications were sent recently. Please try again in an hour.';
    }

    $v = [
        'display_name'      => post('display_name'),
        'category_id'       => (int) post('category_id'),
        'date_of_birth'     => post('date_of_birth'),
        'email'             => strtolower(post('email')),
        'phone'             => post('phone'),
        'city'              => post('city'),
        'languages'         => post('languages'),
        'short_bio'         => post('short_bio'),
        'bio'               => post('bio'),
        'id_document_type'  => post('id_document_type'),
        'id_document_last4' => strtoupper(post('id_document_last4')),
    ];

    if (!$errors) {
        if ($v['display_name'] === '' || mb_strlen($v['display_name']) > 100) { $errors['display_name'] = 'Enter the name to show on your profile (up to 100 characters).'; }
        if (!in_array($v['category_id'], $categoryIds, true))                 { $errors['category_id'] = 'Choose a category.'; }
        if (!valid_date($v['date_of_birth'])) {
            $errors['date_of_birth'] = 'Enter your date of birth.';
        } elseif (!is_adult($v['date_of_birth'], $minAge)) {
            $errors['date_of_birth'] = "You must be $minAge or older to apply.";
        }
        if (!valid_email($v['email']) || mb_strlen($v['email']) > 150)       { $errors['email'] = 'Enter a valid email address.'; }
        if (!valid_phone($v['phone']))                                        { $errors['phone'] = 'Enter a valid phone number.'; }
        if ($v['city'] === '' || mb_strlen($v['city']) > 100)                 { $errors['city'] = 'Enter your city.'; }
        if (mb_strlen($v['languages']) > 255)                                 { $errors['languages'] = 'Too long (max 255 characters).'; }
        if ($v['short_bio'] === '' || mb_strlen($v['short_bio']) > 255)       { $errors['short_bio'] = 'Write a short description (up to 255 characters).'; }
        if (mb_strlen($v['bio']) > 5000)                                      { $errors['bio'] = 'Keep it under 5000 characters.'; }
        if (!array_key_exists($v['id_document_type'], PROVIDER_ID_TYPES))     { $errors['id_document_type'] = 'Choose the type of ID document.'; }
        if (!valid_id_last4($v['id_document_last4']))                         { $errors['id_document_last4'] = 'Enter exactly the last 4 letters/digits of the ID number.'; }
        if (empty($_FILES['photo']['name']))                                  { $errors['photo'] = 'Add a clear, recent photo of yourself.'; }
        if (empty($_FILES['id_document']['name']))                            { $errors['id_document'] = 'Upload a scan or photo of your ID document.'; }
        if (post('consent') !== '1')                                          { $errors['consent'] = 'You must confirm the declaration to apply.'; }
        if (post('terms') !== '1')                                            { $errors['terms'] = 'You must accept the Terms and the Code of Conduct.'; }

        if (!isset($errors['email']) && $db->getProductCount(
            "SELECT COUNT(*) FROM providers WHERE email = ? AND status IN ('pending','approved','suspended')", [$v['email']]) > 0) {
            $errors['email'] = 'There is already an application or profile with this email. Contact us if you need help.';
        }
    }

    // Files only after every other field is valid, so a failed form leaves nothing behind.
    $photo = null;
    $doc = null;
    if (!$errors) {
        $up = upload_image($_FILES['photo'], 'providers', 1200);
        $up['success'] ? $photo = $up['path'] : $errors['photo'] = $up['error'];
    }
    if (!$errors) {
        $up = upload_private_document($_FILES['id_document']);
        $up['success'] ? $doc = $up['path'] : $errors['id_document'] = $up['error'];
    }

    if (!$errors) {
        // insertData() returns false on an SQL error (already logged) → $newId 0.
        $newId = (int) $db->insertData(
            "INSERT INTO providers (category_id, display_name, slug, email, phone, date_of_birth, short_bio, bio, languages, city, photo,
                status, is_active, id_document_type, id_document_last4, id_document_file, consent_signed_at, source)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 0, ?, ?, ?, NOW(), 'application')",
            [$v['category_id'], $v['display_name'], unique_provider_slug($v['display_name']), $v['email'], $v['phone'], $v['date_of_birth'],
             $v['short_bio'], $v['bio'] ?: null, $v['languages'] ?: null, $v['city'], $photo,
             $v['id_document_type'], $v['id_document_last4'], $doc]
        );
        if ($newId > 0) {
            notify_admins('provider_application', 'New provider application', $v['display_name'] . ' (' . $v['city'] . ') applied and is waiting for verification.', 'provider-view.php?id=' . $newId);
            send_mail($v['email'], 'We received your application',
                "Hello {$v['display_name']},\n\nThank you for applying. Our team will verify your identity document, age and details. "
                . "Your profile stays private until it is approved. We will contact you at this email address.\n\n— " . setting('site_name', 'Booking App'));
            $_SESSION['application_times'][] = time();
            $_SESSION['application_sent'] = true;
            redirect(url('become-provider.php'));
        }
        $errors['form'] = 'Your application could not be saved. Please try again.';
    }
    // Something failed after the uploads: remove them.
    foreach ([$photo, $doc] as $file) {
        if ($file) {
            delete_upload($file);
        }
    }
}

$sent = !empty($_SESSION['application_sent']);
unset($_SESSION['application_sent']);
$maxDob = date('Y-m-d', strtotime("-$minAge years"));
$fv = fn($k) => $errors ? post($k) : '';

$pageTitle = 'Become a companion';
$pageDescription = 'Apply to join as a verified companion. Adults only — every profile is checked for identity, age and consent before it is published.';
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container container-narrow">
        <span class="eyebrow">Join as a companion</span>
        <h1>Become a companion</h1>
        <p>Apply in a few minutes. Every profile is verified by our team — identity, age (<?= (int) $minAge ?>+) and consent — before it is shown to anyone.</p>
    </div>
</section>

<section class="section-sm">
    <div class="container container-narrow">
        <?php if ($sent): ?>
        <div class="form-card text-center">
            <div class="empty-state">
                <div class="empty-icon"><i class="fa-solid fa-envelope-circle-check" aria-hidden="true"></i></div>
                <h3>Application received</h3>
                <p>Thank you. Our team will verify your ID document, age and details. Your profile stays private until it is approved — we will contact you by email.</p>
                <a class="btn btn-primary" href="<?= e(url('index.php')) ?>">Back to home</a>
            </div>
        </div>
        <?php else: ?>

        <?php if ($errors): ?>
        <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($errors['form'] ?? 'Please correct the highlighted fields. Files need to be chosen again.') ?></div></div>
        <?php endif; ?>

        <form class="form-card" method="post" action="<?= e(url('become-provider.php')) ?>" enctype="multipart/form-data" data-loading novalidate>
            <?= csrf_field() ?>
            <div class="hp-field" aria-hidden="true">
                <label for="website">Leave this field empty</label>
                <input id="website" name="website" type="text" tabindex="-1" autocomplete="off">
            </div>

            <h2 class="h4">About you</h2>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="display_name">Profile name <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'display_name') ?>" id="display_name" name="display_name" maxlength="100" value="<?= e($fv('display_name')) ?>" required<?= field_aria($errors, 'display_name') ?>>
                    <div class="form-help">Shown publicly. You may use a first name or a professional name.</div>
                    <?= field_error($errors, 'display_name') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="category_id">Category <span class="req">*</span></label>
                    <select class="form-select<?= invalid_class($errors, 'category_id') ?>" id="category_id" name="category_id" required<?= field_aria($errors, 'category_id') ?>>
                        <option value="">Choose…</option>
                        <?php foreach ($categories as $c): ?>
                        <option value="<?= (int) $c['id'] ?>" <?= (int) $fv('category_id') === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= field_error($errors, 'category_id') ?>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="date_of_birth">Date of birth <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'date_of_birth') ?>" id="date_of_birth" name="date_of_birth" type="date" max="<?= e($maxDob) ?>" value="<?= e($fv('date_of_birth')) ?>" required<?= field_aria($errors, 'date_of_birth') ?>>
                    <div class="form-help">Private. You must be <?= (int) $minAge ?> or older; it is checked against your ID.</div>
                    <?= field_error($errors, 'date_of_birth') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="city">City <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'city') ?>" id="city" name="city" maxlength="100" value="<?= e($fv('city')) ?>" required<?= field_aria($errors, 'city') ?>>
                    <?= field_error($errors, 'city') ?>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="email">Email <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'email') ?>" id="email" name="email" type="email" maxlength="150" autocomplete="email" value="<?= e($fv('email')) ?>" required<?= field_aria($errors, 'email') ?>>
                    <div class="form-help">Private — only used by our team.</div>
                    <?= field_error($errors, 'email') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="phone">Phone <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'phone') ?>" id="phone" name="phone" type="tel" maxlength="20" autocomplete="tel" value="<?= e($fv('phone')) ?>" required<?= field_aria($errors, 'phone') ?>>
                    <div class="form-help">Private — never shown on your profile.</div>
                    <?= field_error($errors, 'phone') ?>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="languages">Languages</label>
                <input class="form-control<?= invalid_class($errors, 'languages') ?>" id="languages" name="languages" maxlength="255" placeholder="English, Hindi" value="<?= e($fv('languages')) ?>"<?= field_aria($errors, 'languages') ?>>
                <?= field_error($errors, 'languages') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="short_bio">Short description <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'short_bio') ?>" id="short_bio" name="short_bio" maxlength="255" value="<?= e($fv('short_bio')) ?>" required<?= field_aria($errors, 'short_bio') ?>>
                <div class="form-help">One or two sentences. Keep it friendly and non-explicit.</div>
                <?= field_error($errors, 'short_bio') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="bio">About you</label>
                <textarea class="form-control<?= invalid_class($errors, 'bio') ?>" id="bio" name="bio" rows="5" maxlength="5000"<?= field_aria($errors, 'bio') ?>><?= e($fv('bio')) ?></textarea>
                <?= field_error($errors, 'bio') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="photo">Profile photo <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'photo') ?>" id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" required<?= field_aria($errors, 'photo') ?>>
                <div class="form-help">A clear, recent, non-explicit photo of yourself. JPG, PNG or WEBP up to 3 MB.</div>
                <?= field_error($errors, 'photo') ?>
            </div>

            <hr>
            <h2 class="h4">Identity verification</h2>
            <p class="text-sm text-muted">Your ID is stored privately, is never shown on the website and is only seen by our verification team. We keep only the last 4 characters of the ID number.</p>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="id_document_type">ID document <span class="req">*</span></label>
                    <select class="form-select<?= invalid_class($errors, 'id_document_type') ?>" id="id_document_type" name="id_document_type" required<?= field_aria($errors, 'id_document_type') ?>>
                        <option value="">Choose…</option>
                        <?php foreach (PROVIDER_ID_TYPES as $k => $label): ?>
                        <option value="<?= e($k) ?>" <?= $fv('id_document_type') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= field_error($errors, 'id_document_type') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="id_document_last4">Last 4 characters of the ID number <span class="req">*</span></label>
                    <input class="form-control<?= invalid_class($errors, 'id_document_last4') ?>" id="id_document_last4" name="id_document_last4" maxlength="4" autocomplete="off" value="<?= e($fv('id_document_last4')) ?>" required<?= field_aria($errors, 'id_document_last4') ?>>
                    <?= field_error($errors, 'id_document_last4') ?>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="id_document">Scan or photo of the ID <span class="req">*</span></label>
                <input class="form-control<?= invalid_class($errors, 'id_document') ?>" id="id_document" name="id_document" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" required<?= field_aria($errors, 'id_document') ?>>
                <div class="form-help">JPG, PNG, WEBP or PDF up to 5 MB. Your name, photo and date of birth must be readable.</div>
                <?= field_error($errors, 'id_document') ?>
            </div>

            <hr>
            <h2 class="h4">Declaration</h2>
            <div class="form-group">
                <label class="check"><input type="checkbox" name="consent" value="1" <?= post('consent') === '1' ? 'checked' : '' ?> required<?= field_aria($errors, 'consent') ?>>
                    <span>I confirm that I am <?= (int) $minAge ?> or older, that I am applying of my own free will, that nobody is forcing or pressuring me or taking my earnings, and that I will only offer lawful, consensual companionship services.</span></label>
                <?= field_error($errors, 'consent') ?>
            </div>
            <div class="form-group">
                <label class="check"><input type="checkbox" name="terms" value="1" <?= post('terms') === '1' ? 'checked' : '' ?> required<?= field_aria($errors, 'terms') ?>>
                    <span>I accept the <a href="<?= e(url('page.php?slug=terms')) ?>" target="_blank" rel="noopener">Terms</a>, the <a href="<?= e(url('page.php?slug=safety')) ?>" target="_blank" rel="noopener">Safety &amp; Code of Conduct</a> and the <a href="<?= e(url('page.php?slug=privacy')) ?>" target="_blank" rel="noopener">Privacy policy</a>.</span></label>
                <?= field_error($errors, 'terms') ?>
            </div>
            <div class="alert alert-info"><i class="fa-solid fa-shield-heart" aria-hidden="true"></i><div class="alert-body">If someone is forcing you to work or you are in danger, please contact the local police (112 in India). You can also <a href="<?= e(url('contact.php')) ?>">contact us</a> confidentially.</div></div>

            <div class="form-actions">
                <button class="btn btn-primary btn-lg" type="submit"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send application</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
