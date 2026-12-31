<?php
declare(strict_types=1);

namespace Cosmo\Forum;

use Cosmo\App;
use Cosmo\Arxiv\KeywordMatcher;
use Cosmo\Auth\Session;
use Cosmo\Db\Database;
use Cosmo\Http\HttpException;

/**
 * Forum domain operations: access checks, creating/editing posts, counters, search index,
 * reply notifications.
 */
final class ForumService
{
    public function __construct(private App $app) {}

    private function db(): Database
    {
        return $this->app->db();
    }

    public function canRead(array $forum, Session $s): bool
    {
        return match ($forum['access']) {
            'public' => true,
            'registered' => $s->loggedIn(),
            'staff' => $s->isStaff(),
            default => false,
        };
    }

    public function canPost(array $forum, Session $s): bool
    {
        return $s->loggedIn() && $this->canRead($forum, $s) && ((int) $forum['readonly'] === 0 || $s->isStaff());
    }

    public function canEdit(array $post, array $topic, Session $s): bool
    {
        if ($s->isStaff()) {
            return true;
        }
        return $s->loggedIn() && (int) $post['author_id'] === $s->id() && (int) $topic['locked'] === 0
            && (int) $post['visible'] === 1 && (int) $topic['visible'] === 1;
    }

    /** Forums whose topics can have a "Show until" date (jobs, conferences and meetings). */
    public const SHOW_UNTIL_FORUMS = [8, 9];
    /** ...and those where the date is compulsory (jobs). */
    public const SHOW_UNTIL_REQUIRED = [8];

    /** Today's date (UTC), as compared with topics.show_until. */
    public function today(): string
    {
        return gmdate('Y-m-d', $this->app->clock->now());
    }

    /** SQL condition for topics (by default alias t) that have not passed their "Show until" date. */
    public function unexpiredSql(string $alias = 't'): string
    {
        return "($alias.show_until = '' OR $alias.show_until >= '" . $this->today() . "')";
    }

    public function isExpired(array $topic): bool
    {
        return (string) $topic['show_until'] !== '' && (string) $topic['show_until'] < $this->today();
    }

    /** Expired topics are gone for everyone except staff and the topic's author (who can change the date). */
    public function requireNotExpired(array $topic, Session $s): void
    {
        if ($this->isExpired($topic) && !$this->managesTopic($topic, $s)) {
            throw new HttpException(410, 'This topic has expired and is no longer shown.');
        }
    }

    public function managesTopic(array $topic, Session $s): bool
    {
        return $s->isStaff() || ($s->loggedIn() && (int) $topic['author_id'] === $s->id());
    }

    private const TO_EXPIRE = "forum_id = ? AND created < ? AND visible = 1 AND sticky = 0 AND show_until = ''";

    /** Topics expireTopics() would change, newest first. @return list<array<string,mixed>> */
    public function topicsToExpire(int $forumId, string $before): array
    {
        return $this->db()->all('SELECT id, title, created FROM topics WHERE ' . self::TO_EXPIRE . ' ORDER BY created DESC, id DESC',
            [$forumId, (int) strtotime($before . ' UTC')]);
    }

    /** Set "Show until" to the day before $before on all undated topics started before it (bin/expire_topics.php). */
    public function expireTopics(int $forumId, string $before): int
    {
        $ts = (int) strtotime($before . ' UTC');
        $n = $this->db()->run('UPDATE topics SET show_until = ? WHERE ' . self::TO_EXPIRE, [gmdate('Y-m-d', $ts - 86400), $forumId, $ts])->rowCount();
        $this->afterChange();
        return $n;
    }

    /** SQL fragment restricting forums to those readable by $s (alias f). */
    public function readableForumsSql(Session $s): string
    {
        if ($s->isStaff()) {
            return '1';
        }
        return $s->loggedIn() ? "f.access IN ('public','registered')" : "f.access = 'public'";
    }

    /** @return list<int> */
    public function readableForumIds(Session $s): array
    {
        return array_map('intval', $this->db()->column('SELECT id FROM forums f WHERE ' . $this->readableForumsSql($s)));
    }

