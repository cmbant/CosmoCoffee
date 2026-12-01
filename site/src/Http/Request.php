<?php
declare(strict_types=1);

namespace Cosmo\Http;

/** Immutable-ish HTTP request. Built from superglobals only in public/index.php; tests build it directly. */
final class Request
{
    /** Attributes set by the app during handling (route params, current user...). */
    public array $attributes = [];

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,string> $cookies
     * @param array<string,string> $headers lower-case names
     * @param array<string,mixed> $server
     * @param array<string,mixed> $files
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly array $cookies = [],
        public readonly array $headers = [],
        public readonly array $server = [],
        public readonly array $files = [],
    ) {}

    public static function fromGlobals(): self
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            rawurldecode($path) === '' ? '/' : rawurldecode($path),
            $_GET,
            $_POST,
            array_map('strval', array_filter($_COOKIE, 'is_string')),
            $headers,
            $_SERVER,
            $_FILES,
        );
    }

    /** Convenience constructor for tests. */
    public static function create(string $method, string $uri, array $post = [], array $cookies = [], array $headers = [], array $server = [], array $files = []): self
    {
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $query);
        $headers = array_change_key_case($headers, CASE_LOWER);
        $server += ['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_URI' => $uri, 'HTTPS' => 'on', 'QUERY_STRING' => (string) (parse_url($uri, PHP_URL_QUERY) ?? '')];
        $headers += ['host' => 'cosmocoffee.info'];
        return new self(strtoupper($method), rawurldecode($path), $query, $post, $cookies, $headers, $server, $files);
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function isGetLike(): bool
    {
        return $this->method === 'GET' || $this->method === 'HEAD';
    }

    /** String query parameter ('' if missing or not a scalar). */
    public function q(string $name, string $default = ''): string
    {
        $v = $this->query[$name] ?? $default;
        return is_scalar($v) ? trim((string) $v) : $default;
    }

    public function qInt(string $name, int $default = 0): int
    {
        $v = $this->q($name);
        return preg_match('/^-?\d{1,9}$/', $v) ? (int) $v : $default;
    }

    public function hasQ(string $name): bool
    {
        return array_key_exists($name, $this->query);
    }

    /** String POST field. */
    public function p(string $name, string $default = ''): string
    {
        $v = $this->post[$name] ?? $default;
        return is_scalar($v) ? (string) $v : $default;
    }

    public function pInt(string $name, int $default = 0): int
    {
        $v = trim($this->p($name));
        return preg_match('/^-?\d{1,9}$/', $v) ? (int) $v : $default;
    }

    /** @return list<string> */
    public function pArray(string $name): array
    {
        $v = $this->post[$name] ?? [];
        return is_array($v) ? array_values(array_map('strval', array_filter($v, 'is_scalar'))) : [];
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function remoteAddr(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '');
    }

    public function userAgent(): string
    {
        return mb_substr($this->header('user-agent'), 0, 300);
    }

    /** Path + query string as requested. */
    public function uri(): string
    {
        $qs = http_build_query($this->query);
        return $this->path . ($qs !== '' ? '?' . $qs : '');
    }

    public function withAttribute(string $k, mixed $v): self
    {
        $this->attributes[$k] = $v;
        return $this;
    }
}
