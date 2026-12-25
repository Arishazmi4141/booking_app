<?php
/**
 * Booking engine — part 1: time slots (CLAUDE.md §7.3). Loaded automatically by config/config.php.
 * Part 2 (Phase 9): customer create / cancel (§7.4 double-booking protection). Part 3 (Phase 10): admin actions.
 *
 * How slots are built for provider P, service duration D and date X:
 *   1. X must be between today and today + (booking_window_days − 1), and P must be publicly visible.
 *   2. Working hours = P's active weekly hours for that weekday.
 *   3. Candidate start times every slot_interval_min from each working-hours start, while start + D <= end.
 *      (The grid stays aligned to the working-hours start, e.g. 10:00, 10:30 … — not to the end of a time-off.)
 *   4. Dropped: candidates that overlap a time-off entry, and candidates earlier than now + min_lead_time_hours.
 *   5. Marked unavailable (still returned, shown disabled): candidates that clash with a pending/confirmed booking,
 *      including booking_buffer_min on both sides:  existing.start < new.end + buffer  AND  existing.end > new.start − buffer.
 *
 * All times are Asia/Kolkata (no daylight saving, so "date + minutes" is always exact).
 * Functions take an optional $nowTs (Unix time) and $rules so tests can use a fixed clock and fixed settings.
 */

const BOOKING_STATUSES = ['pending', 'confirmed', 'completed', 'cancelled', 'no_show'];
const ACTIVE_BOOKING_STATUSES = ['pending', 'confirmed'];   // these block a time slot

/** Booking rules from Settings, clamped to the ranges the admin form allows. */
function booking_rules()
{
    return [
        'interval' => max(5, min(240, (int) setting('slot_interval_min', '30'))),   // minutes between slot starts
        'buffer'   => max(0, min(240, (int) setting('booking_buffer_min', '15'))),  // minutes kept free around bookings
        'lead'     => max(0, min(720, (int) setting('min_lead_time_hours', '2'))),  // hours of notice needed
        'window'   => max(1, min(365, (int) setting('booking_window_days', '30'))), // how many days can be booked (incl. today)
    ];
}

/** The bookable dates as ['from' => 'Y-m-d', 'to' => 'Y-m-d'] (today … today + window − 1). */
function booking_date_range(?array $rules = null, $nowTs = null)
{
    $rules = $rules ?? booking_rules();
    $nowTs = $nowTs ?? time();
    $today = date('Y-m-d', $nowTs);
    return ['from' => $today, 'to' => date('Y-m-d', strtotime($today . ' +' . ($rules['window'] - 1) . ' days'))];
}

/** True if $date (Y-m-d) is a real date inside the booking window. */
function booking_date_allowed($date, ?array $rules = null, $nowTs = null)
{
    if (!is_string($date) || !valid_date($date)) {
        return false;
    }
    $range = booking_date_range($rules, $nowTs);
    return $date >= $range['from'] && $date <= $range['to'];
}

/** "09:30:00" → 570 (minutes after midnight). */
function time_to_minutes($time)
{
    $parts = explode(':', (string) $time);
    return (int) ($parts[0] ?? 0) * 60 + (int) ($parts[1] ?? 0);
}

/**
 * Everything slot generation needs for one provider and a date range — 3 queries:
 *   'hours'    => [weekday 0-6 => [[startMin, endMin], …]]   active weekly hours, sorted
 *   'time_off' => ['Y-m-d' => [[startMin, endMin], …]]       whole day = [0, 1440]
 *   'bookings' => [[startTs, endTs], …]                      pending/confirmed bookings near the range
 * $excludeBookingId: leave one booking out (rescheduling a booking must not clash with itself).
 */
function provider_schedule($providerId, $fromDate, $toDate, $bufferMin, $excludeBookingId = 0)
{
    global $db;
    $schedule = ['hours' => [], 'time_off' => [], 'bookings' => []];

    $rows = $db->getAllData(
        "SELECT day_of_week, start_time, end_time FROM provider_availability
         WHERE provider_id = ? AND status = 'active' ORDER BY day_of_week, start_time",
        [$providerId]
    ) ?: [];
    foreach ($rows as $r) {
        $schedule['hours'][(int) $r['day_of_week']][] = [time_to_minutes($r['start_time']), time_to_minutes($r['end_time'])];
    }

    $rows = $db->getAllData(
        'SELECT off_date, start_time, end_time FROM provider_time_off WHERE provider_id = ? AND off_date BETWEEN ? AND ?',
        [$providerId, $fromDate, $toDate]
    ) ?: [];
    foreach ($rows as $r) {
        $schedule['time_off'][$r['off_date']][] = $r['start_time'] === null
            ? [0, 1440]
            : [time_to_minutes($r['start_time']), time_to_minutes($r['end_time'])];
    }

    // Any active booking that could touch the range once the buffer is added on both sides.
    $from = date('Y-m-d H:i:s', strtotime($fromDate . ' 00:00:00') - $bufferMin * 60);
    $to = date('Y-m-d H:i:s', strtotime($toDate . ' 00:00:00 +1 day') + $bufferMin * 60);
    $rows = $db->getAllData(
        "SELECT start_at, end_at FROM bookings
         WHERE provider_id = ? AND status IN ('pending', 'confirmed') AND start_at < ? AND end_at > ? AND id <> ?",
        [$providerId, $to, $from, (int) $excludeBookingId]
    ) ?: [];
    foreach ($rows as $r) {
        $schedule['bookings'][] = [strtotime($r['start_at']), strtotime($r['end_at'])];
    }
    return $schedule;
}

/**
 * Pure slot builder (no database): the slots of one date from a provider_schedule() result.
 * Returns a list of ['time' => '10:30', 'label' => '10:30 AM', 'start_at' => 'Y-m-d H:i:s', 'end_at' => …, 'available' => bool].
 */
