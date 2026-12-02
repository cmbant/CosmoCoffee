<?php
declare(strict_types=1);

namespace Cosmo\Arxiv;

/**
 * Port of the legacy get_match_strings() / print_relevant() logic from includes/functions_cosmocoffee.php
 * and arxiv_new.php. Keywords are regex fragments ("cosm[oi]", "dark (matter|energy)"); a leading "-"
 * makes a negative keyword that excludes a paper.
 *
 * Differences from legacy (deliberate): output is built from HTML-escaped text (legacy echoed raw
 * text), and highlighting uses match offsets instead of string replacement.
 */
final class KeywordMatcher
{
    public readonly string $match;
    public readonly string $neg;

    /**
     * @param list<string> $keywords regex-fragment keywords (legacy syntax)
     * @param ?string $literal when set, ignore $keywords and match this plain text instead
     */
    public function __construct(array $keywords, ?string $literal = null)
    {
        if ($literal !== null) {
            $term = trim((string) preg_replace('/\s+/u', ' ', $literal));
            $this->match = $term === '' ? '' : '#' . str_replace(' ', '\\s+', preg_quote($term, '#')) . '#isu';
            $this->neg = '';
            return;
        }
        [$this->match, $this->neg] = self::matchStrings($keywords);
    }

    /**
     * Matcher for a plain-text search term (/arxiv/search): case-insensitive substring, no regex or
     * "-negation" syntax, so queries such as "-ray", "C++" or "$H_0$" behave literally.
     */
    public static function literal(string $term): self
    {
        return new self([], $term);
    }

    /**
     * Same regexes as the legacy get_match_strings(), with invalid fragments dropped so a bad user
     * keyword can't break the page.
     * @param list<string> $keywords
     * @return array{0:string,1:string}
     */
    public static function matchStrings(array $keywords): array
    {
        $pos = [];
        $neg = [];
        foreach (array_slice($keywords, 0, self::MAX_KEYWORDS) as $k) {
            $k = trim($k);
            if ($k === '') {
                continue;
            }
            if ($k[0] === '-') {
                $frag = self::escapeDelimiter(substr($k, 1));
                if ($frag !== '' && self::validFragment($frag)) {
                    $neg[] = $frag;
                }
            } else {
                $frag = self::escapeDelimiter($k);
                if (self::validFragment($frag)) {
                    $pos[] = $frag;
                }
            }
        }
        return [
            $pos ? '#\b(' . implode('|', $pos) . ').*?\b#isu' : '',
            $neg ? '#\b(' . implode('|', $neg) . ')#isu' : '',
        ];
    }

    private static function escapeDelimiter(string $frag): string
    {
        return (string) preg_replace('/(?<!\\\\)#/', '\\#', $frag);
    }

    public const MAX_KEYWORDS = 60;
    public const MAX_KEYWORD_LENGTH = 100;
    /** Per-match backtracking cap while filtering (a pathological user regex just stops matching). */
    public const BACKTRACK_LIMIT = 20000;

