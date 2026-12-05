<?php
// Web address for a timed job: cron.php?key=... (the key is shown on Reports → Email reports).
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/reports.php';

header('Content-Type: text/plain; charset=utf-8');
$key = (string)($_GET['key'] ?? '');
if (setting('cron_key') === '' || !hash_equals(setting('cron_key'), $key)) {
    http_response_code(403);
    exit("Wrong key\n");
}
$done = run_due_reports();
echo $done ? implode("\n", $done) . "\n" : "Nothing due\n";
