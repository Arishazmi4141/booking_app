<?php
/**
 * Booking wizard step 2: which dates of the booking window have a free slot for this provider + service.
 * GET provider, service. Login required (the wizard is for customers only).
 * Response data: {dates: [{date, dow, day, mon, label, free}], first_free}
 */
require_once __DIR__ . '/../config/config.php';
require_customer();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(false, 'Method not allowed.', [], 405);
}
$providerId = int_param('provider');
$serviceId = int_param('service');
if (!find_visible_provider($providerId)) {
    json_response(false, 'This companion is not available for booking.', [], 404);
}
$service = null;
foreach (provider_active_services($providerId) as $s) {
    if ((int) $s['service_id'] === $serviceId) {
        $service = $s;
    }
}
if (!$service) {
    json_response(false, 'Please choose one of the listed services.', [], 422);
}

$dates = [];
$firstFree = null;
foreach (provider_free_days($providerId, (int) $service['duration_min']) as $date => $free) {
    $ts = strtotime($date);
    $dates[] = ['date' => $date, 'dow' => date('D', $ts), 'day' => date('j', $ts), 'mon' => date('M', $ts), 'label' => date('l j F Y', $ts), 'free' => $free];
    if ($free > 0 && $firstFree === null) {
        $firstFree = $date;
    }
}
json_response(true, '', ['dates' => $dates, 'first_free' => $firstFree]);
