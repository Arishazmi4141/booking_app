<?php
/**
 * Public provider profile (provider.php?slug=…). Only publicly visible providers (find_visible_provider_by_slug →
 * visible_providers_sql); anything else is a plain 404, so hidden/suspended profiles reveal nothing.
 * Never shows private data: no DOB (only the age), phone, email or ID details.
 */
require_once __DIR__ . '/config/config.php';

$provider = find_visible_provider_by_slug(get('slug'));
if (!$provider) {
    not_found();
}
$pid = (int) $provider['id'];

$services = provider_active_services($pid);
$gallery = $db->getAllData('SELECT file FROM provider_photos WHERE provider_id = ? ORDER BY sort_order, id', [$pid]) ?: [];
$photos = array_merge($provider['photo'] ? [$provider['photo']] : [], array_column($gallery, 'file'));

// Weekly hours, Monday first.
$hours = [];
$rows = $db->getAllData("SELECT day_of_week, start_time, end_time FROM provider_availability WHERE provider_id = ? AND status = 'active' ORDER BY start_time", [$pid]) ?: [];
foreach ($rows as $r) {
    $hours[(int) $r['day_of_week']][] = format_time($r['start_time'], 'g:i A') . ' – ' . format_time($r['end_time'], 'g:i A');
}
$todayDow = (int) date('w');

// Next 14 days: free slots for the shortest service.
$minDuration = $services ? min(array_map(fn($s) => (int) $s['duration_min'], $services)) : 0;
$freeDays = $minDuration ? provider_free_days($pid, $minDuration, 14) : [];

$age = age_from_dob($provider['date_of_birth']);
$bookUrl = fn(array $q = []) => url('booking.php?' . http_build_query(['provider' => $pid] + $q));

