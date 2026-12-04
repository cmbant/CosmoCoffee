<?php
declare(strict_types=1);

namespace Cosmo\Tests\integration;

use Cosmo\Tests\AppTestCase;

final class ArxivBookmarkClubTest extends AppTestCase
{
    private function sampleTag(): string
    {
        return '2607.19471'; // "The first dusty galaxies..." (astro-ph, 2026-07-23)
    }

    public function testAnonymousArxivUsesDefaultsAndHighlights(): void
    {
        $r = $this->get('/arxiv');
        $this->assertStatus(200, $r);
        $this->assertStringContainsString('Wednesday, 5th August 2026', $r->body);
        $this->assertStringContainsString('<mark class="key">', $r->body);
        $this->assertStringContainsString('class="callout"', $r->body);
        $this->assertStringContainsString('href="/login?redirect=%2Farxiv"', $r->body);
        $this->assertStringNotContainsString('bookmark-btn', $r->body, 'no bookmark buttons for anonymous');
        $this->assertStringContainsString('mathjax@3', $r->body);
        // Anonymous can't use ?days
        $this->assertRedirect('/arxiv/2026-08-05', $this->get('/arxiv/2026-08-05?days=7'), 301);
        $this->assertRedirect('/arxiv/2026-08-05', $this->get('/arxiv/2026-08-05?foo=bar'), 301);
    }

    public function testUserKeywordsAndCategories(): void
    {
        $this->login();
        $r = $this->get('/arxiv/2026-08-05');
        $this->assertStringContainsString('Filtered abstracts for astro-ph, gr-qc', $r->body);
        $this->assertStringContainsString('dark (matter|energy)', $r->body);
        $this->assertStringContainsString('bookmark-btn', $r->body);
        $week = $this->get('/arxiv/2026-08-05?days=7');
        $this->assertStatus(200, $week);
        $this->assertStringContainsString('7 days to', $week->body);
        $this->assertStatus(200, $this->get('/arxiv/month/2026-07'));
        $this->assertStatus(404, $this->get('/arxiv/month/2026-13'));
        $s = $this->get('/arxiv/search?q=dusty+galaxies&from=2026-07-01&to=2026-08-05');
        $this->assertStatus(200, $s);
        $this->assertStringContainsString($this->sampleTag(), $s->body);
        // Symbols and a leading dash are plain text in this search, not regex/negation syntax.
        $this->assertStatus(200, $this->get('/arxiv/search?q=' . rawurlencode('-ray') . '&from=2026-07-01&to=2026-08-05'));
        $this->assertStatus(200, $this->get('/arxiv/search?q=' . rawurlencode('$H_0$') . '&from=2026-07-01&to=2026-08-05'));
    }

    public function testProfileKeywordValidation(): void
    {
        $this->login();
        $r = $this->post('/account', ['arxives' => 'hep-th,bogus,astro-ph', 'keywords' => 'string(, inflation']);
        $this->assertStatus(400, $r);
        $this->assertStringContainsString('regular expressions: string(', $r->body);
        $bogus = $this->post('/account', ['arxives' => 'hep-th,bogus,astro-ph', 'keywords' => 'inflation']);
        $this->assertStatus(400, $bogus);
        $this->assertStringContainsString('Unknown arXiv categories: bogus', $bogus->body);
        // A subject class such as astro-ph.CO is accepted as its archive.
        $this->assertRedirect('/account?msg=saved', $this->post('/account', ['arxives' => 'hep-th,astro-ph.CO', 'keywords' => 'inflation, -review', 'signature' => '[b]Sig[/b] <script>']));
        $p = $this->db()->one('SELECT * FROM user_profile WHERE user_id = 900003');
        $this->assertSame('hep-th,astro-ph', $p['arxives']);
        $this->assertSame('inflation, -review', $p['keywords']);
        $sig = (string) $this->db()->value('SELECT signature_html FROM users WHERE id = 900003');
        $this->assertStringContainsString('<b>Sig</b>', $sig);
        $this->assertStringNotContainsString('<script', $sig);
        $this->assertStringContainsString('Filtered abstracts for hep-th, astro-ph', $this->get('/arxiv')->body);
    }

