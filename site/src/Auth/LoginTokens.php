<?php
declare(strict_types=1);

namespace Cosmo\Auth;

use Cosmo\Clock;
use Cosmo\Db\Database;

/**
 * Long-lived login tokens ("selector:validator" cookie, only sha256(validator) stored).
 *
 * - Persistent tokens live 400 days and slide: when last_used is > 1 day old the expiry is pushed to
 *   now + 400 days and the cookie is re-sent (at most one write per user per day).
 * - Non-persistent ("remember me" unticked) tokens use a session cookie and expire after 1 day idle.
 * - No rotation and no IP/UA binding (both cause random logouts).
 */
final class LoginTokens
{
    public const COOKIE = 'cc_login';
    public const LIFETIME = 400 * 86400;
    public const SESSION_IDLE = 86400;
    public const SLIDE_AFTER = 86400;
    public const SESSION_SLIDE_AFTER = 600;

    public function __construct(private Database $db, private Clock $clock) {}

    /** @return array{cookie:string,id:int,selector:string,persistent:bool} */
    public function create(int $userId, bool $persistent, string $userAgent = '', string $ip = ''): array
    {
        $selector = self::b64(random_bytes(16));
        $validator = self::b64(random_bytes(32));
        $now = $this->clock->now();
        $this->db->run(
            'INSERT INTO login_tokens (selector, validator_hash, user_id, created, last_used, expires, persistent, user_agent, ip)
             VALUES (?,?,?,?,?,?,?,?,?)',
            [$selector, hash('sha256', $validator), $userId, $now, $now,
             $now + ($persistent ? self::LIFETIME : self::SESSION_IDLE), $persistent ? 1 : 0,
             mb_substr($userAgent, 0, 300), $ip]
        );
        return ['cookie' => $selector . ':' . $validator, 'id' => $this->db->lastId(), 'selector' => $selector, 'persistent' => $persistent];
    }

    /**
     * Validate a cookie value.
     * @return array{token:array<string,mixed>,refreshed:bool}|null refreshed = expiry was extended (re-send the cookie)
     */
    public function validate(string $cookie, string $userAgent = '', string $ip = ''): ?array
    {
        if (!preg_match('/^([A-Za-z0-9_-]{16,32}):([A-Za-z0-9_-]{32,64})$/D', $cookie, $m)) {
            return null;
        }
        $row = $this->db->one('SELECT * FROM login_tokens WHERE selector = ? AND legacy = 0', [$m[1]]);
        if ($row === null || !hash_equals((string) $row['validator_hash'], hash('sha256', $m[2]))) {
            return null;
        }
        $now = $this->clock->now();
        if ((int) $row['expires'] <= $now) {
            $this->db->run('DELETE FROM login_tokens WHERE id = ?', [$row['id']]);
            return null;
        }
        $persistent = (int) $row['persistent'] === 1;
        $slideAfter = $persistent ? self::SLIDE_AFTER : self::SESSION_SLIDE_AFTER;
        $refreshed = false;
        if ($now - (int) $row['last_used'] >= $slideAfter) {
            $row['last_used'] = $now;
            $row['expires'] = $now + ($persistent ? self::LIFETIME : self::SESSION_IDLE);
            $this->db->run(
                'UPDATE login_tokens SET last_used = ?, expires = ?, user_agent = ?, ip = ? WHERE id = ?',
                [$now, $row['expires'], mb_substr($userAgent, 0, 300) ?: $row['user_agent'], $ip ?: $row['ip'], $row['id']]
            );
            $refreshed = $persistent;
        }
        return ['token' => $row, 'refreshed' => $refreshed];
    }

    /**
     * Legacy phpBB persistent login: cookies <prefix>_u (user id) and <prefix>_k (raw key);
     * phpbb_sessions_keys.key_id = md5(raw key). On success the legacy row is consumed.
     */
    public function consumeLegacy(int $userId, string $rawKey): bool
    {
        if ($userId <= 1 || !preg_match('/^[A-Za-z0-9]{8,64}$/D', $rawKey)) {
            return false;
        }
        $row = $this->db->one(
            'SELECT id, expires FROM login_tokens WHERE legacy = 1 AND user_id = ? AND validator_hash = ?',
            [$userId, md5($rawKey)]
        );
        if ($row === null) {
            return false;
        }
        $this->db->run('DELETE FROM login_tokens WHERE id = ?', [$row['id']]);
        return (int) $row['expires'] > $this->clock->now();
    }

    public function revoke(int $tokenId, ?int $userId = null): void
    {
        if ($userId === null) {
            $this->db->run('DELETE FROM login_tokens WHERE id = ?', [$tokenId]);
        } else {
            $this->db->run('DELETE FROM login_tokens WHERE id = ? AND user_id = ?', [$tokenId, $userId]);
        }
    }

    public function revokeAll(int $userId, ?int $exceptTokenId = null): void
    {
        $this->db->run('DELETE FROM login_tokens WHERE user_id = ? AND id <> ?', [$userId, $exceptTokenId ?? 0]);
    }

    /** @return list<array<string,mixed>> */
    public function listForUser(int $userId): array
    {
        return $this->db->all(
            'SELECT id, created, last_used, expires, persistent, user_agent, ip, legacy FROM login_tokens
             WHERE user_id = ? AND expires > ? ORDER BY last_used DESC',
            [$userId, $this->clock->now()]
        );
    }

    public function purgeExpired(): int
    {
        return $this->db->run('DELETE FROM login_tokens WHERE expires <= ?', [$this->clock->now()])->rowCount();
    }

    /** Cookie options for a token: persistent tokens get Max-Age 400 days, others are session cookies. */
    public static function cookieOptions(bool $persistent): array
    {
        $o = ['path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'];
        if ($persistent) {
            $o['max_age'] = self::LIFETIME;
        }
        return $o;
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
