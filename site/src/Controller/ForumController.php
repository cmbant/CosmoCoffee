<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Forum\ForumService;
use Cosmo\Http\HttpException;
use Cosmo\Http\Request;
use Cosmo\Http\Response;
use Cosmo\Text\BbcodeRenderer;

/** Read-only forum views: forum list, topic list, topic. */
final class ForumController extends Controller
{
    public const TOPICS_PER_PAGE = 30;
    public const POSTS_PER_PAGE = 20;

    private function forums(): ForumService
    {
        return new ForumService($this->app);
    }

    /** Load a forum the current user may read (404 for staff-only, login redirect for registered-only). */
    public function loadForum(Request $r, int $id): array
    {
        $forum = $this->app->db()->one('SELECT * FROM forums WHERE id = ?', [$id]);
        if ($forum === null) {
            $this->notFound();
        }
        if (!$this->forums()->canRead($forum, $this->app->session)) {
            if ($forum['access'] === 'registered') {
                $this->requireUser($r);
            }
            $this->notFound();
        }
        return $forum;
    }

    /** Old site-admin forums: still readable by direct link, but only listed for staff. */
    public const UNLISTED_FORUMS = [5];

    public function index(Request $r): Response
    {
        if ($r->query) {
            return $this->redirect('/forums', 301);
        }
        $s = $this->app->session;
        // Expired topics ("Show until" date passed) count for nothing here: not in the totals, not as last post.
        $live = $this->forums()->unexpiredSql();
        $forums = $this->app->db()->all("SELECT f.*, p.created AS last_time, p.author_name AS last_author, p.topic_id AS last_topic, lt.title AS last_title,
                f.topic_count - COALESCE(x.topics, 0) AS topic_count, f.post_count - COALESCE(x.posts, 0) AS post_count
            FROM forums f
            LEFT JOIN (SELECT forum_id, COUNT(*) AS topics, SUM(reply_count + 1) AS posts FROM topics t WHERE t.visible = 1 AND NOT $live GROUP BY forum_id) x ON x.forum_id = f.id
            LEFT JOIN posts p ON p.id = CASE WHEN x.topics IS NULL THEN f.last_post_id
                ELSE (SELECT MAX(t.last_post_id) FROM topics t WHERE t.forum_id = f.id AND t.visible = 1 AND $live) END
            LEFT JOIN topics lt ON lt.id = p.topic_id
            WHERE " . $this->forums()->readableForumsSql($s) . ' ORDER BY f.in_nav DESC, f.position, f.id');
        if (!$s->isStaff()) {
            $forums = array_filter($forums, static fn ($f) => !in_array((int) $f['id'], self::UNLISTED_FORUMS, true));
        }
        if (!$s->loggedIn()) {
            $this->cacheable($r, 300);
        }
        return $this->render($r, 'forum/index.html.twig', [
            'main' => array_values(array_filter($forums, static fn ($f) => (int) $f['in_nav'] === 1)),
            'archive' => array_values(array_filter($forums, static fn ($f) => (int) $f['in_nav'] === 0)),
        ]);
    }

    public function forum(Request $r, array $p): Response
    {
        $forum = $this->loadForum($r, (int) $p['id']);
        if (array_diff(array_keys($r->query), ['page', 'msg']) || ($r->hasQ('page') && $r->qInt('page') < 2)) {
            $page = $r->qInt('page', 1);
            return $this->redirect('/forum/' . $forum['id'] . ($page > 1 ? '?page=' . $page : ''), 301);
        }
        $page = max(1, $r->qInt('page', 1));
        $db = $this->app->db();
        $where = 't.forum_id = ? AND t.visible = 1 AND ' . $this->forums()->unexpiredSql();
        $total = (int) $db->value("SELECT COUNT(*) FROM topics t WHERE $where", [$forum['id']]);
        $pages = max(1, (int) ceil($total / self::TOPICS_PER_PAGE));
        if ($page > $pages) {
            $this->notFound();
        }
        $topics = $db->all("SELECT * FROM topics t WHERE $where ORDER BY sticky DESC, last_post_time DESC, id DESC LIMIT "
            . self::TOPICS_PER_PAGE . ' OFFSET ' . (($page - 1) * self::TOPICS_PER_PAGE), [$forum['id']]);
        if (!$this->app->session->loggedIn() && $forum['access'] === 'public' && !$r->hasQ('msg')) {
            $this->cacheable($r, 300);
        }
        return $this->render($r, 'forum/forum.html.twig', [
            'forum' => $forum, 'topics' => $topics, 'page' => $page, 'pages' => $pages, 'total' => $total,
            'can_post' => $this->forums()->canPost($forum, $this->app->session),
            'canonical' => '/forum/' . $forum['id'] . ($page > 1 ? '?page=' . $page : ''),
            'noindex' => $forum['access'] !== 'public' || (int) $forum['in_nav'] === 0,
        ]);
    }

    public function topic(Request $r, array $p): Response
    {
        $db = $this->app->db();
        $topic = $db->one('SELECT * FROM topics WHERE id = ?', [(int) $p['id']]);
        if ($topic === null || ((int) $topic['visible'] !== 1 && !$this->app->session->isStaff())) {
            $this->notFound();
        }
        $forum = $this->loadForum($r, (int) $topic['forum_id']);
        $this->forums()->requireNotExpired($topic, $this->app->session);
        $expired = $this->forums()->isExpired($topic);
        if (array_diff(array_keys($r->query), ['page', 'msg']) || ($r->hasQ('page') && $r->qInt('page') < 2)) {
            $page = $r->qInt('page', 1);
            return $this->redirect('/topic/' . $topic['id'] . ($page > 1 ? '?page=' . $page : ''), 301);
        }
        $page = max(1, $r->qInt('page', 1));
        $visible = $this->app->session->isStaff() ? '' : ' AND visible = 1';
        $total = (int) $db->value("SELECT COUNT(*) FROM posts WHERE topic_id = ?$visible", [$topic['id']]);
        $pages = max(1, (int) ceil($total / self::POSTS_PER_PAGE));
        if ($page > $pages) {
            $this->notFound();
        }
        $posts = $db->all("SELECT p.*, u.signature_html, u.post_count AS author_posts, u.registered AS author_registered
            FROM posts p LEFT JOIN users u ON u.id = p.author_id
            WHERE p.topic_id = ?$visible ORDER BY p.created, p.id LIMIT " . self::POSTS_PER_PAGE . ' OFFSET ' . (($page - 1) * self::POSTS_PER_PAGE), [$topic['id']]);
        $atts = $this->forums()->attachmentsFor(array_map('intval', array_column($posts, 'id')));
        $s = $this->app->session;
        $renderer = $this->app->renderer();
        foreach ($posts as &$post) {
            $html = (string) $post['body_html'];
            $sig = (string) ($post['signature_html'] ?? '');
            if (!$s->loggedIn()) {
                $html = BbcodeRenderer::hideEmails($html);
                $sig = BbcodeRenderer::hideEmails($sig);
            }
            $post['html'] = $html;
            $post['sig'] = $sig;
            $list = $atts[(int) $post['id']] ?? [];
            $placed = [];
            if ($list && preg_match_all('#/download/file\.php\?id=(\d+)#', $html, $m)) {
                $placed = array_map('intval', $m[1]);
            }
            $post['extra_attachments'] = $list ? $renderer->renderUnplacedAttachments($list, $placed) : '';
            $post['can_edit'] = ($s->isStaff() || (int) $forum['readonly'] === 0)
                && $this->forums()->canEdit($post, $topic, $s);
            $post['can_delete'] = $s->isStaff() || ((int) $forum['readonly'] === 0 && (int) $topic['locked'] === 0
                && (int) $post['author_id'] === $s->id() && (int) $topic['last_post_id'] === (int) $post['id']);
        }
        unset($post);
        $watching = false;
        if ($s->loggedIn()) {
            $w = $db->one('SELECT notified FROM topic_watch WHERE topic_id = ? AND user_id = ?', [$topic['id'], $s->id()]);
            $watching = $w !== null;
            if ($w && (int) $w['notified'] === 1) {
                $db->run('UPDATE topic_watch SET notified = 0 WHERE topic_id = ? AND user_id = ?', [$topic['id'], $s->id()]);
            }
        } elseif ($forum['access'] === 'public' && !$r->hasQ('msg')) {
            $this->cacheable($r, 300);
        }
        $paper = $topic['paper_id'] ? $db->one('SELECT * FROM papers WHERE id = ?', [$topic['paper_id']]) : null;
        return $this->render($r, 'forum/topic.html.twig', [
            'forum' => $forum, 'topic' => $topic, 'posts' => $posts, 'page' => $page, 'pages' => $pages,
            'expired' => $expired, 'manages' => $this->forums()->managesTopic($topic, $s),
            'can_reply' => !$expired && $this->forums()->canPost($forum, $s) && ((int) $topic['locked'] === 0 || $s->isStaff()),
            'watching' => $watching, 'paper' => $paper, 'mathjax' => true,
            'canonical' => '/topic/' . $topic['id'] . ($page > 1 ? '?page=' . $page : ''),
            'noindex' => $forum['access'] !== 'public' || (int) $forum['in_nav'] === 0 || (int) $topic['visible'] !== 1,
            'description' => ForumService::publicExcerpt((string) ($posts[0]['body_source'] ?? ''), 200),
        ]);
    }

    /** /post/{id} -> the topic page containing it, with #pID anchor. */
    public function post(Request $r, array $p): Response
    {
        // 302: deleting posts shifts page numbers, so the target of a permalink can change.
        return $this->redirect($this->postUrl((int) $p['id']), 302);
    }

    public function postUrl(int $postId): string
    {
        $db = $this->app->db();
        $post = $db->one('SELECT p.id, p.topic_id, p.created, p.visible, t.visible AS topic_visible, t.author_id, t.show_until, f.access, f.readonly
            FROM posts p JOIN topics t ON t.id = p.topic_id JOIN forums f ON f.id = p.forum_id WHERE p.id = ?', [$postId]);
        $s = $this->app->session;
        if ($post === null || (!$s->isStaff() && ((int) $post['visible'] !== 1 || (int) $post['topic_visible'] !== 1))
            || !$this->forums()->canRead($post, $s)) {
            $this->notFound();
        }
        $this->forums()->requireNotExpired($post, $s);
        $vis = $s->isStaff() ? '' : ' AND visible = 1'; // staff see (and so count) soft-deleted posts too
        $before = (int) $db->value("SELECT COUNT(*) FROM posts WHERE topic_id = ?$vis AND (created < ? OR (created = ? AND id < ?))",
            [$post['topic_id'], $post['created'], $post['created'], $post['id']]);
        $page = intdiv($before, self::POSTS_PER_PAGE) + 1;
        return '/topic/' . $post['topic_id'] . ($page > 1 ? '?page=' . $page : '') . '#p' . $post['id'];
    }

    public function topicPageFromStart(int $topicId, int $start): string
    {
        $page = intdiv(max(0, $start), self::POSTS_PER_PAGE) + 1;
        return '/topic/' . $topicId . ($page > 1 ? '?page=' . $page : '');
    }

    public function toggleWatch(Request $r, array $p): Response
    {
        $user = $this->requireUser($r);
        $db = $this->app->db();
        $topic = $db->one('SELECT * FROM topics WHERE id = ?', [(int) $p['id']]);
        if ($topic === null) {
            $this->notFound();
        }
        $this->loadForum($r, (int) $topic['forum_id']);
        if ($r->p('watch') === '1') {
            $db->run('INSERT OR IGNORE INTO topic_watch (user_id, topic_id) VALUES (?, ?)', [$user['id'], $topic['id']]);
        } else {
            $db->run('DELETE FROM topic_watch WHERE user_id = ? AND topic_id = ?', [$user['id'], $topic['id']]);
        }
        return $this->redirect('/topic/' . $topic['id']);
    }

    public function toggleLock(Request $r, array $p): Response
    {
        $this->requireStaff($r);
        $db = $this->app->db();
        $db->run('UPDATE topics SET locked = 1 - locked WHERE id = ?', [(int) $p['id']]);
        $this->app->pageCache()->clear();
        return $this->redirect('/topic/' . (int) $p['id']);
    }

    public function toggleSticky(Request $r, array $p): Response
    {
        $this->requireStaff($r);
        $this->app->db()->run('UPDATE topics SET sticky = CASE WHEN sticky > 0 THEN 0 ELSE 1 END WHERE id = ?', [(int) $p['id']]);
        $this->app->pageCache()->clear();
        return $this->redirect('/topic/' . (int) $p['id']);
    }
}
