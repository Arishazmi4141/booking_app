<?php
/**
 * Website content helpers. Loaded automatically by config/config.php.
 *
 * clean_html() is the allowlist sanitizer for CMS page HTML (CLAUDE.md §10.2 XSS): page.php runs it on output,
 * and the page editor (Phase 11) runs it again before saving. Anything not on the list is removed:
 * unknown tags are unwrapped (their text is kept), dangerous tags are dropped with their content,
 * and only safe attributes survive (links: http/https/mailto/tel or a relative path).
 */

const CLEAN_HTML_TAGS = [
    'p' => ['class'], 'br' => [], 'hr' => [],
    'h2' => ['class'], 'h3' => ['class'], 'h4' => ['class'],
    'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [],
    'ul' => ['class'], 'ol' => ['class'], 'li' => ['class'],
    'blockquote' => [], 'a' => ['href', 'title'], 'span' => ['class'],
];

/** Tags removed together with everything inside them. */
const CLEAN_HTML_DROP = [
    'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button',
    'textarea', 'select', 'option', 'svg', 'math', 'template', 'noscript', 'link', 'meta', 'base', 'title', 'head',
];

/** Pages the site links to (footer, sign-up form, homepage FAQ): never deleted or unpublished in the admin. */
const CORE_PAGES = ['about', 'terms', 'privacy', 'safety', 'faq'];

function clean_html($html)
{
    $html = (string) $html;
    if (trim($html) === '') {
        return '';
    }
    $doc = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $root = $doc->getElementsByTagName('div')->item(0);
    if (!$root) {
        return '';
    }
    clean_html_children($root);

    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $doc->saveHTML($child);
    }
    return trim($out);
}

/** Recursive part of clean_html(). */
function clean_html_children(DOMNode $node)
{
    foreach (iterator_to_array($node->childNodes) as $child) {
        if ($child instanceof DOMElement) {
            $tag = strtolower($child->tagName);
            if (in_array($tag, CLEAN_HTML_DROP, true)) {
                $node->removeChild($child);
                continue;
            }
            clean_html_children($child);
            if (!isset(CLEAN_HTML_TAGS[$tag])) {
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);   // unwrap: keep the text, lose the tag
                }
                $node->removeChild($child);
                continue;
            }
            foreach (iterator_to_array($child->attributes) as $attr) {
                $name = strtolower($attr->name);
                $value = trim($attr->value);
                $keep = in_array($name, CLEAN_HTML_TAGS[$tag], true);
                if ($keep && $name === 'href') {
                    $keep = safe_link($value);
                }
                if ($keep && $name === 'class') {
                    $keep = (bool) preg_match('/^ql-[a-z0-9-]+( ql-[a-z0-9-]+)*$/', $value);   // editor formatting classes only
                }
                if (!$keep) {
                    $child->removeAttribute($attr->name);
                }
            }
            if ($tag === 'a' && $child->hasAttribute('href') && preg_match('#^https?://#i', $child->getAttribute('href'))) {
                $child->setAttribute('rel', 'noopener noreferrer nofollow');
            }
        } elseif (!($child instanceof DOMText)) {
            $node->removeChild($child);   // comments, processing instructions, …
        }
    }
}

/** True for http(s)/mailto/tel links and relative links (no other scheme such as javascript: or data:). */
function safe_link($href)
{
    $compact = strtolower(preg_replace('/[\x00-\x20]+/', '', (string) $href));
    if ($compact === '') {
        return false;
    }
    if (preg_match('/^[a-z][a-z0-9+.-]*:/', $compact)) {
        return (bool) preg_match('/^(https?|mailto|tel):/', $compact);
    }
    return true;
}

/** A published CMS page by slug, or null. */
function find_page($slug)
{
    global $db;
    if (!is_string($slug) || !preg_match('/^[a-z0-9-]{1,80}$/', $slug)) {
        return null;
    }
    return $db->getData("SELECT * FROM pages WHERE slug = ? AND status = 'published'", [$slug]) ?: null;
}

/**
 * Question/answer pairs from a FAQ page: each <h3> is a question, the text until the next heading is its answer.
 * Used for the homepage FAQ teaser so the answers stay editable in one place (the "faq" CMS page).
 */
function faq_items($html, $limit = 4)
{
    $html = clean_html($html);
    if ($html === '') {
        return [];
    }
    $doc = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $items = [];
    $current = null;
    foreach ($doc->getElementsByTagName('div')->item(0)->childNodes as $node) {
        $name = $node instanceof DOMElement ? strtolower($node->tagName) : '';
        if ($name === 'h3') {
            if ($current && $current['a'] !== '') {
                $items[] = $current;
            }
            $current = ['q' => trim($node->textContent), 'a' => ''];
        } elseif (in_array($name, ['h2', 'h4'], true)) {
            if ($current && $current['a'] !== '') {
                $items[] = $current;
            }
            $current = null;
        } elseif ($current) {
            $current['a'] = trim($current['a'] . ' ' . trim(preg_replace('/\s+/', ' ', $node->textContent)));
        }
    }
    if ($current && $current['a'] !== '') {
        $items[] = $current;
    }
    return array_slice($items, 0, $limit);
}
