<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Text;

use Cosmo\Text\BbcodeRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

final class BbcodeRendererTest extends TestCase
{
    use SafeHtml;

    private BbcodeRenderer $r;

    protected function setUp(): void
    {
        $this->r = new BbcodeRenderer();
    }

    /** @return array<string, array{0:string,1:string}> */
    public static function simpleCases(): array
    {
        return [
            'plain escaped' => ['a < b & "c" \'d\'', 'a &lt; b &amp; &quot;c&quot; &#039;d&#039;'],
            'newlines' => ["a\r\nb\rc\nd", 'a<br>b<br>c<br>d'],
            'bold italic underline strike' => ['[b]a[/b][i]b[/i][u]c[/u][s]d[/s]', '<b>a</b><i>b</i><u>c</u><s>d</s>'],
            'case insensitive' => ['[B]a[/b] [I]b[/I]', '<b>a</b> <i>b</i>'],
            'nested' => ['[b]x [i]y[/i][/b]', '<b>x <i>y</i></b>'],
            'quote plain' => ['[quote]hi[/quote]', '<blockquote>hi</blockquote>'],
            'quote author quoted' => ['[quote="A B"]hi[/quote]', '<blockquote><cite>A B wrote:</cite>hi</blockquote>'],
            'quote author bare' => ['[quote=Bob]hi[/quote]', '<blockquote><cite>Bob wrote:</cite>hi</blockquote>'],
            'quote author with spaces unquoted' => ['[quote=Bob Smith]hi[/quote]', '<blockquote><cite>Bob Smith wrote:</cite>hi</blockquote>'],
            'quote phpbb meta ignored' => ['[quote="Bob" post_id=12 time=1500000000 user_id=5]hi[/quote]', '<blockquote><cite>Bob wrote:</cite>hi</blockquote>'],
            'quote author escaped' => ['[quote="<b>"]x[/quote]', '<blockquote><cite>&lt;b&gt; wrote:</cite>x</blockquote>'],
            'quote nested' => ['[quote="A"][quote="B"]x[/quote]y[/quote]', '<blockquote><cite>A wrote:</cite><blockquote><cite>B wrote:</cite>x</blockquote>y</blockquote>'],
            'quote layout newlines' => ["[quote=\"A\"]\nx\n[/quote]\n\nreply", '<blockquote><cite>A wrote:</cite>x</blockquote><br>reply'],
            'code' => ["[code]\na < b\n  c\n[/code]", "<pre class=\"code\"><code>a &lt; b\n  c</code></pre>"],
            'code lang' => ['[code=php]$x[/code]', '<pre class="code"><code>$x</code></pre>'],
            'code no bbcode' => ['[code][b]x[/b] http://a.com a@b.com 1234.5678[/code]', '<pre class="code"><code>[b]x[/b] http://a.com a@b.com 1234.5678</code></pre>'],
            'code unclosed runs to end' => ['a [code]b [i]c', 'a <pre class="code"><code>b [i]c</code></pre>'],
            'code then text' => ["[code]x[/code]\ny", '<pre class="code"><code>x</code></pre>y'],
            'url' => ['[url]http://a.com/x[/url]', '<a href="http://a.com/x" rel="nofollow ugc noopener">http://a.com/x</a>'],
            'url text' => ['[url=https://a.com/x?y=1&z=2]see [b]this[/b][/url]', '<a href="https://a.com/x?y=1&amp;z=2" rel="nofollow ugc noopener">see <b>this</b></a>'],
            'url relative' => ['[url=/viewtopic.php?t=1]x[/url]', '<a href="/viewtopic.php?t=1">x</a>'],
            'url own host normalised' => ['[url=http://cosmocoffee.info/viewtopic.php?t=1#p2]x[/url]', '<a href="/viewtopic.php?t=1#p2">x</a>'],
            'url own host double slash' => ['[url=http://cosmocoffee.info//evil.example/x]x[/url]', '<a href="/evil.example/x">x</a>'],
            'url own host www https' => ['[url=https://www.cosmocoffee.info/]x[/url]', '<a href="/">x</a>'],
            'url own host bare' => ['[url=https://cosmocoffee.info]x[/url]', '<a href="/">x</a>'],
            'url lookalike host' => ['[url=https://cosmocoffee.info.evil.com/x]x[/url]', '<a href="https://cosmocoffee.info.evil.com/x" rel="nofollow ugc noopener">x</a>'],
            'url files rewrite' => ['[url=http://cosmocoffee.info/files/A_B/nT.png]x[/url]', '<a href="/cosmo_files.php?file=A_B/nT.png">x</a>'],
            'url www gets http' => ['[url=www.a.com]x[/url]', '<a href="http://www.a.com" rel="nofollow ugc noopener">x</a>'],
            'url ftp' => ['[url=ftp://a.com/f]x[/url]', '<a href="ftp://a.com/f" rel="nofollow ugc noopener">x</a>'],
            'url mailto' => ['[url=mailto:a@b.com]mail[/url]', '<a class="email" href="mailto:a@b.com">mail</a>'],
            'url sid stripped' => ['[url=http://cosmocoffee.info/viewtopic.php?t=1&sid=0123456789abcdef0123456789abcdef]x[/url]', '<a href="/viewtopic.php?t=1">x</a>'],
            'url sid in middle' => ['[url=http://cosmocoffee.info/viewtopic.php?sid=0123456789abcdef0123456789abcdef&t=1&f=2]x[/url]', '<a href="/viewtopic.php?t=1&amp;f=2">x</a>'],
            'url trailing hash kept' => ['[url=http://cosmocoffee.info/viewtopic.php?t=1#]x[/url]', '<a href="/viewtopic.php?t=1#">x</a>'],
            'url unclosed literal' => ['[url=http://a.com]x', '[url=<a href="http://a.com" rel="nofollow ugc noopener">http://a.com</a>]x'],
            'email' => ['[email]a@b.com[/email]', '<a class="email" href="mailto:a@b.com">a@b.com</a>'],
            'email text' => ['[email=a@b.com]write [b]me[/b][/email]', '<a class="email" href="mailto:a@b.com">write <b>me</b></a>'],
            'email invalid' => ['[email]nope[/email]', 'nope'],
            'img https' => ['[img]https://a.com/x.png[/img]', '<img src="https://a.com/x.png" alt="" loading="lazy" class="post-img">'],
            'img relative' => ['[img]/png/x.png[/img]', '<img src="/png/x.png" alt="" loading="lazy" class="post-img">'],
            'img own host' => ['[img]http://cosmocoffee.info/png/x.png[/img]', '<img src="/png/x.png" alt="" loading="lazy" class="post-img">'],
            'img own files' => ['[img]http://cosmocoffee.info/files/Jo/x.png[/img]', '<img src="/cosmo_files.php?file=Jo/x.png" alt="" loading="lazy" class="post-img">'],
            'img http becomes link' => ['[img]http://a.com/x.png[/img]', '<a class="img-link" href="http://a.com/x.png" rel="nofollow ugc noopener">http://a.com/x.png</a>'],
            'img inside url' => ['[url=https://a.com][img]https://a.com/x.png[/img][/url]', '<a href="https://a.com" rel="nofollow ugc noopener"><img src="https://a.com/x.png" alt="" loading="lazy" class="post-img"></a>'],
            'list' => ["[list]\n[*]a\n[*]b\n[/list]", '<ul><li>a</li><li>b</li></ul>'],
            'list closed items' => ['[list][*]a[/*][*]b[/*][/list]', '<ul><li>a</li><li>b</li></ul>'],
            'list numbered' => ['[list=1][*]a[*]b[/list]', '<ol><li>a</li><li>b</li></ol>'],
            'list alpha' => ['[list=a][*]a[/list]', '<ol type="a"><li>a</li></ol>'],
            'list roman upper' => ['[list=I][*]a[/list]', '<ol type="I"><li>a</li></ol>'],
            'list nested' => ['[list][*]a[list][*]b[/list][*]c[/list]', '<ul><li>a<ul><li>b</li></ul></li><li>c</li></ul>'],
            'list formatting in item' => ['[list][*][b]a[/b] x[*]c[/list]', '<ul><li><b>a</b> x</li><li>c</li></ul>'],
            'list item outside list literal' => ['[*]a', '[*]a'],
            'list loose text' => ['[list]x[*]a[/list]', '<ul><li>x</li><li>a</li></ul>'],
            'color hex' => ['[color=#FF0000]r[/color]', '<span style="color:#ff0000">r</span>'],
            'color short hex' => ['[color=#f00]r[/color]', '<span style="color:#f00">r</span>'],
            'color name' => ['[color=DarkBlue]r[/color]', '<span style="color:darkblue">r</span>'],
            'color unknown' => ['[color=notacolour]r[/color]', 'r'],
            'size' => ['[size=150]big[/size]', '<span style="font-size:150%">big</span>'],
            'size clamps' => ['[size=10]a[/size][size=500]b[/size]', '<span style="font-size:50%">a</span><span style="font-size:200%">b</span>'],
            'size bad' => ['[size=big]a[/size]', 'a'],
            'hr' => ['a[hr]b', 'a<hr>b'],
            'hr pair' => ["a\n[hr][/hr]\nb", 'a<br><hr>b'],
            'latex inline' => ['[latex]\\sqrt{4} = 2[/latex]', '<span class="math">\\(\\sqrt{4} = 2\\)</span>'],
            'math inline' => ['[math]a<b[/math]', '<span class="math">\\(a&lt;b\\)</span>'],
            'tex inline' => ['[tex]x^2[/tex]', '<span class="math">\\(x^2\\)</span>'],
            'latex multiline display' => ["[latex]\na\nb\n[/latex]", '<span class="math math-display">\\[a' . "\n" . 'b\\]</span>'],
            'latex begin display' => ['[latex]\\begin{equation}x\\end{equation}[/latex]', '<span class="math math-display">\\[\\begin{equation}x\\end{equation}\\]</span>'],
            'latex raw no bbcode' => ['[latex][b]x[/b][/latex]', '<span class="math">\\([b]x[/b]\\)</span>'],
            'unknown tag literal' => ['[foo]x[/foo] [bar=1]', '[foo]x[/foo] [bar=1]'],
            'brackets plain' => ['a[1] b[i for i]', 'a[1] b[i for i]'],
            'stray closer literal' => ['a[/b]', 'a[/b]'],
            'unclosed formatting autocloses' => ['[b]x', '<b>x</b>'],
            'unclosed quote autocloses' => ['[quote]x', '<blockquote>x</blockquote>'],
            'misnested' => ['[b][i]x[/b]y[/i]', '<b><i>x</i></b><i>y</i>'],
            'stray s unclosed literal' => ['an error [s]: here', 'an error [s]: here'],
        ];
    }

