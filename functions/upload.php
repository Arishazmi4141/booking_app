<?php
/**
 * Secure file uploads.
 * Loaded automatically by config/config.php.
 *
 * Images are validated (size, real MIME type, dimensions) and then RE-ENCODED with GD to .webp
 * using a random filename. Re-encoding strips EXIF data and anything hidden inside the file.
 * Stored paths are relative to /uploads, e.g. "providers/3f9c…e1.webp" — save that in the database.
 *
 * Public images:   upload_image($_FILES['photo'], 'providers')
 * Private ID docs: upload_private_document($_FILES['id_document'])  → stored in uploads/private/ (no web access)
 */

const UPLOAD_IMAGE_MIMES   = ['image/jpeg', 'image/png', 'image/webp'];
const UPLOAD_MAX_IMAGE_MB  = 3;
const UPLOAD_MAX_DOC_MB    = 5;
const UPLOAD_MAX_PIXELS    = 25000000; // 25 megapixels — protects memory from "image bombs"

/** Human-readable message for PHP's $_FILES error codes. */
function upload_error_message($code)
{
    switch ((int) $code) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return 'The file is too large.';
        case UPLOAD_ERR_PARTIAL:
            return 'The file was only partly uploaded. Please try again.';
        case UPLOAD_ERR_NO_FILE:
            return 'Please choose a file.';
        default:
            return 'The file could not be uploaded. Please try again.';
    }
}

/** Absolute path of a stored upload, or null if the path tries to leave /uploads. */
function upload_abs_path($relativePath)
{
    $relativePath = str_replace('\\', '/', (string) $relativePath);
    if ($relativePath === '' || str_contains($relativePath, '..') || str_starts_with($relativePath, '/')) {
        return null;
    }
    return UPLOAD_PATH . '/' . $relativePath;
}

/** Make sure uploads/<subDir> exists. Sub-folder names: letters, numbers, dash, underscore, slash. */
function upload_prepare_dir($subDir)
{
    $subDir = trim(str_replace('\\', '/', (string) $subDir), '/');
    if ($subDir === '' || !preg_match('#^[a-z0-9_\-/]+$#i', $subDir) || str_contains($subDir, '..')) {
        return null;
    }
    $dir = UPLOAD_PATH . '/' . $subDir;
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        return null;
    }
    return $subDir;
}

function upload_random_name($extension)
{
    return bin2hex(random_bytes(16)) . '.' . $extension;
}

/** Common checks on a $_FILES entry. Returns an error message or null if OK. */
function upload_check_file($file, $maxMb)
{
    if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) {
        return 'Invalid upload.';
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return upload_error_message($file['error']);
    }
    if ($file['size'] <= 0 || $file['size'] > $maxMb * 1024 * 1024) {
        return 'The file must be smaller than ' . $maxMb . ' MB.';
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return 'Invalid upload.';
    }
    return null;
}

