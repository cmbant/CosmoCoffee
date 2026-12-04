<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Arxiv\ArxivRepository;
use Cosmo\Arxiv\KeywordMatcher;
use Cosmo\Db\Database;
use Cosmo\Http\HttpException;
use Cosmo\Http\Request;
use Cosmo\Http\Response;

/**
 * Paper bookmarks (legacy bookmark.php): own list with tags/notes/club sharing, other users' lists,
 * everyone's most popular, export. All state changes are POSTs.
 */
final class BookmarkController extends Controller
{
    public const PER_PAGE = 50;

    public function mine(Request $r): Response
    {
        $user = $this->requireUser($r);
        if ($r->hasQ('add')) {
            // Legacy GET links /bookmark.php?add=ID: confirm with a POST button instead of changing state on GET.
            $tag = ArxivRepository::normaliseTag($r->q('add'));
            return $this->render($r, 'bookmarks/confirm_add.html.twig', ['tag' => $tag, 'raw' => $r->q('add'), 'noindex' => true]);
        }
        return $this->listFor($r, (int) $user['id'], true);
    }

    public function ofUser(Request $r, array $p): Response
    {
        $this->requireUser($r);
        $id = (int) $p['id'];
        if ($id === $this->app->session->id()) {
            return $this->redirect('/bookmarks', 301);
        }
        if (!$this->app->db()->value('SELECT 1 FROM users WHERE id = ?', [$id])) {
            $this->notFound();
        }
        return $this->listFor($r, $id, false);
    }

    private function listFor(Request $r, int $userId, bool $own): Response
    {
        $db = $this->app->db();
        $tagFilter = $r->q('tag');
        $sort = $r->q('sort') === 'added' ? 'added' : 'paper';
        $page = max(1, $r->qInt('page', 1));

        $where = 'b.user_id = ?';
        $params = [$userId];
        if ($tagFilter === 'none') {
            $where .= ' AND NOT EXISTS (SELECT 1 FROM bookmark_tag_links l WHERE l.bookmark_id = b.id)';
        } elseif ($tagFilter !== '') {
            if (!ctype_digit($tagFilter)) {
                $this->notFound();
            }
            $where .= ' AND EXISTS (SELECT 1 FROM bookmark_tag_links l WHERE l.bookmark_id = b.id AND l.tag_id = ?)';
            $params[] = (int) $tagFilter;
        }
        $total = (int) $db->value("SELECT COUNT(*) FROM bookmarks b WHERE $where", $params);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        // ?edit=TAG (the [+] link, or "note, tags, club" from an arXiv listing): open that bookmark's editor,
        // on whichever page of the current listing holds it.
        $editTag = $own && $r->hasQ('edit') ? ArxivRepository::normaliseTag($r->q('edit')) : '';
        if ($editTag !== '' && !$r->hasQ('page')) {
            $b = $db->one("SELECT b.id, b.paper_date, b.bookmarked_at FROM bookmarks b WHERE $where AND b.arxiv_tag = ?", [...$params, $editTag]);
            if ($b !== null) {
                $col = $sort === 'added' ? 'bookmarked_at' : 'paper_date';
                $before = (int) $db->value("SELECT COUNT(*) FROM bookmarks b WHERE $where AND (b.$col > ? OR (b.$col = ? AND b.id > ?))",
                    [...$params, $b[$col], $b[$col], $b['id']]);
                $page = intdiv($before, self::PER_PAGE) + 1;
            }
        }
        if ($page > $pages) {
            $this->notFound();
        }
        $order = $sort === 'added' ? 'b.bookmarked_at DESC, b.id DESC' : 'b.paper_date DESC, b.id DESC';
        $rows = $db->all("SELECT b.*, j.shortname AS club_short, j.name AS club_name FROM bookmarks b
                          LEFT JOIN journal_clubs j ON j.id = b.club_id
                          WHERE $where ORDER BY $order LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $params);

        $tags = $db->all('SELECT id, tag FROM bookmark_tags WHERE user_id = ? ORDER BY tag COLLATE NOCASE', [$userId]);
        $tagNames = array_column($tags, 'tag', 'id');
        $links = [];
        if ($rows) {
            $ids = array_column($rows, 'id');
            foreach ($db->all('SELECT bookmark_id, tag_id FROM bookmark_tag_links WHERE bookmark_id IN (' . Database::placeholders(count($ids)) . ')', $ids) as $l) {
                if (isset($tagNames[$l['tag_id']])) {
                    $links[$l['bookmark_id']][] = ['id' => (int) $l['tag_id'], 'tag' => $tagNames[$l['tag_id']]];
                }
            }
        }
        $items = $this->withPapers($rows);
        foreach ($items as &$it) {
            $it['tags'] = $links[$it['id']] ?? [];
            usort($it['tags'], static fn ($a, $b) => strcasecmp($a['tag'], $b['tag']));
        }
        unset($it);

        $owner = $own ? $this->app->session->user : $db->one('SELECT id, username FROM users WHERE id = ?', [$userId]);
        $myClubs = $own ? $this->myClubs() : [];
        return $this->render($r, 'bookmarks/list.html.twig', [
            'own' => $own,
            'owner' => $owner,
            'items' => $items,
            'tags' => $tags,
            'tag_filter' => $tagFilter,
            'sort' => $sort,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'my_clubs' => $myClubs,
            'edit_tag' => $editTag,
            'list_path' => $own ? '/bookmarks' : '/bookmarks/user/' . $userId,
            'params' => array_filter(['tag' => $tagFilter, 'sort' => $sort === 'added' ? 'added' : '']),
            'noindex' => true,
            'mathjax' => true,
        ]);
    }

