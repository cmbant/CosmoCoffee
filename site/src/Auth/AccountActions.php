<?php
declare(strict_types=1);

namespace Cosmo\Auth;

use Cosmo\App;
use Cosmo\Http\HttpException;

/** Activate / ban / delete an account: shared by the admin user list and the signed links in registration emails. */
final class AccountActions
{
    public const REVIEW_TTL = 60 * 86400;

    public function __construct(private App $app) {}

    public function activate(array $u): void
    {
        $this->app->db()->run("UPDATE users SET status = 'active', inactive_reason = 0 WHERE id = ?", [$u['id']]);
        if ($u['status'] === 'inactive' && $u['email'] !== '') {
            try {
                $this->app->mailer()->send((string) $u['email'], 'Your CosmoCoffee account is active',
                    "Hello {$u['username']},\n\nYour CosmoCoffee account has been activated. You can log in at\n" . $this->app->baseUrl() . "/login\n\n-- CosmoCoffee\n");
            } catch (\Throwable $e) {
                error_log('Activation mail failed: ' . $e->getMessage());
            }
        }
    }

    public function ban(array $u): void
    {
        $db = $this->app->db();
        $db->run("UPDATE users SET status = 'banned' WHERE id = ?", [$u['id']]);
        $db->run('DELETE FROM login_tokens WHERE user_id = ?', [$u['id']]);
        $db->run('DELETE FROM user_tokens WHERE user_id = ?', [$u['id']]);
    }

    public function delete(array $u): void
    {
        if ($u['status'] !== 'inactive' || (int) $u['post_count'] > 0) {
            throw new HttpException(400, 'Only inactive users without posts can be deleted.');
        }
        $this->app->db()->run('DELETE FROM users WHERE id = ?', [$u['id']]);
    }

    /**
     * Signature for the review links. Covers the email and registration time as well as the id, because
     * SQLite can reuse the id of a deleted user.
     */
    public function reviewSignature(array $u): string
    {
        return LoginTokens::b64(hash_hmac('sha256', 'review|' . $u['id'] . '|' . $u['registered'] . '|' . $u['email'], (string) $this->app->config['secret'], true));
    }

    /** The account a review link refers to, if the link is genuine and the account still awaits approval. */
    public function pendingForReview(int $id, string $signature): ?array
    {
        $u = $this->app->db()->one("SELECT u.*, p.affiliation, p.interests FROM users u LEFT JOIN user_profile p ON p.user_id = u.id
            WHERE u.id = ? AND u.status = 'inactive' AND u.inactive_reason = 3 AND u.registered > ?",
            [$id, $this->app->clock->now() - self::REVIEW_TTL]);
        return $u !== null && hash_equals($this->reviewSignature($u), $signature) ? $u : null;
    }

    /** Where registrations needing approval are announced: config admin_email, else the CoffeePot account. */
    public function adminEmail(): string
    {
        return (string) (($this->app->config['admin_email'] ?? '')
            ?: $this->app->db()->value("SELECT email FROM users WHERE username_clean = 'coffeepot' AND role = 'admin' AND status = 'active'")
            ?: ($this->app->config['smtp']['from'] ?? ''));
    }
}
