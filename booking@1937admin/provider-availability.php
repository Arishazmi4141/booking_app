<?php
/**
 * Weekly working hours + time off (blocked dates / hours) for one provider.
 * Rules: end > start (same day), windows of the same day never overlap, time off cannot be in the past.
 * Slots for booking are generated from these windows minus time off (functions/booking.php, Phase 9).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('providers');

$id = int_param('id');
$provider = $db->getData('SELECT id, display_name FROM providers WHERE id = ?', [$id]);
if (!$provider) {
    flash('error', 'Provider not found.');
    redirect(admin_url('providers.php'));
}
$self = admin_url('provider-availability.php?id=' . $id);
$errors = [];
$form = '';   // which form the errors belong to: 'hours' or 'off'

/** "HH:MM" from a time input → "HH:MM:00", or null if invalid. */
function time_input($value)
{
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value) ? $value . ':00' : null;
}

/** Upcoming bookings that would fall inside a removed / blocked period (warning only — they are not changed). */
function bookings_in_period($providerId, $from, $to)
{
    global $db;
    return (int) $db->getProductCount(
        "SELECT COUNT(*) FROM bookings WHERE provider_id = ? AND status IN ('pending','confirmed') AND start_at < ? AND end_at > ? AND start_at >= NOW()",
        [$providerId, $to, $from]
    );
}

if (is_post()) {
    verify_csrf();
    $action = post('action');

    if ($action === 'add_hours') {
        $form = 'hours';
        $days = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['days'] ?? [])), fn($d) => $d >= 0 && $d <= 6)));
        $start = time_input(post('start_time'));
        $end = time_input(post('end_time'));
        if (!$days) {
            $errors['days'] = 'Choose at least one day.';
        }
        if (!$start) {
            $errors['start_time'] = 'Enter a start time.';
        }
        if (!$end) {
            $errors['end_time'] = 'Enter an end time.';
        } elseif ($start && $end <= $start) {
            $errors['end_time'] = 'The end time must be after the start time (same day).';
        }
        if (!$errors) {
            $clash = [];
            foreach ($days as $d) {
                $overlap = $db->getProductCount(
                    'SELECT COUNT(*) FROM provider_availability WHERE provider_id = ? AND day_of_week = ? AND start_time < ? AND end_time > ?',
                    [$id, $d, $end, $start]
                );
                if ($overlap) {
                    $clash[] = DAY_NAMES[$d];
                }
            }
            if ($clash) {
                $errors['days'] = 'These hours overlap existing hours on ' . implode(', ', $clash) . '. Nothing was added.';
            }
        }
        if (!$errors) {
            // All days or none: the DB helper returns false on an SQL error (it does not throw).
            $db->startTransaction();
            $saved = true;
            foreach ($days as $d) {
                $saved = $saved && $db->insertData('INSERT INTO provider_availability (provider_id, day_of_week, start_time, end_time) VALUES (?, ?, ?, ?)', [$id, $d, $start, $end]);
            }
            if (!$saved) {
                $db->rollbackTransaction();
                flash('error', 'The hours could not be saved.');
                redirect($self);
            }
            $db->commitTransaction();
            $label = implode(', ', array_map(fn($d) => substr(DAY_NAMES[$d], 0, 3), $days)) . ' ' . short_time($start) . '–' . short_time($end);
            log_activity('provider.hours_add', 'provider', $id, $label);
            flash('success', "Working hours added: $label.");
            redirect($self);
        }
    } elseif ($action === 'delete_hours' || $action === 'toggle_hours') {
        $row = $db->getData('SELECT * FROM provider_availability WHERE id = ? AND provider_id = ?', [(int) post('row_id'), $id]);
        if ($row) {
            $label = DAY_NAMES[$row['day_of_week']] . ' ' . short_time($row['start_time']) . '–' . short_time($row['end_time']);
            if ($action === 'delete_hours') {
                $db->executeStatement('DELETE FROM provider_availability WHERE id = ?', [$row['id']]);
                log_activity('provider.hours_delete', 'provider', $id, $label);
                flash('success', "Removed $label. Existing bookings are not changed.");
            } else {
                $new = $row['status'] === 'active' ? 'inactive' : 'active';
                $db->updateData('UPDATE provider_availability SET status = ? WHERE id = ?', [$new, $row['id']]);
                log_activity('provider.hours_' . ($new === 'active' ? 'enable' : 'disable'), 'provider', $id, $label);
                flash('success', "$label is now " . ($new === 'active' ? 'enabled' : 'paused') . '.');
            }
        }
        redirect($self);
    } elseif ($action === 'add_off') {
        $form = 'off';
        $date = post('off_date');
        $fullDay = post('full_day') === '1';
        $start = $fullDay ? null : time_input(post('off_start'));
        $end = $fullDay ? null : time_input(post('off_end'));
        $reason = post('reason');
        if (!valid_date($date)) {
            $errors['off_date'] = 'Enter a valid date.';
        } elseif ($date < date('Y-m-d')) {
            $errors['off_date'] = 'The date cannot be in the past.';
        } elseif ($date > date('Y-m-d', strtotime('+2 years'))) {
            $errors['off_date'] = 'Choose a date within the next 2 years.';
        }
        if (!$fullDay) {
            if (!$start) {
                $errors['off_start'] = 'Enter a start time, or tick “Whole day”.';
            }
            if (!$end) {
                $errors['off_end'] = 'Enter an end time.';
            } elseif ($start && $end <= $start) {
                $errors['off_end'] = 'The end time must be after the start time.';
            }
        }
        if (mb_strlen($reason) > 255) {
            $errors['reason'] = 'Keep the reason under 255 characters.';
        }
        if (!$errors) {
            $db->insertData(
                'INSERT INTO provider_time_off (provider_id, off_date, start_time, end_time, reason, created_by) VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $date, $start, $end, $reason ?: null, admin_id()]
            );
            $label = format_date($date) . ($fullDay ? ' (whole day)' : ' ' . short_time($start) . '–' . short_time($end));
            log_activity('provider.time_off_add', 'provider', $id, $label);
            flash('success', "Time off added: $label.");
            $from = $date . ' ' . ($start ?? '00:00:00');
            $to = $fullDay ? date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00' : $date . ' ' . $end;
            $clashes = bookings_in_period($id, $from, $to);
            if ($clashes) {
                flash('warning', "$clashes active booking(s) fall inside this time off. They were not changed — review them in Bookings.");
            }
            redirect($self);
        }
    } elseif ($action === 'delete_off') {
        $row = $db->getData('SELECT * FROM provider_time_off WHERE id = ? AND provider_id = ?', [(int) post('row_id'), $id]);
        if ($row) {
            $db->executeStatement('DELETE FROM provider_time_off WHERE id = ?', [$row['id']]);
            log_activity('provider.time_off_delete', 'provider', $id, format_date($row['off_date']));
            flash('success', 'Time off removed.');
        }
        redirect($self);
    } else {
        flash('error', 'Unknown action.');
        redirect($self);
    }
}

