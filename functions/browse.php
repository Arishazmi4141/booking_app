<?php
/**
 * Public browsing: provider listing filters, search, cards. Loaded automatically by config/config.php.
 * Used by index.php (featured), providers.php (first page, works without JS) and ajax/get-providers.php (filters).
 * Every query here goes through visible_providers_sql() — nothing else may decide what the public sees.
 */

const PROVIDERS_PER_PAGE = 12;

const PROVIDER_SORTS = [
    'recommended' => 'Recommended',
    'price_asc'   => 'Price: low to high',
    'price_desc'  => 'Price: high to low',
    'newest'      => 'Newest',
    'name'        => 'Name (A–Z)',
];

/** Active master services (for the service filter). */
function active_services()
{
    static $rows = null;
    global $db;
    if ($rows === null) {
        $rows = $db->getAllData("SELECT id, name, slug FROM services WHERE status = 'active' ORDER BY sort_order, name") ?: [];
    }
    return $rows;
}

/** Number of visible providers per category id. */
function category_provider_counts()
{
    global $db;
    $counts = [];
    $rows = $db->getAllData('SELECT p.category_id, COUNT(*) AS n FROM providers p WHERE ' . visible_providers_sql('p') . ' GROUP BY p.category_id') ?: [];
    foreach ($rows as $r) {
        $counts[(int) $r['category_id']] = (int) $r['n'];
    }
    return $counts;
}

/**
 * Listing filters from a request array ($_GET). Invalid values are silently dropped, never trusted.
 * Returns ['category', 'service', 'min', 'max', 'date', 'sort', 'q', 'page'].
 */
function provider_filters(array $src)
{
    $str = fn($k) => is_string($src[$k] ?? null) ? trim($src[$k]) : '';

    $category = '';
    foreach (active_categories() as $c) {
        if ($c['slug'] === $str('category')) {
            $category = $c['slug'];
        }
    }

    $service = 0;
    foreach (active_services() as $s) {
        if ((string) $s['id'] === $str('service')) {
            $service = (int) $s['id'];
        }
    }

    $price = function ($v) {
        return preg_match('/^\d{1,8}(\.\d{1,2})?$/', $v) ? $v : '';
    };
    $min = $price($str('min'));
    $max = $price($str('max'));
    if ($min !== '' && $max !== '' && (float) $min > (float) $max) {
        [$min, $max] = [$max, $min];
    }

    $date = booking_date_allowed($str('date')) ? $str('date') : '';
    $sort = array_key_exists($str('sort'), PROVIDER_SORTS) ? $str('sort') : 'recommended';
    $q = mb_substr(preg_replace('/\s+/', ' ', $str('q')), 0, 60);
    $page = max(1, min(10000, (int) $str('page')));

    return compact('category', 'service', 'min', 'max', 'date', 'sort', 'q', 'page');
}

/** The filters worth keeping in a URL (defaults left out). */
function provider_filter_query(array $f)
{
    return array_filter([
        'category' => $f['category'],
        'service'  => $f['service'] ?: '',
        'min'      => $f['min'],
        'max'      => $f['max'],
        'date'     => $f['date'],
        'sort'     => $f['sort'] === 'recommended' ? '' : $f['sort'],
        'q'        => $f['q'],
    ], fn($v) => $v !== '' && $v !== null);
}

/**
 * Search visible providers. $f from provider_filters(); extra keys: 'featured' => true (homepage), 'limit' => n.
 * Returns ['rows' => [...], 'pager' => paginate() result]. Each row has from_price (cheapest matching service, or null)
 * and min_duration (shortest active service, for the availability badge).
 */
