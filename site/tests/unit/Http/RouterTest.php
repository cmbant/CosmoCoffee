<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Http;

use Cosmo\Http\HttpException;
use Cosmo\Http\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    public function testPatternsWithQuantifiers(): void
    {
        $r = new Router();
        $r->get('/arxiv/{date:\d{4}-\d{2}-\d{2}}', fn () => 'date');
        $r->get('/topic/{id:\d+}', fn () => 'topic');
        $r->get('/discuss/{tag:.+}', fn () => 'discuss');
        $r->post('/topic/{id:\d+}/reply', fn () => 'reply');
        $this->assertSame(['date' => '2026-08-05'], $r->match('GET', '/arxiv/2026-08-05')['params']);
        $this->assertSame('42', $r->match('HEAD', '/topic/42')['params']['id']);
        $this->assertSame('astro-ph/0301001', $r->match('GET', '/discuss/astro-ph/0301001')['params']['tag']);
        try {
            $r->match('GET', '/arxiv/2026-8-5');
            $this->fail('expected 404');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->status);
        }
        try {
            $r->match('GET', '/topic/1/reply');
            $this->fail('expected 405');
        } catch (HttpException $e) {
            $this->assertSame(405, $e->status);
        }
    }
}
