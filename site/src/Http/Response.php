<?php
declare(strict_types=1);

namespace Cosmo\Http;

final class Response
{
    /** @var array<string,string> header name => value (single-valued) */
    public array $headers = [];
    /** @var list<array{name:string,value:string,options:array}> */
    public array $cookies = [];
    /** If set, the body is streamed from this file instead of $body. */
    public ?string $file = null;

    public function __construct(public string $body = '', public int $status = 200, array $headers = [])
    {
        foreach ($headers as $k => $v) {
            $this->setHeader($k, $v);
        }
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function text(string $body, int $status = 200, string $type = 'text/plain'): self
    {
        return new self($body, $status, ['Content-Type' => $type . '; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $status, ['Content-Type' => 'application/json']);
    }

    public static function redirect(string $url, int $status = 302): self
    {
        $url = str_replace(["\r", "\n", "\0"], '', $url);
        if (preg_match('#^[/\\\\]{2}#', $url)) {
            $url = '/'; // never a protocol-relative (off-site) target
        }
        $r = new self('', $status, ['Location' => $url]);
        return $r;
    }

    public function setHeader(string $name, string $value): self
    {
        // Normalise header name case so lookups are predictable.
        $name = implode('-', array_map('ucfirst', explode('-', strtolower($name))));
        $this->headers[$name] = str_replace(["\r", "\n", "\0"], '', $value);
        return $this;
    }

    public function header(string $name): ?string
    {
        $name = implode('-', array_map('ucfirst', explode('-', strtolower($name))));
        return $this->headers[$name] ?? null;
    }

    /**
     * @param array{expires?:int,max_age?:int,path?:string,secure?:bool,httponly?:bool,samesite?:string} $options
     *        max_age null/absent = session cookie
     */
    public function setCookie(string $name, string $value, array $options = []): self
    {
        $this->cookies[] = ['name' => $name, 'value' => $value, 'options' => $options + [
            'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
        ]];
        return $this;
    }

    public function expireCookie(string $name, string $path = '/'): self
    {
        return $this->setCookie($name, '', ['max_age' => 0, 'path' => $path]);
    }

    /** Render a cookie as a Set-Cookie header value (also used by tests). */
    public static function cookieHeader(array $c, int $now): string
    {
        $o = $c['options'];
        $s = $c['name'] . '=' . rawurlencode($c['value']);
        if (isset($o['max_age'])) {
            $s .= '; Max-Age=' . (int) $o['max_age'];
            $s .= '; Expires=' . gmdate('D, d M Y H:i:s', $now + (int) $o['max_age']) . ' GMT';
        }
        $s .= '; Path=' . ($o['path'] ?? '/');
        if (!empty($o['secure'])) {
            $s .= '; Secure';
        }
        if (!empty($o['httponly'])) {
            $s .= '; HttpOnly';
        }
        if (!empty($o['samesite'])) {
            $s .= '; SameSite=' . $o['samesite'];
        }
        return $s;
    }

    /** Emit to the SAPI. Only called from public/index.php. */
    public function send(bool $headOnly = false): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $k => $v) {
            header($k . ': ' . $v);
        }
        $now = time();
        foreach ($this->cookies as $c) {
            header('Set-Cookie: ' . self::cookieHeader($c, $now), false);
        }
        if ($headOnly) {
            return;
        }
        if ($this->file !== null) {
            readfile($this->file);
        } else {
            echo $this->body;
        }
    }
}
