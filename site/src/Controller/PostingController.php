<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Arxiv\ArxivRepository;
use Cosmo\Forum\ForumService;
use Cosmo\Http\HttpException;
use Cosmo\Http\Request;
use Cosmo\Http\Response;
use Cosmo\Media\ImageResizer;

/** New topic, reply, edit, delete, preview and attachment upload. */
final class PostingController extends Controller
{
    public const MAX_BODY = 60000;
    public const MAX_SUBJECT = 200;
    public const MAX_ATTACHMENTS = 5;
    public const ALLOWED_MIME = [
        'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'application/zip' => 'zip', 'application/gzip' => 'gz',
        'application/x-gzip' => 'gz', 'application/x-tar' => 'tar',
    ];

    private function forums(): ForumService
    {
        return new ForumService($this->app);
    }

    private function forumCtl(): ForumController
    {
        return new ForumController($this->app);
    }

    public function newTopic(Request $r, array $p): Response
    {
        $user = $this->requireUser($r);
        $forum = $this->forumCtl()->loadForum($r, (int) $p['id']);
        if (!$this->forums()->canPost($forum, $this->app->session)) {
            throw new HttpException(403, 'New topics cannot be started in this forum.');
        }
        $subject = '';
        $body = '';
        if ($r->isPost()) {
            $subject = $this->subject($r);
            $body = $this->body($r);
            $attachments = array_map('intval', $r->pArray('attachments'));
            $showUntil = $this->showUntil($r, $forum) ?? '';
            $errors = [...$this->validate($subject, $body, true, $attachments), ...$this->validateShowUntil($showUntil, $forum)];
            if (!$errors && $r->p('preview') === '' ) {
                $this->throttle('post', 'u' . $user['id']);
                $tag = (int) $forum['id'] === PaperController::PAPER_FORUM ? self::paperTagFromSubject($subject) : '';
                $paperId = $tag !== '' ? $this->forums()->paperIdFor($tag) : null;
                [, $postId] = $this->forums()->createTopic($forum, $user, $subject, $body, $attachments, $paperId, $this->app->ip, $showUntil);
                return $this->redirect('/post/' . $postId);
            }
            return $this->form($r, $forum, null, null, $subject, $body, $errors, $attachments, $showUntil);
        }
        return $this->form($r, $forum, null, null, $subject, $body, [], []);
    }

    public function reply(Request $r, array $p): Response
    {
        $user = $this->requireUser($r);
        $db = $this->app->db();
        $topic = $db->one('SELECT * FROM topics WHERE id = ? AND visible = 1', [(int) $p['id']]);
        if ($topic === null) {
            $this->notFound();
        }
        $forum = $this->forumCtl()->loadForum($r, (int) $topic['forum_id']);
        if (!$this->forums()->canPost($forum, $this->app->session) || ((int) $topic['locked'] === 1 && !$this->app->session->isStaff())) {
            throw new HttpException(403, 'This topic is locked or you cannot reply here.');
        }
        $this->forums()->requireNotExpired($topic, $this->app->session);
        if ($this->forums()->isExpired($topic)) {
            throw new HttpException(403, 'This topic has expired. Edit its first post to change the "Show until" date before replying.');
        }
        $body = '';
        if ($r->isGetLike() && $r->hasQ('quote')) {
            $q = $db->one('SELECT author_name, body_source, topic_id FROM posts WHERE id = ? AND visible = 1', [$r->qInt('quote')]);
            if ($q && (int) $q['topic_id'] === (int) $topic['id']) {
                $body = '[quote="' . str_replace(['"', ']'], '', (string) $q['author_name']) . '"]' . $q['body_source'] . "[/quote]\n";
            }
        }
        if ($r->isPost()) {
            $body = $this->body($r);
            $subject = $this->subject($r);
            $attachments = array_map('intval', $r->pArray('attachments'));
            $errors = $this->validate($subject, $body, false, $attachments);
            if (!$errors && $r->p('preview') === '') {
                $this->throttle('post', 'u' . $user['id']);
                $postId = $this->forums()->reply($forum, $topic, $user, $subject !== '' ? $subject : 'Re: ' . $topic['title'], $body,
                    $attachments, $this->app->ip, $r->p('watch') !== '');
                return $this->redirect('/post/' . $postId);
            }
            return $this->form($r, $forum, $topic, null, $subject, $body, $errors, $attachments);
        }
        return $this->form($r, $forum, $topic, null, '', $body, [], []);
    }

