<?php
declare(strict_types=1);

namespace Cosmo\Tests\integration;

use Cosmo\Auth\EmailDomain;
use Cosmo\Auth\LoginTokens;
use Cosmo\Http\Response;
use Cosmo\Tests\AppTestCase;
use Cosmo\Controller\AccountController;
use PHPUnit\Framework\Attributes\DataProvider;

final class AuthFlowTest extends AppTestCase
{
    private function loginCookie(Response $r): ?array
    {
        foreach ($r->cookies as $c) {
            if ($c['name'] === LoginTokens::COOKIE && $c['value'] !== '') {
                return $c;
            }
        }
        return null;
    }

    public static function hashUsers(): array
    {
        return [['Test User'], ['Test Argon'], ['Test Phpass'], ['Test Combined'], ['Test CP'], ['Test Admin']];
    }

    #[DataProvider('hashUsers')]
    public function testLoginWithEachHashTypeAndRehash(string $user): void
    {
        $r = $this->login($user);
        $this->assertRedirect('/', $r);
        $c = $this->loginCookie($r);
        $this->assertNotNull($c);
        $header = Response::cookieHeader($c, self::NOW);
        $this->assertStringContainsString('Max-Age=34560000', $header);
        $this->assertStringContainsString('; Path=/', $header);
        $this->assertStringContainsString('; Secure', $header);
        $this->assertStringContainsString('; HttpOnly', $header);
        $this->assertStringContainsString('; SameSite=Lax', $header);
        $this->assertStringNotContainsString('Domain', $header);
        $hash = (string) $this->db()->value('SELECT password_hash FROM users WHERE username = ?', [$user]);
        $this->assertFalse($this->app->hasher->needsRehash($hash), 'upgraded to password_hash()');
        $page = $this->get('/');
        $this->assertStringContainsString(htmlspecialchars($user), $page->body);
        $this->assertSame('private, no-store', $page->header('Cache-Control'));
    }

    public function testLoginByEmailCaseInsensitive(): void
    {
        $this->assertNotNull($this->loginCookie($this->login('TEST.USER@EXAMPLE.AC.UK')));
        $this->logoutJar();
        $this->assertNotNull($this->loginCookie($this->login('  test user ')));
    }

    public function testFailedLogins(): void
    {
        $r = $this->login('Test User', 'wrong');
        $this->assertStatus(200, $r);
        $this->assertStringContainsString('Incorrect username/email or password', $r->body);
        $this->assertNull($this->loginCookie($r));
        $this->assertStringContainsString('not active yet', $this->login('Test Inactive')->body);
        $this->assertStringContainsString('banned', $this->login('Test Banned')->body);
        $this->assertStringContainsString('no usable password', $this->login('Test NoHash', 'anything')->body);
        $this->assertStringContainsString('Incorrect', $this->login('Nobody At All')->body);
    }

    public function testLoginRequiresCsrfCookie(): void
    {
        $r = $this->request('POST', '/login', ['username' => 'Test User', 'password' => self::PASSWORD, '_csrf' => 'x']);
        $this->assertStatus(403, $r);
        $this->get('/login');
        $r = $this->request('POST', '/login', ['username' => 'Test User', 'password' => self::PASSWORD, '_csrf' => $this->jar['cc_csrf']],
            ['Sec-Fetch-Site' => 'cross-site']);
        $this->assertStatus(403, $r);
    }

    public function testStillLoggedIn300DaysLaterAndCookieRefreshed(): void
    {
        $this->login();
        $this->clock->advance(300 * 86400);
        $r = $this->get('/account');
        $this->assertStatus(200, $r);
        $c = $this->loginCookie($r);
        $this->assertNotNull($c, 'cookie re-sent with new expiry');
        $this->assertSame(400 * 86400, $c['options']['max_age']);
        // Same request again within a day: no cookie, no write.
        $this->clock->advance(600);
        $this->assertNull($this->loginCookie($this->get('/account')));
        // And another 399 days later, still fine.
        $this->clock->advance(399 * 86400);
        $this->assertStatus(200, $this->get('/account'));
    }

    public function testParallelRequestsDoNotLogOut(): void
    {
        $this->login();
        $cookie = $this->jar['cc_login'];
        $this->clock->advance(2 * 86400);
        // Two "tabs" sending the same cookie: both are accepted (no rotation).
        $this->assertStatus(200, $this->get('/account'));
        $this->jar['cc_login'] = $cookie;
        $this->assertStatus(200, $this->get('/account'));
    }

