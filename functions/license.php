<?php

function license_host()
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    return (string) preg_replace('/:\d+$/', '', $host);   
}


function license_is_allowed()
{
    
    if (!defined('LICENSE_DOMAINS') || !LICENSE_DOMAINS) {
        return true;
    }
    $host = license_host();
    if ($host === '') {
        return true;   
    }
    foreach (LICENSE_DOMAINS as $allowed) {
        if (strtolower(trim((string) $allowed)) === $host) {
            return true;
        }
    }
    return false;
}

function license_check()
{
    if (PHP_SAPI === 'cli' || license_is_allowed()) {
        return;
    }
    http_response_code(403);
    header('X-Robots-Tag: noindex');
    if (function_exists('is_ajax') && is_ajax()) {
        json_response(false, 'This application is not licensed to run on this domain.', [], 403);
    }
    $css = function_exists('asset') ? asset('css/style.css') : (BASE_URL . '/css/style.css');
    $href = function_exists('e') ? e($css) : htmlspecialchars($css, ENT_QUOTES, 'UTF-8');
    exit('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>License invalid</title>'
        . '<link rel="stylesheet" href="' . $href . '"></head>'
        . '<body><main class="auth-wrap"><div class="text-center container-narrow">'
        . '<h1>License invalid</h1>'
        . '<p class="text-muted">This application is not licensed to run on this domain. '
        . 'Please contact the developer.</p></div></main></body></html>');
}
