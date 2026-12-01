<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Text;

use Cosmo\Text\LegacyConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegacyConverterTest extends TestCase
{
    /** @return array<string, array{0:string,1:string}> */
    public static function cases(): array
    {
        return [
            'plain' => ['<t>hello &amp; &lt;b&gt; "q"</t>', 'hello & <b> "q"'],
            'plain with br' => ["<t>a<br/>\nb</t>", "a\nb"],
            'rich markers restored' => ['<r><B><s>[b]</s>x<e>[/b]</e></B> <I><s>[i]</s>y<e>[/i]</e></I></r>', '[b]x[/b] [i]y[/i]'],
            'quote with attrs' => ['<r><QUOTE author="A B"><s>[quote="A B" post_id=1 time=2 user_id=3]</s>q<e>[/quote]</e></QUOTE></r>', '[quote="A B" post_id=1 time=2 user_id=3]q[/quote]'],
            'url markers' => ['<r><URL url="http://a.com"><s>[url]</s>http://a.com<e>[/url]</e></URL></r>', '[url]http://a.com[/url]'],
            'autolinked url has no markers' => ['<r>see <URL url="http://a.com/?a=1&amp;b=2">http://a.com/?a=1&amp;b=2</URL>.</r>', 'see http://a.com/?a=1&b=2.'],
            'smiley becomes text' => ['<r>hi <E>:)</E> there</r>', 'hi :) there'],
            'ignorable whitespace' => ["<r><CODE><s>[code]</s><i>\n</i>x<e>[/code]</e></CODE></r>", "[code]\nx[/code]"],
            'attachment' => ['<r><ATTACHMENT filename="f.png" index="0"><s>[attachment=0]</s>f.png<e>[/attachment]</e></ATTACHMENT></r>', '[attachment=0]f.png[/attachment]'],
            'hr' => ['<r><HR><s>[hr]</s><e>[/hr]</e></HR></r>', '[hr][/hr]'],
            'entities double escaped' => ['<t>&amp;lt; &amp;amp;</t>', '&lt; &amp;'],
            'unicode' => ['<t>IFT’s naïve “q”</t>', 'IFT’s naïve “q”'],
            'empty t' => ['<t></t>', ''],
            'self closing' => ['<t/>', ''],
            'leading whitespace' => ["\n<t>x</t>", "\nx"],
            'non xml unchanged' => ['just [b]text[/b] & more', 'just [b]text[/b] & more'],
            'non xml entity encoded legacy' => ['a &lt; b &amp;&amp; c &quot;d&quot; &#039;e&#039;', 'a < b && c "d" \'e\''],
            'looks like tag but is not' => ['<tt>x</tt>', '<tt>x</tt>'],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('cases')]
    public function testToBbcode(string $xml, string $expected): void
    {
        $this->assertSame($expected, LegacyConverter::toBbcode($xml));
    }
}
