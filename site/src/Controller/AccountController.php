<?php
declare(strict_types=1);

namespace Cosmo\Controller;

use Cosmo\Arxiv\KeywordMatcher;
use Cosmo\Auth\AccountActions;
use Cosmo\Auth\Csrf;
use Cosmo\Auth\EmailDomain;
use Cosmo\Auth\LoginTokens;
use Cosmo\Http\HttpException;
use Cosmo\Http\Request;
use Cosmo\Http\Response;
use Cosmo\Settings;

/**
 * Login, logout, registration, activation, password reset, profile and devices.
 */
final class AccountController extends Controller
{
    public const MIN_PASSWORD = 8;
    public const RESET_TTL = 86400;
    public const ACTIVATE_TTL = 14 * 86400;
    public const MIN_FORM_SECONDS = 3;

    // ------------------------------------------------------------------ login / logout

    public function loginForm(Request $r): Response
    {
        if ($this->app->session->loggedIn()) {
            return $this->redirect(self::safeRedirect($r->q('redirect')));
        }
        return $this->anonForm($r, 'account/login.html.twig', ['redirect' => self::safeRedirect($r->q('redirect'), ''), 'username' => '']);
    }

    public function login(Request $r): Response
    {
        $redirect = self::safeRedirect($r->p('redirect'));
        if ($this->app->session->loggedIn()) {
            return $this->redirect($redirect);
        }
        $this->checkAnonCsrf($r);
        $login = trim($r->p('username'));
        $password = $r->p('password');
        $persistent = $r->p('remember', '') !== '';
        $this->throttle('login_ip', $this->app->ip);
        $error = 'Incorrect username/email or password.';
        $users = $login === '' ? [] : $this->app->db()->all(
            'SELECT * FROM users WHERE username_clean = ? OR email_clean = ? ORDER BY last_visit DESC LIMIT 5',
            [self::cleanUsername($login), mb_strtolower($login)]
        );
        // Throttle per typed name (normalised as the lookup is) and per matched account, so whitespace
        // variants or switching between username and email don't get a fresh budget.
        $userKeys = $login === '' ? [] : ['n' . self::cleanUsername($login)];
        foreach ($users as $u) {
            $userKeys[] = 'u' . $u['id'];
        }
        foreach ($userKeys as $k) {
            if (($wait = $this->app->rateLimiter()->blocked('login_user', $k)) > 0) {
                throw new HttpException(429, 'Too many failed logins for this account. Please wait a few minutes, or reset your password.', ['Retry-After' => (string) $wait]);
            }
        }
        foreach ($users as $u) {
            $hash = (string) $u['password_hash'];
            if ($hash === '' || !preg_match('/^\$(2[aby]|argon2i?d?|H|P|CP|H\\\\2[ay])\$/', $hash)) {
                $error = 'This account has no usable password. Please use "Forgot password" to set a new one.';
                continue;
            }
            if (!$this->app->hasher->verify($password, $hash)) {
                continue;
            }
            if ($u['status'] === 'banned') {
                return $this->loginError($r, 'This account has been banned.', $login, $redirect, $userKeys);
            }
            if ($u['status'] !== 'active') {
                $msg = (int) $u['inactive_reason'] === 3
                    ? 'Your account is waiting for approval by an administrator.'
                    : 'Your account is not active yet. Please follow the activation link sent by email, or use "Forgot password" to activate it.';
                return $this->loginError($r, $msg, $login, $redirect, $userKeys);
            }
            // Keep expensive hashing outside the write lock. A reset during verification
            // must prevent both a stale password upgrade and creation of a new session.
            $upgrade = $this->app->hasher->needsRehash($hash) && strlen($password) <= 72 && !str_contains($password, "\0")
                ? $this->app->hasher->hash($password) : null;
            $db = $this->app->db();
            $db->tx(function () use ($db, $u, $hash, $password, $upgrade, $persistent, $r) {
                $current = $this->app->auth()->activeUser((int) $u['id']);
                $unchanged = $current && $current['password_hash'] === $hash;
                // A double-submitted login may just have upgraded the hash: the same password is still fine.
                if (!$current || (!$unchanged && !$this->app->hasher->verify($password, (string) $current['password_hash']))) {
                    throw new HttpException(409, 'Account changed. Please log in again.');
                }
                if ($unchanged && $upgrade !== null) {
                    $db->run('UPDATE users SET password_hash = ? WHERE id = ?', [$upgrade, $u['id']]);
                    $current['password_hash'] = $upgrade;
                }
                $this->app->auth()->login($this->app->session, $current, $persistent, $r, $this->app->ip);
            });
            foreach ($userKeys as $k) {
                $this->app->rateLimiter()->reset('login_user', $k);
            }
            return $this->redirect($redirect);
        }
        return $this->loginError($r, $error, $login, $redirect, $userKeys);
    }

