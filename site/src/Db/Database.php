<?php
declare(strict_types=1);

namespace Cosmo\Db;

use PDO;
use PDOStatement;

/**
 * Thin PDO/SQLite wrapper. Every connection: WAL (unless read-only), busy_timeout, foreign keys.
 */
final class Database
{
    public readonly PDO $pdo;

    public function __construct(public readonly string $path, bool $readOnly = false, bool $immutable = false)
    {
        if ($readOnly) {
            // immutable=1 skips all locking; only for a file nobody writes (e.g. the arxiv.db copy in dev).
            $dsn = 'sqlite:file:' . $path . '?mode=ro' . ($immutable ? '&immutable=1' : '');
            $this->pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } else {
            $this->pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        if (!$readOnly) {
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->pdo->exec('PRAGMA synchronous = NORMAL');
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    /** @param array<int|string,mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $key = is_int($k) ? $k + 1 : (str_starts_with($k, ':') ? $k : ':' . $k);
            $type = match (true) {
                is_int($v), is_bool($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $st->bindValue($key, is_bool($v) ? (int) $v : $v, $type);
        }
        $st->execute();
        return $st;
    }

    /** @return array<string,mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function value(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** @return list<mixed> */
    public function column(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    public function exec(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    public function lastId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Run $fn in a write transaction (BEGIN IMMEDIATE so lock waits happen up front, honouring busy_timeout).
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function tx(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $fn();
        }
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $r = $fn();
            $this->pdo->exec('COMMIT');
            return $r;
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** "?,?,?" for an IN list */
    public static function placeholders(int $n): string
    {
        return $n > 0 ? implode(',', array_fill(0, $n, '?')) : 'NULL';
    }
}
