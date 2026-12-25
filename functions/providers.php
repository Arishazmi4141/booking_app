<?php
/**
 * Provider helpers shared by the admin panel and the public site. Loaded automatically by config/config.php.
 *
 * Safety rules (CLAUDE.md §10.1) live here so every page applies them the same way:
 *   - a provider must be at least min_age (never below 18) — enforced on every save, application and approval;
 *   - approval needs: adult, ID document uploaded + type + last 4, ID verified by an admin, consent declaration;
 *   - public visibility = visible_providers_sql() (helpers.php).
 */

const PROVIDER_ID_TYPES = [
    'aadhaar'         => 'Aadhaar card',
    'passport'        => 'Passport',
    'driving_licence' => 'Driving licence',
    'voter_id'        => 'Voter ID',
    'pan'             => 'PAN card',
    'other'           => 'Other government ID',
];

const PROVIDER_STATUSES = ['pending', 'approved', 'rejected', 'suspended'];

const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

const PROVIDER_MAX_GALLERY = 8;

/** Safety report reasons (table safety_reports.reason). Red flags are marked urgent for the admin team. */
const SAFETY_REPORT_REASONS = [
    'safety_concern'          => 'I felt unsafe / safety concern',
    'underage_suspicion'      => 'I think someone may be under 18',
    'coercion_or_trafficking' => 'Someone may not be acting freely (coercion or trafficking)',
    'harassment'              => 'Harassment, threats or abuse',
    'fraud'                   => 'Fraud, fake profile or payment problem',
    'no_show'                 => 'Companion did not show up',
    'other'                   => 'Something else',
];
const SAFETY_RED_FLAGS = ['underage_suspicion', 'coercion_or_trafficking', 'safety_concern'];
const SAFETY_STATUS_LABELS = ['open' => 'Open', 'reviewing' => 'Reviewing', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed'];

/** Minimum age for providers and customers: the min_age setting, but never below 18. */
function minimum_age()
{
    return max(18, (int) setting('min_age', '18'));
}

/**
 * Checklist used by the admin view and by the approve action.
 * Returns [key => ['label' => string, 'ok' => bool]].
 */
function provider_approval_checks(array $p)
{
    $min = minimum_age();
    return [
        'adult'    => ['label' => "Age $min or older (from date of birth)", 'ok' => is_adult($p['date_of_birth'], $min)],
        'document' => ['label' => 'ID document uploaded (type + last 4 characters)', 'ok' => !empty($p['id_document_file']) && !empty($p['id_document_type']) && !empty($p['id_document_last4'])],
        'verified' => ['label' => 'ID checked and marked verified by an admin', 'ok' => (int) $p['id_verified'] === 1],
        'consent'  => ['label' => 'Consent declaration recorded (voluntary, lawful services)', 'ok' => !empty($p['consent_signed_at'])],
    ];
}

function provider_can_be_approved(array $p)
{
    foreach (provider_approval_checks($p) as $check) {
        if (!$check['ok']) {
            return false;
        }
    }
    return true;
}

/** Why a provider is (not) publicly visible — mirrors visible_providers_sql(). Empty array = visible. */
function provider_visibility_problems(array $p)
{
    $problems = [];
    if ($p['status'] !== 'approved') {
        $problems[] = 'Status is ' . $p['status'];
    }
    if ((int) $p['is_active'] !== 1) {
        $problems[] = 'Not active';
    }
    if ((int) $p['id_verified'] !== 1) {
        $problems[] = 'ID not verified';
    }
    if (!is_adult($p['date_of_birth'], minimum_age())) {
        $problems[] = 'Under the minimum age';
    }
    return $problems;
}

/** A URL slug for the provider that no other provider uses ("anya", "anya-2", …). */
function unique_provider_slug($name, $exceptId = 0)
{
    global $db;
    $base = $db->slug($name);
    if ($base === '') {
        $base = 'companion';
    }
    $base = substr($base, 0, 110);
    $slug = $base;
    $n = 2;
    while ($db->getProductCount('SELECT COUNT(*) FROM providers WHERE slug = ? AND id <> ?', [$slug, (int) $exceptId]) > 0) {
        $slug = $base . '-' . $n++;
    }
    return $slug;
}

/** Validate an ID "last 4 characters" value (letters/digits only). */
function valid_id_last4($value)
{
    return (bool) preg_match('/^[A-Za-z0-9]{4}$/', (string) $value);
}

/** Delete every file that belongs to a provider (photo, gallery, ID document). Used before deleting the row. */
function delete_provider_files(array $p)
{
    global $db;
    foreach ($db->getAllData('SELECT file FROM provider_photos WHERE provider_id = ?', [$p['id']]) ?: [] as $row) {
        delete_upload($row['file']);
    }
    if (!empty($p['photo'])) {
        delete_upload($p['photo']);
    }
    if (!empty($p['id_document_file'])) {
        delete_upload($p['id_document_file']);
    }
}

/** "09:30" from "09:30:00". */
function short_time($time)
{
    return substr((string) $time, 0, 5);
}