    public function edit(Request $r, array $p): Response
    {
        $user = $this->requireUser($r);
        $db = $this->app->db();
        $post = $db->one('SELECT * FROM posts WHERE id = ?', [(int) $p['id']]);
        if ($post === null) {
            $this->notFound();
        }
        $topic = $db->one('SELECT * FROM topics WHERE id = ?', [$post['topic_id']]);
        $forum = $this->forumCtl()->loadForum($r, (int) $post['forum_id']);
        if (!$topic || ((int) $forum['readonly'] === 1 && !$this->app->session->isStaff())
            || !$this->forums()->canEdit($post, $topic, $this->app->session)) {
            throw new HttpException(403, 'You cannot edit this post.');
        }
        $this->forums()->requireNotExpired($topic, $this->app->session);
        $isFirst = (int) $topic['first_post_id'] === (int) $post['id'];
        if ($r->isPost()) {
            $subject = $this->subject($r);
            $body = $this->body($r);
            $attachments = array_map('intval', $r->pArray('attachments'));
            $existing = (int) $db->value('SELECT COUNT(*) FROM attachments WHERE post_id = ?', [$post['id']]);
            $showUntil = $isFirst ? $this->showUntil($r, $forum) : null; // null: not on the form, leave unchanged
            $errors = [...$this->validate($subject, $body, $isFirst, $attachments, max(self::MAX_ATTACHMENTS, $existing)),
                ...($showUntil === null ? [] : $this->validateShowUntil($showUntil, $forum, (string) $topic['show_until']))];
            if (!$errors && $r->p('preview') === '') {
                $this->forums()->edit($post, $subject !== '' ? $subject : (string) $post['subject'], $body, $attachments, (int) $user['id'], $showUntil);
                return $this->redirect('/post/' . $post['id']);
            }
            return $this->form($r, $forum, $topic, $post, $subject, $body, $errors, $attachments, $showUntil ?? '');
        }
        return $this->form($r, $forum, $topic, $post, (string) $post['subject'], (string) $post['body_source'], [], [], (string) $topic['show_until']);
    }

    public function delete(Request $r, array $p): Response
    {
        $this->requireUser($r);
        $db = $this->app->db();
        $post = $db->one('SELECT * FROM posts WHERE id = ? AND visible = 1', [(int) $p['id']]);
        if ($post === null) {
            $this->notFound();
        }
        $forum = $this->forumCtl()->loadForum($r, (int) $post['forum_id']);
        $topic = $db->one('SELECT * FROM topics WHERE id = ?', [$post['topic_id']]);
        $s = $this->app->session;
        $this->forums()->requireNotExpired($topic, $s);
        // Authors may delete their own post only while it is the last one in the topic; staff always.
        $own = (int) $forum['readonly'] === 0 && (int) $topic['locked'] === 0 && (int) $post['author_id'] === $s->id()
            && (int) $topic['last_post_id'] === (int) $post['id'];
        if (!$s->isStaff() && !$own) {
            throw new HttpException(403, 'You cannot delete this post.');
        }
        $this->forums()->delete($post);
        if ((int) $topic['first_post_id'] === (int) $post['id']) {
            return $this->redirect('/forum/' . $post['forum_id'] . '?msg=deleted');
        }
        return $this->redirect('/topic/' . $post['topic_id'] . '?msg=deleted');
    }

    /** POST /preview: render BBCode with the post renderer (used by the live preview). */
    public function preview(Request $r): Response
    {
        $this->requireUser($r);
        $this->throttle('preview', 'u' . $this->app->session->id());
        $body = mb_substr($r->p('body'), 0, self::MAX_BODY);
        $ids = array_map('intval', $r->pArray('attachments'));
        // When editing, attachments already on the post (possibly another user's) belong in the preview too.
        $postId = $r->pInt('post_id');
        if ($postId > 0) {
            $pp = $this->app->db()->one('SELECT * FROM posts WHERE id = ?', [$postId]);
            $pt = $pp ? $this->app->db()->one('SELECT * FROM topics WHERE id = ?', [$pp['topic_id']]) : null;
            if (!$pp || !$pt || !$this->forums()->canEdit($pp, $pt, $this->app->session)) {
                $postId = 0;
            }
        }
        $atts = [];
        if ($ids) {
            foreach ($this->app->db()->all('SELECT * FROM attachments WHERE id IN (' . implode(',', $ids) . ') AND (poster_id = ? OR (post_id = ? AND post_id > 0)) ORDER BY id DESC', [$this->app->session->id(), $postId]) as $a) {
                $atts[] = ['id' => (int) $a['id'], 'filename' => $a['real_filename'], 'mimetype' => $a['mimetype'], 'filesize' => (int) $a['filesize'], 'comment' => $a['comment']];
            }
        }
        return Response::html($this->app->renderer()->render($body, $atts));
    }

