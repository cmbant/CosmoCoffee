<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Http\HttpException;
use Cosmo\Http\Request;
use Cosmo\Http\Response;

/**
 * 301 redirects from phpBB-era URLs to the canonical new URLs. Only recognised parameters are kept;
 * anything unknown is dropped. Destructive legacy GET actions are never performed.
 */
final class LegacyController extends Controller
{
    private function to(string $url): Response
    {
        return $this->redirect($url, 301);
    }

    private static function page(int $start, int $perPage): string
    {
        $page = intdiv(max(0, $start), $perPage) + 1;
        return $page > 1 ? '?page=' . $page : '';
    }

    public function index(Request $r): Response
    {
        return $this->to('/');
    }

    public function viewforum(Request $r): Response
    {
        $f = $r->qInt('f');
        if ($f <= 0) {
            return $this->to('/forums');
        }
        return $this->to('/forum/' . $f . self::page($r->qInt('start'), ForumController::TOPICS_PER_PAGE));
    }

    public function viewtopic(Request $r): Response
    {
        $forumCtl = new ForumController($this->app);
        if ($r->qInt('p') > 0) {
            return $this->to($forumCtl->postUrl($r->qInt('p')));
        }
        $t = $r->qInt('t');
        if ($t <= 0) {
            $this->notFound();
        }
        if (!$this->app->db()->value('SELECT 1 FROM topics WHERE id = ? AND visible = 1', [$t])) {
            $this->notFound();
        }
        return $this->to($forumCtl->topicPageFromStart($t, $r->qInt('start')));
    }

    public function memberlist(Request $r): Response
    {
        if ($r->q('mode') === 'viewprofile' && $r->qInt('u') > 1) {
            return $this->to('/user/' . $r->qInt('u'));
        }
        throw new HttpException(410);
    }

    public function arxivNew(Request $r): Response
    {
        $d = $r->q('d');
        $m = $r->qInt('m');
        $y = $r->qInt('y');
        if ($m >= 1 && $m <= 12) {
            $y = $y >= 1991 ? $y : (int) gmdate('Y');
            return $this->to(sprintf('/arxiv/month/%04d-%02d', $y, $m));
        }
        if ($d !== '' && ArxivController::validDate($d)) {
            $i = min(ArxivController::MAX_DAYS, $r->qInt('i', 1));
            return $this->to('/arxiv/' . $d . ($i > 1 ? '?days=' . $i : ''));
        }
        return $this->to('/arxiv');
    }

    public function arxivView(Request $r): Response
    {
        return $r->q('r') !== '' ? $this->to('/discuss/' . $r->q('r')) : $this->to('/arxiv');
    }

    public function bibtex(Request $r): Response
    {
        return $this->to('/bibtex' . ($r->q('arxiv') !== '' ? '?arxiv=' . rawurlencode($r->q('arxiv')) : ''));
    }

    public function bookmark(Request $r): Response
    {
        if ($r->q('add') !== '') {
            return $this->to('/bookmarks?add=' . rawurlencode($r->q('add')));
        }
        if ($r->qInt('club', -1) > 0) {
            $q = array_filter([
                'status' => in_array($r->qInt('status'), [1, 2], true) ? $r->qInt('status') : '',
                'sort' => $r->q('sort_by') === 'bookmark_date' ? 'added' : '',
            ]);
            return $this->to('/club/' . $r->qInt('club') . ($q ? '?' . http_build_query($q) : ''));
        }
        if ($r->q('export') !== '') {
            $fields = $r->q('export') === 'arxiv,date,pdf,tags,note' ? 'arxiv,date,pdf,tags,note' : ($r->q('export') === 'pdf' ? 'pdf' : 'arxiv');
            return $this->to('/bookmarks/export?fields=' . $fields);
        }
        $uid = $r->q('user_id');
        if ($uid === 'all') {
            $top = $r->qInt('top_months');
            return $this->to('/bookmarks/all' . (in_array($top, [1, 3, 12], true) ? '?top=' . $top : ''));
        }
        if (ctype_digit($uid) && (int) $uid > 1) {
            return $this->to('/bookmarks/user/' . (int) $uid);
        }
        $cat = $r->q('category');
        if ($cat === 'null') {
            return $this->to('/bookmarks?tag=none');
        }
        if (ctype_digit($cat) && (int) $cat > 0) {
            return $this->to('/bookmarks?tag=' . (int) $cat);
        }
        if ($r->q('editcategory') !== '') {
            return $this->to('/bookmarks/tags');
        }
        return $this->to('/bookmarks');
    }

    public function journalclub(Request $r): Response
    {
        return $this->to('/clubs');
    }

    public function listclubs(Request $r): Response
    {
        return $this->to('/clubs/all');
    }

    public function search(Request $r): Response
    {
        $q = array_filter([
            'q' => $r->q('keywords'),
            'author' => $r->qInt('author_id') > 1 ? $r->qInt('author_id') : '',
        ]);
        return $this->to('/search' . ($q ? '?' . http_build_query($q) : ''));
    }

    public function feed(Request $r): Response
    {
        return $this->to('/feed');
    }

    public function faq(Request $r): Response
    {
        return $this->to('/help');
    }

    public function helpAssist(Request $r): Response
    {
        return $this->to('/help-assistant');
    }

    public function ucp(Request $r): Response
    {
        return match ($r->q('mode')) {
            'login' => $this->to('/login'),
            'register' => $this->to('/register'),
            'sendpassword', 'resend_act' => $this->to('/forgot-password'),
            'activate' => $this->to('/activate?' . http_build_query(['u' => $r->qInt('u'), 'k' => $r->q('k')])),
            'logout' => $this->to('/account'),
            'terms', 'privacy' => $this->to('/help'),
            default => $this->to('/account'),
        };
    }

    /** /app.php/... and /user/... phpBB controller routes. */
    public function appPhp(Request $r, array $p): Response
    {
        $sub = '/' . ltrim((string) ($p['rest'] ?? ''), '/');
        return match (true) {
            $sub === '/user/reset_password' => $this->to('/reset-password?' . http_build_query(['u' => $r->qInt('u'), 'token' => $r->q('token')])),
            $sub === '/user/forgot_password' => $this->to('/forgot-password'),
            str_starts_with($sub, '/feed') => $this->to('/feed'),
            str_starts_with($sub, '/help') => $this->to('/help'),
            default => throw new HttpException(410),
        };
    }

    public function posting(Request $r): Response
    {
        $mode = $r->q('mode');
        if (($mode === 'reply' || $mode === 'quote') && $r->qInt('t') > 0) {
            return $this->to('/topic/' . $r->qInt('t') . '/reply');
        }
        if ($mode === 'quote' && $r->qInt('p') > 0) {
            $t = $this->app->db()->value('SELECT topic_id FROM posts WHERE id = ? AND visible = 1', [$r->qInt('p')]);
            return $t ? $this->to('/topic/' . $t . '/reply?quote=' . $r->qInt('p')) : throw HttpException::notFound();
        }
        if ($mode === 'post' && $r->q('subject') !== '' && $r->qInt('f') === PaperController::PAPER_FORUM) {
            return $this->to('/discuss/' . rawurlencode($r->q('subject')));
        }
        if ($mode === 'post' && $r->qInt('f') > 0) {
            return $this->to('/forum/' . $r->qInt('f') . '/new');
        }
        return $this->to('/forums');
    }

    public function admin(Request $r): Response
    {
        return $this->to('/admin');
    }

    public function gone(Request $r): Response
    {
        throw new HttpException(410);
    }
}