    public function testBookmarkLifecycle(): void
    {
        $this->login();
        $tag = $this->sampleTag();
        // AJAX add
        $r = $this->post('/bookmarks/add', ['tag' => "arXiv:{$tag}v2"], ['X-Requested-With' => 'fetch']);
        $this->assertStatus(200, $r);
        $this->assertSame(['ok' => true, 'error' => '', 'bookmarked' => true, 'club_id' => 0], json_decode($r->body, true));
        $b = $this->db()->one('SELECT * FROM bookmarks WHERE user_id = 900003 AND arxiv_tag = ?', [$tag]);
        $this->assertSame('2026-07-23', $b['paper_date']);
        // duplicate add is a no-op
        $this->post('/bookmarks/add', ['tag' => $tag]);
        $this->assertSame(1, (int) $this->db()->value('SELECT COUNT(*) FROM bookmarks WHERE user_id = 900003 AND arxiv_tag = ?', [$tag]));
        // Unknown / invalid
        $this->assertStatus(400, $this->post('/bookmarks/add', ['tag' => '9999.99999']));
        $this->assertStatus(400, $this->post('/bookmarks/add', ['tag' => 'not an id']));
        // listing shows it with title
        $list = $this->get('/bookmarks?sort=added');
        $this->assertStringContainsString('The first dusty galaxies', $list->body);
        // note + new tag + existing tag
        $tagId = (int) $this->db()->value("SELECT id FROM bookmark_tags WHERE user_id = 900003 AND tag = 'cmb'");
        $this->post('/bookmarks/' . $b['id'], ['note' => 'Read <this>', 'new_tag' => 'dust', 'add_tags' => [(string) $tagId], 'return' => '/bookmarks']);
        $tags = $this->db()->column('SELECT t.tag FROM bookmark_tag_links l JOIN bookmark_tags t ON t.id = l.tag_id WHERE l.bookmark_id = ? ORDER BY t.tag', [$b['id']]);
        $this->assertSame(['cmb', 'dust'], $tags);
        $list = $this->get('/bookmarks?tag=' . $tagId);
        $this->assertStringContainsString('Note: Read &lt;this&gt;', $list->body);
        $this->assertStringContainsString($tag, $list->body);
        $this->assertStringNotContainsString('id="' . $tag . '"', $this->get('/bookmarks?tag=none')->body);
        // remove a tag
        $this->post('/bookmarks/' . $b['id'], ['note' => 'Read', 'remove_tags' => [(string) $tagId]]);
        $this->assertSame(1, (int) $this->db()->value('SELECT COUNT(*) FROM bookmark_tag_links WHERE bookmark_id = ?', [$b['id']]));
        // export
        $exp = $this->get('/bookmarks/export?fields=arxiv,date,pdf,tags,note');
        $this->assertStringContainsString("$tag 2026-07-23 https://arxiv.org/pdf/$tag dust Read", $exp->body);
        $this->assertStringStartsWith('text/plain', (string) $exp->header('Content-Type'));
        // another user cannot edit it
        $this->jar = [];
        $this->login('Test Argon');
        $this->assertStatus(404, $this->post('/bookmarks/' . $b['id'], ['note' => 'hacked']));
        $this->assertStringContainsString('★', $this->get('/bookmarks/all')->body);
        $this->jar = [];
        $this->login();
        // delete (cascades tag links)
        $this->post('/bookmarks/delete', ['tag' => $tag]);
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM bookmarks WHERE id = ?', [$b['id']]));
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM bookmark_tag_links WHERE bookmark_id = ?', [$b['id']]));
    }

    public function testLegacyGetAddNeedsConfirmation(): void
    {
        $this->login();
        $r = $this->get('/bookmarks?add=' . $this->sampleTag());
        $this->assertStringContainsString('Bookmark arXiv paper <b>' . $this->sampleTag(), $r->body);
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM bookmarks WHERE user_id = 900003 AND arxiv_tag = ?', [$this->sampleTag()]));
    }

