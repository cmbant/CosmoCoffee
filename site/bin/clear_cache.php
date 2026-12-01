<?php
declare(strict_types=1);

// Drop all cached anonymous pages (e.g. after deploying new templates/CSS).  Usage: php bin/clear_cache.php [--config=path]
require __DIR__ . '/bootstrap.php';
$config = cosmo_cli_config($argv);
(new Cosmo\Cache\PageCache($config['var_dir'] . '/cache'))->clear();
echo "Page cache cleared.\n";