    /** POST /attachments: upload one file; returns JSON with the id and BBCode to insert. */
    public function upload(Request $r): Response
    {
        $user = $this->requireUser($r);
        $this->throttle('upload', 'u' . $user['id']);
        $f = $r->files['file'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($f['tmp_name'] ?? null)) {
            return Response::json(['ok' => false, 'error' => 'Upload failed.'], 400);
        }
        $max = (int) ($this->app->config['max_upload'] ?? 4 * 1024 * 1024);
        $size = (int) filesize($f['tmp_name']);
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        if (!isset(self::ALLOWED_MIME[$mime])) {
            return Response::json(['ok' => false, 'error' => 'File type not allowed (' . $mime . '). Allowed: images, PDF, text, zip/tar/gz.'], 400);
        }
        $isImage = str_starts_with($mime, 'image/');
        // Images may be bigger on upload: they are scaled down below. Everything else is stored as is.
        $limit = $isImage ? (int) ($this->app->config['max_image_upload'] ?? 16 * 1024 * 1024) : $max;
        if ($size <= 0 || $size > $limit) {
            return Response::json(['ok' => false, 'error' => 'File too large (max ' . round($limit / 1048576, 1) . ' MB).'], 400);
        }
        $name = preg_replace('/[^\w.\- ]+/u', '_', basename((string) ($f['name'] ?? 'file'))) ?: 'file';
        $name = mb_substr($name, 0, 120);
        if ($isImage) {
            try {
                $img = (new ImageResizer(ImageResizer::MAX_EDGE, $max))->process($f['tmp_name'], $mime);
            } catch (\RuntimeException $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
            }
            if ($img['mime'] !== $mime) {
                $name = preg_replace('/\.[^.]*$/', '', $name) . '.' . $img['ext'];
                $mime = $img['mime'];
            }
            clearstatcache(true, $f['tmp_name']);
            $size = (int) filesize($f['tmp_name']);
        }
        $physical = 'u' . $user['id'] . '_' . bin2hex(random_bytes(16));
        $dir = (string) $this->app->config['files_dir'];
        $dest = $dir . '/' . $physical;
        $moved = is_uploaded_file($f['tmp_name']) ? move_uploaded_file($f['tmp_name'], $dest) : (!empty($this->app->config['testing']) && copy($f['tmp_name'], $dest));
        if (!$moved) {
            return Response::json(['ok' => false, 'error' => 'Could not store the file.'], 500);
        }
        $db = $this->app->db();
        $db->run('INSERT INTO attachments (post_id, poster_id, physical_filename, real_filename, mimetype, filesize, filetime) VALUES (0,?,?,?,?,?,?)',
            [$user['id'], $physical, $name, $mime, $size, $this->app->clock->now()]);
        $id = $db->lastId();
        return Response::json(['ok' => true, 'id' => $id, 'filename' => $name, 'mimetype' => $mime, 'is_image' => str_starts_with($mime, 'image/')]);
    }

    // ------------------------------------------------------------------ helpers

