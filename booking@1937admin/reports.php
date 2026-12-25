<?php
/**
 * Reports (permission "reports"): revenue by day / month, bookings by status, provider, category and service for a
 * date range (presets or custom, max 2 years), each with a CSV export (?export=<section>, same range).
 * Definitions are in functions/reports.php (revenue = payments − refunds by payment date; booking tables by start date).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_once __DIR__ . '/functions/reports.php';
require_permission('reports');

$preset = isset(REPORT_PRESETS[get('preset')]) ? get('preset') : '';
if (valid_date(get('from')) && valid_date(get('to'))) {
    [$from, $to] = [get('from'), get('to')];
    if ($from > $to) {
        [$from, $to] = [$to, $from];
    }
    $preset = '';
} else {
    $preset = $preset ?: '30d';
    [$from, $to] = report_preset_range($preset);
}
$rangeNote = '';
if ((strtotime($to) - strtotime($from)) / 86400 + 1 > REPORT_MAX_DAYS) {
    $from = date('Y-m-d', strtotime($to . ' -' . (REPORT_MAX_DAYS - 1) . ' days'));
    $rangeNote = 'The range was shortened to the last 2 years of the chosen period.';
}
$days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
$byMonth = $days > 92;
$rangeQuery = $preset ? ['preset' => $preset] : ['from' => $from, 'to' => $to];
$rangeText = format_date($from, 'j M Y') . ($from !== $to ? ' – ' . format_date($to, 'j M Y') : '');

$revenueDay = $byMonth ? [] : report_revenue($from, $to, 'day');
$revenueMonth = report_revenue($from, $to, 'month');
$byStatus = report_bookings_by_status($from, $to);
$byProvider = report_bookings_by('provider', $from, $to);
$byCategory = report_bookings_by('category', $from, $to);
$byService = report_bookings_by('service', $from, $to, 20);

$export = get('export');
if ($export !== '') {
    $tableHead = ['Name', 'Bookings', 'Completed', 'Cancelled', 'No-show', 'Booked value', 'Collected'];
    $tableRows = fn($rows) => array_map(fn($r) => [$r['name'], (int) $r['bookings'], (int) $r['completed'], (int) $r['cancelled'],
        (int) $r['no_show'], number_format((float) $r['booked_value'], 2, '.', ''), number_format((float) $r['collected'], 2, '.', '')], $rows);
    $money = fn($v) => number_format((float) $v, 2, '.', '');
    $sections = [
        'revenue_day'   => fn() => [['Date', 'Received', 'Refunded', 'Net'],
            array_map(fn($d, $r) => [$d, $money($r['received']), $money($r['refunded']), $money($r['net'])],
                array_keys($revenueDay ?: report_revenue($from, $to, 'day')), $revenueDay ?: report_revenue($from, $to, 'day'))],
        'revenue_month' => fn() => [['Month', 'Received', 'Refunded', 'Net'],
            array_map(fn($m, $r) => [$m, $money($r['received']), $money($r['refunded']), $money($r['net'])], array_keys($revenueMonth), $revenueMonth)],
        'status'        => fn() => [['Status', 'Bookings', 'Value'],
            array_map(fn($s, $r) => [BOOKING_STATUS_LABELS[$s], $r['count'], $money($r['value'])], array_keys($byStatus), $byStatus)],
        'provider'      => fn() => [array_replace($tableHead, [0 => 'Provider']), $tableRows($byProvider)],
        'category'      => fn() => [array_replace($tableHead, [0 => 'Category']), $tableRows($byCategory)],
        'service'       => fn() => [array_replace($tableHead, [0 => 'Service']), $tableRows(report_bookings_by('service', $from, $to, 500))],
    ];
    if (!isset($sections[$export])) {
        not_found();
    }
    [$head, $rows] = $sections[$export]();
    log_activity('report.export', 'report', null, "$export $from..$to");
    csv_download("report-$export-$from-to-$to.csv", $head, $rows);
}

$received = array_sum(array_column($revenueMonth, 'received'));
$refunded = array_sum(array_column($revenueMonth, 'refunded'));
$bookingCount = array_sum(array_column($byStatus, 'count'));
$bookedValue = $byStatus['pending']['value'] + $byStatus['confirmed']['value'] + $byStatus['completed']['value'];

$revenuePoints = [];
if ($byMonth) {
    foreach ($revenueMonth as $m => $r) {
        $revenuePoints[date('M Y', strtotime($m . '-01'))] = $r['net'];
    }
} else {
    foreach ($revenueDay as $d => $r) {
        $revenuePoints[date('j M', strtotime($d))] = $r['net'];
    }
}
$statusPoints = [];
foreach ($byStatus as $s => $r) {
    $statusPoints[BOOKING_STATUS_LABELS[$s]] = $r['count'];
}
$exportUrl = fn($section) => admin_url('reports.php?' . http_build_query($rangeQuery + ['export' => $section]));
$exportLink = fn($section) => '<a class="btn btn-ghost btn-sm" href="' . e($exportUrl($section)) . '"><i class="fa-solid fa-file-csv" aria-hidden="true"></i> CSV</a>';

$pageTitle = 'Reports';
$breadcrumbs = ['Insights' => null, 'Reports' => null];
$extraJs = ['libs/chart.js/chart.min.js', ADMIN_DIR . '/js/charts.js'];
include __DIR__ . '/include/header.php';

/** One "by provider / category / service" table. */
function report_table(array $rows, $nameLabel)
{
    if (!$rows) {
        return '<p class="text-sm text-muted card-body mb-0">No bookings in this period.</p>';
    }
    $html = '<div class="table-wrap"><table class="table"><thead><tr><th>' . e($nameLabel) . '</th><th class="num">Bookings</th>'
        . '<th class="num">Completed</th><th class="num">Cancelled</th><th class="num">No-show</th><th class="num">Booked value</th><th class="num">Collected</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $html .= '<tr><td>' . e($r['name']) . '</td><td class="num">' . (int) $r['bookings'] . '</td><td class="num">' . (int) $r['completed']
            . '</td><td class="num">' . (int) $r['cancelled'] . '</td><td class="num">' . (int) $r['no_show'] . '</td><td class="num">'
            . e(money($r['booked_value'])) . '</td><td class="num">' . e(money($r['collected'])) . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}
