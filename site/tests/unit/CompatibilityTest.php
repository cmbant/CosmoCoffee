<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit;

use PHPUnit\Framework\TestCase;

/** Production is PHP 8.2 + SQLite 3.37.2 (pair.com); fail loudly if the container drifts. */
final class CompatibilityTest extends TestCase
{
    public function testProductionVersions(): void
    {
        $this->assertLessThan(80300, PHP_VERSION_ID, 'Container PHP must match production (8.2) until production is upgraded');
        $this->assertGreaterThanOrEqual(80200, PHP_VERSION_ID);
        $pdo = new \PDO('sqlite::memory:');
        $this->assertSame('3.37.2', $pdo->query('SELECT sqlite_version()')->fetchColumn());
        $pdo->exec('CREATE VIRTUAL TABLE f USING fts5(x)');
        $this->assertSame('{}', $pdo->query("SELECT json('{}')")->fetchColumn());
    }
}
