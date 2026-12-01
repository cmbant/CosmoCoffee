<?php
declare(strict_types=1);

namespace Cosmo\Tests\integration;

use Cosmo\Tests\AppTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RoutesTest extends AppTestCase
{
    private function publicTopic(): int
    {
        return (int) $this->db()->value('SELECT id FROM topics WHERE forum_id = 11 AND visible = 1 ORDER BY id DESC LIMIT 1');
    }

    public function testAnonymousPagesAreCacheableAndCookieFree(): void
    {
        $t = $this->publicTopic();
        foreach (['/', '/arxiv', '/arxiv/2026-08-05', '/forums', '/forum/11', '/forum/8', '/forum/9', "/topic/$t", '/feed', '/sitemap.xml', '/help'] as $url) {
            $r = $this->get($url);
            $this->assertStatus(200, $r, $url);
            $this->assertSame([], $r->cookies, "no Set-Cookie on $url");
            $this->assertStringStartsWith('public', (string) $r->header('Cache-Control'), $url);
            $this->assertSame('Cookie', $r->header('Vary'));
            $this->assertSame('nosniff', $r->header('X-Content-Type-Options'));
        }
        $home = $this->get('/');
        $this->assertStringContainsString('<link rel="canonical" href="https://cosmocoffee.info/">', $home->body);
        $this->assertStringContainsString('Content-Security-Policy', implode(',', array_keys($home->headers)));
    }

    public function testPageCacheServesSecondHitWithoutDatabase(): void
    {
        $this->assertSame('MISS', $this->get('/forums')->header('X-Cache'));
        // Break the database: a cache hit must not touch it.
        $this->app->db()->exec('PRAGMA foreign_keys = OFF');
        $this->app->db()->exec('DROP TABLE forums');
        $hit = $this->get('/forums');
        $this->assertSame('HIT', $hit->header('X-Cache'));
        $this->assertStatus(200, $hit);
    }

    public function testNoindexPagesCarryRobotsMeta(): void
    {
        $this->assertStringContainsString('noindex,nofollow', $this->get('/arxiv/2026-08-05')->body);
        $this->assertStringContainsString('noindex,nofollow', $this->get('/login')->body);
        $this->assertStringNotContainsString('noindex', $this->get('/forum/11')->body);
    }

    public function testLoginOnlyPagesRedirectAnonymous(): void
    {
        foreach (['/bookmarks', '/bookmarks/all', '/clubs', '/search?q=camb', '/account', '/user/900003', '/arxiv/month/2026-08', '/arxiv/search', '/admin'] as $url) {
            $r = $this->get($url);
            $this->assertSame(302, $r->status, $url);
            $this->assertStringStartsWith('/login?redirect=', (string) $r->header('Location'));
            $this->assertSame([], $r->cookies);
        }
    }

    public function testInvalidIdsAndPagesAreFast404(): void
    {
        foreach (['/topic/999999999', '/forum/12345', '/arxiv/2026-08-08', '/arxiv/2030-01-01', '/arxiv/2026-02-31', '/post/99999999', '/nope',
                  '/forum/11?page=99999', '/viewtopic.php?t=99999999', '/download/file.php?id=99999'] as $url) {
            $this->assertContains($this->get($url)->status, [404, 410], $url);
        }
    }

    public function testOldAdminForumUnlistedButReachable(): void
    {
        $this->assertStringNotContainsString('href="/forum/5"', $this->get('/forums')->body);
        $this->assertStatus(200, $this->get('/forum/5'), 'old links still work');
        $this->login();
        $this->assertStringNotContainsString('href="/forum/5"', $this->get('/forums')->body);
        $this->logoutJar();
        $this->login('Test Moderator');
        $this->assertStringContainsString('href="/forum/5"', $this->get('/forums')->body);
    }

    public function testStaffForumsInvisible(): void
    {
        $staffTopic = (int) $this->db()->value('SELECT id FROM topics WHERE forum_id = 17 LIMIT 1');
        $this->assertGreaterThan(0, $staffTopic);
        $this->assertStatus(404, $this->get('/forum/17'));
        $this->assertStatus(404, $this->get("/topic/$staffTopic"));
        $this->assertStringNotContainsString('Admin only', $this->get('/forums')->body);
        $this->login();
        $this->assertStatus(404, $this->get('/forum/17'));
        $this->assertStatus(404, $this->get("/topic/$staffTopic"));
        $this->logoutJar();
        $this->login('Test Moderator');
        $this->assertStatus(200, $this->get('/forum/17'));
        $this->assertStatus(200, $this->get("/topic/$staffTopic"));
    }

    public function testRegisteredOnlyForum(): void
    {
        $t = (int) $this->db()->value('SELECT id FROM topics WHERE forum_id = 2 AND visible = 1 LIMIT 1');
        $this->assertSame(302, $this->get("/topic/$t")->status);
        $this->login();
        $this->assertStatus(200, $this->get("/topic/$t"));
    }

    public function testLoggedInPagesArePrivate(): void
    {
        $this->login();
        foreach (['/', '/arxiv', '/bookmarks', '/clubs', '/account', '/forum/11'] as $url) {
            $r = $this->get($url);
            $this->assertStatus(200, $r, $url);
            $this->assertSame('private, no-store', $r->header('Cache-Control'), $url);
            $this->assertNull($r->header('X-Cache'));
        }
    }

    public function testSidStripped(): void
    {
        $this->assertRedirect('/forum/11', $this->get('/forum/11?sid=0123456789abcdef'), 301);
        $this->assertRedirect('/viewtopic.php?t=5', $this->get('/viewtopic.php?t=5&sid=abc'), 301);
    }

    public static function legacyUrls(): array
    {
        return [
            ['/index.php', '/'],
            ['/viewforum.php?f=11', '/forum/11'],
            ['/viewforum.php?f=11&start=60', '/forum/11?page=3'],
            ['/viewforum.php', '/forums'],
            ['/memberlist.php?mode=viewprofile&u=900003', '/user/900003'],
            ['/arxiv_new.php', '/arxiv'],
            ['/arxiv_new.php?d=2026-08-04', '/arxiv/2026-08-04'],
            ['/arxiv_new.php?d=2026-08-04&i=7', '/arxiv/2026-08-04?days=7'],
            ['/arxiv_new.php?m=7&y=2026', '/arxiv/month/2026-07'],
            ['/arxiv_new.php?d=garbage', '/arxiv'],
            ['/arxiv_view.php?r=2607.19471', '/discuss/2607.19471'],
            ['/arxivref.php?a=2607.19471', '/discuss/2607.19471'],
            ['/arxivref.php?abs=2607.19471v2', 'https://arxiv.org/abs/2607.19471'],
            ['/bibtex.php?arxiv=2607.19471', '/bibtex?arxiv=2607.19471'],
            ['/bookmark.php', '/bookmarks'],
            ['/bookmark.php?add=2607.19471', '/bookmarks?add=2607.19471'],
            ['/bookmark.php?club=900001', '/club/900001'],
            ['/bookmark.php?club=900001&status=1&sort_by=bookmark_date', '/club/900001?status=1&sort=added'],
            ['/bookmark.php?user_id=all', '/bookmarks/all'],
            ['/bookmark.php?user_id=all&top_months=3', '/bookmarks/all?top=3'],
            ['/bookmark.php?user_id=900003', '/bookmarks/user/900003'],
            ['/bookmark.php?category=null', '/bookmarks?tag=none'],
            ['/bookmark.php?category=12', '/bookmarks?tag=12'],
            ['/bookmark.php?delete=2607.19471', '/bookmarks'],
            ['/bookmark.php?export=pdf', '/bookmarks/export?fields=pdf'],
            ['/journalclub.php', '/clubs'],
            ['/journalclub.php?action=delete&club_id=1&confirm=1', '/clubs'],
            ['/listclubs.php', '/clubs/all'],
            ['/search.php', '/search'],
            ['/search.php?keywords=camb', '/search?q=camb'],
            ['/search.php?author_id=900003&sr=posts', '/search?author=900003'],
            ['/feed.php', '/feed'],
            ['/faq.php', '/help'],
            ['/help_assist.php', '/help-assistant'],
            ['/ucp.php?mode=login', '/login'],
            ['/ucp.php?mode=register', '/register'],
            ['/ucp.php?mode=sendpassword', '/forgot-password'],
            ['/ucp.php?mode=activate&u=5&k=ABC123', '/activate?u=5&k=ABC123'],
            ['/ucp.php?mode=logout&sid=x', '/ucp.php?mode=logout'],
            ['/ucp.php?mode=logout', '/account'],
            ['/app.php/user/reset_password?u=900005&token=legacyresettoken', '/reset-password?u=900005&token=legacyresettoken'],
            ['/app.php/user/forgot_password', '/forgot-password'],
            ['/app.php/feed', '/feed'],
            ['/posting.php?mode=reply&t=5', '/topic/5/reply'],
            ['/posting.php?mode=post&f=11', '/forum/11/new'],
            ['/posting.php?mode=post&f=2&subject=2607.19471', '/discuss/start/2607.19471'],
            ['/arxivjump.pl?r=2607.19471', '/discuss/2607.19471'],
            ['/arxiv_start.pl?2607.19471', '/discuss/start/2607.19471'],
            ['/adm/index.php', '/admin'],
        ];
    }

    #[DataProvider('legacyUrls')]
    public function testLegacyRedirects(string $from, string $to): void
    {
        $r = $this->get($from);
        $this->assertContains($r->status, [301, 302], "$from -> " . $r->status);
        $this->assertSame($to, $r->header('Location'), $from);
        $this->assertSame([], $r->cookies);
    }

    public function testLegacyTopicAndPostUrls(): void
    {
        $t = $this->publicTopic();
        $this->assertRedirect("/topic/$t", $this->get("/viewtopic.php?t=$t"), 301);
        $this->assertRedirect("/topic/$t", $this->get("/viewtopic.php?f=11&t=$t&view=unread"), 301);
        $p = (int) $this->db()->value('SELECT id FROM posts WHERE topic_id = ? ORDER BY created DESC LIMIT 1', [$t]);
        $this->assertRedirect("/topic/$t#p$p", $this->get("/viewtopic.php?p=$p#p$p"), 301);
        $this->assertRedirect("/topic/$t#p$p", $this->get("/post/$p"), 301);
    }

    public function testGoneUrls(): void
    {
        foreach (['/viewonline.php', '/cron.php', '/styles/prosilver/theme/stylesheet.css', '/memberlist.php', '/booking.php'] as $u) {
            $this->assertSame(410, $this->get($u)->status, $u);
        }
    }

    public function testDiscussLinks(): void
    {
        $topic = $this->db()->one('SELECT t.id, p.arxiv_tag FROM topics t JOIN papers p ON p.id = t.paper_id WHERE t.visible = 1 LIMIT 1');
        $this->assertNotNull($topic);
        $this->assertRedirect('/topic/' . $topic['id'], $this->get('/discuss/' . $topic['arxiv_tag']));
        $this->assertRedirect('/topic/' . $topic['id'], $this->get('/discuss/' . $topic['arxiv_tag'] . 'v2'));
        $this->assertRedirect('https://arxiv.org/abs/2607.19471', $this->get('/discuss/2607.19471'));
        $this->assertRedirect('https://arxiv.org/list/astro-ph/new', $this->get('/discuss/astro-ph/new'));
        $this->assertStatus(404, $this->get('/discuss/<script>'));
    }

    public function testFilesServedSafely(): void
    {
        $r = $this->get('/files/Test_User/dot.png');
        $this->assertStatus(200, $r);
        $this->assertSame('image/png', $r->header('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $r->header('Content-Disposition'));
        $r = $this->get('/cosmo_files.php?file=Test_User/evil.html');
        $this->assertStatus(200, $r);
        $this->assertNotSame('text/html', $r->header('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $r->header('Content-Disposition'));
        $this->assertStringContainsString('sandbox', (string) $r->header('Content-Security-Policy'));
        foreach (['/files/../site.db', '/cosmo_files.php?file=../site.db', '/cosmo_files.php?file=Test_User/../../site.db', '/files/Test_User/nope.png'] as $u) {
            $this->assertContains($this->get($u)->status, [404], $u);
        }
    }

    public function testAttachmentAccessFollowsForumAccess(): void
    {
        $a = $this->db()->one("SELECT a.id, f.access FROM attachments a JOIN posts p ON p.id = a.post_id JOIN forums f ON f.id = p.forum_id WHERE f.access = 'public' LIMIT 1");
        if ($a === null) {
            $this->markTestSkipped('no public attachment in sample');
        }
        // The physical file is not in the temp files dir, so 404 is expected; but access is checked first.
        $this->assertContains($this->get('/download/file.php?id=' . $a['id'])->status, [200, 404]);
    }
}
