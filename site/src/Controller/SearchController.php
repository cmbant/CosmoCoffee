<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Forum\ForumService;
use Cosmo\Http\Request;
use Cosmo\Http\Response;

/** Post search (SQLite FTS5) and per-user post lists. Logged-in only. */
final class SearchController extends Controller
{
    public const PER_PAGE = 25;

    public function search(Request $r): Response
    {
        $this->requireUser($r);
        $q = mb_substr(trim($r->q('q')), 0, 200);
        $author = $r->qInt('author');
        $page = max(1, $r->qInt('page', 1));
        $results = [];
        $total = 0;
        $error = '';
        $authorName = $author ? (string) $this->app->db()->value('SELECT username FROM users WHERE id = ?', [$author]) : '';
        if ($q !== '' || $author) {
            $this->throttle('search', 'u' . $this->app->session->id());
            $forums = new ForumService($this->app);
            $ids = $forums->readableForumIds($this->app->session);
            $where = 'p.visible = 1 AND t.visible = 1 AND ' . $forums->unexpiredSql() . ' AND p.forum_id IN (' . implode(',', $ids ?: [0]) . ')';
            $params = [];
            $from = 'posts p JOIN topics t ON t.id = p.topic_id';
            if ($q !== '') {
                $from = 'posts_fts JOIN posts p ON p.id = posts_fts.rowid JOIN topics t ON t.id = p.topic_id';
                $where .= ' AND posts_fts MATCH ?';
                $params[] = self::ftsQuery($q);
            }
            if ($author) {
                $where .= ' AND p.author_id = ?';
                $params[] = $author;
            }
            try {
                $total = (int) $this->app->db()->value("SELECT COUNT(*) FROM $from WHERE $where", $params);
                $pages = max(1, (int) ceil(min($total, 1000) / self::PER_PAGE));
                if ($page > $pages) {
                    $this->notFound();
                }
                $order = $q !== '' && $r->q('sort') !== 'date' ? 'bm25(posts_fts, 3.0, 1.0), p.created DESC' : 'p.created DESC';
                $sel = $q !== '' ? "snippet(posts_fts, 1, '\x01', '\x02', '…', 30) AS snip" : 'substr(p.body_source, 1, 300) AS snip';
                $results = $this->app->db()->all("SELECT p.id, p.topic_id, p.author_id, p.author_name, p.created, t.title, $sel FROM $from WHERE $where
                    ORDER BY $order LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $params);
                foreach ($results as &$res) {
                    $snip = htmlspecialchars(ForumService::plainText((string) $res['snip']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $res['snippet_html'] = str_replace(["\x01", "\x02"], ['<mark>', '</mark>'], $snip);
                }
                unset($res);
            } catch (\PDOException) {
                $error = 'Sorry, that search could not be understood. Try plain words.';
            }
        }
        return $this->render($r, 'search.html.twig', [
            'q' => $q, 'author' => $author, 'author_name' => $authorName, 'results' => $results, 'total' => $total,
            'page' => $page, 'pages' => max(1, (int) ceil(min($total, 1000) / self::PER_PAGE)), 'error' => $error,
            'params' => array_filter(['q' => $q, 'author' => $author ?: '', 'sort' => $r->q('sort') === 'date' ? 'date' : '']),
            'sort' => $r->q('sort'), 'noindex' => true,
        ]);
    }

    /** Turn user input into a safe FTS5 query: quoted terms (prefix match on the last), implicit AND. */
    public static function ftsQuery(string $q): string
    {
        preg_match_all('/"[^"]+"|[\p{L}\p{N}_\-\.]+/u', $q, $m);
        $terms = [];
        foreach ($m[0] as $t) {
            $t = trim($t, '"');
            $t = str_replace('"', '', $t);
            if ($t !== '' && !in_array(strtoupper($t), ['AND', 'OR', 'NOT', 'NEAR'], true)) {
                $terms[] = '"' . $t . '"';
            }
        }
        if (!$terms) {
            return '""';
        }
        $last = array_pop($terms);
        $terms[] = $last . '*';
        return implode(' ', array_slice($terms, 0, 12));
    }
}
