<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Arxiv;

use Cosmo\Arxiv\KeywordMatcher;
use Cosmo\Db\Database;
use Cosmo\Settings;
use PHPUnit\Framework\TestCase;

/**
 * Compares the port with the legacy get_match_strings() / print_relevant() logic on the arXiv sample.
 */
final class KeywordMatcherTest extends TestCase
{
    private const DEFAULT_KEYS = 'cosm[oi], inflat, CMB, dark (matter|energy), big bang, microwave background, primordial, quintess, matter power, galaxy (redshift )?survey, weak lens, universe, WMAP';

    /** Verbatim copy of legacy get_match_strings() (includes/functions_cosmocoffee.php). */
    private static function legacyMatchStrings(array $keywords): array
    {
        $match_str = '';
        $neg_match = '';
        foreach ($keywords as $keyword) {
            if ($keyword) {
                if (substr($keyword, 0, 1) === '-') {
                    $neg_match .= substr($keyword, 1) . '|';
                } else {
                    $match_str .= $keyword . '|';
                }
            }
        }
        if (!empty($match_str)) {
            $match_str = '#\b(' . trim($match_str, '|') . ').*?\b#is';
        }
        if (!empty($neg_match)) {
            $neg_match = '#\b(' . trim($neg_match, '|') . ')#is';
        }
        return ['match_str' => $match_str, 'neg_match' => $neg_match];
    }

    /** The matching + scoring part of legacy print_relevant() (arxiv_new.php). Returns score or false. */
    private static function legacyScore(array $row, bool $replace, array $arxives, array $ms): float|false
    {
        $matchText = $row['title'] . ' ' . $row['authors'];
        if (!$replace) {
            $matchText .= ' ' . $row['abstract'];
        }
        if (!preg_match($ms['match_str'], $matchText)) {
            return false;
        }
        if (!empty($ms['neg_match']) && preg_match($ms['neg_match'], $matchText)) {
            return false;
        }
        $title = preg_replace($ms['match_str'], '<span class="key">\\0</span>', $row['title']);
        $authors = preg_replace($ms['match_str'], '<span class="key">\\0</span>', $row['authors']);
        $abstract = $replace ? '' : preg_replace($ms['match_str'], '<span class="key">\\0</span>', $row['abstract']);
        $tit = (strlen($title) - strlen($row['title'])) / 25 + (strlen($authors) - strlen($row['authors'])) / 25;
        $abs = $replace ? 0 : (strlen($abstract) - strlen($row['abstract'])) / 25;
        if ($tit + $abs <= 0) {
            return false;
        }
        if (!$replace) {
            $abs = $abs * 1000 / max(1000, strlen($abstract));
        }
        return $tit * 3 + $abs + (count($arxives) - array_search($row['arxiv'] ?? null, $arxives)) * 3;
    }

    public function testMatchStringsEquivalentToLegacy(): void
    {
        $keys = Settings::toList(self::DEFAULT_KEYS . ', -review');
        $legacy = self::legacyMatchStrings($keys);
        [$m, $n] = KeywordMatcher::matchStrings($keys);
        $this->assertSame($legacy['match_str'] . 'u', $m);
        $this->assertSame($legacy['neg_match'] . 'u', $n);
    }

    public function testSameSelectionAndScoresAsLegacyOnSample(): void
    {
        $db = new Database(dirname(__DIR__, 3) . '/tests/fixtures/arxiv_sample.db', true, true);
        $cats = ['astro-ph', 'hep-ph', 'hep-th', 'gr-qc'];
        foreach ([self::DEFAULT_KEYS, 'black hole, -review, gravitational wave', 'neutrino'] as $keyString) {
            $keys = Settings::toList($keyString);
            $legacy = self::legacyMatchStrings($keys);
            $matcher = new KeywordMatcher($keys);
            foreach ([false, true] as $replace) {
                $rows = $db->all('SELECT * FROM ' . ($replace ? 'ARXIV_REPLACE' : 'ARXIV_NEW') . ' WHERE date = ?', ['2026-08-05']);
                $this->assertNotEmpty($rows);
                $n = 0;
                foreach ($rows as $row) {
                    // Legacy worked on the stored text; compare on decoded text, as the port does.
                    $plain = $row;
                    foreach (['title', 'authors', 'abstract', 'comments'] as $f) {
                        if (isset($plain[$f])) {
                            $plain[$f] = KeywordMatcher::clean((string) $plain[$f]);
                        }
                    }
                    $plain['authors'] = KeywordMatcher::texAccents($plain['authors']);
                    $plain['abstract'] = $plain['abstract'] ?? '';
                    $expected = self::legacyScore($plain, $replace, $cats, $legacy);
                    $got = $matcher->relevant($row, $replace, $cats);
                    $this->assertSame($expected === false, $got === null, "selection differs for {$row['arxiv_tag']} ($keyString)");
                    if ($got !== null) {
                        $this->assertEqualsWithDelta($expected, $got['score'], 1e-9, "score for {$row['arxiv_tag']}");
                        $n++;
                    }
                }
                $this->assertGreaterThan(0, $n, "some matches for $keyString");
            }
        }
    }

