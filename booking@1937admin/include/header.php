<?php
/**
 * Admin layout — top part (head, sidebar, topbar, opens <main>).
 * Every admin page: require config.php → require include/auth.php (Phase 5) → set variables → include this file.
 *
 * Optional variables:
 *   $pageTitle    string   page title (also shown in the top bar)
 *   $activeMenu   string   sidebar key to highlight (see include/sidebar.php); defaults to the current file name
 *   $breadcrumbs  array    ['Bookings' => 'bookings.php', 'BK261217-7QXM' => null]
 *   $extraCss     array    extra stylesheet paths relative to the project root (e.g. 'libs/simple-datatables/style.css')
 *   $extraJs      array    extra script paths relative to the project root (loaded in footer.php)
 *   $pageData     array    small config passed to JS as window.PAGE
 */
$siteName = setting('site_name', 'Booking App');
// current_admin() / admin_unread_notifications() are provided by include/auth.php from Phase 5.
$currentAdmin = function_exists('current_admin') ? current_admin() : null;
$adminUnread = function_exists('admin_unread_notifications') && admin_can('notifications') ? (int) admin_unread_notifications() : 0;
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e(($pageTitle ?? 'Admin') . ' | ' . $siteName . ' Admin') ?></title>
    <?= csrf_meta() ?>
    <link rel="icon" href="<?= e(asset('images/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="preload" href="<?= e(url('fonts/inter/inter-latin.woff2')) ?>" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= e(asset('libs/fontawesome/css/all.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('libs/sweetalert2/sweetalert2.min.css')) ?>">
    <?php foreach (($extraCss ?? []) as $css): ?>
    <link rel="stylesheet" href="<?= e(asset($css)) ?>">
    <?php endforeach; ?>
    <link rel="stylesheet" href="<?= e(asset('css/style.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset(ADMIN_DIR . '/css/admin.css')) ?>">
    <script<?= csp_nonce_attr() ?>>
        // Apply the saved collapsed-sidebar preference before paint (no flicker).
        if (localStorage.getItem('adminSidebarCollapsed') === '1' && window.innerWidth > 991) {
            document.documentElement.classList.add('pre-collapsed');
        }
    </script>
    <?php if (!empty($pageData)): ?>
    <script<?= csp_nonce_attr() ?>>window.PAGE = <?= json_encode($pageData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <?php endif; ?>
</head>
<body class="admin">
<script<?= csp_nonce_attr() ?>>if (document.documentElement.classList.contains('pre-collapsed')) document.body.classList.add('sidebar-collapsed');</script>
<a class="skip-link" href="#admin-main">Skip to content</a>

<div class="admin-layout">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <div class="sidebar-backdrop" data-sidebar-close></div>

    <div class="admin-main">
        <header class="admin-topbar">
            <button class="icon-btn" type="button" data-sidebar-toggle aria-label="Toggle menu" aria-controls="admin-sidebar">
                <i class="fa-solid fa-bars-staggered" aria-hidden="true"></i>
            </button>
            <div class="topbar-heading">
                <div class="topbar-title"><?= e($pageTitle ?? 'Admin') ?></div>
                <?php if (!empty($breadcrumbs)): ?>
                <ol class="breadcrumb" aria-label="Breadcrumb">
                    <li><a href="<?= e(admin_url('dashboard.php')) ?>">Admin</a></li>
                    <?php foreach ($breadcrumbs as $label => $link): ?>
                        <li><?php if ($link): ?><a href="<?= e(admin_url($link)) ?>"><?= e($label) ?></a><?php else: ?><span aria-current="page"><?= e($label) ?></span><?php endif; ?></li>
                    <?php endforeach; ?>
                </ol>
                <?php endif; ?>
            </div>

            <?php if (function_exists('admin_can') && admin_can('bookings')): ?>
            <form class="topbar-search" action="<?= e(admin_url('bookings.php')) ?>" method="get" role="search">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <label class="sr-only" for="topbar-q">Search bookings</label>
                <input class="form-control" id="topbar-q" type="search" name="q" placeholder="Search booking code, customer…" maxlength="100">
            </form>
            <?php else: ?><div class="topbar-search" aria-hidden="true"></div><?php endif; ?>

            <div class="topbar-actions">
                <a class="icon-btn" href="<?= e(url('index.php')) ?>" target="_blank" rel="noopener" aria-label="Open website" title="Open website">
                    <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
                </a>
                <?php if (function_exists('admin_can') && admin_can('notifications')): ?>
                <a class="icon-btn" href="<?= e(admin_url('notifications.php')) ?>" aria-label="Notifications<?= $adminUnread ? ' (' . $adminUnread . ' unread)' : '' ?>">
                    <i class="fa-regular fa-bell" aria-hidden="true"></i>
                    <?php if ($adminUnread): ?><span class="count"><?= $adminUnread > 99 ? '99+' : $adminUnread ?></span><?php endif; ?>
                </a>
                <?php endif; ?>
                <div class="dropdown" data-dropdown>
                    <button class="dropdown-toggle topbar-user" type="button" aria-haspopup="true" aria-expanded="false">
                        <?php if (!empty($currentAdmin['photo'])): ?><img class="avatar" src="<?= e(upload_url($currentAdmin['photo'])) ?>" alt=""><?php else: ?><span class="avatar" aria-hidden="true"><?= e(initials($currentAdmin['name'] ?? 'Admin')) ?></span><?php endif; ?>
                        <span class="who"><strong><?= e($currentAdmin['name'] ?? 'Admin') ?></strong><small><?= e($currentAdmin['role_name'] ?? '') ?></small></span>
                        <i class="fa-solid fa-chevron-down text-xs text-subtle" aria-hidden="true"></i>
                    </button>
                    <div class="dropdown-menu" role="menu">
                        <a class="dropdown-item" href="<?= e(admin_url('profile.php')) ?>"><i class="fa-regular fa-user" aria-hidden="true"></i> My profile</a>
                        <a class="dropdown-item" href="<?= e(admin_url('settings.php')) ?>"><i class="fa-solid fa-gear" aria-hidden="true"></i> Settings</a>
                        <div class="dropdown-divider"></div>
                        <form method="post" action="<?= e(admin_url('logout.php')) ?>">
                            <?= csrf_field() ?>
                            <button class="dropdown-item text-danger" type="submit"><i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i> Log out</button>
                        </form>
                    </div>
                </div>
            </div>
        </header>

        <main class="admin-content" id="admin-main" tabindex="-1">
        <?php include __DIR__ . '/flashes.php'; ?>