    private function form(Request $r, array $forum, ?array $topic, ?array $post, string $subject, string $body, array $errors, array $attachmentIds, string $showUntil = ''): Response
    {
        $db = $this->app->db();
        $atts = [];
        $ids = $attachmentIds;
        if ($post && !$r->isPost()) {
            // Only on first load: a re-shown form (preview/errors) must keep whatever the user removed.
            $ids = array_merge($ids, array_map('intval', $db->column('SELECT id FROM attachments WHERE post_id = ?', [$post['id']])));
        }
        if ($ids) {
            $atts = $db->all('SELECT id, real_filename, mimetype, filesize, post_id FROM attachments WHERE id IN (' . implode(',', array_map('intval', $ids))
                . ') AND (poster_id = ? OR post_id = ?) ORDER BY id DESC', [$this->app->session->id(), $post['id'] ?? -1]);
        }
        $preview = '';
        if ($r->isPost() && $r->p('preview') !== '') {
            $list = array_map(static fn ($a) => ['id' => (int) $a['id'], 'filename' => $a['real_filename'], 'mimetype' => $a['mimetype'], 'filesize' => (int) $a['filesize'], 'comment' => ''], $atts);
            $preview = $this->app->renderer()->render($body, $list);
        }
        $mode = $post ? 'edit' : ($topic ? 'reply' : 'new');
        $action = match ($mode) {
            'edit' => '/post/' . $post['id'] . '/edit',
            'reply' => '/topic/' . $topic['id'] . '/reply',
            default => '/forum/' . $forum['id'] . '/new',
        };
        $recent = $mode === 'reply' ? $db->all('SELECT author_name, created, body_html FROM posts WHERE topic_id = ? AND visible = 1 ORDER BY created DESC, id DESC LIMIT 5', [$topic['id']]) : [];
        $isFirst = $mode === 'new' || ($post && $topic && (int) $topic['first_post_id'] === (int) $post['id']);
        return $this->render($r, 'forum/post_form.html.twig', [
            'forum' => $forum, 'topic' => $topic, 'post' => $post, 'mode' => $mode, 'action' => $action,
            'subject' => $subject, 'body' => $body, 'errors' => $errors, 'attachments' => $atts, 'preview' => $preview,
            'max_attachments' => max(self::MAX_ATTACHMENTS, count($atts)),
            'is_first' => $isFirst,
            'has_show_until' => $isFirst && in_array((int) $forum['id'], ForumService::SHOW_UNTIL_FORUMS, true),
            'show_until' => $showUntil,
            'show_until_required' => in_array((int) $forum['id'], ForumService::SHOW_UNTIL_REQUIRED, true),
            // Browsers refuse to submit a date below "min", so allow for an already expired topic.
            'show_until_min' => min($this->forums()->today(), $topic && $topic['show_until'] !== '' ? (string) $topic['show_until'] : '9999'),
            'recent' => $recent, 'noindex' => true, 'mathjax' => true,
        ], $errors ? 400 : 200);
    }

    /** Submitted "Show until" date ('' = none), or null if this forum has no such field or it was not sent. */
    private function showUntil(Request $r, array $forum): ?string
    {
        return in_array((int) $forum['id'], ForumService::SHOW_UNTIL_FORUMS, true) && isset($r->post['show_until'])
            ? trim($r->p('show_until')) : null;
    }

    /** @return list<string> errors; the topic's current date is accepted even if it has passed */
    private function validateShowUntil(string $date, array $forum, string $current = ''): array
    {
        if ($date === '' && in_array((int) $forum['id'], ForumService::SHOW_UNTIL_REQUIRED, true)) {
            return ['Please enter a "Show until" date, for example the application deadline.'];
        }
        if ($date === '' || $date === $current) {
            return [];
        }
        if (!ArxivController::validDate($date)) {
            return ['Please enter the "Show until" date as YYYY-MM-DD, or leave it empty.'];
        }
        return $date < $this->forums()->today() ? ['The "Show until" date is in the past.'] : [];
    }

    private function subject(Request $r): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $r->p('subject')) ?? ''), 0, self::MAX_SUBJECT);
    }

    private function body(Request $r): string
    {
        return rtrim(str_replace("\r\n", "\n", $r->p('body')));
    }

    private function validate(string $subject, string $body, bool $needSubject, array $attachments = [], int $maxAttachments = self::MAX_ATTACHMENTS): array
    {
        $e = [];
        if (count(array_unique($attachments)) > $maxAttachments) {
            $e[] = 'At most ' . $maxAttachments . ' attachments per post: please remove some.';
        }
        if ($needSubject && mb_strlen($subject) < 3) {
            $e[] = 'Please enter a subject.';
        }
        if (trim($body) === '') {
            $e[] = 'Please enter a message.';
        } elseif (mb_strlen($body) > self::MAX_BODY) {
            $e[] = 'Your message is too long.';
        }
        return $e;
    }

    /** "[1234.56789] Title" or "[astro-ph/0301001v2] ..." -> tag without version (legacy get_arxiv_tag_from_post_subject). */
    public static function paperTagFromSubject(string $subject): string
    {
        return preg_match('#^\[([^\]\s]{6,40})\]#', $subject, $m) ? ArxivRepository::normaliseTag($m[1]) : '';
    }
}
