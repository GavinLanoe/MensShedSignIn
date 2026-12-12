<?php
// Refreshes the list of internet addresses in the countries chosen on the Settings page ("Who can reach this site"),
// from the free DB-IP "IP to Country Lite" list (CC BY 4.0: IP Geolocation by DB-IP, https://db-ip.com), into data/geo.json.
// The site refreshes it by itself each month; this is for doing it by hand.
//   php tools/geo_update.php                  download the latest list
//   php tools/geo_update.php --file X.csv.gz  use a list already downloaded (.csv or .csv.gz)
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/lib/bootstrap.php';
$args = array_slice($argv, 1);
$i = array_search('--file', $args, true);
[$ok, $msg, $data] = geo_download(geo_countries(), $i !== false ? (string)($args[$i + 1] ?? '') : null);
if ($ok) {
    geo_save($data);
}
echo date('Y-m-d H:i:s'), ' ', $msg, "\n";
exit($ok ? 0 : 1);
