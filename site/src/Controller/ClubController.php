<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Db\Database;
use Cosmo\Http\HttpException;
use Cosmo\Http\Request;
use Cosmo\Http\Response;

/**
 * Journal clubs (legacy journalclub.php, listclubs.php and bookmark.php?club=N).
 * A club's paper list = bookmarks that members have shared with the club; managers mark papers
 * as current / old (1) / ignored (2).
 */
final class ClubController extends Controller
{
    public const STATUS_CURRENT = 0;
    public const STATUS_OLD = 1;
    public const STATUS_IGNORED = 2;
    public const PER_PAGE = 50;

    /** My clubs: membership, management forms, create new. */
    public function index(Request $r): Response
    {
        $user = $this->requireUser($r);
        $db = $this->app->db();
        $clubs = $db->all('SELECT j.*, c.manager FROM club_members c JOIN journal_clubs j ON j.id = c.club_id
                           WHERE c.user_id = ? ORDER BY c.manager DESC, j.name COLLATE NOCASE', [$user['id']]);
        foreach ($clubs as &$c) {
            $c['members'] = $db->all('SELECT u.id, u.username, c.manager FROM club_members c JOIN users u ON u.id = c.user_id
                                      WHERE c.club_id = ? ORDER BY c.manager DESC, u.username COLLATE NOCASE', [$c['id']]);
        }
        unset($c);
        return $this->render($r, 'clubs/index.html.twig', ['clubs' => $clubs, 'error' => $r->q('error') === 'exists' ? 'A journal club with that name already exists.' : '', 'noindex' => true]);
    }

    public function all(Request $r): Response
    {
        $this->requireUser($r);
        $clubs = $this->app->db()->all('SELECT j.*, (SELECT COUNT(*) FROM club_members c WHERE c.club_id = j.id) AS n,
            EXISTS (SELECT 1 FROM club_members c WHERE c.club_id = j.id AND c.user_id = ?) AS member
            FROM journal_clubs j ORDER BY j.name COLLATE NOCASE', [$this->app->session->id()]);
        return $this->render($r, 'clubs/all.html.twig', ['clubs' => $clubs, 'noindex' => true]);
    }

    /** Club paper list (legacy bookmark.php?club=N). */
    public function show(Request $r, array $p): Response
    {
        $this->requireUser($r);
        $db = $this->app->db();
        $id = (int) $p['id'];
        $club = $db->one('SELECT * FROM journal_clubs WHERE id = ?', [$id]);
        if ($club === null) {
            $this->notFound();
        }
        $status = $r->qInt('status');
        if (!in_array($status, [0, 1, 2], true)) {
            $this->notFound();
        }
        $sort = $r->q('sort') === 'added' ? 'added' : 'paper';
        $page = max(1, $r->qInt('page', 1));
        $members = $db->all('SELECT u.id, u.username, u.email, c.manager FROM club_members c JOIN users u ON u.id = c.user_id
                             WHERE c.club_id = ? ORDER BY c.manager DESC, u.username COLLATE NOCASE', [$id]);
        $me = $this->app->session->id();
        $isManager = false;
        $isMember = false;
        foreach ($members as $m) {
            if ((int) $m['id'] === $me) {
                $isMember = true;
                $isManager = (int) $m['manager'] === 1;
            }
        }
        $base = 'FROM bookmarks b JOIN club_members c ON c.user_id = b.user_id AND c.club_id = b.club_id
                 LEFT JOIN club_paper_status ps ON ps.club_id = b.club_id AND ps.arxiv_tag = b.arxiv_tag
                 WHERE b.club_id = ? AND COALESCE(ps.status, 0) = ?';
        $total = (int) $db->value("SELECT COUNT(DISTINCT b.arxiv_tag) $base", [$id, $status]);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        if ($page > $pages) {
            $this->notFound();
        }
        $order = $sort === 'added' ? 'bookdate DESC, book_id DESC' : 'paper_date DESC, bookdate DESC, book_id DESC';
        $rows = $db->all("SELECT b.arxiv_tag, COUNT(*) AS ac, MAX(b.bookmarked_at) AS bookdate, MAX(b.id) AS book_id, MAX(b.paper_date) AS paper_date
                          $base GROUP BY b.arxiv_tag ORDER BY $order LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), [$id, $status]);
        // Who bookmarked each paper, with their notes.
        $who = [];
        if ($rows) {
            $tags = array_column($rows, 'arxiv_tag');
            foreach ($db->all('SELECT b.arxiv_tag, u.username, u.id AS user_id, b.note FROM bookmarks b JOIN users u ON u.id = b.user_id
                    JOIN club_members c ON c.user_id = b.user_id AND c.club_id = b.club_id
                    WHERE b.club_id = ? AND b.arxiv_tag IN (' . Database::placeholders(count($tags)) . ') ORDER BY u.username COLLATE NOCASE', [$id, ...$tags]) as $w) {
                $who[$w['arxiv_tag']][] = $w;
            }
        }
        $items = (new BookmarkController($this->app))->withPapers($rows);
        foreach ($items as &$it) {
            $it['who'] = $who[$it['arxiv_tag']] ?? [];
        }
        unset($it);
        $emails = $isManager ? implode(',', array_filter(array_map(static fn ($m) => (int) $m['id'] !== $me ? $m['email'] : null, $members))) : '';
        return $this->render($r, 'clubs/show.html.twig', [
            'club' => $club, 'members' => $members, 'is_manager' => $isManager, 'is_member' => $isMember,
            'items' => $items, 'status' => $status, 'sort' => $sort, 'page' => $page, 'pages' => $pages, 'total' => $total,
            'emails' => $emails, 'params' => array_filter(['status' => $status ?: '', 'sort' => $sort === 'added' ? 'added' : '']),
            'noindex' => true, 'mathjax' => true,
        ]);
    }

    // ------------------------------------------------------------------ POST actions

    public function create(Request $r): Response
    {
        $user = $this->requireUser($r);
        $name = mb_substr(trim($r->p('name')), 0, 255);
        if ($name === '') {
            return $this->redirect('/clubs');
        }
        $db = $this->app->db();
        if ($db->value('SELECT 1 FROM journal_clubs WHERE name = ? COLLATE NOCASE', [$name])) {
            return $this->redirect('/clubs?error=exists');
        }
        $id = $db->tx(function () use ($db, $name, $user) {
            $db->run('INSERT INTO journal_clubs (name, shortname) VALUES (?, ?)', [$name, mb_substr($name, 0, 32)]);
            $id = $db->lastId();
            $db->run('INSERT INTO club_members (club_id, user_id, manager) VALUES (?, ?, 1)', [$id, $user['id']]);
            return $id;
        });
        return $this->redirect('/clubs#club-' . $id);
    }

    public function update(Request $r, array $p): Response
    {
        $id = $this->managed($r, $p);
        $this->app->db()->run('UPDATE journal_clubs SET description = ?, shortname = ? WHERE id = ?',
            [mb_substr(trim($r->p('description')), 0, 5000), mb_substr(trim($r->p('shortname')), 0, 32), $id]);
        return $this->redirect('/clubs#club-' . $id);
    }

    public function delete(Request $r, array $p): Response
    {
        $id = $this->managed($r, $p);
        if ($r->p('confirm') !== 'yes') {
            throw new HttpException(400, 'Please tick the confirmation box to delete the club.');
        }
        $db = $this->app->db();
        $db->tx(function () use ($db, $id) {
            $db->run('UPDATE bookmarks SET club_id = 0 WHERE club_id = ?', [$id]);
            $db->run('DELETE FROM journal_clubs WHERE id = ?', [$id]); // members/status cascade
        });
        return $this->redirect('/clubs');
    }

    public function addMember(Request $r, array $p): Response
    {
        $id = $this->managed($r, $p);
        $name = trim($r->p('username'));
        $db = $this->app->db();
        $u = $db->one('SELECT id FROM users WHERE username_clean = ?', [AccountController::cleanUsername($name)]);
        if ($u === null) {
            throw new HttpException(400, 'No CosmoCoffee user found with username "' . $name . '".');
        }
        $db->run('INSERT INTO club_members (club_id, user_id, manager) VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
            [$id, $u['id'], $r->p('manager') !== '' ? 1 : 0]);
        return $this->redirect('/clubs#club-' . $id);
    }

    public function removeMember(Request $r, array $p): Response
    {
        $user = $this->requireUser($r);
        $id = (int) $p['id'];
        $target = $r->pInt('user_id');
        if ($target !== (int) $user['id']) {
            $this->managed($r, $p);
        }
        $db = $this->app->db();
        $managers = (int) $db->value('SELECT COUNT(*) FROM club_members WHERE club_id = ? AND manager = 1 AND user_id <> ?', [$id, $target]);
        $targetIsManager = (int) $db->value('SELECT manager FROM club_members WHERE club_id = ? AND user_id = ?', [$id, $target]) === 1;
        if ($targetIsManager && $managers === 0) {
            throw new HttpException(400, 'A club needs at least one manager: make someone else a manager first, or delete the club.');
        }
        $db->tx(function () use ($db, $id, $target) {
            $db->run('DELETE FROM club_members WHERE club_id = ? AND user_id = ?', [$id, $target]);
            $db->run('UPDATE bookmarks SET club_id = 0 WHERE club_id = ? AND user_id = ?', [$id, $target]);
        });
        return $this->redirect($target === (int) $user['id'] ? '/clubs' : '/clubs#club-' . $id);
    }

    public function makeManager(Request $r, array $p): Response
    {
        $id = $this->managed($r, $p);
        $this->app->db()->run('UPDATE club_members SET manager = 1 WHERE club_id = ? AND user_id = ?', [$id, $r->pInt('user_id')]);
        return $this->redirect('/clubs#club-' . $id);
    }

    public function setStatus(Request $r, array $p): Response
    {
        $id = $this->managed($r, $p);
        $status = $r->pInt('status');
        $tag = $r->p('tag');
        if (!in_array($status, [0, 1, 2], true) || !\Cosmo\Arxiv\ArxivRepository::isValidTag($tag)) {
            throw new HttpException(400);
        }
        $this->app->db()->run('INSERT INTO club_paper_status (club_id, arxiv_tag, status) VALUES (?,?,?)
            ON CONFLICT(club_id, arxiv_tag) DO UPDATE SET status = excluded.status', [$id, $tag, $status]);
        if ($r->header('x-requested-with') === 'fetch') {
            return Response::json(['ok' => true]);
        }
        return $this->redirect(self::safeRedirect($r->p('return'), '/club/' . $id));
    }

    /** Require that the current user manages club {id}; returns the id. */
    private function managed(Request $r, array $p): int
    {
        $user = $this->requireUser($r);
        $id = (int) $p['id'];
        if (!$this->app->db()->value('SELECT 1 FROM club_members WHERE club_id = ? AND user_id = ? AND manager = 1', [$id, $user['id']])) {
            throw new HttpException(403, 'Only club managers can do that.');
        }
        return $id;
    }
}