?>
<div class="admin-page-head">
    <div>
        <h1>Reports</h1>
        <p><?= e($rangeText) ?> · <?= (int) $days ?> day<?= $days === 1 ? '' : 's' ?></p>
    </div>
</div>

<div class="chip-list mb-3" role="navigation" aria-label="Quick ranges">
    <?php foreach (REPORT_PRESETS as $key => $label): ?>
    <a class="chip<?= $preset === $key ? ' chip-active' : '' ?>" href="<?= e(admin_url('reports.php?preset=' . $key)) ?>" <?= $preset === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</div>
<form class="filter-bar" method="get" action="<?= e(admin_url('reports.php')) ?>">
    <div class="form-group">
        <label class="form-label" for="from">From</label>
        <input class="form-control" type="date" id="from" name="from" value="<?= e($from) ?>" required>
    </div>
    <div class="form-group">
        <label class="form-label" for="to">To</label>
        <input class="form-control" type="date" id="to" name="to" value="<?= e($to) ?>" required>
    </div>
    <div class="filter-actions"><button class="btn btn-primary" type="submit">Show</button></div>
</form>
<?php if ($rangeNote): ?><div class="alert alert-info"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div class="alert-body"><?= e($rangeNote) ?></div></div><?php endif; ?>

<div class="stat-grid">
    <div class="stat-card"><span class="stat-icon is-gold"><i class="fa-solid fa-indian-rupee-sign" aria-hidden="true"></i></span>
        <div><div class="stat-label">Net revenue</div><div class="stat-value"><?= e(money($received - $refunded)) ?></div>
        <div class="stat-note">Received <?= e(money($received)) ?> · refunded <?= e(money($refunded)) ?></div></div></div>
    <div class="stat-card"><span class="stat-icon is-info"><i class="fa-solid fa-list-check" aria-hidden="true"></i></span>
        <div><div class="stat-label">Bookings in period</div><div class="stat-value"><?= (int) $bookingCount ?></div>
        <div class="stat-note">by start date</div></div></div>
    <div class="stat-card"><span class="stat-icon is-success"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></span>
        <div><div class="stat-label">Completed</div><div class="stat-value"><?= (int) $byStatus['completed']['count'] ?></div>
        <div class="stat-note"><?= (int) $byStatus['no_show']['count'] ?> no-show</div></div></div>
    <div class="stat-card"><span class="stat-icon"><i class="fa-solid fa-scale-balanced" aria-hidden="true"></i></span>
        <div><div class="stat-label">Booked value</div><div class="stat-value"><?= e(money($bookedValue)) ?></div>
        <div class="stat-note"><?= (int) $byStatus['cancelled']['count'] ?> cancelled (not counted)</div></div></div>
