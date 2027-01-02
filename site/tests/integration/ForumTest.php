<?php
declare(strict_types=1);

namespace Cosmo\Tests\integration;

use Cosmo\Tests\AppTestCase;

final class ForumTest extends AppTestCase
{
    private function newTopic(string $subject = 'CAMB question', string $body = "How do I set \$H_0\$?\n[code]export PATH=\$PATH:/opt/camb\n\$(CC) -o x[/code]"): array
    {
        $r = $this->post('/forum/11/new', ['subject' => $subject, 'body' => $body]);
        $this->assertSame(303, $r->status, substr(strip_tags($r->body), 0, 400));
        $postId = (int) substr((string) $r->header('Location'), 6);
        $topicId = (int) $this->db()->value('SELECT topic_id FROM posts WHERE id = ?', [$postId]);
        return [$topicId, $postId];
    }

    public function testNewTopicReplyAndNotifications(): void
    {
        $this->login('Test Argon');
        $this->assertStatus(200, $this->get('/forum/11/new'));
        [$topicId, $postId] = $this->newTopic();
        $page = $this->get("/topic/$topicId");
        $this->assertStatus(200, $page);
        $this->assertStringContainsString('<pre class="code"><code>export PATH=$PATH:/opt/camb', $page->body);
        $this->assertStringContainsString('How do I set $H_0$?', $page->body);
        $this->assertStringContainsString('class="post-body math-ok"', $page->body);
        // Author watches own topic automatically; reply from someone else emails them once.
        $this->jar = [];
        $this->login();
        $r = $this->post("/topic/$topicId/reply", ['body' => 'Use [b]ombh2[/b], see 2607.19471', 'watch' => '1']);
        $this->assertSame(303, $r->status);
        $mail = $this->mail->last();
        $this->assertSame('test.argon@example.ac.uk', $mail['to']);
        $this->assertStringContainsString('Reply to: CAMB question', $mail['subject']);
        $n = count($this->mail->sent);
        $this->post("/topic/$topicId/reply", ['body' => 'Second reply']);
        $this->assertCount($n, $this->mail->sent, 'no second email until the watcher visits');
        $this->jar = [];
        $this->login('Test Argon');
        $this->get("/topic/$topicId"); // visiting resets the flag
        $this->jar = [];
        $this->login();
        $this->post("/topic/$topicId/reply", ['body' => 'Third reply']);
        $this->assertCount($n + 1, $this->mail->sent);
        $topic = $this->db()->one('SELECT * FROM topics WHERE id = ?', [$topicId]);
        $this->assertSame(3, (int) $topic['reply_count']);
        $this->assertSame('Test User', $topic['last_poster_name']);
        $page = $this->get("/topic/$topicId");
        $this->assertStringContainsString('<a href="/discuss/2607.19471"', $page->body);
        // Appears on forum page and is searchable
        $this->assertStringContainsString('CAMB question', $this->get('/forum/11')->body);
        $s = $this->get('/search?q=ombh2');
        $this->assertStringContainsString("CAMB question", $s->body);
        $this->assertStringContainsString('<mark>ombh2</mark>', $s->body);
    }

    public function testPageCacheInvalidatedOnPost(): void
    {
        $this->get('/forum/11');
        $this->assertSame('HIT', $this->get('/forum/11')->header('X-Cache'));
        $this->login();
        $this->newTopic('Fresh topic title');
        $this->jar = [];
        $r = $this->get('/forum/11');
        $this->assertSame('MISS', $r->header('X-Cache'));
        $this->assertStringContainsString('Fresh topic title', $r->body);
    }

    public function testPreviewDoesNotPost(): void
    {
        $this->login();
        $n = (int) $this->db()->value('SELECT COUNT(*) FROM posts');
        $r = $this->post('/forum/11/new', ['subject' => 'Preview me', 'body' => '[i]x[/i] [url=javascript:alert(1)]bad[/url]', 'preview' => '1']);
        $this->assertStatus(200, $r);
        $this->assertStringContainsString('<h2>Preview</h2>', $r->body);
        $this->assertStringContainsString('<i>x</i>', $r->body);
        preg_match('#<h2>Preview</h2>(.*?)</section>#s', $r->body, $m);
        $this->assertStringNotContainsString('javascript:', $m[1]);
        $this->assertSame($n, (int) $this->db()->value('SELECT COUNT(*) FROM posts'));
        $live = $this->post('/preview', ['body' => '[b]live[/b] <script>x</script>']);
        $this->assertSame('<b>live</b> &lt;script&gt;x&lt;/script&gt;', trim($live->body));
    }

