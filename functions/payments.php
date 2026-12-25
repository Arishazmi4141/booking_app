<?php
/**
 * Payments (Phase 11) — offline recording by staff (cash / UPI / card / bank transfer / online reference).
 * Loaded automatically by config/config.php.
 *
 * Rows in `payments`:
 *   status 'paid'     = money received          (counts +amount)
 *   status 'refunded' = money given back (own row, counts −amount)
 *   status 'failed'   = voided entry (a mistake or a bounced payment) — kept for the audit trail, counts 0
 * Net paid = paid − refunded. bookings.payment_status is recomputed from the rows after every change
 * (payment_status_for()), always inside a transaction that holds the booking row lock.
 * All amounts are handled as whole paise (integers) so rounding never drifts.
 */

const PAYMENT_METHODS = [
    'cash'          => 'Cash',
    'upi'           => 'UPI',
    'card'          => 'Card',
    'bank_transfer' => 'Bank transfer',
    'online'        => 'Online',
];
const PAYMENT_ROW_LABELS = ['paid' => 'Payment', 'refunded' => 'Refund', 'failed' => 'Voided'];

/** "1499.5" / "1,499.50" → 149950 paise; null if not a positive amount with at most 2 decimals (max 99,99,999.99). */
function payment_amount_paise($value)
{
    $value = str_replace([',', ' ', '₹'], '', trim((string) $value));
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $value)) {
        return null;
    }
    [$whole, $fraction] = array_pad(explode('.', $value), 2, '');
    $paise = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    return $paise > 0 ? $paise : null;
}

/** DECIMAL string from the database → paise. */
function to_paise($amount)
{
    return (int) round((float) $amount * 100);
}

/** Paise → "1499.50" (for DECIMAL columns and form values). */
function paise_to_decimal($paise)
{
    return number_format($paise / 100, 2, '.', '');
}

/** Totals of one booking in paise: ['paid' => …, 'refunded' => …, 'net' => …]. */
function booking_payment_totals($bookingId)
{
    global $db;
    $row = $db->getData(
        "SELECT COALESCE(SUM(CASE WHEN status = 'paid' THEN amount END), 0) AS paid,
                COALESCE(SUM(CASE WHEN status = 'refunded' THEN amount END), 0) AS refunded
           FROM payments WHERE booking_id = ?", [(int) $bookingId]) ?: ['paid' => 0, 'refunded' => 0];
    $paid = to_paise($row['paid']);
    $refunded = to_paise($row['refunded']);
    return ['paid' => $paid, 'refunded' => $refunded, 'net' => $paid - $refunded];
}

/** Booking payment status from the totals (pure — unit tested). */
function payment_status_for($netPaise, $totalPaise, $refundedPaise)
{
    if ($netPaise <= 0) {
        return $refundedPaise > 0 ? 'refunded' : 'unpaid';
    }
    return $netPaise < $totalPaise ? 'partially_paid' : 'paid';
}

/** Recompute and store bookings.payment_status (call inside the transaction). Returns the new status or false. */
function refresh_booking_payment_status($bookingId, $totalAmount)
{
    global $db;
    $t = booking_payment_totals($bookingId);
    $status = payment_status_for($t['net'], to_paise($totalAmount), $t['refunded']);
    return $db->updateData('UPDATE bookings SET payment_status = ? WHERE id = ?', [$status, (int) $bookingId]) !== false ? $status : false;
}

/**
 * "2026-12-17T14:30" (datetime-local) or "2026-12-17 14:30[:00]" → "Y-m-d H:i:00", or null.
 * Must not be in the future (5 minutes grace for clock drift) and not more than 2 years back.
 */
function payment_datetime($value, $nowTs = null)
{
    $nowTs = $nowTs ?? time();
    $value = str_replace('T', ' ', trim((string) $value));
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $value)) {
        return null;
    }
    $ts = strtotime($value);
    if ($ts === false || date('Y-m-d H:i', $ts) !== substr($value, 0, 16)) {
        return null;   // e.g. 2026-02-30 or 25:00
    }
    if ($ts > $nowTs + 300 || $ts < $nowTs - 2 * 366 * 86400) {
        return null;
    }
    return date('Y-m-d H:i:00', $ts);
}

/**
 * Record money received ($kind 'payment') or given back ($kind 'refund') for a booking.
 * $in = amount, method, transaction_ref, paid_at, notes.
 * Rules: payment ≤ balance due and never on a cancelled booking; refund ≤ net paid so far.
 * Returns ['ok' => true, 'payment_id', 'payment_status', 'booking'] or booking_error(message, status, null, fields).
 */
