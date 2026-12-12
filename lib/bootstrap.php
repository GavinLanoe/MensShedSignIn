<?php
// Shared start-up for every page: settings file, time zone, database, helpers.
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

$CONFIG = [
    // The database lives outside the public web folder.
    'db_path'  => APP_ROOT . '/data/signin.sqlite',
    'timezone' => 'Europe/Guernsey',
];
if (is_file(APP_ROOT . '/config.php')) {
    $CONFIG = array_merge($CONFIG, require APP_ROOT . '/config.php');
}
// Tests point at their own database.
if (getenv('SHED_DB_PATH')) {
    $CONFIG['db_path'] = getenv('SHED_DB_PATH');
}
foreach (['SHED_ROLE' => 'role', 'SHED_SYNC_URL' => 'sync_url', 'SHED_SYNC_KEY' => 'sync_key'] as $env => $key) {
    if (getenv($env) !== false) {
        $CONFIG[$key] = getenv($env);
    }
}
date_default_timezone_set($CONFIG['timezone']);

require __DIR__ . '/db.php';
require __DIR__ . '/util.php';
require __DIR__ . '/sessions.php';
require __DIR__ . '/mail.php';
require __DIR__ . '/sync.php';
