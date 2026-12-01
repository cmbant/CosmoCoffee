<?php
declare(strict_types=1);

namespace Cosmo\Auth;

/** Per-request view of who is logged in. Anonymous = $user null; no server state is created for them. */
final class Session
{
    /** @var list<array{name:string,value:string,options:array}> cookies to add to the response */
    public array $cookies = [];

    /**
     * @param array<string,mixed>|null $user  users row
     * @param array<string,mixed>|null $token login_tokens row
     */
    public function __construct(public ?array $user = null, public ?array $token = null, public string $csrf = '') {}

    public function loggedIn(): bool
    {
        return $this->user !== null;
    }

    public function id(): int
    {
        return $this->user ? (int) $this->user['id'] : 0;
    }

    public function username(): string
    {
        return $this->user ? (string) $this->user['username'] : '';
    }

    public function isStaff(): bool
    {
        return $this->user !== null && in_array($this->user['role'], ['moderator', 'admin'], true);
    }

    public function isAdmin(): bool
    {
        return $this->user !== null && $this->user['role'] === 'admin';
    }

    public function addCookie(string $name, string $value, array $options): void
    {
        $this->cookies[] = ['name' => $name, 'value' => $value, 'options' => $options];
    }
}
