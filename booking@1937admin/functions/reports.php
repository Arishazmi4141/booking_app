<?php
/**
 * Report queries shared by dashboard.php and reports.php (Phase 11). Required by those pages only.
 *
 * Definitions (used everywhere, also in the tests):
 *  - Revenue = net payments by the date the money moved: payments (status 'paid') − refunds (status 'refunded'),
 *    grouped by payments.paid_at. Voided entries (status 'failed') never count.
 *  - Booking tables (status / provider / category / service) count bookings whose START is in the range.
 *    "Booked value" = total_amount of bookings that are pending, confirmed or completed (not cancelled / no-show).
 *    "Collected" = net payments on those bookings (whenever they were paid).
 *  - "New bookings" per day = bookings by the day they were MADE (created_at).
 */

const REPORT_PRESETS = [
    'today'      => 'Today',
    '7d'         => 'Last 7 days',
    '30d'        => 'Last 30 days',
    'this_month' => 'This month',
    'last_month' => 'Last month',
    'this_year'  => 'This year',
];
const REPORT_MAX_DAYS = 731;

/** [from, to] (Y-m-d, inclusive) for a preset name. */
function report_preset_range($preset, $nowTs = null)
{
    $nowTs = $nowTs ?? time();
    $today = date('Y-m-d', $nowTs);
    switch ($preset) {
        case 'today':      return [$today, $today];
        case '7d':         return [date('Y-m-d', strtotime('-6 days', $nowTs)), $today];
        case 'this_month': return [date('Y-m-01', $nowTs), $today];
        case 'last_month': return [date('Y-m-01', strtotime('first day of last month', $nowTs)), date('Y-m-t', strtotime('first day of last month', $nowTs))];
        case 'this_year':  return [date('Y-01-01', $nowTs), $today];
        default:           return [date('Y-m-d', strtotime('-29 days', $nowTs)), $today];
    }
}

/** Every day from $from to $to as 'Y-m-d' => $value. */
function report_days($from, $to, $value = 0)
{
    $days = [];
    for ($ts = strtotime($from); $ts <= strtotime($to); $ts = strtotime('+1 day', $ts)) {
        $days[date('Y-m-d', $ts)] = $value;
    }
    return $days;
}

/** Every month from $from to $to as 'Y-m' => $value. */
function report_months($from, $to, $value = 0)
{
    $months = [];
    for ($ts = strtotime(date('Y-m-01', strtotime($from))); $ts <= strtotime($to); $ts = strtotime('+1 month', $ts)) {
        $months[date('Y-m', $ts)] = $value;
    }
    return $months;
}

/** End of a Y-m-d day as the exclusive upper bound for DATETIME comparisons. */
function report_end($to)
{
    return date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
}

/**
 * Revenue per day ($by = 'day') or month ($by = 'month'):
 * [key => ['received' => float, 'refunded' => float, 'net' => float]], every period present (zeros filled).
 */
function report_revenue($from, $to, $by = 'day')
{
    global $db;
    $format = $by === 'month' ? '%Y-%m' : '%Y-%m-%d';
    $rows = $db->getAllData(
        "SELECT DATE_FORMAT(paid_at, '$format') AS period,
                SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END) AS received,
                SUM(CASE WHEN status = 'refunded' THEN amount ELSE 0 END) AS refunded
           FROM payments
          WHERE status IN ('paid','refunded') AND paid_at >= ? AND paid_at < ?
          GROUP BY period", [$from . ' 00:00:00', report_end($to)]) ?: [];
    $empty = ['received' => 0.0, 'refunded' => 0.0, 'net' => 0.0];
    $out = $by === 'month' ? report_months($from, $to, $empty) : report_days($from, $to, $empty);
    foreach ($rows as $r) {
        if (isset($out[$r['period']])) {
            $out[$r['period']] = ['received' => (float) $r['received'], 'refunded' => (float) $r['refunded'],
                                  'net' => round((float) $r['received'] - (float) $r['refunded'], 2)];
        }
    }
    return $out;
}

