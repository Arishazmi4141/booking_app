<?php
/**
 * Admin page guard. Every protected admin page (and admin AJAX file) starts with:
 *
 *   require_once __DIR__ . '/../config/config.php';
 *   require_once __DIR__ . '/include/auth.php';      // AJAX files: __DIR__ . '/../include/auth.php'
 *   require_permission('module');                    // see ADMIN_MODULES in functions/admin.php
 */
require_once ADMIN_PATH . '/functions/admin.php';
require_admin();