function build_slots($date, $durationMin, array $schedule, array $rules, $nowTs)
{
    $durationMin = (int) $durationMin;
    if ($durationMin < 1) {
        return [];
    }
    $dayStart = strtotime($date . ' 00:00:00');
    $weekday = (int) date('w', $dayStart);
    $earliest = $nowTs + $rules['lead'] * 3600;
    $buffer = $rules['buffer'] * 60;
    $timeOff = $schedule['time_off'][$date] ?? [];

    $slots = [];
    foreach ($schedule['hours'][$weekday] ?? [] as [$winStart, $winEnd]) {
        for ($m = $winStart; $m + $durationMin <= $winEnd; $m += $rules['interval']) {
            $start = $dayStart + $m * 60;
            $end = $start + $durationMin * 60;
            if ($start < $earliest) {
                continue;                                     // too soon (minimum notice)
            }
            foreach ($timeOff as [$offStart, $offEnd]) {
                if ($offStart < $m + $durationMin && $offEnd > $m) {
                    continue 2;                               // provider is off during this slot
                }
            }
            $available = true;
            foreach ($schedule['bookings'] as [$bStart, $bEnd]) {
                if ($bStart < $end + $buffer && $bEnd > $start - $buffer) {
                    $available = false;                       // clashes with a booking (incl. buffer)
                    break;
                }
            }
            $key = date('H:i', $start);
            $slots[$key] = [
                'time'      => $key,
                'label'     => date('g:i A', $start),
                'start_at'  => date('Y-m-d H:i:s', $start),
                'end_at'    => date('Y-m-d H:i:s', $end),
                'available' => $available,
            ];
        }
    }
    ksort($slots);
    return array_values($slots);
}

/** The publicly visible provider with this id (with category), or null. Visibility = visible_providers_sql(). */
function find_visible_provider($providerId)
{
    global $db;
    $row = $db->getData(
        'SELECT p.*, c.name AS category_name, c.slug AS category_slug FROM providers p
         JOIN categories c ON c.id = p.category_id AND c.status = \'active\'
         WHERE p.id = ? AND ' . visible_providers_sql('p'),
        [(int) $providerId]
    );
    return $row ?: null;
}

/** Same as find_visible_provider() but by URL slug. */
function find_visible_provider_by_slug($slug)
{
    global $db;
    if (!is_string($slug) || !preg_match('/^[a-z0-9-]{1,120}$/', $slug)) {
        return null;
    }
    $row = $db->getData(
        'SELECT p.*, c.name AS category_name, c.slug AS category_slug FROM providers p
         JOIN categories c ON c.id = p.category_id AND c.status = \'active\'
         WHERE p.slug = ? AND ' . visible_providers_sql('p'),
        [$slug]
    );
    return $row ?: null;
}

/** A provider's bookable services (provider service AND master service active), cheapest first. */
function provider_active_services($providerId)
{
    global $db;
    return $db->getAllData(
        "SELECT ps.id, ps.service_id, ps.price, ps.duration_min, s.name, s.slug, s.description
         FROM provider_services ps JOIN services s ON s.id = ps.service_id
         WHERE ps.provider_id = ? AND ps.status = 'active' AND s.status = 'active'
         ORDER BY ps.price, s.sort_order, s.name",
        [(int) $providerId]
    ) ?: [];
}

/** Slots of one date for a visible provider ([] if the date or provider is not bookable). */
function provider_slots($providerId, $durationMin, $date, $nowTs = null, ?array $rules = null)
{
    $rules = $rules ?? booking_rules();
    $nowTs = $nowTs ?? time();
    if (!booking_date_allowed($date, $rules, $nowTs) || !find_visible_provider($providerId)) {
        return [];
    }
    $schedule = provider_schedule((int) $providerId, $date, $date, $rules['buffer']);
    return build_slots($date, $durationMin, $schedule, $rules, $nowTs);
}

/**
 * Free-slot count per date for the next $days days (default: the whole booking window), e.g. ['2026-12-18' => 4, …].
 * Every date in the range is listed (0 = nothing free). Returns [] if the provider is not visible.
 */
function provider_free_days($providerId, $durationMin, $days = null, $nowTs = null, ?array $rules = null)
{
    $rules = $rules ?? booking_rules();
    $nowTs = $nowTs ?? time();
    if (!find_visible_provider($providerId)) {
        return [];
    }
    $range = booking_date_range($rules, $nowTs);
    $count = $days === null ? $rules['window'] : max(1, min((int) $days, $rules['window']));
    $to = date('Y-m-d', strtotime($range['from'] . ' +' . ($count - 1) . ' days'));
    $schedule = provider_schedule((int) $providerId, $range['from'], $to, $rules['buffer']);

    $result = [];
    for ($i = 0; $i < $count; $i++) {
        $date = date('Y-m-d', strtotime($range['from'] . ' +' . $i . ' days'));
        $free = 0;
        foreach (build_slots($date, $durationMin, $schedule, $rules, $nowTs) as $slot) {
            $free += $slot['available'] ? 1 : 0;
        }
        $result[$date] = $free;
    }
    return $result;
}

/** First date (Y-m-d) inside the booking window with a free slot, or null. */
function provider_next_free_date($providerId, $durationMin, $nowTs = null, ?array $rules = null)
{
    foreach (provider_free_days($providerId, $durationMin, null, $nowTs, $rules) as $date => $free) {
        if ($free > 0) {
            return $date;
        }
    }
    return null;
}

