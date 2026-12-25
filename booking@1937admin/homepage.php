<?php
/**
 * Homepage content (permission "content"): hero title + subtitle and the "featured companions" section
 * (settings group 'homepage', read by index.php). Which providers are featured is chosen on each provider's page
 * (Providers → Feature on homepage); this page lists them. The FAQ teaser comes from the "faq" CMS page.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('content');

$errors = [];
$v = [
    'hero_title'          => (string) setting('hero_title', ''),
    'hero_subtitle'       => (string) setting('hero_subtitle', ''),
    'home_show_featured'  => (string) setting('home_show_featured', '1'),
    'home_featured_limit' => (string) setting('home_featured_limit', '8'),
];

if (is_post()) {
    verify_csrf();
    $v = [
        'hero_title'          => preg_replace('/\s+/u', ' ', post('hero_title')),
        'hero_subtitle'       => preg_replace('/\s+/u', ' ', post('hero_subtitle')),
        'home_show_featured'  => post('home_show_featured') === '1' ? '1' : '0',
        'home_featured_limit' => post('home_featured_limit'),
    ];
    if ($v['hero_title'] === '' || mb_strlen($v['hero_title']) > 120) {
        $errors['hero_title'] = 'Enter a title of at most 120 characters.';
    }
    if (mb_strlen($v['hero_subtitle']) > 300) {
        $errors['hero_subtitle'] = 'At most 300 characters.';
    }
    if (!preg_match('/^\d{1,2}$/', $v['home_featured_limit']) || (int) $v['home_featured_limit'] < 1 || (int) $v['home_featured_limit'] > 24) {
        $errors['home_featured_limit'] = 'Enter a number from 1 to 24.';
    }
    if (!$errors) {
        if (save_settings($v, 'homepage')) {
            log_activity('settings.update', 'settings', null, 'homepage');
            flash('success', 'Homepage saved.');
            redirect(admin_url('homepage.php'));
        }
        $errors['form'] = 'The homepage could not be saved. Please try again.';
    }
}

$featured = $db->getAllData(
    'SELECT p.id, p.display_name, p.city, c.name AS category, (' . visible_providers_sql('p') . ') AS visible
       FROM providers p JOIN categories c ON c.id = p.category_id
      WHERE p.is_featured = 1 ORDER BY visible DESC, p.display_name') ?: [];
$featuredLive = count(array_filter($featured, fn($p) => (int) $p['visible']));
$faqPageId = $db->getValue("SELECT id FROM pages WHERE slug = 'faq'");

$pageTitle = 'Homepage';
$breadcrumbs = ['Website' => null, 'Homepage' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Homepage</h1>
        <p>The texts at the top of the home page and the featured companions section.</p>
    </div>
    <div class="actions"><a class="btn" href="<?= e(url('')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> View home page</a></div>
</div>

<?php if (isset($errors['form'])): ?><div class="alert alert-error"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($errors['form']) ?></div></div><?php endif; ?>

<div class="detail-grid">
    <form class="card" method="post" data-loading novalidate>
        <?= csrf_field() ?>
        <div class="card-header"><h2>Hero</h2></div>
        <div class="card-body">
            <div class="form-group">
                <label class="form-label" for="hero_title">Title</label>
                <input class="form-control<?= invalid_class($errors, 'hero_title') ?>" id="hero_title" name="hero_title" maxlength="120" required value="<?= e($v['hero_title']) ?>"<?= field_aria($errors, 'hero_title') ?>>
                <p class="form-help">The words after the last comma are shown in gold italics — e.g. “Meet verified companions, <em>on your terms</em>”.</p>
                <?= field_error($errors, 'hero_title') ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="hero_subtitle">Subtitle</label>
                <textarea class="form-control<?= invalid_class($errors, 'hero_subtitle') ?>" id="hero_subtitle" name="hero_subtitle" rows="3" maxlength="300"<?= field_aria($errors, 'hero_subtitle') ?>><?= e($v['hero_subtitle']) ?></textarea>
                <?= field_error($errors, 'hero_subtitle') ?>
            </div>
            <h3 class="h-sub mt-5">Featured companions</h3>
            <label class="check mb-3"><input type="checkbox" name="home_show_featured" value="1" <?= $v['home_show_featured'] === '1' ? 'checked' : '' ?>> <span>Show the featured section on the home page</span></label>
            <div class="form-group">
                <label class="form-label" for="home_featured_limit">How many to show (1–24)</label>
                <input class="form-control<?= invalid_class($errors, 'home_featured_limit') ?>" type="number" id="home_featured_limit" name="home_featured_limit" min="1" max="24" required value="<?= e($v['home_featured_limit']) ?>"<?= field_aria($errors, 'home_featured_limit') ?>>
                <?= field_error($errors, 'home_featured_limit') ?>
            </div>
            <button class="btn btn-primary" type="submit">Save homepage</button>
        </div>
    </form>

    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Featured now</h2><span class="text-sm text-muted"><?= (int) $featuredLive ?> live</span></div>
            <?php if ($featured): ?>
            <ul class="list-plain">
                <?php foreach ($featured as $p): ?>
                <li class="list-row">
                    <span class="grow"><strong><?php if (admin_can('providers')): ?><a href="<?= e(admin_url('provider-view.php?id=' . (int) $p['id'])) ?>"><?= e($p['display_name']) ?></a><?php else: ?><?= e($p['display_name']) ?><?php endif; ?></strong>
                        <small><?= e($p['category']) ?><?= $p['city'] ? ' · ' . e($p['city']) : '' ?></small></span>
                    <?= (int) $p['visible'] ? '<span class="badge badge-dot status-approved">Live</span>' : '<span class="badge badge-dot status-inactive" title="Not shown: not approved, inactive or not verified">Hidden</span>' ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php else: ?>
            <p class="card-body text-sm text-muted mb-0">No provider is featured yet.</p>
            <?php endif; ?>
            <p class="card-body text-sm text-muted mb-0 pt-0">Feature or un-feature a provider on their page under Providers. Only live (approved, active, verified) providers appear on the website<?= $featuredLive > (int) $v['home_featured_limit'] ? '; ' . (int) $v['home_featured_limit'] . ' of them are shown at a time' : '' ?>.</p>
        </div>
        <div class="card">
            <div class="card-header"><h2>FAQ teaser</h2></div>
            <p class="card-body text-sm mb-0">The home page shows the first four questions of the FAQ page.
                <?php if ($faqPageId): ?><a href="<?= e(admin_url('page-edit.php?id=' . (int) $faqPageId)) ?>">Edit the FAQ</a><?php endif; ?></p>
        </div>
    </div>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
