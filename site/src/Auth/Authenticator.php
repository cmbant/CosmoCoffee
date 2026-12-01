<?php
declare(strict_types=1);

namespace Cosmo\Auth;

use Cosmo\Clock;
use Cosmo\Db\Database;
use Cosmo\Http\Request;

/**
 * Resolves the logged-in user from the cc_login cookie (or migrates a legacy phpBB autologin cookie),
 * and performs login/logout.
 */
final class Authenticator
{
    public const LEGACY_PREFIX = 'phpbb3_p5d3a';

    public function __construct(
        private Database $db,
        private LoginTokens $tokens,
        private Csrf $csrf,
        private Clock $clock,
    ) {}

    public function resolve(Request $r, string $ip): Session
    {
        $s = new Session();
        $cookie = $r->cookie(LoginTokens::COOKIE);
        if ($cookie !== null && $cookie !== '') {
            $v = $this->tokens->validate($cookie, $r->userAgent(), $ip);
            $user = $v ? $this->activeUser((int) $v['token']['user_id']) : null;
            if ($v && $user) {
                $s->user = $user;
                $s->token = $v['token'];
                $s->csrf = $this->csrf->tokenForSelector((string) $v['token']['selector']);
                if ($v['refreshed']) {
                    $s->addCookie(LoginTokens::COOKIE, $cookie, LoginTokens::cookieOptions(true));
                    $this->db->run('UPDATE users SET last_visit = ? WHERE id = ?', [$this->clock->now(), $user['id']]);
                }
                return $s;
            }
            // Invalid/expired/revoked: clear it so we don't keep checking.
            $s->addCookie(LoginTokens::COOKIE, '', ['max_age' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
        }

        // Legacy phpBB "remember me" cookies: only looked at when present (bots never send them).
        $u = $r->cookie(self::LEGACY_PREFIX . '_u');
        $k = $r->cookie(self::LEGACY_PREFIX . '_k');
        if ($u !== null || $k !== null || $r->cookie(self::LEGACY_PREFIX . '_sid') !== null) {
            foreach (['_u', '_k', '_sid'] as $suffix) {
                $s->addCookie(self::LEGACY_PREFIX . $suffix, '', ['max_age' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
            }
            if ($u !== null && $k !== null && ctype_digit($u) && $this->tokens->consumeLegacy((int) $u, $k)) {
                $user = $this->activeUser((int) $u);
                if ($user) {
                    $this->login($s, $user, true, $r, $ip);
                }
            }
        }
        return $s;
    }

    /** @return array<string,mixed>|null */
    public function activeUser(int $id): ?array
    {
        return $this->db->one("SELECT * FROM users WHERE id = ? AND status = 'active'", [$id]);
    }

    public function login(Session $s, array $user, bool $persistent, Request $r, string $ip): void
    {
        $t = $this->tokens->create((int) $user['id'], $persistent, $r->userAgent(), $ip);
        $s->user = $user;
        $s->token = $this->db->one('SELECT * FROM login_tokens WHERE id = ?', [$t['id']]);
        $s->csrf = $this->csrf->tokenForSelector($t['selector']);
        $s->addCookie(LoginTokens::COOKIE, $t['cookie'], LoginTokens::cookieOptions($persistent));
        $this->db->run('UPDATE users SET last_visit = ? WHERE id = ?', [$this->clock->now(), $user['id']]);
    }

    public function logout(Session $s): void
    {
        if ($s->token) {
            $this->tokens->revoke((int) $s->token['id']);
        }
        $s->user = null;
        $s->token = null;
        $s->csrf = '';
        $s->addCookie(LoginTokens::COOKIE, '', ['max_age' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    }
}
