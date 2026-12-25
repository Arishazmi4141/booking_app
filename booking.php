<?php
/**
 * Booking wizard (CLAUDE.md §5.1): 1 Service → 2 Date → 3 Time → 4 Location → 5 Review & confirm, on one page.
 * Login required; guests are sent to login and come back here (intended URL). booking.php?provider=ID[&service=ID][&date=Y-m-d]
 * The page only shows choices — every rule is checked again by ajax/create-booking.php (create_booking()).
 * Needs JavaScript (js/booking.js); a <noscript> notice explains this.
 */
require_once __DIR__ . '/config/config.php';
require_customer();

$provider = find_visible_provider(int_param('provider'));
if (!$provider) {
    not_found();
}
$pid = (int) $provider['id'];
$services = provider_active_services($pid);
$branches = active_company_locations();
$addresses = $db->getAllData('SELECT * FROM customer_addresses WHERE customer_id = ? ORDER BY is_default DESC, id DESC', [customer_id()]) ?: [];
$rules = booking_rules();
$cutoff = (int) setting('cancellation_cutoff_hours', '6');

$serviceData = [];
foreach ($services as $s) {
    $serviceData[(string) $s['service_id']] = ['name' => $s['name'], 'price' => money($s['price']), 'duration' => duration_text((int) $s['duration_min'])];
}
$branchData = [];
foreach ($branches as $b) {
    $branchData[(string) $b['id']] = ['name' => $b['name'], 'text' => company_location_text($b),
        'lat' => $b['latitude'] !== null ? (float) $b['latitude'] : null, 'lng' => $b['longitude'] !== null ? (float) $b['longitude'] : null];
}
$preService = int_param('service');
$preDate = booking_date_allowed(get('date')) ? get('date') : '';

$pageTitle = 'Book ' . $provider['display_name'];
$noIndex = true;
$extraCss = ['libs/leaflet/leaflet.css'];
$extraJs = ['libs/leaflet/leaflet.js', 'js/map-picker.js', 'js/booking.js'];
$pageData = [
    'providerId' => $pid,
    'services'   => $serviceData,
    'branches'   => $branchData,
    'preService' => isset($serviceData[(string) $preService]) ? (string) $preService : (count($serviceData) === 1 ? (string) array_key_first($serviceData) : ''),
    'preDate'    => $preDate,
    'windowDays' => $rules['window'],
    'urls'       => ['dates' => url('ajax/get-available-dates.php'), 'slots' => url('ajax/get-slots.php'), 'create' => url('ajax/create-booking.php')],
];
include __DIR__ . '/include/header.php';
?>
<section class="page-head">
    <div class="container">
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="<?= e(url('providers.php?category=' . urlencode($provider['category_slug']))) ?>"><?= e($provider['category_name']) ?></a>
            <span aria-hidden="true">/</span>
            <a href="<?= e(url('provider.php?slug=' . urlencode($provider['slug']))) ?>"><?= e($provider['display_name']) ?></a>
            <span aria-hidden="true">/</span>
            <span aria-current="page">Book</span>
        </nav>
        <h1>Book <?= e($provider['display_name']) ?></h1>
    </div>
</section>