function record_payment($bookingId, $kind, array $in, $adminId)
{
    global $db;
    if (!in_array($kind, ['payment', 'refund'], true)) {
        return booking_error('Unknown payment type.');
    }
    $errors = [];
    $amount = payment_amount_paise($in['amount'] ?? '');
    if ($amount === null) {
        $errors['amount'] = 'Enter an amount greater than 0 (up to 2 decimals).';
    }
    $method = (string) ($in['method'] ?? '');
    if (!isset(PAYMENT_METHODS[$method])) {
        $errors['method'] = 'Choose how the money was ' . ($kind === 'refund' ? 'returned.' : 'paid.');
    }
    $ref = trim((string) ($in['transaction_ref'] ?? ''));
    if (mb_strlen($ref) > 100) {
        $errors['transaction_ref'] = 'At most 100 characters.';
    }
    $paidAt = payment_datetime($in['paid_at'] ?? '');
    if ($paidAt === null) {
        $errors['paid_at'] = 'Enter a valid date and time that is not in the future.';
    }
    $notes = trim((string) ($in['notes'] ?? ''));
    if (mb_strlen($notes) > 500) {
        $errors['notes'] = 'At most 500 characters.';
    }
    if ($errors) {
        return booking_error(reset($errors), 422, null, $errors);
    }

    $db->execute('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    if (!$db->startTransaction()) {
        return booking_error('The payment could not be saved. Please try again.', 500);
    }
    $b = $db->getData(
        'SELECT b.*, c.full_name, c.email AS customer_email FROM bookings b JOIN customers c ON c.id = b.customer_id
          WHERE b.id = ? FOR UPDATE', [(int) $bookingId]);
    if (!$b) {
        $db->rollbackTransaction();
        return booking_error('Booking not found.', 404);
    }
    $total = to_paise($b['total_amount']);
    $t = booking_payment_totals($b['id']);
    if ($kind === 'payment') {
        if ($b['status'] === 'cancelled') {
            $db->rollbackTransaction();
            return booking_error('This booking is cancelled — no new payments can be recorded. Record a refund if money was received.', 409);
        }
        $due = $total - $t['net'];
        if ($due <= 0) {
            $db->rollbackTransaction();
            return booking_error('This booking is already fully paid.', 409);
        }
        if ($amount > $due) {
            $db->rollbackTransaction();
            return booking_error('The amount is more than the balance due (' . money(paise_to_decimal($due)) . ').', 422, null, ['amount' => 'Too high.']);
        }
    } else {
        if ($t['net'] <= 0) {
            $db->rollbackTransaction();
            return booking_error('Nothing has been paid for this booking, so there is nothing to refund.', 409);
        }
        if ($amount > $t['net']) {
            $db->rollbackTransaction();
            return booking_error('A refund cannot be more than the amount paid so far (' . money(paise_to_decimal($t['net'])) . ').', 422, null, ['amount' => 'Too high.']);
        }
    }
    if ($paidAt < date('Y-m-d 00:00:00', strtotime($b['created_at']))) {
        $db->rollbackTransaction();
        return booking_error('The date cannot be before the booking was made (' . format_date($b['created_at']) . ').', 422, null, ['paid_at' => 'Too early.']);
    }

    $paymentId = $db->insertData(
        'INSERT INTO payments (booking_id, amount, method, transaction_ref, status, paid_at, recorded_by, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$b['id'], paise_to_decimal($amount), $method, $ref !== '' ? $ref : null, $kind === 'refund' ? 'refunded' : 'paid', $paidAt,
         (int) $adminId ?: null, $notes !== '' ? $notes : null]
    );
    $newStatus = $paymentId ? refresh_booking_payment_status($b['id'], $b['total_amount']) : false;
    $label = ($kind === 'refund' ? 'Refund of ' : 'Payment of ') . money(paise_to_decimal($amount)) . ' (' . PAYMENT_METHODS[$method] . ')';
    $ok = $newStatus !== false && $db->insertData(
        "INSERT INTO booking_status_history (booking_id, action, from_status, to_status, note, changed_by_type, changed_by_id)
         VALUES (?, 'payment', ?, ?, ?, 'admin', ?)",
        [$b['id'], $b['status'], $b['status'], $label . ' recorded — ' . (PAYMENT_STATUS_LABELS[$newStatus] ?? $newStatus), (int) $adminId ?: null]
    );
    if (!$ok || !$db->commitTransaction()) {
        $db->rollbackTransaction();
        return booking_error('The payment could not be saved. Please try again.', 500);
    }

    $code = $b['booking_code'];
    $link = 'booking-details.php?code=' . $code;
    $site = setting('site_name', 'Booking App');
    if ($kind === 'refund') {
        notify_customer($b['customer_id'], 'payment_refunded', 'Refund recorded: ' . $code, $label . '.', $link);
        send_mail($b['customer_email'], 'Refund for booking ' . $code,
            "Hello {$b['full_name']},\n\nWe have recorded a refund for your booking $code.\n\nAmount: " . money(paise_to_decimal($amount))
            . "\nMethod: " . PAYMENT_METHODS[$method] . "\n\nDetails: " . absolute_url($link) . "\n\n$site");
    } else {
        notify_customer($b['customer_id'], 'payment_received', 'Payment received: ' . $code, $label . '. Thank you.', $link);
        send_mail($b['customer_email'], 'Payment received — ' . $code,
            "Hello {$b['full_name']},\n\nThank you — we have received your payment for booking $code.\n\nAmount: " . money(paise_to_decimal($amount))
            . "\nMethod: " . PAYMENT_METHODS[$method] . "\nPayment status: " . (PAYMENT_STATUS_LABELS[$newStatus] ?? $newStatus)
            . "\n\nDetails: " . absolute_url($link) . "\n\n$site");
    }
    return ['ok' => true, 'payment_id' => (int) $paymentId, 'payment_status' => $newStatus, 'booking' => $b, 'amount' => $amount];
}

