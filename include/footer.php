<?php
/**
 * Customer site footer. Closes <main>, prints the footer, loads scripts.
 * Uses $extraJs (array of script paths) if the page set it.
 */
$siteName = setting('site_name', 'Booking App');
$siteEmail = setting('site_email', '');
$sitePhone = setting('site_phone', '');
$siteAddress = setting('site_address', '');
?>
</main>

<footer class="site-footer">
    <div class="container footer-top">
        <div class="footer-brand">
            <a class="brand" href="<?= e(url('index.php')) ?>">
                <?= brand_mark_html() ?>
                <span><?= e($siteName) ?></span>
            </a>
            <p><?= e(setting('site_tagline', '')) ?>. Every companion is identity-verified and 18+.</p>
            <span class="age-notice"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Adults only · 18+ · Lawful services</span>
        </div>

        <div>
            <h2 class="footer-title">Browse</h2>
            <ul class="footer-links">
                <?php foreach (active_categories() as $cat): ?>
                    <li><a href="<?= e(url('providers.php?category=' . urlencode($cat['slug']))) ?>"><?= e($cat['name']) ?> companions</a></li>
                <?php endforeach; ?>
                <li><a href="<?= e(url('become-provider.php')) ?>">Become a companion</a></li>
            </ul>
        </div>

        <div>
            <h2 class="footer-title">Company</h2>
            <ul class="footer-links">
                <?php foreach (footer_pages() as $p): ?>
                    <li><a href="<?= e(url('page.php?slug=' . urlencode($p['slug']))) ?>"><?= e($p['title']) ?></a></li>
                <?php endforeach; ?>
                <li><a href="<?= e(url('contact.php')) ?>">Contact us</a></li>
            </ul>
        </div>

        <div>
            <h2 class="footer-title">Get in touch</h2>
            <ul class="footer-links">
                <?php if ($siteEmail): ?>
                    <li><i class="fa-regular fa-envelope" aria-hidden="true"></i> <a href="mailto:<?= e($siteEmail) ?>"><?= e($siteEmail) ?></a></li>
                <?php endif; ?>
                <?php if ($sitePhone): ?>
                    <li><i class="fa-solid fa-phone" aria-hidden="true"></i> <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $sitePhone)) ?>"><?= e($sitePhone) ?></a></li>
                <?php endif; ?>
                <?php if ($siteAddress): ?>
                    <li><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= e($siteAddress) ?></li>
                <?php endif; ?>
                <li><i class="fa-solid fa-flag" aria-hidden="true"></i> <a href="<?= e(url('report.php')) ?>">Report a safety concern</a></li>
            </ul>
        </div>
    </div>
    <div class="container footer-bottom">
        <span>&copy; <?= date('Y') ?> <?= e($siteName) ?>. All rights reserved.</span>
        <span>Only lawful, consensual companionship services between adults. We verify every companion's identity and age.</span>
    </div>
</footer>

<div class="toast-region" role="status" aria-live="polite"></div>
<script src="<?= e(asset('libs/sweetalert2/sweetalert2.min.js')) ?>"></script>
<script src="<?= e(asset('js/main.js')) ?>"></script>
<?php foreach (($extraJs ?? []) as $js): ?>
<script src="<?= e(asset($js)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
