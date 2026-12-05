<?php
declare(strict_types=1);

function backup_dir(): string
{
    global $CONFIG;
    $dir = $CONFIG['backup_dir'] ?? (APP_ROOT . '/backups');
    if (!is_dir($dir) && !mkdir($dir, 0770, true)) {
        throw new RuntimeException("Cannot create the backup folder $dir");
    }
    return $dir;
}

/** Copy the live database with VACUUM INTO (a consistent copy even while in use), then prune old copies. */
function make_backup(string $label): string
{
    global $CONFIG;
    $dir = backup_dir();
    $file = $dir . '/signin-' . date('Y-m-d-His') . '-' . preg_replace('/[^a-z0-9-]/', '', $label) . '.sqlite';
    db()->exec('VACUUM INTO ' . db()->quote($file));
    if (!is_file($file) || filesize($file) === 0) {
        throw new RuntimeException('The backup file was not written');
    }
    $keep = (int)($CONFIG['backup_keep'] ?? 14);
    $all = glob($dir . '/signin-*.sqlite') ?: [];
    rsort($all); // newest first (names sort by date)
    foreach (array_slice($all, max(1, $keep)) as $old) {
        @unlink($old);
    }
    return $file;
}
