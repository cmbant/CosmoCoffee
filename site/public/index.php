<?php
declare(strict_types=1);

// Front controller: the only place that touches superglobals / emits output.
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$configFile = getenv('COSMO_CONFIG') ?: $root . '/config.php';
if (!is_file($configFile)) {
    // The dev config (debug on, public secret) is only ever used for local requests.
    $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) || str_starts_with((string) ($_SERVER['SERVER_NAME'] ?? ''), 'localhost');
    if (!$local) {
        http_response_code(503);
        exit('Site not configured.');
    }
    $configFile = $root . '/config.dev.php';
}
$config = require $configFile;

$app = new Cosmo\App($config);
$request = Cosmo\Http\Request::fromGlobals();
$response = $app->handle($request);
$response->send($request->method === 'HEAD');