function search_providers(array $f, $perPage = PROVIDERS_PER_PAGE)
{
    global $db;

    // Services that match the service / price filters, per provider.
    $svcWhere = "ps.status = 'active' AND s.status = 'active'";
    $svcParams = [];
    if (!empty($f['service'])) {
        $svcWhere .= ' AND ps.service_id = ?';
        $svcParams[] = (int) $f['service'];
    }
    if (($f['min'] ?? '') !== '') {
        $svcWhere .= ' AND ps.price >= ?';
        $svcParams[] = $f['min'];
    }
    if (($f['max'] ?? '') !== '') {
        $svcWhere .= ' AND ps.price <= ?';
        $svcParams[] = $f['max'];
    }

    $from = "FROM providers p
        JOIN categories c ON c.id = p.category_id AND c.status = 'active'
        LEFT JOIN (SELECT ps.provider_id, MIN(ps.price) AS from_price FROM provider_services ps
                   JOIN services s ON s.id = ps.service_id WHERE $svcWhere GROUP BY ps.provider_id) m ON m.provider_id = p.id
        LEFT JOIN (SELECT ps.provider_id, MIN(ps.duration_min) AS min_duration FROM provider_services ps
                   JOIN services s ON s.id = ps.service_id WHERE ps.status = 'active' AND s.status = 'active'
                   GROUP BY ps.provider_id) d ON d.provider_id = p.id";
    $where = [visible_providers_sql('p')];
    $params = $svcParams;

    if (!empty($f['category'])) {
        $where[] = 'c.slug = ?';
        $params[] = $f['category'];
    }
    if (!empty($f['service']) || ($f['min'] ?? '') !== '' || ($f['max'] ?? '') !== '') {
        $where[] = 'm.provider_id IS NOT NULL';
    }
    if (($f['q'] ?? '') !== '') {
        $like = '%' . addcslashes($f['q'], '%_\\') . '%';
        $where[] = '(p.display_name LIKE ? OR p.city LIKE ?)';
        $params[] = $like;
        $params[] = $like;
    }
    if (!empty($f['featured'])) {
        $where[] = 'p.is_featured = 1';
    }
    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $order = [
        'recommended' => 'p.is_featured DESC, (d.min_duration IS NULL), p.approved_at DESC, p.id DESC',
        'price_asc'   => '(m.from_price IS NULL), m.from_price ASC, p.display_name',
        'price_desc'  => '(m.from_price IS NULL), m.from_price DESC, p.display_name',
        'newest'      => 'p.approved_at DESC, p.id DESC',
        'name'        => 'p.display_name ASC, p.id',
    ][$f['sort'] ?? 'recommended'] ?? 'p.id DESC';

    $select = "SELECT p.id, p.display_name, p.slug, p.date_of_birth, p.city, p.short_bio, p.photo, p.is_featured,
                      c.name AS category_name, c.slug AS category_slug, m.from_price, d.min_duration";

    if (!empty($f['limit'])) {
        $rows = $db->getAllData("$select $from $whereSql ORDER BY $order LIMIT " . (int) $f['limit'], $params) ?: [];
        return ['rows' => $rows, 'pager' => paginate(count($rows), max(1, count($rows)), 1)];
    }

    if (($f['date'] ?? '') === '') {
        $total = (int) $db->getValue("SELECT COUNT(*) $from $whereSql", $params);
        $pager = paginate($total, $perPage, $f['page'] ?? 1);
        $rows = $total ? ($db->getAllData("$select $from $whereSql ORDER BY $order LIMIT {$pager['per_page']} OFFSET {$pager['offset']}", $params) ?: []) : [];
        return ['rows' => $rows, 'pager' => $pager];
    }

    // "Available on date": keep providers with at least one free slot that day for their shortest service.
    $all = $db->getAllData("$select $from $whereSql ORDER BY $order", $params) ?: [];
    $rules = booking_rules();
    $matches = [];
    foreach ($all as $row) {
        if ($row['min_duration'] === null) {
            continue;
        }
        $schedule = provider_schedule((int) $row['id'], $f['date'], $f['date'], $rules['buffer']);
        foreach (build_slots($f['date'], (int) $row['min_duration'], $schedule, $rules, time()) as $slot) {
            if ($slot['available']) {
                $matches[] = $row;
                break;
            }
        }
    }
    $pager = paginate(count($matches), $perPage, $f['page'] ?? 1);
    return ['rows' => array_slice($matches, $pager['offset'], $pager['per_page']), 'pager' => $pager];
}

/**
 * Adds card data to search rows: 'age', 'services' (names), 'availability' => [class, text].
 * $date = the "available on" filter (badge then says "Free on …").
 */