$pageTitle = $provider['display_name'] . ' — ' . $provider['category_name'] . ' companion' . ($provider['city'] ? ' in ' . $provider['city'] : '');
$pageDescription = $provider['short_bio'] ?: 'Verified ' . strtolower($provider['category_name']) . ' companion.';
$extraJs = ['js/provider.js'];
include __DIR__ . '/include/header.php';
?>
<section class="section-sm">
    <div class="container">
        <nav class="breadcrumb" aria-label="Breadcrumb">
            <a href="<?= e(url('book.php')) ?>">Categories</a>
            <span aria-hidden="true">/</span>
            <a href="<?= e(url('providers.php?category=' . urlencode($provider['category_slug']))) ?>"><?= e($provider['category_name']) ?></a>
            <span aria-hidden="true">/</span>
            <span aria-current="page"><?= e($provider['display_name']) ?></span>
        </nav>

        <div class="profile-hero">
            <div>
                <div class="profile-photo">
                    <img id="profile-main-photo" src="<?= e(upload_url($photos[0] ?? null)) ?>" alt="Photo of <?= e($provider['display_name']) ?>" width="600" height="750">
                </div>
                <?php if (count($photos) > 1): ?>
                <div class="profile-gallery" aria-label="More photos">
                    <?php foreach ($photos as $i => $photo): ?>
                    <button class="gallery-thumb<?= $i === 0 ? ' is-active' : '' ?>" type="button" data-gallery-src="<?= e(upload_url($photo)) ?>" aria-pressed="<?= $i === 0 ? 'true' : 'false' ?>" aria-label="Show photo <?= $i + 1 ?> of <?= count($photos) ?>">
                        <img src="<?= e(upload_url($photo)) ?>" alt="" loading="lazy" width="120" height="120">
                    </button>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <div>
                <div class="cluster mb-2">
                    <span class="verified-badge"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> ID verified</span>
                    <span class="chip"><i class="fa-solid <?= e(category_icon($provider['category_slug'])) ?>" aria-hidden="true"></i> <?= e($provider['category_name']) ?></span>
                    <?php if ($provider['is_featured']): ?><span class="chip chip-gold">Featured</span><?php endif; ?>
                </div>
                <h1 class="mb-2"><?= e($provider['display_name']) ?></h1>
                <div class="profile-meta">
                    <span><i class="fa-regular fa-user" aria-hidden="true"></i> <?= (int) $age ?> years</span>
                    <?php if ($provider['city']): ?><span><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= e($provider['city']) ?></span><?php endif; ?>
                    <?php if ($provider['languages']): ?><span><i class="fa-solid fa-language" aria-hidden="true"></i> <?= e($provider['languages']) ?></span><?php endif; ?>
                </div>
                <?php if ($provider['short_bio']): ?><p class="lead"><?= e($provider['short_bio']) ?></p><?php endif; ?>

                <div class="card mt-5">
                    <div class="card-header"><h2>Services &amp; prices</h2></div>
                    <div class="card-body py-0">
                        <?php if ($services): ?>
                        <ul class="service-list">
                            <?php foreach ($services as $s): ?>
                            <li class="service-item">
                                <div class="flex-1">
                                    <h3 class="h4"><?= e($s['name']) ?></h3>
                                    <span class="duration"><i class="fa-regular fa-clock" aria-hidden="true"></i> <?= e(duration_text((int) $s['duration_min'])) ?></span>
                                    <?php if ($s['description']): ?><p class="text-sm text-muted mb-0 mt-2"><?= e(str_limit($s['description'], 160)) ?></p><?php endif; ?>
                                </div>
                                <div class="service-book">
                                    <span class="price"><?= e(money($s['price'])) ?></span>
                                    <a class="btn btn-primary btn-sm" href="<?= e($bookUrl(['service' => (int) $s['service_id']])) ?>" aria-label="Book <?= e($s['name']) ?> with <?= e($provider['display_name']) ?>">Book now</a>
                                </div>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                        <?php else: ?>
                        <p class="text-muted mt-4 mb-4">Services will be listed here soon.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="layout-sidebar mt-6">
            <div class="stack">
                <?php if ($provider['bio']): ?>
                <div class="card">
                    <div class="card-header"><h2>About <?= e($provider['display_name']) ?></h2></div>
                    <div class="card-body prose"><p class="mb-0"><?= nl2br(e($provider['bio'])) ?></p></div>
                </div>
                <?php endif; ?>

                <?php if ($freeDays): ?>
                <div class="card">
                    <div class="card-header"><h2>Next 14 days</h2></div>
                    <div class="card-body">
                        <div class="date-strip" role="list" aria-label="Availability in the next 14 days">
                            <?php foreach ($freeDays as $date => $free): $ts = strtotime($date); $label = date('l j F', $ts); ?>
                                <?php if ($free > 0): ?>
                                <a class="date-chip" role="listitem" href="<?= e($bookUrl(['date' => $date])) ?>" aria-label="<?= e($label) ?>: <?= (int) $free ?> free <?= $free === 1 ? 'time' : 'times' ?> — book">
                                    <span class="dow"><?= date('D', $ts) ?></span><span class="day"><?= date('j', $ts) ?></span><span class="mon"><?= date('M', $ts) ?></span>
                                </a>
                                <?php else: ?>
                                <span class="date-chip is-off" role="listitem" aria-label="<?= e($label) ?>: not available">
                                    <span class="dow"><?= date('D', $ts) ?></span><span class="day"><?= date('j', $ts) ?></span><span class="mon"><?= date('M', $ts) ?></span>
                                </span>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                        <p class="text-sm text-muted mb-0 mt-2">Choose a highlighted date to see the free times. Crossed-out dates are fully booked or unavailable.</p>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <aside class="stack">
                <div class="card">
                    <div class="card-header"><h2>Weekly hours</h2></div>
                    <div class="card-body">
                        <ul class="week-hours">
                            <?php foreach ([1, 2, 3, 4, 5, 6, 0] as $d): ?>
                            <li class="<?= $d === $todayDow ? 'is-today' : '' ?>">
                                <span><?= e(DAY_NAMES[$d]) ?></span>
                                <span class="text-right"><?= isset($hours[$d]) ? e(implode(', ', $hours[$d])) : '<span class="text-subtle">Unavailable</span>' ?></span>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
                <div class="card card-body">
                    <h2 class="h4"><i class="fa-solid fa-shield-halved text-primary" aria-hidden="true"></i> Verified &amp; safe</h2>
                    <p class="text-sm text-muted">Our team has checked <?= e($provider['display_name']) ?>&rsquo;s identity and age, and recorded their consent. Only lawful, non-explicit companionship can be booked.</p>
                    <a class="btn btn-ghost btn-sm" href="<?= e(url('report.php?provider=' . $pid)) ?>"><i class="fa-solid fa-flag" aria-hidden="true"></i> Report this profile</a>
                </div>
            </aside>
        </div>
    </div>
</section>
<?php include __DIR__ . '/include/footer.php'; ?>
