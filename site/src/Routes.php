<?php
declare(strict_types=1);

namespace Cosmo;

use Cosmo\Controller as C;
use Cosmo\Http\Router;

final class Routes
{
    public static function register(Router $r, App $app): void
    {
        $home = new C\HomeController($app);
        $arxiv = new C\ArxivController($app);
        $acct = new C\AccountController($app);
        $bm = new C\BookmarkController($app);
        $club = new C\ClubController($app);
        $forum = new C\ForumController($app);
        $post = new C\PostingController($app);
        $search = new C\SearchController($app);
        $feed = new C\FeedController($app);
        $files = new C\FileController($app);
        $paper = new C\PaperController($app);
        $user = new C\UserController($app);
        $admin = new C\AdminController($app);
        $legacy = new C\LegacyController($app);

        $r->get('/', [$home, 'home']);
        $r->get('/help', [$home, 'help']);

        // arXiv
        $r->get('/arxiv', [$arxiv, 'latest']);
        $r->get('/arxiv/search', [$arxiv, 'search']);
        $r->get('/arxiv/month/{month}', [$arxiv, 'month']);
        $r->get('/arxiv/{date:\d{4}-\d{2}-\d{2}}', [$arxiv, 'date']);
        $r->get('/discuss/start/{tag:.+}', [$paper, 'start']);
        $r->get('/discuss/{tag:.+}', [$paper, 'discuss']);
        $r->get('/bibtex', [$paper, 'bibtex']);
        $r->get('/help-assistant', [$paper, 'helpAssistant']);

        // Bookmarks
        $r->get('/bookmarks', [$bm, 'mine']);
        $r->get('/bookmarks/all', [$bm, 'everyone']);
        $r->get('/bookmarks/export', [$bm, 'export']);
        $r->get('/bookmarks/tags', [$bm, 'tags']);
        $r->get('/bookmarks/user/{id:[1-9]\d{0,9}}', [$bm, 'ofUser']);
        $r->post('/bookmarks/add', [$bm, 'add']);
        $r->post('/bookmarks/delete', [$bm, 'delete']);
        $r->post('/bookmarks/tags', [$bm, 'addTag']);
        $r->post('/bookmarks/tags/{id:[1-9]\d{0,9}}/delete', [$bm, 'deleteTag']);
        $r->post('/bookmarks/tags/{id:[1-9]\d{0,9}}/rename', [$bm, 'renameTag']);
        $r->post('/bookmarks/{id:[1-9]\d{0,9}}', [$bm, 'edit']);
        $r->post('/bookmarks/{id:[1-9]\d{0,9}}/club', [$bm, 'setClub']);

        // Journal clubs
        $r->get('/clubs', [$club, 'index']);
        $r->get('/clubs/all', [$club, 'all']);
        $r->post('/clubs', [$club, 'create']);
        $r->get('/club/{id:[1-9]\d{0,9}}', [$club, 'show']);
        $r->post('/club/{id:[1-9]\d{0,9}}', [$club, 'update']);
        $r->post('/club/{id:[1-9]\d{0,9}}/delete', [$club, 'delete']);
        $r->post('/club/{id:[1-9]\d{0,9}}/members', [$club, 'addMember']);
        $r->post('/club/{id:[1-9]\d{0,9}}/members/remove', [$club, 'removeMember']);
        $r->post('/club/{id:[1-9]\d{0,9}}/members/manager', [$club, 'makeManager']);
        $r->post('/club/{id:[1-9]\d{0,9}}/status', [$club, 'setStatus']);

        // Forums
        $r->get('/forums', [$forum, 'index']);
        $r->get('/forum/{id:[1-9]\d{0,9}}', [$forum, 'forum']);
        $r->add(['GET', 'POST'], '/forum/{id:[1-9]\d{0,9}}/new', [$post, 'newTopic']);
        $r->get('/topic/{id:[1-9]\d{0,9}}', [$forum, 'topic']);
        $r->add(['GET', 'POST'], '/topic/{id:[1-9]\d{0,9}}/reply', [$post, 'reply']);
        $r->post('/topic/{id:[1-9]\d{0,9}}/watch', [$forum, 'toggleWatch']);
        $r->post('/topic/{id:[1-9]\d{0,9}}/lock', [$forum, 'toggleLock']);
        $r->post('/topic/{id:[1-9]\d{0,9}}/sticky', [$forum, 'toggleSticky']);
        $r->get('/post/{id:[1-9]\d{0,9}}', [$forum, 'post']);
        $r->add(['GET', 'POST'], '/post/{id:[1-9]\d{0,9}}/edit', [$post, 'edit']);
        $r->post('/post/{id:[1-9]\d{0,9}}/delete', [$post, 'delete']);
        $r->post('/preview', [$post, 'preview']);
        $r->post('/attachments', [$post, 'upload']);
        $r->get('/search', [$search, 'search']);
        $r->get('/feed', [$feed, 'feed']);
        $r->get('/sitemap.xml', [$feed, 'sitemap']);

        // Files
        $r->get('/download/file.php', [$files, 'attachment']);
        $r->get('/cosmo_files.php', [$files, 'legacyCosmoFiles']);
        $r->get('/files/{path:.+}', [$files, 'userFile']);

        // Accounts
        $r->get('/login', [$acct, 'loginForm']);
        $r->post('/login', [$acct, 'login']);
        $r->post('/logout', [$acct, 'logout']);
        $r->get('/register', [$acct, 'registerForm']);
        $r->post('/register', [$acct, 'register']);
        $r->get('/activate', [$acct, 'activateForm']);
        $r->post('/activate', [$acct, 'activate']);
        $r->get('/forgot-password', [$acct, 'forgotForm']);
        $r->post('/forgot-password', [$acct, 'forgot']);
        $r->get('/reset-password', [$acct, 'resetForm']);
        $r->post('/reset-password', [$acct, 'reset']);
        $r->get('/account', [$acct, 'profileForm']);
        $r->post('/account', [$acct, 'saveProfile']);
        $r->post('/account/password', [$acct, 'changePassword']);
        $r->post('/account/email', [$acct, 'changeEmail']);
        $r->post('/account/devices', [$acct, 'signOutDevice']);
        $r->get('/user/{id:[1-9]\d{0,9}}', [$user, 'show']);

        // Admin
        $r->get('/admin', [$admin, 'index']);
        $r->get('/admin/users', [$admin, 'users']);
        $r->post('/admin/users/{id:[1-9]\d{0,9}}', [$admin, 'updateUser']);
        $r->add(['GET', 'POST'], '/admin/domains', [$admin, 'domains']);
        $r->add(['GET', 'POST'], '/admin/forums', [$admin, 'forums']);
        $r->get('/admin/traffic', [$admin, 'traffic']);

        // Legacy phpBB / custom URLs -> 301
        $r->get('/index.php', [$legacy, 'index']);
        $r->get('/viewforum.php', [$legacy, 'viewforum']);
        $r->get('/viewtopic.php', [$legacy, 'viewtopic']);
        $r->get('/memberlist.php', [$legacy, 'memberlist']);
        $r->get('/arxiv_new.php', [$legacy, 'arxivNew']);
        $r->get('/arxiv_view.php', [$legacy, 'arxivView']);
        $r->get('/arxiv_info.php', [$legacy, 'arxivNew']);
        $r->get('/arxivref.php', [$paper, 'arxivref']);
        $r->get('/arxivjump.pl', [$paper, 'arxivjump']);
        $r->get('/arxivref.pl', [$paper, 'legacyArxivrefPl']);
        $r->get('/arxiv_start.pl', [$paper, 'legacyStart']);
        $r->get('/bibtex.php', [$legacy, 'bibtex']);
        $r->get('/bookmark.php', [$legacy, 'bookmark']);
        $r->get('/journalclub.php', [$legacy, 'journalclub']);
        $r->get('/listclubs.php', [$legacy, 'listclubs']);
        $r->get('/search.php', [$legacy, 'search']);
        $r->get('/feed.php', [$legacy, 'feed']);
        $r->get('/faq.php', [$legacy, 'faq']);
        $r->get('/help_assist.php', [$legacy, 'helpAssist']);
        $r->get('/ucp.php', [$legacy, 'ucp']);
        $r->get('/posting.php', [$legacy, 'posting']);
        $r->get('/app.php{rest:/.*}', [$legacy, 'appPhp']);
        $r->get('/user/{rest:(reset|forgot)_password}', static fn ($req, $p) => $legacy->appPhp($req, ['rest' => 'user/' . $p['rest']]));
        $r->get('/adm{rest:(/.*)?}', [$legacy, 'admin']);
        foreach (['/viewonline.php', '/report.php', '/mcp.php', '/cron.php', '/booking.php', '/test_insert.php', '/test_bookmark_integration.php', '/memberlist', '/styles/{x:.*}', '/images/{x:.*}', '/ext/{x:.*}', '/assets/javascript/{x:.*}'] as $gone) {
            $r->get($gone, [$legacy, 'gone']);
        }
    }
}
