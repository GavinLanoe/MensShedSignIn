<?php
// Who may reach this computer. All of it is set on the admin Settings page; config.php can give starting values.
//
// - client_ip(): the visitor's address. Behind a reverse proxy listed under "Reverse proxy" (trusted_proxies), the
//   address the proxy passes on in X-Forwarded-For is used instead of the proxy's own. A request that carries
//   X-Forwarded-For from a local address that is not listed counts as 'unknown' (a proxy that has not been set up
//   yet), so it is never mistaken for this computer.
// - The sign-in screen (index.php and api.php) answers only the Shed: this computer itself, its local network
//   (kiosk_allow_local, this computer only) and the Shed addresses (kiosk_allow, shared by both copies: addresses,
//   ranges or a No-IP name). On a computer with no second copy and no list, it works from anywhere, as before.
// - Countries (geo_countries, e.g. GG): the whole site answers only addresses in those countries, plus this computer,
//   local networks, Tailscale and the Shed addresses. Uses the free DB-IP country list, kept in data/geo.json and
//   refreshed monthly by itself (or tools/geo_update.php). With no list, outside addresses are refused.
//   sync.php is left out: it only accepts messages signed with the sync key.
// trusted_proxies, geo_countries and kiosk_allow_local belong to one computer and are not copied (SYNC_LOCAL_SETTINGS).
// Locked out? On the server: php tools/access.php --show / --countries off / --trust-proxy 127.0.0.1
declare(strict_types=1);

const GEO_COMMON = ['GG' => 'Guernsey', 'JE' => 'Jersey', 'IM' => 'Isle of Man', 'GB' => 'United Kingdom', 'FR' => 'France'];

/** Parse "1.2.3.4", "1.2.3.0/24", "2001:db8::/32" into [packed start, packed end] or null. */
function ip_range(string $spec): ?array
{
    $spec = trim($spec);
    $bits = null;
    if (str_contains($spec, '/')) {
        [$spec, $b] = explode('/', $spec, 2);
        if (!ctype_digit($b)) {
            return null;
        }
        $bits = (int)$b;
    }
    $p = @inet_pton($spec);
    if ($p === false) {
        return null;
    }
    $len = strlen($p) * 8;
    $bits = $bits ?? $len;
    if ($bits > $len) {
        return null;
    }
    $start = $end = '';
    for ($i = 0; $i < strlen($p); $i++) {
        $keep = max(0, min(8, $bits - $i * 8));
        $mask = $keep === 0 ? 0 : (0xFF << (8 - $keep)) & 0xFF;
        $start .= chr(ord($p[$i]) & $mask);
        $end .= chr((ord($p[$i]) & $mask) | (~$mask & 0xFF));
    }
    return [$start, $end];
}

/** Packed form of an address, with IPv4 written as IPv6 ("::ffff:1.2.3.4") turned back into IPv4. */
function ip_packed(string $ip): ?string
{
    $p = @inet_pton(trim($ip, '[] '));
    if ($p === false) {
        return null;
    }
    if (strlen($p) === 16 && str_starts_with($p, str_repeat("\0", 10) . "\xff\xff")) {
        $p = substr($p, 12);
    }
    return $p;
}

function ip_in(string $ip, string $spec): bool
{
    $p = ip_packed($ip);
    $r = ip_range($spec);
    return $p !== null && $r !== null && strlen($p) === strlen($r[0]) && strcmp($p, $r[0]) >= 0 && strcmp($p, $r[1]) <= 0;
}

function ip_in_any(string $ip, array $specs): bool
{
    foreach ($specs as $s) {
        if (ip_in($ip, $s)) {
            return true;
        }
    }
    return false;
}

/** This computer itself. */
function ip_is_loopback(string $ip): bool
{
    return ip_in_any($ip, ['127.0.0.0/8', '::1/128']);
}

