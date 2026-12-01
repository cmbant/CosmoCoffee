<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Arxiv\ArxivRepository;
use Cosmo\Arxiv\KeywordMatcher;
use Cosmo\Db\Database;
use Cosmo\Http\HttpException;
use Cosmo\Http\Request;
use Cosmo\Http\Response;
use Cosmo\Settings;

/**
 * arXiv new-paper listings filtered by the user's categories and keyword regexes (legacy arxiv_new.php).
 *
 * URLs: /arxiv (latest), /arxiv/YYYY-MM-DD, /arxiv/YYYY-MM-DD?days=N (logged in), /arxiv/month/YYYY-MM (logged in).
 * Anonymous users get the site-default categories/keywords for a single date; those pages are cacheable.
 */
final class ArxivController extends Controller
{
    public const MAX_DAYS = 30;

    /** @return array{0:list<string>,1:list<string>,2:bool} categories, keywords, custom? */
    public function preferences(): array
    {
        $settings = $this->app->settings();
        $cats = Settings::toList($settings->get('default_arxives'));
        $keys = Settings::toList($settings->get('default_arxiv_keys'));
        $custom = false;
        if ($this->app->session->loggedIn()) {
            $p = $this->app->db()->one('SELECT arxives, keywords FROM user_profile WHERE user_id = ?', [$this->app->session->id()]);
            if ($p && trim((string) $p['arxives']) !== '') {
                $cats = Settings::toList((string) $p['arxives']);
                $custom = true;
            }
            if ($p && trim((string) $p['keywords']) !== '') {
                $keys = Settings::toList((string) $p['keywords']);
                $custom = true;
            }
        }
        return [$cats, $keys, $custom];
    }

    public function latestDate(): string
    {
        $d = $this->app->settings()->get('arxiv_new_date');
        if ($d === '' || !$this->app->arxiv()->hasDate($d)) {
            $d = $this->app->arxiv()->latestDate(Settings::toList($this->app->settings()->get('default_arxives'))) ?? gmdate('Y-m-d', $this->app->clock->now());
        }
        return $d;
    }

    public function latest(Request $r): Response
    {
        if ($r->query) {
            return $this->redirect('/arxiv', 301);
        }
        return $this->show($r, $this->latestDate(), 1, true);
    }

    public function date(Request $r, array $p): Response
    {
        $date = $p['date'];
        if (!self::validDate($date)) {
            $this->notFound();
        }
        $days = 1;
        if ($r->hasQ('days')) {
            $days = $r->qInt('days', 1);
            if (!$this->app->session->loggedIn() || $days < 2 || $days > self::MAX_DAYS || count($r->query) > 1) {
                return $this->redirect('/arxiv/' . $date . ($this->app->session->loggedIn() && $days > 1 ? '?days=' . min($days, self::MAX_DAYS) : ''), 301);
            }
        } elseif ($r->query) {
            return $this->redirect('/arxiv/' . $date, 301);
        }
        return $this->show($r, $date, $days, false);
    }

