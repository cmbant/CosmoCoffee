<?php
declare(strict_types=1);

/**
 * Import the legacy phpBB MySQL database into a fresh site.db. Idempotent: always builds a new file
 * and atomically replaces the target.
 *
 *   php bin/import_phpbb.php [--config=path] [--out=path] [--mysql=dsn] [--verify] [--sample=path]
 *
 *   --verify       after importing, check counts / rendering / reference text comparison
 *   --sample=path  also write a small scrubbed fixture DB (tests/fixtures/site_sample.db) with test users
 */

use Cosmo\Auth\PasswordHasher;
use Cosmo\Db\Database;
use Cosmo\Db\Migrator;
use Cosmo\Text\BbcodeRenderer;
use Cosmo\Text\LegacyConverter;

require __DIR__ . '/bootstrap.php';
ini_set('memory_limit', '1024M');

$config = cosmo_cli_config($argv);
$out = cosmo_opt($argv, 'out', $config['site_db']);
$dsn = cosmo_opt($argv, 'mysql', 'mysql:host=db;dbname=cosmocoffee;charset=utf8mb4');
$my = new PDO($dsn, cosmo_opt($argv, 'mysql-user', 'cosmo'), cosmo_opt($argv, 'mysql-pass', 'cosmo'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
]);
$t0 = microtime(true);
$importer = new PhpbbImporter($my, dirname(__DIR__) . '/migrations');
$tmp = $out . '.import-' . getmypid();
$importer->run($tmp);
foreach (['', '-wal', '-shm'] as $sfx) {
    @unlink($out . $sfx);
}
rename($tmp, $out);
printf("Imported into %s in %.1fs\n", $out, microtime(true) - $t0);

$status = 0;
if (cosmo_opt($argv, 'verify')) {
    $status = $importer->verify(new Database($out)) ? 0 : 1;
}
if (($sample = cosmo_opt($argv, 'sample')) !== null) {
    $arxivSample = dirname(__DIR__) . '/tests/fixtures/arxiv_sample.db';
    $importer->makeSample($out, $sample === '1' ? dirname(__DIR__) . '/tests/fixtures/site_sample.db' : $sample, $arxivSample);
}
exit($status);

final class PhpbbImporter
{
    private Database $db;
    private BbcodeRenderer $renderer;
    /** @var array<int,true> */
    private array $userIds = [];
    /** @var array<int,string> */
    private array $usernames = [];
    private array $stats = [];

    /** Forums shown in navigation; other forums are imported read-only (except paper discussions). */
    public const NAV_FORUMS = [11 => 1, 8 => 2, 9 => 3];

    public function __construct(private PDO $my, private string $migrations)
    {
        $this->renderer = new BbcodeRenderer();
    }

    private function log(string $m): void
    {
        fwrite(STDERR, $m . "\n");
    }

    public function run(string $path): void
    {
        @unlink($path);
        $this->db = new Database($path);
        (new Migrator($this->db, $this->migrations))->migrate();
        $this->db->exec('PRAGMA foreign_keys = OFF');
        $this->db->tx(function () {
            $this->settings();
            $this->users();
            $this->forums();
            $this->papers();
            $this->topicsAndPosts();
            $this->watches();
            $this->arxivTables();
            $this->recount();
        });
        $this->db->exec('PRAGMA foreign_keys = ON');
        $bad = $this->db->all('PRAGMA foreign_key_check');
        if ($bad) {
            throw new RuntimeException('Foreign key violations: ' . json_encode(array_slice($bad, 0, 5)));
        }
        $this->db->exec("INSERT INTO posts_fts(posts_fts) VALUES ('optimize')");
        $this->db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $this->db->exec('PRAGMA journal_mode = DELETE');
        unset($this->db); // close before the file is renamed
        foreach ($this->stats as $k => $v) {
            $this->log(sprintf('  %-22s %d', $k, $v));
        }
    }

    private function q(string $sql, array $p = []): array
    {
        $st = $this->my->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    }

    private function settings(): void
    {
        foreach ($this->q("SELECT config_name, config_value FROM phpbb_config WHERE config_name IN ('default_arxives','default_arxiv_keys','arxiv_new_date')") as $r) {
            $this->db->run('INSERT INTO settings (name, value) VALUES (?, ?)', [$r['config_name'], $r['config_value']]);
        }
        foreach ($this->q('SELECT valid_domain FROM VALID_DOMAINS') as $r) {
            $this->db->run('INSERT OR IGNORE INTO valid_domains (pattern) VALUES (?)', [trim((string) $r['valid_domain'])]);
        }
    }

