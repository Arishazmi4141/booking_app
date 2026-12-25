<?php
/**
 * Outgoing messages (email now; WhatsApp later). Loaded automatically by config/config.php.
 *
 * Owner decision (2026-12-17): real email + WhatsApp delivery will use the owner's third-party integration,
 * added in the FINAL phase (CLAUDE.md §11, Phase 13). Until then every outgoing message is written to
 * logs/mail.log so flows such as password reset can be developed and tested.
 *
 * Every part of the app sends through send_mail() — never directly — so the integration only has to
 * replace the body of this one function.
 */

/** "Send" a plain-text email (currently: append to logs/mail.log). Returns true on success. */
function send_mail($to, $subject, $body)
{
    if (!valid_email($to)) {
        return false;
    }
    $subject  = str_replace(["\r", "\n"], ' ', (string) $subject);   // no header injection
    $fromName = str_replace(["\r", "\n"], ' ', (string) setting('mail_from_name', setting('site_name', 'Booking App')));
    $fromMail = (string) setting('mail_from_email', setting('site_email', ''));

    $entry = str_repeat('=', 70) . "\n"
        . 'Date: ' . date('Y-m-d H:i:s') . "\n"
        . 'From: ' . $fromName . ' <' . $fromMail . ">\n"
        . 'To: ' . $to . "\n"
        . 'Subject: ' . $subject . "\n\n"
        . $body . "\n";
    return file_put_contents(LOG_PATH . '/mail.log', $entry, FILE_APPEND | LOCK_EX) !== false;
}
