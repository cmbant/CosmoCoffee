<?php
declare(strict_types=1);

namespace Cosmo;

use Cosmo\Db\Database;

/** Key/value site settings stored in site.db (arxiv_new_date, default_arxives, default_arxiv_keys...). */
final class Settings
{
    /** @var array<string,string>|null */
    private ?array $cache = null;

    public const DEFAULTS = [
        'default_arxives' => 'astro-ph,hep-ph,hep-th,gr-qc',
        'default_arxiv_keys' => 'cosm[oi], inflat, CMB, dark (matter|energy), big bang, microwave background, primordial, quintess, matter power, galaxy (redshift )?survey, weak lens, universe, WMAP',
        'arxiv_new_date' => '',
    ];

    public function __construct(private Database $db) {}

    public function get(string $name): string
    {
        if ($this->cache === null) {
            $this->cache = [];
            foreach ($this->db->all('SELECT name, value FROM settings') as $row) {
                $this->cache[$row['name']] = (string) $row['value'];
            }
        }
        return $this->cache[$name] ?? (self::DEFAULTS[$name] ?? '');
    }

    public function set(string $name, string $value): void
    {
        $this->db->run('INSERT INTO settings (name, value) VALUES (?, ?) ON CONFLICT(name) DO UPDATE SET value = excluded.value', [$name, $value]);
        if ($this->cache !== null) {
            $this->cache[$name] = $value;
        }
    }

    /** @return list<string> */
    public static function toList(string $s): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $s)), static fn ($x) => $x !== ''));
    }
}
