<?php
/** Step 1 of booking: choose a category (Male / Female / Transgender) → providers.php?category=slug. */
require_once __DIR__ . '/config/config.php';

$categories = active_categories();
$counts = category_provider_counts();

$pageTitle = 'Choose a category';
$pageDescription = 'Choose the kind of companion you would like to meet. Every profile is ID-verified and 18+.';
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container text-center">
        <span class="eyebrow">Step 1 of 2 — Category</span>
        <h1>Who would you like to meet?</h1>
        <p>Choose a category to see verified companions. You can filter by service, price and date on the next page.</p>
    </div>
</section>

<section class="section pt-0">
    <div class="container">
        <?php if ($categories): ?>
        <div class="category-grid">
            <?php foreach ($categories as $cat): $n = $counts[(int) $cat['id']] ?? 0; ?>
            <a class="category-card" href="<?= e(url('providers.php?category=' . urlencode($cat['slug']))) ?>">
                <span class="category-icon"><i class="fa-solid <?= e(category_icon($cat['slug'])) ?>" aria-hidden="true"></i></span>
                <span>
                    <h2 class="h3"><?= e($cat['name']) ?></h2>
                    <?php if ($cat['description']): ?><p><?= e($cat['description']) ?></p><?php endif; ?>
                    <span class="count"><?= $n ? e(provider_count_text($n)) : 'Coming soon' ?></span>
                </span>
            </a>
            <?php endforeach; ?>
        </div>
        <div class="text-center mt-6">
            <a class="btn btn-ghost" href="<?= e(url('providers.php')) ?>">Or browse all companions <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
        </div>
        <?php else: ?>
        <div class="empty-state"><h3>No categories yet</h3><p>Please check back soon.</p></div>
        <?php endif; ?>
        <p class="text-center text-sm text-muted mt-6">
            <i class="fa-solid fa-shield-halved" aria-hidden="true"></i>
            Adults only. Every companion is identity-verified, at least <?= minimum_age() ?> years old and has confirmed their consent.
        </p>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