/** This computer, a home or office network, or Tailscale: never on the open internet. */
function ip_is_private(string $ip): bool
{
    return ip_in_any($ip, ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16', '100.64.0.0/10',
        '::1/128', 'fc00::/7', 'fe80::/10']);
}

/** A host name or address that can only be on a local network or Tailscale (plain http is allowed to these). */
function ip_is_local_host(string $host): bool
{
    $host = strtolower(trim($host, '[] '));
    if ($host === 'localhost' || preg_match('/\.(local|lan|internal|home\.arpa|ts\.net)$/', $host) || preg_match('/^[a-z0-9-]+$/', $host)) {
        return true;
    }
    return ip_packed($host) !== null && ip_is_private($host);
}

function split_list(string $s): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $s)), 'strlen'));
}

/**
 * One of the access settings: from the Settings page once saved there, otherwise from config.php.
 * While the Settings page checks a change before saving it, $GLOBALS['ACCESS_TRY'] holds the new values.
 */
function access_value(string $key): mixed
{
    global $CONFIG;
    if (array_key_exists($key, $GLOBALS['ACCESS_TRY'] ?? [])) {
        return $GLOBALS['ACCESS_TRY'][$key];
    }
    $v = setting($key, "\0");
    if ($v !== "\0") {
        return $key === 'kiosk_allow_local' ? $v === '1' : split_list($v);
    }
    $c = $CONFIG[$key] ?? null;
    if ($key === 'kiosk_allow_local') {
        return $c === null ? true : (bool)$c;
    }
    return split_list(is_array($c) ? implode(',', $c) : (string)$c);
}

function trusted_proxies(): array
{
    return access_value('trusted_proxies');
}

function geo_countries(): array
{
    return array_map('strtoupper', access_value('geo_countries'));
}

/** A request that came through a reverse proxy which is not listed (so its address can't be trusted). */
function proxy_unlisted(): bool
{
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return PHP_SAPI !== 'cli' && trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')) !== '' && ip_is_private($remote)
        && !ip_in_any($remote, trusted_proxies());
}

/**
 * The visitor's address. Through a listed reverse proxy: the last address in X-Forwarded-For that is not one of the
 * proxies. 'unknown' if a listed proxy sent no address, or an unlisted one sent one.
 */
function client_ip(): string
{
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
    $proxies = trusted_proxies();
    if (proxy_unlisted()) {
        return 'unknown';
    }
    if (!$proxies || !ip_in_any($remote, $proxies)) {
        return $remote;
    }
    foreach (array_reverse(split_list((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))) as $a) {
        if (ip_packed($a) === null) {
            return 'unknown';
        }
        if (!ip_in_any($a, $proxies)) {
            return trim($a, '[] ');
        }
    }
    return 'unknown';
}

// ---------- the sign-in screen: only at the Shed ----------

/** The Shed addresses: one address, address range or host name per line (shared by both copies). */
function kiosk_allow_list(): array
{
    return split_list(setting('kiosk_allow'));
}

/** Whether $ip is one of the Shed addresses. */
function is_shed_address(string $ip): bool
{
    foreach (kiosk_allow_list() as $entry) {
        if (ip_in_any($ip, kiosk_entry_addresses($entry))) {
            return true;
        }
    }
    return false;
}

/** Whether the sign-in screen may be used from $ip. */
function kiosk_allowed(?string $ip = null): bool
{
    $ip = $ip ?? client_ip();
    if ((PHP_SAPI === 'cli' && $ip === 'cli') || ip_is_loopback($ip)) {
        return true;
    }
    if (access_value('kiosk_allow_local') && ip_is_private($ip)) {
        return true;
    }
    if (!kiosk_allow_list()) {
        return sync_mode() === 'alone' && $ip !== 'unknown';
    }
    return is_shed_address($ip);
}

