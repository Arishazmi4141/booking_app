<?php
/**
 * Provider listing filter (public, read-only, GET). Same filters as providers.php; returns the results block as HTML
 * rendered (and escaped) by provider_results_html(), so the page and the AJAX filter share one template.
 * Response: {success, message, data: {html, total, summary, query}}
 */
require_once __DIR__ . '/../config/config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(false, 'Method not allowed.', [], 405);
}

$f = provider_filters($_GET);
$result = search_providers($f);
$total = $result['pager']['total'];

json_response(true, '', [
    'html'    => provider_results_html($result, $f),
    'total'   => $total,
    'summary' => provider_count_text($total) . ($f['date'] ? ' free on ' . format_date($f['date'], 'D j M') : ''),
    'query'   => provider_filter_query($f) + ($result['pager']['page'] > 1 ? ['page' => $result['pager']['page']] : []),
]);