    #[DataProvider('simpleCases')]
    public function testRendering(string $bbcode, string $expected): void
    {
        $html = $this->r->render($bbcode);
        $this->assertSame($expected, $html);
        $this->assertSafeHtml($html, $bbcode);
    }

    public function testSafeHtmlCheckerActuallyCatchesProblems(): void
    {
        foreach (['<a href="javascript:alert(1)">x</a>', '<b>x', '<b><i>x</b></i>', '<script>x</script>', '<b onclick="x">y</b>',
                  '<span style="color:red;x:y">a</span>', 'a < b', '<img src="http://a.com/x.png">'] as $bad) {
            try {
                $this->assertSafeHtml($bad);
                $this->fail("checker accepted: $bad");
            } catch (ExpectationFailedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testQuoteDepthIsLimited(): void
    {
        $html = $this->r->render(str_repeat('[quote]', 30) . 'deep' . str_repeat('[/quote]', 30));
        $this->assertSame(10, substr_count($html, '<blockquote>'));
        $this->assertSame(10, substr_count($html, '</blockquote>'));
        $this->assertStringContainsString('[quote]', $html); // beyond the limit it is literal text
        $this->assertStringContainsString('deep', $html);
        $this->assertSafeHtml($html);
    }

    public function testMathIsPreservedButEscapedOutsideCode(): void
    {
        $html = $this->r->render('Energy $E = mc^2 < x$ and $$a_b$$ and \\(x\\) and \\[y\\] & $PATH');
        $this->assertSame('Energy $E = mc^2 &lt; x$ and $$a_b$$ and \\(x\\) and \\[y\\] &amp; $PATH', $html);
    }

    public function testMathInsideCodeStaysLiteral(): void
    {
        $html = $this->r->render("[code]export PATH=\$PATH:\$HOME/bin\n\$(F90) -c \$< -o \$@ \\(x\\) \$\$y\$\$[/code]");
        $this->assertSame("<pre class=\"code\"><code>export PATH=\$PATH:\$HOME/bin\n\$(F90) -c \$&lt; -o \$@ \\(x\\) \$\$y\$\$</code></pre>", $html);
        // Nothing but the pre/code wrapper: no math spans are created inside code.
        $this->assertStringNotContainsString('class="math"', $html);
    }

    public function testBareUrlsAutoLink(): void
    {
        $cases = [
            'see http://a.com/x.' => 'see <a href="http://a.com/x" rel="nofollow ugc noopener">http://a.com/x</a>.',
            '(http://a.com/x)' => '(<a href="http://a.com/x" rel="nofollow ugc noopener">http://a.com/x</a>)',
            'http://a.com/x_(y), and' => '<a href="http://a.com/x_(y)" rel="nofollow ugc noopener">http://a.com/x_(y)</a>, and',
            'http://a.com/?q=1&b=2!' => '<a href="http://a.com/?q=1&amp;b=2" rel="nofollow ugc noopener">http://a.com/?q=1&amp;b=2</a>!',
            'go to www.example.org/p?x=1; ok' => 'go to <a href="http://www.example.org/p?x=1" rel="nofollow ugc noopener">www.example.org/p?x=1</a>; ok',
            'https://cosmocoffee.info/viewtopic.php?t=5' => '<a href="/viewtopic.php?t=5">https://cosmocoffee.info/viewtopic.php?t=5</a>',
            'http://cosmocoffee.info/files/A/b.png' => '<a href="/cosmo_files.php?file=A/b.png">http://cosmocoffee.info/files/A/b.png</a>',
            'awww.example.org' => 'awww.example.org',
            'ftp://x' => 'ftp://x',
        ];
        foreach ($cases as $in => $out) {
            $this->assertSame($out, $this->r->render($in), $in);
        }
    }

    public function testBareEmailsAutoLink(): void
    {
        $this->assertSame(
            'mail <a class="email" href="mailto:first.last+x@sub.example.co.uk">first.last+x@sub.example.co.uk</a>.',
            $this->r->render('mail first.last+x@sub.example.co.uk.')
        );
        $this->assertSame('a@b and @user', $this->r->render('a@b and @user'));
        $this->assertSame(
            '<a href="http://x@y.com" rel="nofollow ugc noopener">http://x@y.com</a>',
            $this->r->render('http://x@y.com')
        );
    }

    /** @return array<string, array{0:string,1:string}> input => expected linked ids ('' = not linked) */
    public static function arxivCases(): array
    {
        $link = static fn(string $id): string => '<a href="/discuss/' . $id . '">' . $id . '</a>';
        $abs = static fn(string $id): string => '[<a href="https://arxiv.org/abs/' . $id . '">' . $id . '</a>]';
        return [
            'new 4+4' => ['see 1234.5678 now', 'see ' . $link('1234.5678') . ' now'],
            'new 4+5' => ['see 1234.56789 now', 'see ' . $link('1234.56789') . ' now'],
            'new with version' => ['1234.56789v2', $link('1234.56789v2')],
            'new with prefix' => ['arXiv:1234.56789', 'arXiv:' . $link('1234.56789')],
            'new prefix lowercase version' => ['arxiv:0910.5102v3.', 'arxiv:' . $link('0910.5102v3') . '.'],
            'old' => ['astro-ph/0311381', $link('astro-ph/0311381')],
            'old with version' => ['astro-ph/0311381v2', $link('astro-ph/0311381v2')],
            'old other archives' => ['hep-th/9901001 gr-qc/0001001 math.GT/0309136 cond-mat/0001001', $link('hep-th/9901001') . ' ' . $link('gr-qc/0001001') . ' ' . $link('math.GT/0309136') . ' ' . $link('cond-mat/0001001')],
            'old with prefix keeps prefix' => ['arXiv:astro-ph/0311381', 'arXiv:' . $link('astro-ph/0311381')],
            'bracket new' => ['[1234.56789]', $abs('1234.56789')],
            'bracket new prefix' => ['[arXiv:1234.5678v1]', $abs('1234.5678v1')],
            'bracket old' => ['[astro-ph/0311381]', $abs('astro-ph/0311381')],
            'parenthesised' => ['(1234.5678)', '(' . $link('1234.5678') . ')'],
            'sentence end' => ['In 1234.5678.', 'In ' . $link('1234.5678') . '.'],
            'not 2.5' => ['value 2.5 and 3.14159', 'value 2.5 and 3.14159'],
            'not 1234.5 too short' => ['x 1234.5 y', 'x 1234.5 y'],
            'not 1234.567890 too long' => ['x 1234.567890 y', 'x 1234.567890 y'],
            'not version number' => ['version 1.2345.6789 and 2012.1234.5', 'version 1.2345.6789 and 2012.1234.5'],
            'not inside number' => ['x 11234.5678 y', 'x 11234.5678 y'],
            'not after letters' => ['abc1234.5678', 'abc1234.5678'],
            'not inside url' => ['http://arxiv.org/abs/1234.5678', '<a href="http://arxiv.org/abs/1234.5678" rel="nofollow ugc noopener">http://arxiv.org/abs/1234.5678</a>'],
            'not inside url old' => ['http://arxiv.org/abs/astro-ph/0311381', '<a href="http://arxiv.org/abs/astro-ph/0311381" rel="nofollow ugc noopener">http://arxiv.org/abs/astro-ph/0311381</a>'],
            'not inside path' => ['/abs/1234.5678', '/abs/1234.5678'],
            'not in url tag text' => ['[url=http://a.com]1234.5678[/url]', '<a href="http://a.com" rel="nofollow ugc noopener">1234.5678</a>'],
            'not in code' => ['[code]1234.5678 astro-ph/0311381[/code]', '<pre class="code"><code>1234.5678 astro-ph/0311381</code></pre>'],
            'old too few digits' => ['astro-ph/03113', 'astro-ph/03113'],
            'in bold' => ['[b]1234.5678[/b]', '<b>' . $link('1234.5678') . '</b>'],
        ];
    }

    #[DataProvider('arxivCases')]
    public function testArxivAutoLinking(string $in, string $expected): void
    {
        $html = $this->r->render($in);
        $this->assertSame($expected, $html);
        $this->assertSafeHtml($html);
    }

    public function testHideEmails(): void
    {
        $html = $this->r->render("[email]a@b.com[/email] [email=c@d.org]write to c@d.org[/email] x@y.net [url=mailto:m@n.io]m@n.io[/url] [url=http://a.com]ok[/url]");
        $this->assertStringContainsString('a@b.com', $html);
        $hidden = BbcodeRenderer::hideEmails($html);
        foreach (['a@b.com', 'c@d.org', 'x@y.net', 'm@n.io', 'mailto:'] as $addr) {
            $this->assertStringNotContainsString($addr, $hidden);
        }
        $this->assertSame(4, substr_count($hidden, '<span class="email-hidden">[log in to view email]</span>'));
        $this->assertStringContainsString('<a href="http://a.com" rel="nofollow ugc noopener">ok</a>', $hidden);
        $this->assertSafeHtml($hidden);
        $this->assertSame('plain', BbcodeRenderer::hideEmails('plain'));
    }

    /** @return list<array<string,mixed>> */
    private function attachments(): array
    {
        return [
            ['id' => 7, 'filename' => 'old.zip', 'mimetype' => 'application/zip', 'filesize' => 2048, 'comment' => ''],
            ['id' => 9, 'filename' => 'new <1>.png', 'mimetype' => 'image/png', 'filesize' => 10, 'comment' => 'My "fig"'],
            ['id' => 8, 'filename' => 'mid.pdf', 'mimetype' => 'application/pdf', 'filesize' => 1500000, 'comment' => ''],
        ];
    }

    public function testInlineAttachmentsUsePhpbbIndexOrderIdDescending(): void
    {
        // attach_id DESC => index 0 = id 9 (png), 1 = id 8 (pdf), 2 = id 7 (zip); input order is irrelevant.
        $html = $this->r->render('[attachment=0]new <1>.png[/attachment] [attachment=2]old.zip[/attachment]', $this->attachments(), $placed);
        $this->assertSame(
            '<figure class="attachment"><a href="/download/file.php?id=9"><img src="/download/file.php?id=9" alt="new &lt;1&gt;.png" loading="lazy"></a>'
            . '<figcaption>My &quot;fig&quot;</figcaption></figure> <a class="attachment" href="/download/file.php?id=7">old.zip</a> (2 KiB)',
            $html
        );
        $this->assertEqualsCanonicalizing([9, 7], $placed);
        $this->assertSafeHtml($html);
    }

    public function testAttachmentFallsBackToFilenameWhenIndexIsStale(): void
    {
        // Index 0 names a deleted file; the file named in the tag is looked up by name instead.
        $att = [['id' => 72, 'filename' => 'tau-1.png', 'mimetype' => 'image/png', 'filesize' => 1, 'comment' => '']];
        $html = $this->r->render('[attachment=0]gone.png[/attachment] [attachment=1]tau-1.png[/attachment]', $att, $placed);
        $this->assertStringStartsWith('gone.png <figure', $html);
        $this->assertSame([72], $placed);
        // Entity-escaped filenames as stored by phpBB still match.
        $att = [['id' => 1, 'filename' => 'CMB&amp;Galaxy.png', 'mimetype' => 'image/png', 'filesize' => 1, 'comment' => '']];
        $this->assertStringContainsString('<figure', $this->r->render('[attachment=0]CMB&Galaxy.png[/attachment]', $att));
    }

    public function testMissingAttachmentShowsEscapedFilename(): void
    {
        $this->assertSame('a&lt;b&gt;.png', $this->r->render('[attachment=3]a<b>.png[/attachment]'));
        $this->assertSame('x.png', $this->r->render('[attachment=1]x.png[/attachment]', [$this->attachments()[0]]));
    }

    public function testUnplacedAttachments(): void
    {
        $att = $this->attachments();
        $this->r->render('[attachment=0]new <1>.png[/attachment]', $att, $placed);
        $html = $this->r->renderUnplacedAttachments($att, $placed);
        $this->assertStringNotContainsString('id=9', $html);
        $this->assertSame('<div class="attachments"><a class="attachment" href="/download/file.php?id=8">mid.pdf</a> (1.4 MiB)'
            . '<a class="attachment" href="/download/file.php?id=7">old.zip</a> (2 KiB)</div>', $html);
        $this->assertSafeHtml($html);
        $this->assertSame('', $this->r->renderUnplacedAttachments($att, [9, 8, 7]));
        $this->assertSame('', $this->r->renderUnplacedAttachments([], []));
        // renderPost = body + the rest
        $post = $this->r->renderPost('text [attachment=0]new <1>.png[/attachment]', $att);
        $this->assertStringStartsWith('text <figure', $post);
        $this->assertStringContainsString('mid.pdf', $post);
        $this->assertSame(2, substr_count($post, 'id=9')); // href + src of the one inline figure, not repeated below
    }

    public function testInputLimits(): void
    {
        $big = str_repeat("Line with [b]bold[/b] and http://a.com/x and 1234.5678 a@b.cc\n", 3500); // ~200KB
        $t = microtime(true);
        $html = $this->r->render($big);
        $this->assertLessThan(1.0, microtime(true) - $t);
        $this->assertSafeHtml($html);
        $this->assertSame('', $this->r->render(''));
    }
}