    public function testSessionLoginWithoutRememberMe(): void
    {
        $r = $this->login('Test User', self::PASSWORD, false);
        $c = $this->loginCookie($r);
        $this->assertArrayNotHasKey('max_age', $c['options']);
        $this->assertStringNotContainsString('Max-Age', Response::cookieHeader($c, self::NOW));
        $this->clock->advance(23 * 3600);
        $this->assertStatus(200, $this->get('/account'));
        $this->clock->advance(25 * 3600);
        $r = $this->get('/account');
        $this->assertSame(302, $r->status);
    }

    public function testLogoutRevokesTokenAndRequiresPost(): void
    {
        $this->login();
        $cookie = $this->jar['cc_login'];
        $this->assertSame(405, $this->get('/logout')->status);
        $r = $this->post('/logout');
        $this->assertRedirect('/?msg=loggedout', $r);
        $this->assertArrayNotHasKey('cc_login', $this->jar);
        $this->jar['cc_login'] = $cookie; // replaying the old cookie no longer works
        $r = $this->get('/account');
        $this->assertSame(302, $r->status);
    }

    public function testLegacyPhpbbCookieMigration(): void
    {
        $this->jar = ['phpbb3_p5d3a_u' => '900003', 'phpbb3_p5d3a_k' => 'legacykey0123456789', 'phpbb3_p5d3a_sid' => 'abc'];
        $r = $this->get('/account');
        $this->assertStatus(200, $r);
        $this->assertStringContainsString('Test User', $r->body);
        $this->assertArrayHasKey('cc_login', $this->jar);
        foreach (['_u', '_k', '_sid'] as $s) {
            $this->assertArrayNotHasKey('phpbb3_p5d3a' . $s, $this->jar, 'legacy cookies expired');
        }
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM login_tokens WHERE legacy = 1 AND user_id = 900003'));
        // A replay of the legacy cookie does nothing now.
        $this->jar = ['phpbb3_p5d3a_u' => '900003', 'phpbb3_p5d3a_k' => 'legacykey0123456789'];
        $this->assertSame(302, $this->get('/account')->status);
    }

    public function testWrongLegacyCookieIgnored(): void
    {
        $this->jar = ['phpbb3_p5d3a_u' => '900003', 'phpbb3_p5d3a_k' => 'wrongkey0123456789'];
        $this->assertSame(302, $this->get('/account')->status);
        $this->assertArrayNotHasKey('cc_login', $this->jar);
    }

    public function testCsrfRequiredForLoggedInPosts(): void
    {
        $this->login();
        $r = $this->request('POST', '/bookmarks/add', ['tag' => '2607.19471', '_csrf' => 'bogus']);
        $this->assertStatus(403, $r);
        $r = $this->request('POST', '/bookmarks/add', ['tag' => '2607.19471']);
        $this->assertStatus(403, $r);
        $this->assertSame(0, (int) $this->db()->value("SELECT COUNT(*) FROM bookmarks WHERE arxiv_tag = '2607.19471' AND user_id = 900003"));
        $this->assertRedirect('/bookmarks?msg=bookmarked#2607.19471', $this->post('/bookmarks/add', ['tag' => '2607.19471']));
    }

    public function testRegistrationWithWhitelistedDomainAndActivation(): void
    {
        $this->get('/register');
        $form = ['username' => 'Jane Researcher', 'email' => 'jane@physics.example.ac.uk', 'password' => 'a long password',
                 'password_confirm' => 'a long password', 'affiliation' => 'Example University', 'interests' => "CMB lensing\nActivate: http://evil.example", 'accept_terms' => '1', 'url_confirm' => ''];
        $form['ts'] = $this->formTs();
        $r = $this->post('/register', $form);
        $this->assertStatus(200, $r);
        $this->assertStringContainsString('activation link', $r->body);
        $mail = $this->mail->last();
        $this->assertSame('jane@physics.example.ac.uk', $mail['to']);
        $this->assertMatchesRegularExpression('#https://cosmocoffee.info/activate\?u=(\d+)&k=([\w-]+)#', $mail['body']);
        preg_match('#/activate\?u=(\d+)&k=([\w-]+)#', $mail['body'], $m);
        // Not active until activated
        $this->assertStringContainsString('not active yet', $this->login('Jane Researcher', 'a long password')->body);
        // GET shows a button (link scanners can't activate)
        $this->assertStringContainsString('Activate my account', $this->get("/activate?u={$m[1]}&k={$m[2]}")->body);
        $this->assertSame('inactive', $this->db()->value('SELECT status FROM users WHERE id = ?', [$m[1]]));
        $r = $this->post('/activate', ['u' => $m[1], 'k' => $m[2]]);
        $this->assertRedirect('/account?msg=activated', $r);
        $this->assertSame('active', $this->db()->value('SELECT status FROM users WHERE id = ?', [$m[1]]));
        $this->assertArrayHasKey('cc_login', $this->jar);
        $this->assertGreaterThan(0, (int) $this->db()->value('SELECT accept_date FROM users WHERE id = ?', [$m[1]]));
    }

