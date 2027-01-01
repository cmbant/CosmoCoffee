<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Text;

use Cosmo\Text\BbcodeRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Real legacy posts (tests/fixtures/bbcode/NAME.bbcode = the post source, emails scrubbed;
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
        foreach (glob(self::DIR . '/*.bbcode') ?: [] as $f) {
            $out[basename($f, '.bbcode')] = [basename($f, '.bbcode')];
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
        $source = (string)file_get_contents(self::DIR . "/$name.bbcode");
        $html = (new BbcodeRenderer())->renderPost($source, $this->attachments($name)) . "\n";
        if (getenv('UPDATE_GOLDEN') === '1') {
            file_put_contents(self::DIR . "/$name.html", $html);
        }
        $this->assertSame((string)file_get_contents(self::DIR . "/$name.html"), $html);
        $this->assertSafeHtml($html, $name);
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9._%+\-]+@(?!example\.com)[A-Za-z0-9\-]+\.[a-z]{2,}/i', $source, 'fixture contains an unscrubbed email address');
    }

    public function testEveryTagTypeIsCoveredByFixtures(): void
    {
        $all = '';
        foreach (self::fixtures() as [$name]) {
            $all .= file_get_contents(self::DIR . "/$name.bbcode");
        }
        foreach (['[b]', '[i]', '[u]', '[quote=', 'post_id=', '[code]', '[url=', '[url]', '@example.com', '[img]http:', '[img]https:',
                  '[list', '[*]', '[color', '[size', '[hr]', '[latex]', '[attachment', '[tex]', 'cosmocoffee.info/files/'] as $needle) {
            $this->assertStringContainsStringIgnoringCase($needle, $all, "no fixture covers $needle");
        }
    }
}