</div>

<div class="chart-grid">
    <div class="card">
        <div class="card-header"><h2>Net revenue by <?= $byMonth ? 'month' : 'day' ?></h2><?= $exportLink($byMonth ? 'revenue_month' : 'revenue_day') ?></div>
        <div class="card-body">
            <?= chart_canvas('chart-revenue', 'Net revenue', $revenuePoints, 'money') ?>
            <details class="chart-data"><summary>Data table</summary>
                <div class="table-wrap"><table class="table table-sm"><thead><tr><th><?= $byMonth ? 'Month' : 'Day' ?></th><th class="num">Received</th><th class="num">Refunded</th><th class="num">Net</th></tr></thead><tbody>
                <?php foreach (($byMonth ? $revenueMonth : $revenueDay) as $k => $r): ?>
                <tr><td><?= e($byMonth ? date('M Y', strtotime($k . '-01')) : format_date($k, 'D j M')) ?></td><td class="num"><?= e(money($r['received'])) ?></td><td class="num"><?= e(money($r['refunded'])) ?></td><td class="num"><?= e(money($r['net'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table></div>
            </details>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h2>Bookings by status</h2><?= $exportLink('status') ?></div>
        <div class="card-body">
            <?= chart_canvas('chart-status', 'Bookings', $statusPoints, 'count', 'hbar') ?>
            <details class="chart-data"><summary>Data table</summary>
                <div class="table-wrap"><table class="table table-sm"><thead><tr><th>Status</th><th class="num">Bookings</th><th class="num">Value</th></tr></thead><tbody>
                <?php foreach ($byStatus as $s => $r): ?>
                <tr><td><?= booking_status_badge($s) ?></td><td class="num"><?= (int) $r['count'] ?></td><td class="num"><?= e(money($r['value'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table></div>
            </details>
        </div>
    </div>
</div>

<div class="card mb-5">
    <div class="card-header"><h2>Revenue by month</h2><?= $exportLink('revenue_month') ?></div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Month</th><th class="num">Received</th><th class="num">Refunded</th><th class="num">Net</th></tr></thead>
            <tbody>
            <?php foreach ($revenueMonth as $m => $r): ?>
                <tr><td><?= e(date('F Y', strtotime($m . '-01'))) ?></td><td class="num"><?= e(money($r['received'])) ?></td><td class="num"><?= e(money($r['refunded'])) ?></td><td class="num"><strong><?= e(money($r['net'])) ?></strong></td></tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr><th>Total</th><th class="num"><?= e(money($received)) ?></th><th class="num"><?= e(money($refunded)) ?></th><th class="num"><?= e(money($received - $refunded)) ?></th></tr></tfoot>
        </table>
    </div>
</div>

<div class="card mb-5">
    <div class="card-header"><h2>By provider</h2><?= $exportLink('provider') ?></div>
    <?= report_table($byProvider, 'Provider') ?>
</div>
<div class="card mb-5">
    <div class="card-header"><h2>By category</h2><?= $exportLink('category') ?></div>
    <?= report_table($byCategory, 'Category') ?>
</div>
<div class="card mb-5">
    <div class="card-header"><h2>Top services</h2><?= $exportLink('service') ?></div>
    <?= report_table($byService, 'Service') ?>
</div>
<p class="text-sm text-muted">Revenue counts payments and refunds by the day the money moved. Booking tables count bookings by their start date; “Booked value” leaves out cancelled and no-show bookings; “Collected” is the net amount paid on those bookings so far.</p>
<?php include __DIR__ . '/include/footer.php'; ?>
