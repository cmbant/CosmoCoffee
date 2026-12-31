<?php
declare(strict_types=1);

/**
 * Bulk-expire old topics of a forum with "Show until" dates (jobs = 8, meetings = 9): topics started before
 * the given day (UTC) get the day before it as their "Show until" date. Topics that already have a date and
 * sticky topics are left alone. Only previews unless --apply is given.
 *
 *   php bin/expire_topics.php --forum=8 --before=2026-11-01 [--apply] [--config=path]
 */
use Cosmo\App;
use Cosmo\Controller\ArxivController;
use Cosmo\Forum\ForumService;

require __DIR__ . '/bootstrap.php';
$forum = (int) cosmo_opt($argv, 'forum', '0');
$before = (string) cosmo_opt($argv, 'before', '');
$app = new App(cosmo_cli_config($argv));
if (!in_array($forum, ForumService::SHOW_UNTIL_FORUMS, true) || !ArxivController::validDate($before) || $before > gmdate('Y-m-d')) {
    fwrite(STDERR, "Usage: php bin/expire_topics.php --forum=8|9 --before=YYYY-MM-DD (not in the future) [--apply]\n");
    exit(2);
}
$service = new ForumService($app);
$topics = $service->topicsToExpire($forum, $before);
echo count($topics) . " topics started before $before";
if ($topics) {
    echo ', newest: ' . gmdate('Y-m-d', (int) $topics[0]['created']) . ' ' . $topics[0]['title'];
}
echo "\n";
if (cosmo_opt($argv, 'apply') === '1') {
    echo 'Expired: ' . $service->expireTopics($forum, $before) . "\n";
} else {
    echo "Nothing changed. Add --apply to expire them.\n";
}
