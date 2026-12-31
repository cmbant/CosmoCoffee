<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Forum\ForumService;
use Cosmo\Http\Request;
use Cosmo\Http\Response;

/** Atom feed of recent topics in the visible forums, and sitemap.xml. Both cacheable. */
final class FeedController extends Controller
{
    public function feed(Request $r): Response
    {
        if ($r->query) {
            return $this->redirect('/feed', 301);
        }
        $db = $this->app->db();
        $topics = $db->all("SELECT t.id, t.title, t.created, t.last_post_time, t.author_name, f.name AS forum, p.body_source
            FROM topics t JOIN forums f ON f.id = t.forum_id JOIN posts p ON p.id = t.first_post_id
            WHERE t.visible = 1 AND f.in_nav = 1 AND f.access = 'public' AND " . (new ForumService($this->app))->unexpiredSql() . " ORDER BY t.created DESC LIMIT 30");
        $base = $this->app->baseUrl();
        $e = static fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $updated = $topics ? (int) $topics[0]['created'] : $this->app->clock->now();
        $x = '<?xml version="1.0" encoding="utf-8"?>' . "\n" . '<feed xmlns="http://www.w3.org/2005/Atom">'
            . '<title>CosmoCoffee</title><link href="' . $base . '/"/><link rel="self" href="' . $base . '/feed"/>'
            . '<id>' . $base . '/feed</id><updated>' . gmdate('c', $updated) . '</updated>';
        foreach ($topics as $t) {
            $x .= '<entry><title>' . $e($t['forum'] . ': ' . $t['title']) . '</title>'
                . '<link href="' . $base . '/topic/' . $t['id'] . '"/><id>' . $base . '/topic/' . $t['id'] . '</id>'
                . '<published>' . gmdate('c', (int) $t['created']) . '</published><updated>' . gmdate('c', (int) ($t['last_post_time'] ?: $t['created'])) . '</updated>'
                . '<author><name>' . $e((string) $t['author_name']) . '</name></author>'
                . '<summary>' . $e(ForumService::publicExcerpt((string) $t['body_source'], 500)) . '</summary></entry>';
        }
        $x .= '</feed>';
        $this->cacheable($r, 900);
        return new Response($x, 200, ['Content-Type' => 'application/atom+xml; charset=utf-8']);
    }

    public function sitemap(Request $r): Response
    {
        if ($r->query) {
            return $this->redirect('/sitemap.xml', 301);
        }
        $base = $this->app->baseUrl();
        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        $x .= '<url><loc>' . $base . '/</loc></url><url><loc>' . $base . '/forums</loc></url>';
        foreach ($this->app->db()->all("SELECT id FROM forums WHERE in_nav = 1 AND access = 'public'") as $f) {
            $x .= '<url><loc>' . $base . '/forum/' . $f['id'] . '</loc></url>';
        }
        foreach ($this->app->db()->all("SELECT t.id, t.last_post_time FROM topics t JOIN forums f ON f.id = t.forum_id
                WHERE t.visible = 1 AND f.in_nav = 1 AND f.access = 'public' AND " . (new ForumService($this->app))->unexpiredSql() . " ORDER BY t.id DESC LIMIT 45000") as $t) {
            $x .= '<url><loc>' . $base . '/topic/' . $t['id'] . '</loc><lastmod>' . gmdate('Y-m-d', (int) $t['last_post_time']) . '</lastmod></url>';
        }
        $x .= '</urlset>';
        $this->cacheable($r, 3600);
        return new Response($x, 200, ['Content-Type' => 'application/xml; charset=utf-8']);
    }
}