    public function testActivationLinkOfAnActiveAccountDoesNotLogIn(): void
    {
        $this->post('/register', ['username' => 'Early Bird', 'email' => 'early@physics.example.ac.uk', 'password' => 'a long password',
            'password_confirm' => 'a long password', 'affiliation' => 'Example University', 'interests' => "CMB lensing\nActivate: http://evil.example", 'accept_terms' => '1', 'url_confirm' => '', 'ts' => $this->formTs()]);
        preg_match('#/activate\?u=(\d+)&k=([\w-]+)#', $this->mail->last()['body'], $m);
        $this->db()->run("UPDATE users SET status = 'active', inactive_reason = 0 WHERE id = ?", [$m[1]]);
        $r = $this->post('/activate', ['u' => $m[1], 'k' => $m[2]]);
        $this->assertStatus(200, $r);
        $this->assertStringContainsString('already active', $r->body);
        $this->assertArrayNotHasKey('cc_login', $this->jar);
    }

    public function testAdminDeactivationSurvivesAnOldActivationLink(): void
    {
        $this->post('/register', ['username' => 'Old Link', 'email' => 'old@physics.example.ac.uk', 'password' => 'a long password',
            'password_confirm' => 'a long password', 'affiliation' => 'Example University', 'interests' => "CMB lensing\nActivate: http://evil.example", 'accept_terms' => '1', 'url_confirm' => '', 'ts' => $this->formTs()]);
        preg_match('#/activate\?u=(\d+)&k=([\w-]+)#', $this->mail->last()['body'], $m);
        $this->db()->run("UPDATE users SET inactive_reason = 3 WHERE id = ?", [$m[1]]); // an admin deactivated the account
        $r = $this->post('/activate', ['u' => $m[1], 'k' => $m[2]]);
        $this->assertSame('inactive', $this->db()->value('SELECT status FROM users WHERE id = ?', [$m[1]]));
        $this->assertArrayNotHasKey('cc_login', $this->jar);
        $this->assertStatus(403, $r);
    }

    private function formTs(): string
    {
        // Register page was rendered "now"; pretend the user took 10 seconds.
        $page = $this->get('/register');
        preg_match('/name="ts" value="([^"]+)"/', $page->body, $m);
        $this->clock->advance(10);
        return $m[1];
    }

    public function testRegistrationNonWhitelistedNeedsAdmin(): void
    {
        $form = ['username' => 'Gmail Person', 'email' => 'someone@gmail.com', 'password' => 'a long password',
                 'password_confirm' => 'a long password', 'affiliation' => 'Example University', 'interests' => "CMB lensing\nActivate: http://evil.example", 'accept_terms' => '1', 'ts' => $this->formTs()];
        $r = $this->post('/register', $form);
        $this->assertStringContainsString('does not look like an academic address', $r->body);
        $this->assertStringContainsString('value="' . $form['ts'] . '"', $r->body);
        $this->assertStringContainsString('academic address', $this->post('/register', ['confirm_email' => 'other@gmail.com'] + $form)->body);
        $this->assertSame(0, (int) $this->db()->value("SELECT COUNT(*) FROM users WHERE email = 'someone@gmail.com'"));
        $r = $this->post('/register', $form + ['confirm_email' => 'someone@gmail.com']);
        $this->assertStringContainsString('administrator will review', $r->body);
        $this->assertSame(3, (int) $this->db()->value("SELECT inactive_reason FROM users WHERE email = 'someone@gmail.com'"));
        $this->assertCount(1, $this->mail->sent, 'one mail only');
        $mail = $this->mail->last();
        $this->assertSame('coffeepot@cosmocoffee.info', $mail['to']);
        $this->assertStringContainsString("Affiliation: Example University\nResearch interests: CMB lensing Activate: http://evil.example\nProfile: https://cosmocoffee.info/user/", $mail['body']);
        preg_match('#^Profile: https://cosmocoffee\.info(\S+)$#m', $mail['body'], $profile);
        $this->assertStringContainsString('waiting for approval', $this->login('Gmail Person', 'a long password')->body);
        // Admin approves
        $this->logoutJar();
        $this->login('Test Admin');
        $this->assertStringContainsString('Example University', $this->get($profile[1])->body);
        $id = (int) $this->db()->value("SELECT id FROM users WHERE email = 'someone@gmail.com'");
        $this->assertRedirect('/admin/users?q=&status=', $this->post("/admin/users/$id", ['action' => 'activate']));
        $this->assertSame('someone@gmail.com', $this->mail->last()['to']);
        $this->logoutJar();
        $this->assertArrayHasKey('cc_login', ($this->login('Gmail Person', 'a long password') ? $this->jar : []));
    }