    /** @param list<string> $userKeys login_user throttle keys to charge for this failure */
    private function loginError(Request $r, string $error, string $login, string $redirect, array $userKeys): Response
    {
        foreach ($userKeys as $k) {
            $this->app->rateLimiter()->hit('login_user', $k);
        }
        return $this->anonForm($r, 'account/login.html.twig', ['error' => $error, 'username' => $login, 'redirect' => $redirect], 200);
    }

    public function logout(Request $r): Response
    {
        if ($this->app->session->loggedIn()) {
            $this->app->auth()->logout($this->app->session);
        }
        return $this->redirect('/?msg=loggedout');
    }

    // ------------------------------------------------------------------ registration

    public function registerForm(Request $r): Response
    {
        if ($this->app->session->loggedIn()) {
            return $this->redirect('/');
        }
        return $this->anonForm($r, 'account/register.html.twig', ['form' => [], 'terms' => self::TERMS]);
    }

    public function register(Request $r): Response
    {
        if ($this->app->session->loggedIn()) {
            return $this->redirect('/');
        }
        $this->checkAnonCsrf($r);
        $this->throttle('register', $this->app->ip);
        $db = $this->app->db();
        $form = [
            'username' => trim(preg_replace('/\s+/u', ' ', $r->p('username')) ?? ''),
            'email' => trim($r->p('email')),
            'affiliation' => self::oneLine($r->p('affiliation'), 200),
            'interests' => mb_substr(trim($r->p('interests')), 0, 2000),
            'accept_terms' => $r->p('accept_terms') !== '',
        ];
        $errors = [];
        // Bot traps: honeypot field and minimum fill time (signed timestamp).
        if ($r->p('url_confirm') !== '' || !$this->validFormTime($r->p('ts'))) {
            $errors[] = 'Please take a moment to fill in the form and try again.';
        }
        $u = $form['username'];
        if (mb_strlen($u) < 3 || mb_strlen($u) > 40) {
            $errors[] = 'Your username must be your real full name (e.g. First Last), 3 to 40 characters.';
        } elseif (!preg_match('/\p{L}\S*\s.*\p{L}/u', $u)) {
            $errors[] = 'Your username must be your real full name: first name and last name, separated by a space (e.g. First Last).';
        } elseif (preg_match('/[<>"\x00-\x1f\/\\\\@]/u', $u)) {
            $errors[] = 'The username contains characters that are not allowed.';
        } elseif ($db->value('SELECT 1 FROM users WHERE username_clean = ?', [self::cleanUsername($u)])) {
            $errors[] = 'That username is already taken.';
        }
        $email = $form['email'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            $errors[] = 'Please enter a valid email address.';
        } elseif ($db->value('SELECT 1 FROM users WHERE email_clean = ?', [mb_strtolower($email)])) {
            $errors[] = 'An account with that email address already exists. Use "Forgot password" if you cannot log in.';
        }
        if ($form['affiliation'] === '') {
            $errors[] = 'Please enter your affiliation (university or institute).';
        }
        if ($form['interests'] === '') {
            $errors[] = 'Please enter your research interests.';
        }
        $pw = $r->p('password');
        if (($error = self::passwordError($pw, $r->p('password_confirm'))) !== '') {
            $errors[] = $error;
        }
        if (!$form['accept_terms']) {
            $errors[] = 'You must accept the terms of use.';
        }
        $whitelisted = $this->emailWhitelisted($email);
        // .com, .info, webmail...: ask once for an academic address; ticking the box (for this same address) goes ahead.
        $warn = filter_var($email, FILTER_VALIDATE_EMAIL) && !$whitelisted && EmailDomain::looksNonAcademic($email);
        $confirmed = mb_strtolower($r->p('confirm_email')) === mb_strtolower($email);
        if ($errors || ($warn && !$confirmed)) {
            $vars = ['form' => $form, 'errors' => $errors, 'terms' => self::TERMS, 'warn_email' => $warn ? $email : '', 'email_confirmed' => $confirmed];
            if ($this->validFormTime($r->p('ts'))) {
                $vars['form_ts'] = $r->p('ts'); // already waited: a password manager may refill the form quickly
            }
            return $this->anonForm($r, 'account/register.html.twig', $vars);
        }
        $now = $this->app->clock->now();
        try {
            $id = $this->insertUser($db, $form, $pw, $now, $whitelisted);
        } catch (\PDOException) {
            return $this->anonForm($r, 'account/register.html.twig', ['form' => $form, 'errors' => ['That username is already taken.'], 'terms' => self::TERMS]);
        }
        if ($whitelisted) {
            $token = $this->createUserToken($id, 'activate', self::ACTIVATE_TTL);
            $link = $this->app->baseUrl() . '/activate?u=' . $id . '&k=' . $token;
            $this->sendMail($email, 'Welcome to CosmoCoffee: activate your account',
                "Hello $u,\n\nPlease activate your CosmoCoffee account by opening this link:\n\n$link\n\n"
                . "If you did not register, you can ignore this email.\n\n-- CosmoCoffee\n", $u);
            $msg = 'Thank you for registering. We have sent an activation link to ' . $email . '.';
        } else {
            $this->sendApprovalMail($id, $form);
            $msg = 'Thank you for registering. Your email domain is not on our automatic list, so an administrator will review and activate your account.';
        }
        return $this->render($r, 'message.html.twig', ['title' => 'Registration', 'message' => $msg, 'noindex' => true]);
    }