$hours = $db->getAllData('SELECT * FROM provider_availability WHERE provider_id = ? ORDER BY day_of_week, start_time', [$id]) ?: [];
$byDay = array_fill(0, 7, []);
foreach ($hours as $h) {
    $byDay[(int) $h['day_of_week']][] = $h;
}
$timeOff = $db->getAllData('SELECT * FROM provider_time_off WHERE provider_id = ? AND off_date >= CURDATE() ORDER BY off_date, start_time', [$id]) ?: [];
$weekOrder = [1, 2, 3, 4, 5, 6, 0];   // Monday first
$postedDays = $form === 'hours' ? array_map('intval', (array) ($_POST['days'] ?? [])) : [];

$pageTitle = 'Availability — ' . $provider['display_name'];
$activeMenu = 'providers';
$breadcrumbs = ['Providers' => 'providers.php', $provider['display_name'] => 'provider-view.php?id=' . $id, 'Availability' => null];
include __DIR__ . '/include/header.php';
$err = fn($f) => $form === $f ? $errors : [];
?>
<div class="admin-page-head">
    <div>
        <h1>Availability</h1>
        <p><?= e($provider['display_name']) ?> — weekly working hours and time off. Customers can only book inside active hours.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(admin_url('provider-view.php?id=' . $id)) ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to provider</a>
        <a class="btn" href="<?= e(admin_url('provider-services.php?id=' . $id)) ?>"><i class="fa-solid fa-tags" aria-hidden="true"></i> Services</a>
    </div>
</div>

