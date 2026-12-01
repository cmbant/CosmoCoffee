<?php
declare(strict_types=1);

/**
 * Anonymous crawler / bot test (NEW_SITE_PLAN §9.2 item 5), driving App::handle() in-process on a
 * copy of the sample DB.
 *
 *   php tests/crawl.php [--max=5000]
 *
 * Pass 1 behaves like a polite bot (skips rel=nofollow links and robots.txt Disallow paths); pass 2
 * like a rude bot (follows every link). Asserts: the URL set is finite and well under the cap, no
 * sid=/token in URLs, no Set-Cookie on anonymous responses, no 5xx, no GET changes the database,
 * noindex pages carry the robots meta, p95 latency below a threshold, and hammering an expensive
 * uncached endpoint yields 429 + Retry-After.
 */

use Cosmo\App;
use Cosmo\FixedClock;
use Cosmo\Http\Request;
use Cosmo\Mail\MemoryMailer;

require dirname(__DIR__) . '/vendor/autoload.php';

$max = 5000;
foreach ($argv as $a) {
    if (str_starts_with($a, '--max=')) {
        $max = (int) substr($a, 6);
    }
}
$tmp = sys_get_temp_dir() . '/cc-crawl-' . bin2hex(random_bytes(4));
$failures = [];
$fail = static function (string $m) use (&$failures) {
    $failures[] = $m;
    fwrite(STDERR, "FAIL: $m\n");
};

$robots = [];
foreach (file(dirname(__DIR__) . '/public/robots.txt') ?: [] as $line) {
    if (trim($line) === '' && $robots) {
        break; // only the "User-agent: *" group
    }
    if (preg_match('#^Disallow:\s*(\S+)#', $line, $m)) {
        $robots[] = $m[1];
    }
}
$disallowed = static function (string $url) use ($robots): bool {
    foreach ($robots as $rule) {
        $re = '#^' . str_replace('\*', '.*', preg_quote($rule, '#')) . '#';
        if (preg_match($re, $url)) {
            return true;
        }
    }
    return false;
};

function dbChecksum(string $file): string
{
    $pdo = new PDO('sqlite:' . $file);
    $h = '';
    foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'posts_fts%' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        foreach ($pdo->query("SELECT * FROM \"$t\" ORDER BY 1") as $row) {
            $h = md5($h . $t . serialize($row));
        }
    }
    return $h;
}

