<?php
/**
 * Serves a provider's private ID document (uploads/private/ is denied over HTTP).
 * Only admins with the "providers" permission; never cached; every view is written to the activity log.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/include/auth.php';
require_permission('providers');

$id = int_param('provider');
$row = $id ? $db->getData('SELECT id, id_document_file FROM providers WHERE id = ?', [$id]) : null;
$path = ($row && $row['id_document_file'] && str_starts_with($row['id_document_file'], 'private/'))
    ? upload_abs_path($row['id_document_file'])
    : null;

if ($path === null || !is_file($path)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Document not found.');
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
$allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
if (!isset($allowed[$mime])) {
    http_response_code(415);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Unsupported document type.');
}

log_activity('provider.document_view', 'provider', $id);

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="provider-' . $id . '-id.' . $allowed[$mime] . '"');
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
readfile($path);
