<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Http\Request;
use Cosmo\Http\Response;

/** Member profiles: logged-in only (bots should not crawl them); no member list for anonymous. */
final class UserController extends Controller
{
    public function show(Request $r, array $p): Response
    {
        $this->requireUser($r);
        $db = $this->app->db();
        $u = $db->one("SELECT id, username, registered, last_visit, post_count, signature_html, role, status FROM users WHERE id = ?", [(int) $p['id']]);
        if ($u === null) {
            $this->notFound();
        }
        $profile = $db->one('SELECT * FROM user_profile WHERE user_id = ?', [$u['id']]) ?? [];
        $clubs = $db->all('SELECT j.id, j.name FROM club_members c JOIN journal_clubs j ON j.id = c.club_id WHERE c.user_id = ? ORDER BY j.name', [$u['id']]);
        $bookmarkCount = (int) $db->value('SELECT COUNT(*) FROM bookmarks WHERE user_id = ?', [$u['id']]);
        $recent = $db->all("SELECT p.id, p.created, t.title FROM posts p JOIN topics t ON t.id = p.topic_id JOIN forums f ON f.id = p.forum_id
            WHERE p.author_id = ? AND p.visible = 1 AND t.visible = 1 AND " . (new \Cosmo\Forum\ForumService($this->app))->readableForumsSql($this->app->session)
            . ' ORDER BY p.created DESC LIMIT 10', [$u['id']]);
        $website = (string) ($profile['website'] ?? '');
        return $this->render($r, 'user/show.html.twig', [
            'user' => $u, 'profile' => $profile, 'clubs' => $clubs, 'bookmark_count' => $bookmarkCount, 'recent' => $recent,
            'website' => preg_match('#^https?://#i', $website) ? $website : '', 'noindex' => true,
        ]);
    }
}