    private function users(): void
    {
        $roles = [];
        foreach ($this->q("SELECT ug.user_id, g.group_name FROM phpbb_user_group ug JOIN phpbb_groups g ON g.group_id = ug.group_id
                           WHERE g.group_name IN ('ADMINISTRATORS','GLOBAL_MODERATORS') AND ug.user_pending = 0") as $r) {
            $roles[(int) $r['user_id']] = ($roles[(int) $r['user_id']] ?? '') === 'admin' || $r['group_name'] === 'ADMINISTRATORS' ? 'admin' : 'moderator';
        }
        $banned = [];
        foreach ($this->q('SELECT ban_userid FROM phpbb_banlist WHERE ban_userid <> 0 AND ban_exclude = 0 AND (ban_end = 0 OR ban_end > UNIX_TIMESTAMP())') as $r) {
            $banned[(int) $r['ban_userid']] = true;
        }
        $now = time();
        $seenClean = [];
        foreach ($this->q('SELECT * FROM phpbb_users WHERE user_type <> 2 AND user_id > 1 ORDER BY user_id') as $u) {
            $id = (int) $u['user_id'];
            $name = html_entity_decode((string) $u['username'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $clean = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
            if (isset($seenClean[$clean])) {
                $clean .= '#' . $id; // phpBB's cleaning differs slightly; keep both accounts reachable by email
                $this->stats['username clashes'] = ($this->stats['username clashes'] ?? 0) + 1;
            }
            $seenClean[$clean] = true;
            $status = isset($banned[$id]) ? 'banned' : ((int) $u['user_type'] === 1 ? 'inactive' : 'active');
            $role = (int) $u['user_type'] === 3 ? 'admin' : ($roles[$id] ?? 'user');
            $sig = $u['user_sig'] !== '' ? LegacyConverter::toBbcode((string) $u['user_sig']) : '';
            $email = (string) $u['user_email'];
            $this->db->run('INSERT INTO users (id, username, username_clean, email, email_clean, password_hash, status, inactive_reason, role,
                registered, last_visit, post_count, signature, signature_html, timezone, accept_date) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
                $id, $name, $clean, $email, mb_strtolower($email), (string) $u['user_password'], $status,
                $status === 'inactive' ? (int) $u['user_inactive_reason'] : 0, $role, (int) $u['user_regdate'],
                max((int) $u['user_lastvisit'], (int) $u['user_last_active']), (int) $u['user_posts'], $sig,
                $sig !== '' ? $this->renderer->render($sig) : '', (string) $u['user_timezone'], (int) $u['user_accept_date'],
            ]);
            $this->userIds[$id] = true;
            $this->usernames[$id] = $name;
            if ($u['reset_token'] !== '' && (int) $u['reset_token_expiration'] > $now) {
                $this->db->run("INSERT INTO user_tokens (user_id, purpose, token_hash, created, expires) VALUES (?, 'reset', ?, ?, ?)",
                    [$id, hash('sha256', (string) $u['reset_token']), $now, (int) $u['reset_token_expiration']]);
            }
            if ($status === 'inactive' && $u['user_actkey'] !== '' && in_array((int) $u['user_inactive_reason'], [1, 2], true)) {
                $exp = (int) $u['user_actkey_expiration'] > 0 ? (int) $u['user_actkey_expiration'] : $now + 30 * 86400;
                if ($exp > $now) {
                    $this->db->run("INSERT INTO user_tokens (user_id, purpose, token_hash, created, expires) VALUES (?, 'activate', ?, ?, ?)",
                        [$id, hash('sha256', (string) $u['user_actkey']), $now, $exp]);
                }
            }
            $this->stats['users']  = ($this->stats['users'] ?? 0) + 1;
        }
        foreach ($this->q('SELECT * FROM phpbb_profile_fields_data') as $p) {
            if (!isset($this->userIds[(int) $p['user_id']])) {
                continue;
            }
            $mirror = (string) $p['pf_user_mirror'];
            $this->db->run('INSERT INTO user_profile (user_id, arxives, keywords, mirror, interests, occupation, location, website) VALUES (?,?,?,?,?,?,?,?)', [
                (int) $p['user_id'], trim((string) $p['pf_user_arxives']), trim((string) $p['pf_user_keywords']),
                preg_match('/arxiv\.org$/', $mirror) ? $mirror : '',
                html_entity_decode((string) $p['pf_phpbb_interests'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                html_entity_decode((string) $p['pf_phpbb_occupation'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                html_entity_decode((string) $p['pf_phpbb_location'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                (string) $p['pf_phpbb_website'],
            ]);
        }
        $this->db->run('INSERT INTO user_profile (user_id) SELECT id FROM users WHERE id NOT IN (SELECT user_id FROM user_profile)');
        // Persistent logins ("remember me"): key_id = md5(raw cookie key).
        foreach ($this->q('SELECT * FROM phpbb_sessions_keys') as $k) {
            if (!isset($this->userIds[(int) $k['user_id']])) {
                continue;
            }
            $this->db->run('INSERT INTO login_tokens (selector, validator_hash, user_id, created, last_used, expires, persistent, ip, legacy)
                            VALUES (?,?,?,?,?,?,1,?,1)', [
                'legacy-' . $k['key_id'], (string) $k['key_id'], (int) $k['user_id'], (int) $k['last_login'], (int) $k['last_login'],
                (int) $k['last_login'] + 400 * 86400, (string) $k['last_ip'],
            ]);
            $this->stats['legacy login keys'] = ($this->stats['legacy login keys'] ?? 0) + 1;
        }
    }

    /** Forum access from the phpBB ACL: GUESTS can read -> public; REGISTERED -> registered; else staff. */
    private function forums(): void
    {
        $readers = [];
        $rows = $this->q("SELECT g.group_name, a.forum_id FROM phpbb_acl_groups a JOIN phpbb_groups g ON g.group_id = a.group_id
            LEFT JOIN phpbb_acl_roles_data rd ON rd.role_id = a.auth_role_id
            LEFT JOIN phpbb_acl_options o1 ON o1.auth_option_id = rd.auth_option_id
            LEFT JOIN phpbb_acl_options o2 ON o2.auth_option_id = a.auth_option_id
            WHERE g.group_name IN ('GUESTS','REGISTERED') AND ((o1.auth_option = 'f_read' AND rd.auth_setting = 1) OR (o2.auth_option = 'f_read' AND a.auth_setting = 1))");
        foreach ($rows as $r) {
            $readers[(int) $r['forum_id']][$r['group_name']] = true;
        }
        foreach ($this->q('SELECT * FROM phpbb_forums WHERE forum_type = 1 ORDER BY left_id') as $f) {
            $id = (int) $f['forum_id'];
            $access = isset($readers[$id]['GUESTS']) ? 'public' : (isset($readers[$id]['REGISTERED']) ? 'registered' : 'staff');
            $desc = LegacyConverter::toBbcode((string) $f['forum_desc']);
            $this->db->run('INSERT INTO forums (id, name, description, description_html, position, in_nav, access, readonly) VALUES (?,?,?,?,?,?,?,?)', [
                $id, html_entity_decode((string) $f['forum_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $desc, $this->renderer->render($desc),
                self::NAV_FORUMS[$id] ?? 100 + (int) $f['left_id'], isset(self::NAV_FORUMS[$id]) ? 1 : 0, $access,
                isset(self::NAV_FORUMS[$id]) ? 0 : 1,
            ]);
            $this->stats['forums'] = ($this->stats['forums'] ?? 0) + 1;
        }
    }

    private function papers(): void
    {
        foreach ($this->q('SELECT * FROM phpbb_papers') as $p) {
            $dec = static fn ($s) => html_entity_decode(trim((string) $s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $this->db->run('INSERT OR IGNORE INTO papers (id, arxiv_tag, title, authors, url, comments, abstract) VALUES (?,?,?,?,?,?,?)', [
                (int) $p['paper_id'], trim((string) $p['arxiv_tag']), $dec($p['paper_title']), $dec($p['paper_authors']),
                (string) $p['paper_url'], $dec($p['paper_comments']), $dec($p['paper_abstract']),
            ]);
        }
    }

    private function topicsAndPosts(): void
    {
        $forums = array_map('intval', $this->db->column('SELECT id FROM forums'));
        $paperIds = array_flip(array_map('intval', $this->db->column('SELECT id FROM papers')));
        $topicIds = [];
        foreach ($this->q('SELECT * FROM phpbb_topics WHERE topic_moved_id = 0 ORDER BY topic_id') as $t) {
            if (!in_array((int) $t['forum_id'], $forums, true)) {
                continue;
            }
            $pid = (int) $t['paper_id'];
            $this->db->run('INSERT INTO topics (id, forum_id, title, author_id, author_name, created, first_post_id, last_post_id, last_post_time,
                last_poster_id, last_poster_name, reply_count, views, locked, sticky, visible, paper_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
                (int) $t['topic_id'], (int) $t['forum_id'], html_entity_decode((string) $t['topic_title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                (int) $t['topic_poster'], html_entity_decode((string) $t['topic_first_poster_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                (int) $t['topic_time'], (int) $t['topic_first_post_id'], (int) $t['topic_last_post_id'], (int) $t['topic_last_post_time'],
                (int) $t['topic_last_poster_id'], html_entity_decode((string) $t['topic_last_poster_name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                max(0, (int) $t['topic_posts_approved'] - 1), (int) $t['topic_views'], (int) $t['topic_status'] === 1 ? 1 : 0,
                (int) $t['topic_type'] > 0 ? 1 : 0, (int) $t['topic_visibility'] === 1 ? 1 : 0,
                $pid > 0 && isset($paperIds[$pid]) ? $pid : null,
            ]);
            $topicIds[(int) $t['topic_id']] = true;
            $this->stats['topics'] = ($this->stats['topics'] ?? 0) + 1;
        }

        $attachments = [];
        foreach ($this->q('SELECT * FROM phpbb_attachments WHERE is_orphan = 0 AND in_message = 0 ORDER BY attach_id') as $a) {
            $attachments[(int) $a['post_msg_id']][] = $a;
        }
        $st = $this->my->query('SELECT * FROM phpbb_posts ORDER BY post_id');
        $renderErrors = 0;
        while ($p = $st->fetch()) {
            $tid = (int) $p['topic_id'];
            if (!isset($topicIds[$tid])) {
                continue;
            }
            $postId = (int) $p['post_id'];
            $source = LegacyConverter::toBbcode((string) $p['post_text']);
            $atts = [];
            foreach (array_reverse($attachments[$postId] ?? []) as $a) { // newest first, as phpBB numbers [attachment=N]
                $this->db->run('INSERT INTO attachments (id, post_id, topic_id, poster_id, physical_filename, real_filename, mimetype, filesize, filetime, comment, download_count)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?)', [
                    (int) $a['attach_id'], $postId, $tid, (int) $a['poster_id'], (string) $a['physical_filename'],
                    html_entity_decode((string) $a['real_filename'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), (string) $a['mimetype'],
                    (int) $a['filesize'], (int) $a['filetime'], html_entity_decode((string) $a['attach_comment'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    (int) $a['download_count'],
                ]);
                $atts[] = ['id' => (int) $a['attach_id'], 'filename' => html_entity_decode((string) $a['real_filename'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'mimetype' => (string) $a['mimetype'], 'filesize' => (int) $a['filesize'],
                    'comment' => html_entity_decode((string) $a['attach_comment'], ENT_QUOTES | ENT_HTML5, 'UTF-8')];
                $this->stats['attachments'] = ($this->stats['attachments'] ?? 0) + 1;
            }
            try {
                $html = $this->renderer->render($source, $atts);
            } catch (Throwable $e) {
                $renderErrors++;
                $html = '<p>' . htmlspecialchars($source) . '</p>';
                $this->log("  render error post $postId: " . $e->getMessage());
            }
            $authorId = (int) $p['poster_id'];
            $author = $this->usernames[$authorId] ?? html_entity_decode((string) ($p['post_username'] ?: 'Guest'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $subject = html_entity_decode((string) $p['post_subject'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $visible = (int) $p['post_visibility'] === 1 ? 1 : 0;
            $this->db->run('INSERT INTO posts (id, topic_id, forum_id, author_id, author_name, created, subject, body_source, body_html, edited, edit_count,
                edit_user_id, visible, ip) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
                $postId, $tid, (int) $p['forum_id'], $authorId, $author, (int) $p['post_time'], $subject, $source, $html,
                (int) $p['post_edit_time'], (int) $p['post_edit_count'], (int) $p['post_edit_user'], $visible, (string) $p['poster_ip'],
            ]);
            if ($visible) {
                $this->db->run('INSERT INTO posts_fts (rowid, subject, body) VALUES (?, ?, ?)', [$postId, $subject, Cosmo\Forum\ForumService::plainText($source)]);
            }
            $this->stats['posts'] = ($this->stats['posts'] ?? 0) + 1;
        }
        $this->stats['render errors'] = $renderErrors;
    }

    private function watches(): void
    {
        foreach ($this->q('SELECT * FROM phpbb_topics_watch') as $w) {
            if (isset($this->userIds[(int) $w['user_id']])) {
                $this->db->run('INSERT OR IGNORE INTO topic_watch (user_id, topic_id, notified) SELECT ?, id, ? FROM topics WHERE id = ?',
                    [(int) $w['user_id'], (int) $w['notify_status'] ? 1 : 0, (int) $w['topic_id']]);
            }
        }
        foreach ($this->q('SELECT * FROM phpbb_forums_watch') as $w) {
            if (isset($this->userIds[(int) $w['user_id']])) {
                $this->db->run('INSERT OR IGNORE INTO forum_watch (user_id, forum_id, notified) SELECT ?, id, ? FROM forums WHERE id = ?',
                    [(int) $w['user_id'], (int) $w['notify_status'] ? 1 : 0, (int) $w['forum_id']]);
            }
        }
        $this->stats['topic watches'] = (int) $this->db->value('SELECT COUNT(*) FROM topic_watch');
    }

    private function arxivTables(): void
    {
        foreach ($this->q('SELECT * FROM journal_clubs ORDER BY club_id') as $c) {
            $name = html_entity_decode(trim((string) $c['name']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($this->db->value('SELECT 1 FROM journal_clubs WHERE name = ? COLLATE NOCASE', [$name])) {
                $name .= ' (' . $c['club_id'] . ')';
            }
            $this->db->run('INSERT INTO journal_clubs (id, name, description, shortname) VALUES (?,?,?,?)', [
                (int) $c['club_id'], $name, html_entity_decode((string) $c['description'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                html_entity_decode((string) $c['shortname'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ]);
        }
        foreach ($this->q('SELECT * FROM club_members') as $m) {
            if (isset($this->userIds[(int) $m['user_id']])) {
                $this->db->run('INSERT OR IGNORE INTO club_members (club_id, user_id, manager) SELECT id, ?, ? FROM journal_clubs WHERE id = ?',
                    [(int) $m['user_id'], (int) $m['manager'] ? 1 : 0, (int) $m['club_id']]);
            }
        }
        foreach ($this->q('SELECT * FROM club_paper_status') as $s) {
            $this->db->run('INSERT OR REPLACE INTO club_paper_status (club_id, arxiv_tag, status) SELECT id, ?, ? FROM journal_clubs WHERE id = ?',
                [trim((string) $s['arxiv_tag']), (int) $s['status'], (int) $s['club_id']]);
        }
        $skipped = 0;
        foreach ($this->q('SELECT b.*, UNIX_TIMESTAMP(b.bookmarked_date) AS bts FROM bookmarks b ORDER BY bookmark_id') as $b) {
            $uid = (int) $b['user_id'];
            if (!isset($this->userIds[$uid])) {
                $skipped++;
                continue;
            }
            $ins = $this->db->run('INSERT OR IGNORE INTO bookmarks (id, user_id, arxiv_tag, note, club_id, bookmarked_at, paper_date) VALUES (?,?,?,?,?,?,?)', [
                (int) $b['bookmark_id'], $uid, trim((string) $b['arxiv_tag']), html_entity_decode((string) $b['note'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                (int) $b['club_id'], (int) $b['bts'], (string) ($b['paper_date'] ?? ''),
            ]);
            if ($ins->rowCount() === 0) {
                $skipped++; // duplicate (user, paper): keep the first
            }
        }
        $this->stats['bookmarks'] = (int) $this->db->value('SELECT COUNT(*) FROM bookmarks');
        $this->stats['bookmarks skipped'] = $skipped;
        foreach ($this->q('SELECT * FROM bookmark_tags ORDER BY tag_id') as $t) {
            if (isset($this->userIds[(int) $t['user_id']])) {
                $this->db->run('INSERT OR IGNORE INTO bookmark_tags (id, user_id, tag) VALUES (?,?,?)', [(int) $t['tag_id'], (int) $t['user_id'], trim((string) $t['tag'])]);
            }
        }
        foreach ($this->q('SELECT * FROM paper_bookmark_tags') as $l) {
            // Only link a tag to a bookmark of the same user.
            $this->db->run('INSERT OR IGNORE INTO bookmark_tag_links (bookmark_id, tag_id)
                SELECT b.id, t.id FROM bookmarks b JOIN bookmark_tags t ON t.user_id = b.user_id WHERE b.id = ? AND t.id = ?', [(int) $l['bookmark_id'], (int) $l['tag_id']]);
        }
        $this->stats['bookmark tag links'] = (int) $this->db->value('SELECT COUNT(*) FROM bookmark_tag_links');
        $this->stats['clubs'] = (int) $this->db->value('SELECT COUNT(*) FROM journal_clubs');
    }

    private function recount(): void
    {
        $this->db->exec('UPDATE topics SET reply_count = MAX(0, (SELECT COUNT(*) FROM posts WHERE topic_id = topics.id AND visible = 1) - 1)');
        $this->db->exec('UPDATE forums SET
            topic_count = (SELECT COUNT(*) FROM topics WHERE forum_id = forums.id AND visible = 1),
            post_count = (SELECT COUNT(*) FROM posts p JOIN topics t ON t.id = p.topic_id WHERE p.forum_id = forums.id AND p.visible = 1 AND t.visible = 1),
            last_post_id = COALESCE((SELECT MAX(p.id) FROM posts p JOIN topics t ON t.id = p.topic_id WHERE p.forum_id = forums.id AND p.visible = 1 AND t.visible = 1), 0)');
    }

    // ------------------------------------------------------------------ --verify

    public function verify(Database $db): bool
    {
        $ok = true;
        $check = function (string $what, int $legacy, int $new, bool $exact = true) use (&$ok) {
            $pass = $exact ? $legacy === $new : $new <= $legacy && $new >= $legacy * 0.99;
            printf("  %-4s %-28s legacy=%-7d new=%d\n", $pass ? 'ok' : 'FAIL', $what, $legacy, $new);
            $ok = $ok && $pass;
        };
        $one = fn (string $sql) => (int) $this->my->query($sql)->fetchColumn();
        echo "Verify:\n";
        $check('users (excl. bots/anon)', $one('SELECT COUNT(*) FROM phpbb_users WHERE user_type <> 2 AND user_id > 1'), (int) $db->value('SELECT COUNT(*) FROM users'));
        $check('topics', $one('SELECT COUNT(*) FROM phpbb_topics t JOIN phpbb_forums f USING(forum_id) WHERE topic_moved_id = 0 AND f.forum_type = 1'), (int) $db->value('SELECT COUNT(*) FROM topics'));
        $check('posts', $one('SELECT COUNT(*) FROM phpbb_posts p JOIN phpbb_topics t USING(topic_id) JOIN phpbb_forums f ON f.forum_id = t.forum_id WHERE t.topic_moved_id = 0 AND f.forum_type = 1'), (int) $db->value('SELECT COUNT(*) FROM posts'));
        $check('attachments', $one('SELECT COUNT(*) FROM phpbb_attachments WHERE is_orphan = 0 AND in_message = 0'), (int) $db->value('SELECT COUNT(*) FROM attachments'));
        $check('bookmarks (dedup, valid users)', $one('SELECT COUNT(*) FROM (SELECT b.user_id, b.arxiv_tag FROM bookmarks b JOIN phpbb_users u USING(user_id) WHERE u.user_type <> 2 GROUP BY 1, 2) x'), (int) $db->value('SELECT COUNT(*) FROM bookmarks'));
        $check('bookmark tags', $one('SELECT COUNT(*) FROM bookmark_tags b JOIN phpbb_users u USING(user_id) WHERE u.user_type <> 2'), (int) $db->value('SELECT COUNT(*) FROM bookmark_tags'));
        $check('bookmark tag links', $one('SELECT COUNT(*) FROM paper_bookmark_tags'), (int) $db->value('SELECT COUNT(*) FROM bookmark_tag_links'), false);
        $check('journal clubs', $one('SELECT COUNT(*) FROM journal_clubs'), (int) $db->value('SELECT COUNT(*) FROM journal_clubs'));
        $check('club members', $one('SELECT COUNT(*) FROM club_members c JOIN phpbb_users u USING(user_id) JOIN journal_clubs j USING(club_id) WHERE u.user_type <> 2'), (int) $db->value('SELECT COUNT(*) FROM club_members'));
        $check('club paper status', $one('SELECT COUNT(*) FROM (SELECT DISTINCT s.club_id, TRIM(s.arxiv_tag) FROM club_paper_status s JOIN journal_clubs j USING(club_id)) x'), (int) $db->value('SELECT COUNT(*) FROM club_paper_status'));
        $check('valid domains', $one('SELECT COUNT(DISTINCT TRIM(valid_domain)) FROM VALID_DOMAINS'), (int) $db->value('SELECT COUNT(*) FROM valid_domains'));
        $check('topic watches', $one('SELECT COUNT(*) FROM phpbb_topics_watch w JOIN phpbb_users u USING(user_id) JOIN phpbb_topics t USING(topic_id) WHERE u.user_type <> 2 AND t.topic_moved_id = 0'), (int) $db->value('SELECT COUNT(*) FROM topic_watch'));
        $check('legacy login keys', $one('SELECT COUNT(*) FROM phpbb_sessions_keys k JOIN phpbb_users u USING(user_id) WHERE u.user_type <> 2'), (int) $db->value('SELECT COUNT(*) FROM login_tokens WHERE legacy = 1'));

        // Referential integrity of the arXiv tables.
        $orphans = (int) $db->value('SELECT COUNT(*) FROM bookmark_tag_links l LEFT JOIN bookmarks b ON b.id = l.bookmark_id WHERE b.id IS NULL');
        printf("  %-4s %-28s %d\n", $orphans === 0 ? 'ok' : 'FAIL', 'orphan tag links', $orphans);
        $ok = $ok && $orphans === 0;
        $badClub = (int) $db->value('SELECT COUNT(*) FROM bookmarks WHERE club_id <> 0 AND club_id NOT IN (SELECT id FROM journal_clubs)');
        printf("  %-4s %-28s %d\n", 'info', 'bookmarks w/ deleted club', $badClub);
        $staff = $db->column("SELECT id FROM forums WHERE access = 'staff' ORDER BY id");
        printf("  %-4s %-28s %s\n", $staff === [17, 29] ? 'ok' : 'FAIL', 'staff-only forums', implode(',', $staff));
        $ok = $ok && $staff === [17, 29];

        // Every post renders without error/warning, and its text matches s9e's rendering of the legacy XML.
        $diffs = 0;
        $errors = 0;
        $n = 0;
        $examples = [];
        set_error_handler(static function (int $no, string $msg) {
            throw new ErrorException($msg, 0, $no);
        });
        $legacy = [];
        foreach ($this->my->query('SELECT post_id, post_text FROM phpbb_posts') as $r) {
            $legacy[(int) $r['post_id']] = (string) $r['post_text'];
        }
        foreach ($db->all('SELECT id, body_source FROM posts') as $p) {
            $n++;
            try {
                $ours = $this->renderer->render((string) $p['body_source']);
                if (class_exists(Cosmo\Text\ReferenceComparer::class) && isset($legacy[(int) $p['id']])) {
                    $a = Cosmo\Text\ReferenceComparer::textOf(Cosmo\Text\ReferenceComparer::referenceHtml($legacy[(int) $p['id']]));
                    $b = Cosmo\Text\ReferenceComparer::textOf($ours);
                    if (Cosmo\Text\ReferenceComparer::firstDifference($a, $b) !== null) {
                        $diffs++;
                        if (count($examples) < 5) {
                            $examples[] = $p['id'];
                        }
                    }
                }
            } catch (Throwable $e) {
                $errors++;
                echo "  render error post {$p['id']}: {$e->getMessage()}\n";
            }
        }
        restore_error_handler();
        printf("  %-4s %-28s %d posts, %d errors, %d text differences vs s9e%s\n", $errors === 0 ? 'ok' : 'FAIL', 'rendering', $n, $errors, $diffs,
            $examples ? ' (e.g. posts ' . implode(', ', $examples) . ')' : '');
        $ok = $ok && $errors === 0;

        // Sampled known-password logins only make sense against fixtures; check hash formats instead.
        $hasher = new PasswordHasher();
        $unknown = 0;
        foreach ($db->column("SELECT password_hash FROM users WHERE password_hash <> ''") as $h) {
            if (!preg_match('/^\$(2y|argon2id|argon2i|H|P|CP|H\\\\2y)\$/', (string) $h)) {
                $unknown++;
            }
        }
        printf("  %-4s %-28s %d\n", $unknown === 0 ? 'ok' : 'warn', 'unknown hash formats', $unknown);
        unset($hasher);
        echo $ok ? "VERIFY PASSED\n" : "VERIFY FAILED\n";
        return $ok;
    }

    // ------------------------------------------------------------------ --sample

    /**
     * Small scrubbed fixture: a few topics per forum (incl. staff-only), posts covering BBCode cases,
     * bookmarks/clubs referencing papers in arxiv_sample.db, plus synthetic test users with known passwords.
     */
    public function makeSample(string $full, string $dest, string $arxivSample): void
    {
        $tmp = $dest . '.tmp';
        @unlink($tmp);
        copy($full, $tmp);
        $db = new Database($tmp);
        $db->exec('PRAGMA foreign_keys = OFF');
        $db->exec('ATTACH ' . $db->pdo->quote($arxivSample) . ' AS ax');
        $db->tx(function () use ($db) {
            // Topics: latest 3 per forum, plus topics with interesting markup.
            $db->exec('CREATE TEMP TABLE keep_topics (id INTEGER PRIMARY KEY)');
            foreach ($db->column('SELECT id FROM forums') as $fid) {
                $db->run('INSERT OR IGNORE INTO keep_topics SELECT id FROM topics WHERE forum_id = ? AND reply_count < 15 ORDER BY last_post_time DESC LIMIT 3', [$fid]);
            }
            foreach (['%[code%$%', '%[latex]%', '%[attachment=%', '%[quote=%', '%[list%', '%[img]%', '%[color=%', '%[size=%', '%$$%', '%\\\\[%'] as $like) {
                $db->run('INSERT OR IGNORE INTO keep_topics SELECT topic_id FROM posts WHERE body_source LIKE ? AND forum_id IN (8,9,11) ORDER BY id DESC LIMIT 1', [$like]);
            }
            $db->exec('INSERT OR IGNORE INTO keep_topics SELECT id FROM topics WHERE paper_id IS NOT NULL ORDER BY id DESC LIMIT 2');
            $db->exec('DELETE FROM topics WHERE id NOT IN (SELECT id FROM keep_topics)');
            $db->exec('DELETE FROM posts WHERE topic_id NOT IN (SELECT id FROM keep_topics)');
            $db->exec('DELETE FROM attachments WHERE post_id NOT IN (SELECT id FROM posts)');
            $db->exec('DELETE FROM posts_fts WHERE rowid NOT IN (SELECT id FROM posts)');
            $db->exec('DELETE FROM papers WHERE id NOT IN (SELECT paper_id FROM topics WHERE paper_id IS NOT NULL)');
            // Bookmarks only for papers in the arXiv sample, from at most 3 clubs + 15 users.
            $db->exec('DELETE FROM bookmarks WHERE arxiv_tag NOT IN (SELECT arxiv_tag FROM ax.ARXIV_NEW)');
            $db->exec('CREATE TEMP TABLE keep_clubs AS SELECT club_id AS id FROM bookmarks WHERE club_id > 0 GROUP BY club_id ORDER BY COUNT(*) DESC LIMIT 3');
            $db->exec('CREATE TEMP TABLE keep_users (id INTEGER PRIMARY KEY)');
            $db->exec('INSERT OR IGNORE INTO keep_users SELECT user_id FROM bookmarks GROUP BY user_id ORDER BY COUNT(*) DESC LIMIT 12');
            $db->exec('INSERT OR IGNORE INTO keep_users SELECT user_id FROM club_members WHERE club_id IN (SELECT id FROM keep_clubs)');
            $db->exec('INSERT OR IGNORE INTO keep_users SELECT author_id FROM posts');
            $db->exec('DELETE FROM users WHERE id NOT IN (SELECT id FROM keep_users)');
            $db->exec('DELETE FROM journal_clubs WHERE id NOT IN (SELECT id FROM keep_clubs)');
            foreach (['user_profile', 'login_tokens', 'user_tokens', 'topic_watch', 'forum_watch', 'club_members', 'bookmarks', 'bookmark_tags'] as $t) {
                $db->exec("DELETE FROM $t WHERE user_id NOT IN (SELECT id FROM users)");
            }
            $db->exec('DELETE FROM club_members WHERE club_id NOT IN (SELECT id FROM journal_clubs)');
            $db->exec('DELETE FROM club_paper_status WHERE club_id NOT IN (SELECT id FROM journal_clubs) OR arxiv_tag NOT IN (SELECT arxiv_tag FROM bookmarks)');
            $db->exec('UPDATE bookmarks SET club_id = 0 WHERE club_id NOT IN (SELECT id FROM journal_clubs)');
            $db->exec('DELETE FROM bookmark_tag_links WHERE bookmark_id NOT IN (SELECT id FROM bookmarks) OR tag_id NOT IN (SELECT id FROM bookmark_tags)');
            $db->exec('DELETE FROM topic_watch WHERE topic_id NOT IN (SELECT id FROM topics)');
            // Scrub personal data.
            $db->exec("UPDATE users SET email = 'user' || id || '@example.com', email_clean = 'user' || id || '@example.com', password_hash = '', last_visit = 0");
            $db->exec("UPDATE posts SET ip = ''");
            // Non-public forums: never commit their real content.
            $db->exec("UPDATE posts SET subject = 'Private test post ' || id, body_source = 'Private test post ' || id || ' with [b]bold[/b] text.',
                       body_html = 'Private test post ' || id || ' with <b>bold</b> text.' WHERE forum_id IN (SELECT id FROM forums WHERE access <> 'public')");
            $db->exec("UPDATE topics SET title = 'Private test topic ' || id, author_name = 'Someone', last_poster_name = 'Someone'
                       WHERE forum_id IN (SELECT id FROM forums WHERE access <> 'public')");
            $db->exec("UPDATE posts SET author_name = 'Someone' WHERE forum_id IN (SELECT id FROM forums WHERE access <> 'public')");
            $db->exec("UPDATE papers SET abstract = '', comments = ''");
            $db->exec("UPDATE users SET signature = '', signature_html = '' WHERE signature LIKE '%@%'");
            $db->exec("UPDATE user_profile SET location = '', occupation = '', website = ''");
            $db->exec("UPDATE login_tokens SET ip = '', user_agent = ''");
            $db->exec("UPDATE bookmarks SET note = CASE WHEN note <> '' THEN 'Sample note ' || id ELSE '' END");
            $db->exec('DELETE FROM user_tokens');
            $db->exec('DELETE FROM login_tokens');
            $db->exec("DELETE FROM valid_domains WHERE pattern NOT IN ('*.ac.uk', '*cern.ch', '*.edu')");
            $db->exec("INSERT OR IGNORE INTO valid_domains (pattern) VALUES ('*.ac.uk'), ('*.edu'), ('*@example.ac.uk')");
            $this->addTestUsers($db);
        });
        $db->exec('DETACH ax');
        $this->recountDb($db);
        $db->exec("INSERT INTO posts_fts(posts_fts) VALUES ('rebuild')");
        $db->exec('PRAGMA foreign_keys = ON');
        @unlink($dest);
        $db->exec('VACUUM INTO ' . $db->pdo->quote($dest));
        unset($db);
        foreach (['', '-wal', '-shm'] as $sfx) {
            @unlink($tmp . $sfx);
        }
        printf("Sample written to %s (%d KB)\n", $dest, (int) (filesize($dest) / 1024));
    }

    private function recountDb(Database $db): void
    {
        $db->exec('UPDATE topics SET reply_count = MAX(0, (SELECT COUNT(*) FROM posts WHERE topic_id = topics.id AND visible = 1) - 1)');
        $db->exec('UPDATE forums SET topic_count = (SELECT COUNT(*) FROM topics WHERE forum_id = forums.id AND visible = 1),
            post_count = (SELECT COUNT(*) FROM posts WHERE forum_id = forums.id AND visible = 1),
            last_post_id = COALESCE((SELECT MAX(id) FROM posts WHERE forum_id = forums.id AND visible = 1), 0)');
    }

    /** Synthetic users with password "correct horse battery" (ids 900001+). */
    private function addTestUsers(Database $db): void
    {
        $pw = 'correct horse battery';
        $now = 1785000000;
        $users = [
            [900001, 'Test Admin', 'admin', 'active', password_hash($pw, PASSWORD_BCRYPT)],
            [900002, 'Test Moderator', 'moderator', 'active', password_hash($pw, PASSWORD_BCRYPT)],
            [900003, 'Test User', 'user', 'active', password_hash($pw, PASSWORD_BCRYPT)],
            [900004, 'Test Argon', 'user', 'active', password_hash($pw, PASSWORD_ARGON2ID)],
            [900005, 'Test Phpass', 'user', 'active', self::phpassHash($pw)],
            [900006, 'Test Combined', 'user', 'active', self::combinedHash($pw)],
            [900007, 'Test Inactive', 'user', 'inactive', password_hash($pw, PASSWORD_BCRYPT)],
            [900008, 'Test Banned', 'user', 'banned', password_hash($pw, PASSWORD_BCRYPT)],
            [900009, 'Test NoHash', 'user', 'active', ''],
            [900010, 'Test CP', 'user', 'active', '$CP$' . self::phpassHash($pw)],
        ];
        foreach ($users as [$id, $name, $role, $status, $hash]) {
            $email = strtolower(str_replace(' ', '.', $name)) . '@example.ac.uk';
            $db->run('INSERT INTO users (id, username, username_clean, email, email_clean, password_hash, status, inactive_reason, role, registered, last_visit)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$id, $name, mb_strtolower($name), $email, $email, $hash, $status, $status === 'inactive' ? 1 : 0, $role, $now, $now]);
            $db->run('INSERT INTO user_profile (user_id) VALUES (?)', [$id]);
        }
        $db->run("UPDATE user_profile SET arxives = 'astro-ph,gr-qc', keywords = 'cosm[oi], dark (matter|energy), CMB, -review' WHERE user_id = 900003");
        // Legacy phpBB persistent login for Test User: cookies phpbb3_p5d3a_u=900003, phpbb3_p5d3a_k=legacykey0123456789
        $db->run("INSERT INTO login_tokens (selector, validator_hash, user_id, created, last_used, expires, persistent, legacy)
                  VALUES ('legacy-test', ?, 900003, ?, ?, ?, 1, 1)", [md5('legacykey0123456789'), $now, $now, $now + 400 * 86400]);
        // Legacy reset token for Test Phpass: /app.php/user/reset_password?u=900005&token=legacyresettoken
        $db->run("INSERT INTO user_tokens (user_id, purpose, token_hash, created, expires) VALUES (900005, 'reset', ?, ?, ?)",
            [hash('sha256', 'legacyresettoken'), $now, 4102444800]);
        // A club managed by Test User, with Test Argon as member, and some bookmarks on sample papers.
        $db->run("INSERT INTO journal_clubs (id, name, description, shortname) VALUES (900001, 'Test Club', 'A club for tests', 'TC')");
        $db->run('INSERT INTO club_members (club_id, user_id, manager) VALUES (900001, 900003, 1), (900001, 900004, 0)');
        $tags = $db->column("SELECT arxiv_tag FROM ax.ARXIV_NEW WHERE arxiv = 'astro-ph' ORDER BY date DESC, arxiv_tag LIMIT 6");
        foreach ($tags as $i => $tag) {
            $date = $db->value('SELECT date FROM ax.ARXIV_NEW WHERE arxiv_tag = ?', [$tag]);
            $db->run('INSERT INTO bookmarks (user_id, arxiv_tag, note, club_id, bookmarked_at, paper_date) VALUES (900003, ?, ?, ?, ?, ?)',
                [$tag, $i === 0 ? 'Interesting' : '', $i < 3 ? 900001 : 0, $now - $i * 3600, $date]);
        }
        $db->run("INSERT INTO bookmark_tags (user_id, tag) VALUES (900003, 'to read'), (900003, 'cmb')");
    }

    public static function phpassHash(string $pw): string
    {
        $itoa = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $setting = '$H$9' . substr(strtr(base64_encode(random_bytes(6)), '+', '.'), 0, 8);
        $ref = new ReflectionMethod(PasswordHasher::class, 'phpass');
        return $ref->invoke(new PasswordHasher(), $pw, $setting);
    }

    /** phpBB combined hash $H\2y$<phpass settings>$<cost>\<salt>$<hash> = bcrypt(phpass part). */
    public static function combinedHash(string $pw): string
    {
        $ph = self::phpassHash($pw);
        $inner = substr($ph, 12);
        $bc = password_hash($inner, PASSWORD_BCRYPT, ['cost' => 10]);
        return '$H\\2y$' . substr($ph, 3, 9) . '$10\\' . substr($bc, 7, 22) . '$' . substr($bc, 29);
    }
}