/* =============================================================================
 * Part 2 (Phase 9): create and cancel bookings — CLAUDE.md §7.4 double-booking protection.
 *
 * create_booking() runs everything inside ONE transaction (READ COMMITTED, so every read sees the latest committed
 * bookings):
 *   1. lock the customer row, then the provider row (SELECT … FOR UPDATE, always in this order → no deadlocks);
 *      every booking for the same provider (and every booking by the same customer) now waits its turn;
 *   2. re-validate everything: customer active + adult, provider visible, service active for that provider,
 *      the time is one of the generated AVAILABLE slots (same build_slots() the customer saw), the customer has no
 *      overlapping booking, open-booking limit, location;
 *   3. insert; UNIQUE(provider_id, start_at, slot_lock) is the last-line guard (duplicate → "slot just taken");
 *   4. status history (+ saved address) → commit. Any failure → rollback + a friendly message.
 * ===========================================================================*/

const MAX_OPEN_BOOKINGS = 5;   // pending (not yet confirmed) upcoming bookings per customer — stops slot hoarding
const BOOKING_STATUS_LABELS = [
    'pending'   => 'Awaiting confirmation',
    'confirmed' => 'Confirmed',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled',
    'no_show'   => 'No-show',
];
const PAYMENT_STATUS_LABELS = [
    'unpaid'         => 'Unpaid',
    'partially_paid' => 'Partly paid',
    'paid'           => 'Paid',
    'refunded'       => 'Refunded',
];

/** "BK261217-7QXM" — BK + date + 4 unambiguous characters (CLAUDE.md §7.5). */
function generate_booking_code()
{
    return 'BK' . date('ymd') . '-' . random_code(4);
}

/** Status badge HTML for a booking or payment status (raw DB value → status-<value> colours in style.css). */
function booking_status_badge($status, $payment = false)
{
    $labels = $payment ? PAYMENT_STATUS_LABELS : BOOKING_STATUS_LABELS;
    return '<span class="badge badge-dot status-' . e($status) . '">' . e($labels[$status] ?? ucfirst((string) $status)) . '</span>';
}

/** Active company branches, default first. */
function active_company_locations()
{
    global $db;
    return $db->getAllData("SELECT * FROM company_locations WHERE status = 'active' ORDER BY is_default DESC, name") ?: [];
}

/** One-line address of a company branch. */
function company_location_text(array $l)
{
    return $l['name'] . ' — ' . implode(', ', array_filter([$l['address_line'], $l['city'], $l['state'], $l['postal_code']], fn($p) => (string) $p !== ''));
}

/** A failed create/cancel result. $step = wizard step to send the customer back to. */
function booking_error($message, $status = 422, $step = null, array $fields = [])
{
    return ['ok' => false, 'message' => $message, 'status' => $status, 'step' => $step, 'fields' => $fields];
}

/**
 * Create a booking for a customer. $in = request values:
 *   provider_id, service_id, date (Y-m-d), time (H:i), location_type (customer|company),
 *   address_id (saved address) OR new address fields (see ADDRESS_FIELDS) + save_address=1,
 *   company_location_id, customer_note, consent=1.
 * Returns ['ok' => true, 'booking' => [id, booking_code, status]] or booking_error(...).
 */
