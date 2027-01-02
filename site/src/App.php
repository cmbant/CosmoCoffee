<?php
declare(strict_types=1);

namespace Cosmo;

use Cosmo\Arxiv\ArxivRepository;
use Cosmo\Auth\Authenticator;
use Cosmo\Auth\Csrf;
use Cosmo\Auth\LoginTokens;
use Cosmo\Auth\PasswordHasher;
use Cosmo\Auth\Session;
use Cosmo\Cache\PageCache;
use Cosmo\Db\Database;
use Cosmo\Http\HttpException;
use Cosmo\Http\Request;
use Cosmo\Http\Response;
use Cosmo\Http\Router;
use Cosmo\Mail\Mailer;
use Cosmo\Mail\MemoryMailer;
use Cosmo\Mail\SmtpMailer;
use Cosmo\Security\ClientIp;
use Cosmo\Security\RateLimiter;
use Cosmo\Text\BbcodeRenderer;
use Cosmo\View\View;

/**
 * Application container + request pipeline. handle() is pure: no echo/header/exit/superglobals,
 * so tests can drive the whole app in-process.
 */
final class App
{
    public readonly Clock $clock;
    private ?Database $db = null;
    private ?ArxivRepository $arxiv = null;
    private ?View $view = null;
    private ?Mailer $mailer = null;
    private ?RateLimiter $rateLimiter = null;
    private ?PageCache $pageCache = null;
    private ?Router $router = null;
    private ?BbcodeRenderer $renderer = null;
    private ?Settings $settings = null;
    public readonly PasswordHasher $hasher;

    /** Current request state (set in handle()). */
    public Session $session;
    public string $ip = '';

    /** @param array<string,mixed> $config see config.php.dist */
    public function __construct(public readonly array $config, ?Clock $clock = null, ?Mailer $mailer = null)
    {
        $secret = (string) ($config['secret'] ?? '');
        if (strlen($secret) < 16 || str_contains($secret, 'CHANGE-ME')) {
            throw new \RuntimeException('config: set a random "secret" of at least 32 characters');
        }
        $this->clock = $clock ?? new SystemClock();
        $this->mailer = $mailer;
        $this->hasher = new PasswordHasher();
        $this->session = new Session();
    }

    // ---------------------------------------------------------------- services

    public function db(): Database
    {
        return $this->db ??= new Database($this->config['site_db']);
    }

    public function arxiv(): ArxivRepository
    {
        return $this->arxiv ??= new ArxivRepository(
            new Database($this->config['arxiv_db'], true, (bool) ($this->config['arxiv_db_immutable'] ?? false))
        );
    }

    public function settings(): Settings
    {
        return $this->settings ??= new Settings($this->db());
    }

    public function view(): View
    {
        if ($this->view === null) {
            $cache = ($this->config['twig_cache'] ?? true) ? $this->config['var_dir'] . '/twig' : null;
            $this->view = new View(dirname(__DIR__) . '/templates', $cache, (bool) ($this->config['debug'] ?? false));
        }
        return $this->view;
    }

    public function mailer(): Mailer
    {
        if ($this->mailer === null) {
            $this->mailer = ($this->config['mail_transport'] ?? 'smtp') === 'memory'
                ? new MemoryMailer()
                : new SmtpMailer($this->config['smtp']);
        }
        return $this->mailer;
    }

    public function rateLimiter(): RateLimiter
    {
        return $this->rateLimiter ??= new RateLimiter($this->config['ratelimit_db'], $this->clock, $this->config['rate_limits'] ?? []);
    }

    public function pageCache(): PageCache
    {
        return $this->pageCache ??= new PageCache($this->config['var_dir'] . '/cache');
    }

    public function renderer(): BbcodeRenderer
    {
        return $this->renderer ??= new BbcodeRenderer();
    }

    public function tokens(): LoginTokens
    {
        return new LoginTokens($this->db(), $this->clock);
    }

    public function csrf(): Csrf
    {
        return new Csrf((string) $this->config['secret']);
    }

    public function auth(): Authenticator
    {
        return new Authenticator($this->db(), $this->tokens(), $this->csrf(), $this->clock);
    }

    public function baseUrl(): string
    {
        return rtrim((string) ($this->config['base_url'] ?? 'https://cosmocoffee.info'), '/');
    }

    // ---------------------------------------------------------------- pipeline

