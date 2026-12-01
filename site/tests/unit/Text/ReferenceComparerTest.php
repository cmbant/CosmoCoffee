<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Text;

use Cosmo\Text\ReferenceComparer;
use PHPUnit\Framework\TestCase;

final class ReferenceComparerTest extends TestCase
{
    public function testTextOfNormalisesWhitespaceAndMarkup(): void
    {
        $html = "<b>Hello</b>,\n   <i>world</i>&amp; &lt;co&gt;<br>line<blockquote><cite>A wrote:</cite>q</blockquote><ul><li>a</li><li>b</li></ul>\u{a0}end";
        $this->assertSame('Hello, world& <co> line A wrote: q a b end', ReferenceComparer::textOf($html));
    }

    public function testTextOfHandlesUnicodeAndEmpty(): void
    {
        $this->assertSame('naïve “q” – ü', ReferenceComparer::textOf('<p>naïve “q” – ü</p>'));
        $this->assertSame('', ReferenceComparer::textOf(''));
        $this->assertSame('a b', ReferenceComparer::textOf('a<figure class="attachment"><img src="/x.png" alt="x"></figure>b'));
    }

    public function testTextOfIgnoresImageLinks(): void
    {
        // Non-https images become links in our output; s9e rendered no text for any image.
        $this->assertSame('a b', ReferenceComparer::textOf('a <a class="img-link" href="http://x/y.png">http://x/y.png</a> b'));
    }

    public function testReferenceHtmlRendersLegacyXml(): void
    {
        $xml = '<r><B><s>[b]</s>x<e>[/b]</e></B> <URL url="http://a.com"><s>[url]</s>http://a.com<e>[/url]</e></URL>'
            . '<QUOTE author="Bob"><s>[quote="Bob"]</s>q<e>[/quote]</e></QUOTE><ATTACHMENT filename="f.png" index="0"><s>[attachment=0]</s>f.png<e>[/attachment]</e></ATTACHMENT></r>';
        $html = ReferenceComparer::referenceHtml($xml);
        $this->assertStringContainsString('<b>x</b>', $html);
        $this->assertSame('x http://a.com Bob wrote: q f.png', ReferenceComparer::textOf($html));
    }

    public function testFirstDifference(): void
    {
        $this->assertNull(ReferenceComparer::firstDifference('a  b \\(x\\) [tex]y[/tex]', "a b x\ny"));
        $this->assertStringContainsString('at byte', (string)ReferenceComparer::firstDifference('abc def', 'abc xyz'));
    }
}
