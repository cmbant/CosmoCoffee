<?php
declare(strict_types=1);

namespace Cosmo\Tests;

use Cosmo\App;
use Cosmo\FixedClock;
use Cosmo\Http\Request;
use Cosmo\Http\Response;
use Cosmo\Mail\MemoryMailer;
use PHPUnit\Framework\TestCase;

/**
 * Drives App::handle() in-process against copies of the fixture DBs, with a cookie jar like a browser.
 */
abstract class AppTestCase extends TestCase
{
    public const PASSWORD = 'correct horse battery';
    /** 2026-08-06 12:00 UTC: the day after the last date in arxiv_sample.db */
    public const NOW = 1786017600;

    protected App $app;
    protected FixedClock $clock;
    protected MemoryMailer $mail;
    protected string $tmp;
    /** @var array<string,string> */
    protected array $jar = [];
    protected array $configOverrides = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/cc-test-' . bin2hex(random_bytes(6));
        $config = (require dirname(__DIR__) . '/tests/config.test.php')($this->tmp, $this->configOverrides);
        $this->clock = new FixedClock(self::NOW);
        $this->mail = new MemoryMailer();
        $this->app = new App($config, $this->clock, $this->mail);
        $this->jar = [];
    }

    protected function tearDown(): void
    {
        unset($this->app);
        gc_collect_cycles();
        self::rmrf($this->tmp);
    }

    protected function newApp(): App
    {
        $config = (require dirname(__DIR__) . '/tests/config.test.php')($this->tmp, $this->configOverrides);
        return $this->app = new App($config, $this->clock, $this->mail);
    }

    public static function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    protected function request(string $method, string $uri, array $post = [], array $headers = [], array $files = []): Response
    {
        if ($method === 'POST') {
            $headers += ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://cosmocoffee.info'];
        }
        $r = Request::create($method, $uri, $post, $this->jar, $headers, [], $files);
        $resp = $this->app->handle($r);
        foreach ($resp->cookies as $c) {
            if (isset($c['options']['max_age']) && (int) $c['options']['max_age'] <= 0) {
                unset($this->jar[$c['name']]);
            } else {
                $this->jar[$c['name']] = $c['value'];
            }
        }
        return $resp;
    }

    protected function get(string $uri, array $headers = []): Response
    {
        return $this->request('GET', $uri, [], $headers);
    }

    /** POST with the right CSRF token (logged-in token from the page, or anonymous double-submit cookie). */
    protected function post(string $uri, array $data = [], array $headers = [], array $files = []): Response
    {
        if (!array_key_exists('_csrf', $data)) {
            $data['_csrf'] = $this->csrfToken();
        }
        return $this->request('POST', $uri, $data, $headers, $files);
    }

    protected function csrfToken(): string
    {
        if (isset($this->jar['cc_login'])) {
            $selector = explode(':', $this->jar['cc_login'])[0];
            return $this->app->csrf()->tokenForSelector($selector);
        }
        if (!isset($this->jar['cc_csrf'])) {
            $this->get('/login');
        }
        return $this->jar['cc_csrf'] ?? '';
    }

    protected function login(string $username = 'Test User', string $password = self::PASSWORD, bool $remember = true): Response
    {
        $this->get('/login');
        $data = ['username' => $username, 'password' => $password, 'redirect' => '/'];
        if ($remember) {
            $data['remember'] = '1';
        }
        return $this->post('/login', $data);
    }

    protected function logoutJar(): void
    {
        $this->jar = [];
    }

    protected function assertStatus(int $expected, Response $r, string $msg = ''): void
    {
        $this->assertSame($expected, $r->status, $msg . ' body: ' . substr(strip_tags($r->body), 0, 500) . ' Location: ' . ($r->header('Location') ?? ''));
    }

    protected function assertRedirect(string $to, Response $r, ?int $status = null): void
    {
        $this->assertContains($r->status, $status ? [$status] : [301, 302, 303], 'Expected redirect, got ' . $r->status . ': ' . substr(strip_tags($r->body), 0, 300));
        $this->assertSame($to, $r->header('Location'));
    }

    protected function db(): \Cosmo\Db\Database
    {
        return $this->app->db();
    }
}