    public function handle(Request $r): Response
    {
        $start = microtime(true);
        $this->session = new Session();
        // Topic visibility changes at midnight UTC, including in feeds and listings.
        $midnight = (intdiv($this->clock->now(), 86400) + 1) * 86400;
        $cacheStatus = '-';
        $ranges = ClientIp::loadRanges($this->config['var_dir'] . '/cloudflare_ips.txt');
        $this->ip = (new ClientIp($ranges))->resolve($r->remoteAddr(), $r->header('cf-connecting-ip'));

        try {
            $resp = $this->preRoute($r);
            if ($resp === null) {
                $anonymous = $this->isAnonymousRequest($r);
                if (!$anonymous) {
                    // Resolve cookies up front: an invalid/expired cookie must not buy an uncached, unthrottled render.
                    $this->session = $this->auth()->resolve($r, $this->ip);
                    $r->attributes['auth_resolved'] = true;
                }
                // Fast path: cached anonymous page, no database touched (for genuinely cookie-less requests).
                if (!$this->session->loggedIn() && $r->isGetLike()) {
                    $hit = $this->pageCache()->get($this->cacheKey($r), $this->clock->now());
                    if ($hit !== null) {
                        $cacheStatus = 'HIT';
                        $r->attributes['cache_ttl'] = $hit['ttl']; // keeps the CDN's s-maxage in line with what is left
                        $resp = new Response($hit['body'], 200, ['Content-Type' => $hit['type'], 'X-Cache' => 'HIT']);
                    } else {
                        $cacheStatus = 'MISS';
                        $isFile = (bool) preg_match('#^/(files/|download/file\.php|cosmo_files\.php)#', $r->path);
                        $wait = $isFile ? 0 : $this->rateLimiter()->hit('anon_render', $this->ip);
                        if ($wait > 0) {
                            throw new HttpException(429, '', ['Retry-After' => (string) $wait]);
                        }
                    }
                }
                if ($resp === null) {
                    $resp = $this->dispatch($r);
                    if ($anonymous && $r->isGetLike() && $resp->status === 200 && isset($r->attributes['cache_ttl'])
                        && !$this->session->loggedIn() && !$this->session->cookies) {
                        $now = $this->clock->now();
                        $r->attributes['cache_ttl'] = min(max(0, $midnight - $now), $r->attributes['cache_ttl']);
                        $this->pageCache()->put($this->cacheKey($r), $resp->header('Content-Type') ?? 'text/html; charset=utf-8',
                            $resp->body, (int) $r->attributes['cache_ttl'], $now);
                        $resp->setHeader('X-Cache', 'MISS');
                    }
                }
            }
        } catch (\Cosmo\Controller\RedirectException $e) {
            $resp = Response::redirect($e->url, $e->status);
        } catch (HttpException $e) {
            $resp = $this->errorPage($e->status, $e->getMessage());
            foreach ($e->headers as $k => $v) {
                $resp->setHeader($k, $v);
            }
        } catch (\Throwable $e) {
            $this->logError($e, $r);
            $msg = !empty($this->config['debug']) ? get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() : '';
            $resp = $this->errorPage(500, 'Sorry, something went wrong.' . ($msg !== '' ? "\n\n" . $msg : ''));
        }

        $this->finalize($r, $resp, max(0, $midnight - $this->clock->now()));
        $this->logRequest($r, $resp, $cacheStatus, $start);
        return $resp;
    }

    /** Anonymous = no login cookie and no legacy phpBB cookies (so we can skip auth and use the page cache). */
    public function isAnonymousRequest(Request $r): bool
    {
        return ($r->cookie(LoginTokens::COOKIE) ?? '') === ''
            && $r->cookie(Authenticator::LEGACY_PREFIX . '_k') === null
            && $r->cookie(Authenticator::LEGACY_PREFIX . '_u') === null
            && $r->cookie(Authenticator::LEGACY_PREFIX . '_sid') === null;
    }

    public function cacheKey(Request $r): string
    {
        $q = $r->query;
        ksort($q);
        return $r->path . ($q ? '?' . http_build_query($q) : '');
    }

    /** Requests handled before auth/routing: sid stripping. */
    private function preRoute(Request $r): ?Response
    {
        if ($r->isGetLike() && array_key_exists('sid', $r->query)) {
            $q = $r->query;
            unset($q['sid']);
            $path = implode('/', array_map('rawurlencode', explode('/', $r->path)));
            return Response::redirect('/' . ltrim($path, '/') . ($q ? '?' . http_build_query($q) : ''), 301);
        }
        return null;
    }

    private function dispatch(Request $r): Response
    {
        $match = $this->router()->match($r->method, $r->path);
        $r->attributes['route'] = $match['route'];
        if (!$this->isAnonymousRequest($r) && empty($r->attributes['auth_resolved'])) {
            $this->session = $this->auth()->resolve($r, $this->ip);
        }
        if ($r->isPost() && empty($r->attributes['csrf_exempt'])) {
            // Logged-in POSTs are checked here; anonymous POST handlers (login, register, reset) check checkAnon().
            if ($this->session->loggedIn() && !$this->csrf()->checkLoggedIn($r, (string) $this->session->token['selector'])
                && !in_array($match['route'], self::ANON_POST_ROUTES, true)) {
                throw new HttpException(403, 'Your form could not be verified (CSRF). Please go back, reload the page and try again.');
            }
        }
        $resp = ($match['handler'])($r, $match['params']);
        return $resp;
    }