    public static function validFragment(string $frag): bool
    {
        if ($frag === '' || strlen($frag) > self::MAX_KEYWORD_LENGTH) {
            return false;
        }
        // Reject nested quantifiers such as (a+)+ or (\w*\s?)* (catastrophic backtracking).
        if (preg_match('/\((?:[^()\\\\]|\\\\.)*[+*}](?:[^()\\\\]|\\\\.)*\)\s*[+*{]/', $frag)) {
            return false;
        }
        $re = '#\b(' . $frag . ').*?\b#isu';
        if (@preg_match($re, '') === false) {
            return false;
        }
        // Must finish quickly on an adversarial-ish sample.
        $old = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) self::BACKTRACK_LIMIT);
        $sample = str_repeat('aaaa bbbb cosmology 1234 ', 80) . str_repeat('a', 400) . '!';
        $ok = @preg_match_all($re, $sample) !== false;
        ini_set('pcre.backtrack_limit', (string) $old);
        return $ok;
    }

    /** Validate a user keyword list; returns list of invalid entries. */
    public static function invalidKeywords(array $keywords): array
    {
        $bad = [];
        foreach ($keywords as $k) {
            $frag = ltrim(trim($k), '-');
            if ($frag !== '' && !self::validFragment(self::escapeDelimiter($frag))) {
                $bad[] = $k;
            }
        }
        return $bad;
    }

    /**
     * Score and format a paper row if it matches. Returns null if not relevant.
     * @param array<string,mixed> $row ARXIV_NEW / ARXIV_REPLACE row
     * @param list<string> $cats the user's category list (earlier = more relevant)
     * @return array<string,mixed>|null
     */
    public function relevant(array $row, bool $replace, array $cats): ?array
    {
        if ($this->match === '') {
            return null;
        }
        $title = self::clean((string) ($row['title'] ?? ''));
        $authors = self::texAccents(self::clean((string) ($row['authors'] ?? '')));
        $abstract = $replace ? '' : self::clean((string) ($row['abstract'] ?? ''));
        $comments = self::clean((string) ($row['comments'] ?? ''));

        $text = $title . ' ' . $authors . ($replace ? '' : ' ' . $abstract);
        if (!preg_match($this->match, $text)) {
            return null;
        }
        if ($this->neg !== '' && preg_match($this->neg, $text)) {
            return null;
        }
        [$titleHtml, $nTitle] = $this->highlight($title);
        [$authorsHtml, $nAuthors] = $this->highlight($authors);
        [$abstractHtml, $nAbs] = $replace ? ['', 0] : $this->highlight($abstract, true);
        $titMatches = $nTitle + $nAuthors;
        if ($titMatches + $nAbs <= 0) {
            return null;
        }
        // Legacy: abs_matches normalised by length of the highlighted abstract (each highlight added 25 chars).
        $absScore = $replace ? 0 : $nAbs * 1000 / max(1000, strlen($abstract) + 25 * $nAbs);
        $idx = array_search($row['arxiv'] ?? null, $cats, true);
        $score = $titMatches * 3 + $absScore + (count($cats) - ($idx === false ? 0 : $idx)) * 3;

        return [
            'tag' => (string) $row['arxiv_tag'],
            'arxiv' => (string) ($row['arxiv'] ?? ''),
            'date' => (string) ($row['date'] ?? ''),
            'title_html' => $titleHtml,
            'authors_html' => $authorsHtml,
            'comments_html' => self::linkify($comments),
            'abstract_html' => $abstractHtml,
            'score' => $score,
        ];
    }

    /**
     * Run the matcher over rows and return relevant items sorted by score (desc), then legacy tie-break
     * (array_multisort compared the item HTML; we compare the arXiv id).
     */
    public function filter(array $rows, bool $replace, array $cats): array
    {
        $items = [];
        $old = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) self::BACKTRACK_LIMIT);
        try {
            foreach ($rows as $row) {
                $r = $this->relevant($row, $replace, $cats);
                if ($r !== null) {
                    $items[] = $r;
                }
            }
        } finally {
            ini_set('pcre.backtrack_limit', (string) $old);
        }
        usort($items, static fn ($a, $b) => [$b['score'], $a['tag']] <=> [$a['score'], $b['tag']]);
        return $items;
    }

    /**
     * Escape $text and wrap keyword matches in <mark class="key">. Optionally auto-link URLs.
     * @return array{0:string,1:int} html, number of matches
     */
    public function highlight(string $text, bool $linkify = false): array
    {
        if ($text === '' || $this->match === '') {
            return [$linkify ? self::linkify($text) : self::e($text), 0];
        }
        $segments = $linkify ? self::splitUrls($text) : [[$text, false]];
        $out = '';
        $count = 0;
        foreach ($segments as [$seg, $isUrl]) {
            if ($isUrl) {
                $out .= self::link($seg);
                continue;
            }
            if (!preg_match_all($this->match, $seg, $m, PREG_OFFSET_CAPTURE)) {
                $out .= self::e($seg);
                continue;
            }
            // Matches inside TeX maths still count, but are not wrapped in <mark>: markup inside
            // $...$ splits the maths and MathJax then pairs up the wrong dollar signs.
            $math = self::mathRanges($seg);
            $pos = 0;
            foreach ($m[0] as [$str, $off]) {
                if ($str === '') {
                    continue;
                }
                $count++;
                if ($off < $pos || self::inRanges($off, strlen($str), $math)) {
                    continue;
                }
                $out .= self::e(substr($seg, $pos, $off - $pos)) . '<mark class="key">' . self::e($str) . '</mark>';
                $pos = $off + strlen($str);
            }
            $out .= self::e(substr($seg, $pos));
        }
        return [$out, $count];
    }

    /**
     * Byte ranges [start, end) of TeX maths in $s, using MathJax's delimiters: $$..$$, $..$, \[..\],
     * \(..\); \$ is a literal dollar.
     * @return list<array{int, int}>
     */
    public static function mathRanges(string $s): array
    {
        $re = <<<'RE'
            /\$\$(?:\\.|[^$\\])+?\$\$|\$(?:\\.|[^$\\])+?\$|\\\[.+?\\\]|\\\(.+?\\\)|\\./s
            RE;
        $ranges = [];
        if (preg_match_all($re, $s, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$str, $off]) {
                if (strlen($str) > 2 || $str[0] !== '\\') { // skip lone escapes such as \$
                    $ranges[] = [$off, $off + strlen($str)];
                }
            }
        }
        return $ranges;
    }

    /** @param list<array{int, int}> $ranges */
    private static function inRanges(int $off, int $len, array $ranges): bool
    {
        foreach ($ranges as [$a, $b]) {
            if ($off < $b && $off + $len > $a) {
                return true;
            }
        }
        return false;
    }

    /** Decode stored HTML entities and collapse whitespace. */
    public static function clean(string $s): string
    {
        $s = html_entity_decode(mb_scrub($s, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** \"o -> ö etc. (legacy tex_accents, producing characters instead of entities). */
    public static function texAccents(string $s): string
    {
        $map = ['"' => 'uml', '`' => 'grave', "'" => 'acute', '^' => 'circ', '~' => 'tilde'];
        return (string) preg_replace_callback('/\\\\([\'"`^~])\{?([oeaUOAINEuni])\}?/', static function ($m) use ($map) {
            $ent = '&' . $m[2] . $map[$m[1]] . ';';
            $dec = html_entity_decode($ent, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return $dec === $ent ? $m[0] : $dec;
        }, $s);
    }

    public static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @return list<array{0:string,1:bool}> */
    private static function splitUrls(string $text): array
    {
        $parts = preg_split('#(https?://[^\s<>"\']+[^\s<>"\'.,;:!?)\]])#i', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $out = [];
        foreach ($parts as $i => $p) {
            if ($p !== '') {
                $out[] = [$p, $i % 2 === 1];
            }
        }
        return $out;
    }

    private static function link(string $url): string
    {
        return '<a href="' . self::e($url) . '" rel="nofollow noopener">' . self::e(mb_strimwidth($url, 0, 60, '…')) . '</a>';
    }

    public static function linkify(string $text): string
    {
        $out = '';
        foreach (self::splitUrls($text) as [$seg, $isUrl]) {
            $out .= $isUrl ? self::link($seg) : self::e($seg);
        }
        return $out;
    }
}
