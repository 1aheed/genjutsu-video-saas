<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

// Run every minute:  * * * * * php /path/to/cron.php
// Or by URL:         https://your-site/cron.php?key=CRON_KEY  (key is in Admin > Settings)
$cli = PHP_SAPI === 'cli';
if (!$cli && !hash_equals(setting('cron_key'), (string) ($_GET['key'] ?? ''))) {
    http_response_code(403);
    exit('Forbidden');
}
@set_time_limit(280);
$started = time();
$checked = 0;

// 1) Move running jobs forward
$rows = db()->query('SELECT * FROM jobs WHERE status IN ("queued","in_progress") ORDER BY id LIMIT 50')->fetchAll();
foreach ($rows as $job) {
    if (time() - $started > 240) {
        break;
    }
    job_refresh($job);
    $checked++;
}

// 2) Stuck "submitting" or "downloading" jobs (server crashed mid-way): fail and refund
$stuck = db()->prepare('SELECT * FROM jobs WHERE status IN ("submitting","downloading") AND updated_at < ?');
$stuck->execute([now() - 1800]);
foreach ($stuck->fetchAll() as $job) {
    fail_job($job, 'The job got stuck and was canceled.');
}

// 3) Delete old finished videos
$days = max(1, (int) setting('keep_days'));
$old = db()->prepare('SELECT * FROM jobs WHERE status IN ("done","failed") AND updated_at < ?');
$old->execute([now() - $days * 86400]);
$removed = 0;
foreach ($old->fetchAll() as $job) {
    if ($job['output_file'] !== '') {
        delete_job_files($job);
        db()->prepare('UPDATE jobs SET output_file = "" WHERE id = ?')->execute([$job['id']]);
        $removed++;
    }
}

header('Content-Type: text/plain');
echo "checked $checked jobs, removed $removed old videos\n";
