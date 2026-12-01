<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Auth;

use Cosmo\Auth\Csrf;
use Cosmo\Http\Request;
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    public function testLoggedInTokenIsHmacOfSelector(): void
    {
        $c = new Csrf('secret');
        $t = $c->tokenForSelector('sel1');
        $this->assertSame($t, $c->tokenForSelector('sel1'));
        $this->assertNotSame($t, $c->tokenForSelector('sel2'));
        $this->assertNotSame($t, (new Csrf('other'))->tokenForSelector('sel1'));
        $ok = Request::create('POST', '/x', ['_csrf' => $t], [], ['Sec-Fetch-Site' => 'same-origin']);
        $this->assertTrue($c->checkLoggedIn($ok, 'sel1'));
        $this->assertFalse($c->checkLoggedIn($ok, 'sel2'));
        $this->assertFalse($c->checkLoggedIn(Request::create('POST', '/x', []), 'sel1'));
        $header = Request::create('POST', '/x', [], [], ['X-CSRF-Token' => $t]);
        $this->assertTrue($c->checkLoggedIn($header, 'sel1'));
    }

    public function testCrossSiteRejectedEvenWithToken(): void
    {
        $c = new Csrf('secret');
        $t = $c->tokenForSelector('s');
        $this->assertFalse($c->checkLoggedIn(Request::create('POST', '/x', ['_csrf' => $t], [], ['Sec-Fetch-Site' => 'cross-site']), 's'));
        $this->assertFalse($c->checkLoggedIn(Request::create('POST', '/x', ['_csrf' => $t], [], ['Origin' => 'https://evil.example']), 's'));
        $this->assertTrue($c->checkLoggedIn(Request::create('POST', '/x', ['_csrf' => $t], [], ['Origin' => 'https://cosmocoffee.info']), 's'));
    }

    public function testAnonymousDoubleSubmit(): void
    {
        $c = new Csrf('secret');
        $tok = $c->newAnonToken();
        $this->assertTrue($c->checkAnon(Request::create('POST', '/login', ['_csrf' => $tok], ['cc_csrf' => $tok])));
        $this->assertFalse($c->checkAnon(Request::create('POST', '/login', ['_csrf' => $tok], [])));
        $this->assertFalse($c->checkAnon(Request::create('POST', '/login', ['_csrf' => 'x'], ['cc_csrf' => $tok])));
        $this->assertFalse($c->checkAnon(Request::create('POST', '/login', ['_csrf' => ''], ['cc_csrf' => ''])));
    }
}
