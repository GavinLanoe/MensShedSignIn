<?php
// Copy to config.php only if you need to change these.
return [
    // Where the database file is kept. Keep it outside the public web folder.
    'db_path'  => __DIR__ . '/data/signin.sqlite',
    'timezone' => 'Europe/Guernsey',

    // Backups (tools/backup.php and before each update)
    // 'backup_dir'  => 'D:\\ShedBackups',
    // 'backup_keep' => 14,

    // Automatic updates (tools/update.php)
    // 'update_branch'   => 'main',
    // 'health_url'      => 'http://127.0.0.1:8080/api.php?action=status',
    // 'restart_command' => ['C:\\MensShed\\nssm.exe', 'restart', 'ShedSignin'],
    // 'update_notify'   => true,

    // Backup copy at another site (see the README). On the Shed PC, where to send changes:
    // 'sync_url' => 'https://signin.example.org/sync.php',
    // 'sync_key' => 'make one with: php tools/sync.php --new-key',
    // On the backup copy itself (the same key):
    // 'role'     => 'copy',
    // 'sync_key' => '…',
];
