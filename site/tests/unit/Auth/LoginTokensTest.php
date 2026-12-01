<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Auth;

use Cosmo\Auth\LoginTokens;
use Cosmo\Db\Database;
use Cosmo\Db\Migrator;
use Cosmo\FixedClock;
use PHPUnit\Framework\TestCase;

final class LoginTokensTest extends TestCase
{
    private Database $db;
    private FixedClock $clock;
    private LoginTokens $tokens;

    protected function setUp(): void
    {
        $this->db = new Database(':memory:');
        (new Migrator($this->db, dirname(__DIR__, 3) . '/migrations'))->migrate();
        $this->db->run("INSERT INTO users (id, username, username_clean) VALUES (5, 'A', 'a'), (6, 'B', 'b')");
        $this->clock = new FixedClock(1_800_000_000);
        $this->tokens = new LoginTokens($this->db, $this->clock);
    }

    public function testCreateAndValidate(): void
    {
        $t = $this->tokens->create(5, true, 'UA', '1.2.3.4');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}:[A-Za-z0-9_-]{43}$/', $t['cookie']);
        $v = $this->tokens->validate($t['cookie']);
        $this->assertNotNull($v);
        $this->assertSame(5, (int) $v['token']['user_id']);
        $this->assertFalse($v['refreshed']);
        // Only a hash of the validator is stored.
        $row = $this->db->one('SELECT * FROM login_tokens');
        $this->assertStringNotContainsString(explode(':', $t['cookie'])[1], json_encode($row));
    }

    public function testRejectsTamperedOrMalformed(): void
    {
        $t = $this->tokens->create(5, true);
        [$sel, $val] = explode(':', $t['cookie']);
        $this->assertNull($this->tokens->validate($sel . ':' . strrev($val)));
        $this->assertNull($this->tokens->validate($sel));
        $this->assertNull($this->tokens->validate(''));
        $this->assertNull($this->tokens->validate("' OR 1=1 --:x"));
    }

    public function testSlidingExpiryKeepsActiveUsersLoggedInForever(): void
    {
        $t = $this->tokens->create(5, true);
        // Use the site every 300 days for 3 years: never logged out.
        for ($i = 0; $i < 4; $i++) {
            $this->clock->advance(300 * 86400);
            $v = $this->tokens->validate($t['cookie']);
            $this->assertNotNull($v, "visit $i");
            $this->assertTrue($v['refreshed']);
            $this->assertSame($this->clock->now() + LoginTokens::LIFETIME, (int) $v['token']['expires']);
        }
        // Within a day: no write, no refresh.
        $this->clock->advance(3600);
        $this->assertFalse($this->tokens->validate($t['cookie'])['refreshed']);
    }

    public function testExpiresAfter400DaysIdle(): void
    {
        $t = $this->tokens->create(5, true);
        $this->clock->advance(401 * 86400);
        $this->assertNull($this->tokens->validate($t['cookie']));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM login_tokens'));
    }

    public function testSessionTokenExpiresAfterOneDayIdle(): void
    {
        $t = $this->tokens->create(5, false);
        $this->clock->advance(20 * 3600);
        $this->assertNotNull($this->tokens->validate($t['cookie']));
        $this->clock->advance(20 * 3600); // 20h after last use: still fine
        $this->assertNotNull($this->tokens->validate($t['cookie']));
        $this->clock->advance(25 * 3600);
        $this->assertNull($this->tokens->validate($t['cookie']));
        $this->assertArrayNotHasKey('max_age', LoginTokens::cookieOptions(false));
        $this->assertSame(400 * 86400, LoginTokens::cookieOptions(true)['max_age']);
    }

    public function testRevocation(): void
    {
        $a = $this->tokens->create(5, true);
        $b = $this->tokens->create(5, true);
        $c = $this->tokens->create(6, true);
        $this->tokens->revokeAll(5, $a['id']);
        $this->assertNotNull($this->tokens->validate($a['cookie']));
        $this->assertNull($this->tokens->validate($b['cookie']));
        $this->assertNotNull($this->tokens->validate($c['cookie']));
        $this->tokens->revoke($a['id'], 6); // wrong user: no effect
        $this->assertNotNull($this->tokens->validate($a['cookie']));
        $this->tokens->revoke($a['id'], 5);
        $this->assertNull($this->tokens->validate($a['cookie']));
        $this->assertCount(1, $this->tokens->listForUser(6));
    }

    public function testLegacyPhpbbKeyIsConsumedOnce(): void
    {
        $now = $this->clock->now();
        $this->db->run("INSERT INTO login_tokens (selector, validator_hash, user_id, created, last_used, expires, legacy) VALUES ('legacy-x', ?, 5, ?, ?, ?, 1)",
            [md5('rawkey123456'), $now, $now, $now + 1000]);
        $this->assertFalse($this->tokens->consumeLegacy(6, 'rawkey123456'), 'wrong user');
        $this->assertFalse($this->tokens->consumeLegacy(5, 'otherkey12345'), 'wrong key');
        $this->assertNull($this->tokens->validate('legacy-x:' . str_repeat('a', 43)), 'legacy rows cannot be used as cc_login');
        $this->assertTrue($this->tokens->consumeLegacy(5, 'rawkey123456'));
        $this->assertFalse($this->tokens->consumeLegacy(5, 'rawkey123456'), 'single use');
    }

    public function testPurgeExpired(): void
    {
        $this->tokens->create(5, false);
        $this->tokens->create(5, true);
        $this->clock->advance(2 * 86400);
        $this->assertSame(1, $this->tokens->purgeExpired());
    }
}