function create_booking($customerId, array $in)
{
    global $db;
    $customerId = (int) $customerId;
    $str = fn($k) => isset($in[$k]) && is_scalar($in[$k]) ? trim((string) $in[$k]) : '';
    $int = fn($k) => ctype_digit($str($k)) ? (int) $str($k) : 0;

    // ---- 1. Cheap checks before taking any lock ----------------------------------------------------------------
    $providerId = $int('provider_id');
    $serviceId = $int('service_id');
    $date = $str('date');
    $time = $str('time');
    $locationType = $str('location_type');
    $note = $str('customer_note');

    if ($str('consent') !== '1') {
        return booking_error('Please confirm that you are ' . minimum_age() . '+ and agree to the Code of Conduct.', 422, 'review', ['consent' => 'Required.']);
    }
    if (!$providerId || !$serviceId) {
        return booking_error('Please choose a service.', 422, 'service');
    }
    if (!valid_date($date)) {
        return booking_error('Please choose a date.', 422, 'date');
    }
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
        return booking_error('Please choose a time.', 422, 'time');
    }
    if (!in_array($locationType, ['customer', 'company'], true)) {
        return booking_error('Please choose where you would like to meet.', 422, 'location');
    }
    if (mb_strlen($note) > 500) {
        return booking_error('Your note can be at most 500 characters.', 422, 'review', ['customer_note' => 'Max 500 characters.']);
    }

    // Location (validated now; the saved address is re-read inside the transaction).
    $newAddress = null;
    $addressId = 0;
    $companyId = 0;
    if ($locationType === 'company') {
        $companyId = $int('company_location_id');
        if (!$companyId) {
            return booking_error('Please choose one of our locations.', 422, 'location');
        }
    } else {
        $addressId = $int('address_id');
        if (!$addressId) {
            $newAddress = address_input($in);
            $errors = validate_address($newAddress);
            if ($errors) {
                return booking_error($errors['map'] ?? 'Please complete the address.', 422, 'location', $errors);
            }
        }
    }

    $rules = booking_rules();
    if (!booking_date_allowed($date, $rules)) {
        return booking_error('That date can no longer be booked. Please choose another date.', 422, 'date');
    }

    // ---- 2. Transaction ----------------------------------------------------------------------------------------
    $db->execute('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');   // applies to the next transaction only
    if (!$db->startTransaction()) {
        return booking_error('Sorry, we could not save your booking. Please try again.', 500);
    }
    $fail = function ($result) use ($db) {
        $db->rollbackTransaction();
        return $result;
    };

    $customer = $db->getData('SELECT id, full_name, email, date_of_birth, status FROM customers WHERE id = ? FOR UPDATE', [$customerId]);
    if (!$customer || $customer['status'] !== 'active') {
        return $fail(booking_error('Your account cannot make bookings. Please contact us.', 403));
    }
    if (!is_adult($customer['date_of_birth'], minimum_age())) {
        return $fail(booking_error('Bookings are only for customers aged ' . minimum_age() . ' or older.', 403));
    }

    $provider = $db->getData('SELECT p.id, p.display_name FROM providers p WHERE p.id = ? AND ' . visible_providers_sql('p') . ' FOR UPDATE', [$providerId]);
    if (!$provider) {
        return $fail(booking_error('This companion is not available for booking any more.', 422, 'service'));
    }

    $service = $db->getData(
        "SELECT ps.price, ps.duration_min, s.id AS service_id, s.name FROM provider_services ps JOIN services s ON s.id = ps.service_id
         WHERE ps.provider_id = ? AND ps.service_id = ? AND ps.status = 'active' AND s.status = 'active'",
        [$providerId, $serviceId]
    );
    if (!$service) {
        return $fail(booking_error('This service is not available. Please choose another one.', 422, 'service'));
    }

    // The time must be one of the generated slots AND still free (same rules the customer saw).
    $schedule = provider_schedule($providerId, $date, $date, $rules['buffer']);
    $slot = null;
    foreach (build_slots($date, (int) $service['duration_min'], $schedule, $rules, time()) as $s) {
        if ($s['time'] === $time) {
            $slot = $s;
        }
    }
    if (!$slot) {
        return $fail(booking_error('That time is not available. Please choose another time.', 422, 'time'));
    }
    if (!$slot['available']) {
        return $fail(booking_error('Sorry, that time was just taken. Please choose another time.', 409, 'time'));
    }

    $clash = (int) $db->getValue(
        "SELECT COUNT(*) FROM bookings WHERE customer_id = ? AND status IN ('pending', 'confirmed') AND start_at < ? AND end_at > ?",
        [$customerId, $slot['end_at'], $slot['start_at']]
    );
    if ($clash) {
        return $fail(booking_error('You already have a booking at that time. Please choose another time.', 409, 'time'));
    }
    $open = (int) $db->getValue("SELECT COUNT(*) FROM bookings WHERE customer_id = ? AND status = 'pending' AND start_at >= NOW()", [$customerId]);
    if ($open >= MAX_OPEN_BOOKINGS) {
        return $fail(booking_error('You have ' . MAX_OPEN_BOOKINGS . ' bookings waiting for confirmation. Please wait until they are confirmed, or cancel one.', 422, 'review'));
    }

    // Location snapshot.
    $loc = ['company_location_id' => null, 'customer_address_id' => null, 'address_text' => '', 'latitude' => null, 'longitude' => null, 'instructions' => null];
    if ($locationType === 'company') {
        $branch = $db->getData("SELECT * FROM company_locations WHERE id = ? AND status = 'active'", [$companyId]);
        if (!$branch) {
            return $fail(booking_error('That location is not available. Please choose another one.', 422, 'location'));
        }
        $loc = ['company_location_id' => (int) $branch['id'], 'customer_address_id' => null, 'address_text' => company_location_text($branch),
            'latitude' => $branch['latitude'], 'longitude' => $branch['longitude'], 'instructions' => null];
    } elseif ($addressId) {
        $saved = $db->getData('SELECT * FROM customer_addresses WHERE id = ? AND customer_id = ?', [$addressId, $customerId]);
        if (!$saved) {
            return $fail(booking_error('Please choose one of your saved addresses.', 422, 'location'));
        }
        $loc = ['company_location_id' => null, 'customer_address_id' => (int) $saved['id'], 'address_text' => address_one_line($saved),
            'latitude' => $saved['latitude'], 'longitude' => $saved['longitude'], 'instructions' => $saved['instructions']];
    } else {
        $v = address_db_values($newAddress);
        $loc = ['company_location_id' => null, 'customer_address_id' => null, 'address_text' => address_one_line($v),
            'latitude' => $v['latitude'], 'longitude' => $v['longitude'], 'instructions' => $v['instructions']];
        $count = (int) $db->getValue('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ?', [$customerId]);
        if ($str('save_address') === '1' && $count < CUSTOMER_MAX_ADDRESSES) {
            $newId = $db->insertData(
                'INSERT INTO customer_addresses (customer_id, label, address_line, landmark, city, state, postal_code, latitude, longitude, instructions, is_default)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$customerId, $v['label'], $v['address_line'], $v['landmark'], $v['city'], $v['state'], $v['postal_code'],
                 $v['latitude'], $v['longitude'], $v['instructions'], $count === 0 ? 1 : 0]
            );
            if (!$newId) {
                return $fail(booking_error('Sorry, we could not save your booking. Please try again.', 500));
            }
            $loc['customer_address_id'] = (int) $newId;
        }
    }
    $loc['address_text'] = mb_substr($loc['address_text'], 0, 500);

    // Insert (retry only if the random booking code already exists).
    $status = setting('auto_confirm_bookings', '0') === '1' ? 'confirmed' : 'pending';
    $bookingId = false;
    for ($try = 0; $try < 5 && !$bookingId; $try++) {
        $code = generate_booking_code();
        $bookingId = $db->insertData(
            'INSERT INTO bookings (booking_code, customer_id, provider_id, service_id, service_name, duration_min, start_at, end_at,
                location_type, company_location_id, customer_address_id, address_text, latitude, longitude, address_instructions,
                price, total_amount, currency, status, customer_note, confirmed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ' . ($status === 'confirmed' ? 'NOW()' : 'NULL') . ')',
            [$code, $customerId, $providerId, $service['service_id'], $service['name'], $service['duration_min'], $slot['start_at'], $slot['end_at'],
             $locationType, $loc['company_location_id'], $loc['customer_address_id'], $loc['address_text'], $loc['latitude'], $loc['longitude'], $loc['instructions'],
             $service['price'], $service['price'], (string) setting('currency_code', 'INR'), $status, $note !== '' ? $note : null]
        );
        if (!$bookingId && str_contains($db->getError(), 'uq_bookings_provider_slot')) {
            return $fail(booking_error('Sorry, that time was just taken. Please choose another time.', 409, 'time'));
        }
        if (!$bookingId && !str_contains($db->getError(), 'uq_bookings_code')) {
            return $fail(booking_error('Sorry, we could not save your booking. Please try again.', 500));
        }
    }
    if (!$bookingId) {
        return $fail(booking_error('Sorry, we could not save your booking. Please try again.', 500));
    }

    $history = $db->insertData(
        "INSERT INTO booking_status_history (booking_id, action, from_status, to_status, note, changed_by_type, changed_by_id)
         VALUES (?, 'created', NULL, ?, ?, 'customer', ?)",
        [$bookingId, $status, $status === 'confirmed' ? 'Confirmed automatically' : null, $customerId]
    );
    if (!$history || !$db->commitTransaction()) {
        return $fail(booking_error('Sorry, we could not save your booking. Please try again.', 500));
    }

    // ---- 3. After commit: notifications (a failed message never undoes the booking) ----------------------------
    $when = format_date($slot['start_at'], 'D j M Y') . ', ' . format_time($slot['start_at'], 'g:i A');
    $detailsLink = 'booking-details.php?code=' . $code;
    notify_admins('booking_new', 'New booking ' . $code, $customer['full_name'] . ' · ' . $provider['display_name'] . ' · ' . $service['name'] . ' · ' . $when, 'booking-view.php?id=' . (int) $bookingId);
    notify_customer($customerId, 'booking_created', $status === 'confirmed' ? 'Booking confirmed: ' . $code : 'Booking received: ' . $code,
        $provider['display_name'] . ' · ' . $service['name'] . ' · ' . $when, $detailsLink);
    send_mail($customer['email'], ($status === 'confirmed' ? 'Booking confirmed' : 'Booking received') . ' — ' . $code,
        "Hello {$customer['full_name']},\n\n"
        . ($status === 'confirmed' ? "Your booking is confirmed.\n\n" : "We have received your booking. We will confirm it shortly.\n\n")
        . "Booking code: $code\nCompanion: {$provider['display_name']}\nService: {$service['name']} (" . duration_text((int) $service['duration_min']) . ")\n"
        . "When: $when\nWhere: {$loc['address_text']}\nTotal: " . money($service['price']) . "\n\n"
        . "View or cancel your booking: " . absolute_url($detailsLink) . "\n\n"
        . 'Free cancellation up to ' . (int) setting('cancellation_cutoff_hours', '6') . " hours before the start.\n\n"
        . setting('site_name', 'Booking App'));

    return ['ok' => true, 'booking' => ['id' => (int) $bookingId, 'booking_code' => $code, 'status' => $status]];
}