    /** POST routes that also accept anonymous users and do their own CSRF check. */
    public const ANON_POST_ROUTES = ['/login', '/register', '/forgot-password', '/reset-password', '/activate', '/review-registration'];

    private function router(): Router
    {
        if ($this->router === null) {
            $this->router = new Router();
            Routes::register($this->router, $this);
        }
        return $this->router;
    }

    /** Headers common to all responses; cookies from the session; cache policy. */
    private function finalize(Request $r, Response $resp, int $untilMidnight): void
    {
        foreach ($this->session->cookies as $c) {
            $resp->cookies[] = $c;
        }
        $resp->setHeader('X-Content-Type-Options', 'nosniff');
        $sensitive = $r->hasQ('token') || $r->hasQ('k');
        $resp->setHeader('Referrer-Policy', $sensitive ? 'no-referrer' : 'strict-origin-when-cross-origin');
        if ($resp->header('X-Frame-Options') === null) {
            $resp->setHeader('X-Frame-Options', 'SAMEORIGIN');
        }
        $ct = (string) $resp->header('Content-Type');
        if (str_starts_with($ct, 'text/html') && $resp->header('Content-Security-Policy') === null) {
            $resp->setHeader('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                "script-src 'self' https://cdn.jsdelivr.net",
                "style-src 'self' 'unsafe-inline'",
                "img-src 'self' https: data:",
                "font-src 'self' https://cdn.jsdelivr.net data:",
                "connect-src 'self'",
                "frame-ancestors 'self'",
                "form-action 'self'",
                "base-uri 'self'",
                "object-src 'none'",
            ]));
        }
        if ($sensitive) {
            $resp->setHeader('Cache-Control', 'private, no-store');
        } elseif ($resp->header('Cache-Control') === null) {
            if ($this->session->loggedIn() || $resp->cookies || !$this->isAnonymousRequest($r) || $r->isPost()) {
                $resp->setHeader('Cache-Control', 'private, no-store');
            } elseif ($resp->status >= 500) {
                $resp->setHeader('Cache-Control', 'no-store');
            } elseif ($resp->status === 200) {
                // The time left, not the original lifetime, so no Age header is sent with page cache hits.
                $ttl = min($untilMidnight, (int) ($r->attributes['cache_ttl'] ?? 60));
                $resp->setHeader('Cache-Control', 'public, max-age=' . min(60, $ttl) . ', s-maxage=' . $ttl);
            } elseif ($resp->status === 301) {
                $resp->setHeader('Cache-Control', 'public, max-age=86400');
            } elseif ($resp->status === 404 || $resp->status === 410) {
                $resp->setHeader('Cache-Control', 'public, max-age=300');
            } else {
                $resp->setHeader('Cache-Control', 'no-store');
            }
        }
        $resp->setHeader('Vary', 'Cookie');
        if ($r->method === 'HEAD') {
            $resp->body = '';
        }
    }

    public function errorPage(int $status, string $message): Response
    {
        try {
            return $this->view()->render('error.html.twig', [
                'status' => $status, 'message' => $message, 'session' => $this->session,
                'csrf' => $this->session->csrf, 'nav' => '',
            ], $status);
        } catch (\Throwable) {
            return Response::text($status . ' ' . $message, $status);
        }
    }

    private function logError(\Throwable $e, Request $r): void
    {
        $line = sprintf("[%s] %s %s: %s in %s:%d\n%s\n", gmdate('c'), $r->method, $r->path, $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString());
        $dir = $this->config['var_dir'] . '/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/error.log', $line, FILE_APPEND | LOCK_EX);
        if (!empty($this->config['log_errors_to_stderr'])) {
            error_log($line);
        }
    }

    /** Cheap tab-separated request log, one file per day (read by the admin traffic page). */
    private function logRequest(Request $r, Response $resp, string $cache, float $start): void
    {
        if (empty($this->config['request_log'])) {
            return;
        }
        $dir = $this->config['var_dir'] . '/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $ms = (int) round((microtime(true) - $start) * 1000);
        $clean = static fn (string $s) => str_replace(["\t", "\n", "\r"], ' ', $s);
        $line = implode("\t", [
            // Keep only the path. Query strings can contain one-time activation/reset tokens.
            $this->clock->now(), $this->ip, $r->method, $clean(mb_substr($r->path, 0, 300)), $resp->status, $cache, $ms,
            $this->session->id(), $clean($r->userAgent()),
        ]) . "\n";
        @file_put_contents($dir . '/requests-' . gmdate('Y-m-d', $this->clock->now()) . '.tsv', $line, FILE_APPEND | LOCK_EX);
    }
}