    public function testHighlightingIsEscapedAndMarked(): void
    {
        $m = new KeywordMatcher(['cosm[oi]', 'dark (matter|energy)']);
        [$html, $count] = $m->highlight('Cosmology & <dark matter> in "cosmic" webs');
        $this->assertSame(3, $count);
        $this->assertStringContainsString('<mark class="key">Cosmology</mark> &amp; &lt;<mark class="key">dark matter</mark>&gt;', $html);
        $this->assertStringNotContainsString('<dark', $html);
    }

    public function testNoHighlightInsideMaths(): void
    {
        // 2608.03470: "CMB" inside $\tau_{\rm{CMB}}$ must not get <mark>, or MathJax mis-pairs the $ signs.
        $m = new KeywordMatcher(['CMB']);
        $abs = 'larger than the cosmic microwave background (CMB). From $\tau_{\rm{CMB}}\simeq0.076$ in $\Lambda$CDM to '
            . '$\tau_{\rm{CMB}}\simeq0.061$, and \(x_{CMB}\), $$y_{CMB}$$, \[z_{CMB}\]; costs \$5 of CMB';
        [$html, $count] = $m->highlight($abs);
        $this->assertSame(7, $count, 'matches inside maths still count for relevance');
        $this->assertSame(2, substr_count($html, '<mark class="key">CMB</mark>'));
        $this->assertStringContainsString('(<mark class="key">CMB</mark>). From $\tau_{\rm{CMB}}\simeq0.076$ in $\Lambda$CDM', $html);
        $this->assertStringContainsString('\$5 of <mark class="key">CMB</mark>', $html);
    }

    public function testNegativeKeywordExcludes(): void
    {
        $m = new KeywordMatcher(['galax', '-review']);
        $row = ['arxiv_tag' => '1', 'arxiv' => 'astro-ph', 'title' => 'Galaxies', 'authors' => 'A', 'abstract' => 'We review galaxies', 'comments' => ''];
        $this->assertNull($m->relevant($row, false, ['astro-ph']));
        $row['abstract'] = 'We study galaxies';
        $this->assertNotNull($m->relevant($row, false, ['astro-ph']));
    }

    public function testLiteralSearchTreatsSymbolsAndLeadingDashLiterally(): void
    {
        $row = static fn (string $abs) => ['arxiv_tag' => '1', 'arxiv' => 'astro-ph', 'title' => 'T', 'authors' => 'A', 'abstract' => $abs, 'comments' => ''];
        foreach (['-ray' => 'bright X-ray sources', 'C++' => 'We use C++ code', '$H_0$' => 'the value of $H_0$ tension', '(2024)' => 'as in (2024) paper'] as $q => $abs) {
            $out = KeywordMatcher::literal($q)->relevant($row($abs), false, ['astro-ph']);
            $this->assertNotNull($out, $q);
            $this->assertNotSame('', $out['abstract_html']);
        }
        $this->assertNull(KeywordMatcher::literal('x-ray')->relevant($row('gamma rays'), false, ['astro-ph']));
        $this->assertNotNull(KeywordMatcher::literal('dark  matter')->relevant($row('Dark matter halos'), false, ['astro-ph']), 'whitespace is flexible');
    }

    public function testInvalidUserRegexIsIgnored(): void
    {
        $this->assertSame(['foo(', '[x'], KeywordMatcher::invalidKeywords(['ok', 'foo(', '[x', 'a#b']));
        $m = new KeywordMatcher(['foo(', 'cmb', 'a#b']);
        $this->assertNotSame('', $m->match);
        [, $n] = $m->highlight('The CMB and a#b');
        $this->assertSame(2, $n);
    }

    public function testEntitiesDecodedAndUrlsLinked(): void
    {
        $this->assertSame('A&A', KeywordMatcher::clean('A&amp;A'));
        $this->assertSame('Müller', KeywordMatcher::texAccents('M\\"uller'));
        $html = KeywordMatcher::linkify('Code at https://github.com/x/y. Nice');
        $this->assertStringContainsString('<a href="https://github.com/x/y" rel="nofollow noopener">', $html);
        $this->assertStringEndsWith('</a>. Nice', $html);
        $this->assertStringNotContainsString('<script', KeywordMatcher::linkify('https://x.org/"><script>'));
    }
}
