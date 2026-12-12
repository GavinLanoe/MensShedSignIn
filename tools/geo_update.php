<?php
// Downloads the list of internet addresses in the countries set by 'geo_countries' in config.php (for example ['GG']
// for Guernsey), from the free DB-IP "IP to Country Lite" list (CC BY 4.0: IP Geolocation by DB-IP, https://db-ip.com).
// It keeps only those countries, in data/geo.json. DB-IP publishes a new list each month: run this monthly.
//   php tools/geo_update.php                  download this month's list (or last month's, early in the month)
//   php tools/geo_update.php --file X.csv.gz  use a list already downloaded (.csv or .csv.gz)
//   php tools/geo_update.php --check 1.2.3.4  say whether an address would be let in
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/lib/bootstrap.php';
$args = array_slice($argv, 1);
$countries = array_map('strtoupper', config_list('geo_countries'));

if (($i = array_search('--check', $args, true)) !== false) {
    $ip = (string)($args[$i + 1] ?? '');
    $m = $countries ? geo_match($ip, $countries) : null;
    echo $ip, ': ', !$countries ? "no country restriction (geo_countries in config.php)\n"
        : ($m === null ? "the country list is missing: run php tools/geo_update.php\n"
        : (geo_allowed($ip) ? 'let in' : 'refused') . ($m ? ' (in ' . implode(', ', $countries) . ')' : '') . "\n");
    exit(0);
}
if (!$countries) {
    echo "No countries are set ('geo_countries' => ['GG'] in config.php), so there is nothing to download.\n";
    exit(0);
}

$file = null;
if (($i = array_search('--file', $args, true)) !== false) {
    $file = (string)($args[$i + 1] ?? '');
    $made = date('Y-m');
} else {
    foreach ([date('Y-m'), date('Y-m', strtotime('first day of last month'))] as $made) {
        $url = "https://download.db-ip.com/free/dbip-country-lite-$made.csv.gz";
        $tmp = tempnam(sys_get_temp_dir(), 'geo');
        $ok = false;
        if (function_exists('curl_init')) {
            $fh = fopen($tmp, 'wb');
            $c = curl_init($url);
            curl_setopt_array($c, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 300,
                CURLOPT_FAILONERROR => true, CURLOPT_USERAGENT => 'shed-signin geo update']);
            $ok = curl_exec($c) && curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200;
            curl_close($c);
            fclose($fh);
        } else {
            $data = @file_get_contents($url);
            $ok = $data !== false && file_put_contents($tmp, $data) !== false;
        }
        if ($ok && filesize($tmp) > 100000) {
            $file = $tmp;
            break;
        }
        @unlink($tmp);
    }
    if ($file === null) {
        fwrite(STDERR, "Could not download the country list from download.db-ip.com. The old list (if any) is kept.\n");
        exit(1);
    }
}

$fh = str_ends_with($file, '.gz') || (isset($tmp) && $file === $tmp) ? @gzopen($file, 'rb') : @fopen($file, 'rb');
if (!$fh) {
    fwrite(STDERR, "Could not open $file.\n");
    exit(1);
}
$out = ['v4' => [], 'v6' => []];
$lines = 0;
while (($line = gzgets($fh)) !== false) {
    $row = str_getcsv(trim($line), ',', '"', '\\');
    if (count($row) < 3) {
        continue;
    }
    $lines++;
    $cc = strtoupper(trim($row[2]));
    if (!in_array($cc, $countries, true)) {
        continue;
    }
    $s = @inet_pton(trim($row[0]));
    $e = @inet_pton(trim($row[1]));
    if ($s === false || $e === false || strlen($s) !== strlen($e)) {
        continue;
    }
    $fam = strlen($s) === 4 ? 'v4' : 'v6';
    $out[$fam][] = [bin2hex($s), bin2hex($e), $cc];
}
gzclose($fh);
if (isset($tmp) && $file === $tmp) {
    @unlink($tmp);
}
if ($lines < 1000 && !in_array('--file', $args, true)) {
    fwrite(STDERR, "The downloaded list looks wrong (only $lines lines). The old list (if any) is kept.\n");
    exit(1);
}
if (!$out['v4'] && !$out['v6']) {
    fwrite(STDERR, 'No addresses found for ' . implode(', ', $countries) . ". The old list (if any) is kept.\n");
    exit(1);
}
foreach (['v4', 'v6'] as $fam) {
    usort($out[$fam], fn($a, $b) => strcmp($a[0], $b[0]));
}
$json = json_encode(['countries' => $countries, 'made' => $made, 'source' => 'IP Geolocation by DB-IP (https://db-ip.com), CC BY 4.0']
    + $out);
$dest = geo_file();
file_put_contents($dest . '.new', $json);
rename($dest . '.new', $dest);
echo date('Y-m-d H:i:s'), ' Country list for ', implode(', ', $countries), " ($made): ", count($out['v4']), ' IPv4 and ', count($out['v6']),
    " IPv6 ranges saved.\n";
