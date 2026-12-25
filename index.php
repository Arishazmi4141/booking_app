<?php
/** Home page: hero, categories, featured verified profiles, how it works, safety promise, FAQ teaser, sign-up CTA. */
require_once __DIR__ . '/config/config.php';

$categories = active_categories();
$counts = category_provider_counts();
$totalVisible = array_sum($counts);
$cities = (int) $db->getValue("SELECT COUNT(DISTINCT p.city) FROM providers p WHERE p.city IS NOT NULL AND p.city <> '' AND " . visible_providers_sql('p'));

$featured = [];
if (setting('home_show_featured', '1') === '1') {
    $limit = max(1, min(24, (int) setting('home_featured_limit', '8')));
    $featured = add_provider_card_data(search_providers(['featured' => true, 'limit' => $limit, 'sort' => 'recommended'])['rows']);
}

$faqPage = find_page('faq');
$faqs = $faqPage ? faq_items($faqPage['content'], 4) : [];

// Hero title from Settings; the part after the last comma is shown in italic gold ("…, on your terms").
$heroTitle = (string) setting('hero_title', 'Meet verified companions');
$comma = mb_strrpos($heroTitle, ',');
$heroMain = $comma === false ? $heroTitle : mb_substr($heroTitle, 0, $comma + 1);
$heroEm = $comma === false ? '' : trim(mb_substr($heroTitle, $comma + 1));

$pageTitle = '';
include __DIR__ . '/include/header.php';
?>
<section class="hero">
    <div class="container hero-inner">
        <div>
            <span class="eyebrow text-accent">Verified · 18+ · Private</span>
            <h1><?= e($heroMain) ?><?php if ($heroEm !== ''): ?> <em><?= e($heroEm) ?></em><?php endif; ?></h1>
            <p><?= e(setting('hero_subtitle', '')) ?></p>
            <div class="hero-actions">
                <a class="btn btn-gold btn-lg" href="<?= e(url('book.php')) ?>">Book now</a>
                <a class="btn btn-light btn-lg" href="#how-it-works"><i class="fa-regular fa-circle-play" aria-hidden="true"></i> How it works</a>
            </div>
            <div class="hero-trust">
                <span><i class="fa-solid fa-id-card" aria-hidden="true"></i> ID-verified profiles</span>
                <span><i class="fa-solid fa-user-shield" aria-hidden="true"></i> Adults only</span>
                <span><i class="fa-solid fa-lock" aria-hidden="true"></i> Private &amp; secure</span>
            </div>
        </div>
        <div class="hero-card">
            <h2 class="hero-card-title">Our verification promise</h2>
            <ul class="summary-list p-0">
                <?php if ($totalVisible > 0): ?>
                <li><span>Verified companions</span><span><?= (int) $totalVisible ?></span></li>
                <?php if ($cities > 0): ?><li><span>Cities</span><span><?= (int) $cities ?></span></li><?php endif; ?>
                <?php endif; ?>
                <li><span>Identity checked</span><span>Every profile</span></li>
                <li><span>Minimum age</span><span><?= minimum_age() ?>+</span></li>
                <li><span>Consent recorded</span><span>Before approval</span></li>
                <li><span>Double bookings</span><span>Impossible</span></li>
            </ul>
        </div>
    </div>
</section>

<section class="section" id="categories">
    <div class="container">
        <div class="section-head">
            <span class="eyebrow">Choose a category</span>
            <h2>Who would you like to meet?</h2>
            <p>Every companion is identity-verified and at least <?= minimum_age() ?> years old.</p>
        </div>
        <div class="category-grid">
            <?php foreach ($categories as $cat): $n = $counts[(int) $cat['id']] ?? 0; ?>
            <a class="category-card" href="<?= e(url('providers.php?category=' . urlencode($cat['slug']))) ?>">
                <span class="category-icon"><i class="fa-solid <?= e(category_icon($cat['slug'])) ?>" aria-hidden="true"></i></span>
                <span>
                    <h3><?= e($cat['name']) ?></h3>
                    <?php if ($cat['description']): ?><p><?= e($cat['description']) ?></p><?php endif; ?>
                    <span class="count"><?= $n ? e(provider_count_text($n)) : 'Coming soon' ?></span>
                </span>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<?php if ($featured): ?>
