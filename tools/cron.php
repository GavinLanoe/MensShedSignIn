<?php
// Run from a timed job every 10 minutes:  */10 * * * * php /path/to/MensShedSignIn/tools/cron.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/reports.php';
$done = run_due_reports();
echo $done ? implode("\n", $done) . "\n" : "Nothing due\n";
