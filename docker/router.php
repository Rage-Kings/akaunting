<?php

/**
 * Router for PHP's built-in web server (local development with Laravel Sail).
 *
 * Akaunting expects the web root to be the project root (root index.php, assets
 * under /public/...), like the bundled .htaccess / nginx config. `artisan serve`
 * uses public/ as the web root, which breaks every asset URL. This script
 * emulates the .htaccess rules: only static assets are served directly,
 * everything else goes through the front controller.
 */

$root = dirname(__DIR__);

$uri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '');

$assets = 'ico|gif|jpg|jpeg|png|webp|js|css|map|json|less|sass|woff|woff2|eot|ttf|otf|svg|xls|xlsx|txt';

$servable = preg_match('#^/(public|modules|vendor)/.+\.(' . $assets . ')$#i', $uri)
    || in_array($uri, ['/manifest.json', '/serviceworker.js'], true);

if ($servable) {
    $file = realpath($root . $uri);

    if ($file !== false && is_file($file) && str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
        return false;
    }
}

require $root . '/index.php';
