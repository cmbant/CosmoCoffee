<?php
declare(strict_types=1);

namespace Cosmo\Security;

use Cosmo\Clock;
use Cosmo\Db\Database;

/**
 * Fixed-window counters in a separate SQLite file (keeps write contention off site.db).
 */
final class RateLimiter
{
    private ?Database $db = null;

    /** @param array<string,array{0:int,1:int}> $limits bucket => [max hits, window seconds] */
    public function __construct(private string $path, private Clock $clock, private array $limits) {}

    private function db(): Database
    {
        if ($this->db === null) {
            $this->db = new Database($this->path);
            $this->db->exec('CREATE TABLE IF NOT EXISTS hits (
                bucket TEXT NOT NULL, key TEXT NOT NULL, window INTEGER NOT NULL, count INTEGER NOT NULL,
                PRIMARY KEY (bucket, key, window)) WITHOUT ROWID');
        }
        return $this->db;
    }

    /**
     * Count a hit. Returns 0 if allowed, otherwise the number of seconds until the window resets.
     */
    public function hit(string $bucket, string $key): int
    {
        if (!isset($this->limits[$bucket])) {
            return 0;
        }
        [$max, $window] = $this->limits[$bucket];
        $now = $this->clock->now();
        $start = $now - ($now % $window);
        $count = (int) $this->db()->value(
            'INSERT INTO hits (bucket, key, window, count) VALUES (?,?,?,1)
             ON CONFLICT (bucket, key, window) DO UPDATE SET count = count + 1 RETURNING count',
            [$bucket, $key, $start]
        );
        return $count > $max ? max(1, $start + $window - $now) : 0;
    }

    /** Check without counting. */
    public function blocked(string $bucket, string $key): int
    {
        if (!isset($this->limits[$bucket])) {
            return 0;
        }
        [$max, $window] = $this->limits[$bucket];
        $now = $this->clock->now();
        $start = $now - ($now % $window);
        $count = (int) $this->db()->value('SELECT count FROM hits WHERE bucket = ? AND key = ? AND window = ?', [$bucket, $key, $start]);
        return $count >= $max ? max(1, $start + $window - $now) : 0;
    }

    public function reset(string $bucket, string $key): void
    {
        $this->db()->run('DELETE FROM hits WHERE bucket = ? AND key = ?', [$bucket, $key]);
    }

    public function purge(int $olderThanSeconds = 86400): int
    {
        return $this->db()->run('DELETE FROM hits WHERE window < ?', [$this->clock->now() - $olderThanSeconds])->rowCount();
    }

    /** Over-limit counters in the last $seconds, for the admin page. */
    public function recentBlocks(int $seconds = 86400): array
    {
        // Filter on each bucket's threshold in SQL so sub-threshold counters can't crowd out the real blocks.
        $conds = [];
        $args = [$this->clock->now() - $seconds];
        foreach ($this->limits as $bucket => $limit) {
            $conds[] = '(bucket = ? AND count > ?)';
            array_push($args, $bucket, (int) $limit[0]);
        }
        if (!$conds) {
            return [];
        }
        return $this->db()->all('SELECT bucket, key, window, count FROM hits WHERE window >= ? AND (' . implode(' OR ', $conds) . ') ORDER BY count DESC LIMIT 200', $args);
    }
}