    public function testPaginationBounded(): void
    {
        $this->login();
        $this->assertStatus(200, $this->get('/bookmarks'));
        $this->assertStatus(404, $this->get('/bookmarks?page=50'));
        $this->assertStatus(404, $this->get('/bookmarks/all?top=7'));
    }

    public function testAddToClubBookmarksAndSharesInOneStep(): void
    {
        $this->login(); // member of Test Club 900001
        $tag = $this->sampleTag();
        $this->db()->run('DELETE FROM bookmarks WHERE user_id = 900003 AND arxiv_tag = ?', [$tag]);
        $this->post('/bookmarks/add', ['tag' => $tag, 'club_id' => '900001']);
        $this->assertSame(900001, (int) $this->db()->value('SELECT club_id FROM bookmarks WHERE user_id = 900003 AND arxiv_tag = ?', [$tag]));
        $this->post('/bookmarks/add', ['tag' => $tag]); // plain star: leaves the club share alone
        $this->assertSame(900001, (int) $this->db()->value('SELECT club_id FROM bookmarks WHERE user_id = 900003 AND arxiv_tag = ?', [$tag]));
        $this->post('/bookmarks/add', ['tag' => $tag, 'club_id' => '0']); // unshare, keep bookmark
        $this->assertSame(0, (int) $this->db()->value('SELECT club_id FROM bookmarks WHERE user_id = 900003 AND arxiv_tag = ?', [$tag]));
        $this->assertStatus(403, $this->post('/bookmarks/add', ['tag' => $tag, 'club_id' => '999999']));
    }

    public function testEditLinkOpensEditorOnTheRightPage(): void
    {
        $this->login();
        for ($i = 1; $i <= 60; $i++) {
            $this->db()->run('INSERT INTO bookmarks (user_id, arxiv_tag, bookmarked_at, paper_date) VALUES (900003, ?, ?, ?)',
                [sprintf('1001.%04d', $i), 1000 + $i, sprintf('2010-01-%02d', 1 + intdiv($i, 3))]);
        }
        $oldest = '1001.0001'; // earliest paper date: on the last page of the listing
        $r = $this->get('/bookmarks?edit=' . $oldest);
        $this->assertStatus(200, $r);
        $this->assertMatchesRegularExpression('~<article class="bookmark" id="' . preg_quote($oldest, '~') . '">~', $r->body);
        $this->assertMatchesRegularExpression('~<div class="bm-edit" id="bm-edit-\d+">~', $r->body, 'editor open (not hidden)');
        $this->assertSame(1, substr_count($r->body, 'class="bm-edit" id="bm-edit-') - substr_count($r->body, '" hidden>'));
        // Without ?edit= every editor starts hidden, and the entry has remove / club / [+] controls in its header.
        $r = $this->get('/bookmarks');
        $this->assertDoesNotMatchRegularExpression('~<div class="bm-edit" id="bm-edit-\d+">~', $r->body);
        $this->assertStringContainsString('class="small-btn bm-remove"', $r->body);
        $this->assertStringContainsString('class="small-btn bm-toggle"', $r->body);
        $this->assertStringContainsString('<span class="bm-club">', $r->body);
    }

