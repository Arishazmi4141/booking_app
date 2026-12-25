<?php
/**
 * Booking wizard step 5: create the booking. POST + CSRF, login required. All rules are re-checked on the server
 * inside one locked transaction — create_booking() in functions/booking.php (CLAUDE.md §7.4).
 * Success: {booking_code, status, redirect}. Failure: 4xx with {step, fields} so the wizard can return to the step.
 */
require_once __DIR__ . '/../config/config.php';
require_customer();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_response(false, 'Method not allowed.', [], 405);
}
verify_csrf();

$result = create_booking(customer_id(), $_POST);
if (!$result['ok']) {
    json_response(false, $result['message'], ['step' => $result['step'], 'fields' => $result['fields']], $result['status']);
}
json_response(true, 'Booking created.', [
    'booking_code' => $result['booking']['booking_code'],
    'status'       => $result['booking']['status'],
    'redirect'     => url('booking-success.php?code=' . urlencode($result['booking']['booking_code'])),
]);
