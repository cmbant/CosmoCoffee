<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Forum\ForumService;
use Cosmo\Http\Request;
use Cosmo\Http\Response;

/**
 * Serves attachments (/download/file.php?id=N) and legacy per-user files (/files/User/x.png,
 * /cosmo_files.php?file=User/x.png) with a safe Content-Type, nosniff and attachment disposition
 * for anything that is not an image or PDF.
 */
final class FileController extends Controller
{
    private const MAX_AGE = 86400;
    private const INLINE = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf'];

    public function attachment(Request $r): Response
    {
        $id = $r->qInt('id');
        if ($id <= 0 || array_diff(array_keys($r->query), ['id', 'mode', 't'])) {
            if ($id > 0) {
                return $this->redirect('/download/file.php?id=' . $id, 301);
            }
            $this->notFound();
        }
        $db = $this->app->db();
        $a = $db->one('SELECT * FROM attachments WHERE id = ?', [$id]);
        if ($a === null) {
            $this->notFound();
        }
        $s = $this->app->session;
        $maxAge = self::MAX_AGE;
        if ((int) $a['post_id'] === 0) {
            if ((int) $a['poster_id'] !== $s->id() || !$s->loggedIn()) {
                $this->notFound();
            }
        } else {
            $post = $db->one('SELECT MIN(p.visible, t.visible) AS visible, t.author_id, t.show_until, f.* FROM posts p JOIN topics t ON t.id = p.topic_id
                              JOIN forums f ON f.id = p.forum_id WHERE p.id = ?', [$a['post_id']]);
            if ($post === null || ((int) $post['visible'] !== 1 && !$s->isStaff()) || !(new ForumService($this->app))->canRead($post, $s)) {
                $this->notFound();
            }
            (new ForumService($this->app))->requireNotExpired($post, $s);
            if ((string) $post['show_until'] !== '') { // browsers/CDN must not keep the file past the topic's last day
                $maxAge = max(0, min($maxAge, (int) strtotime($post['show_until'] . ' 24:00:00 UTC') - $this->app->clock->now()));
            }
            if ($post['access'] === 'public' && !$s->loggedIn()) {
                $this->cacheable($r, 86400);
            }
        }
        return $this->sendFile($this->app->config['files_dir'] . '/' . basename((string) $a['physical_filename']), (string) $a['mimetype'], (string) $a['real_filename'], $r, false, $maxAge);
    }

    /** Legacy per-user files under files/<User_Name>/... */
    public function userFile(Request $r, array $p): Response
    {
        return $this->servePath($r, (string) $p['path']);
    }

    public function legacyCosmoFiles(Request $r): Response
    {
        return $this->servePath($r, $r->q('file'));
    }

    private function servePath(Request $r, string $rel): Response
    {
        $rel = str_replace('\\', '/', $rel);
        // Exactly "<User_Dir>/<file>"; neither part may start with a dot (no ./, ../, .htaccess).
        if ($rel === '' || !preg_match("#^[\\w\\- ()+,'][\\w.\\- ()+,']*/[\\w\\- ()+,'][\\w.\\- ()+,']*$#u", $rel)) {
            $this->notFound();
        }
        $base = realpath((string) $this->app->config['files_dir']);
        $full = realpath($base . '/' . $rel);
        if ($base === false || $full === false || !str_starts_with($full, $base . '/') || !is_file($full)) {
            $this->notFound();
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($full);
        if (!$this->app->session->loggedIn()) {
            $this->cacheable($r, 86400);
        }
        return $this->sendFile($full, $mime, basename($full), $r, true);
    }

    private function sendFile(string $path, string $mime, string $filename, Request $r, bool $sniffed, int $maxAge = self::MAX_AGE): Response
    {
        if (!is_file($path)) {
            $this->notFound();
        }
        if ($mime === '' || str_contains($mime, 'html') || str_contains($mime, 'xml') || str_contains($mime, 'javascript')) {
            $mime = 'application/octet-stream';
        }
        $resp = new Response('', 200, ['Content-Type' => $mime]);
        $resp->file = $path;
        $inline = in_array($mime, self::INLINE, true);
        $safe = preg_replace('/[^\w.\- ]+/u', '_', $filename) ?: 'file';
        $resp->setHeader('Content-Disposition', ($inline ? 'inline' : 'attachment') . '; filename="' . $safe . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        $resp->setHeader('Content-Length', (string) filesize($path));
        // `sandbox` would stop the browsers' built-in PDF viewers from loading, so PDFs get the plain policy.
        $resp->setHeader('Content-Security-Policy', "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'" . ($mime === 'application/pdf' ? '' : '; sandbox'));
        if ($this->app->session->loggedIn()) {
            $resp->setHeader('Cache-Control', 'private, max-age=' . $maxAge);
        } elseif (isset($r->attributes['cache_ttl'])) {
            // Files are not put in the page cache (they are files already); let the CDN/browser cache them.
            unset($r->attributes['cache_ttl']);
            $resp->setHeader('Cache-Control', 'public, max-age=' . $maxAge);
        }
        return $resp;
    }
}