    public function testValidationAndPermissions(): void
    {
        $this->assertSame(302, $this->get('/forum/11/new')->status, 'anonymous -> login');
        $this->login();
        $r = $this->post('/forum/11/new', ['subject' => '', 'body' => '']);
        $this->assertStatus(400, $r);
        $this->assertStringContainsString('Please enter a subject', $r->body);
        $this->assertStatus(403, $this->post('/forum/13/new', ['subject' => 'Old forum', 'body' => 'x']), 'archived forums are read only');
        $this->assertStatus(404, $this->post('/forum/17/new', ['subject' => 'Staff', 'body' => 'x']));
    }

    public function testArchivedForumsAreReadOnlyForExistingPostsToo(): void
    {
        $this->login();
        [, $postId] = $this->newTopic('Archived post', 'Keep this legacy content unchanged.');
        $topicId = (int) $this->db()->value('SELECT topic_id FROM posts WHERE id = ?', [$postId]);
        $this->db()->run('UPDATE topics SET forum_id = 13 WHERE id = ?', [$topicId]);
        $this->db()->run('UPDATE posts SET forum_id = 13 WHERE id = ?', [$postId]);

        $this->assertStatus(403, $this->get("/post/$postId/edit"));
        $this->assertStatus(403, $this->post("/post/$postId/edit", ['subject' => 'Changed', 'body' => 'Changed']));
        $this->assertStatus(403, $this->post("/post/$postId/delete"));
        $topic = $this->get("/topic/$topicId");
        $this->assertStringNotContainsString("/post/$postId/edit", $topic->body);
        $this->assertStringNotContainsString("action=\"/post/$postId/delete\"", $topic->body);
        $this->assertSame('Archived post', $this->db()->value('SELECT title FROM topics WHERE id = ?', [$topicId]));
        $this->assertSame(1, (int) $this->db()->value('SELECT visible FROM posts WHERE id = ?', [$postId]));
    }

    public function testEditAndDelete(): void
    {
        $this->login();
        [$topicId, $postId] = $this->newTopic('Original title', 'Original body');
        $form = $this->get("/post/$postId/edit");
        $this->assertStatus(200, $form);
        $this->assertStringNotContainsString('Recent posts in this topic', $form->body, 'only for replies');
        $this->assertStringContainsString('Recent posts in this topic', $this->get("/topic/$topicId/reply")->body);
        $form = $this->post("/post/$postId/edit", ['subject' => 'Original title', 'body' => 'Changed xyzzy', 'preview' => '1']);
        $this->assertSame(1, substr_count($form->body, 'id="live-preview"'));
        $this->assertSame(2, substr_count($form->body, 'xyzzy'), 'message box and one preview');
        $this->post("/post/$postId/edit", ['subject' => 'Edited title', 'body' => 'Edited [b]body[/b]']);
        $p = $this->db()->one('SELECT * FROM posts WHERE id = ?', [$postId]);
        $this->assertSame('Edited [b]body[/b]', $p['body_source']);
        $this->assertStringContainsString('<b>body</b>', $p['body_html']);
        $this->assertSame('Edited title', $this->db()->value('SELECT title FROM topics WHERE id = ?', [$topicId]));
        // Someone else cannot edit or delete
        $this->jar = [];
        $this->login('Test Argon');
        $this->assertStatus(403, $this->get("/post/$postId/edit"));
        $this->assertStatus(403, $this->post("/post/$postId/delete"));
        // Moderator can lock and delete
        $this->jar = [];
        $this->login('Test Moderator');
        $this->post("/topic/$topicId/lock");
        $this->assertSame(1, (int) $this->db()->value('SELECT locked FROM topics WHERE id = ?', [$topicId]));
        $this->jar = [];
        $this->login('Test Argon');
        $this->assertStatus(403, $this->post("/topic/$topicId/reply", ['body' => 'locked?']));
        $this->jar = [];
        $this->login('Test Moderator');
        $this->assertRedirect('/forum/11?msg=deleted', $this->post("/post/$postId/delete"));
        $this->jar = [];
        $this->assertStatus(404, $this->get("/topic/$topicId"));
    }

