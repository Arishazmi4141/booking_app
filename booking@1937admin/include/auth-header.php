<?php
/**
 * Layout for admin pages used before/without the full panel: login, forgot/reset password, forced password change.
 * Variables: $pageTitle, $authHeading, $authIntro.
 */
$siteName = setting('site_name', 'Booking App');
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
    <link rel="stylesheet" href="<?= e(asset('css/style.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset(ADMIN_DIR . '/css/admin.css')) ?>">
</head>
<body class="admin-auth">
<aside class="auth-side" aria-hidden="true">
    <span class="brand"><?= brand_mark_html() ?> <?= e($siteName) ?></span>
    <div>
        <h2>Manage bookings with care.</h2>
        <p>Verified providers, safe bookings and clear records — all in one place.</p>
    </div>
    <small>Authorised staff only. Activity is logged.</small>
</aside>
<main class="auth-main" id="admin-main">
    <div class="auth-box">
        <h1><?= e($authHeading ?? ($pageTitle ?? 'Admin')) ?></h1>
        <?php if (!empty($authIntro)): ?><p class="text-muted mb-5"><?= e($authIntro) ?></p><?php endif; ?>
        <?php include __DIR__ . '/flashes.php'; ?>