<section class="section section-alt">
    <div class="container">
        <div class="section-head">
            <span class="eyebrow">Featured</span>
            <h2>Verified companions</h2>
            <p>Hand-picked profiles — every one ID-checked by our team.</p>
        </div>
        <div class="provider-grid">
            <?php foreach ($featured as $p): ?><?= provider_card_html($p) ?><?php endforeach; ?>
        </div>
        <div class="text-center mt-6"><a class="btn btn-outline" href="<?= e(url('providers.php')) ?>">See all companions</a></div>
    </div>
</section>
<?php endif; ?>

<section class="section<?= $featured ? '' : ' section-alt' ?>" id="how-it-works">
    <div class="container">
        <div class="section-head"><span class="eyebrow">How it works</span><h2>Book in four simple steps</h2></div>
        <div class="steps">
            <div class="step"><h3>Choose a category</h3><p>Male, female or transgender companions.</p></div>
            <div class="step"><h3>Pick a verified profile</h3><p>Every profile is ID-checked and <?= minimum_age() ?>+.</p></div>
            <div class="step"><h3>Select date, time &amp; place</h3><p>Only free time slots can be chosen — at your address or one of our locations.</p></div>
            <div class="step"><h3>Confirm &amp; relax</h3><p>You get a booking code straight away and can follow its status in your account.</p></div>
        </div>
    </div>
</section>

<section class="section<?= $featured ? ' section-alt' : '' ?>">
    <div class="container">
        <div class="section-head">
            <span class="eyebrow">Safety first</span>
            <h2>Verified, lawful and private</h2>
            <p>Our platform is only for lawful, consensual companionship between adults.</p>
        </div>
        <div class="grid grid-4">
            <div class="feature"><div class="feature-icon"><i class="fa-solid fa-id-card" aria-hidden="true"></i></div><h3>Identity checked</h3><p>Our team checks a government ID before any profile goes live.</p></div>
            <div class="feature"><div class="feature-icon"><i class="fa-solid fa-user-shield" aria-hidden="true"></i></div><h3>Adults only</h3><p>Customers and companions must be <?= minimum_age() ?> or older — checked again on every booking.</p></div>
            <div class="feature"><div class="feature-icon"><i class="fa-solid fa-handshake" aria-hidden="true"></i></div><h3>Consent recorded</h3><p>Every companion confirms they offer their services freely and lawfully.</p></div>
            <div class="feature"><div class="feature-icon"><i class="fa-solid fa-flag" aria-hidden="true"></i></div><h3>Report concerns</h3><p>Something wrong? Report it and our team reviews it quickly.</p></div>
        </div>
        <div class="text-center mt-5"><a class="btn btn-ghost btn-wrap" href="<?= e(url('page.php?slug=safety')) ?>">Our safety standards &amp; code of conduct</a></div>
    </div>
</section>

<?php if ($faqs): ?>
<section class="section">
    <div class="container container-narrow">
        <div class="section-head"><span class="eyebrow">FAQ</span><h2>Good to know</h2></div>
        <div class="faq-list">
            <?php foreach ($faqs as $faq): ?>
            <details class="faq-item">
                <summary><?= e($faq['q']) ?></summary>
                <p><?= e($faq['a']) ?></p>
            </details>
            <?php endforeach; ?>
        </div>
        <div class="text-center mt-5"><a class="btn btn-outline" href="<?= e(url('page.php?slug=faq')) ?>">All questions</a></div>
    </div>
</section>
<?php endif; ?>

<section class="section pt-0">
    <div class="container">
        <div class="cta-band">
            <?php if (current_customer()): ?>
            <h2>Ready to meet someone new?</h2>
            <p>Browse verified companions and book a time that suits you.</p>
            <a class="btn btn-gold btn-lg" href="<?= e(url('book.php')) ?>">Start booking</a>
            <?php else: ?>
            <h2>Create your free account</h2>
            <p>Sign up in a minute to book verified companions and manage your bookings. Adults (<?= minimum_age() ?>+) only.</p>
            <div class="cluster justify-center">
                <a class="btn btn-gold btn-lg" href="<?= e(url('register.php')) ?>">Create account</a>
                <a class="btn btn-light btn-lg" href="<?= e(url('login.php')) ?>">Log in</a>
            </div>
            <?php endif; ?>
        </div>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