    /** Tell the site admin about a registration to approve, with signed links that need no login. */
    private function sendApprovalMail(int $id, array $form): void
    {
        $actions = new AccountActions($this->app);
        $u = $this->app->db()->one('SELECT * FROM users WHERE id = ?', [$id]);
        $link = fn (string $action) => $this->app->baseUrl() . '/review-registration?' . http_build_query(['u' => $id, 'action' => $action, 'k' => $actions->reviewSignature($u)]);
        // User text is flattened to one line each so that it cannot imitate the links below it.
        $this->sendMail($actions->adminEmail(), 'CosmoCoffee: new registration needs approval',
            "A new user registered with an email domain that is not on the whitelist:\n\n"
            . "Name: {$form['username']}\nEmail: {$form['email']}\nAffiliation: {$form['affiliation']}\n"
            . 'Research interests: ' . self::oneLine($form['interests'], 2000) . "\n"
            . 'Profile: ' . $this->app->baseUrl() . "/user/$id\n\n"
            . "Activate: {$link('activate')}\n\nDelete: {$link('delete')}\n\nBan: {$link('ban')}\n\n"
            . 'All inactive users: ' . $this->app->baseUrl() . "/admin/users?status=inactive\n");
    }

    /**
     * Links in the approval mail. An admin who is logged in gets the action done by the click itself; anyone else
     * holding the link gets a button to press, so that mail link scanners cannot activate or delete accounts.
     */
    public function reviewRegistration(Request $r): Response
    {
        $post = $r->isPost();
        if ($post) {
            $this->checkAnonCsrf($r);
        }
        $action = $post ? $r->p('action') : $r->q('action');
        $done = ['activate' => 'activated', 'ban' => 'banned', 'delete' => 'deleted'][$action] ?? null;
        if ($done === null) {
            throw new HttpException(400);
        }
        $key = $post ? $r->p('k') : $r->q('k');
        $actions = new AccountActions($this->app);
        $u = $actions->pendingForReview($post ? $r->pInt('u') : $r->qInt('u'), $key);
        $vars = ['u' => $u, 'k' => $key, 'action' => $action, 'message' => ''];
        if ($u !== null && ($post || ($r->method === 'GET' && $this->app->session->isAdmin()))) {
            $actions->$action($u);
            $vars['message'] = $u['username'] . ' <' . $u['email'] . '> has been ' . $done . '.';
        }
        return $this->anonForm($r, 'account/review.html.twig', $vars);
    }

    private static function oneLine(string $s, int $max): string
    {
        return mb_substr(trim(preg_replace('/[\s\p{C}\p{Z}]+/u', ' ', $s) ?? ''), 0, $max);
    }

