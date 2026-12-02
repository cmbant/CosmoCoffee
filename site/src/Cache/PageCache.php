<?php
declare(strict_types=1);

namespace Cosmo\Cache;

/**
 * File cache of rendered anonymous pages, keyed by canonical URL. A hit touches no database.
 * Invalidation: clear() bumps a generation number stored in a small file; old entries are
 * garbage-collected by gc() from the daily cron.
 */
final class PageCache
{
    private ?int $gen = null;

    public function __construct(private string $dir) {}

    private function generation(): int
    {
        if ($this->gen === null) {
            $v = @file_get_contents($this->dir . '/generation');
            $this->gen = $v === false ? 0 : (int) $v;
        }
        return $this->gen;
    }

    private function file(string $key): string
    {
        $h = sha1($this->generation() . '|' . $key);
        return $this->dir . '/pages/' . substr($h, 0, 2) . '/' . $h;
    }

    /** @return array{type:string,body:string,age:int,ttl:int}|null */
    public function get(string $key, int $now): ?array
    {
        $f = $this->file($key);
        $raw = @file_get_contents($f);
        if ($raw === false) {
            return null;
        }
        $nl = strpos($raw, "\n");
        if ($nl === false) {
            return null;
        }
        $meta = json_decode(substr($raw, 0, $nl), true);
        if (!is_array($meta) || ($meta['expires'] ?? 0) < $now) {
            return null;
        }
        return ['type' => (string) $meta['type'], 'body' => substr($raw, $nl + 1), 'age' => max(0, $now - (int) $meta['created']),
            'ttl' => max(0, (int) $meta['expires'] - $now)];
    }

    public function put(string $key, string $type, string $body, int $ttl, int $now): void
    {
        $f = $this->file($key);
        $dir = dirname($f);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = $f . '.' . bin2hex(random_bytes(4));
        $meta = json_encode(['type' => $type, 'created' => $now, 'expires' => $now + $ttl, 'key' => $key]);
        if (@file_put_contents($tmp, $meta . "\n" . $body) !== false) {
            @rename($tmp, $f);
        }
    }

    public function clear(): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        $next = $this->generation() + 1;
        $tmp = $this->dir . '/generation.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, (string) $next);
        rename($tmp, $this->dir . '/generation');
        $this->gen = $next;
    }

    /** Remove cache files older than $maxAge seconds. */
    public function gc(int $maxAge, int $now): int
    {
        $n = 0;
        foreach (glob($this->dir . '/pages/*/*') ?: [] as $f) {
            if (@filemtime($f) < $now - $maxAge && @unlink($f)) {
                $n++;
            }
        }
        return $n;
    }
}
