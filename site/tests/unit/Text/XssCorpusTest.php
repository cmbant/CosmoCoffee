<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Text;

use Cosmo\Text\BbcodeRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class XssCorpusTest extends TestCase
{
    use SafeHtml;

    /** @return array<string, array{0:string}> */
    public static function vectors(): array
    {
        $v = [
            'js url' => '[url=javascript:alert(1)]x[/url]',
            'js url mixed case' => '[url=JaVaScRiPt:alert(1)]x[/url]',
            'js url leading space' => '[url= javascript:alert(1)]x[/url]',
            'js url quoted leading space' => '[url=" javascript:alert(1)"]x[/url]',
            'js url tab entity' => '[url=java&#x09;script:alert(1)]x[/url]',
            'js url named entity' => '[url=javascript&colon;alert(1)]x[/url]',
            'js url numeric colon' => '[url=javascript&#58;alert(1)]x[/url]',
            'js url real tab' => "[url=\"java\tscript:alert(1)\"]x[/url]",
            'js url newline' => "[url=\"java\nscript:alert(1)\"]x[/url]",
            'js url nul' => "[url=\"java\0script:alert(1)\"]x[/url]",
            'js url unicode ws' => "[url=\"java\u{2028}script:alert(1)\"]x[/url]",
            'js url bare' => '[url]javascript:alert(1)[/url]',
            'js url encoded slash' => '[url=javascript://%0aalert(1)]x[/url]',
            'data url' => '[url=data:text/html,<script>alert(1)</script>]x[/url]',
            'data url b64' => '[url=data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==]x[/url]',
            'vbscript' => '[url=vbscript:msgbox(1)]x[/url]',
            'file scheme' => '[url=file:///etc/passwd]x[/url]',
            'attr injection url' => '[url=http://a.com" onmouseover="alert(1)]x[/url]',
            'attr injection url single' => "[url=http://a.com' onmouseover='alert(1)]x[/url]",
            'attr injection url bare' => '[url]http://a.com"onmouseover="alert(1)[/url]',
            'tag injection url' => '[url=http://a.com/><script>alert(1)</script>]x[/url]',
            'js img' => '[img]javascript:alert(1)[/img]',
            'js img entity' => '[img]java&#115;cript:alert(1)[/img]',
            'img onerror' => '[img]x" onerror="alert(1)[/img]',
            'img onerror https' => '[img]https://a.com/x.png" onerror="alert(1)[/img]',
            'img onerror single' => "[img]https://a.com/x.png' onerror='alert(1)[/img]",
            'img data' => '[img]data:image/svg+xml,<svg onload=alert(1)>[/img]',
            'img protocol relative' => '[img]//evil.example/x.png[/img]',
            'img http' => '[img]http://evil.example/x.png[/img]',
            'color injection' => '[color=red;background:url(x)]x[/color]',
            'color expression' => '[color=expression(alert(1))]x[/color]',
            'color quote' => '[color="red\"><script>alert(1)</script>"]x[/color]',
            'color url' => '[color=url(javascript:alert(1))]x[/color]',
            'color hex bad' => '[color=#12345]x[/color]',
            'size huge' => '[size=999999]x[/size]',
            'size injection' => '[size=100;position:fixed]x[/size]',
            'size neg' => '[size=-5]x[/size]',
            'size zero' => '[size=0]x[/size]',
            'quote injection' => '[quote="x\"><script>alert(1)</script>"]y[/quote]',
            'quote injection 2' => '[quote="<img src=x onerror=alert(1)>"]y[/quote]',
            'quote unquoted' => '[quote=<script>alert(1)</script>]y[/quote]',
            'quote meta' => '[quote="a" post_id="1\" onclick=\"x" time=2 user_id=3]y[/quote]',
            'raw script' => '<script>alert(1)</script>',
            'raw img' => '<img src=x onerror=alert(1)>',
            'raw svg' => '<svg/onload=alert(1)>',
            'raw iframe' => '<iframe src="javascript:alert(1)"></iframe>',
            'raw entity script' => '&lt;script&gt;alert(1)&lt;/script&gt; &#60;script&#62;',
            'raw in code' => '[code]<script>alert(1)</script>[/code]',
            'raw in latex' => '[latex]</span><script>alert(1)</script>[/latex]',
            'raw in math' => '[math]<img src=x onerror=alert(1)>[/math]',
            'raw in email' => '[email]"><script>alert(1)</script>@x.com[/email]',
            'email attr' => '[email=a@b.com" onclick="alert(1)]x[/email]',
            'email js' => '[email=javascript:alert(1)]x[/email]',
            'list type' => '[list="a\" onclick=\"x"][*]x[/list]',
            'list type 2' => '[list=a" onclick="alert(1)][*]x[/list]',
            'code lang' => '[code=php" onclick="alert(1)]x[/code]',
            'attachment idx' => '[attachment=0" onclick="x]f[/attachment]',
            'attachment name' => '[attachment=0]<script>alert(1)</script>[/attachment]',
            'misnested' => '[b][i]x[/b][/i]',
            'misnested quote' => '[b][quote]x[/b][/quote]',
            'unclosed quotes' => '[quote][quote]x',
            'lone closer' => '[/b]',
            'lone closers' => '[/quote][/list][/url][/code][/*][/color]',
            'unclosed code' => '[code]<b>x',
            'unclosed url' => '[url=http://a.com]x',
            'unclosed img' => '[img]https://a.com/x.png',
            'list junk' => '[list]<b>x[*][*][*]y[/list][*]z',
            'tag soup' => '[b][[i]][/[/b]]]]',
            'deep quote' => str_repeat('[quote]', 50) . 'x' . str_repeat('[/quote]', 50),
            'deep bold' => str_repeat('[b]', 500) . 'x' . str_repeat('[/b]', 500),
            'deep list' => str_repeat('[list][*]', 200) . 'x',
            'url in url' => '[url=http://a.com][url=http://b.com]x[/url][/url]',
            'url in url raw' => '[url=http://a.com][url]http://b.com[/url][/url]',
            'autolink quote' => 'http://a.com/"onmouseover="alert(1)',
            'autolink angle' => 'http://a.com/<script>alert(1)</script>',
            'autolink js in text' => 'javascript:alert(1) www.a.com/"><b>',
            'email autolink' => 'a"onmouseover="alert(1)@b.com <x@y.com>',
            'arxiv attr' => '"1234.5678" astro-ph/0311381" [1234.5678"] [astro-ph/0311381"]',
            'null bytes' => "[b]\0x[/b]\0<\0script>",
            'invalid utf8' => "\xC3\x28 \xff[b]x[/b]",
            'bidi/zero width' => "[url=http://a.com/\u{202e}x]y[/url]",
            'long attr' => '[url=' . str_repeat('a', 5000) . ']x[/url] [quote=' . str_repeat('"', 1000) . ']',
            'case tags' => '[B]x[/B][QUOTE]y[/QUOTE][URL=javascript:alert(1)]z[/URL][CODE]c[/CODE][IMG]javascript:x[/IMG]',
        ];
        return array_map(static fn(string $s): array => [$s], $v);
    }

    #[DataProvider('vectors')]
    public function testOutputIsSafeAndWellFormed(string $bbcode): void
    {
        $r = new BbcodeRenderer();
        $html = $r->render($bbcode);
        $this->assertSafeHtml($html, "input: $bbcode");
        $this->assertStringNotContainsStringIgnoringCase('<script', $html);
        $this->assertDoesNotMatchRegularExpression('/<[^>]*\son\w+\s*=/i', $html);
        $this->assertDoesNotMatchRegularExpression('/(?:href|src)="\s*(?:javascript|data|vbscript):/i', $html);

        // Same with an attachment list present and through hideEmails().
        $att = [['id' => 1, 'filename' => '"><b>.png', 'mimetype' => 'image/png', 'filesize' => 1, 'comment' => '<i>']];
        $this->assertSafeHtml($r->renderPost($bbcode, $att), "with attachments: $bbcode");
        $this->assertSafeHtml(BbcodeRenderer::hideEmails($html));
    }

    public function testRejectedUrlsProduceNoLink(): void
    {
        $r = new BbcodeRenderer();
        foreach ([
            '[url=javascript:alert(1)]x[/url]', '[url=JaVaScRiPt:alert(1)]x[/url]', '[url= javascript:alert(1)]x[/url]',
            '[url=java&#x09;script:alert(1)]x[/url]', '[url=data:text/html,x]x[/url]', '[url]javascript:alert(1)[/url]',
            '[url=vbscript:x]x[/url]', "[url=\"java\tscript:alert(1)\"]x[/url]",
        ] as $bb) {
            $html = $r->render($bb);
            $this->assertStringNotContainsString('<a ', $html, $bb);
            $this->assertStringNotContainsString('href', $html, $bb);
        }
        foreach (['[img]javascript:alert(1)[/img]', '[img]data:image/png;base64,AAAA[/img]'] as $bb) {
            $this->assertStringNotContainsString('<img', $r->render($bb), $bb);
        }
    }

    public function testRawScriptIsEscapedText(): void
    {
        $html = (new BbcodeRenderer())->render('<script>alert(1)</script>');
        $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testNoStyleOtherThanAllowedForms(): void
    {
        $r = new BbcodeRenderer();
        $html = $r->render('[color=#F00]a[/color][color=#ff0000]b[/color][color=Red]c[/color][size=10]d[/size][size=150]e[/size][size=9999]f[/size]');
        preg_match_all('/style="([^"]*)"/', $html, $m);
        $this->assertSame(['color:#f00', 'color:#ff0000', 'color:red', 'font-size:50%', 'font-size:150%', 'font-size:200%'], $m[1]);
    }

    public function testVeryLargeAdversarialInputsAreFast(): void
    {
        $r = new BbcodeRenderer();
        $cases = [
            str_repeat('[b]', 66000),
            str_repeat('[quote="', 25000),
            str_repeat('[b="x ', 30000),
            str_repeat('[', 200000),
            str_repeat('[url=http://x.com]a', 10000),
            str_repeat('[b][i]x[/b]', 18000),
            str_repeat('a.b-c', 40000),
            str_repeat('1234.5678 www.a.b a@b.cc http://a.b/c(d) ', 4500),
            '[list]' . str_repeat('[*]a', 50000) . '[/list]',
            'http://' . str_repeat('a(', 100000),
        ];
        foreach ($cases as $i => $c) {
            $t = microtime(true);
            $html = $r->render($c);
            $dt = microtime(true) - $t;
            $this->assertLessThan(1.0, $dt, "case $i took {$dt}s");
            $this->assertSafeHtml($html, "perf case $i");
        }
    }
}
