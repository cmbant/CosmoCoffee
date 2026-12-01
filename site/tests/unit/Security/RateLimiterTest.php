<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Security;

use Cosmo\FixedClock;
use Cosmo\Security\RateLimiter;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase
{
    public function testFixedWindow(): void
    {
        $file = sys_get_temp_dir() . '/rl-' . bin2hex(random_bytes(4)) . '.db';
        $clock = new FixedClock(1_800_000_000 - (1_800_000_000 % 600));
        $rl = new RateLimiter($file, $clock, ['login' => [3, 600]]);
        $this->assertSame(0, $rl->hit('login', 'ip1'));
        $this->assertSame(0, $rl->hit('login', 'ip1'));
        $this->assertSame(0, $rl->hit('login', 'ip1'));
        $this->assertSame(600, $rl->hit('login', 'ip1'), '4th hit blocked, retry after window end');
        $this->assertSame(0, $rl->hit('login', 'ip2'), 'other keys unaffected');
        $this->assertSame(0, $rl->hit('unknown-bucket', 'ip1'));
        $clock->advance(100);
        $this->assertSame(500, $rl->blocked('login', 'ip1'));
        $this->assertCount(1, $rl->recentBlocks());
        $clock->advance(500);
        $this->assertSame(0, $rl->hit('login', 'ip1'), 'new window');
        $rl->reset('login', 'ip1');
        $this->assertSame(0, $rl->blocked('login', 'ip1'));
        @unlink($file);
    }
}