function add_provider_card_data(array $rows, $date = '')
{
    global $db;
    if (!$rows) {
        return $rows;
    }
    $ids = array_map(fn($r) => (int) $r['id'], $rows);
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $names = [];
    $svc = $db->getAllData(
        "SELECT ps.provider_id, s.name FROM provider_services ps JOIN services s ON s.id = ps.service_id
         WHERE ps.provider_id IN ($marks) AND ps.status = 'active' AND s.status = 'active' ORDER BY ps.price, s.sort_order",
        $ids
    ) ?: [];
    foreach ($svc as $s) {
        $names[(int) $s['provider_id']][] = $s['name'];
    }

    $today = date('Y-m-d');
    foreach ($rows as &$row) {
        $row['age'] = age_from_dob($row['date_of_birth']);
        $row['services'] = $names[(int) $row['id']] ?? [];
        if ($row['min_duration'] === null) {
            $row['availability'] = ['', 'Bookings opening soon'];
        } elseif ($date !== '') {
            $row['availability'] = ['is-today', 'Free on ' . date('D j M', strtotime($date))];
        } else {
            $next = provider_next_free_date((int) $row['id'], (int) $row['min_duration']);
            if ($next === $today) {
                $row['availability'] = ['is-today', 'Available today'];
            } elseif ($next !== null) {
                $row['availability'] = ['is-soon', 'Next: ' . date('D j M', strtotime($next))];
            } else {
                $row['availability'] = ['', 'Fully booked for now'];
            }
        }
    }
    unset($row);
    return $rows;
}

/** Provider card HTML (row from add_provider_card_data). Every value is escaped here. */
function provider_card_html(array $p)
{
    $profile = url('provider.php?slug=' . urlencode($p['slug']));
    $chips = array_slice($p['services'], 0, 3);
    $more = count($p['services']) - count($chips);
    ob_start();
    ?>
<article class="provider-card">
    <div class="provider-media">
        <img src="<?= e(upload_url($p['photo'])) ?>" alt="Photo of <?= e($p['display_name']) ?>" loading="lazy" width="400" height="500">
        <span class="verified-badge"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Verified</span>
        <div class="provider-overlay">
            <span class="availability <?= e($p['availability'][0]) ?>"><?= e($p['availability'][1]) ?></span>
            <h3><a href="<?= e($profile) ?>"><?= e($p['display_name']) ?></a></h3>
            <div class="meta"><span><?= (int) $p['age'] ?> yrs</span><span><?= e($p['category_name']) ?></span><?php if ($p['city']): ?><span><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= e($p['city']) ?></span><?php endif; ?></div>
        </div>
    </div>
    <div class="provider-body">
        <p class="desc"><?= e($p['short_bio'] ?: 'Verified companion.') ?></p>
        <?php if ($chips): ?>
        <div class="chips"><?php foreach ($chips as $s): ?><span class="chip"><?= e($s) ?></span><?php endforeach; ?><?php if ($more > 0): ?><span class="chip">+<?= (int) $more ?></span><?php endif; ?></div>
        <?php endif; ?>
        <div class="provider-foot">
            <?php if ($p['from_price'] !== null): ?>
            <div class="from">From<span class="price"><?= e(money($p['from_price'])) ?></span></div>
            <?php else: ?>
            <div class="from">Services coming soon</div>
            <?php endif; ?>
            <div class="provider-actions">
                <a class="btn btn-outline btn-sm" href="<?= e($profile) ?>">View profile</a>
                <?php if ($p['min_duration'] !== null): ?>
                <a class="btn btn-primary btn-sm" href="<?= e(url('booking.php?provider=' . (int) $p['id'])) ?>">Book now</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</article>
    <?php
    return ob_get_clean();
}

/** The listing results block (grid + pagination, or an empty state). Same markup for the page and the AJAX filter. */
function provider_results_html(array $result, array $f)
{
    $rows = add_provider_card_data($result['rows'], $f['date']);
    if (!$rows) {
        $hasFilters = provider_filter_query($f) !== array_filter(['category' => $f['category']]);
        $reset = url('providers.php' . ($f['category'] ? '?category=' . urlencode($f['category']) : ''));
        return '<div class="empty-state"><div class="empty-icon"><i class="fa-regular fa-face-smile" aria-hidden="true"></i></div>'
            . '<h3>No companions found</h3><p>'
            . ($hasFilters ? 'Nobody matches these filters. Try a different date, service or price range.' : 'There are no verified companions in this category yet. Please check back soon.')
            . '</p>' . ($hasFilters ? '<a class="btn btn-outline" href="' . e($reset) . '" data-filter-reset>Clear filters</a>' : '<a class="btn btn-outline" href="' . e(url('book.php')) . '">Browse other categories</a>')
            . '</div>';
    }
    $html = '<div class="provider-grid">';
    foreach ($rows as $row) {
        $html .= provider_card_html($row);
    }
    $html .= '</div>';
    $html .= pagination_html($result['pager'], 'providers.php', provider_filter_query($f));
    return $html;
}

/** "12 companions" / "1 companion". */
function provider_count_text($n)
{
    return $n . ' ' . ($n === 1 ? 'companion' : 'companions');
}
