<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\App;
use Cosmo\Http\HttpException;
use Cosmo\Http\Request;
use Cosmo\Http\Response;

abstract class Controller
{
    public function __construct(protected App $app) {}

    /** Render a page template with the common layout variables. */
    protected function render(Request $r, string $template, array $vars = [], int $status = 200): Response
    {
        $s = $this->app->session;
        $base = [
            'session' => $s,
            'me' => $s->user,
            'csrf' => $s->csrf,
            'path' => $r->path,
            'base_url' => $this->app->baseUrl(),
            'canonical' => $vars['canonical'] ?? $r->path,
            'noindex' => $vars['noindex'] ?? false,
            'flash' => $r->q('msg') !== '' ? self::flashMessage($r->q('msg')) : '',
            'assets_version' => $this->app->config['assets_version'] ?? self::assetsVersion(),
            'mathjax' => $vars['mathjax'] ?? false,
            'clubs_url' => $this->clubsUrl(),
        ];
        return $this->app->view()->render($template, $vars + $base, $status);
    }

    /** "Journal clubs" nav target: straight to the club when the user belongs to exactly one. */
    private function clubsUrl(): string
    {
        $uid = $this->app->session->id();
        if (!$uid) {
            return '/clubs';
        }
        $ids = $this->app->db()->all('SELECT club_id FROM club_members WHERE user_id = ? LIMIT 2', [$uid]);
        return count($ids) === 1 ? '/club/' . (int) $ids[0]['club_id'] : '/clubs';
    }

    private static function assetsVersion(): string
    {
        static $v = null;
        $dir = dirname(__DIR__, 2) . '/public/assets/';
        return $v ??= substr(md5((string) @filemtime($dir . 'site.css') . (string) @filemtime($dir . 'site.js') . (string) @filemtime($dir . 'mathjax-config.js')), 0, 8);
    }

    /** Short fixed messages after redirect-after-POST (no free text in URLs). */
    private static function flashMessage(string $key): string
    {
        return match ($key) {
            'saved' => 'Saved.',
            'loggedout' => 'You have been logged out.',
            'pwchanged' => 'Your password has been changed.',
            'activated' => 'Your account is active. Welcome!',
            'reset' => 'Your password has been reset and you are now logged in.',
            'signedout' => 'Device signed out.',
            'bookmarked' => 'Bookmark added.',
            'deleted' => 'Deleted.',
            'posted' => 'Your message has been posted.',
            default => '',
        };
    }

    /** Mark the response as cacheable for anonymous users (page cache + CDN). */
    protected function cacheable(Request $r, int $ttl): void
    {
        $r->attributes['cache_ttl'] = $ttl;
    }

    protected function requireUser(Request $r): array
    {
        if (!$this->app->session->loggedIn()) {
            if ($r->isGetLike()) {
                throw new RedirectException('/login?redirect=' . rawurlencode($r->uri()));
            }
            throw new HttpException(403, 'Please log in first.');
        }
        return $this->app->session->user;
    }

    protected function requireStaff(Request $r): void
    {
        $this->requireUser($r);
        if (!$this->app->session->isStaff()) {
            throw new HttpException(403);
        }
    }

    protected function requireAdmin(Request $r): void
    {
        $this->requireUser($r);
        if (!$this->app->session->isAdmin()) {
            throw new HttpException(403);
        }
    }

    /** Throttle by IP (and optionally another key). */
    protected function throttle(string $bucket, string $key): void
    {
        $wait = $this->app->rateLimiter()->hit($bucket, $key);
        if ($wait > 0) {
            throw new HttpException(429, '', ['Retry-After' => (string) $wait]);
        }
    }

    protected function redirect(string $url, int $status = 303): Response
    {
        return Response::redirect($url, $status);
    }

    /** Only allow local redirect targets. */
    protected static function safeRedirect(string $target, string $default = '/'): string
    {
        if ($target === '' || $target[0] !== '/' || str_starts_with($target, '//') || str_contains($target, '\\')
            || preg_match('/[\x00-\x1f]/', $target)) {
            return $default;
        }
        return $target;
    }

    protected function notFound(): never
    {
        throw HttpException::notFound();
    }
}
