<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Http\HttpException;
use Cosmo\Http\Request;
use Cosmo\Http\Response;

/** Minimal admin: users (activate/ban/role), valid domains, forums, traffic and rate-limit hits. */
final class AdminController extends Controller
{
    public function index(Request $r): Response
    {
        $this->requireAdmin($r);
        $db = $this->app->db();
        return $this->render($r, 'admin/index.html.twig', [
            'stats' => [
                'users' => $db->value('SELECT COUNT(*) FROM users'),
                'awaiting' => $db->value("SELECT COUNT(*) FROM users WHERE status = 'inactive' AND inactive_reason = 3"),
                'posts' => $db->value('SELECT COUNT(*) FROM posts'),
                'bookmarks' => $db->value('SELECT COUNT(*) FROM bookmarks'),
                'logins' => $db->value('SELECT COUNT(*) FROM login_tokens WHERE expires > ?', [$this->app->clock->now()]),
                'arxiv_date' => $this->app->settings()->get('arxiv_new_date'),
            ],
            'noindex' => true,
        ]);
    }

    public function users(Request $r): Response
    {
        $this->requireAdmin($r);
        $q = trim($r->q('q'));
        $status = $r->q('status');
        $where = [];
        $params = [];
        if ($q !== '') {
            $where[] = '(username_clean LIKE ? OR email_clean LIKE ?)';
            $params[] = '%' . mb_strtolower($q) . '%';
            $params[] = '%' . mb_strtolower($q) . '%';
        }
        if (in_array($status, ['active', 'inactive', 'banned'], true)) {
            $where[] = 'status = ?';
            $params[] = $status;
        }
        $per = 100;
        $cond = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = (int) $this->app->db()->value('SELECT COUNT(*) FROM users' . $cond, $params);
        $pages = max(1, (int) ceil($total / $per));
        $page = min(max(1, $r->qInt('page')), $pages);
        $users = $this->app->db()->all('SELECT id, username, email, status, inactive_reason, role, registered, last_visit, post_count FROM users'
            . $cond . ' ORDER BY registered DESC, id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per), $params);
        return $this->render($r, 'admin/users.html.twig', [
            'users' => $users, 'q' => $q, 'status' => $status, 'noindex' => true,
            'page' => $page, 'pages' => $pages, 'total' => $total, 'params' => array_filter(['q' => $q, 'status' => $status]),
        ]);
    }

    public function updateUser(Request $r, array $p): Response
    {
        $this->requireAdmin($r);
        $id = (int) $p['id'];
        $db = $this->app->db();
        $u = $db->one('SELECT * FROM users WHERE id = ?', [$id]);
        if ($u === null) {
            $this->notFound();
        }
        $action = $r->p('action');
        switch ($action) {
            case 'activate':
                $db->run("UPDATE users SET status = 'active', inactive_reason = 0 WHERE id = ?", [$id]);
                if ($u['status'] === 'inactive' && $u['email'] !== '') {
                    try {
                        $this->app->mailer()->send((string) $u['email'], 'Your CosmoCoffee account is active',
                            "Hello {$u['username']},\n\nYour CosmoCoffee account has been activated. You can log in at\n" . $this->app->baseUrl() . "/login\n\n-- CosmoCoffee\n");
                    } catch (\Throwable $e) {
                        error_log('Activation mail failed: ' . $e->getMessage());
                    }
                }
                break;
            case 'ban':
                if ($id === $this->app->session->id()) {
                    throw new HttpException(400, 'You cannot ban yourself.');
                }
                $db->run("UPDATE users SET status = 'banned' WHERE id = ?", [$id]);
                $db->run('DELETE FROM login_tokens WHERE user_id = ?', [$id]);
                $db->run('DELETE FROM user_tokens WHERE user_id = ?', [$id]);
                break;
            case 'deactivate':
                $db->run("UPDATE users SET status = 'inactive', inactive_reason = 3 WHERE id = ?", [$id]);
                $db->run('DELETE FROM login_tokens WHERE user_id = ?', [$id]);
                $db->run('DELETE FROM user_tokens WHERE user_id = ?', [$id]);
                break;
            case 'role':
                $role = $r->p('role');
                if (!in_array($role, ['user', 'moderator', 'admin'], true) || $id === $this->app->session->id()) {
                    throw new HttpException(400);
                }
                $db->run('UPDATE users SET role = ? WHERE id = ?', [$role, $id]);
                break;
            case 'delete':
                if ($u['status'] !== 'inactive' || (int) $u['post_count'] > 0) {
                    throw new HttpException(400, 'Only inactive users without posts can be deleted.');
                }
                $db->run('DELETE FROM users WHERE id = ?', [$id]);
                break;
            default:
                throw new HttpException(400);
        }
        return $this->redirect('/admin/users?' . http_build_query(['q' => $r->p('q'), 'status' => $r->p('status')]));
    }

    public function domains(Request $r): Response
    {
        $this->requireAdmin($r);
        if ($r->isPost()) {
            $add = trim($r->p('add'));
            if ($add !== '' && strlen($add) <= 64) {
                $this->app->db()->run('INSERT OR IGNORE INTO valid_domains (pattern) VALUES (?)', [$add]);
            }
            if ($r->pInt('delete') > 0) {
                $this->app->db()->run('DELETE FROM valid_domains WHERE id = ?', [$r->pInt('delete')]);
            }
            return $this->redirect('/admin/domains');
        }
        $test = trim($r->q('test'));
        $result = null;
        if ($test !== '') {
            $result = (new AccountController($this->app))->emailWhitelisted($test);
        }
        return $this->render($r, 'admin/domains.html.twig', [
            'domains' => $this->app->db()->all('SELECT * FROM valid_domains ORDER BY pattern'), 'test' => $test, 'result' => $result, 'noindex' => true,
        ]);
    }

    public function forums(Request $r): Response
    {
        $this->requireAdmin($r);
        $db = $this->app->db();
        if ($r->isPost()) {
            $id = $r->pInt('id');
            $access = $r->p('access');
            if (in_array($access, ['public', 'registered', 'staff'], true)) {
                $db->run('UPDATE forums SET access = ?, in_nav = ?, readonly = ?, position = ? WHERE id = ?',
                    [$access, $r->p('in_nav') !== '' ? 1 : 0, $r->p('readonly') !== '' ? 1 : 0, $r->pInt('position'), $id]);
                $this->app->pageCache()->clear();
            }
            return $this->redirect('/admin/forums');
        }
        return $this->render($r, 'admin/forums.html.twig', ['forums' => $db->all('SELECT * FROM forums ORDER BY in_nav DESC, position, id'), 'noindex' => true]);
    }

    /** Top IPs / user agents / paths over the last 24h from the request log, plus rate-limit hits. */
    public function traffic(Request $r): Response
    {
        $this->requireAdmin($r);
        $now = $this->app->clock->now();
        $since = $now - 86400;
        $ips = $uas = $paths = $statuses = [];
        $total = $hits = 0;
        $ms = [];
        foreach ([gmdate('Y-m-d', $now - 86400), gmdate('Y-m-d', $now)] as $day) {
            $f = $this->app->config['var_dir'] . '/logs/requests-' . $day . '.tsv';
            $h = @fopen($f, 'r');
            if (!$h) {
                continue;
            }
            while (($line = fgets($h)) !== false) {
                $c = explode("\t", rtrim($line, "\n"));
                if (count($c) < 9 || (int) $c[0] < $since) {
                    continue;
                }
                $total++;
                $ips[$c[1]] = ($ips[$c[1]] ?? 0) + 1;
                $path = (string) strtok($c[3], '?');
                $paths[$path] = ($paths[$path] ?? 0) + 1;
                $uas[$c[8]] = ($uas[$c[8]] ?? 0) + 1;
                $statuses[$c[4]] = ($statuses[$c[4]] ?? 0) + 1;
                $hits += $c[5] === 'HIT' ? 1 : 0;
                $ms[] = (int) $c[6];
            }
            fclose($h);
        }
        foreach ([&$ips, &$uas, &$paths] as &$arr) {
            arsort($arr);
            $arr = array_slice($arr, 0, 30, true);
        }
        unset($arr);
        sort($ms);
        $p95 = $ms ? $ms[(int) floor(0.95 * (count($ms) - 1))] : 0;
        ksort($statuses);
        return $this->render($r, 'admin/traffic.html.twig', [
            'total' => $total, 'hits' => $hits, 'p95' => $p95, 'ips' => $ips, 'uas' => $uas, 'paths' => $paths, 'statuses' => $statuses,
            'blocks' => $this->app->rateLimiter()->recentBlocks(), 'noindex' => true,
        ]);
    }
}
