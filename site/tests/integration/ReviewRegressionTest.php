<?php
declare(strict_types=1);

namespace Cosmo\Tests\integration;

use Cosmo\Arxiv\KeywordMatcher;
use Cosmo\Mail\Mailer;
use Cosmo\Tests\AppTestCase;

/** Regression tests for issues found in the code review. */
final class ReviewRegressionTest extends AppTestCase
{
    public function testSidRedirectIsNeverOffSite(): void
    {
        foreach (['/\\evil.com/', '//evil.com/', "/\r\nX: y"] as $path) {
            $r = $this->app->handle(new \Cosmo\Http\Request('GET', $path, ['sid' => '1'], [], [], [], ['REMOTE_ADDR' => '127.0.0.1']));
            $loc = (string) $r->header('Location');
            $this->assertMatchesRegularExpression('#^/[^/\\\\]#', $loc, "path $path -> $loc");
            $this->assertStringNotContainsString("\n", $loc);
        }
    }

    public function testCosmoFilesRejectsDotSegments(): void
    {
        file_put_contents($this->tmp . '/files/2_secretattachment', 'secret');
        foreach (['./2_secretattachment', 'Test_User/./../2_secretattachment', '.htaccess', 'Test_User/.hidden', '2_secretattachment'] as $f) {
            $this->assertSame(404, $this->get('/cosmo_files.php?file=' . rawurlencode($f))->status, $f);
        }
        file_put_contents($this->tmp . "/files/Test_User/O'Connell.txt", 'x');
        $this->assertSame(200, $this->get('/files/Test_User/' . rawurlencode("O'Connell.txt"))->status);
    }

    public function testPathologicalKeywordsRejectedAndBounded(): void
    {
        foreach (['((\w+\s?)+)+Q', '(.*a){10}x', '(a+)+b', '(\w*)*', str_repeat('a', 200)] as $k) {
            $this->assertNotSame([], KeywordMatcher::invalidKeywords([$k]), $k);
        }
        $this->assertSame([], KeywordMatcher::invalidKeywords(['cosm[oi]', 'dark (matter|energy)', 'galaxy (redshift )?survey', '-review']));
        // Even if a slow regex reaches the matcher (e.g. stored before validation), filtering stays fast.
        $m = new KeywordMatcher(['(.*a){10}x']);
        $rows = array_fill(0, 200, ['arxiv_tag' => '1', 'arxiv' => 'astro-ph', 'title' => str_repeat('a', 300), 'authors' => 'x', 'abstract' => str_repeat('a ', 500), 'comments' => '']);
        $t = microtime(true);
        $m->filter($rows, false, ['astro-ph']);
        $this->assertLessThan(2.0, microtime(true) - $t);
    }

    public function testSitemapAndNonCanonicalIds(): void
    {
        $this->assertRedirect('/sitemap.xml', $this->get('/sitemap.xml?x=1'), 301);
        $t = (int) $this->db()->value('SELECT id FROM topics WHERE forum_id = 11 AND visible = 1 LIMIT 1');
        $this->assertSame(404, $this->get('/topic/0' . $t)->status);
        $this->assertSame(404, $this->get('/forum/011')->status);
    }

    public function testAttachmentOfDeletedTopicHidden(): void
    {
        $this->login();
        $png = $this->tmp . '/u.png';
        copy($this->tmp . '/files/Test_User/dot.png', $png);
        $j = json_decode($this->post('/attachments', [], [], ['file' => ['name' => 'a.png', 'tmp_name' => $png, 'error' => 0, 'size' => 70]])->body, true);
        $r = $this->post('/forum/11/new', ['subject' => 'To be deleted', 'body' => 'first']);
        $first = (int) substr((string) $r->header('Location'), 6);
        $topic = (int) $this->db()->value('SELECT topic_id FROM posts WHERE id = ?', [$first]);
        $this->post("/topic/$topic/reply", ['body' => 'reply with file', 'attachments' => [(string) $j['id']]]);
        $this->jar = [];
        $this->login('Test Moderator');
        $this->post("/post/$first/delete");
        $this->jar = [];
        $this->assertSame(404, $this->get('/download/file.php?id=' . $j['id'])->status);
        $this->assertSame(404, $this->get('/post/' . ($first + 1))->status);
    }

