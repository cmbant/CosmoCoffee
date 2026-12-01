<?php
declare(strict_types=1);

namespace Cosmo\Db;

/** Applies numbered plain-SQL migrations (migrations/NNN_name.sql), tracked with PRAGMA user_version. */
final class Migrator
{
    public function __construct(private Database $db, private string $dir) {}

    /** @return list<string> applied file names */
    public function migrate(): array
    {
        $current = (int) $this->db->value('PRAGMA user_version');
        $applied = [];
        $files = glob(rtrim($this->dir, '/') . '/*.sql') ?: [];
        sort($files);
        foreach ($files as $file) {
            $n = (int) basename($file);
            if ($n <= $current) {
                continue;
            }
            $sql = (string) file_get_contents($file);
            $this->db->tx(function () use ($sql, $n) {
                $this->db->exec($sql);
                $this->db->exec('PRAGMA user_version = ' . $n);
            });
            $applied[] = basename($file);
        }
        return $applied;
    }
}
