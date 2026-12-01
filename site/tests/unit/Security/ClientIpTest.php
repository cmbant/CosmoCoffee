<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Security;

use Cosmo\Security\ClientIp;
use PHPUnit\Framework\TestCase;

final class ClientIpTest extends TestCase
{
    public function testCidr(): void
    {
        $this->assertTrue(ClientIp::inCidr('173.245.48.1', '173.245.48.0/20'));
        $this->assertTrue(ClientIp::inCidr('173.245.63.255', '173.245.48.0/20'));
        $this->assertFalse(ClientIp::inCidr('173.245.64.0', '173.245.48.0/20'));
        $this->assertTrue(ClientIp::inCidr('2606:4700::1', '2606:4700::/32'));
        $this->assertFalse(ClientIp::inCidr('2606:4701::1', '2606:4700::/32'));
        $this->assertFalse(ClientIp::inCidr('1.2.3.4', '2606:4700::/32'));
        $this->assertFalse(ClientIp::inCidr('garbage', '1.0.0.0/8'));
        $this->assertTrue(ClientIp::inCidr('10.1.2.3', '10.1.2.3'));
    }

    public function testTrustsCfHeaderOnlyFromCloudflare(): void
    {
        $ip = new ClientIp(ClientIp::CLOUDFLARE_DEFAULT);
        $this->assertSame('8.8.8.8', $ip->resolve('173.245.48.10', '8.8.8.8'));
        $this->assertSame('203.0.113.9', $ip->resolve('203.0.113.9', '8.8.8.8'), 'spoofed header from non-Cloudflare client ignored');
        $this->assertSame('173.245.48.10', $ip->resolve('173.245.48.10', 'not-an-ip'));
        $this->assertSame('173.245.48.10', $ip->resolve('173.245.48.10', ''));
    }
}