/** New bookings per day (by created_at): ['Y-m-d' => count], every day present. */
function report_new_bookings($from, $to)
{
    global $db;
    $out = report_days($from, $to, 0);
    foreach ($db->getAllData(
        'SELECT DATE(created_at) AS d, COUNT(*) AS n FROM bookings WHERE created_at >= ? AND created_at < ? GROUP BY d',
        [$from . ' 00:00:00', report_end($to)]) ?: [] as $r) {
        if (isset($out[$r['d']])) {
            $out[$r['d']] = (int) $r['n'];
        }
    }
    return $out;
}

/** Bookings starting in the range by status: [status => ['count' => int, 'value' => float]] (all statuses present). */
function report_bookings_by_status($from, $to)
{
    global $db;
    $out = array_fill_keys(BOOKING_STATUSES, ['count' => 0, 'value' => 0.0]);
    foreach ($db->getAllData(
        'SELECT status, COUNT(*) AS n, SUM(total_amount) AS v FROM bookings WHERE start_at >= ? AND start_at < ? GROUP BY status',
        [$from . ' 00:00:00', report_end($to)]) ?: [] as $r) {
        $out[$r['status']] = ['count' => (int) $r['n'], 'value' => (float) $r['v']];
    }
    return $out;
}

/**
 * Bookings starting in the range grouped by $dimension: provider | category | service.
 * Rows: name, bookings, completed, cancelled, no_show, booked_value, collected — sorted by booked value.
 */
function report_bookings_by($dimension, $from, $to, $limit = 100)
{
    global $db;
    $group = [
        'provider' => ['p.id', 'MAX(p.display_name)', 'JOIN providers p ON p.id = b.provider_id'],
        'category' => ['cat.id', 'MAX(cat.name)', 'JOIN providers p ON p.id = b.provider_id JOIN categories cat ON cat.id = p.category_id'],
        'service'  => ['b.service_id', 'MAX(b.service_name)', ''],
    ][$dimension] ?? null;
    if (!$group) {
        return [];
    }
    [$key, $name, $join] = $group;
    $limit = max(1, min(500, (int) $limit));
    return $db->getAllData(
        "SELECT $key AS id, $name AS name,
                COUNT(*) AS bookings,
                SUM(b.status = 'completed') AS completed,
                SUM(b.status = 'cancelled') AS cancelled,
                SUM(b.status = 'no_show') AS no_show,
                COALESCE(SUM(CASE WHEN b.status IN ('pending','confirmed','completed') THEN b.total_amount END), 0) AS booked_value,
                COALESCE(SUM(pay.net), 0) AS collected
           FROM bookings b $join
           LEFT JOIN (SELECT booking_id, SUM(CASE status WHEN 'paid' THEN amount WHEN 'refunded' THEN -amount ELSE 0 END) AS net
                        FROM payments GROUP BY booking_id) pay ON pay.booking_id = b.id
          WHERE b.start_at >= ? AND b.start_at < ?
          GROUP BY $key
          ORDER BY booked_value DESC, bookings DESC, name
          LIMIT $limit", [$from . ' 00:00:00', report_end($to)]) ?: [];
}

/**
 * Chart <canvas> for js/charts.js. $points = [label => number]. Single series, one hue: no legend needed.
 * $format 'money' → tooltips/axis in currency; 'count' → whole numbers. 'bar' (default) or 'hbar'.
 */
function chart_canvas($id, $title, array $points, $format = 'count', $type = 'bar')
{
    $config = [
        'type'   => $type,
        'label'  => $title,
        'labels' => array_map('strval', array_keys($points)),
        'data'   => array_map(fn($v) => round((float) $v, 2), array_values($points)),
        'format' => $format,
        'symbol' => setting('currency_symbol', '₹'),
    ];
    return '<div class="chart-box' . ($type === 'hbar' ? ' chart-box-tall' : '') . '"><canvas id="' . e($id) . '" role="img" aria-label="' . e($title) . ' (chart; the same figures are in the data table)" data-chart="'
        . e(json_encode($config, JSON_UNESCAPED_UNICODE)) . '"></canvas></div>';
}
