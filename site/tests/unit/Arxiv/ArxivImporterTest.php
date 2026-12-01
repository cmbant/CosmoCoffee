<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Arxiv;

use Cosmo\Arxiv\ArxivImporter;
use Cosmo\Db\Database;
use PHPUnit\Framework\TestCase;

final class ArxivImporterTest extends TestCase
{
    private static function html(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/arxiv/gr-qc-new.html');
    }

    public function testParsesCurrentArxivListing(): void
    {
        $l = ArxivImporter::parseListing(self::html());
        $this->assertNotNull($l);
        $this->assertSame('2026-11-30', $l['date']);
        $this->assertCount(41, $l['new'], 'new submissions only (no cross-lists)');
        $this->assertCount(42, $l['replace']);
        $first = $l['new'][0];
        $this->assertSame('2611.35012', $first['arxiv_tag']);
        $this->assertStringStartsWith('Studying Generalised Polytropic', $first['title']);
        $this->assertSame('Aritra Sanyal, Md Khalid Hossain, Farook Rahaman', $first['authors']);
        $this->assertStringStartsWith('Galaxy rotation curves', $first['abstract']);
        foreach ($l['new'] as $p) {
            $this->assertMatchesRegularExpression('#^\d{4}\.\d{4,5}$#', $p['arxiv_tag']);
            $this->assertNotSame('', $p['title']);
            $this->assertStringNotContainsString('<', $p['authors']);
        }
        $this->assertSame('', $l['replace'][0]['abstract']);
        $withComments = array_filter($l['new'], fn ($p) => $p['comments'] !== '');
        $this->assertNotEmpty($withComments);
    }

    public function testImportWritesUnchangedSchema(): void
    {
        $db = new Database(':memory:');
        ArxivImporter::createTables($db);
        $imp = new ArxivImporter($db, fn (string $url) => str_contains($url, '/gr-qc/') ? self::html() : '');
        $this->assertSame('2026-11-30', $imp->importCategory('gr-qc'));
        $this->assertNull($imp->importCategory('astro-ph'), 'fetch failure');
        $this->assertSame(41, (int) $db->value("SELECT COUNT(*) FROM ARXIV_NEW WHERE arxiv = 'gr-qc' AND date = '2026-11-30'"));
        $this->assertSame(42, (int) $db->value('SELECT COUNT(*) FROM ARXIV_REPLACE'));
        // Re-running is idempotent; an older listing than minDate is skipped.
        $imp->importCategory('gr-qc');
        $this->assertSame(41, (int) $db->value('SELECT COUNT(*) FROM ARXIV_NEW'));
        $this->assertSame('2026-11-30', $imp->importCategory('gr-qc', '2026-12-01'));
        $this->assertNull(ArxivImporter::parseListing('<html>garbage</html>'));
    }
}
