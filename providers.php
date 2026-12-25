<?php
/**
 * Provider listing: visible providers only (visible_providers_sql), optional category, filters (search, service,
 * price range, available on date, sort) and pagination. The first page is rendered here, so the page also works
 * without JavaScript (the filter form is a normal GET form); js/providers.js then filters via ajax/get-providers.php.
 */
require_once __DIR__ . '/config/config.php';

$f = provider_filters($_GET);
$result = search_providers($f);
$range = booking_date_range();

$currentCategory = null;
foreach (active_categories() as $c) {
    if ($c['slug'] === $f['category']) {
        $currentCategory = $c;
    }
}

$pageTitle = $currentCategory ? $currentCategory['name'] . ' companions' : 'All companions';
$pageDescription = $currentCategory && $currentCategory['description'] ? $currentCategory['description'] : 'Browse verified companions. Every profile is ID-checked and 18+.';
$extraJs = ['js/providers.js'];
// Filtered result pages add nothing for search engines.
$noIndex = count(provider_filter_query($f)) > ($f['category'] ? 1 : 0) || $f['page'] > 1;
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container">
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="<?= e(url('book.php')) ?>">Categories</a>
            <span aria-hidden="true">/</span>
            <span aria-current="page"><?= e($currentCategory['name'] ?? 'All') ?></span>
        </nav>
        <h1><?= e($pageTitle) ?></h1>
        <p><?= e($pageDescription) ?></p>
    </div>
</section>

<section class="section pt-0">
    <div class="container">
        <nav class="tabs" aria-label="Categories">
            <a class="tab<?= $f['category'] === '' ? ' is-active' : '' ?>" href="<?= e(url('providers.php')) ?>"<?= $f['category'] === '' ? ' aria-current="page"' : '' ?>>All</a>
            <?php foreach (active_categories() as $c): ?>
            <a class="tab<?= $f['category'] === $c['slug'] ? ' is-active' : '' ?>" href="<?= e(url('providers.php?category=' . urlencode($c['slug']))) ?>"<?= $f['category'] === $c['slug'] ? ' aria-current="page"' : '' ?>>
                <i class="fa-solid <?= e(category_icon($c['slug'])) ?>" aria-hidden="true"></i> <?= e($c['name']) ?>
            </a>
            <?php endforeach; ?>
        </nav>

        <form class="filter-bar card" method="get" action="<?= e(url('providers.php')) ?>" data-provider-filters data-endpoint="<?= e(url('ajax/get-providers.php')) ?>" role="search" aria-label="Filter companions">
            <?php if ($f['category'] !== ''): ?><input type="hidden" name="category" value="<?= e($f['category']) ?>"><?php endif; ?>
            <div class="form-group">
                <label class="form-label" for="f-q">Name or city</label>
                <input class="form-control" id="f-q" name="q" type="search" maxlength="60" value="<?= e($f['q']) ?>" placeholder="e.g. Mumbai">
            </div>
            <div class="form-group">
                <label class="form-label" for="f-service">Service</label>
                <select class="form-select" id="f-service" name="service">
                    <option value="">Any service</option>
                    <?php foreach (active_services() as $s): ?>
                    <option value="<?= (int) $s['id'] ?>"<?= $f['service'] === (int) $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <span class="form-label" id="f-price-label">Price (<?= e(setting('currency_symbol', '₹')) ?>)</span>
                <div class="price-range" role="group" aria-labelledby="f-price-label">
                    <input class="form-control" name="min" type="number" min="0" step="any" inputmode="decimal" value="<?= e($f['min']) ?>" placeholder="Min" aria-label="Minimum price">
                    <span aria-hidden="true">–</span>
                    <input class="form-control" name="max" type="number" min="0" step="any" inputmode="decimal" value="<?= e($f['max']) ?>" placeholder="Max" aria-label="Maximum price">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="f-date">Available on</label>
                <input class="form-control" id="f-date" name="date" type="date" min="<?= e($range['from']) ?>" max="<?= e($range['to']) ?>" value="<?= e($f['date']) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="f-sort">Sort by</label>
                <select class="form-select" id="f-sort" name="sort">
                    <?php foreach (PROVIDER_SORTS as $key => $label): ?>
                    <option value="<?= e($key) ?>"<?= $f['sort'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-actions">
                <button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Search</button>
                <a class="btn btn-ghost" href="<?= e(url('providers.php' . ($f['category'] ? '?category=' . urlencode($f['category']) : ''))) ?>" data-filter-reset>Reset</a>
            </div>
        </form>

        <p class="results-summary" id="provider-summary" aria-live="polite">
            <?= e(provider_count_text($result['pager']['total'])) ?><?= $f['date'] ? ' free on ' . e(format_date($f['date'], 'D j M')) : '' ?>
        </p>
        <div id="provider-results">
            <?= provider_results_html($result, $f) ?>
        </div>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