<section class="section pt-0">
    <div class="container">
        <noscript>
            <div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div class="alert-body">Booking needs JavaScript to show the free times. Please turn it on and reload the page.</div></div>
        </noscript>

        <?php if (!$services): ?>
        <div class="empty-state card">
            <div class="empty-icon"><i class="fa-regular fa-calendar-xmark" aria-hidden="true"></i></div>
            <h3>No bookable services yet</h3>
            <p><?= e($provider['display_name']) ?> has no services that can be booked at the moment. Please check back soon.</p>
            <a class="btn btn-outline" href="<?= e(url('providers.php?category=' . urlencode($provider['category_slug']))) ?>">Browse other companions</a>
        </div>
        <?php else: ?>
        <ol class="stepper" aria-label="Booking progress" data-stepper>
            <li data-step-label="service">Service</li><li data-step-label="date">Date</li><li data-step-label="time">Time</li><li data-step-label="location">Location</li><li data-step-label="review">Review</li>
        </ol>

        <form class="layout-sidebar" id="booking-form" method="post" data-booking-form novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="provider_id" value="<?= (int) $pid ?>">
            <input type="hidden" name="date" value="" data-field-date>
            <input type="hidden" name="time" value="" data-field-time>

            <div class="booking-panel">
                <!-- 1. Service -->
                <section data-step="service" aria-labelledby="h-service">
                    <h2 id="h-service" tabindex="-1">Choose a service</h2>
                    <div class="option-list" role="radiogroup" aria-labelledby="h-service">
                        <?php foreach ($services as $s): ?>
                        <label class="option-card">
                            <input type="radio" name="service_id" value="<?= (int) $s['service_id'] ?>">
                            <span class="option-icon"><i class="fa-regular fa-clock" aria-hidden="true"></i></span>
                            <span class="option-text"><strong><?= e($s['name']) ?></strong><span><?= e(duration_text((int) $s['duration_min'])) ?><?= $s['description'] ? ' · ' . e(str_limit($s['description'], 90)) : '' ?></span></span>
                            <span class="option-end price"><?= e(money($s['price'])) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="step-actions">
                        <a class="btn btn-ghost" href="<?= e(url('provider.php?slug=' . urlencode($provider['slug']))) ?>">Back to profile</a>
                        <button class="btn btn-primary" type="button" data-next>Continue</button>
                    </div>
                </section>

                <!-- 2. Date -->
                <section data-step="date" aria-labelledby="h-date" hidden>
                    <h2 id="h-date" tabindex="-1">Pick a date</h2>
                    <p class="text-sm text-muted">Dates with free times in the next <?= (int) $rules['window'] ?> days. Crossed-out dates are fully booked or unavailable.</p>
                    <div class="date-strip" role="group" aria-label="Available dates" data-dates></div>
                    <div class="alert alert-info mt-3" data-dates-empty hidden><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div class="alert-body">There are no free times for this service in the next <?= (int) $rules['window'] ?> days. Try another service, or another companion.</div></div>
                    <div class="step-actions">
                        <button class="btn btn-ghost" type="button" data-back>Back</button>
                        <button class="btn btn-primary" type="button" data-next>Continue</button>
                    </div>
                </section>

                <!-- 3. Time -->
                <section data-step="time" aria-labelledby="h-time" hidden>
                    <h2 id="h-time" tabindex="-1">Choose a time</h2>
                    <p class="text-sm text-muted" data-time-date></p>
                    <div data-slots aria-live="polite"></div>
                    <div class="slot-legend"><span><i></i> Available</span><span><i class="lg-selected"></i> Selected</span><span><i class="lg-unavailable"></i> Unavailable</span></div>
                    <div class="step-actions">
                        <button class="btn btn-ghost" type="button" data-back>Back</button>
                        <button class="btn btn-primary" type="button" data-next>Continue</button>
                    </div>
                </section>

                <!-- 4. Location -->
                <section data-step="location" aria-labelledby="h-location" hidden>
                    <h2 id="h-location" tabindex="-1">Where should you meet?</h2>
                    <div class="option-list" role="radiogroup" aria-labelledby="h-location">
                        <label class="option-card">
                            <input type="radio" name="location_type" value="customer" checked>
                            <span class="option-icon"><i class="fa-solid fa-house-chimney" aria-hidden="true"></i></span>
                            <span class="option-text"><strong>My location</strong><span>A saved address or a new one — search or pin it on the map</span></span>
                        </label>
                        <?php if ($branches): ?>
                        <label class="option-card">
                            <input type="radio" name="location_type" value="company">
                            <span class="option-icon"><i class="fa-solid fa-building" aria-hidden="true"></i></span>
                            <span class="option-text"><strong>Our location</strong><span><?= count($branches) === 1 ? 'Meet at our branch' : 'Meet at one of our ' . count($branches) . ' branches' ?> — no address needed</span></span>
                        </label>
                        <?php endif; ?>
                    </div>

                    <div class="location-panel" data-location-panel="customer">
                        <?php if ($addresses): ?>
                        <h3 class="h4 mt-5">Your addresses</h3>
                        <div class="option-list">
                            <?php foreach ($addresses as $i => $a): ?>
                            <label class="option-card">
                                <input type="radio" name="address_id" value="<?= (int) $a['id'] ?>"<?= $i === 0 ? ' checked' : '' ?> data-address-text="<?= e(address_one_line($a)) ?>">
                                <span class="option-icon"><i class="fa-solid fa-location-dot" aria-hidden="true"></i></span>
                                <span class="option-text"><strong><?= e($a['label']) ?><?= $a['is_default'] ? ' · Default' : '' ?></strong><span><?= e(address_one_line($a)) ?></span></span>
                            </label>
                            <?php endforeach; ?>
                            <label class="option-card">
                                <input type="radio" name="address_id" value="">
                                <span class="option-icon"><i class="fa-solid fa-plus" aria-hidden="true"></i></span>
                                <span class="option-text"><strong>A new address</strong><span>Enter it below</span></span>
                            </label>
                        </div>
                        <?php else: ?>
                        <input type="hidden" name="address_id" value="">
                        <?php endif; ?>

                        <div class="new-address mt-5" data-new-address<?= $addresses ? ' hidden' : '' ?>>
                            <input type="hidden" id="latitude" name="latitude" value="">
                            <input type="hidden" id="longitude" name="longitude" value="">
                            <div class="form-group" data-map-picker data-lat-input="#latitude" data-lng-input="#longitude" data-country="in"
                                 data-geocode-url="<?= e(url('ajax/geocode.php')) ?>"
                                 data-fill='{"address":"#address_line","city":"#city","state":"#state","postcode":"#postal_code"}'>
                                <label class="form-label" for="map-query">Find the place on the map</label>
                                <div class="map-search">
                                    <input class="form-control" id="map-query" type="search" data-map-query placeholder="Search an address, area or landmark" autocomplete="off">
                                    <button class="btn btn-outline" type="button" data-map-search><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Search</button>
                                    <button class="btn btn-ghost" type="button" data-map-locate><i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i> My location</button>
                                </div>
                                <ul class="map-results" data-map-results aria-live="polite"></ul>
                                <div class="map-picker" data-map></div>
                                <div class="form-help">Optional, but it helps the companion find you. Click the map or drag the pin to the exact entrance.</div>
                                <div class="form-error" data-error-for="map" hidden></div>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="address_line">House / flat, building, street <span class="req">*</span></label>
                                <input class="form-control" id="address_line" name="address_line" maxlength="255" autocomplete="street-address">
                                <div class="form-error" data-error-for="address_line" hidden></div>
                            </div>
                            <div class="form-row">
                                <div class="form-group">
                                    <label class="form-label" for="landmark">Landmark</label>
                                    <input class="form-control" id="landmark" name="landmark" maxlength="150">
                                    <div class="form-error" data-error-for="landmark" hidden></div>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="postal_code">PIN code</label>
                                    <input class="form-control" id="postal_code" name="postal_code" maxlength="12" inputmode="numeric" autocomplete="postal-code">
                                    <div class="form-error" data-error-for="postal_code" hidden></div>
                                </div>
                            </div>
                            <div class="form-row">
                                <div class="form-group">
                                    <label class="form-label" for="city">City <span class="req">*</span></label>
                                    <input class="form-control" id="city" name="city" maxlength="100" autocomplete="address-level2">
                                    <div class="form-error" data-error-for="city" hidden></div>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="state">State</label>
                                    <input class="form-control" id="state" name="state" maxlength="100" autocomplete="address-level1">
                                    <div class="form-error" data-error-for="state" hidden></div>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="instructions">Directions for the companion</label>
                                <textarea class="form-control" id="instructions" name="instructions" rows="2" maxlength="500" placeholder="e.g. Gate 2, ask for me at reception"></textarea>
                                <div class="form-error" data-error-for="instructions" hidden></div>
                            </div>
                            <?php if (count($addresses) < CUSTOMER_MAX_ADDRESSES): ?>
                            <div class="form-row">
                                <div class="form-group">
                                    <label class="check"><input type="checkbox" name="save_address" value="1" checked> Save this address for next time</label>
                                </div>
                                <div class="form-group">
                                    <label class="form-label sr-only" for="label">Address label</label>
                                    <input class="form-control" id="label" name="label" maxlength="50" value="Home" list="label-options" placeholder="Label, e.g. Home">
                                    <datalist id="label-options"><option value="Home"><option value="Work"><option value="Hotel"><option value="Other"></datalist>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($branches): ?>
                    <div class="location-panel" data-location-panel="company" hidden>
                        <h3 class="h4 mt-5">Choose a branch</h3>
                        <div class="option-list">
                            <?php foreach ($branches as $i => $b): ?>
                            <label class="option-card">
                                <input type="radio" name="company_location_id" value="<?= (int) $b['id'] ?>"<?= $i === 0 ? ' checked' : '' ?>>
                                <span class="option-icon"><i class="fa-solid fa-building" aria-hidden="true"></i></span>
                                <span class="option-text"><strong><?= e($b['name']) ?><?= $b['is_default'] ? ' · Main branch' : '' ?></strong><span><?= e(implode(', ', array_filter([$b['address_line'], $b['city'], $b['state'], $b['postal_code']]))) ?></span></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="map-box map-box-sm mt-3" data-branch-map aria-label="Map of the selected branch"></div>
                        <p class="text-xs text-muted mt-2 mb-0" data-branch-nomap hidden>No map position saved for this branch.</p>
                    </div>
                    <?php endif; ?>

                    <div class="step-actions">
                        <button class="btn btn-ghost" type="button" data-back>Back</button>
                        <button class="btn btn-primary" type="button" data-next>Continue</button>
                    </div>
                </section>

                <!-- 5. Review -->
                <section data-step="review" aria-labelledby="h-review" hidden>
                    <h2 id="h-review" tabindex="-1">Review &amp; confirm</h2>
                    <ul class="summary-list review-list p-0" data-review></ul>
                    <div class="alert alert-warning mt-4"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                        <div class="alert-body"><strong>Cancellation policy</strong>You can cancel free of charge in <em>My bookings</em> up to <?= (int) $cutoff ?> hours before the start time.<?= setting('auto_confirm_bookings', '0') === '1' ? '' : ' Your booking is confirmed by our team — you will see the status change in your account.' ?></div>
                    </div>
                    <div class="form-group mt-4">
                        <label class="form-label" for="customer_note">Note for us <span class="text-muted text-xs">(optional)</span></label>
                        <textarea class="form-control" id="customer_note" name="customer_note" rows="3" maxlength="500" placeholder="Anything we should know?"></textarea>
                        <div class="form-error" data-error-for="customer_note" hidden></div>
                    </div>
                    <div class="form-group">
                        <label class="check"><input type="checkbox" name="consent" value="1" id="consent"> <span>I confirm I am <?= minimum_age() ?> or older and agree to the <a href="<?= e(url('page.php?slug=terms')) ?>" target="_blank" rel="noopener">Terms</a> and <a href="<?= e(url('page.php?slug=safety')) ?>" target="_blank" rel="noopener">Code of Conduct</a>. I understand only lawful, non-explicit companionship can be booked.</span></label>
                        <div class="form-error" data-error-for="consent" hidden></div>
                    </div>
                    <div class="step-actions">
                        <button class="btn btn-ghost" type="button" data-back>Back</button>
                        <button class="btn btn-primary btn-lg" type="submit" data-submit><i class="fa-solid fa-check" aria-hidden="true"></i> Confirm booking</button>
                    </div>
                </section>
            </div>

            <aside class="sticky">
                <div class="summary-card">
                    <div class="summary-head">
                        <img src="<?= e(upload_url($provider['photo'])) ?>" alt="" width="56" height="56">
                        <div><strong><?= e($provider['display_name']) ?></strong><span class="text-xs text-muted"><?= e($provider['category_name']) ?><?= $provider['city'] ? ' · ' . e($provider['city']) : '' ?></span></div>
                    </div>
                    <ul class="summary-list">
                        <li><span>Service</span><span data-sum="service">—</span></li>
                        <li><span>Duration</span><span data-sum="duration">—</span></li>
                        <li><span>Date</span><span data-sum="date">—</span></li>
                        <li><span>Time</span><span data-sum="time">—</span></li>
                        <li><span>Location</span><span data-sum="location">—</span></li>
                    </ul>
                    <div class="summary-total"><span class="fw-600">Total</span><span class="price" data-sum="price">—</span></div>
                </div>
                <p class="text-xs text-muted mt-3"><i class="fa-solid fa-lock" aria-hidden="true"></i> Your address is only shared with our team and the companion for this booking.</p>
            </aside>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