/** One booking of this customer by code (with provider + branch details), or null. Always scoped to the customer. */
function find_customer_booking($customerId, $code)
{
    global $db;
    if (!is_string($code) || !preg_match('/^BK\d{6}-[A-Z0-9]{4}$/', $code)) {
        return null;
    }
    return $db->getData(
        'SELECT b.*, p.display_name, p.slug AS provider_slug, p.photo AS provider_photo, p.city AS provider_city,
                cl.name AS branch_name, cl.phone AS branch_phone
         FROM bookings b JOIN providers p ON p.id = b.provider_id
         LEFT JOIN company_locations cl ON cl.id = b.company_location_id
         WHERE b.booking_code = ? AND b.customer_id = ?',
        [$code, (int) $customerId]
    ) ?: null;
}

/** Can the customer still cancel? Returns [bool, reason-if-not]. Rule: pending/confirmed AND now <= start − cutoff. */
function booking_cancel_check(array $b, $nowTs = null)
{
    $nowTs = $nowTs ?? time();
    if (!in_array($b['status'], ACTIVE_BOOKING_STATUSES, true)) {
        return [false, 'This booking is ' . strtolower(BOOKING_STATUS_LABELS[$b['status']] ?? $b['status']) . '.'];
    }
    $cutoff = (int) setting('cancellation_cutoff_hours', '6');
    if ($nowTs > strtotime($b['start_at']) - $cutoff * 3600) {
        return [false, 'Online cancellation closes ' . $cutoff . ' hours before the start. Please contact us if you cannot make it.'];
    }
    return [true, ''];
}

