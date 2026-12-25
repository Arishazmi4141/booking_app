<?php
/**
 * Admin sidebar. Items are shown only if the logged-in admin has the item's permission module
 * (admin_can() comes from include/auth.php in Phase 5; until then every item is shown).
 * To add a page: add one line to $adminMenu.
 * Loop variables are prefixed with $menu… so they never overwrite a page's own variables (e.g. $items).
 */
$adminMenu = [
    'Overview' => [
        ['key' => 'dashboard',     'label' => 'Dashboard',      'icon' => 'fa-gauge-high',        'file' => 'dashboard.php',      'module' => 'dashboard'],
        ['key' => 'calendar',      'label' => 'Calendar',       'icon' => 'fa-calendar-days',     'file' => 'calendar.php',       'module' => 'bookings'],
    ],
    'Operations' => [
        ['key' => 'bookings',      'label' => 'Bookings',       'icon' => 'fa-calendar-check',    'file' => 'bookings.php',       'module' => 'bookings'],
        ['key' => 'payments',      'label' => 'Payments',       'icon' => 'fa-indian-rupee-sign', 'file' => 'payments.php',       'module' => 'payments'],
        ['key' => 'providers',     'label' => 'Providers',      'icon' => 'fa-user-tie',          'file' => 'providers.php',      'module' => 'providers'],
        ['key' => 'customers',     'label' => 'Customers',      'icon' => 'fa-users',             'file' => 'customers.php',      'module' => 'customers'],
        ['key' => 'safety',        'label' => 'Safety reports', 'icon' => 'fa-shield-halved',     'file' => 'safety-reports.php', 'module' => 'safety'],
    ],
    'Catalogue' => [
        ['key' => 'categories',    'label' => 'Categories',     'icon' => 'fa-venus-mars',        'file' => 'categories.php',     'module' => 'catalog'],
        ['key' => 'services',      'label' => 'Services',       'icon' => 'fa-tags',              'file' => 'services.php',       'module' => 'catalog'],
        ['key' => 'locations',     'label' => 'Locations',      'icon' => 'fa-location-dot',      'file' => 'locations.php',      'module' => 'locations'],
    ],
    'Insights' => [
        ['key' => 'reports',       'label' => 'Reports',        'icon' => 'fa-chart-line',        'file' => 'reports.php',        'module' => 'reports'],
        ['key' => 'notifications', 'label' => 'Notifications',  'icon' => 'fa-bell',              'file' => 'notifications.php',  'module' => 'notifications'],
    ],
    'Website' => [
        ['key' => 'pages',         'label' => 'Pages',          'icon' => 'fa-file-lines',        'file' => 'pages.php',          'module' => 'content'],
        ['key' => 'homepage',      'label' => 'Homepage',       'icon' => 'fa-house',             'file' => 'homepage.php',       'module' => 'content'],
        ['key' => 'messages',      'label' => 'Messages',       'icon' => 'fa-envelope',          'file' => 'messages.php',       'module' => 'content'],
    ],
    'Administration' => [
        ['key' => 'staff',         'label' => 'Staff',          'icon' => 'fa-user-shield',       'file' => 'staff.php',          'module' => 'staff'],
        ['key' => 'roles',         'label' => 'Roles',          'icon' => 'fa-key',               'file' => 'roles.php',          'module' => 'staff'],
        ['key' => 'settings',      'label' => 'Settings',       'icon' => 'fa-gear',              'file' => 'settings.php',       'module' => 'settings'],
    ],
];

$currentFile = basename($_SERVER['SCRIPT_NAME'] ?? '');
// Optional sidebar badges, e.g. ['providers' => 3]. Pages may set them; pending providers and bookings are always counted.
$menuBadges = $menuBadges ?? [];
if (!isset($menuBadges['providers']) && admin_can('providers')) {
    $menuBadges['providers'] = (int) $GLOBALS['db']->getProductCount("SELECT COUNT(*) FROM providers WHERE status = 'pending'");
}
if (!isset($menuBadges['bookings']) && admin_can('bookings')) {
    $menuBadges['bookings'] = (int) $GLOBALS['db']->getProductCount("SELECT COUNT(*) FROM bookings WHERE status = 'pending'");
}
if (!isset($menuBadges['safety']) && admin_can('safety')) {
    $menuBadges['safety'] = (int) $GLOBALS['db']->getProductCount("SELECT COUNT(*) FROM safety_reports WHERE status IN ('open','reviewing')");
}
if (!isset($menuBadges['messages']) && admin_can('content')) {
    $menuBadges['messages'] = (int) $GLOBALS['db']->getProductCount('SELECT COUNT(*) FROM contact_messages WHERE is_read = 0');
}
?>
<aside class="admin-sidebar" id="admin-sidebar" aria-label="Admin navigation">
    <a class="sidebar-brand" href="<?= e(admin_url('dashboard.php')) ?>">
        <?= brand_mark_html() ?>
        <span><?= e($siteName) ?><small>Admin panel</small></span>
    </a>
    <nav class="sidebar-nav">
        <?php foreach ($adminMenu as $menuGroup => $menuItems):
            $menuVisible = array_filter($menuItems, function ($menuItem) {
                return !function_exists('admin_can') || admin_can($menuItem['module']);
            });
            if (!$menuVisible) {
                continue;
            }
        ?>
        <div class="sidebar-group">
            <div class="sidebar-label"><?= e($menuGroup) ?></div>
            <?php foreach ($menuVisible as $menuItem):
                $menuActive = isset($activeMenu) ? $activeMenu === $menuItem['key'] : $currentFile === $menuItem['file'];
            ?>
            <a class="sidebar-link <?= $menuActive ? 'is-active' : '' ?>" href="<?= e(admin_url($menuItem['file'])) ?>" <?= $menuActive ? 'aria-current="page"' : '' ?> title="<?= e($menuItem['label']) ?>">
                <i class="fa-solid <?= e($menuItem['icon']) ?>" aria-hidden="true"></i>
                <span><?= e($menuItem['label']) ?></span>
                <?php if (!empty($menuBadges[$menuItem['key']])): ?><span class="badge"><?= (int) $menuBadges[$menuItem['key']] ?></span><?php endif; ?>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </nav>
    <div class="sidebar-foot">&copy; <?= date('Y') ?> <?= e($siteName) ?></div>
</aside>
