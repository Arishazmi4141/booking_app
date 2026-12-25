<?php
/**
 * Calendar events (GET, permission "bookings").
 *   ?start=…&end=…   ISO dates from FullCalendar (only the Y-m-d part is used; at most 100 days)
 *   &provider=ID      optional
 *   &show=active|done|all   pending+confirmed (default) / + completed & no-show / everything incl. cancelled
 * → {success, message, data: {events: [{id, title, start, end, url, classNames, extendedProps}]}}
 * Times are sent without a time zone (wall-clock Asia/Kolkata, as stored); the page shows them unchanged.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../include/auth.php';
require_permission('bookings');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(false, 'Method not allowed.', [], 405);
}

$start = substr(get('start'), 0, 10);
$end = substr(get('end'), 0, 10);
if (!valid_date($start) || !valid_date($end) || $end <= $start) {
    json_response(false, 'Please give a valid date range.', [], 422);
}
if ((strtotime($end) - strtotime($start)) / 86400 > 100) {
    json_response(false, 'The date range is too long (max 100 days).', [], 422);
}

$statuses = [
    'active' => ['pending', 'confirmed'],
    'done'   => ['pending', 'confirmed', 'completed', 'no_show'],
    'all'    => BOOKING_STATUSES,
][get('show')] ?? ['pending', 'confirmed'];

$where = ['b.start_at < ?', 'b.end_at > ?', 'b.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')'];
$params = array_merge([$end . ' 00:00:00', $start . ' 00:00:00'], $statuses);
if (int_param('provider')) {
    $where[] = 'b.provider_id = ?';
    $params[] = int_param('provider');
}

$rows = $db->getAllData(
    'SELECT b.id, b.booking_code, b.start_at, b.end_at, b.status, b.service_name, b.location_type, p.display_name, c.full_name
     FROM bookings b JOIN providers p ON p.id = b.provider_id JOIN customers c ON c.id = b.customer_id
     WHERE ' . implode(' AND ', $where) . ' ORDER BY b.start_at LIMIT 1000',
    $params
);
if ($rows === false) {
    json_response(false, 'The bookings could not be loaded. Please try again.', [], 500);
}

$events = [];
foreach ($rows as $r) {
    $events[] = [
        'id'            => (int) $r['id'],
        'title'         => $r['display_name'] . ' · ' . $r['full_name'],
        'start'         => str_replace(' ', 'T', $r['start_at']),
        'end'           => str_replace(' ', 'T', $r['end_at']),
        'url'           => admin_url('booking-view.php?id=' . (int) $r['id']),
        'classNames'    => ['ev-' . $r['status']],
        'extendedProps' => [
            'code'     => $r['booking_code'],
            'status'   => BOOKING_STATUS_LABELS[$r['status']] ?? $r['status'],
            'service'  => $r['service_name'],
            'location' => $r['location_type'] === 'company' ? 'Branch' : 'Customer address',
        ],
    ];
}
json_response(true, '', ['events' => $events]);
