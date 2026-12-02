<?php
declare(strict_types=1);

// Front controller: the only place that touches superglobals / emits output.
$root = dirname(__DIR__);
date_default_timezone_set('UTC');
require $root . '/vendor/autoload.php';
$configFile = getenv('COSMO_CONFIG') ?: $root . '/config.php';
if (!is_file($configFile)) {
    // The dev config (debug on, public secret) is only ever used for local requests.
    // Judged on the TCP peer address only: Host/SERVER_NAME is client-controlled. Private ranges cover
    // the devcontainer (requests arrive from the Docker gateway); Cloudflare/public peers never match.
    $peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $local = $peer !== '' && filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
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
