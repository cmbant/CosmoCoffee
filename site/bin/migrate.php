<?php
declare(strict_types=1);

// Apply pending schema migrations to site.db.  Usage: php bin/migrate.php [--config=path]
require __DIR__ . '/bootstrap.php';
$config = cosmo_cli_config($argv);
@mkdir(dirname($config['site_db']), 0775, true);
$db = new Cosmo\Db\Database($config['site_db']);
$applied = (new Cosmo\Db\Migrator($db, dirname(__DIR__) . '/migrations'))->migrate();
echo $applied ? 'Applied: ' . implode(', ', $applied) . "\n" : "Up to date.\n";
