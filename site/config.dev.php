<?php
// Development config (devcontainer, http://localhost:8081). Committed: contains no secrets.
$c = require __DIR__ . '/config.php.dist';
$c['site_db'] = __DIR__ . '/var/site.db';
$c['arxiv_db'] = getenv('COSMO_ARXIV_DB') ?: __DIR__ . '/tests/fixtures/arxiv_sample.db';
$c['arxiv_db_immutable'] = true;
$c['base_url'] = 'http://localhost:8081';
$c['secret'] = 'dev-secret-not-for-production';
$c['debug'] = true;
$c['smtp'] = ['host' => getenv('SMTP_HOST') ?: 'mailpit', 'port' => (int) (getenv('SMTP_PORT') ?: 1025), 'secure' => '', 'from' => 'coffeepot@cosmocoffee.info', 'from_name' => 'CosmoCoffee (dev)'];
return $c;
