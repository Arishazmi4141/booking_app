<?php
/**
 * Customer site header. Include after config.php and after handling POST/redirects.
 *
 * Optional variables set by the page before including:
 *   $pageTitle        string   <title> text (site name is appended)
 *   $pageDescription  string   meta description
 *   $bodyClass        string   extra class on <body>
 *   $extraCss         array    extra stylesheet paths relative to the project root (e.g. 'libs/leaflet/leaflet.css')
 *   $extraJs          array    extra script paths (loaded in footer.php after js/main.js)
 *   $pageData         array    small config passed to JS as window.PAGE (json_encode'd safely)
 *   $noIndex          bool     true = ask search engines not to index (account/login pages)
 */
$siteName = setting('site_name', 'Booking App');
$fullTitle = !empty($pageTitle) ? $pageTitle . ' | ' . $siteName : $siteName . ' — ' . setting('site_tagline', '');
$metaDescription = $pageDescription ?? setting('hero_subtitle', '');
$navCustomer = current_customer();
$flashes = get_flashes();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($fullTitle) ?></title>
    <meta name="description" content="<?= e($metaDescription) ?>">
    <meta name="robots" content="<?= empty($noIndex) ? 'index, follow' : 'noindex, nofollow' ?>">
    <meta name="theme-color" content="#8B1E4F">
    <?= csrf_meta() ?>
    <link rel="icon" href="<?= e(asset('images/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="preload" href="<?= e(url('fonts/inter/inter-latin.woff2')) ?>" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="<?= e(url('fonts/playfair/playfair-latin.woff2')) ?>" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= e(asset('libs/fontawesome/css/all.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('libs/sweetalert2/sweetalert2.min.css')) ?>">
    <?php foreach (($extraCss ?? []) as $css): ?>
    <link rel="stylesheet" href="<?= e(asset($css)) ?>">
    <?php endforeach; ?>
    <link rel="stylesheet" href="<?= e(asset('css/style.css')) ?>">
    <?php if (!empty($pageData)): ?>
    <script<?= csp_nonce_attr() ?>>window.PAGE = <?= json_encode($pageData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <?php endif; ?>
</head>
<body class="<?= e($bodyClass ?? '') ?>">
<a class="skip-link" href="#main">Skip to content</a>

<header class="site-header">
    <div class="container header-inner">
        <a class="brand" href="<?= e(url('index.php')) ?>" aria-label="<?= e($siteName) ?> — home">
            <?= brand_mark_html() ?>
            <span class="brand-text"><?= e($siteName) ?></span>
        </a>

        <nav class="main-nav" id="main-nav" aria-label="Main">
            <a class="nav-link <?= is_current_page('index.php') ? 'is-active' : '' ?>" href="<?= e(url('index.php')) ?>">Home</a>
            <a class="nav-link <?= in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['book.php', 'providers.php', 'provider.php'], true) ? 'is-active' : '' ?>" href="<?= e(url('book.php')) ?>">Browse companions</a>
            <a class="nav-link" href="<?= e(url('index.php#how-it-works')) ?>">How it works</a>
            <a class="nav-link <?= (is_current_page('page.php') && get('slug') === 'safety') ? 'is-active' : '' ?>" href="<?= e(url('page.php?slug=safety')) ?>">Safety</a>
            <a class="nav-link <?= is_current_page('contact.php') ? 'is-active' : '' ?>" href="<?= e(url('contact.php')) ?>">Contact</a>

            <div class="nav-mobile-only">
                <div class="divider"></div>
                <?php if ($navCustomer): ?>
                    <a class="nav-link" href="<?= e(url('dashboard.php')) ?>"><i class="fa-solid fa-gauge" aria-hidden="true"></i> Dashboard</a>
                    <a class="nav-link" href="<?= e(url('my-bookings.php')) ?>"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i> My bookings</a>
                    <a class="nav-link" href="<?= e(url('profile.php')) ?>"><i class="fa-regular fa-user" aria-hidden="true"></i> Profile</a>
                <?php else: ?>
                    <a class="btn btn-outline" href="<?= e(url('login.php')) ?>">Log in</a>
                    <a class="btn btn-primary" href="<?= e(url('register.php')) ?>">Create account</a>
                <?php endif; ?>
            </div>
        </nav>

        <div class="header-actions">
            <?php if ($navCustomer): ?>
                <?php $customerUnread = customer_unread_notifications(); ?>
                <a class="icon-btn" href="<?= e(url('notifications.php')) ?>" aria-label="Notifications<?= $customerUnread ? ' (' . $customerUnread . ' unread)' : '' ?>">
                    <i class="fa-regular fa-bell" aria-hidden="true"></i>
                    <?php if ($customerUnread): ?><span class="count"><?= $customerUnread > 99 ? '99+' : $customerUnread ?></span><?php endif; ?>
                </a>
                <div class="dropdown" data-dropdown>
                    <button class="dropdown-toggle" type="button" aria-haspopup="true" aria-expanded="false">
                        <?php if (!empty($navCustomer['photo'])): ?><img class="avatar" src="<?= e(upload_url($navCustomer['photo'])) ?>" alt=""><?php else: ?><span class="avatar" aria-hidden="true"><?= e(initials($navCustomer['name'])) ?></span><?php endif; ?>
                        <span class="sr-only">Account menu</span>
                        <i class="fa-solid fa-chevron-down text-xs text-subtle" aria-hidden="true"></i>
                    </button>
                    <div class="dropdown-menu" role="menu">
                        <div class="dropdown-header"><strong><?= e($navCustomer['name']) ?></strong><?= e($navCustomer['email']) ?></div>
                        <div class="dropdown-divider"></div>
                        <a class="dropdown-item" href="<?= e(url('dashboard.php')) ?>"><i class="fa-solid fa-gauge" aria-hidden="true"></i> Dashboard</a>
                        <a class="dropdown-item" href="<?= e(url('my-bookings.php')) ?>"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i> My bookings</a>
                        <a class="dropdown-item" href="<?= e(url('profile.php')) ?>"><i class="fa-regular fa-user" aria-hidden="true"></i> Profile</a>
                        <a class="dropdown-item" href="<?= e(url('addresses.php')) ?>"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> Saved addresses</a>
                        <div class="dropdown-divider"></div>
                        <form method="post" action="<?= e(url('logout.php')) ?>">
                            <?= csrf_field() ?>
                            <button class="dropdown-item text-danger" type="submit"><i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i> Log out</button>
                        </form>
                    </div>
                </div>
            <?php else: ?>
                <a class="btn btn-ghost" href="<?= e(url('login.php')) ?>">Log in</a>
            <?php endif; ?>
            <a class="btn btn-primary" href="<?= e(url('book.php')) ?>">Book now</a>
            <button class="icon-btn nav-toggle" type="button" data-nav-toggle aria-controls="main-nav" aria-expanded="false" aria-label="Menu">
                <i class="fa-solid fa-bars" aria-hidden="true"></i>
            </button>
        </div>
    </div>
</header>

<main id="main" tabindex="-1">
<?php if ($flashes): ?>
    <div class="container flash-stack">
        <?php foreach ($flashes as $flash):
            $type = in_array($flash['type'], ['success', 'error', 'warning', 'info'], true) ? $flash['type'] : 'info';
            $icon = ['success' => 'fa-circle-check', 'error' => 'fa-circle-exclamation', 'warning' => 'fa-triangle-exclamation', 'info' => 'fa-circle-info'][$type];
        ?>
        <div class="alert alert-<?= e($type) ?>" role="<?= $type === 'error' ? 'alert' : 'status' ?>">
            <i class="fa-solid <?= e($icon) ?>" aria-hidden="true"></i>
            <div class="alert-body"><?= e($flash['message']) ?></div>
            <button class="alert-close" type="button" data-dismiss="alert" aria-label="Dismiss">&times;</button>
        </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
