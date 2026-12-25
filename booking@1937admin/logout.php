<?php
/** Admin logout — POST + CSRF only (a GET link could be triggered by another site). */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions/admin.php';

if (!is_post()) {
    redirect(admin_url('dashboard.php'));
}
verify_csrf();
if (admin_id() > 0) {
    log_activity('auth.logout', 'admin', admin_id());
}
logout_admin();
flash('success', 'You have been logged out.');
redirect(admin_url('index.php'));
