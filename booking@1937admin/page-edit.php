<?php
/**
 * Add / edit a CMS page (permission "content"). ?id= edits, no id adds.
 * The text is edited with Quill (js/page-editor.js copies Quill's HTML into the <textarea> on submit; without
 * JavaScript the textarea itself is the editor) and ALWAYS passes clean_html() before it is saved.
 * Core pages (CORE_PAGES) keep their address and stay published. The address of a page is fixed after it is created
 * so links to it keep working.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('content');

const PAGE_CONTENT_MAX = 200000;   // bytes of HTML

$id = int_param('id');
$page = $id ? $db->getData('SELECT * FROM pages WHERE id = ?', [$id]) : null;
if ($id && !$page) {
    flash('error', 'Page not found.');
    redirect(admin_url('pages.php'));
}
$core = $page && in_array($page['slug'], CORE_PAGES, true);
$errors = [];
$v = $page ?: ['title' => '', 'slug' => '', 'content' => '', 'meta_description' => '', 'status' => 'published', 'show_in_footer' => 1, 'sort_order' => 10];

if (is_post()) {
    verify_csrf();
    $v = [
        'title'            => post('title'),
        'slug'             => $page ? $page['slug'] : strtolower(post('slug')),
        'content'          => clean_html(post_raw('content')),
        'meta_description' => post('meta_description'),
        'status'           => $core ? 'published' : post('status'),
        'show_in_footer'   => post('show_in_footer') === '1' ? 1 : 0,
        'sort_order'       => post('sort_order'),
    ];
    if ($v['title'] === '' || mb_strlen($v['title']) > 150) {
        $errors['title'] = 'Enter a title (at most 150 characters).';
    }
    if (!$page) {
        if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $v['slug']) || strlen($v['slug']) > 80) {
            $errors['slug'] = 'Use lowercase letters, numbers and single hyphens only, e.g. “refund-policy”.';
        } elseif ($db->getValue('SELECT id FROM pages WHERE slug = ?', [$v['slug']])) {
            $errors['slug'] = 'Another page already uses this address.';
        }
    }
    if (trim(html_entity_decode(strip_tags($v['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
        $errors['content'] = 'The page needs some text.';
    } elseif (strlen($v['content']) > PAGE_CONTENT_MAX) {
        $errors['content'] = 'The page is too long (max ' . (PAGE_CONTENT_MAX / 1000) . ' KB of text and formatting).';
    }
    if (mb_strlen($v['meta_description']) > 255) {
        $errors['meta_description'] = 'At most 255 characters.';
    }
    if (!in_array($v['status'], ['published', 'draft'], true)) {
        $errors['status'] = 'Choose published or draft.';
    }
    if (!preg_match('/^-?\d{1,4}$/', (string) $v['sort_order'])) {
        $errors['sort_order'] = 'Enter a whole number between -9999 and 9999.';
    }

    if (!$errors) {
        $values = [$v['title'], $v['content'], $v['meta_description'] !== '' ? $v['meta_description'] : null, $v['status'], $v['show_in_footer'], (int) $v['sort_order']];
        if ($page) {
            $ok = $db->updateData('UPDATE pages SET title = ?, content = ?, meta_description = ?, status = ?, show_in_footer = ?, sort_order = ? WHERE id = ?',
                array_merge($values, [$page['id']])) !== false;
            $savedId = (int) $page['id'];
        } else {
            $savedId = (int) $db->insertData('INSERT INTO pages (title, content, meta_description, status, show_in_footer, sort_order, slug) VALUES (?, ?, ?, ?, ?, ?, ?)',
                array_merge($values, [$v['slug']]));
            $ok = $savedId > 0;
        }
        if ($ok) {
            log_activity($page ? 'page.update' : 'page.create', 'page', $savedId, $v['slug']);
            flash('success', 'Page saved' . ($v['status'] === 'draft' ? ' as a draft (not visible on the website).' : ' and published.'));
            redirect(admin_url('page-edit.php?id=' . $savedId));
        }
        $errors['form'] = 'The page could not be saved. Please try again.';
    }
}

$pageTitle = $page ? 'Edit page' : 'Add page';
$activeMenu = 'pages';
$breadcrumbs = ['Pages' => 'pages.php', $page ? $page['title'] : 'Add page' => null];
$extraCss = ['libs/quill/quill.snow.css'];
$extraJs = ['libs/quill/quill.js', ADMIN_DIR . '/js/page-editor.js'];
include __DIR__ . '/include/header.php';
?>
<div class="admin-page-head">
    <div>
        <h1><?= $page ? e($page['title']) : 'Add page' ?></h1>
        <p><?php if ($page): ?>Address: <span class="code">page.php?slug=<?= e($page['slug']) ?></span><?= $core ? ' · core page (always published)' : '' ?> · last saved <?= e(format_datetime($page['updated_at'])) ?><?php else: ?>A new information page.<?php endif; ?></p>
    </div>
    <?php if ($page && $page['status'] === 'published'): ?>
    <div class="actions"><a class="btn" href="<?= e(url('page.php?slug=' . $page['slug'])) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> View on website</a></div>
    <?php endif; ?>
</div>

<?php if (isset($errors['form'])): ?><div class="alert alert-error"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><div class="alert-body"><?= e($errors['form']) ?></div></div><?php endif; ?>

<form class="detail-grid" method="post" data-loading novalidate>
    <?= csrf_field() ?>
    <div class="card">
        <div class="card-body">
            <div class="form-group">
                <label class="form-label" for="title">Title</label>
                <input class="form-control<?= invalid_class($errors, 'title') ?>" id="title" name="title" maxlength="150" required value="<?= e($v['title']) ?>"<?= field_aria($errors, 'title') ?>>
                <?= field_error($errors, 'title') ?>
            </div>
            <?php if (!$page): ?>
            <div class="form-group">
                <label class="form-label" for="slug">Address</label>
                <input class="form-control<?= invalid_class($errors, 'slug') ?>" id="slug" name="slug" maxlength="80" required pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= e($v['slug']) ?>" placeholder="refund-policy"<?= field_aria($errors, 'slug') ?>>
                <p class="form-help">Shown as page.php?slug=<em>address</em>. Cannot be changed later.</p>
                <?= field_error($errors, 'slug') ?>
            </div>
            <?php endif; ?>
            <div class="form-group">
                <label class="form-label" for="content">Text</label>
                <?php if (($page['slug'] ?? '') === 'faq'): ?>
                <p class="form-help mt-0">Write each question as <strong>Heading 3</strong> with the answer below it. The homepage shows the first four questions.</p>
                <?php endif; ?>
                <textarea class="form-control code-textarea<?= invalid_class($errors, 'content') ?>" id="content" name="content" rows="18" data-rich-editor<?= field_aria($errors, 'content') ?>><?= e($v['content']) ?></textarea>
                <p class="form-help">Allowed: headings, paragraphs, bold, italic, underline, lists, quotes and links. Anything else (scripts, images, styles) is removed when saving.</p>
                <?= field_error($errors, 'content') ?>
            </div>
        </div>
    </div>

    <div class="stack">
        <div class="card">
            <div class="card-header"><h2>Publishing</h2></div>
            <div class="card-body">
                <div class="form-group">
                    <label class="form-label" for="status">Status</label>
                    <select class="form-select<?= invalid_class($errors, 'status') ?>" id="status" name="status" <?= $core ? 'disabled' : '' ?>>
                        <option value="published" <?= $v['status'] === 'published' ? 'selected' : '' ?>>Published</option>
                        <option value="draft" <?= $v['status'] === 'draft' ? 'selected' : '' ?>>Draft (hidden)</option>
                    </select>
                    <?php if ($core): ?><p class="form-help">Core pages are always published.</p><?php endif; ?>
                    <?= field_error($errors, 'status') ?>
                </div>
                <label class="check mb-3"><input type="checkbox" name="show_in_footer" value="1" <?= (int) $v['show_in_footer'] ? 'checked' : '' ?>> <span>Link in the website footer</span></label>
                <div class="form-group">
                    <label class="form-label" for="sort_order">Order in the footer</label>
                    <input class="form-control<?= invalid_class($errors, 'sort_order') ?>" type="number" id="sort_order" name="sort_order" min="-9999" max="9999" value="<?= e((string) $v['sort_order']) ?>"<?= field_aria($errors, 'sort_order') ?>>
                    <?= field_error($errors, 'sort_order') ?>
                </div>
                <div class="form-group">
                    <label class="form-label" for="meta_description">Search engine description <span class="text-muted">(optional)</span></label>
                    <textarea class="form-control<?= invalid_class($errors, 'meta_description') ?>" id="meta_description" name="meta_description" rows="3" maxlength="255"<?= field_aria($errors, 'meta_description') ?>><?= e((string) $v['meta_description']) ?></textarea>
                    <?= field_error($errors, 'meta_description') ?>
                </div>
                <button class="btn btn-primary btn-block" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Save page</button>
                <a class="btn btn-ghost btn-block mt-2" href="<?= e(admin_url('pages.php')) ?>">Back to pages</a>
            </div>
        </div>
        <?php if (in_array($page['slug'] ?? '', ['terms', 'privacy'], true)): ?>
        <div class="alert alert-warning"><i class="fa-solid fa-scale-balanced" aria-hidden="true"></i><div class="alert-body">Legal text: have it reviewed by a lawyer for your jurisdiction before launch.</div></div>
        <?php endif; ?>
    </div>
</form>
<?php include __DIR__ . '/include/footer.php'; ?>