/** Customer cancels their own booking. Returns ['ok' => true] or booking_error(...). */
function customer_cancel_booking($customerId, $bookingId, $reason = '')
{
    global $db;
    $reason = mb_substr(trim((string) $reason), 0, 500);
    $db->execute('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    if (!$db->startTransaction()) {
        return booking_error('Sorry, the booking could not be cancelled. Please try again.', 500);
    }
    $b = $db->getData(
        'SELECT b.*, p.display_name FROM bookings b JOIN providers p ON p.id = b.provider_id WHERE b.id = ? AND b.customer_id = ? FOR UPDATE',
        [(int) $bookingId, (int) $customerId]
    );
    if (!$b) {
        $db->rollbackTransaction();
        return booking_error('Booking not found.', 404);
    }
    [$allowed, $why] = booking_cancel_check($b);
    if (!$allowed) {
        $db->rollbackTransaction();
        return booking_error($why, 422);
    }
    $ok = $db->updateData(
        "UPDATE bookings SET status = 'cancelled', cancelled_by = 'customer', cancelled_at = NOW(), cancel_reason = ? WHERE id = ?",
        [$reason !== '' ? $reason : null, $b['id']]
    ) && $db->insertData(
        "INSERT INTO booking_status_history (booking_id, action, from_status, to_status, note, changed_by_type, changed_by_id)
         VALUES (?, 'cancelled', ?, 'cancelled', ?, 'customer', ?)",
        [$b['id'], $b['status'], $reason !== '' ? $reason : null, (int) $customerId]
    );
    if (!$ok || !$db->commitTransaction()) {
        $db->rollbackTransaction();
        return booking_error('Sorry, the booking could not be cancelled. Please try again.', 500);
    }

    $when = format_date($b['start_at'], 'D j M Y') . ', ' . format_time($b['start_at'], 'g:i A');
    notify_admins('booking_cancelled', 'Booking cancelled by customer: ' . $b['booking_code'], $b['display_name'] . ' · ' . $b['service_name'] . ' · ' . $when
        . ($reason !== '' ? ' · Reason: ' . $reason : ''), 'booking-view.php?id=' . (int) $b['id']);
    notify_customer($customerId, 'booking_cancelled', 'Booking cancelled: ' . $b['booking_code'], $b['display_name'] . ' · ' . $when, 'booking-details.php?code=' . $b['booking_code']);
    $email = $db->getValue('SELECT email FROM customers WHERE id = ?', [(int) $customerId]);
    if ($email) {
        send_mail($email, 'Booking cancelled — ' . $b['booking_code'],
            "Your booking {$b['booking_code']} with {$b['display_name']} on $when has been cancelled.\n\n" . setting('site_name', 'Booking App'));
    }
    return ['ok' => true];
}

/* =============================================================================
 * Part 3 (Phase 10): admin actions — confirm, cancel, complete, no-show, reschedule (CLAUDE.md §5.2).
 *
 *   pending   → confirmed                       (confirm)
 *   pending | confirmed → cancelled             (cancel — admin may cancel at any time, reason required)
 *   confirmed → completed | no_show             (only once the start time has passed)
 *   pending | confirmed → same status, new time (reschedule — re-validated exactly like a new booking, §7.4)
 * Confirm and reschedule are refused while the provider is not publicly visible (suspended, inactive, unverified…)
 * or the customer is blocked / under age: cancel the booking instead.
 * Every change writes booking_status_history (changed_by_type 'admin') and notifies the customer.
 * The calling page writes admin_activity_log.
 * ===========================================================================*/

const ADMIN_BOOKING_ACTIONS = [
    'confirm'  => ['from' => ['pending'],              'to' => 'confirmed', 'history' => 'confirmed', 'label' => 'Confirm'],
    'cancel'   => ['from' => ['pending', 'confirmed'], 'to' => 'cancelled', 'history' => 'cancelled', 'label' => 'Cancel'],
    'complete' => ['from' => ['confirmed'],            'to' => 'completed', 'history' => 'completed', 'label' => 'Mark completed'],
    'no_show'  => ['from' => ['confirmed'],            'to' => 'no_show',   'history' => 'no_show',   'label' => 'Mark no-show'],
];

/** One booking for the admin panel: customer, provider (with a live/visible flag) and branch details. Null if missing. */
function admin_find_booking($bookingId)
{
    global $db;
    return $db->getData(
        'SELECT b.*, c.full_name, c.email AS customer_email, c.phone AS customer_phone, c.date_of_birth AS customer_dob,
                c.status AS customer_status, c.photo AS customer_photo,
                p.display_name, p.slug AS provider_slug, p.phone AS provider_phone, p.photo AS provider_photo, p.city AS provider_city,
                p.status AS provider_status, p.is_active AS provider_active, (' . visible_providers_sql('p') . ') AS provider_visible,
                cl.name AS branch_name, cl.phone AS branch_phone
         FROM bookings b
         JOIN customers c ON c.id = b.customer_id
         JOIN providers p ON p.id = b.provider_id
         LEFT JOIN company_locations cl ON cl.id = b.company_location_id
         WHERE b.id = ?',
        [(int) $bookingId]
    ) ?: null;
}

/**
 * May an admin run $action (confirm/cancel/complete/no_show/reschedule) on this booking now?
 * $b needs status, start_at, provider_visible, customer_status, customer_dob (admin_find_booking() row).
 * Returns [bool, reason-if-not].
 */
function admin_booking_action_check(array $b, $action, $nowTs = null)
{
    $nowTs = $nowTs ?? time();
    $statusText = strtolower(BOOKING_STATUS_LABELS[$b['status']] ?? $b['status']);
    $from = $action === 'reschedule' ? ACTIVE_BOOKING_STATUSES : (ADMIN_BOOKING_ACTIONS[$action]['from'] ?? null);
    if ($from === null) {
        return [false, 'Unknown action.'];
    }
    if (!in_array($b['status'], $from, true)) {
        $need = implode(' or ', array_map(fn($s) => strtolower(BOOKING_STATUS_LABELS[$s]), $from));
        return [false, 'Only bookings that are ' . $need . ' can be changed this way (this one is ' . $statusText . ').'];
    }
    if (in_array($action, ['confirm', 'reschedule'], true)) {
        if (!(int) $b['provider_visible']) {
            return [false, 'The provider is not live (suspended, inactive or not verified). Cancel the booking instead.'];
        }
        if ($b['customer_status'] !== 'active' || !is_adult($b['customer_dob'], minimum_age())) {
            return [false, 'The customer account is blocked or not eligible. Cancel the booking instead.'];
        }
    }
    if (in_array($action, ['complete', 'no_show'], true) && strtotime($b['start_at']) > $nowTs) {
        return [false, 'This can only be recorded after the booking has started (' . format_datetime($b['start_at']) . ').'];
    }
    return [true, ''];
}