$exit = 0;
foreach (['polite' => true, 'rude' => false] as $mode => $polite) {
    $dir = "$tmp/$mode";
    $config = (require __DIR__ . '/config.test.php')($dir, ['request_log' => false]);
    $app = new App($config, new FixedClock(1786017600), new MemoryMailer());
    $before = dbChecksum($config['site_db']);

    $queue = ['/'];
    $seen = ['/' => true];
    $times = [];
    $statuses = [];
    $n = 0;
    while ($queue && $n < $max) {
        $url = array_shift($queue);
        $n++;
        $t = microtime(true);
        $resp = $app->handle(Request::create('GET', $url, [], [], ['User-Agent' => 'CrawlTest/1.0']));
        $times[] = (microtime(true) - $t) * 1000;
        $statuses[$resp->status] = ($statuses[$resp->status] ?? 0) + 1;
        // Only the anonymous account forms may set a cookie (the double-submit CSRF cookie).
        if ($resp->cookies && !preg_match('#^/(login|register|forgot-password|reset-password|activate)(\?|$)#', $url)) {
            $fail("[$mode] Set-Cookie on anonymous GET $url");
        }
        if ($resp->status >= 500) {
            $fail("[$mode] $resp->status on $url");
        }
        if (preg_match('/[?&](sid|token|_csrf|k)=/', $url)) {
            $fail("[$mode] token-like parameter in crawled URL $url");
        }
        $links = [];
        if (in_array($resp->status, [301, 302, 303], true)) {
            $links[] = [(string) $resp->header('Location'), false];
        } elseif ($resp->status === 200 && str_starts_with((string) $resp->header('Content-Type'), 'text/html')) {
            $html = $resp->body;
            if ($disallowed($url) && !str_contains($html, '<meta name="robots" content="noindex,nofollow">')) {
                $fail("[$mode] robots-disallowed page without noindex meta: $url");
            }
            if (str_contains($html, '?sid=') || preg_match('/href="[^"]*[?&](sid|_csrf)=/', $html)) {
                $fail("[$mode] sid/csrf in a link on $url");
            }
            preg_match_all('#<a\s[^>]*href="([^"]+)"[^>]*>#i', $html, $m, PREG_SET_ORDER);
            foreach ($m as $a) {
                $links[] = [html_entity_decode($a[1], ENT_QUOTES | ENT_HTML5), (bool) preg_match('/rel="[^"]*nofollow/', $a[0])];
            }
        }
        foreach ($links as [$href, $nofollow]) {
            if ($polite && $nofollow) {
                continue;
            }
            $href = preg_replace('#^https?://cosmocoffee\.info#', '', $href) ?? $href;
            if ($href === '' || $href[0] !== '/' || str_starts_with($href, '//')) {
                continue; // external
            }
            $href = (string) preg_replace('/#.*$/', '', $href);
            if ($polite && $disallowed($href)) {
                continue;
            }
            if (!isset($seen[$href])) {
                $seen[$href] = true;
                $queue[] = $href;
            }
        }
    }
    sort($times);
    $p95 = $times ? $times[(int) floor(0.95 * (count($times) - 1))] : 0;
    ksort($statuses);
    printf("[%s] %d URLs crawled (%d discovered), statuses %s, p95 %.0f ms\n", $mode, $n, count($seen), json_encode($statuses), $p95);
    if ($n >= $max || $queue) {
        $fail("[$mode] crawl did not terminate below the cap ($n requests, " . count($queue) . ' queued)');
    }
    if ($p95 > 500) {
        $fail("[$mode] p95 latency $p95 ms > 500 ms");
    }
    unset($app);
    gc_collect_cycles();
    if (dbChecksum($config['site_db']) !== $before) {
        $fail("[$mode] a GET request changed the database");
    }
}

// Hammer an expensive uncached endpoint: distinct arXiv dates bypass the page cache.
$config = (require __DIR__ . '/config.test.php')("$tmp/hammer", ['request_log' => false, 'rate_limits' => ['anon_render' => [60, 60]]]);
$app = new App($config, new FixedClock(1786017600), new MemoryMailer());
$got429 = null;
for ($i = 0; $i < 80; $i++) {
    $r = $app->handle(Request::create('GET', '/forum/11?page=' . (1 + $i % 3) . '&x=' . $i, [], [], ['User-Agent' => 'Hammer']));
    $r2 = $app->handle(Request::create('GET', '/arxiv/2026-08-0' . (3 + $i % 3) . '?junk=' . $i));
    foreach ([$r, $r2] as $resp) {
        if ($resp->status === 429) {
            $got429 = $resp;
            break 2;
        }
    }
}
if ($got429 === null || !$got429->header('Retry-After')) {
    $fail('hammering did not produce 429 with Retry-After');
} else {
    echo 'Hammer: 429 after ' . ($i * 2) . ' requests, Retry-After ' . $got429->header('Retry-After') . "s\n";
}
// Cached pages stay free: once cached, the same URL never hits the limiter.
$app2 = new App((require __DIR__ . '/config.test.php')("$tmp/cached", ['request_log' => false, 'rate_limits' => ['anon_render' => [2, 60]]]), new FixedClock(1786017600), new MemoryMailer());
$codes = [];
for ($i = 0; $i < 20; $i++) {
    $codes[] = $app2->handle(Request::create('GET', '/forums'))->status;
}
if (array_unique($codes) !== [200]) {
    $fail('cached page was rate limited: ' . json_encode(array_count_values($codes)));
}

(function (string $d) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($d);
})($tmp);

echo $failures ? count($failures) . " crawl failure(s)\n" : "Crawl test passed\n";
exit($failures ? 1 : 0);
