<?php
/**
 * Booking wizard step 3: the time slots of one date (CLAUDE.md §7.3). Unavailable slots are included with
 * available=false so they can be shown disabled. GET provider, service, date. Login required.
 * Response data: {date, label, groups: [{title, slots: [{time, label, end_label, available}]}], free}
 */
require_once __DIR__ . '/../config/config.php';
require_customer();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(false, 'Method not allowed.', [], 405);
}
$providerId = int_param('provider');
$serviceId = int_param('service');
$date = get('date');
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
if (!booking_date_allowed($date)) {
    json_response(false, 'Please choose a date inside the booking window.', [], 422);
}

$groups = ['Morning' => [], 'Afternoon' => [], 'Evening' => []];
$free = 0;
foreach (provider_slots($providerId, (int) $service['duration_min'], $date) as $slot) {
    $hour = (int) substr($slot['time'], 0, 2);
    $group = $hour < 12 ? 'Morning' : ($hour < 17 ? 'Afternoon' : 'Evening');
    $groups[$group][] = ['time' => $slot['time'], 'label' => $slot['label'], 'end_label' => date('g:i A', strtotime($slot['end_at'])), 'available' => $slot['available']];
    $free += $slot['available'] ? 1 : 0;
}
$out = [];
foreach ($groups as $title => $slots) {
    if ($slots) {
        $out[] = ['title' => $title, 'slots' => $slots];
    }
}
json_response(true, '', ['date' => $date, 'label' => date('l j F Y', strtotime($date)), 'groups' => $out, 'free' => $free]);
