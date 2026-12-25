<?php
/**
 * In-app notifications (table `notifications`). Loaded automatically by config/config.php.
 * Outgoing email/WhatsApp copies go through send_mail() (functions/mail.php) — see CLAUDE.md §14.
 */

/** Notify every admin (recipient_id NULL). $link is an admin-relative path such as 'provider-view.php?id=5'. */
function notify_admins($type, $title, $message = null, $link = null)
{
    global $db;
    return $db->insertData(
        "INSERT INTO notifications (recipient_type, recipient_id, type, title, message, link) VALUES ('admin', NULL, ?, ?, ?, ?)",
        [$type, mb_substr($title, 0, 150), $message !== null ? mb_substr($message, 0, 500) : null, $link]
    );
}

/** Notify one customer. $link is a site-relative path such as 'booking-details.php?code=…'. */
function notify_customer($customerId, $type, $title, $message = null, $link = null)
{
    global $db;
    return $db->insertData(
        "INSERT INTO notifications (recipient_type, recipient_id, type, title, message, link) VALUES ('customer', ?, ?, ?, ?, ?)",
        [(int) $customerId, $type, mb_substr($title, 0, 150), $message !== null ? mb_substr($message, 0, 500) : null, $link]
    );
}

/** Unread in-app notifications of the logged-in customer (0 for guests). Cached per request. */
function customer_unread_notifications()
{
    global $db;
    static $count = null;
    if ($count === null) {
        $count = customer_id() > 0
            ? (int) $db->getProductCount("SELECT COUNT(*) FROM notifications WHERE recipient_type = 'customer' AND recipient_id = ? AND is_read = 0", [customer_id()])
            : 0;
    }
    return $count;
}
