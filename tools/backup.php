<?php
// Safe copy of the database (works while the site is running).
//   php tools/backup.php            -> backups\signin-YYYY-MM-DD-HHMM.sqlite, keeps the newest 14
// Settings (config.php): backup_dir, backup_keep.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/lib/bootstrap.php';
require_once __DIR__ . '/backup_lib.php';

try {
    $file = make_backup('nightly');
    echo "Backup saved: $file\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Backup failed: ' . $e->getMessage() . "\n");
    exit(1);
}
