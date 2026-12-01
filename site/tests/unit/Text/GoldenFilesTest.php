<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Text;

use Cosmo\Text\BbcodeRenderer;
use Cosmo\Text\LegacyConverter;
use Cosmo\Text\ReferenceComparer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Real legacy posts (tests/fixtures/bbcode/NAME.xml = phpBB's stored s9e XML, emails scrubbed;
 * NAME.attachments.json = its attachments, newest first) and the reviewed rendering NAME.html.
 * Regenerate after an intentional renderer change with: UPDATE_GOLDEN=1 vendor/bin/phpunit tests/unit/Text,
 * then review `git diff tests/fixtures/bbcode`.
 */
final class GoldenFilesTest extends TestCase
{
    use SafeHtml;

    private const DIR = __DIR__ . '/../../fixtures/bbcode';

    /** @return array<string, array{0:string}> */
    public static function fixtures(): array
    {
        $out = [];
        foreach (glob(self::DIR . '/*.xml') ?: [] as $f) {
            $out[basename($f, '.xml')] = [basename($f, '.xml')];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function attachments(string $name): array
    {
        $f = self::DIR . "/$name.attachments.json";
        return is_file($f) ? json_decode((string)file_get_contents($f), true, 512, JSON_THROW_ON_ERROR) : [];
    }

    public function testFixtureSetIsComplete(): void
    {
        $this->assertGreaterThanOrEqual(15, count(self::fixtures()));
        foreach (self::fixtures() as [$name]) {
            $this->assertFileExists(self::DIR . "/$name.html");
        }
    }

    #[DataProvider('fixtures')]
    public function testRenderMatchesGoldenFile(string $name): void
    {
        $xml = (string)file_get_contents(self::DIR . "/$name.xml");
        $html = (new BbcodeRenderer())->renderPost(LegacyConverter::toBbcode($xml), $this->attachments($name)) . "\n";
        if (getenv('UPDATE_GOLDEN') === '1') {
            file_put_contents(self::DIR . "/$name.html", $html);
        }
        $this->assertSame((string)file_get_contents(self::DIR . "/$name.html"), $html);
        $this->assertSafeHtml($html, $name);
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9._%+\-]+@(?!example\.com)[A-Za-z0-9\-]+\.[a-z]{2,}/i', $xml, 'fixture contains an unscrubbed email address');
    }

    /**
     * Our visible text equals s9e's own rendering of the stored XML. Known, intended differences that do not
     * occur in these fixtures (but do in the full corpus): hidden emails for anonymous viewers, the attachment
     * placeholder (we compare with no attachments so the filename text appears on both sides), http images that
     * become links (ReferenceComparer::textOf drops those), and the MathJax delimiters we add around [latex]/[tex].
     */
    #[DataProvider('fixtures')]
    public function testTextContentMatchesS9eReference(string $name): void
    {
        $xml = (string)file_get_contents(self::DIR . "/$name.xml");
        $ours = (new BbcodeRenderer())->render(LegacyConverter::toBbcode($xml));
        $reference = ReferenceComparer::referenceHtml($xml);
        $this->assertNull(
            ReferenceComparer::firstDifference(ReferenceComparer::textOf($reference), ReferenceComparer::textOf($ours)),
            $name
        );
    }

    public function testEveryTagTypeIsCoveredByFixtures(): void
    {
        $all = '';
        foreach (self::fixtures() as [$name]) {
            $all .= file_get_contents(self::DIR . "/$name.xml");
        }
        foreach (['<B>', '<I>', '<U>', '<QUOTE author=', 'post_id=', '<CODE>', '<URL url=', 'LINK_TEXT', '<EMAIL', '<IMG src="http:', '<IMG src="https:',
                  '<LIST', '<LI>', '<COLOR', '<SIZE', '<HR>', '<LATEX>', '<ATTACHMENT', '[tex]', 'cosmocoffee.info/files/'] as $needle) {
            $this->assertStringContainsString($needle, $all, "no fixture covers $needle");
        }
    }
}