<div class="detail-grid">
    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Weekly hours</h2></div>
            <div class="card-body">
                <ul class="week-list">
                    <?php foreach ($weekOrder as $d): ?>
                    <li>
                        <span class="day"><?= e(DAY_NAMES[$d]) ?></span>
                        <div class="slot-pills">
                            <?php if (!$byDay[$d]): ?><span class="text-sm text-muted">Off</span><?php endif; ?>
                            <?php foreach ($byDay[$d] as $h): $label = short_time($h['start_time']) . '–' . short_time($h['end_time']); ?>
                            <span class="slot-pill<?= $h['status'] !== 'active' ? ' is-off' : '' ?>">
                                <?= e($label) ?>
                                <form method="post" action="<?= e($self) ?>">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="toggle_hours"><input type="hidden" name="row_id" value="<?= (int) $h['id'] ?>">
                                    <button type="submit" title="<?= $h['status'] === 'active' ? 'Pause' : 'Enable' ?>" aria-label="<?= $h['status'] === 'active' ? 'Pause' : 'Enable' ?> <?= e(DAY_NAMES[$d] . ' ' . $label) ?>"><i class="fa-solid <?= $h['status'] === 'active' ? 'fa-pause' : 'fa-play' ?>" aria-hidden="true"></i></button>
                                </form>
                                <form method="post" action="<?= e($self) ?>" data-confirm="Remove <?= e(DAY_NAMES[$d] . ' ' . $label) ?>?">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="delete_hours"><input type="hidden" name="row_id" value="<?= (int) $h['id'] ?>">
                                    <button type="submit" title="Remove" aria-label="Remove <?= e(DAY_NAMES[$d] . ' ' . $label) ?>"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                                </form>
                            </span>
                            <?php endforeach; ?>
                        </div>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2>Upcoming time off</h2></div>
            <?php if ($timeOff): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Date</th><th>Time</th><th>Reason</th><th class="text-right">Remove</th></tr></thead>
                    <tbody>
                    <?php foreach ($timeOff as $t): ?>
                    <tr>
                        <td><?= e(format_date($t['off_date'], 'D, d M Y')) ?></td>
                        <td><?= $t['start_time'] ? e(short_time($t['start_time']) . '–' . short_time($t['end_time'])) : 'Whole day' ?></td>
                        <td><?= $t['reason'] ? e($t['reason']) : '—' ?></td>
                        <td class="table-actions text-right">
                            <form method="post" action="<?= e($self) ?>" data-confirm="Remove this time off?">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete_off"><input type="hidden" name="row_id" value="<?= (int) $t['id'] ?>">
                                <button class="btn btn-icon btn-sm" type="submit" title="Remove" aria-label="Remove time off on <?= e(format_date($t['off_date'])) ?>"><i class="fa-regular fa-trash-can" aria-hidden="true"></i></button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="card-body"><p class="text-sm text-muted mb-0">No upcoming time off.</p></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Add working hours</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e($self) ?>" data-loading novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_hours">
                    <fieldset class="form-group">
                        <legend class="form-label">Days <span class="req">*</span></legend>
                        <div class="check-grid"<?= field_aria($err('hours'), 'days') ?>>
                            <?php foreach ($weekOrder as $d): ?>
                            <label class="check"><input type="checkbox" name="days[]" value="<?= (int) $d ?>" <?= in_array($d, $postedDays, true) ? 'checked' : '' ?>> <?= e(DAY_NAMES[$d]) ?></label>
                            <?php endforeach; ?>
                        </div>
                        <?= field_error($err('hours'), 'days') ?>
                    </fieldset>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="start_time">From <span class="req">*</span></label>
                            <input class="form-control<?= invalid_class($err('hours'), 'start_time') ?>" id="start_time" name="start_time" type="time" step="300" value="<?= e($form === 'hours' ? post('start_time') : '10:00') ?>"<?= field_aria($err('hours'), 'start_time') ?>>
                            <?= field_error($err('hours'), 'start_time') ?>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="end_time">To <span class="req">*</span></label>
                            <input class="form-control<?= invalid_class($err('hours'), 'end_time') ?>" id="end_time" name="end_time" type="time" step="300" value="<?= e($form === 'hours' ? post('end_time') : '18:00') ?>"<?= field_aria($err('hours'), 'end_time') ?>>
                            <?= field_error($err('hours'), 'end_time') ?>
                        </div>
                    </div>
                    <p class="form-help">Add a split shift (e.g. 10:00–13:00 and 15:00–20:00) as two separate entries.</p>
                    <button class="btn btn-primary btn-block" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add hours</button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2>Add time off</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e($self) ?>" data-loading novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_off">
                    <div class="form-group">
                        <label class="form-label" for="off_date">Date <span class="req">*</span></label>
                        <input class="form-control<?= invalid_class($err('off'), 'off_date') ?>" id="off_date" name="off_date" type="date" min="<?= e(date('Y-m-d')) ?>" value="<?= e($form === 'off' ? post('off_date') : '') ?>"<?= field_aria($err('off'), 'off_date') ?>>
                        <?= field_error($err('off'), 'off_date') ?>
                    </div>
                    <div class="form-group">
                        <label class="check"><input type="checkbox" name="full_day" value="1" <?= $form !== 'off' || post('full_day') === '1' ? 'checked' : '' ?>> Whole day</label>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="off_start">From</label>
                            <input class="form-control<?= invalid_class($err('off'), 'off_start') ?>" id="off_start" name="off_start" type="time" step="300" value="<?= e($form === 'off' ? post('off_start') : '') ?>"<?= field_aria($err('off'), 'off_start') ?>>
                            <?= field_error($err('off'), 'off_start') ?>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="off_end">To</label>
                            <input class="form-control<?= invalid_class($err('off'), 'off_end') ?>" id="off_end" name="off_end" type="time" step="300" value="<?= e($form === 'off' ? post('off_end') : '') ?>"<?= field_aria($err('off'), 'off_end') ?>>
                            <?= field_error($err('off'), 'off_end') ?>
                        </div>
                    </div>
                    <p class="form-help">Untick “Whole day” to block only part of the day.</p>
                    <div class="form-group">
                        <label class="form-label" for="reason">Reason (internal)</label>
                        <input class="form-control<?= invalid_class($err('off'), 'reason') ?>" id="reason" name="reason" maxlength="255" value="<?= e($form === 'off' ? post('reason') : '') ?>"<?= field_aria($err('off'), 'reason') ?>>
                        <?= field_error($err('off'), 'reason') ?>
                    </div>
                    <button class="btn btn-primary btn-block" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add time off</button>
                </form>
            </div>
        </div>
    </div>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
