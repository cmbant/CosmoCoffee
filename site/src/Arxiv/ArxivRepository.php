<?php
declare(strict_types=1);

namespace Cosmo\Arxiv;

use Cosmo\Db\Database;

/**
 * Read access to arxiv.db (tables ARXIV_NEW, ARXIV_REPLACE; schema unchanged from the legacy site).
 * Port of the legacy ArxivDatabase query methods.
 */
final class ArxivRepository
{
    public function __construct(public readonly Database $db) {}

    /**
     * @param list<string> $cats
     * @return list<array<string,mixed>>
     */
    public function queryNew(?string $dateStart, ?string $dateEnd, array $cats, ?string $tagPattern = null): array
    {
        [$where, $params] = $this->conditions($dateStart, $dateEnd, $cats);
        if ($tagPattern !== null) {
            $where[] = 'arxiv_tag LIKE ?';
            $params[] = $tagPattern;
        }
        return $this->db->all('SELECT arxiv_tag, date, arxiv, title, authors, comments, abstract FROM ARXIV_NEW'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : ''), $params);
    }

    /** @return list<array<string,mixed>> */
    public function queryReplace(?string $dateStart, ?string $dateEnd, array $cats): array
    {
        [$where, $params] = $this->conditions($dateStart, $dateEnd, $cats);
        return $this->db->all('SELECT arxiv_tag, date, arxiv, title, authors, comments FROM ARXIV_REPLACE'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : ''), $params);
    }

    /** @return array{0:list<string>,1:list<string>} */
    private function conditions(?string $dateStart, ?string $dateEnd, array $cats): array
    {
        $where = [];
        $params = [];
        if ($dateStart !== null && $dateStart === $dateEnd) {
            $where[] = 'date = ?';
            $params[] = $dateStart;
        } else {
            if ($dateStart !== null) {
                $where[] = 'date >= ?';
                $params[] = $dateStart;
            }
            if ($dateEnd !== null) {
                $where[] = 'date <= ?';
                $params[] = $dateEnd;
            }
        }
        if ($cats) {
            $where[] = 'arxiv IN (' . Database::placeholders(count($cats)) . ')';
            array_push($params, ...$cats);
        }
        return [$where, $params];
    }

    /**
     * @param list<string> $tags
     * @return array<string,array<string,mixed>> keyed by arxiv_tag
     */
    public function papersByTags(array $tags): array
    {
        $tags = array_values(array_unique($tags));
        $out = [];
        foreach (array_chunk($tags, 500) as $chunk) {
            foreach ($this->db->all('SELECT arxiv_tag, date, arxiv, title, authors, comments, abstract FROM ARXIV_NEW WHERE arxiv_tag IN ('
                . Database::placeholders(count($chunk)) . ')', $chunk) as $row) {
                $out[$row['arxiv_tag']] = $row;
            }
        }
        $missing = array_values(array_diff($tags, array_keys($out)));
        foreach (array_chunk($missing, 500) as $chunk) {
            foreach ($this->db->all("SELECT arxiv_tag, date, arxiv, title, authors, comments, '' AS abstract FROM ARXIV_REPLACE WHERE arxiv_tag IN ("
                . Database::placeholders(count($chunk)) . ')', $chunk) as $row) {
                $out[$row['arxiv_tag']] = $row;
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public function paper(string $tag): ?array
    {
        return $this->db->one('SELECT arxiv_tag, date, arxiv, title, authors, comments, abstract FROM ARXIV_NEW WHERE arxiv_tag = ?', [$tag])
            ?? $this->db->one("SELECT arxiv_tag, date, arxiv, title, authors, comments, '' AS abstract FROM ARXIV_REPLACE WHERE arxiv_tag = ?", [$tag]);
    }

    public function latestDate(array $cats): ?string
    {
        $v = $this->db->value('SELECT MAX(date) FROM ARXIV_NEW WHERE arxiv IN (' . Database::placeholders(count($cats)) . ')', $cats);
        return $v === null ? null : (string) $v;
    }

    public function hasDate(string $date): bool
    {
        return $this->db->value('SELECT 1 FROM ARXIV_NEW WHERE date = ? LIMIT 1', [$date]) !== null;
    }

    /** Announcement dates <= $date, newest first. */
    public function datesBefore(string $date, int $limit): array
    {
        return array_map('strval', $this->db->column('SELECT DISTINCT date FROM ARXIV_NEW WHERE date <= ? ORDER BY date DESC LIMIT ' . (int) $limit, [$date]));
    }

    public function datesAfter(string $date, int $limit): array
    {
        return array_map('strval', $this->db->column('SELECT DISTINCT date FROM ARXIV_NEW WHERE date > ? ORDER BY date ASC LIMIT ' . (int) $limit, [$date]));
    }

    public static function isValidTag(string $tag): bool
    {
        return (bool) preg_match('#^(\d{4}\.\d{4,5}|[a-z][a-z\-]+(\.[A-Z]{2})?/\d{7})$#D', $tag);
    }

    /** Normalise user input "arXiv:2301.01234v2" -> "2301.01234"; returns '' if not an arXiv id. */
    public static function normaliseTag(string $in): string
    {
        $t = trim($in);
        $t = preg_replace('#^(https?://)?(www\.)?arxiv\.org/(abs|pdf)/#i', '', $t) ?? $t;
        $t = preg_replace('#^arxiv:#i', '', $t) ?? $t;
        $t = preg_replace('#(\.pdf)$#i', '', $t) ?? $t;
        $t = preg_replace('#v\d+$#', '', $t) ?? $t;
        return self::isValidTag($t) ? $t : '';
    }
}
