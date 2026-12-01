<?php
declare(strict_types=1);

namespace Cosmo\Arxiv;

use Cosmo\Db\Database;

/**
 * Daily import of arxiv.org/list/<cat>/new into arxiv.db (port of the legacy arxiv_cron.php; same
 * parsing rules and storage format, so ARXIV_NEW / ARXIV_REPLACE stay unchanged).
 * Only "New submissions" (not cross-lists) and "Replacement submissions" are stored.
 */
final class ArxivImporter
{
    /** @var callable(string):string */
    private $fetch;

    public function __construct(private Database $db, ?callable $fetch = null)
    {
        $this->fetch = $fetch ?? [self::class, 'httpGet'];
    }

    /**
     * @return array{date:string,new:list<array<string,string>>,replace:list<array<string,string>>}|null
     */
    public static function parseListing(string $html): ?array
    {
        $parts = explode('<h3>', $html, 5);
        if (count($parts) < 3 || !preg_match('#new listings for.*?(\d+ \w* \d*)#is', $parts[1], $m)) {
            return null;
        }
        $ts = strtotime($m[1]);
        if ($ts === false) {
            return null;
        }
        $date = gmdate('Y-m-d', $ts);
        $rest = isset($parts[3]) && preg_match('#.*Cross submissions#is', $parts[3]) ? ($parts[4] ?? '') : ($parts[3] ?? '');
        $new = self::section($parts[2], false);
        $replace = [];
        if (preg_match('#.*?Replacement submissions.*?(<dt>.*?)</dl#is', $rest, $r)) {
            $replace = self::section($r[1], true);
        }
        return ['date' => $date, 'new' => $new, 'replace' => $replace];
    }

    /** @return list<array<string,string>> */
    private static function section(string $chunk, bool $isReplace): array
    {
        $out = [];
        preg_match_all('#<DT>(.*?)</DD>#is', $chunk, $matches);
        foreach ($matches[0] as $post) {
            $p = self::parseEntry($post, $isReplace);
            if ($p !== null) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** @return array<string,string>|null */
    public static function parseEntry(string $post, bool $isReplace): ?array
    {
        $re = $isReplace
            ? '#arxiv:(.*?)</a.*?Title:.*?>\s*(.*?)<.*?<div class=.list-authors.>\s*(.*?)</div.*?(.*?</div>)#is'
            : '#arxiv:(.*?)</a.*?Title:.*?>\s*(.*?)<.*?<div class=.list-authors.>\s*(.*?)</div.*?(<div.*?</div>).*?<p.*?>\s*(.*?)\s*</p#is';
        if (!preg_match($re, $post, $ref)) {
            return null;
        }
        $tag = trim($ref[1]);
        $title = self::clean($ref[2]);
        $authors = self::clean((string) preg_replace('#<[/!]*[^<>]*?>#si', '', $ref[3]));
        $abstract = '';
        if (!$isReplace) {
            $abstract = (string) preg_replace('#<a href\s*=\s*"(.*?)".*?>\s*this https? URL\s*</a\s*>#is', '\\1', $ref[5]);
            $abstract = self::clean((string) preg_replace('#<[/!]*?[^<>]*?>#si', '', $abstract));
        }
        $comments = '';
        if (preg_match('#Comments:.*?>\s*(.*?)</div#is', $ref[4], $c)) {
            $comments = (string) preg_replace('#<a href\s*=\s*"([^"]*?)">\s*this https? URL\s*</a\s*>#is', '\\1', $c[1]);
            $comments = self::clean((string) preg_replace('#<[/!]*?[^<>]*?>#si', '', $comments));
        }
        return ['arxiv_tag' => $tag, 'title' => $title, 'authors' => $authors, 'comments' => $comments, 'abstract' => $abstract];
    }

    private static function clean(string $t): string
    {
        $t = (string) preg_replace('/(\s)\s+/s', '$1', $t);
        $t = (string) preg_replace('#</b>#i', '', $t);
        return trim($t);
    }

    /**
     * Import one category. Returns the listing date, or null if the page could not be parsed.
     * Listings older than $minDate are skipped (as legacy: a category not yet updated today).
     */
    public function importCategory(string $cat, ?string $minDate = null): ?string
    {
        $html = ($this->fetch)('https://arxiv.org/list/' . rawurlencode($cat) . '/new');
        $listing = $html !== '' ? self::parseListing($html) : null;
        if ($listing === null) {
            return null;
        }
        if ($minDate !== null && $listing['date'] < $minDate) {
            return $listing['date'];
        }
        $date = $listing['date'];
        $this->db->tx(function () use ($listing, $cat, $date) {
            foreach ($listing['new'] as $p) {
                $this->db->run('REPLACE INTO ARXIV_NEW (arxiv_tag, date, arxiv, number, title, authors, comments, abstract) VALUES (?,?,?,?,?,?,?,?)',
                    [$p['arxiv_tag'], $date, $cat, $p['arxiv_tag'], $p['title'], $p['authors'], $p['comments'], $p['abstract']]);
            }
            foreach ($listing['replace'] as $p) {
                $this->db->run('REPLACE INTO ARXIV_REPLACE (arxiv_tag, date, arxiv, number, title, authors, comments) VALUES (?,?,?,?,?,?,?)',
                    [$p['arxiv_tag'], $date, $cat, $p['arxiv_tag'], $p['title'], $p['authors'], $p['comments']]);
            }
        });
        return $date;
    }

    public static function createTables(Database $db): void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS ARXIV_NEW (arxiv_tag VARCHAR(32) PRIMARY KEY, date DATE, arxiv VARCHAR(16), number VARCHAR(16),
            title VARCHAR(512), authors TEXT, comments TEXT, abstract TEXT)');
        $db->exec('CREATE TABLE IF NOT EXISTS ARXIV_REPLACE (arxiv_tag VARCHAR(32) PRIMARY KEY, date DATE, arxiv VARCHAR(16), number VARCHAR(16),
            title VARCHAR(512), authors TEXT, comments TEXT)');
        foreach (['ARXIV_NEW', 'ARXIV_REPLACE'] as $t) {
            $l = strtolower($t);
            $db->exec("CREATE INDEX IF NOT EXISTS idx_{$l}_date ON $t(date)");
            $db->exec("CREATE INDEX IF NOT EXISTS idx_{$l}_arxiv ON $t(arxiv)");
            $db->exec("CREATE INDEX IF NOT EXISTS idx_{$l}_arxiv_date ON $t(arxiv, date)");
        }
    }

    public static function httpGet(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_USERAGENT => 'CosmoCoffee arXiv listing import (+https://cosmocoffee.info)', CURLOPT_ENCODING => '',
        ]);
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return is_string($out) && $code === 200 ? $out : '';
    }
}