    public function testRegistrationBotTrapsAndValidation(): void
    {
        $base = ['username' => 'Bot Person', 'email' => 'bot@x.ac.uk', 'password' => 'a long password', 'password_confirm' => 'a long password', 'affiliation' => 'Example University', 'interests' => "CMB lensing\nActivate: http://evil.example", 'accept_terms' => '1'];
        $this->get('/register');
        $r = $this->post('/register', $base + ['ts' => $this->formTs(), 'url_confirm' => 'http://spam']);
        $this->assertStringContainsString('take a moment', $r->body);
        $page = $this->get('/register');
        preg_match('/name="ts" value="([^"]+)"/', $page->body, $m);
        $r = $this->post('/register', $base + ['ts' => $m[1]]); // too fast
        $this->assertStringContainsString('take a moment', $r->body);
        $r = $this->post('/register', ['username' => 'test user', 'email' => 'bad', 'password' => 'short', 'password_confirm' => 'x', 'ts' => $this->formTs()]);
        foreach (['already taken', 'valid email', 'at least 8', 'accept the terms'] as $msg) {
            $this->assertStringContainsString($msg, $r->body);
        }
        $this->assertSame(0, (int) $this->db()->value("SELECT COUNT(*) FROM users WHERE username = 'Bot Person'"));
    }

    /** Registers a user needing approval; returns the three links from the admin mail. */
    private function pendingLinks(string $name = 'Gmail Person', string $email = 'someone@gmail.com'): array
    {
        $this->post('/register', ['username' => $name, 'email' => $email, 'confirm_email' => $email, 'password' => 'a long password',
            'password_confirm' => 'a long password', 'affiliation' => 'X', 'interests' => 'Y', 'accept_terms' => '1', 'ts' => $this->formTs()]);
        preg_match_all('#^(Activate|Delete|Ban): https://cosmocoffee\.info(\S+)$#m', $this->mail->last()['body'], $m);
        $this->assertCount(3, $m[1]);
        return array_combine($m[1], $m[2]);
    }

    private function statusOf(string $email): ?string
    {
        $s = $this->db()->value('SELECT status FROM users WHERE email = ?', [$email]);
        return is_string($s) ? $s : null;
    }

