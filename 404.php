<?php
/**
 * "Page not found" (HTTP 404). Used by Apache (ErrorDocument in .htaccess) and by not_found() for unknown
 * profiles/pages. Never reveals why something is missing (e.g. a hidden or suspended profile looks the same).
 */
require_once __DIR__ . '/config/config.php';
http_response_code(404);

$pageTitle = 'Page not found';
$noIndex = true;
include __DIR__ . '/include/header.php';
?>
<section class="section">
    <div class="container container-narrow">
        <div class="empty-state">
            <div class="empty-icon"><i class="fa-regular fa-compass" aria-hidden="true"></i></div>
            <h1 class="h2">We couldn&rsquo;t find that page</h1>
            <p>The link may be wrong, or the page or profile is no longer available.</p>
            <div class="cluster justify-center">
                <a class="btn btn-primary" href="<?= e(url('book.php')) ?>">Browse companions</a>
                <a class="btn btn-outline" href="<?= e(url('index.php')) ?>">Go to the home page</a>
            </div>
        </div>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