/** "Thu 18 Dec 2026, 10:00 AM" */
function booking_when_text($startAt)
{
    return format_date($startAt, 'D j M Y') . ', ' . format_time($startAt, 'g:i A');
}

/**
 * Change a booking's status as an admin. $note = reason (required for cancel) or optional comment.
 * Returns ['ok' => true, 'booking' => row before the change, 'to' => new status] or booking_error(...).
 */
function admin_update_booking_status($bookingId, $action, $adminId, $note = '')
{
    global $db;
    if (!isset(ADMIN_BOOKING_ACTIONS[$action])) {
        return booking_error('Unknown action.');
    }
    $note = mb_substr(trim((string) $note), 0, 500);
    if ($action === 'cancel' && mb_strlen($note) < 3) {
        return booking_error('Please give a reason for the cancellation (the customer will see it).', 422, null, ['reason' => 'Required.']);
    }
    $to = ADMIN_BOOKING_ACTIONS[$action]['to'];

    $db->execute('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    if (!$db->startTransaction()) {
        return booking_error('The booking could not be updated. Please try again.', 500);
    }
    if (!$db->getValue('SELECT id FROM bookings WHERE id = ? FOR UPDATE', [(int) $bookingId])) {
        $db->rollbackTransaction();
        return booking_error('Booking not found.', 404);
    }
    $b = admin_find_booking($bookingId);   // read after the lock → latest status
    [$allowed, $why] = admin_booking_action_check($b, $action);
    if (!$allowed) {
        $db->rollbackTransaction();
        return booking_error($why, 409);
    }

    $set = ['confirm' => 'confirmed_at = NOW()', 'complete' => 'completed_at = NOW()', 'no_show' => 'completed_at = NULL',
            'cancel' => "cancelled_by = 'admin', cancelled_at = NOW(), cancel_reason = ?"][$action];
    $params = $action === 'cancel' ? [$to, $note, $b['id']] : [$to, $b['id']];
    $ok = $db->updateData("UPDATE bookings SET status = ?, $set WHERE id = ?", $params)
        && $db->insertData(
            "INSERT INTO booking_status_history (booking_id, action, from_status, to_status, note, changed_by_type, changed_by_id)
             VALUES (?, ?, ?, ?, ?, 'admin', ?)",
            [$b['id'], ADMIN_BOOKING_ACTIONS[$action]['history'], $b['status'], $to, $note !== '' ? $note : null, (int) $adminId ?: null]
        );
    if (!$ok || !$db->commitTransaction()) {
        $db->rollbackTransaction();
        return booking_error('The booking could not be updated. Please try again.', 500);
    }

    // Customer messages (after commit).
    $code = $b['booking_code'];
    $when = booking_when_text($b['start_at']);
    $link = 'booking-details.php?code=' . $code;
    $site = setting('site_name', 'Booking App');
    $summary = $b['display_name'] . ' · ' . $b['service_name'] . ' · ' . $when;
    if ($action === 'confirm') {
        notify_customer($b['customer_id'], 'booking_confirmed', 'Booking confirmed: ' . $code, $summary, $link);
        send_mail($b['customer_email'], 'Booking confirmed — ' . $code,
            "Hello {$b['full_name']},\n\nGood news — your booking is confirmed.\n\nBooking code: $code\nCompanion: {$b['display_name']}\n"
            . "Service: {$b['service_name']}\nWhen: $when\nWhere: {$b['address_text']}\n\nDetails: " . absolute_url($link) . "\n\n$site");
    } elseif ($action === 'cancel') {
        notify_customer($b['customer_id'], 'booking_cancelled', 'Booking cancelled: ' . $code, $summary . ' · Reason: ' . $note, $link);
        send_mail($b['customer_email'], 'Booking cancelled — ' . $code,
            "Hello {$b['full_name']},\n\nWe are sorry — your booking $code with {$b['display_name']} on $when has been cancelled by our team.\n\n"
            . "Reason: $note\n\nIf you have any questions, please contact us: " . absolute_url('contact.php') . "\n\n$site");
    } elseif ($action === 'complete') {
        notify_customer($b['customer_id'], 'booking_completed', 'Booking completed: ' . $code, $summary, $link);
    } else {
        notify_customer($b['customer_id'], 'booking_no_show', 'Booking marked as no-show: ' . $code,
            $summary . ' · If you think this is a mistake, please contact us.', $link);
    }
    return ['ok' => true, 'booking' => $b, 'to' => $to];
}

/** Slots of $date for rescheduling booking $b (its own time does not block itself). [] if the date is not bookable. */
function admin_reschedule_slots(array $b, $date, $nowTs = null, ?array $rules = null)
{
    $rules = $rules ?? booking_rules();
    $nowTs = $nowTs ?? time();
    if (!booking_date_allowed($date, $rules, $nowTs)) {
        return [];
    }
    $schedule = provider_schedule((int) $b['provider_id'], $date, $date, $rules['buffer'], (int) $b['id']);
    return build_slots($date, (int) $b['duration_min'], $schedule, $rules, $nowTs);
}

/**
 * Move a pending/confirmed booking to a new date + time (same provider, service, duration, price, location).
 * Same protection as create_booking(): customer row then provider row locked, the new time must be a generated
 * AVAILABLE slot (window, notice, time off, buffer — the booking itself excluded), no customer overlap, unique key.
 * Returns ['ok' => true, 'booking' => row before, 'start_at' => new start] or booking_error(...).
 */