/** Real MIME type from the file contents (never trust the browser-sent type or extension). */
function upload_detect_mime($path)
{
    if (!is_file($path) || !is_readable($path)) {
        return '';
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    // @: antivirus software may lock a suspicious file; an unreadable file is simply rejected.
    $mime = @$finfo->file($path);
    return is_string($mime) ? $mime : '';
}

/**
 * Upload a public image (jpg/png/webp) into uploads/<subDir>.
 * Returns ['success' => bool, 'path' => 'subDir/name.webp', 'error' => string].
 */
function upload_image($file, $subDir, $maxDimension = 1600)
{
    $error = upload_check_file($file, UPLOAD_MAX_IMAGE_MB);
    if ($error) {
        return ['success' => false, 'path' => null, 'error' => $error];
    }
    return process_image($file['tmp_name'], $subDir, $maxDimension);
}

/**
 * Validate and re-encode an image file from disk into uploads/<subDir> as .webp.
 * Used by upload_image(); also callable directly from tests/CLI.
 */
function process_image($sourcePath, $subDir, $maxDimension = 1600)
{
    $fail = function ($msg) {
        return ['success' => false, 'path' => null, 'error' => $msg];
    };

    if (!function_exists('imagewebp')) {
        error_log('GD extension with WebP support is not enabled.');
        return $fail('Image processing is not available on the server.');
    }
    if (!is_file($sourcePath)) {
        return $fail('File not found.');
    }

    $mime = upload_detect_mime($sourcePath);
    if (!in_array($mime, UPLOAD_IMAGE_MIMES, true)) {
        return $fail('Only JPG, PNG or WEBP images are allowed.');
    }

    $info = @getimagesize($sourcePath);
    if ($info === false || $info[0] < 1 || $info[1] < 1 || $info['mime'] !== $mime) {
        return $fail('The file is not a valid image.');
    }
    [$width, $height] = $info;
    if ($width * $height > UPLOAD_MAX_PIXELS) {
        return $fail('The image dimensions are too large.');
    }

    $src = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($sourcePath),
        'image/png'  => @imagecreatefrompng($sourcePath),
        'image/webp' => @imagecreatefromwebp($sourcePath),
    };
    if (!$src) {
        return $fail('The image could not be read.');
    }

    // Respect phone camera rotation for JPEGs (needs the exif extension; skipped if unavailable).
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($sourcePath);
        $angle = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
        if ($angle) {
            $rotated = imagerotate($src, $angle, 0);
            if ($rotated) {
                imagedestroy($src);
                $src = $rotated;
                $width = imagesx($src);
                $height = imagesy($src);
            }
        }
    }

    // Scale down so the longest side is at most $maxDimension.
    $scale = min(1, $maxDimension / max($width, $height));
    $newW = max(1, (int) round($width * $scale));
    $newH = max(1, (int) round($height * $scale));

    $dst = imagecreatetruecolor($newW, $newH);
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $width, $height);
    imagedestroy($src);

    $subDir = upload_prepare_dir($subDir);
    if ($subDir === null) {
        imagedestroy($dst);
        return $fail('Upload folder is not available.');
    }
    $relative = $subDir . '/' . upload_random_name('webp');
    $saved = imagewebp($dst, UPLOAD_PATH . '/' . $relative, 82);
    imagedestroy($dst);

    if (!$saved) {
        return $fail('The image could not be saved.');
    }
    return ['success' => true, 'path' => $relative, 'error' => ''];
}

/**
 * Upload a private identity document (image or PDF) into uploads/private/<subDir>.
 * Images are re-encoded; PDFs are checked by signature and stored with a random name.
 */
function upload_private_document($file, $subDir = 'documents')
{
    $error = upload_check_file($file, UPLOAD_MAX_DOC_MB);
    if ($error) {
        return ['success' => false, 'path' => null, 'error' => $error];
    }
    return store_private_document($file['tmp_name'], $subDir, true);
}

/** Store a document file from disk. $isUploaded = true uses move_uploaded_file (normal requests). */
function store_private_document($sourcePath, $subDir = 'documents', $isUploaded = false)
{
    $mime = upload_detect_mime($sourcePath);
    $targetDir = 'private/' . trim($subDir, '/');

    if (in_array($mime, UPLOAD_IMAGE_MIMES, true)) {
        return process_image($sourcePath, $targetDir, 2000);
    }

    if ($mime === 'application/pdf' && file_get_contents($sourcePath, false, null, 0, 5) === '%PDF-') {
        $dir = upload_prepare_dir($targetDir);
        if ($dir === null) {
            return ['success' => false, 'path' => null, 'error' => 'Upload folder is not available.'];
        }
        $relative = $dir . '/' . upload_random_name('pdf');
        $target = UPLOAD_PATH . '/' . $relative;
        $ok = $isUploaded ? move_uploaded_file($sourcePath, $target) : copy($sourcePath, $target);
        return $ok
            ? ['success' => true, 'path' => $relative, 'error' => '']
            : ['success' => false, 'path' => null, 'error' => 'The document could not be saved.'];
    }

    return ['success' => false, 'path' => null, 'error' => 'Only JPG, PNG, WEBP or PDF documents are allowed.'];
}

/** Delete a stored upload (safe: only inside /uploads). Returns true if the file is gone. */
function delete_upload($relativePath)
{
    $path = upload_abs_path($relativePath);
    if ($path === null) {
        return false;
    }
    return !is_file($path) || unlink($path);
}
