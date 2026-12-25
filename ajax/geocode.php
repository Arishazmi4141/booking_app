<?php
/**
 * Address search proxy for customer pages (map picker with data-geocode-url).
 * GET q=…[&countrycodes=in] → {success, message, data: {results: [{display_name, lat, lon, address{…}}]}}
 *
 * Why a proxy: the customer's IP address and search are not sent to a third party from their browser, and the
 * server follows the OpenStreetMap Nominatim usage policy (identifying User-Agent, max ~1 request/second).
 * Only the search text is sent — never customer details.
 */
require_once __DIR__ . '/../config/config.php';
require_customer();

const GEOCODE_MIN_INTERVAL = 1;    // seconds between searches (per session)
const GEOCODE_MAX_PER_10M  = 30;   // searches per session in 10 minutes

$q = get('q');
$countries = strtolower(get('countrycodes'));
if (mb_strlen($q) < 3 || mb_strlen($q) > 200) {
    json_response(false, 'Type at least 3 characters to search.', [], 422);
}
if ($countries !== '' && !preg_match('/^[a-z]{2}(,[a-z]{2}){0,4}$/', $countries)) {
    $countries = '';
}

// Small per-session cache: the same search twice does not call the service again.
$cacheKey = md5($q . '|' . $countries);
$cache = $_SESSION['geocode_cache'] ?? [];
if (isset($cache[$cacheKey])) {
    json_response(true, '', ['results' => $cache[$cacheKey]]);
}

$now = time();
$times = array_values(array_filter($_SESSION['geocode_times'] ?? [], fn($t) => $t > $now - 600));
if ($times && $now - end($times) < GEOCODE_MIN_INTERVAL) {
    json_response(false, 'Please wait a moment before searching again.', [], 429);
}
if (count($times) >= GEOCODE_MAX_PER_10M) {
    json_response(false, 'Too many searches. Please wait a few minutes, or click on the map instead.', [], 429);
}
$times[] = $now;
$_SESSION['geocode_times'] = $times;

$params = ['q' => $q, 'format' => 'jsonv2', 'addressdetails' => '1', 'limit' => '5'];
if ($countries !== '') {
    $params['countrycodes'] = $countries;
}
$ch = curl_init('https://nominatim.openstreetmap.org/search?' . http_build_query($params));
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 8,
    CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Accept-Language: en'],
    CURLOPT_USERAGENT      => 'BookingApp-AddressSearch/1.0 (+' . APP_ORIGIN . ')',
]);
$body = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$curlError = curl_error($ch);
curl_close($ch);
// Measure the 1-second gap from the END of this call, so slow answers never lead to back-to-back requests.
$times[count($times) - 1] = time();
$_SESSION['geocode_times'] = $times;

$items = ($body !== false && $status === 200) ? json_decode($body, true) : null;
if (!is_array($items)) {
    error_log("Geocode failed: HTTP $status $curlError");
    json_response(false, 'Address search is unavailable right now. Click on the map instead.', [], 502);
}

// Return only what the map picker needs.
$keep = ['house_number', 'road', 'pedestrian', 'neighbourhood', 'suburb', 'city', 'town', 'village', 'county', 'state', 'postcode'];
$results = [];
foreach (array_slice($items, 0, 5) as $item) {
    if (!isset($item['lat'], $item['lon'], $item['display_name'])) {
        continue;
    }
    $results[] = [
        'display_name' => mb_substr((string) $item['display_name'], 0, 300),
        'lat'          => (string) (float) $item['lat'],
        'lon'          => (string) (float) $item['lon'],
        'address'      => array_intersect_key((array) ($item['address'] ?? []), array_flip($keep)),
    ];
}
$cache[$cacheKey] = $results;
$_SESSION['geocode_cache'] = array_slice($cache, -20, null, true);
json_response(true, '', ['results' => $results]);