    public function testAttachmentUploadAndInline(): void
    {
        $this->login();
        $png = $this->tmp . '/upload.png';
        copy($this->tmp . '/files/Test_User/dot.png', $png);
        $r = $this->post('/attachments', [], [], ['file' => ['name' => 'figure 1.png', 'tmp_name' => $png, 'error' => UPLOAD_ERR_OK, 'size' => filesize($png), 'type' => 'image/png']]);
        $this->assertStatus(200, $r);
        $j = json_decode($r->body, true);
        $this->assertTrue($j['ok']);
        $this->assertTrue($j['is_image']);
        $id = $j['id'];
        // Before the post exists only the uploader can fetch it
        $this->assertStatus(200, $this->get("/download/file.php?id=$id"));
        $r = $this->post('/forum/11/new', ['subject' => 'With figure', 'body' => "See [attachment=0]figure 1.png[/attachment]", 'attachments' => [(string) $id]]);
        $this->assertSame(303, $r->status);
        $postId = (int) substr((string) $r->header('Location'), 6);
        $this->assertSame($postId, (int) $this->db()->value('SELECT post_id FROM attachments WHERE id = ?', [$id]));
        $html = (string) $this->db()->value('SELECT body_html FROM posts WHERE id = ?', [$postId]);
        $this->assertStringContainsString('<img src="/download/file.php?id=' . $id . '"', $html);
        $this->jar = [];
        $f = $this->get("/download/file.php?id=$id");
        $this->assertStatus(200, $f);
        $this->assertSame('image/png', $f->header('Content-Type'));
        // Disallowed type
        $this->login();
        $evil = $this->tmp . '/x.html';
        file_put_contents($evil, '<html><script>alert(1)</script></html>');
        $r = $this->post('/attachments', [], [], ['file' => ['name' => 'x.html', 'tmp_name' => $evil, 'error' => UPLOAD_ERR_OK, 'size' => 40, 'type' => 'text/html']]);
        $this->assertStatus(400, $r);
    }