    public function everyone(Request $r): Response
    {
        $this->requireUser($r);
        $db = $this->app->db();
        $top = $r->qInt('top');
        if (!in_array($top, [0, 1, 3, 12], true)) {
            $this->notFound();
        }
        $page = max(1, $r->qInt('page', 1));
        $params = [];
        $cond = '';
        if ($top) {
            $cond = 'WHERE paper_date >= ?';
            $params[] = gmdate('Y-m-d', (int) strtotime("-$top months", $this->app->clock->now()));
            $order = 'ac DESC, paper_date DESC';
        } else {
            $order = 'paper_date DESC, ac DESC';
        }
        $total = $top ? (int) $db->value("SELECT COUNT(DISTINCT arxiv_tag) FROM bookmarks $cond", $params) : (int) $db->value('SELECT COUNT(DISTINCT arxiv_tag) FROM bookmarks');
        $pages = max(1, min(100, (int) ceil($total / self::PER_PAGE)));
        if ($page > $pages) {
            $this->notFound();
        }
        $rows = $db->all("SELECT arxiv_tag, MAX(paper_date) AS paper_date, COUNT(*) AS ac FROM bookmarks $cond
                          GROUP BY arxiv_tag ORDER BY $order LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE), $params);
        $items = $this->withPapers($rows);
        $mine = [];
        if ($items) {
            $tags = array_column($items, 'arxiv_tag');
            foreach ($db->column('SELECT arxiv_tag FROM bookmarks WHERE user_id = ? AND arxiv_tag IN (' . Database::placeholders(count($tags)) . ')', [$this->app->session->id(), ...$tags]) as $t) {
                $mine[(string) $t] = true;
            }
        }
        return $this->render($r, 'bookmarks/everyone.html.twig', [
            'items' => $items, 'top' => $top, 'page' => $page, 'pages' => $pages, 'bookmarked' => $mine,
            'params' => array_filter(['top' => $top ?: '']), 'noindex' => true, 'mathjax' => true,
        ]);
    }

    public function export(Request $r): Response
    {
        $user = $this->requireUser($r);
        $fields = array_values(array_intersect(explode(',', $r->q('fields', 'arxiv')), ['arxiv', 'pdf', 'date', 'authors', 'title', 'tags', 'note']));
        if (!$fields) {
            $fields = ['arxiv'];
        }
        $sep = $r->q('separator') === 'tab' ? "\t" : ' ';
        $db = $this->app->db();
        $where = 'b.user_id = ?';
        $params = [(int) $user['id']];
        $club = $r->qInt('club');
        if ($club > 0) {
            if (!$this->app->db()->value('SELECT 1 FROM club_members WHERE club_id = ? AND user_id = ?', [$club, $user['id']])) {
                throw new HttpException(403);
            }
            $rows = $db->all('SELECT b.arxiv_tag, MAX(b.paper_date) AS paper_date, \'\' AS note, 0 AS id FROM bookmarks b
                JOIN club_members c ON c.user_id = b.user_id AND c.club_id = b.club_id
                LEFT JOIN club_paper_status ps ON ps.club_id = b.club_id AND ps.arxiv_tag = b.arxiv_tag
                WHERE b.club_id = ? AND COALESCE(ps.status, 0) = ? GROUP BY b.arxiv_tag ORDER BY paper_date DESC LIMIT 10000', [$club, max(0, min(2, $r->qInt('status')))]);
        } else {
            $tag = $r->q('tag');
            if ($tag === 'none') {
                $where .= ' AND NOT EXISTS (SELECT 1 FROM bookmark_tag_links l WHERE l.bookmark_id = b.id)';
            } elseif (ctype_digit($tag)) {
                $where .= ' AND EXISTS (SELECT 1 FROM bookmark_tag_links l WHERE l.bookmark_id = b.id AND l.tag_id = ?)';
                $params[] = (int) $tag;
            }
            $rows = $db->all("SELECT b.id, b.arxiv_tag, b.paper_date, b.note FROM bookmarks b WHERE $where ORDER BY b.paper_date DESC, b.id DESC LIMIT 10000", $params);
        }
        $papers = in_array('authors', $fields, true) || in_array('title', $fields, true)
            ? $this->app->arxiv()->papersByTags(array_column($rows, 'arxiv_tag')) : [];
        $tagMap = [];
        if (in_array('tags', $fields, true)) {
            foreach ($db->all('SELECT l.bookmark_id, t.tag FROM bookmark_tag_links l JOIN bookmark_tags t ON t.id = l.tag_id WHERE t.user_id = ?', [$user['id']]) as $l) {
                $tagMap[$l['bookmark_id']][] = $l['tag'];
            }
        }
        $out = '';
        foreach ($rows as $row) {
            $t = $row['arxiv_tag'];
            $vals = [];
            foreach ($fields as $f) {
                $vals[] = match ($f) {
                    'arxiv' => $t,
                    'pdf' => 'https://arxiv.org/pdf/' . $t,
                    'date' => $row['paper_date'],
                    'authors' => KeywordMatcher::clean((string) ($papers[$t]['authors'] ?? '')),
                    'title' => KeywordMatcher::clean((string) ($papers[$t]['title'] ?? '')),
                    'tags' => implode(';', $tagMap[$row['id']] ?? []),
                    'note' => str_replace(["\r", "\n"], ' ', (string) $row['note']),
                };
            }
            $out .= trim(implode($sep, $vals)) . "\n";
        }
        $resp = Response::text($out);
        $resp->setHeader('Content-Disposition', 'inline; filename="bookmarks.txt"');
        return $resp;
    }

    // ------------------------------------------------------------------ actions (POST)

    public function add(Request $r): Response
    {
        $user = $this->requireUser($r);
        $raw = $r->p('tag');
        $tag = ArxivRepository::normaliseTag($raw);
        $ajax = $r->header('x-requested-with') === 'fetch';
        if ($tag === '') {
            return $this->actionResult($r, $ajax, false, 'That does not look like an arXiv identifier: ' . $raw);
        }
        $paper = $this->app->arxiv()->paper($tag);
        if ($paper === null) {
            return $this->actionResult($r, $ajax, false, "Paper $tag is not in the arXiv new-papers database (only papers announced in the categories we import can be bookmarked).");
        }
        $db = $this->app->db();
        $club = $r->p('club_id') === '' ? null : $r->pInt('club_id');
        if ($club !== null && $club > 0 && !$db->value('SELECT 1 FROM club_members WHERE club_id = ? AND user_id = ?', [$club, $user['id']])) {
            throw new HttpException(403, 'You are not a member of that journal club.');
        }
        $db->run('INSERT INTO bookmarks (user_id, arxiv_tag, bookmarked_at, paper_date) VALUES (?,?,?,?) ON CONFLICT(user_id, arxiv_tag) DO NOTHING',
            [$user['id'], $tag, $this->app->clock->now(), (string) $paper['date']]);
        if ($club !== null) {
            // "add to <club>" on an arXiv listing: bookmark and share in one step (0 unshares, keeping the bookmark).
            $db->run('UPDATE bookmarks SET club_id = ? WHERE user_id = ? AND arxiv_tag = ?', [max(0, $club), $user['id'], $tag]);
        }
        $clubId = (int) $db->value('SELECT club_id FROM bookmarks WHERE user_id = ? AND arxiv_tag = ?', [$user['id'], $tag]);
        return $this->actionResult($r, $ajax, true, '', '/bookmarks?msg=bookmarked#' . rawurlencode($tag), ['bookmarked' => true, 'club_id' => $clubId]);
    }

    public function delete(Request $r): Response
    {
        $user = $this->requireUser($r);
        $tag = $r->p('tag');
        $this->app->db()->run('DELETE FROM bookmarks WHERE user_id = ? AND arxiv_tag = ?', [$user['id'], $tag]);
        return $this->actionResult($r, $r->header('x-requested-with') === 'fetch', true, '', '/bookmarks', ['bookmarked' => false, 'club_id' => 0]);
    }

    public function edit(Request $r, array $p): Response
    {
        $user = $this->requireUser($r);
        $db = $this->app->db();
        $b = $db->one('SELECT * FROM bookmarks WHERE id = ? AND user_id = ?', [(int) $p['id'], $user['id']]);
        if ($b === null) {
            $this->notFound();
        }
        $note = mb_substr(trim(str_replace(["\r", "\n"], ' ', $r->p('note'))), 0, 255);
        $add = array_map('intval', $r->pArray('add_tags'));
        $remove = array_map('intval', $r->pArray('remove_tags'));
        $newTag = mb_substr(trim($r->p('new_tag')), 0, 30);
        $db->tx(function () use ($db, $b, $note, $add, $remove, $newTag, $user) {
            $db->run('UPDATE bookmarks SET note = ? WHERE id = ?', [$note, $b['id']]);
            if ($newTag !== '') {
                $db->run('INSERT INTO bookmark_tags (user_id, tag) VALUES (?, ?) ON CONFLICT(user_id, tag) DO NOTHING', [$user['id'], $newTag]);
                $add[] = (int) $db->value('SELECT id FROM bookmark_tags WHERE user_id = ? AND tag = ?', [$user['id'], $newTag]);
            }
            foreach (array_unique($add) as $t) {
                $db->run('INSERT OR IGNORE INTO bookmark_tag_links (bookmark_id, tag_id) SELECT ?, id FROM bookmark_tags WHERE id = ? AND user_id = ?', [$b['id'], $t, $user['id']]);
            }
            foreach (array_unique($remove) as $t) {
                $db->run('DELETE FROM bookmark_tag_links WHERE bookmark_id = ? AND tag_id = ?', [$b['id'], $t]);
            }
        });
        return $this->redirect(self::safeRedirect($r->p('return'), '/bookmarks') . '#' . rawurlencode((string) $b['arxiv_tag']));
    }

    public function setClub(Request $r, array $p): Response
    {
        $user = $this->requireUser($r);
        $club = $r->pInt('club_id');
        if ($club > 0 && !$this->app->db()->value('SELECT 1 FROM club_members WHERE club_id = ? AND user_id = ?', [$club, $user['id']])) {
            throw new HttpException(403, 'You are not a member of that journal club.');
        }
        $this->app->db()->run('UPDATE bookmarks SET club_id = ? WHERE id = ? AND user_id = ?', [$club, (int) $p['id'], $user['id']]);
        $tag = (string) $this->app->db()->value('SELECT arxiv_tag FROM bookmarks WHERE id = ? AND user_id = ?', [(int) $p['id'], $user['id']]);
        return $this->redirect(self::safeRedirect($r->p('return'), '/bookmarks') . '#' . rawurlencode($tag));
    }

    public function addTag(Request $r): Response
    {
        $user = $this->requireUser($r);
        $name = mb_substr(trim($r->p('tag')), 0, 30);
        if ($name !== '') {
            $this->app->db()->run('INSERT INTO bookmark_tags (user_id, tag) VALUES (?, ?) ON CONFLICT(user_id, tag) DO NOTHING', [$user['id'], $name]);
        }
        return $this->redirect('/bookmarks/tags');
    }

    public function deleteTag(Request $r, array $p): Response
    {
        $user = $this->requireUser($r);
        $this->app->db()->run('DELETE FROM bookmark_tags WHERE id = ? AND user_id = ?', [(int) $p['id'], $user['id']]);
        return $this->redirect('/bookmarks/tags');
    }

    public function renameTag(Request $r, array $p): Response
    {
        $user = $this->requireUser($r);
        $name = mb_substr(trim($r->p('tag')), 0, 30);
        if ($name !== '') {
            try {
                $this->app->db()->run('UPDATE bookmark_tags SET tag = ? WHERE id = ? AND user_id = ?', [$name, (int) $p['id'], $user['id']]);
            } catch (\PDOException) {
                // duplicate name: ignore
            }
        }
        return $this->redirect('/bookmarks/tags');
    }

    public function tags(Request $r): Response
    {
        $user = $this->requireUser($r);
        $tags = $this->app->db()->all('SELECT t.id, t.tag, COUNT(l.bookmark_id) AS n FROM bookmark_tags t
            LEFT JOIN bookmark_tag_links l ON l.tag_id = t.id WHERE t.user_id = ? GROUP BY t.id ORDER BY t.tag COLLATE NOCASE', [$user['id']]);
        return $this->render($r, 'bookmarks/tags.html.twig', ['tags' => $tags, 'noindex' => true]);
    }

    // ------------------------------------------------------------------ helpers

    /** Merge rows having arxiv_tag with paper details from arxiv.db (cleaned for display). */
    public function withPapers(array $rows): array
    {
        $papers = $this->app->arxiv()->papersByTags(array_column($rows, 'arxiv_tag'));
        foreach ($rows as &$row) {
            $p = $papers[$row['arxiv_tag']] ?? null;
            $row['title'] = $p ? KeywordMatcher::clean((string) $p['title']) : '';
            $row['authors'] = $p ? KeywordMatcher::texAccents(KeywordMatcher::clean((string) $p['authors'])) : '';
            $row['arxiv'] = $p['arxiv'] ?? '';
        }
        unset($row);
        return $rows;
    }

    /** @return list<array<string,mixed>> */
    public function myClubs(): array
    {
        return $this->app->db()->all('SELECT j.id, j.name, j.shortname, c.manager FROM club_members c JOIN journal_clubs j ON j.id = c.club_id
            WHERE c.user_id = ? ORDER BY j.name COLLATE NOCASE', [$this->app->session->id()]);
    }

    private function actionResult(Request $r, bool $ajax, bool $ok, string $error, string $redirect = '/bookmarks', array $data = []): Response
    {
        if ($ajax) {
            return Response::json(['ok' => $ok, 'error' => $error] + $data, $ok ? 200 : 400);
        }
        if (!$ok) {
            return $this->render($r, 'message.html.twig', ['title' => 'Bookmark', 'message' => $error, 'noindex' => true], 400);
        }
        $ret = self::safeRedirect($r->p('return'), '');
        return $this->redirect($ret !== '' ? $ret : $redirect);
    }
}
