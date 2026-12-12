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
foreach (['SHED_SYNC_URL' => 'sync_url', 'SHED_SYNC_KEY' => 'sync_key', 'SHED_TRUSTED_PROXIES' => 'trusted_proxies',
             'SHED_GEO_COUNTRIES' => 'geo_countries', 'SHED_GEO_FILE' => 'geo_file'] as $env => $key) {
    if (getenv($env) !== false) {
        $CONFIG[$key] = getenv($env);
    }
}
if (getenv('SHED_KIOSK_LOCAL') !== false) {
    $CONFIG['kiosk_allow_local'] = getenv('SHED_KIOSK_LOCAL') === '1';
}
date_default_timezone_set($CONFIG['timezone']);

require __DIR__ . '/db.php';
require __DIR__ . '/util.php';
require __DIR__ . '/sessions.php';
require __DIR__ . '/mail.php';
require __DIR__ . '/sync.php';
require __DIR__ . '/access.php';

// Only from the allowed countries, if set (sync.php checks its own signatures instead).
if (!defined('NO_GEO_GUARD')) {
    geo_guard();
}