    public function testStaffPostUrlDoesNotLeakTopic(): void
    {
        $p = (int) $this->db()->value('SELECT id FROM posts WHERE forum_id = 17 LIMIT 1');
        $this->assertSame(404, $this->get("/post/$p")->status);
        $this->assertSame(404, $this->get("/viewtopic.php?p=$p")->status);
    }

    public function testMailFailureIsNot500(): void
    {
        $this->app = new \Cosmo\App((require dirname(__DIR__) . '/config.test.php')($this->tmp), $this->clock, new class implements Mailer {
            public function send(string $to, string $subject, string $body, ?string $toName = null): void
            {
                throw new \RuntimeException('SMTP down');
            }
        });
        $page = $this->get('/register');
        preg_match('/name="ts" value="([^"]+)"/', $page->body, $m);
        $this->clock->advance(10);
        $r = $this->post('/register', ['username' => 'Mail Fail', 'email' => 'mf@x.ac.uk', 'password' => 'a long password',
            'password_confirm' => 'a long password', 'affiliation' => 'X', 'interests' => 'Y', 'accept_terms' => '1', 'ts' => $m[1]]);
        $this->assertSame(200, $r->status);
        $this->get('/forgot-password');
        $this->assertSame(200, $this->post('/forgot-password', ['username' => 'Test User'])->status);
    }

    public function testFilesDoNotConsumeRenderBudget(): void
    {
        $this->configOverrides = ['rate_limits' => ['anon_render' => [3, 60]]];
        $this->newApp();
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(200, $this->get('/files/Test_User/dot.png')->status);
        }
    }

    public function testBogusCookiesDoNotBypassCacheOrRenderLimit(): void
    {
        $this->configOverrides = ['rate_limits' => ['anon_render' => [3, 60]]];
        $this->newApp();
        $this->assertSame('MISS', $this->get('/forums')->header('X-Cache'));
        foreach (['cc_login' => 'bogus:token', \Cosmo\Auth\Authenticator::LEGACY_PREFIX . '_sid' => 'x'] as $name => $value) {
            $this->jar = [$name => $value];
            $r = $this->get('/forums');
            $this->assertSame('HIT', $r->header('X-Cache'), $name);
            $this->assertStringContainsString('no-store', (string) $r->header('Cache-Control'));
            $this->assertNotEmpty($r->cookies, 'bad cookie is cleared');
        }
        $statuses = [];
        for ($i = 0; $i < 4; $i++) {
            $this->jar = ['cc_login' => 'bogus:token'];
            $statuses[] = $this->get('/forums?page=' . (10 + $i))->status;
        }
        $this->assertContains(429, $statuses);
    }

    public function testBookmarkReplacementOnlyPaper(): void
    {
        $tag = (string) $this->app->arxiv()->db->value('SELECT arxiv_tag FROM ARXIV_REPLACE WHERE arxiv_tag NOT IN (SELECT arxiv_tag FROM ARXIV_NEW) LIMIT 1');
        $this->login();
        $this->assertSame(303, $this->post('/bookmarks/add', ['tag' => $tag])->status);
        $this->assertStringContainsString('id="' . $tag . '"', $this->get('/bookmarks?sort=added')->body);
    }

    public function testLastManagerCannotLeave(): void
    {
        $this->login();
        $this->assertSame(400, $this->post('/club/900001/members/remove', ['user_id' => '900003'])->status);
    }

    public function testPlaceholderSecretRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        new \Cosmo\App(['secret' => 'CHANGE-ME-64-random-bytes']);
    }

    public function testHomeRespectsForumAccess(): void
    {
        $this->db()->run("UPDATE forums SET access = 'staff' WHERE id = 11");
        $title = (string) $this->db()->value('SELECT title FROM topics WHERE forum_id = 11 AND visible = 1 ORDER BY last_post_time DESC LIMIT 1');
        $this->assertStringNotContainsString(htmlspecialchars($title), $this->get('/')->body);
    }
}