    private function uploadImage(string $name, int $w, int $h, string $type = 'png'): array
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 90, 200));
        $path = $this->tmp . '/up-' . bin2hex(random_bytes(4)) . '.' . $type;
        $type === 'jpg' ? imagejpeg($im, $path, 95) : imagepng($im, $path);
        $r = $this->post('/attachments', [], [], ['file' => ['name' => $name, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path), 'type' => 'image/png']]);
        return json_decode($r->body, true) + ['status' => $r->status];
    }

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('gd')]
    public function testLargeImagesAreScaledDownOnUpload(): void
    {
        $this->login();
        $j = $this->uploadImage('photo.jpg', 4000, 3000, 'jpg');
        $this->assertTrue($j['ok']);
        $a = $this->db()->one('SELECT * FROM attachments WHERE id = ?', [$j['id']]);
        $stored = $this->tmp . '/files/' . $a['physical_filename'];
        $this->assertSame([2000, 1500], array_slice(getimagesize($stored), 0, 2));
        $this->assertSame(filesize($stored), (int) $a['filesize']);
        $this->assertSame('image/jpeg', $a['mimetype']);
    }

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('gd')]
    public function testAtMostFiveAttachmentsPerPostAndRemovalOnEdit(): void
    {
        $this->login();
        $ids = [];
        for ($i = 0; $i < 6; $i++) {
            $ids[] = (string) $this->uploadImage("f$i.png", 20, 20)['id'];
        }
        $r = $this->post('/forum/11/new', ['subject' => 'Six figures', 'body' => 'Too many', 'attachments' => $ids]);
        $this->assertStatus(400, $r);
        $this->assertStringContainsString('At most 5 attachments per post', $r->body);
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM attachments WHERE post_id <> 0 AND id IN (' . implode(',', $ids) . ')'));

        $r = $this->post('/forum/11/new', ['subject' => 'Five figures', 'body' => 'OK', 'attachments' => array_slice($ids, 0, 5)]);
        $this->assertSame(303, $r->status);
        $postId = (int) substr((string) $r->header('Location'), 6);
        $this->assertSame(5, (int) $this->db()->value('SELECT COUNT(*) FROM attachments WHERE post_id = ?', [$postId]));
        // Adding a sixth while editing is refused; removing one detaches it.
        $r = $this->post("/post/$postId/edit", ['subject' => 'Five figures', 'body' => 'OK', 'attachments' => $ids]);
        $this->assertStringContainsString('At most 5 attachments per post', $r->body);
        $this->post("/post/$postId/edit", ['subject' => 'Five figures', 'body' => 'OK', 'attachments' => array_slice($ids, 0, 4)]);
        $this->assertSame(4, (int) $this->db()->value('SELECT COUNT(*) FROM attachments WHERE post_id = ?', [$postId]));
        $this->assertSame(0, (int) $this->db()->value('SELECT post_id FROM attachments WHERE id = ?', [$ids[4]]));
    }

    public function testEditAndDeleteRules(): void
    {
        $this->login();
        $a = (string) $this->uploadImage('a.png', 20, 20)['id'];
        $b = (string) $this->uploadImage('b.png', 20, 20)['id'];
        $r = $this->post('/forum/11/new', ['subject' => 'Rules topic', 'body' => 'first', 'attachments' => [$a, $b]]);
        $postId = (int) substr((string) $r->header('Location'), 6);
        $topicId = (int) $this->db()->value('SELECT topic_id FROM posts WHERE id = ?', [$postId]);
        // Removing one attachment and pressing Preview must not bring it back into the form.
        $form = $this->post("/post/$postId/edit", ['subject' => 'Rules topic', 'body' => 'first', 'attachments' => [$a], 'preview' => '1']);
        $this->assertStringContainsString('a.png', $form->body);
        $this->assertStringNotContainsString('b.png', $form->body);
        // Staff editing someone else's post can attach files of their own.
        $this->login('Test Admin');
        $c = (string) $this->uploadImage('c.png', 20, 20)['id'];
        $this->post("/post/$postId/edit", ['subject' => 'Rules topic', 'body' => 'first', 'attachments' => [$a, $b, $c]]);
        $this->assertSame($postId, (int) $this->db()->value('SELECT post_id FROM attachments WHERE id = ?', [$c]));
        // Authors cannot delete (or edit) in a locked topic, nor edit soft-deleted posts.
        $this->login();
        $this->db()->run('UPDATE topics SET locked = 1 WHERE id = ?', [$topicId]);
        $this->assertStatus(403, $this->post("/post/$postId/delete"));
        $this->assertStatus(403, $this->get("/post/$postId/edit"));
        $this->db()->run('UPDATE topics SET locked = 0 WHERE id = ?', [$topicId]);
        $this->db()->run('UPDATE posts SET visible = 0 WHERE id = ?', [$postId]);
        $this->assertStatus(403, $this->get("/post/$postId/edit"));
    }

    public function testEmailsHiddenFromAnonymous(): void
    {
        $this->login();
        [$topicId] = $this->newTopic('Contact', 'Write to someone@example.org please');
        $this->assertStringContainsString('mailto:someone@example.org', $this->get("/topic/$topicId")->body);
        $this->jar = [];
        $anon = $this->get("/topic/$topicId");
        $this->assertStringNotContainsString('someone@example.org', $anon->body);
        $this->assertStringContainsString('log in to view email', $anon->body);
        $this->assertStringNotContainsString('someone@example.org', $this->get('/feed')->body);
    }

    public function testFeedAndSitemap(): void
    {
        $feed = $this->get('/feed');
        $this->assertStringStartsWith('application/atom+xml', (string) $feed->header('Content-Type'));
        $this->assertNotFalse(simplexml_load_string($feed->body));
        $this->assertStringNotContainsString('Private test', $feed->body);
        $sm = $this->get('/sitemap.xml');
        $this->assertNotFalse(simplexml_load_string($sm->body));
        $this->assertStringNotContainsString('/topic/' . $this->db()->value('SELECT id FROM topics WHERE forum_id = 17 LIMIT 1') . '<', $sm->body);
    }

    public function testWatchToggleAndReadOnlyPaperForum(): void
    {
        $this->login();
        // The arXiv-paper forum is archived: no new discussions, and the old start URLs are gone.
        $this->assertSame(404, $this->get('/discuss/start/2607.19471')->status);
        $this->assertSame(404, $this->get('/arxiv_start.pl?2607.19471')->status);
        $this->assertSame(403, $this->get('/forum/2/new')->status);
        $this->assertSame(403, $this->post('/forum/2/new', ['subject' => '[2607.19471] The first dusty galaxies', 'body' => 'Thoughts?'])->status);
        $this->assertStringNotContainsString('/discuss/start/', $this->get('/arxiv/2026-07-23')->body);

        $topicId = (int) $this->db()->value('SELECT id FROM topics WHERE forum_id = 11 AND visible = 1 LIMIT 1');
        $this->post("/topic/$topicId/watch", ['watch' => '1']);
        $this->assertSame(1, (int) $this->db()->value('SELECT COUNT(*) FROM topic_watch WHERE topic_id = ? AND user_id = 900003', [$topicId]));
        $this->post("/topic/$topicId/watch", ['watch' => '0']);
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM topic_watch WHERE topic_id = ? AND user_id = 900003', [$topicId]));
    }

    public function testHomeListsMostRecentlyActiveForumFirst(): void
    {
        foreach ([[11, 8, 9], [9, 11, 8], [8, 9, 11]] as $order) {
            foreach ($order as $i => $fid) {
                $this->app->db()->run('UPDATE topics SET last_post_time = ? WHERE forum_id = ?', [self::NOW - 1000 * ($i + 1), $fid]);
            }
            $this->app->pageCache()->clear();
            $resp = $this->request('GET', '/');
            self::assertSame(200, $resp->status);
            preg_match_all('#<h2><a href="/forum/(\d+)">#', $resp->body, $m);
            self::assertSame($order, array_map('intval', $m[1]));
        }
    }

    public function testShowUntilHidesExpiredTopicsEverywhere(): void
    {
        $this->login('Test Argon');
        $this->assertStringContainsString('name="show_until"', $this->get('/forum/8/new')->body);
        $this->assertStringContainsString('name="show_until"', $this->get('/forum/9/new')->body);
        $this->assertStringNotContainsString('name="show_until"', $this->get('/forum/11/new')->body);
        // NOW is 2026-08-06
        foreach (['' => 'Please enter a &quot;Show until&quot; date', '2026-08-05' => 'in the past', '2026-02-30' => 'YYYY-MM-DD', "x' OR 1" => 'YYYY-MM-DD'] as $bad => $msg) {
            $r = $this->post('/forum/8/new', ['subject' => 'Zyxjob postdoc', 'body' => 'Apply', 'show_until' => $bad]);
            $this->assertStatus(400, $r);
            $this->assertStringContainsString($msg, $r->body);
        }
        $this->assertStatus(400, $this->post('/forum/8/new', ['subject' => 'Zyxjob postdoc', 'body' => 'Apply']), 'field not sent');
        $this->assertMatchesRegularExpression('#name="show_until"[^>]* required>#', $this->get('/forum/8/new')->body);
        $this->assertDoesNotMatchRegularExpression('#name="show_until"[^>]* required>#', $this->get('/forum/9/new')->body);
        $this->assertSame(303, $this->post('/forum/9/new', ['subject' => 'A meeting', 'body' => 'Come', 'show_until' => ''])->status, 'optional for meetings');
        // Not accepted for other forums
        [$other] = $this->newTopic();
        $this->assertSame('', $this->db()->value('SELECT show_until FROM topics WHERE id = ?', [$other]));

        $before = $this->get('/forums')->body;
        $lastBefore = $this->db()->value('SELECT last_post_id FROM forums WHERE id = 8');
        $this->clock->advance(60);
        $r = $this->post('/forum/8/new', ['subject' => 'Zyxjob postdoc', 'body' => 'Apply for zyxword', 'show_until' => '2026-08-07']);
        $this->assertSame(303, $r->status);
        $post = (int) substr((string) $r->header('Location'), 6);
        $topic = (int) $this->db()->value('SELECT topic_id FROM posts WHERE id = ?', [$post]);
        $file = $this->tmp . '/files/zyx';
        file_put_contents($file, 'x');
        $this->db()->run("INSERT INTO attachments (post_id, topic_id, poster_id, physical_filename, real_filename, mimetype, filesize, filetime) VALUES (?,?,900004,'zyx','a.txt','text/plain',1,0)", [$post, $topic]);
        $att = $this->db()->lastId();
        $this->db()->run('INSERT INTO posts (topic_id, forum_id, author_id, author_name, created, subject, body_source, body_html) VALUES (?,8,900003,?,?,?,?,?)', [$topic, 'Test User', self::NOW + 90, 'Re', 'r', 'r']);

        $lists = ['/', '/forums', '/forum/8', '/feed', '/sitemap.xml', '/search?q=zyxword', '/search?author=900004', '/user/900004'];
        $direct = ["/topic/$topic", "/download/file.php?id=$att"];
        $needle = static fn (string $u) => $u === '/sitemap.xml' ? "/topic/$topic<" : 'Zyxjob postdoc';
        $as = function (?string $who): void {
            $this->jar = [];
            $this->app->pageCache()->clear();
            if ($who !== null) {
                $this->login($who);
            }
        };
        // Still shown on the last day itself
        $this->clock->set((int) strtotime('2026-08-07 23:59:00 UTC'));
        $as('Test User');
        foreach ($lists as $u) {
            $this->assertStringContainsString($needle($u), $this->get($u)->body, $u);
        }
        foreach ($direct as $u) {
            $this->assertStatus(200, $this->get($u), $u);
        }
        $this->assertSame('private, max-age=60', $this->get("/download/file.php?id=$att")->header('Cache-Control'), 'not cached past the last day');
        $as(null);
        $this->assertSame('public, max-age=60', $this->get("/download/file.php?id=$att")->header('Cache-Control'));
        $as('Test User');
        $this->assertStringNotContainsString('will be shown until', $this->get("/topic/$topic")->body);
        $as('Test Argon');
        $this->assertStringContainsString('7 Aug 2026. <a href="/post/' . $post . '/edit" rel="nofollow">Change the date</a>', $this->get("/topic/$topic")->body);

        // Keep the page cache warm across midnight.
        $as(null);
        $this->clock->advance(50);
        $this->assertSame('public, max-age=10, s-maxage=10', $this->get("/topic/$topic")->header('Cache-Control'));
        $this->assertStringContainsString('Zyxjob postdoc', $this->get('/feed')->body);
        $this->clock->advance(9);
        $hit = $this->get("/topic/$topic");
        $this->assertSame('HIT', $hit->header('X-Cache'));
        $this->assertSame('public, max-age=1, s-maxage=1', $hit->header('Cache-Control'));
        $this->assertNull($hit->header('Age'));
        $this->clock->advance(1);
        $this->assertStatus(410, $this->get("/topic/$topic"));
        $this->assertStringNotContainsString('Zyxjob postdoc', $this->get('/feed')->body);

        // Expired: gone for other users and anonymous visitors
        $this->clock->set((int) strtotime('2026-08-08 00:00:01 UTC'));
        foreach ([null, 'Test User'] as $who) {
            $as($who);
            foreach ($lists as $u) {
                $this->assertStringNotContainsString($needle($u), $this->get($u)->body, $u);
            }
            foreach ([...$direct, "/post/$post"] as $u) {
                $this->assertStatus(410, $this->get($u), $u);
            }
        }
        $this->assertStatus(410, $this->get("/topic/$topic/reply"));
        $reply = (int) $this->db()->value('SELECT MAX(id) FROM posts WHERE topic_id = ?', [$topic]);
        $this->assertStatus(410, $this->get("/post/$reply/edit"), 'reply author is not the topic author');
        $this->assertStatus(410, $this->post("/post/$reply/delete"));
        // Forum index is as it was before the topic: totals and last post
        $row = static fn (string $html) => preg_match('#href="/forum/8".*?</tr>#s', $html, $m) ? preg_replace('#<br>.*#s', '', $m[0]) : 'none';
        $this->assertSame($row($before), $row($this->get('/forums')->body));
        $this->assertNotSame($lastBefore, $this->db()->value('SELECT last_post_id FROM forums WHERE id = 8'));

        // The author can still see it, from their own profile, and extend it
        $as('Test Argon');
        $this->assertStringNotContainsString('Zyxjob', $this->get('/forum/8')->body);
        $this->assertStringContainsString('<h2>Expired topics</h2>', $this->get('/user/900004')->body);
        $this->assertStringContainsString('Zyxjob', $this->get('/user/900004')->body);
        $this->db()->run('UPDATE topics SET locked = 1 WHERE id = ?', [$topic]);
        $this->assertStringContainsString('only a moderator can change the date', $this->get("/topic/$topic")->body);
        $this->db()->run('UPDATE topics SET locked = 0 WHERE id = ?', [$topic]);
        // Staff can see and edit it, but nobody can reply
        $this->db()->run("UPDATE users SET role = 'moderator' WHERE id = 900003");
        $as('Test User');
        foreach ([...$direct, "/post/$post/edit"] as $u) {
            $this->assertStatus(200, $this->get($u), $u);
        }
        $this->assertStringContainsString('Zyxjob', $this->get('/user/900004')->body);
        $this->assertStringNotContainsString('Zyxjob', $this->get('/forum/8')->body);
        $this->assertStatus(403, $this->post("/topic/$topic/reply", ['body' => 'x']));
        $as('Test Argon');
        $page = $this->get("/topic/$topic");
        $this->assertStatus(200, $page);
        $this->assertStringContainsString('only you and the moderators', $page->body);
        $this->assertStringNotContainsString("/topic/$topic/reply", $page->body);
        $this->assertStatus(403, $this->post("/topic/$topic/reply", ['body' => 'x']));
        $this->assertStringContainsString('value="2026-08-07" min="2026-08-07"', $this->get("/post/$post/edit")->body);
        $edit = ['subject' => 'Zyxjob postdoc', 'body' => 'Apply for zyxword', 'attachments' => [(string) $att]];
        $this->assertSame(303, $this->post("/post/$post/edit", $edit + ['show_until' => '2026-08-07'])->status, 'unchanged past date is fine');
        $this->assertSame(303, $this->post("/post/$post/edit", $edit)->status);
        $this->assertSame('2026-08-07', $this->db()->value('SELECT show_until FROM topics WHERE id = ?', [$topic]), 'field not sent: unchanged');
        $this->assertStatus(400, $this->post("/post/$post/edit", $edit + ['show_until' => '']), 'cannot be removed from a job');
        $this->assertSame(303, $this->post("/post/$post/edit", $edit + ['show_until' => '2026-09-30'])->status);
        $as(null);
        $this->assertStatus(200, $this->get("/topic/$topic"));
        $this->assertStringContainsString('Zyxjob', $this->get('/')->body);
    }

    public function testBulkExpireOldTopics(): void
    {
        $add = function (int $forum, string $day, int $sticky = 0, string $until = ''): int {
            $this->db()->run('INSERT INTO topics (forum_id, title, created, last_post_time, sticky, show_until) VALUES (?,?,?,?,?,?)',
                [$forum, "t$day", $t = (int) strtotime("$day UTC"), $t, $sticky, $until]);
            return $this->db()->lastId();
        };
        $this->db()->run("UPDATE topics SET show_until = '2030-01-01' WHERE forum_id = 8"); // fixture topics: already dated
        $old = $add(8, '2026-07-31 23:59:59');
        $keep = [$add(8, '2026-08-01'), $add(8, '2020-01-01', 1), $add(9, '2020-01-01')];
        $dated = $add(8, '2020-01-01', 0, '2026-12-31');
        $svc = new \Cosmo\Forum\ForumService($this->app);
        $this->assertSame([$old], array_map('intval', array_column($svc->topicsToExpire(8, '2026-08-01'), 'id')));
        $this->assertSame(1, $svc->expireTopics(8, '2026-08-01'));
        $this->assertSame(0, $svc->expireTopics(8, '2026-08-01'), 'second run changes nothing');
        $until = fn (int $id) => $this->db()->value('SELECT show_until FROM topics WHERE id = ?', [$id]);
        $this->assertSame('2026-07-31', $until($old));
        $this->assertSame(['', '', ''], array_map($until, $keep));
        $this->assertSame('2026-12-31', $until($dated));
        $this->assertStatus(410, $this->get("/topic/$old"));
    }
}
