<?php
declare(strict_types=1);

/**
 * Daily arXiv import (replaces the legacy arxiv_cron.php). Run from cron after arXiv's announcement:
 *   cd /path/to/site && php bin/arxiv_cron.php
 */
use Cosmo\Arxiv\ArxivImporter;
use Cosmo\Cache\PageCache;
use Cosmo\Db\Database;
use Cosmo\Settings;

require __DIR__ . '/bootstrap.php';
$config = cosmo_cli_config($argv);

$arxivDb = new Database($config['arxiv_db']);
ArxivImporter::createTables($arxivDb);
$importer = new ArxivImporter($arxivDb);
$main = ['astro-ph', 'hep-ph', 'hep-th', 'gr-qc'];
$others = ['quant-ph', 'physics', 'math', 'math-ph', 'hep-ex', 'cs', 'stat'];

$date = null;
$primary = null; // astro-ph's listing date: the site only moves on to a new day once it has arrived
foreach ($main as $i => $cat) {
    $d = $importer->importCategory($cat, $date);
    echo "$cat " . ($d ?? 'FAILED') . "\n";
    if ($i === 0) {
        $primary = $d;
    }
    if ($d !== null && ($date === null || $d > $date)) {
        $date = $d;
    }
}
if ($primary !== null) {
    $settings = new Settings(new Database($config['site_db']));
    $old = $settings->get('arxiv_new_date');
    if ($primary > $old) {
        $settings->set('arxiv_new_date', $primary);
    }
}
foreach ($others as $cat) {
    $d = $importer->importCategory($cat, $date);
    echo "$cat " . ($d ?? 'FAILED') . "\n";
}
(new PageCache($config['var_dir'] . '/cache'))->clear();
