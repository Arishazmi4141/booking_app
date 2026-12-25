<?php
/**
 * Customer saved addresses (table customer_addresses). Used by addresses.php now and by the booking wizard
 * (Phase 9: "use a new address" + "save this address"). Loaded automatically by config/config.php.
 * Every query is scoped to the customer (WHERE customer_id = ?) — never trust an address id alone.
 */

const CUSTOMER_MAX_ADDRESSES = 20;
const ADDRESS_FIELDS = ['label', 'address_line', 'landmark', 'city', 'state', 'postal_code', 'latitude', 'longitude', 'instructions'];

/** Address fields from an input array (e.g. $_POST), trimmed strings only. */
function address_input(array $source)
{
    $v = [];
    foreach (ADDRESS_FIELDS as $f) {
        $v[$f] = isset($source[$f]) && is_string($source[$f]) ? trim($source[$f]) : '';
    }
    $v['label'] = $v['label'] !== '' ? $v['label'] : 'Home';
    return $v;
}

/** Validate address values → [field => message]. Coordinates are optional but must come as a valid pair. */
function validate_address(array $v)
{
    $errors = [];
    if (mb_strlen($v['label']) > 50)                                        { $errors['label'] = 'Keep the label under 50 characters.'; }
    if (mb_strlen($v['address_line']) < 5 || mb_strlen($v['address_line']) > 255) { $errors['address_line'] = 'Enter the house / flat number, building and street.'; }
    if (mb_strlen($v['landmark']) > 150)                                    { $errors['landmark'] = 'Keep the landmark under 150 characters.'; }
    if ($v['city'] === '' || mb_strlen($v['city']) > 100)                   { $errors['city'] = 'Enter the city.'; }
    if (mb_strlen($v['state']) > 100)                                       { $errors['state'] = 'Keep the state under 100 characters.'; }
    if ($v['postal_code'] !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9 \-]{1,10}[A-Za-z0-9]$/', $v['postal_code'])) {
        $errors['postal_code'] = 'Enter a valid PIN / postal code.';
    }
    if (mb_strlen($v['instructions']) > 500)                                { $errors['instructions'] = 'Keep the instructions under 500 characters.'; }
    $hasLat = $v['latitude'] !== '';
    $hasLng = $v['longitude'] !== '';
    if ($hasLat !== $hasLng) {
        $errors['map'] = 'Pick the point on the map again.';
    } elseif ($hasLat && (!is_numeric($v['latitude']) || !is_numeric($v['longitude'])
        || abs((float) $v['latitude']) > 90 || abs((float) $v['longitude']) > 180)) {
        $errors['map'] = 'The map position is not valid. Pick the point on the map again.';
    }
    return $errors;
}

/** Values ready for the database (empty optional fields → NULL, coordinates rounded). */
function address_db_values(array $v)
{
    $null = fn($x) => $x !== '' ? $x : null;
    return [
        'label' => $v['label'], 'address_line' => $v['address_line'], 'landmark' => $null($v['landmark']),
        'city' => $v['city'], 'state' => $null($v['state']), 'postal_code' => $null(strtoupper($v['postal_code'])),
        'latitude' => $v['latitude'] !== '' ? round((float) $v['latitude'], 7) : null,
        'longitude' => $v['longitude'] !== '' ? round((float) $v['longitude'], 7) : null,
        'instructions' => $null($v['instructions']),
    ];
}

/** One address of this customer, or null. */
function find_customer_address($customerId, $addressId)
{
    global $db;
    return $db->getData('SELECT * FROM customer_addresses WHERE id = ? AND customer_id = ?', [(int) $addressId, (int) $customerId]) ?: null;
}

/** Make one address the default (and no other). Returns true on success. */
function set_default_address($customerId, $addressId)
{
    global $db;
    $db->startTransaction();
    $ok = $db->updateData('UPDATE customer_addresses SET is_default = 0 WHERE customer_id = ?', [(int) $customerId])
       && $db->updateData('UPDATE customer_addresses SET is_default = 1 WHERE id = ? AND customer_id = ?', [(int) $addressId, (int) $customerId]);
    $ok ? $db->commitTransaction() : $db->rollbackTransaction();
    return $ok;
}

/** If the customer has addresses but none is default, make the newest one the default. */
function ensure_default_address($customerId)
{
    global $db;
    $hasDefault = $db->getProductCount('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ? AND is_default = 1', [(int) $customerId]);
    if (!$hasDefault) {
        $newest = $db->getValue('SELECT id FROM customer_addresses WHERE customer_id = ? ORDER BY id DESC LIMIT 1', [(int) $customerId]);
        if ($newest) {
            set_default_address($customerId, $newest);
        }
    }
}

/** One-line address text, e.g. for booking snapshots and lists. */
function address_one_line(array $a)
{
    $parts = [$a['address_line'], $a['landmark'] ?? null, $a['city'], $a['state'] ?? null, $a['postal_code'] ?? null];
    return implode(', ', array_filter(array_map(fn($p) => trim((string) $p), $parts), fn($p) => $p !== ''));
}
