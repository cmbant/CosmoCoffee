<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Http\Request;
use Cosmo\Http\Response;

final class HomeController extends Controller
{
    /** Forums whose recent threads appear on the home page (most recently active first). */
    public const HOME_FORUMS = [11, 8, 9];

    public function home(Request $r): Response
    {
        if (array_diff(array_keys($r->query), ['msg'])) {
            return $this->redirect('/', 301);
        }
        $s = $this->app->session;
        $arxivDate = (new ArxivController($this->app))->latestDate();
        $db = $this->app->db();
        $recent = [];
        $forums = new \Cosmo\Forum\ForumService($this->app);
        $readable = $forums->readableForumIds($s);
        foreach (self::HOME_FORUMS as $fid) {
            if (!in_array($fid, $readable, true)) {
                continue;
            }
            $recent[] = [
                'id' => $fid,
                'name' => (string) $db->value('SELECT name FROM forums WHERE id = ?', [$fid]),
                'topics' => $db->all('SELECT id, title, last_post_time, last_poster_name, reply_count FROM topics t
                                      WHERE forum_id = ? AND visible = 1 AND ' . $forums->unexpiredSql() . ' ORDER BY last_post_time DESC LIMIT 8', [$fid]),
            ];
        }
        // Forum with the most recent post first (ties and empty forums keep the HOME_FORUMS order).
        usort($recent, static fn (array $a, array $b) => (int) ($b['topics'][0]['last_post_time'] ?? 0) <=> (int) ($a['topics'][0]['last_post_time'] ?? 0));
        $bookmarks = [];
        $clubs = [];
        if ($s->loggedIn()) {
            $rows = $db->all('SELECT arxiv_tag, paper_date, note FROM bookmarks WHERE user_id = ? ORDER BY bookmarked_at DESC, id DESC LIMIT 8', [$s->id()]);
            $bookmarks = (new BookmarkController($this->app))->withPapers($rows);
            $clubs = $db->all('SELECT j.id, j.name FROM club_members c JOIN journal_clubs j ON j.id = c.club_id WHERE c.user_id = ? ORDER BY j.name COLLATE NOCASE', [$s->id()]);
        } elseif ($r->q('msg') === '') {
            $this->cacheable($r, 300);
        }
        return $this->render($r, 'home.html.twig', [
            'arxiv_date' => $arxivDate,
            'recent' => $recent,
            'bookmarks' => $bookmarks,
            'clubs' => $clubs,
            'mathjax' => $bookmarks !== [],
            'canonical' => '/',
        ]);
    }

    public function help(Request $r): Response
    {
        if ($r->query) {
            return $this->redirect('/help', 301);
        }
        if (!$this->app->session->loggedIn()) {
            $this->cacheable($r, 3600);
        }
        return $this->render($r, 'help.html.twig', ['terms' => AccountController::TERMS]);
    }
}
