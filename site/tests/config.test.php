<?php
declare(strict_types=1);

/**
 * Test configuration: temp copies of the fixture DBs, cache/logs in a temp dir, fixed secret,
 * in-memory mail (or Mailpit for HTTP/e2e runs), generous rate limits unless overridden.
 * Usage: $config = (require 'tests/config.test.php')($tmpDir, $overrides);
 */
return static function (string $tmp, array $overrides = []): array {
    $root = dirname(__DIR__);
    @mkdir($tmp, 0777, true);
    @mkdir($tmp . '/files/Test_User', 0777, true);
    if (!is_file($tmp . '/site.db')) {
        // Fixture + any newer migrations, as on the live site; renamed into place only when complete.
        $new = $tmp . '/site.db.' . bin2hex(random_bytes(4));
        copy($root . '/tests/fixtures/site_sample.db', $new);
        (new Cosmo\Db\Migrator(new Cosmo\Db\Database($new), $root . '/migrations'))->migrate();
        rename($new, $tmp . '/site.db');
    }
    // A legacy per-user file and an image attachment used by tests.
    file_put_contents($tmp . '/files/Test_User/hello.txt', "hello\n");
    file_put_contents($tmp . '/files/Test_User/evil.html', '<script>alert(1)</script>');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
    file_put_contents($tmp . '/files/Test_User/dot.png', $png);
    $base = [
        'site_db' => $tmp . '/site.db',
        'arxiv_db' => $root . '/tests/fixtures/arxiv_sample.db',
        'arxiv_db_immutable' => true,
        'ratelimit_db' => $tmp . '/ratelimit.db',
        'var_dir' => $tmp . '/var',
        'files_dir' => $tmp . '/files',
        'base_url' => 'https://cosmocoffee.info',
        'secret' => 'test-secret-0123456789',
        'debug' => true,
        'twig_cache' => false,
        'request_log' => true,
        'testing' => true,
        'mail_transport' => 'memory',
        'smtp' => ['host' => getenv('SMTP_HOST') ?: 'mailpit', 'port' => (int) (getenv('SMTP_PORT') ?: 1025), 'secure' => '', 'from' => 'coffeepot@cosmocoffee.info'],
        'http_fetch' => static fn (string $url) => str_contains($url, 'inspirehep')
            ? "@article{Test:2026abc,\n    author = \"Someone\",\n    title = \"{A test}\",\n    eprint = \"2607.19471\",\n}\n" : '',
        'rate_limits' => [
            'login_ip' => [1000, 600], 'login_user' => [1000, 600], 'register' => [1000, 3600], 'reset' => [1000, 3600],
            'reset_user' => [1000, 3600], 'anon_render' => [100000, 60], 'search' => [1000, 60], 'post' => [1000, 600],
            'preview' => [1000, 600], 'upload' => [1000, 3600], 'bibtex_anon' => [1000, 3600],
        ],
    ];
    foreach ($overrides as $k => $v) {
        $base[$k] = is_array($v) && isset($base[$k]) && is_array($base[$k]) ? array_replace($base[$k], $v) : $v;
    }
    return $base;
};
