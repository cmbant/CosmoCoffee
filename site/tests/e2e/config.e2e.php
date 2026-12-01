<?php
// Config for the e2e server: fresh copy of the sample DB in $COSMO_E2E_DIR, real SMTP to Mailpit.
$dir = getenv('COSMO_E2E_DIR') ?: sys_get_temp_dir() . '/cc-e2e';
$c = (require dirname(__DIR__) . '/config.test.php')($dir, [
    'base_url' => getenv('COSMO_E2E_BASE') ?: 'http://127.0.0.1:8090',
    'mail_transport' => 'smtp',
    'debug' => true,
]);
unset($c['http_fetch']);
$c['http_fetch'] = static fn (string $url) => str_contains($url, 'inspirehep') ? "@article{E2E:2026,\n  title = \"{E2E}\",\n}\n" : '';
return $c;