    /**
     * Attachments for posts, keyed by post id, ordered as phpBB numbers them for [attachment=N].
     * @param list<int> $postIds
     * @return array<int,list<array<string,mixed>>>
     */
    public function attachmentsFor(array $postIds): array
    {
        if (!$postIds) {
            return [];
        }
        $out = [];
        foreach ($this->db()->all('SELECT * FROM attachments WHERE post_id IN (' . Database::placeholders(count($postIds)) . ') ORDER BY id DESC', $postIds) as $a) {
            $out[(int) $a['post_id']][] = [
                'id' => (int) $a['id'], 'filename' => (string) $a['real_filename'], 'mimetype' => (string) $a['mimetype'],
                'filesize' => (int) $a['filesize'], 'comment' => (string) $a['comment'],
            ];
        }
        return $out;
    }

    public function renderPost(string $source, int $postId): string
    {
        $att = $this->attachmentsFor([$postId])[$postId] ?? [];
        return $this->app->renderer()->render($source, $att);
    }

    /**
     * Create a topic with its first post. Returns [topicId, postId].
     * @param list<int> $attachmentIds orphan attachments uploaded by the author
     */
    public function createTopic(array $forum, array $user, string $subject, string $body, array $attachmentIds, ?int $paperId, string $ip, string $showUntil = ''): array
    {
        $db = $this->db();
        $now = $this->app->clock->now();
        $ids = $db->tx(function () use ($db, $forum, $user, $subject, $body, $attachmentIds, $paperId, $ip, $showUntil, $now) {
            $db->run('INSERT INTO topics (forum_id, title, author_id, author_name, created, last_post_time, last_poster_id, last_poster_name, paper_id, show_until)
                      VALUES (?,?,?,?,?,?,?,?,?,?)',
                [$forum['id'], $subject, $user['id'], $user['username'], $now, $now, $user['id'], $user['username'], $paperId, $showUntil]);
            $topicId = $db->lastId();
            $postId = $this->insertPost($topicId, (int) $forum['id'], $user, $subject, $body, $attachmentIds, $ip, $now);
            $db->run('UPDATE topics SET first_post_id = ?, last_post_id = ? WHERE id = ?', [$postId, $postId, $topicId]);
            $db->run('UPDATE forums SET topic_count = topic_count + 1, post_count = post_count + 1, last_post_id = ? WHERE id = ?', [$postId, $forum['id']]);
            $db->run('INSERT OR IGNORE INTO topic_watch (user_id, topic_id) VALUES (?, ?)', [$user['id'], $topicId]);
            return [$topicId, $postId];
        });
        $this->afterChange();
        $this->notify($forum, $ids[0], $ids[1], $user, true, $subject, $body);
        return $ids;
    }

    public function reply(array $forum, array $topic, array $user, string $subject, string $body, array $attachmentIds, string $ip, bool $watch): int
    {
        $db = $this->db();
        $now = $this->app->clock->now();
        $postId = $db->tx(function () use ($db, $forum, $topic, $user, $subject, $body, $attachmentIds, $ip, $now, $watch) {
            $postId = $this->insertPost((int) $topic['id'], (int) $forum['id'], $user, $subject, $body, $attachmentIds, $ip, $now);
            $db->run('UPDATE topics SET last_post_id = ?, last_post_time = ?, last_poster_id = ?, last_poster_name = ?, reply_count = reply_count + 1 WHERE id = ?',
                [$postId, $now, $user['id'], $user['username'], $topic['id']]);
            $db->run('UPDATE forums SET post_count = post_count + 1, last_post_id = ? WHERE id = ?', [$postId, $forum['id']]);
            if ($watch) {
                $db->run('INSERT OR IGNORE INTO topic_watch (user_id, topic_id) VALUES (?, ?)', [$user['id'], $topic['id']]);
            }
            return $postId;
        });
        $this->afterChange();
        $this->notify($forum, (int) $topic['id'], $postId, $user, false, (string) $topic['title'], $body);
        return $postId;
    }

    private function insertPost(int $topicId, int $forumId, array $user, string $subject, string $body, array $attachmentIds, string $ip, int $now): int
    {
        $db = $this->db();
        $db->run('INSERT INTO posts (topic_id, forum_id, author_id, author_name, created, subject, body_source, body_html, ip) VALUES (?,?,?,?,?,?,?,?,?)',
            [$topicId, $forumId, $user['id'], $user['username'], $now, $subject, $body, '', $ip]);
        $postId = $db->lastId();
        $this->claimAttachments($postId, $topicId, (int) $user['id'], $attachmentIds);
        $db->run('UPDATE posts SET body_html = ? WHERE id = ?', [$this->renderPost($body, $postId), $postId]);
        $db->run('UPDATE users SET post_count = post_count + 1 WHERE id = ?', [$user['id']]);
        $this->index($postId, $subject, $body);
        return $postId;
    }

