<?php
/**
 * CMS pages (permission "content"): list, add (page-edit.php), delete. The five core pages (about, terms, privacy,
 * safety, faq) are linked from the site and the sign-up form, so they cannot be deleted or unpublished.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('content');

if (is_post()) {
    verify_csrf();
    if (post('action') === 'delete') {
        $page = $db->getData('SELECT id, slug, title FROM pages WHERE id = ?', [int_param('id', 'post')]);
        if (!$page) {
            flash('error', 'Page not found.');
        } elseif (in_array($page['slug'], CORE_PAGES, true)) {
            flash('error', 'Core pages cannot be deleted — edit them instead.');
        } elseif ($db->executeStatement('DELETE FROM pages WHERE id = ?', [$page['id']]) !== false) {
            log_activity('page.delete', 'page', (int) $page['id'], $page['slug']);
            flash('success', 'Page “' . $page['title'] . '” deleted.');
        } else {
            flash('error', 'The page could not be deleted. Please try again.');
        }
    }
    redirect(admin_url('pages.php'));
}

$pages = $db->getAllData('SELECT id, slug, title, status, show_in_footer, sort_order, updated_at FROM pages ORDER BY sort_order, title') ?: [];

$pageTitle = 'Pages';
$breadcrumbs = ['Website' => null, 'Pages' => null];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1>Pages</h1>
        <p>Information pages shown at <span class="code">page.php?slug=…</span> and in the footer. Text is cleaned of unsafe HTML when saved.</p>
    </div>
    <div class="actions">
        <a class="btn btn-primary" href="<?= e(admin_url('page-edit.php')) ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add page</a>
    </div>
</div>

<div class="card">
    <?php if ($pages): ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Title</th><th>Address</th><th>Status</th><th>Footer</th><th class="num">Order</th><th>Updated</th><th class="actions">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($pages as $p):
                $core = in_array($p['slug'], CORE_PAGES, true);
            ?>
                <tr>
                    <td><a href="<?= e(admin_url('page-edit.php?id=' . (int) $p['id'])) ?>"><strong><?= e($p['title']) ?></strong></a><?= $core ? ' <span class="badge">Core</span>' : '' ?></td>
                    <td><span class="code"><?= e($p['slug']) ?></span></td>
                    <td><span class="badge badge-dot status-<?= e($p['status']) ?>"><?= e(ucfirst($p['status'])) ?></span></td>
                    <td><?= (int) $p['show_in_footer'] ? 'Yes' : '<span class="text-muted">No</span>' ?></td>
                    <td class="num"><?= (int) $p['sort_order'] ?></td>
                    <td class="nowrap"><?= e(format_date($p['updated_at'])) ?></td>
                    <td class="actions"><div class="table-actions">
                        <a class="btn btn-icon btn-sm" href="<?= e(admin_url('page-edit.php?id=' . (int) $p['id'])) ?>" title="Edit" aria-label="Edit <?= e($p['title']) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a>
                        <?php if ($p['status'] === 'published'): ?>
                        <a class="btn btn-icon btn-sm" href="<?= e(url('page.php?slug=' . $p['slug'])) ?>" target="_blank" rel="noopener" title="View on website" aria-label="View <?= e($p['title']) ?> on the website"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                        <?php endif; ?>
                        <?php if ($core): ?>
                        <button class="btn btn-icon btn-sm" type="button" disabled title="Core pages cannot be deleted" aria-label="Core pages cannot be deleted"><i class="fa-regular fa-trash-can" aria-hidden="true"></i></button>
                        <?php else: ?>
                        <form method="post" data-confirm="Delete the page “<?= e($p['title']) ?>”? This cannot be undone.">
                            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                            <button class="btn btn-icon btn-sm text-danger" type="submit" title="Delete" aria-label="Delete <?= e($p['title']) ?>"><i class="fa-regular fa-trash-can" aria-hidden="true"></i></button>
                        </form>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="empty-state">
        <div class="empty-icon"><i class="fa-regular fa-file-lines" aria-hidden="true"></i></div>
        <h3>No pages yet</h3>
        <p>Add the first information page.</p>
    </div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/include/footer.php'; ?>
