<?php
/** CMS pages by slug (about, terms, privacy, safety, faq …). Only published pages; HTML passes clean_html() on output. */
require_once __DIR__ . '/config/config.php';

$page = find_page(get('slug'));
if (!$page) {
    not_found();
}

$pageTitle = $page['title'];
$pageDescription = $page['meta_description'] ?: $page['title'];
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container container-narrow">
        <h1><?= e($page['title']) ?></h1>
        <p class="text-sm">Last updated <?= e(format_date($page['updated_at'])) ?></p>
    </div>
</section>
<section class="section pt-0">
    <div class="container container-narrow">
        <article class="card card-body cms-content prose">
            <?= clean_html($page['content']) ?>
        </article>
        <?php if ($page['slug'] === 'safety'): ?>
        <div class="alert alert-warning mt-5" role="note">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
            <div class="alert-body">
                <strong>Want to report something?</strong>
                Use our <a href="<?= e(url('report.php')) ?>">safety report form</a>. If someone is in immediate danger, call the emergency number <strong>112</strong> first.
            </div>
        </div>
        <?php endif; ?>
        <p class="text-center text-sm text-muted mt-5">Questions? <a href="<?= e(url('contact.php')) ?>">Contact us</a>.</p>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