    /** @param ?string $showUntil new "Show until" date of the topic ('' = none); null leaves it unchanged */
    public function edit(array $post, string $subject, string $body, array $attachmentIds, int $editorId, ?string $showUntil = null): void
    {
        $db = $this->db();
        $db->tx(function () use ($db, $post, $subject, $body, $attachmentIds, $editorId, $showUntil) {
            $this->claimAttachments((int) $post['id'], (int) $post['topic_id'], $editorId, $attachmentIds);
            // Attachments removed in the editor become orphans (deleted by daily_cron after 2 days).
            $keep = array_values(array_unique(array_map('intval', $attachmentIds))) ?: [0];
            $db->run('UPDATE attachments SET post_id = 0, topic_id = 0, filetime = ? WHERE post_id = ? AND id NOT IN (' . Database::placeholders(count($keep)) . ')',
                [$this->app->clock->now(), $post['id'], ...$keep]);
            $db->run('UPDATE posts SET subject = ?, body_source = ?, body_html = ?, edited = ?, edit_count = edit_count + 1, edit_user_id = ? WHERE id = ?',
                [$subject, $body, $this->renderPost($body, (int) $post['id']), $this->app->clock->now(), $editorId, $post['id']]);
            $topic = $db->one('SELECT * FROM topics WHERE id = ?', [$post['topic_id']]);
            if ($topic && (int) $topic['first_post_id'] === (int) $post['id'] && $subject !== '') {
                $db->run('UPDATE topics SET title = ? WHERE id = ?', [$subject, $topic['id']]);
            }
            if ($topic && $showUntil !== null && (int) $topic['first_post_id'] === (int) $post['id']) {
                $db->run('UPDATE topics SET show_until = ? WHERE id = ?', [$showUntil, $topic['id']]);
            }
            $this->index((int) $post['id'], $subject, $body);
        });
        $this->afterChange();
    }

    /** Soft-delete a post (visible = 0). Deleting the first post hides the whole topic. */
    public function delete(array $post): void
    {
        $db = $this->db();
        $db->tx(function () use ($db, $post) {
            $topic = $db->one('SELECT * FROM topics WHERE id = ?', [$post['topic_id']]);
            $db->run('UPDATE posts SET visible = 0 WHERE id = ?', [$post['id']]);
            $db->run('DELETE FROM posts_fts WHERE rowid = ?', [$post['id']]);
            if ($topic && (int) $topic['first_post_id'] === (int) $post['id']) {
                // Deleting the first post removes the whole topic: hide every post in it.
                $db->run('UPDATE topics SET visible = 0 WHERE id = ?', [$topic['id']]);
                $db->run('UPDATE posts SET visible = 0 WHERE topic_id = ?', [$topic['id']]);
                $db->run('DELETE FROM posts_fts WHERE rowid IN (SELECT id FROM posts WHERE topic_id = ?)', [$topic['id']]);
            }
            $this->recountTopic((int) $post['topic_id']);
            $this->recountForum((int) $post['forum_id']);
        });
        $this->afterChange();
    }

    public function recountTopic(int $topicId): void
    {
        $db = $this->db();
        $last = $db->one('SELECT id, created, author_id, author_name FROM posts WHERE topic_id = ? AND visible = 1 ORDER BY created DESC, id DESC LIMIT 1', [$topicId]);
        $n = (int) $db->value('SELECT COUNT(*) FROM posts WHERE topic_id = ? AND visible = 1', [$topicId]);
        if ($last) {
            $db->run('UPDATE topics SET reply_count = ?, last_post_id = ?, last_post_time = ?, last_poster_id = ?, last_poster_name = ? WHERE id = ?',
                [max(0, $n - 1), $last['id'], $last['created'], $last['author_id'], $last['author_name'], $topicId]);
        }
    }

