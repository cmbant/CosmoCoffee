<?php
declare(strict_types=1);

namespace Cosmo\Auth;

use Cosmo\Http\Request;

/**
 * CSRF protection.
 * - Logged in: token = HMAC(app_secret, login-token selector). Stateless, valid as long as the login.
 * - Anonymous POSTs (login/register/reset): same-origin check (Origin / Sec-Fetch-Site) plus a
 *   double-submit cookie (cc_csrf) set only by those pages.
 */
final class Csrf
{
    public const FIELD = '_csrf';
    public const ANON_COOKIE = 'cc_csrf';

    public function __construct(private string $secret) {}

    public function tokenForSelector(string $selector): string
    {
        return LoginTokens::b64(hash_hmac('sha256', 'csrf|' . $selector, $this->secret, true));
    }

    public function checkLoggedIn(Request $r, string $selector): bool
    {
        $given = $r->p(self::FIELD) ?: $r->header('x-csrf-token');
        return $given !== '' && hash_equals($this->tokenForSelector($selector), $given) && $this->sameOrigin($r);
    }

    public function newAnonToken(): string
    {
        return LoginTokens::b64(random_bytes(24));
    }

    public function checkAnon(Request $r): bool
    {
        $cookie = $r->cookie(self::ANON_COOKIE) ?? '';
        $given = $r->p(self::FIELD);
        return $cookie !== '' && strlen($cookie) >= 20 && hash_equals($cookie, $given) && $this->sameOrigin($r);
    }

    /**
     * Reject explicit cross-site requests. Browsers send Sec-Fetch-Site and/or Origin on POST;
     * if neither is present (old clients, curl) we rely on the token alone.
     */
    public function sameOrigin(Request $r): bool
    {
        $site = $r->header('sec-fetch-site');
        if ($site !== '' && !in_array($site, ['same-origin', 'none'], true)) {
            return false;
        }
        $origin = $r->header('origin');
        if ($origin === 'null' && $site !== 'same-origin') {
            return false; // opaque origin (sandboxed frame, cross-origin redirect chain, data: URL)
        }
        if ($origin !== '' && $origin !== 'null') {
            $host = parse_url($origin, PHP_URL_HOST);
            $port = parse_url($origin, PHP_URL_PORT);
            $originHost = $host . ($port ? ':' . $port : '');
            if (strcasecmp($originHost, $r->header('host')) !== 0) {
                return false;
            }
        }
        return true;
    }
}
