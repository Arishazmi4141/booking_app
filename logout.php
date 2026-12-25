<?php
/** Customer logout — POST + CSRF only (a GET link could be triggered by another site). */
require_once __DIR__ . '/config/config.php';

if (!is_post()) {
    redirect(url(is_customer_logged_in() ? 'dashboard.php' : 'index.php'));
}
verify_csrf();
logout_customer();
flash('success', 'You have been logged out.');
redirect(url('login.php'));
