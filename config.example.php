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

    // Second copy at another site (see the README). On the Shed PC, where the second copy is:
    // 'sync_url' => 'https://signin.example.org/sync.php',
    // 'sync_key' => 'make one with: php tools/sync.php --new-key',
    // On the second copy, only the same key:
    // 'sync_key' => '…',

    // Who can reach this computer: set on the Settings page. These are only used until that page is saved.
    // 'trusted_proxies'   => ['127.0.0.1'],   // behind a reverse proxy: its address
    // 'geo_countries'     => ['GG'],          // only addresses in Guernsey (run tools/geo_update.php monthly)
    // 'kiosk_allow_local' => false,           // no sign-in screen on this computer's local network
];