    private function insertUser(\Cosmo\Db\Database $db, array $form, string $pw, int $now, bool $whitelisted): int
    {
        return $db->tx(function () use ($db, $form, $pw, $now, $whitelisted) {
            ['username' => $u, 'email' => $email] = $form;
            $db->run(
                "INSERT INTO users (username, username_clean, email, email_clean, password_hash, status, inactive_reason, role, registered, accept_date)
                 VALUES (?,?,?,?,?, 'inactive', ?, 'user', ?, ?)",
                [$u, self::cleanUsername($u), $email, mb_strtolower($email), $this->app->hasher->hash($pw), $whitelisted ? 1 : 3, $now, $now]
            );
            $id = $db->lastId();
            $db->run('INSERT INTO user_profile (user_id, affiliation, interests) VALUES (?,?,?)', [$id, $form['affiliation'], $form['interests']]);
            return $id;
        });
    }

    /** VALID_DOMAINS whitelist (legacy coffee_validate_email), matched against the address's domain only. */
    public function emailWhitelisted(string $email): bool
    {
        foreach ($this->app->db()->column('SELECT pattern FROM valid_domains') as $p) {
            if (self::matchDomainPattern((string) $p, $email)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Legacy patterns are regex-ish ("*mpg.de", "*@*\.ac\...", "*uni...ch": `*` any run, `.` any char,
     * `\.` a literal dot). They are applied to the domain alone, so a local part such as "iucaa@evil.in"
     * can no longer satisfy "*iucaa*in", and the wildcards can only stand for domain characters.
     */
    public static function matchDomainPattern(string $pattern, string $email): bool
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }
        $domain = strtolower(substr($email, $at + 1));
        $pattern = trim($pattern);
        if (($pAt = strrpos($pattern, '@')) !== false) {
            $pattern = substr($pattern, $pAt + 1);
        }
        if ($domain === '' || $pattern === '' || preg_match('/^[a-z0-9.-]+$/', $domain) !== 1) {
            return false;
        }
        $re = '';
        $i = 0;
        // Leading "*." / "*\.": the domain itself or any subdomain (legacy "." also matched the "@").
        if (preg_match('/^\*\\\\?\./', $pattern, $m)) {
            $re = '(?:[a-z0-9.-]*\.)?';
            $i = strlen($m[0]);
        }
        $n = strlen($pattern);
        for (; $i < $n; $i++) {
            $c = $pattern[$i];
            if ($c === '\\' && $i + 1 < $n) {
                $re .= preg_quote($pattern[++$i], '/');
            } elseif ($c === '*') {
                $re .= '[a-z0-9.-]*';
            } elseif ($c === '.') {
                $re .= '[a-z0-9.-]';
            } else {
                $re .= preg_quote($c, '/');
            }
        }
        return preg_match('/^' . $re . '$/i', $domain) === 1;
    }

    public function activateForm(Request $r): Response
    {
        $u = $r->qInt('u');
        $k = $r->q('k');
        $valid = $this->findUserToken($u, 'activate', $k) !== null;
        return $this->anonForm($r, 'account/activate.html.twig', ['u' => $u, 'k' => $k, 'valid' => $valid]);
    }

    public function activate(Request $r): Response
    {
        $this->checkAnonCsrf($r);
        $this->throttle('reset', $this->app->ip);
        $uid = $r->pInt('u');
        $db = $this->app->db();
        $activated = $db->tx(function () use ($db, $uid, $r) {
            if ($this->findUserToken($uid, 'activate', $r->p('k')) === null) {
                return null;
            }
            $db->run("DELETE FROM user_tokens WHERE user_id = ? AND purpose = 'activate'", [$uid]);
            return $db->run("UPDATE users SET status = 'active', inactive_reason = 0
                WHERE id = ? AND status = 'inactive' AND inactive_reason IN (1, 2, 4)", [$uid])->rowCount();
        });
        if ($activated === null) {
            return $this->render($r, 'message.html.twig', ['title' => 'Activation', 'message' => 'This activation link is invalid or has expired. Use "Forgot password" to get a new link.', 'noindex' => true], 400);
        }
        $user = $this->app->auth()->activeUser($uid);
        if ($user === null) {
            throw new HttpException(403, 'This account cannot be activated.');
        }
        if (!$activated) { // e.g. an administrator got there first; the link is not a way to log in
            return $this->render($r, 'message.html.twig', ['title' => 'Activation', 'message' => 'Your account is already active. Please log in.', 'noindex' => true]);
        }
        $this->app->auth()->login($this->app->session, $user, true, $r, $this->app->ip);
        return $this->redirect('/account?msg=activated');
    }

    // ------------------------------------------------------------------ password reset

    public function forgotForm(Request $r): Response
    {
        return $this->anonForm($r, 'account/forgot.html.twig', []);
    }

    public function forgot(Request $r): Response
    {
        $this->checkAnonCsrf($r);
        $this->throttle('reset', $this->app->ip);
        $login = trim($r->p('username'));
        if ($login !== '') {
            $users = $this->app->db()->all(
                "SELECT * FROM users WHERE (username_clean = ? OR email_clean = ?) AND status <> 'banned' AND email <> '' LIMIT 3",
                [self::cleanUsername($login), mb_strtolower($login)]
            );
            foreach ($users as $u) {
                if ($this->app->rateLimiter()->hit('reset_user', (string) $u['id']) > 0) {
                    continue;
                }
                $token = $this->createUserToken((int) $u['id'], 'reset', self::RESET_TTL, $u);
                if ($token === null) {
                    continue;
                }
                $link = $this->app->baseUrl() . '/reset-password?u=' . $u['id'] . '&token=' . $token;
                $this->sendMail((string) $u['email'], 'CosmoCoffee password reset',
                    "Hello {$u['username']},\n\nSomeone (hopefully you) asked to reset the password for your CosmoCoffee account.\n"
                    . "Your username is: {$u['username']}\n\nTo choose a new password, open this link within 24 hours:\n\n$link\n\n"
                    . "If you did not ask for this, ignore this email; your password is unchanged.\n\n-- CosmoCoffee\n", (string) $u['username']);
            }
        }
        return $this->render($r, 'message.html.twig', ['title' => 'Password reset', 'noindex' => true,
            'message' => 'If an account matches what you entered, we have sent an email with a link to reset the password. Please check your inbox (and spam folder).']);
    }

    public function resetForm(Request $r): Response
    {
        $u = $r->qInt('u');
        $token = $r->q('token');
        $valid = $this->findUserToken($u, 'reset', $token) !== null;
        return $this->anonForm($r, 'account/reset.html.twig', ['u' => $u, 'token' => $token, 'valid' => $valid]);
    }

    public function reset(Request $r): Response
    {
        $this->checkAnonCsrf($r);
        $this->throttle('reset', $this->app->ip);
        $uid = $r->pInt('u');
        $token = $r->p('token');
        if ($this->findUserToken($uid, 'reset', $token) === null) {
            return $this->anonForm($r, 'account/reset.html.twig', ['u' => $uid, 'token' => '', 'valid' => false], 400);
        }
        $pw = $r->p('password');
        $error = self::passwordError($pw, $r->p('password_confirm'));
        if ($error !== '') {
            return $this->anonForm($r, 'account/reset.html.twig', ['u' => $uid, 'token' => $token, 'valid' => true, 'error' => $error]);
        }
        $db = $this->app->db();
        $hash = $this->app->hasher->hash($pw);
        $changed = $db->tx(function () use ($db, $uid, $hash, $token) {
            // A concurrent reset or credential change may have revoked the link while we hashed.
            if ($this->findUserToken($uid, 'reset', $token) === null) {
                return false;
            }
            // Following the emailed link proves the address, so it also activates accounts awaiting email activation.
            $db->run("UPDATE users SET password_hash = ?,
                        status = CASE WHEN status = 'inactive' AND inactive_reason IN (1, 2, 4) THEN 'active' ELSE status END,
                        inactive_reason = CASE WHEN status = 'inactive' AND inactive_reason IN (1, 2, 4) THEN 0 ELSE inactive_reason END
                      WHERE id = ?", [$hash, $uid]);
            $db->run('DELETE FROM user_tokens WHERE user_id = ?', [$uid]);
            $db->run('DELETE FROM login_tokens WHERE user_id = ?', [$uid]);
            return true;
        });
        if (!$changed) {
            return $this->anonForm($r, 'account/reset.html.twig', ['u' => $uid, 'token' => '', 'valid' => false], 400);
        }
        $user = $this->app->auth()->activeUser($uid);
        if ($user === null) {
            return $this->render($r, 'message.html.twig', ['title' => 'Password reset', 'noindex' => true,
                'message' => 'Your password has been changed, but your account is not active yet (waiting for administrator approval).']);
        }
        $this->app->auth()->login($this->app->session, $user, true, $r, $this->app->ip);
        return $this->redirect('/account?msg=reset');
    }

    // ------------------------------------------------------------------ profile

    public function profileForm(Request $r): Response
    {
        $user = $this->requireUser($r);
        return $this->profilePage($r, $user, [], []);
    }

    private function profilePage(Request $r, array $user, array $errors, array $form, int $status = 200): Response
    {
        $db = $this->app->db();
        $profile = $db->one('SELECT * FROM user_profile WHERE user_id = ?', [$user['id']]) ?? [];
        $tokens = $this->app->tokens()->listForUser((int) $user['id']);
        return $this->render($r, 'account/profile.html.twig', [
            'user' => $user,
            'profile' => $form + $profile,
            'errors' => $errors,
            'devices' => $tokens,
            'current_token' => (int) ($this->app->session->token['id'] ?? 0),
            'default_arxives' => $this->app->settings()->get('default_arxives'),
            'default_keys' => $this->app->settings()->get('default_arxiv_keys'),
            'all_cats' => ArxivController::CATEGORIES,
            'noindex' => true,
        ], $status);
    }

    public function saveProfile(Request $r): Response
    {
        $user = $this->requireUser($r);
        // Accept subject classes ("astro-ph.CO") as their archive; anything else unknown is an error, not silently dropped.
        $wanted = array_values(array_unique(array_map(static fn ($c) => preg_replace('/\.[A-Za-z\-]+$/', '', $c) ?? $c, Settings::toList($r->p('arxives')))));
        $unknownCats = array_values(array_diff($wanted, ArxivController::CATEGORIES));
        $form = [
            'arxives' => implode(',', array_values(array_intersect($wanted, ArxivController::CATEGORIES))),
            'keywords' => implode(', ', Settings::toList(mb_substr($r->p('keywords'), 0, 4000))),
            'interests' => mb_substr(trim($r->p('interests')), 0, 2000),
            'affiliation' => self::oneLine($r->p('affiliation'), 200),
            'occupation' => mb_substr(trim($r->p('occupation')), 0, 500),
            'location' => mb_substr(trim($r->p('location')), 0, 200),
            'website' => mb_substr(trim($r->p('website')), 0, 200),
        ];
        $signature = mb_substr(trim($r->p('signature')), 0, 1000);
        $errors = [];
        if ($unknownCats) {
            $errors[] = 'Unknown arXiv categories: ' . implode(', ', $unknownCats) . '. Available: ' . implode(', ', ArxivController::CATEGORIES) . '.';
        }
        $keys = Settings::toList($form['keywords']);
        $bad = KeywordMatcher::invalidKeywords($keys);
        if ($bad) {
            $errors[] = 'These keywords are not valid (or too complex) regular expressions: ' . implode(', ', $bad);
        }
        if (count($keys) > KeywordMatcher::MAX_KEYWORDS) {
            $errors[] = 'Please use at most ' . KeywordMatcher::MAX_KEYWORDS . ' keywords.';
        }
        if ($form['website'] !== '' && !preg_match('#^https?://[^\s<>"]+$#i', $form['website'])) {
            $errors[] = 'The website must start with http:// or https://';
        }
        if ($errors) {
            $user['signature'] = $signature;
            return $this->profilePage($r, $user, $errors, $form, 400);
        }
        $db = $this->app->db();
        $db->tx(function () use ($db, $user, $form, $signature) {
            $db->run('INSERT INTO user_profile (user_id, arxives, keywords, interests, affiliation, occupation, location, website) VALUES (?,?,?,?,?,?,?,?)
                      ON CONFLICT(user_id) DO UPDATE SET arxives = excluded.arxives, keywords = excluded.keywords, interests = excluded.interests,
                      affiliation = excluded.affiliation, occupation = excluded.occupation, location = excluded.location, website = excluded.website',
                [$user['id'], $form['arxives'], $form['keywords'], $form['interests'], $form['affiliation'], $form['occupation'], $form['location'], $form['website']]);
            $db->run('UPDATE users SET signature = ?, signature_html = ? WHERE id = ?', [$signature, $this->app->renderer()->render($signature), $user['id']]);
        });
        return $this->redirect('/account?msg=saved');
    }

    private static function passwordError(string $password, string $confirmation): string
    {
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            return 'Please choose a password of at least ' . self::MIN_PASSWORD . ' characters.';
        }
        if (strlen($password) > 72) { // bcrypt ignores the rest
            return 'Please choose a shorter password: at most 72 characters, or fewer with accented or other non-English characters.';
        }
        if (str_contains($password, "\0")) { // rejected by password_hash()
            return 'Your password contains an invalid character.';
        }
        return $password === $confirmation ? '' : 'The passwords do not match.';
    }

    public function changePassword(Request $r): Response
    {
        $user = $this->requireUser($r);
        $this->throttle('login_ip', $this->app->ip);
        $errors = [];
        if (!$this->app->hasher->verify($r->p('current_password'), (string) $user['password_hash'])) {
            $errors[] = 'Your current password is not correct.';
        }
        $pw = $r->p('password');
        if (($error = self::passwordError($pw, $r->p('password_confirm'))) !== '') {
            $errors[] = $error;
        }
        if ($errors) {
            return $this->profilePage($r, $user, $errors, [], 400);
        }
        $db = $this->app->db();
        $hash = $this->app->hasher->hash($pw);
        $db->tx(function () use ($db, $user, $hash) {
            if (!$db->run('UPDATE users SET password_hash = ? WHERE id = ? AND password_hash = ?', [$hash, $user['id'], $user['password_hash']])->rowCount()) {
                throw new HttpException(409, 'Password changed. Please log in again.');
            }
            $db->run('DELETE FROM user_tokens WHERE user_id = ?', [$user['id']]);
            $this->app->tokens()->revokeAll((int) $user['id'], (int) $this->app->session->token['id']);
        });
        return $this->redirect('/account?msg=pwchanged');
    }

    public function changeEmail(Request $r): Response
    {
        $user = $this->requireUser($r);
        $this->throttle('login_ip', $this->app->ip);
        $email = trim($r->p('email'));
        $errors = [];
        if (!$this->app->hasher->verify($r->p('current_password'), (string) $user['password_hash'])) {
            $errors[] = 'Your current password is not correct.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            $errors[] = 'Please enter a valid email address.';
        } elseif ($this->app->db()->value('SELECT 1 FROM users WHERE email_clean = ? AND id <> ?', [mb_strtolower($email), $user['id']])) {
            $errors[] = 'Another account already uses that email address.';
        }
        if ($errors) {
            return $this->profilePage($r, $user, $errors, [], 400);
        }
        $db = $this->app->db();
        $db->tx(function () use ($db, $email, $user) {
            if (!$db->run('UPDATE users SET email = ?, email_clean = ? WHERE id = ? AND password_hash = ?',
                [$email, mb_strtolower($email), $user['id'], $user['password_hash']])->rowCount()) {
                throw new HttpException(409, 'Password changed. Please log in again.');
            }
            $db->run('DELETE FROM user_tokens WHERE user_id = ?', [$user['id']]);
        });
        return $this->redirect('/account?msg=saved');
    }

    public function signOutDevice(Request $r): Response
    {
        $user = $this->requireUser($r);
        $id = $r->pInt('token_id');
        if ($r->p('all') !== '') {
            $this->app->tokens()->revokeAll((int) $user['id'], (int) $this->app->session->token['id']);
        } elseif ($id === (int) $this->app->session->token['id']) {
            $this->app->auth()->logout($this->app->session);
            return $this->redirect('/?msg=loggedout');
        } else {
            $this->app->tokens()->revoke($id, (int) $user['id']);
        }
        return $this->redirect('/account?msg=signedout#devices');
    }

    // ------------------------------------------------------------------ helpers

    /** Send mail; a failure is logged, never turned into a 500 after the database was changed. */
    private function sendMail(string $to, string $subject, string $body, ?string $name = null): bool
    {
        try {
            $this->app->mailer()->send($to, $subject, $body, $name);
            return true;
        } catch (\Throwable $e) {
            error_log('Mail to ' . $to . ' failed: ' . $e->getMessage());
            return false;
        }
    }

    public static function cleanUsername(string $u): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $u) ?? ''));
    }

    /** Render an anonymous form page: sets the double-submit CSRF cookie and a signed timestamp. */
    private function anonForm(Request $r, string $template, array $vars, int $status = 200): Response
    {
        $token = $r->cookie(Csrf::ANON_COOKIE);
        if ($token === null || strlen($token) < 20 || !preg_match('/^[A-Za-z0-9_-]+$/', $token)) {
            $token = $this->app->csrf()->newAnonToken();
        }
        $this->app->session->addCookie(Csrf::ANON_COOKIE, $token, ['path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
        $now = $this->app->clock->now();
        $vars['anon_csrf'] = $this->app->session->loggedIn() ? $this->app->session->csrf : $token;
        $vars['form_ts'] ??= $now . '.' . substr(hash_hmac('sha256', 'ts|' . $now, (string) $this->app->config['secret']), 0, 16);
        $vars['noindex'] = true;
        return $this->render($r, $template, $vars, $status);
    }

    private function checkAnonCsrf(Request $r): void
    {
        $s = $this->app->session;
        $ok = $s->loggedIn() ? $this->app->csrf()->checkLoggedIn($r, (string) $s->token['selector']) : $this->app->csrf()->checkAnon($r);
        if (!$ok) {
            throw new HttpException(403, 'Your form could not be verified. Please make sure cookies are enabled, reload the page and try again.');
        }
    }

    private function validFormTime(string $ts): bool
    {
        if (!preg_match('/^(\d+)\.([0-9a-f]{16})$/D', $ts, $m)) {
            return false;
        }
        $expected = substr(hash_hmac('sha256', 'ts|' . $m[1], (string) $this->app->config['secret']), 0, 16);
        $age = $this->app->clock->now() - (int) $m[1];
        return hash_equals($expected, $m[2]) && $age >= self::MIN_FORM_SECONDS && $age < 86400;
    }

    private function createUserToken(int $userId, string $purpose, int $ttl, ?array $recipient = null): ?string
    {
        $db = $this->app->db();
        return $db->tx(function () use ($db, $userId, $purpose, $ttl, $recipient) {
            // Do not issue a reset link for a stale account snapshot.
            if ($recipient !== null && !$db->value("SELECT 1 FROM users WHERE id = ? AND email = ? AND password_hash = ? AND status <> 'banned'",
                [$userId, $recipient['email'], $recipient['password_hash']])) {
                return null;
            }
            $token = LoginTokens::b64(random_bytes(24));
            $now = $this->app->clock->now();
            $db->run('DELETE FROM user_tokens WHERE user_id = ? AND purpose = ?', [$userId, $purpose]);
            $db->run('INSERT INTO user_tokens (user_id, purpose, token_hash, created, expires) VALUES (?,?,?,?,?)',
                [$userId, $purpose, hash('sha256', $token), $now, $now + $ttl]);
            return $token;
        });
    }

    private function findUserToken(int $userId, string $purpose, string $token): ?array
    {
        if ($userId <= 0 || $token === '' || strlen($token) > 128) {
            return null;
        }
        return $this->app->db()->one('SELECT * FROM user_tokens WHERE user_id = ? AND purpose = ? AND token_hash = ? AND expires > ?',
            [$userId, $purpose, hash('sha256', $token), $this->app->clock->now()]);
    }

    public const TERMS = <<<'HTML'
<p>Welcome to CosmoCoffee! This forum is intended for academic use by authorised arXiv authors and students.</p>
<p><b>You must use your real name as your user name.</b></p>
<p>By accessing CosmoCoffee (cosmocoffee.info), you agree to be legally bound by the following terms. If you do not agree to be legally bound by all of the following terms then please do not access and/or use CosmoCoffee. We may change these at any time and we'll do our utmost in informing you, though it would be prudent to review this regularly yourself as your continued usage of CosmoCoffee after changes mean you agree to be legally bound by these terms as they are updated and/or amended.</p>
<p>Comments and criticisms should be constructive and polite.
You agree not to post any abusive, obscene, vulgar, slanderous, hateful, threatening, sexually-orientated or any other material that may violate any laws be it of your country, the country where CosmoCoffee is hosted or International Law. Doing so may lead to you being immediately and permanently banned, with notification of your Internet Service Provider if deemed required by us. The IP address of all posts are recorded to aid in enforcing these conditions. You agree that CosmoCoffee have the right to remove, edit, move or close any topic at any time should we see fit. As a user you agree to any information you have entered to being stored in a database. While this information will not be disclosed to any third party without your consent, CosmoCoffee shall not be held responsible for any hacking attempt that may lead to the data being compromised.</p>
HTML;
}