/** An entry as address ranges: an address or range as it is, a host name (dynamic DNS) looked up (kept for 5 minutes). */
function kiosk_entry_addresses(string $entry): array
{
    if (ip_range($entry) !== null) {
        return [$entry];
    }
    if (!preg_match('/^[a-z0-9.-]+$/i', $entry)) {
        return [];
    }
    global $CONFIG;
    $file = dirname($CONFIG['db_path']) . '/kiosk_dns.json';
    $cache = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $c = $cache[strtolower($entry)] ?? null;
    if ($c && time() - $c['at'] < 300) {
        return $c['ips'];
    }
    $ips = gethostbynamel($entry) ?: [];
    foreach (@dns_get_record($entry, DNS_AAAA) ?: [] as $r) {
        if (!empty($r['ipv6'])) {
            $ips[] = $r['ipv6'];
        }
    }
    if (!$ips && $c) {
        $ips = $c['ips']; // the look-up failed: keep the last answer
    }
    $cache[strtolower($entry)] = ['at' => time(), 'ips' => $ips];
    @file_put_contents($file, json_encode($cache), LOCK_EX);
    return $ips;
}

// ---------- whole site: only from the chosen countries ----------

function geo_file(): string
{
    global $CONFIG;
    return (string)($CONFIG['geo_file'] ?? dirname($CONFIG['db_path']) . '/geo.json');
}

/** The country list: ['countries' => [...], 'made' => 'YYYY-MM', 'v4' => [[startHex, endHex, cc], …], 'v6' => …] or null. */
function geo_data(): ?array
{
    if (array_key_exists('geo_data', $GLOBALS['ACCESS_TRY'] ?? [])) {
        return $GLOBALS['ACCESS_TRY']['geo_data'];
    }
    static $data = false;
    if ($data === false) {
        $f = geo_file();
        $data = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        $data = is_array($data) ? $data : null;
    }
    return $data;
}

/** Whether $ip is in one of the countries: true, false, or null if the list is missing or doesn't cover them. */
function geo_match(string $ip, array $countries): ?bool
{
    $d = geo_data();
    if (!$d || array_diff($countries, $d['countries'] ?? [])) {
        return null;
    }
    $p = ip_packed($ip);
    if ($p === null) {
        return false;
    }
    $hex = bin2hex($p);
    foreach ($d[strlen($p) === 4 ? 'v4' : 'v6'] ?? [] as [$start, $end, $cc]) {
        if (strcmp($hex, $start) >= 0 && strcmp($hex, $end) <= 0) {
            return in_array($cc, $countries, true);
        }
    }
    return false;
}

/** Whether $ip may use this site at all. */
function geo_allowed(?string $ip = null): bool
{
    $countries = geo_countries();
    $ip = $ip ?? client_ip();
    if (!$countries || (PHP_SAPI === 'cli' && $ip === 'cli')) {
        return true;
    }
    if ($ip !== 'unknown' && (ip_is_private($ip) || geo_match($ip, $countries))) {
        return true;
    }
    return $ip !== 'unknown' && is_shed_address($ip); // the Shed is always let in, whatever the country list says
}

/** Called for every web page except sync.php: stop here if the visitor is outside the allowed countries. */
function geo_guard(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    if (geo_countries()) {
        register_shutdown_function('geo_refresh_if_due');
    }
    if (geo_allowed()) {
        return;
    }
    http_response_code(403);
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    $missing = geo_match('192.0.2.1', geo_countries()) === null;
    $names = implode(' or ', array_map(fn($c) => GEO_COMMON[$c] ?? $c, geo_countries()));
    error_log('Refused ' . client_ip() . ($missing ? ' (country list missing)' : ' (outside ' . implode(', ', geo_countries()) . ')'));
    echo '<!DOCTYPE html><html lang="en-GB"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Not available</title></head><body style="font-family:system-ui,sans-serif;max-width:40em;margin:3em auto;padding:0 1em">'
        . '<h1>Not available here</h1><p>This site can only be used from ' . htmlspecialchars($names) . '.</p>'
        . (proxy_unlisted() ? '<p style="color:#666">(This server is behind a reverse proxy that has not been added on its Settings page yet.)</p>'
            : ($missing ? '<p style="color:#666">(The list of addresses has not been downloaded on this server yet.)</p>' : ''))
        . '</body></html>';
    exit;
}