    public function testClubWorkflow(): void
    {
        $this->login(); // manager of Test Club
        $club = $this->get('/club/900001');
        $this->assertStatus(200, $club);
        $this->assertStringContainsString('Test Club', $club->body);
        $shared = $this->db()->column('SELECT arxiv_tag FROM bookmarks WHERE club_id = 900001');
        $this->assertCount(3, $shared);
        foreach ($shared as $t) {
            $this->assertStringContainsString($t, $club->body);
        }
        // mark one old
        $this->post('/club/900001/status', ['tag' => $shared[0], 'status' => '1']);
        $this->assertStringNotContainsString('id="' . $shared[0] . '"', $this->get('/club/900001')->body);
        $this->assertStringContainsString('id="' . $shared[0] . '"', $this->get('/club/900001?status=1')->body);
        // members: add, make manager, remove
        $this->post('/club/900001/members', ['username' => 'test phpass']);
        $this->assertSame(0, (int) $this->db()->value('SELECT manager FROM club_members WHERE club_id = 900001 AND user_id = 900005'));
        $this->post('/club/900001/members/manager', ['user_id' => '900005']);
        $this->assertSame(1, (int) $this->db()->value('SELECT manager FROM club_members WHERE club_id = 900001 AND user_id = 900005'));
        $this->assertStatus(400, $this->post('/club/900001/members', ['username' => 'No Such User']));
        // Non-manager member cannot change status, but can leave
        $this->jar = [];
        $this->login('Test Argon');
        $this->assertStatus(403, $this->post('/club/900001/status', ['tag' => $shared[1], 'status' => '2']));
        $this->assertStatus(403, $this->post('/club/900001/delete', ['confirm' => 'yes']));
        $this->assertStatus(200, $this->get('/clubs'));
        $this->post('/club/900001/members/remove', ['user_id' => '900004']);
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM club_members WHERE club_id = 900001 AND user_id = 900004'));
        // Create a club; duplicate names rejected
        $this->assertRedirect('/clubs?error=exists', $this->post('/clubs', ['name' => 'test club']));
        $this->post('/clubs', ['name' => 'Argon Club']);
        $id = (int) $this->db()->value("SELECT id FROM journal_clubs WHERE name = 'Argon Club'");
        $this->assertSame(1, (int) $this->db()->value('SELECT manager FROM club_members WHERE club_id = ? AND user_id = 900004', [$id]));
        // share a bookmark with the club, then delete the club: bookmark kept, unshared
        $this->post('/bookmarks/add', ['tag' => $this->sampleTag()]);
        $bid = (int) $this->db()->value('SELECT id FROM bookmarks WHERE user_id = 900004');
        $this->post("/bookmarks/$bid/club", ['club_id' => (string) $id]);
        $this->assertSame($id, (int) $this->db()->value('SELECT club_id FROM bookmarks WHERE id = ?', [$bid]));
        $this->assertStatus(403, $this->post("/bookmarks/$bid/club", ['club_id' => '900001']), 'not a member any more');
        $this->assertStatus(400, $this->post("/club/$id/delete", []));
        $this->post("/club/$id/delete", ['confirm' => 'yes']);
        $this->assertSame(0, (int) $this->db()->value('SELECT club_id FROM bookmarks WHERE id = ?', [$bid]));
    }

    public function testHomePageForUser(): void
    {
        $this->login();
        $r = $this->get('/');
        $this->assertStatus(200, $r);
        $this->assertStringContainsString('filtered by your categories and keywords', $r->body);
        $this->assertStringNotContainsString('class="paper"', $r->body, 'home page links to ArXiv New rather than listing papers');
        $this->assertLessThan(strpos($r->body, 'Job vacancies'), strpos($r->body, 'Computers and software'), 'forum order as on phpBB');
        $this->assertLessThan(strpos($r->body, 'Conferences and meetings'), strpos($r->body, 'Job vacancies'));
        $this->assertStringContainsString('Recent bookmarks', $r->body);
        $this->assertStringContainsString('Test Club', $r->body);
        $this->assertStringContainsString('Job vacancies', $r->body);
    }

    public function testHelpAssistantRequiresLogin(): void
    {
        $anon = $this->get('/help-assistant');
        $this->assertStatus(200, $anon);
        $this->assertStringContainsString('Log in to access', $anon->body);
        $this->assertStringNotContainsString('help.cosmologist.info', $anon->body);
        $this->login();
        $r = $this->get('/help-assistant');
        $this->assertStatus(200, $r);
        $this->assertStringContainsString('<iframe src="https://help.cosmologist.info"', $r->body);
        $this->assertStringContainsString('frame-src https://help.cosmologist.info', (string) $r->header('Content-Security-Policy'));
        $this->assertStringContainsString('private', (string) $r->header('Cache-Control'));
    }

    public function testBibtexUsesInjectedFetcherAndCaches(): void
    {
        $this->login();
        $r = $this->get('/bibtex?arxiv=2607.19471');
        $this->assertStatus(200, $r);
        $this->assertStringContainsString('@article{Test:2026abc', $r->body);
        $this->assertStatus(400, $this->get('/bibtex?arxiv=../../etc/passwd'));
    }
}