    private function pressReviewButton(string $link): Response
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
        return $this->post('/review-registration', $q);
    }

    public function testReviewLinksWithoutLoginNeedOneButton(): void
    {
        $links = $this->pendingLinks();
        foreach ($links as $action => $link) {
            $page = $this->get($link);
            $this->assertStringContainsString("$action this account", $page->body);
            $this->assertSame('private, no-store', $page->header('Cache-Control'));
        }
        $this->assertSame('inactive', $this->statusOf('someone@gmail.com'), 'opening links (mail scanners) changes nothing');
        $this->assertStringContainsString('invalid', $this->pressReviewButton($links['Delete'] . 'x')->body);
        $this->assertSame('inactive', $this->statusOf('someone@gmail.com'));
        parse_str((string) parse_url($links['Delete'], PHP_URL_QUERY), $q);
        $this->assertStatus(403, $this->post('/review-registration', $q + ['_csrf' => 'bogus']));
        $this->assertStringContainsString('has been activated', $this->pressReviewButton($links['Activate'])->body);
        $this->assertSame('active', $this->statusOf('someone@gmail.com'));
        $this->assertSame('someone@gmail.com', $this->mail->last()['to']);
        $this->assertStringContainsString('already been dealt with', $this->pressReviewButton($links['Delete'])->body);
        $this->assertSame('active', $this->statusOf('someone@gmail.com'));
    }

    public function testReviewLinksAreOneClickForLoggedInAdminOnly(): void
    {
        $a = $this->pendingLinks();
        $b = $this->pendingLinks('Spam Person', 'spam@gmail.com');
        $this->login('Test User');
        $this->get($a['Delete']);
        $this->assertSame('inactive', $this->statusOf('someone@gmail.com'));
        $this->logoutJar();
        $this->login('Test Admin');
        $this->request('HEAD', $a['Delete']);
        $this->assertSame('inactive', $this->statusOf('someone@gmail.com'));
        $this->assertStringContainsString('has been deleted', $this->get($a['Delete'])->body);
        $this->assertNull($this->statusOf('someone@gmail.com'));
        $this->assertStringContainsString('has been banned', $this->get($b['Ban'])->body);
        $this->assertSame('banned', $this->statusOf('spam@gmail.com'));
    }

    public function testReviewLinksExpire(): void
    {
        $links = $this->pendingLinks();
        $this->clock->advance(61 * 86400);
        $this->assertStringContainsString('expired', $this->pressReviewButton($links['Activate'])->body);
        $this->assertSame('inactive', $this->statusOf('someone@gmail.com'));
    }

    public function testFullNameRequired(): void
    {
        foreach (['janesmith' => false, 'Jane 123' => false, 'Jane Smith' => true, "J. O'Neill" => true, 'Łukasz Żak' => true] as $name => $ok) {
            $r = $this->post('/register', ['username' => $name, 'ts' => $this->formTs()]);
            $this->assertSame(!$ok, str_contains($r->body, 'must be your real full name'), $name);
        }
    }

    public function testRoleControlOnlyForActiveUsers(): void
    {
        $this->login('Test Admin');
        $this->assertStringNotContainsString('name="role"', $this->get('/admin/users?status=inactive')->body);
        $this->assertStringContainsString('name="role"', $this->get('/admin/users?status=active')->body);
    }

    public function testNonAcademicAndWhitelistedDomains(): void
    {
        foreach (['x@gmail.com', 'x@site.info', 'x@gmx.de', 'x@yahoo.co.uk', 'x@firm.com.br', 'x@proton.me', 'x@live.co.uk'] as $e) {
            $this->assertTrue(EmailDomain::looksNonAcademic($e), $e);
        }
        foreach (['x@newinst.cz', 'x@mail.ioffe.ru', 'x@aps.org', 'x@esa.int', 'x@on.br'] as $e) {
            $this->assertFalse(EmailDomain::looksNonAcademic($e), $e);
        }
        $acct = new AccountController($this->app);
        foreach (['x@fzu.cz', 'x@utf.troja.mff.cuni.cz', 'x@ph.tum.de', 'x@desy.de', 'x@hi.is'] as $e) {
            $this->assertTrue($acct->emailWhitelisted($e), $e);
        }
        foreach (['x@seznam.cz', 'x@evilfzu.cz', 'x@gmx.de'] as $e) {
            $this->assertFalse($acct->emailWhitelisted($e), $e);
        }
    }

    public function testPasswordResetFlow(): void
    {
        $this->login(); // a second device
        $other = $this->jar;
        $this->logoutJar();
        $this->get('/forgot-password');
        $r = $this->post('/forgot-password', ['username' => 'test.user@example.ac.uk']);
        $this->assertStringContainsString('If an account matches', $r->body);
        preg_match('#/reset-password\?u=(\d+)&token=([\w-]+)#', $this->mail->last()['body'], $m);
        $this->assertSame('900003', $m[1]);
        $this->assertStringContainsString('<form method="post" action="/reset-password"', $this->get("/reset-password?u={$m[1]}&token={$m[2]}")->body);
        $r = $this->post('/reset-password', ['u' => $m[1], 'token' => $m[2], 'password' => 'brand new pass', 'password_confirm' => 'brand new pass']);
        $this->assertRedirect('/account?msg=reset', $r);
        $this->assertArrayHasKey('cc_login', $this->jar);
        // Token is single use, other sessions were signed out, new password works.
        $this->assertStringContainsString('invalid or has expired', $this->get("/reset-password?u={$m[1]}&token={$m[2]}")->body);
        $mine = $this->jar;
        $this->jar = $other;
        $this->assertSame(302, $this->get('/account')->status);
        $this->jar = [];
        $this->assertNotNull($this->loginCookie($this->login('Test User', 'brand new pass')));
        // Unknown accounts get the same response and no mail.
        $n = count($this->mail->sent);
        $this->assertStringContainsString('If an account matches', $this->post('/forgot-password', ['username' => 'nobody@nowhere'])->body);
        $this->assertCount($n, $this->mail->sent);
        unset($mine);
    }

    public function testLegacyResetLinkStillWorks(): void
    {
        $r = $this->get('/app.php/user/reset_password?u=900005&token=legacyresettoken');
        $this->assertRedirect('/reset-password?u=900005&token=legacyresettoken', $r, 301);
        $this->assertSame('private, no-store', $r->header('Cache-Control'));
        $this->assertSame('no-referrer', $r->header('Referrer-Policy'));
        $this->assertStringContainsString('Set password and log in', $this->get($r->header('Location'))->body);
        $r = $this->post('/reset-password', ['u' => '900005', 'token' => 'legacyresettoken', 'password' => 'brand new pass', 'password_confirm' => 'brand new pass']);
        $this->assertRedirect('/account?msg=reset', $r);
    }

    public function testResetActivatesEmailUnconfirmedAccount(): void
    {
        $this->get('/forgot-password');
        $this->post('/forgot-password', ['username' => 'Test Inactive']);
        preg_match('#/reset-password\?u=(\d+)&token=([\w-]+)#', $this->mail->last()['body'], $m);
        $this->post('/reset-password', ['u' => $m[1], 'token' => $m[2], 'password' => 'brand new pass', 'password_confirm' => 'brand new pass']);
        $this->assertSame('active', $this->db()->value('SELECT status FROM users WHERE id = 900007'));
    }

    public function testDevicesListAndSignOut(): void
    {
        $this->login();
        $first = $this->jar;
        $this->jar = [];
        $this->login();
        $page = $this->get('/account');
        // Two new logins plus the imported phpBB "remember me" key of this user.
        $this->assertSame(3, substr_count($page->body, 'name="token_id"'));
        $this->assertStringContainsString('old forum login', $page->body);
        $this->post('/account/devices', ['all' => '1']);
        $this->assertStatus(200, $this->get('/account'));
        $this->jar = $first;
        $this->assertSame(302, $this->get('/account')->status, 'other device signed out');
    }

    public function testCredentialChangesInvalidateOutstandingLinks(): void
    {
        $this->login();
        foreach (['email' => ['email' => 'new@example.ac.uk'],
                  'password' => ['password' => 'another password', 'password_confirm' => 'another password']] as $path => $fields) {
            $this->post('/forgot-password', ['username' => 'Test User']);
            preg_match('#/reset-password\?u=(\d+)&token=([\w-]+)#', $this->mail->last()['body'], $m);
            $form = $this->get($m[0]);
            $this->assertSame('no-referrer', $form->header('Referrer-Policy'));
            $this->assertStringContainsString('action="/reset-password"', $form->body);
            $this->assertStatus(303, $this->post('/account/' . $path, $fields + ['current_password' => self::PASSWORD]));
            $this->assertStatus(400, $this->post('/reset-password', ['u' => $m[1], 'token' => $m[2],
                'password' => 'obsolete link', 'password_confirm' => 'obsolete link']));
        }
    }

    public function testInvalidNewPasswordsLeaveAccountUnchanged(): void
    {
        $this->login();
        $hash = fn () => $this->db()->value("SELECT password_hash FROM users WHERE username = 'Test User'");
        $before = $hash();
        foreach ([[str_repeat('x', 73), 'shorter password'], ["abcdefgh\0xyz", 'invalid character'], ['éééé', 'at least 8 characters']] as [$pw, $msg]) {
            $r = $this->post('/account/password', ['current_password' => self::PASSWORD, 'password' => $pw, 'password_confirm' => $pw]);
            $this->assertStatus(400, $r);
            $this->assertStringContainsString($msg, $r->body);
        }
        $this->assertSame($before, $hash());
    }

    /** The stored hash changes between reading the account and creating the session. */
    public function testPasswordHashChangedDuringLogin(): void
    {
        foreach ([self::PASSWORD => 303, 'a different password' => 409] as $newPassword => $status) {
            $this->logoutJar();
            $this->get('/login');
            $new = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 4]);
            $fired = false;
            $clock = new class(self::NOW, function () use ($new, &$fired) {
                // RateLimiter::blocked() runs after login() has read the account.
                if (!$fired && in_array('blocked', array_column(debug_backtrace(), 'function'), true)) {
                    $fired = true;
                    $this->db()->run("UPDATE users SET password_hash = ? WHERE username = 'Test User'", [$new]);
                }
            }) implements \Cosmo\Clock {
                public function __construct(private int $t, private \Closure $hook) {}
                public function now(): int
                {
                    ($this->hook)();
                    return $this->t;
                }
            };
            $this->db()->run("UPDATE users SET password_hash = ? WHERE username = 'Test User'",
                [password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 5])]);
            $this->app = new \Cosmo\App($this->app->config, $clock, $this->mail);
            $r = $this->post('/login', ['username' => 'Test User', 'password' => self::PASSWORD, 'redirect' => '/']);
            $this->assertTrue($fired);
            $this->assertStatus($status, $r);
            $this->assertSame($status === 303, isset($this->jar['cc_login']));
            $this->assertSame($new, $this->db()->value("SELECT password_hash FROM users WHERE username = 'Test User'"), 'newer hash kept');
        }
    }

    public function testPasswordChangeSignsOutOtherDevices(): void
    {
        $this->login();
        $first = $this->jar;
        $this->jar = [];
        $this->login();
        $r = $this->post('/account/password', ['current_password' => self::PASSWORD, 'password' => 'another password', 'password_confirm' => 'another password']);
        $this->assertRedirect('/account?msg=pwchanged', $r);
        $this->assertStatus(200, $this->get('/account'));
        $this->jar = $first;
        $this->assertSame(302, $this->get('/account')->status);
        $this->jar = [];
        $this->login('Test User', 'another password');
        $r = $this->post('/account/password', ['current_password' => 'nope', 'password' => 'x23456789', 'password_confirm' => 'x23456789']);
        $this->assertStringContainsString('not correct', $r->body);
    }

    public function testBanRevokesTokens(): void
    {
        $this->login();
        $user = $this->jar;
        $this->jar = [];
        $this->login('Test Admin');
        $this->post('/admin/users/900003', ['action' => 'ban']);
        $this->jar = $user;
        $this->assertSame(302, $this->get('/account')->status);
    }

    public function testLoginRateLimit(): void
    {
        $this->configOverrides = ['rate_limits' => ['login_ip' => [3, 600]]];
        $this->newApp();
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(200, $this->login('Test User', 'wrong')->status);
        }
        $r = $this->login('Test User', self::PASSWORD);
        $this->assertStatus(429, $r);
        $this->assertNotNull($r->header('Retry-After'));
    }

    public function testPerAccountLoginLimitCoversNameVariants(): void
    {
        $this->configOverrides = ['rate_limits' => ['login_user' => [3, 600]]];
        $this->newApp();
        $email = (string) $this->db()->value("SELECT email FROM users WHERE username = 'Test User'");
        foreach (['Test User', "Test   User", "test\tuser"] as $variant) {
            $this->assertSame(200, $this->login($variant, 'wrong')->status);
        }
        // Same account via its email address: already locked.
        $this->assertStatus(429, $this->login(strtoupper($email), self::PASSWORD));
    }

    public function testDomainPatternsMatchTheDomainOnly(): void
    {
        $m = [AccountController::class, 'matchDomainPattern'];
        $this->assertTrue($m('*iucaa*in', 'x@iucaa.ernet.in'));
        $this->assertFalse($m('*iucaa*in', 'iucaa@evil.in'));
        $this->assertFalse($m('*.eth*.ch', 'a.eth@evil.ch'));
        $this->assertTrue($m('*.eth*.ch', 'a@phys.ethz.ch'));
        $this->assertTrue($m('*@*\\.ac\\...', 'a@sussex.ac.uk'));
        $this->assertFalse($m('*@*\\.ac\\...', 'a@evil.ac.com'));
        $this->assertTrue($m('*uni...ch', 'a@unige.ch'));
        $this->assertTrue($m('*.cern.ch', 'a@cern.ch'));
        $this->assertFalse($m('*.cern.ch', 'a@evilcern.ch'));
        $this->assertFalse($m('*edu', 'edu@example.com'));
        $this->assertTrue($m('*edu', 'a@x.edu'));
    }
}