/** Once the list is over a month old, fetch a new one (at most one try a day), after the page has been sent. */
function geo_refresh_if_due(): void
{
    $d = geo_data();
    $stale = !$d || array_diff(geo_countries(), $d['countries'] ?? []) || strtotime(($d['made'] ?? '2000-01') . '-01') < strtotime('first day of last month');
    if (!$stale || time() - (int)setting('geo_tried', '0') < 86400) {
        return;
    }
    set_setting('geo_tried', (string)time());
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    [$ok, , $data] = geo_download(geo_countries());
    if ($ok) {
        geo_save($data);
    }
}

/**
 * Download the free DB-IP country list (CC BY 4.0: IP Geolocation by DB-IP, https://db-ip.com), or read $file, and keep
 * only $countries. Returns [ok, message, data]: save the data with geo_save().
 */
function geo_download(array $countries, ?string $file = null): array
{
    if (!$countries) {
        return [false, 'No countries are chosen, so there is nothing to download.', null];
    }
    $made = date('Y-m');
    $tmp = null;
    if ($file === null) {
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
                $bytes = @file_get_contents($url);
                $ok = $bytes !== false && file_put_contents($tmp, $bytes) !== false;
            }
            if ($ok && filesize($tmp) > 100000) {
                $file = $tmp;
                break;
            }
            @unlink($tmp);
            $tmp = null;
        }
        if ($file === null) {
            return [false, 'Could not download the country list from download.db-ip.com. The old list (if any) is kept.', null];
        }
    }
    $fh = @gzopen($file, 'rb'); // reads plain .csv too
    if (!$fh) {
        return [false, "Could not open $file.", null];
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
        if ($s !== false && $e !== false && strlen($s) === strlen($e)) {
            $out[strlen($s) === 4 ? 'v4' : 'v6'][] = [bin2hex($s), bin2hex($e), $cc];
        }
    }
    gzclose($fh);
    if ($tmp) {
        @unlink($tmp);
        if ($lines < 1000) {
            return [false, "The downloaded list looks wrong (only $lines lines). The old list (if any) is kept.", null];
        }
    }
    if (!$out['v4'] && !$out['v6']) {
        return [false, 'No addresses were found for ' . implode(', ', $countries) . '. Are the country codes right?', null];
    }
    foreach (['v4', 'v6'] as $fam) {
        usort($out[$fam], fn($a, $b) => strcmp($a[0], $b[0]));
    }
    $data = ['countries' => $countries, 'made' => $made, 'source' => 'IP Geolocation by DB-IP (https://db-ip.com), CC BY 4.0'] + $out;
    return [true, 'Country list for ' . implode(', ', $countries) . " ($made): " . count($out['v4']) . ' IPv4 and ' . count($out['v6']) . ' IPv6 ranges.', $data];
}

function geo_save(array $data): void
{
    $dest = geo_file();
    file_put_contents($dest . '.new', json_encode($data));
    rename($dest . '.new', $dest);
}

/** A short description of the country restriction ('' if it is off). */
function geo_summary(): string
{
    $countries = geo_countries();
    if (!$countries) {
        return '';
    }
    $d = geo_data();
    if (!$d || array_diff($countries, $d['countries'] ?? [])) {
        return 'The list of addresses for ' . implode(', ', $countries) . ' has not been downloaded, so only local networks and the Shed can get in.';
    }
    $old = isset($d['made']) && strtotime($d['made'] . '-01') < strtotime('-3 months');
    return 'Address list from ' . ($d['made'] ?? '?') . ' (' . count($d['v4'] ?? []) . ' IPv4 and ' . count($d['v6'] ?? []) . ' IPv6 ranges)'
        . ($old ? ': this is over 3 months old and could not be refreshed, try "Download the latest list now"' : '') . '.';
}
