<?php
declare(strict_types=1);

/**
 * Daily maintenance: purge expired login/user tokens and rate-limit rows, garbage-collect the page
 * cache, delete old request logs and orphan uploads, back up site.db (14 daily + 8 weekly, gzipped),
 * refresh Cloudflare IP ranges.
 */
use Cosmo\Auth\LoginTokens;
use Cosmo\Cache\PageCache;
use Cosmo\Db\Database;
use Cosmo\Security\RateLimiter;
use Cosmo\SystemClock;

require __DIR__ . '/bootstrap.php';
$config = cosmo_cli_config($argv);
$clock = new SystemClock();
$now = $clock->now();
$db = new Database($config['site_db']);
$var = $config['var_dir'];

echo 'Expired login tokens purged: ' . (new LoginTokens($db, $clock))->purgeExpired() . "\n";
$db->run('DELETE FROM user_tokens WHERE expires <= ?', [$now]);
echo 'Rate-limit rows purged: ' . (new RateLimiter($config['ratelimit_db'], $clock, $config['rate_limits'] ?? []))->purge(2 * 86400) . "\n";
echo 'Page cache files removed: ' . (new PageCache($var . '/cache'))->gc(2 * 86400, $now) . "\n";

foreach (glob($var . '/logs/requests-*.tsv') ?: [] as $f) {
    if (filemtime($f) < $now - 14 * 86400) {
        unlink($f);
    }
}
// BibTeX lookups cached for a month at most.
foreach (glob($var . '/cache/bibtex/*.json') ?: [] as $f) {
    if (filemtime($f) < $now - 30 * 86400) {
        unlink($f);
    }
}
// Orphan uploads (never attached to a post) older than 2 days.
foreach ($db->all('SELECT id, physical_filename FROM attachments WHERE post_id = 0 AND filetime < ?', [$now - 2 * 86400]) as $a) {
    @unlink($config['files_dir'] . '/' . basename((string) $a['physical_filename']));
    $db->run('DELETE FROM attachments WHERE id = ?', [$a['id']]);
}

// Backup: VACUUM INTO a consistent snapshot, then gzip.
$dir = $var . '/backups';
@mkdir($dir, 0770, true);
$today = gmdate('Y-m-d', $now);
$snap = "$dir/site-$today.db";
if (!is_file("$snap.gz")) {
    @unlink($snap);
    $db->exec('VACUUM INTO ' . $db->pdo->quote($snap));
    $in = fopen($snap, 'rb');
    $out = gzopen("$snap.gz", 'wb6');
    while (!feof($in)) {
        gzwrite($out, (string) fread($in, 1 << 20));
    }
    fclose($in);
    gzclose($out);
    unlink($snap);
    echo "Backup: $snap.gz\n";
}
// Retention: keep the last 14 daily backups plus Sunday backups for 8 weeks.
foreach (glob("$dir/site-*.db.gz") ?: [] as $f) {
    if (!preg_match('/site-(\d{4}-\d{2}-\d{2})\.db\.gz$/', $f, $m)) {
        continue;
    }
    $age = ($now - strtotime($m[1] . ' UTC')) / 86400;
    $sunday = gmdate('w', (int) strtotime($m[1] . ' UTC')) === '0';
    if ($age > 14 && !($sunday && $age <= 56)) {
        unlink($f);
    }
}

// Cloudflare IP ranges (used to trust CF-Connecting-IP).
$fetchUrl = static function (string $url): string|false {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => true]);
    $out = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return is_string($out) && $code === 200 ? $out : false;
};
$v4 = $fetchUrl('https://www.cloudflare.com/ips-v4');
$v6 = $fetchUrl('https://www.cloudflare.com/ips-v6');
if ($v4 && $v6) {
    $lines = array_filter(array_map('trim', explode("\n", $v4 . "\n" . $v6)), static fn ($l) => preg_match('#^[0-9a-f:.]+/\d+$#i', $l));
    if (count($lines) > 5) {
        file_put_contents("$var/cloudflare_ips.txt.tmp", implode("\n", $lines) . "\n");
        rename("$var/cloudflare_ips.txt.tmp", "$var/cloudflare_ips.txt");
        echo 'Cloudflare ranges: ' . count($lines) . "\n";
    }
}
