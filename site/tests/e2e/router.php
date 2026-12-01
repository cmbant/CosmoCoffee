<?php
// Router for `php -S` used by the e2e tests: serve real files from public/, everything else via index.php.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = dirname(__DIR__, 2) . '/public' . $path;
if ($path !== '/' && is_file($file) && !str_ends_with($file, '.php')) {
    return false;
}
require dirname(__DIR__, 2) . '/public/index.php';