    public function month(Request $r, array $p): Response
    {
        $this->requireUser($r);
        if (!preg_match('/^(\d{4})-(\d{2})$/D', $p['month'], $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
            $this->notFound();
        }
        [$cats, $keys, $custom] = $this->preferences();
        $start = $p['month'] . '-01';
        $end = gmdate('Y-m-d', strtotime($start . ' +1 month -1 day'));
        $matcher = new KeywordMatcher($keys);
        $new = $matcher->filter($this->app->arxiv()->queryNew($start, $end, $cats), false, $cats);
        $repl = $matcher->filter($this->app->arxiv()->queryReplace($start, $end, $cats), true, $cats);
        $title = 'Filtered abstracts for ' . implode(', ', $cats) . ': ' . gmdate('F Y', (int) strtotime($start));
        return $this->renderListing($r, $title, $new, $repl, $cats, $keys, $custom, [
            'canonical' => '/arxiv/month/' . $p['month'], 'noindex' => true, 'nav_dates' => [], 'is_latest' => false,
            'date' => $start, 'days' => 0, 'month' => $p['month'],
        ]);
    }

    private function show(Request $r, string $date, int $days, bool $isLatestUrl): Response
    {
        $arxiv = $this->app->arxiv();
        $latest = $this->latestDate();
        if ($date > $latest || ($days === 1 && !$arxiv->hasDate($date))) {
            // Fast 404 for dates with no announcements (weekends, future, garbage).
            $this->notFound();
        }
        [$cats, $keys, $custom] = $this->preferences();
        $start = $days > 1 ? gmdate('Y-m-d', (int) strtotime($date . ' -' . $days . ' days')) : $date;
        $matcher = new KeywordMatcher($keys);
        $new = $matcher->filter($arxiv->queryNew($start, $date, $cats), false, $cats);
        $repl = $matcher->filter($arxiv->queryReplace($start, $date, $cats), true, $cats);

        $dateStr = gmdate('l, jS F Y', (int) strtotime($date));
        $title = 'Filtered abstracts for ' . implode(', ', $cats) . ': ' . ($days > 1 ? "$days days to $dateStr" : $dateStr);

        // Date navigation: up to 7 later and 7 earlier announcement dates.
        $nav = array_merge(array_reverse($arxiv->datesAfter($date, 7)), array_slice($arxiv->datesBefore($date, 8), 1));
        $nav = array_values(array_filter($nav, static fn ($d) => $d <= $latest));
        rsort($nav);

        if (!$this->app->session->loggedIn()) {
            $this->cacheable($r, $date === $latest ? 600 : 86400);
        }
        return $this->renderListing($r, $title, $new, $repl, $cats, $keys, $custom, [
            'canonical' => $isLatestUrl ? '/arxiv' : '/arxiv/' . $date,
            'noindex' => !$isLatestUrl,
            'nav_dates' => $nav,
            'is_latest' => $date === $latest,
            'date' => $date,
            'days' => $days,
            'week_start' => gmdate('Y-m-d', (int) strtotime($date . ' -7 days')),
            'month' => '',
        ]);
    }

    private function renderListing(Request $r, string $title, array $new, array $repl, array $cats, array $keys, bool $custom, array $extra): Response
    {
        $tags = array_merge(array_column($new, 'tag'), array_column($repl, 'tag'));
        $extra += $this->annotations($tags);
        $months = [];
        if ($this->app->session->loggedIn()) {
            $latest = $this->latestDate();
            $ly = (int) substr($latest, 0, 4);
            $lm = (int) substr($latest, 5, 2);
            for ($y = $ly; $y >= $ly - 2; $y--) {
                for ($m = ($y === $ly ? $lm : 12); $m >= 1; $m--) {
                    $months[$y][] = sprintf('%04d-%02d', $y, $m);
                }
            }
        }
        return $this->render($r, 'arxiv/listing.html.twig', $extra + [
            'title' => $title,
            'new' => $new,
            'replacements' => $repl,
            'cats' => $cats,
            'keywords' => $keys,
            'custom' => $custom,
            'months' => $months,
            'mathjax' => true,
        ]);
    }

    /**
     * Per-paper extras: is it bookmarked by me, does a discussion topic exist.
     * @param list<string> $tags
     */
    public function annotations(array $tags): array
    {
        $bookmarked = [];
        $discussions = [];
        if ($tags) {
            $db = $this->app->db();
            $ph = Database::placeholders(count($tags));
            if ($this->app->session->loggedIn()) {
                foreach ($db->column("SELECT arxiv_tag FROM bookmarks WHERE user_id = ? AND arxiv_tag IN ($ph)", [$this->app->session->id(), ...$tags]) as $t) {
                    $bookmarked[(string) $t] = true;
                }
            }
            foreach ($db->all("SELECT p.arxiv_tag, MIN(t.id) AS topic_id FROM papers p JOIN topics t ON t.paper_id = p.id AND t.visible = 1
                               WHERE p.arxiv_tag IN ($ph) GROUP BY p.arxiv_tag", $tags) as $row) {
                $discussions[(string) $row['arxiv_tag']] = (int) $row['topic_id'];
            }
        }
        return ['bookmarked' => $bookmarked, 'discussions' => $discussions];
    }

    /** Today's matches for the home page (logged-in) or default preview (anonymous). */
    public function todaysMatches(int $limit): array
    {
        $date = $this->latestDate();
        [$cats, $keys] = $this->preferences();
        $matcher = new KeywordMatcher($keys);
        $items = $matcher->filter($this->app->arxiv()->queryNew($date, $date, $cats), false, $cats);
        return ['date' => $date, 'total' => count($items), 'items' => array_slice($items, 0, $limit), 'cats' => $cats];
    }

    /** /arxiv/search: date range + categories + keyword (logged in; rate limited). */
    public function search(Request $r): Response
    {
        $this->requireUser($r);
        $q = mb_substr($r->q('q'), 0, 200);
        $c = $r->query['c'] ?? [];
        $cats = is_array($c) ? array_values(array_intersect(array_filter($c, 'is_string'), self::CATEGORIES)) : [];
        [$myCats] = $this->preferences();
        if (!$cats) {
            $cats = $myCats;
        }
        $from = self::validDate($r->q('from')) ? $r->q('from') : gmdate('Y-m-d', (int) strtotime($this->latestDate() . ' -30 days'));
        $to = self::validDate($r->q('to')) ? $r->q('to') : $this->latestDate();
        $results = [];
        $error = '';
        $truncated = false;
        if ($q !== '') {
            $this->throttle('search', 'u' . $this->app->session->id());
            if ((strtotime($to) - strtotime($from)) > 366 * 86400) {
                $from = gmdate('Y-m-d', (int) strtotime($to . ' -366 days'));
            }
            $keys = [preg_quote($q, '#')];
            $matcher = new KeywordMatcher($keys);
            // Pre-filter in SQL with LIKE on the plain term, then score/highlight in PHP.
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $rows = $this->app->arxiv()->db->all(
                'SELECT arxiv_tag, date, arxiv, title, authors, comments, abstract FROM ARXIV_NEW
                 WHERE date >= ? AND date <= ? AND arxiv IN (' . Database::placeholders(count($cats)) . ")
                 AND (title LIKE ? ESCAPE '\\' OR authors LIKE ? ESCAPE '\\' OR abstract LIKE ? ESCAPE '\\')
                 ORDER BY date DESC LIMIT 501",
                [$from, $to, ...$cats, $like, $like, $like]
            );
            $truncated = count($rows) > 500;
            $results = $matcher->filter(array_slice($rows, 0, 500), false, $cats);
            usort($results, static fn ($a, $b) => [$b['date'], $b['score']] <=> [$a['date'], $a['score']]);
        }
        return $this->render($r, 'arxiv/search.html.twig', [
            'q' => $q, 'cats' => $cats, 'all_cats' => self::CATEGORIES, 'from' => $from, 'to' => $to,
            'results' => $results, 'error' => $error, 'truncated' => $truncated, 'noindex' => true, 'mathjax' => true,
        ] + $this->annotations(array_column($results, 'tag')));
    }

    public static function validDate(string $d): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $d, $m)) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[1] >= 1991;
    }

    /** Categories imported by the cron (see bin/arxiv_cron.php). */
    public const CATEGORIES = ['astro-ph', 'hep-ph', 'hep-th', 'gr-qc', 'quant-ph', 'physics', 'math', 'math-ph', 'hep-ex', 'cs', 'stat'];
}