/**
 * Void a payment or refund entered by mistake (status → 'failed', reason appended to its notes).
 * Refused when it would leave a negative balance (void the refund first) or more paid than the total.
 * No customer message: voiding corrects the books; the booking page simply shows the corrected status.
 */
function void_payment($paymentId, $reason, $adminId)
{
    global $db;
    $reason = trim((string) $reason);
    if (mb_strlen($reason) < 3 || mb_strlen($reason) > 300) {
        return booking_error('Give a reason for voiding this entry (3–300 characters).', 422, null, ['reason' => 'Required.']);
    }
    $bookingId = (int) $db->getValue('SELECT booking_id FROM payments WHERE id = ?', [(int) $paymentId]);
    if (!$bookingId) {
        return booking_error('Payment not found.', 404);
    }
    $db->execute('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    if (!$db->startTransaction()) {
        return booking_error('The payment could not be updated. Please try again.', 500);
    }
    $b = $db->getData('SELECT id, booking_code, status, total_amount FROM bookings WHERE id = ? FOR UPDATE', [$bookingId]);
    $p = $db->getData('SELECT * FROM payments WHERE id = ? AND booking_id = ?', [(int) $paymentId, $bookingId]);
    if (!$b || !$p) {
        $db->rollbackTransaction();
        return booking_error('Payment not found.', 404);
    }
    if ($p['status'] === 'failed') {
        $db->rollbackTransaction();
        return booking_error('This entry is already voided.', 409);
    }
    $t = booking_payment_totals($bookingId);
    $amount = to_paise($p['amount']);
    $netAfter = $p['status'] === 'paid' ? $t['net'] - $amount : $t['net'] + $amount;
    if ($netAfter < 0) {
        $db->rollbackTransaction();
        return booking_error('Voiding this payment would leave more refunded than paid. Void the refund first.', 409);
    }
    if ($netAfter > to_paise($b['total_amount'])) {
        $db->rollbackTransaction();
        return booking_error('Voiding this refund would mean more was paid than the booking total.', 409);
    }
    $notes = trim(($p['notes'] ?? '') . ' [Voided: ' . $reason . ']');
    $ok = $db->updateData("UPDATE payments SET status = 'failed', notes = ? WHERE id = ?", [mb_substr($notes, 0, 500), $p['id']]) !== false;
    $newStatus = $ok ? refresh_booking_payment_status($bookingId, $b['total_amount']) : false;
    $ok = $newStatus !== false && $db->insertData(
        "INSERT INTO booking_status_history (booking_id, action, from_status, to_status, note, changed_by_type, changed_by_id)
         VALUES (?, 'payment', ?, ?, ?, 'admin', ?)",
        [$bookingId, $b['status'], $b['status'],
         PAYMENT_ROW_LABELS[$p['status']] . ' of ' . money($p['amount']) . ' voided: ' . $reason . ' — ' . (PAYMENT_STATUS_LABELS[$newStatus] ?? $newStatus),
         (int) $adminId ?: null]
    );
    if (!$ok || !$db->commitTransaction()) {
        $db->rollbackTransaction();
        return booking_error('The payment could not be updated. Please try again.', 500);
    }
    return ['ok' => true, 'payment' => $p, 'booking' => $b, 'payment_status' => $newStatus];
}