function admin_reschedule_booking($bookingId, $date, $time, $adminId, $note = '')
{
    global $db;
    $note = mb_substr(trim((string) $note), 0, 300);
    if (!is_string($date) || !valid_date($date)) {
        return booking_error('Please choose a date.', 422, null, ['date' => 'Required.']);
    }
    if (!is_string($time) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
        return booking_error('Please choose a new time.', 422, null, ['time' => 'Required.']);
    }
    $rules = booking_rules();
    if (!booking_date_allowed($date, $rules)) {
        return booking_error('That date is outside the booking window.', 422, null, ['date' => 'Not bookable.']);
    }
    $ids = $db->getData('SELECT customer_id, provider_id FROM bookings WHERE id = ?', [(int) $bookingId]);
    if (!$ids) {
        return booking_error('Booking not found.', 404);
    }

    $db->execute('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    if (!$db->startTransaction()) {
        return booking_error('The booking could not be rescheduled. Please try again.', 500);
    }
    $fail = function ($result) use ($db) {
        $db->rollbackTransaction();
        return $result;
    };
    // Same lock order as create_booking(): customer, provider, then the booking itself.
    $db->getValue('SELECT id FROM customers WHERE id = ? FOR UPDATE', [$ids['customer_id']]);
    $db->getValue('SELECT id FROM providers WHERE id = ? FOR UPDATE', [$ids['provider_id']]);
    $db->getValue('SELECT id FROM bookings WHERE id = ? FOR UPDATE', [(int) $bookingId]);
    $b = admin_find_booking($bookingId);
    [$allowed, $why] = admin_booking_action_check($b, 'reschedule');
    if (!$allowed) {
        return $fail(booking_error($why, 409));
    }

    $slot = null;
    foreach (admin_reschedule_slots($b, $date, null, $rules) as $s) {
        if ($s['time'] === $time) {
            $slot = $s;
        }
    }
    if (!$slot) {
        return $fail(booking_error('That time is not one of the provider\'s bookable times on this date.', 422, null, ['time' => 'Not available.']));
    }
    if ($slot['start_at'] === $b['start_at']) {
        return $fail(booking_error('That is already the booking\'s time.', 422, null, ['time' => 'Unchanged.']));
    }
    if (!$slot['available']) {
        return $fail(booking_error('That time clashes with another booking of this provider.', 409, null, ['time' => 'Taken.']));
    }
    $clash = (int) $db->getValue(
        "SELECT COUNT(*) FROM bookings WHERE customer_id = ? AND id <> ? AND status IN ('pending', 'confirmed') AND start_at < ? AND end_at > ?",
        [$b['customer_id'], $b['id'], $slot['end_at'], $slot['start_at']]
    );
    if ($clash) {
        return $fail(booking_error('The customer already has another booking at that time.', 409, null, ['time' => 'Customer busy.']));
    }

    $updated = $db->updateData('UPDATE bookings SET start_at = ?, end_at = ? WHERE id = ?', [$slot['start_at'], $slot['end_at'], $b['id']]);
    if (!$updated) {
        $taken = str_contains($db->getError(), 'uq_bookings_provider_slot');
        return $fail(booking_error($taken ? 'That time was just taken.' : 'The booking could not be rescheduled. Please try again.', $taken ? 409 : 500));
    }
    $oldWhen = booking_when_text($b['start_at']);
    $newWhen = booking_when_text($slot['start_at']);
    $history = $db->insertData(
        "INSERT INTO booking_status_history (booking_id, action, from_status, to_status, note, changed_by_type, changed_by_id)
         VALUES (?, 'rescheduled', ?, ?, ?, 'admin', ?)",
        [$b['id'], $b['status'], $b['status'], mb_substr("From $oldWhen to $newWhen" . ($note !== '' ? " — $note" : ''), 0, 500), (int) $adminId ?: null]
    );
    if (!$history || !$db->commitTransaction()) {
        return $fail(booking_error('The booking could not be rescheduled. Please try again.', 500));
    }

    $code = $b['booking_code'];
    $link = 'booking-details.php?code=' . $code;
    notify_customer($b['customer_id'], 'booking_rescheduled', 'Booking moved: ' . $code,
        $b['display_name'] . ' · ' . $b['service_name'] . ' · now ' . $newWhen . ' (was ' . $oldWhen . ')', $link);
    send_mail($b['customer_email'], 'Booking rescheduled — ' . $code,
        "Hello {$b['full_name']},\n\nYour booking $code with {$b['display_name']} has been moved.\n\n"
        . "New time: $newWhen\nPrevious time: $oldWhen\nWhere: {$b['address_text']}\n"
        . ($note !== '' ? "Note from our team: $note\n" : '')
        . "\nIf the new time does not suit you, you can cancel online up to " . (int) setting('cancellation_cutoff_hours', '6')
        . " hours before the start: " . absolute_url($link) . "\n\n" . setting('site_name', 'Booking App'));
    return ['ok' => true, 'booking' => $b, 'start_at' => $slot['start_at']];
}

/**
 * Cancel every upcoming pending/confirmed booking of a provider ($who = 'provider') or customer ($who = 'customer'),
 * one by one through admin_update_booking_status() (row lock, history, customer message). Used by the safety
 * module's quick suspend / block. Returns ['cancelled' => [codes], 'failed' => [codes]].
 */
function admin_cancel_upcoming_bookings($who, $id, $adminId, $reason)
{
    global $db;
    $column = ['provider' => 'provider_id', 'customer' => 'customer_id'][$who] ?? null;
    $out = ['cancelled' => [], 'failed' => []];
    if (!$column) {
        return $out;
    }
    $rows = $db->getAllData(
        "SELECT id, booking_code FROM bookings WHERE $column = ? AND status IN ('pending','confirmed') AND start_at >= NOW() ORDER BY start_at",
        [(int) $id]) ?: [];
    foreach ($rows as $r) {
        $res = admin_update_booking_status($r['id'], 'cancel', $adminId, $reason);
        $out[$res['ok'] ? 'cancelled' : 'failed'][] = $r['booking_code'];
    }
    return $out;
}