    public function recountForum(int $forumId): void
    {
        $this->db()->run('UPDATE forums SET
            topic_count = (SELECT COUNT(*) FROM topics WHERE forum_id = forums.id AND visible = 1),
            post_count = (SELECT COUNT(*) FROM posts p JOIN topics t ON t.id = p.topic_id WHERE p.forum_id = forums.id AND p.visible = 1 AND t.visible = 1),
            last_post_id = COALESCE((SELECT MAX(p.id) FROM posts p JOIN topics t ON t.id = p.topic_id WHERE p.forum_id = forums.id AND p.visible = 1 AND t.visible = 1), 0)
            WHERE id = ?', [$forumId]);
    }

    /** @param list<int> $ids */
    private function claimAttachments(int $postId, int $topicId, int $userId, array $ids): void
    {
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $this->db()->run('UPDATE attachments SET post_id = ?, topic_id = ? WHERE id = ? AND poster_id = ? AND post_id = 0', [$postId, $topicId, $id, $userId]);
        }
    }

    /** Full-text index entry: subject + body with BBCode tags stripped. */
    public function index(int $postId, string $subject, string $body): void
    {
        $this->db()->run('DELETE FROM posts_fts WHERE rowid = ?', [$postId]);
        $this->db()->run('INSERT INTO posts_fts (rowid, subject, body) VALUES (?, ?, ?)', [$postId, $subject, self::plainText($body)]);
    }

    public static function plainText(string $bbcode): string
    {
        $t = (string) preg_replace('#\[/?[a-z*][a-z0-9]*(=[^\]]*)?\]#i', ' ', $bbcode);
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    /** Plain-text excerpt safe for anonymous/public output (feed, meta description): email addresses removed. */
    public static function publicExcerpt(string $bbcode, int $len): string
    {
        $t = (string) preg_replace('/[^\s@\[\]<>"]+@[^\s@\[\]<>"]+\.\w+/u', '[email hidden]', self::plainText($bbcode));
        return mb_strimwidth($t, 0, $len, '…');
    }

    private function afterChange(): void
    {
        $this->app->pageCache()->clear();
    }

    /**
     * Email topic watchers about a reply (there are no per-forum new-topic emails). Like phpBB, each
     * watcher gets one email until they next view the topic (notified flag).
     */
    private function notify(array $forum, int $topicId, int $postId, array $author, bool $newTopic, string $title, string $body): void
    {
        $db = $this->db();
        $url = $this->app->baseUrl() . '/post/' . $postId;
        if ($newTopic) {
            return; // only topic watchers (reply notifications); no per-forum new-topic emails
        }
        $watchers = $db->all("SELECT u.id, u.username, u.email, u.role FROM topic_watch w JOIN users u ON u.id = w.user_id
                              WHERE w.topic_id = ? AND w.notified = 0 AND u.id <> ? AND u.status = 'active' AND u.email <> ''", [$topicId, $author['id']]);
        $subject = 'Reply to: ' . $title;
        $excerpt = mb_strimwidth(self::plainText($body), 0, 600, '…');
        foreach ($watchers as $w) {
            if ($forum['access'] === 'staff' && !in_array($w['role'], ['moderator', 'admin'], true)) {
                continue;
            }
            try {
                $this->app->mailer()->send((string) $w['email'], 'CosmoCoffee: ' . $subject,
                    "Hello {$w['username']},\n\n{$author['username']} wrote in \"$title\":\n\n$excerpt\n\nRead it here:\n$url\n\n"
                    . "You will not get further notifications for this topic until you visit it.\n"
                    . "To unsubscribe, use the \"Stop watching\" button on the topic page.\n\n-- CosmoCoffee\n", (string) $w['username']);
                $db->run('UPDATE topic_watch SET notified = 1 WHERE topic_id = ? AND user_id = ?', [$topicId, $w['id']]);
            } catch (\Throwable $e) {
                error_log('Notification mail failed: ' . $e->getMessage());
            }
        }
    }

    /** Upsert a papers row for a paper-discussion topic from arxiv.db; returns paper id or null. */
    public function paperIdFor(string $tag): ?int
    {
        $p = $this->app->arxiv()->paper($tag);
        $db = $this->db();
        $existing = $db->value('SELECT id FROM papers WHERE arxiv_tag = ?', [$tag]);
        if ($existing !== null) {
            return (int) $existing;
        }
        if ($p === null) {
            return null;
        }
        $db->run('INSERT INTO papers (arxiv_tag, title, authors, url, comments, abstract) VALUES (?,?,?,?,?,?)', [
            $tag, KeywordMatcher::clean((string) $p['title']), KeywordMatcher::clean((string) $p['authors']),
            'https://arxiv.org/abs/' . $tag, KeywordMatcher::clean((string) $p['comments']), KeywordMatcher::clean((string) $p['abstract']),
        ]);
        return $db->lastId();
    }
}
