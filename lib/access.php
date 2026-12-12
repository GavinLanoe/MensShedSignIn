<?php
// Who may reach this computer.
//
// - client_ip(): the visitor's address. Behind a reverse proxy listed in 'trusted_proxies' (config.php), the address
//   the proxy passes on in X-Forwarded-For is used instead of the proxy's own.
// - The sign-in screen (index.php and api.php) answers only the Shed: this computer itself, its local network
//   (unless 'kiosk_allow_local' => false in config.php) and the addresses listed on the Settings page ("Where the
//   sign-in screen can be used": the Shed's internet address or a dynamic DNS name). On a computer that is not linked
//   to a second copy and has no list, the screen can be used from anywhere, as before.
// - 'geo_countries' => ['GG'] in config.php: the whole site answers only addresses in those countries (plus this
//   computer, local networks and Tailscale). Countries come from the free DB-IP list, refreshed monthly by
//   tools/geo_update.php. If the list is missing, outside addresses are refused (safer than letting everyone in).
//   sync.php is left out: it only accepts messages signed with the sync key.
declare(strict_types=1);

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

/** This computer itself. */
function ip_is_loopback(string $ip): bool
{
    return ip_in($ip, '127.0.0.0/8') || ip_in($ip, '::1/128');
}

/** This computer, a home or office network, or Tailscale: never on the open internet. */
function ip_is_private(string $ip): bool
{
    foreach (['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16', '100.64.0.0/10',
                 '::1/128', 'fc00::/7', 'fe80::/10'] as $r) {
        if (ip_in($ip, $r)) {
            return true;
        }
    }
    return false;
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

function config_list(string $key): array
{
    global $CONFIG;
    $v = $CONFIG[$key] ?? [];
    return array_values(array_filter(array_map('trim', is_array($v) ? $v : explode(',', (string)$v)), 'strlen'));
}

/**
 * The visitor's address. If the request came through a reverse proxy listed in trusted_proxies, the last address in
 * X-Forwarded-For that is not one of the proxies. 'unknown' if a proxy sent no address (so it is not taken for local).
 */
function client_ip(): string
{
    static $ip = null;
    if ($ip !== null && PHP_SAPI !== 'cli') {
        return $ip;
    }
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
    $proxies = config_list('trusted_proxies');
    $trusted = function (string $a) use ($proxies): bool {
        foreach ($proxies as $p) {
            if (ip_in($a, $p)) {
                return true;
            }
        }
        return false;
    };
    if (!$proxies || !$trusted($remote)) {
        return $ip = $remote;
    }
    $chain = array_reverse(array_filter(array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))), 'strlen'));
    foreach ($chain as $a) {
        if (ip_packed($a) === null) {
            return $ip = 'unknown';
        }
        if (!$trusted($a)) {
            return $ip = trim($a, '[] ');
        }
    }
    return $ip = 'unknown';
}

// ---------- the sign-in screen: only at the Shed ----------

/** The Settings list: one address, address range or host name per line. */
function kiosk_allow_list(): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', setting('kiosk_allow'))), 'strlen'));
}

/** Whether the sign-in screen may be used from $ip. */
function kiosk_allowed(?string $ip = null): bool
{
    global $CONFIG;
    $ip = $ip ?? client_ip();
    if (PHP_SAPI === 'cli' && $ip === 'cli') {
        return true;
    }
    if (ip_is_loopback($ip)) {
        return true;
    }
    if (($CONFIG['kiosk_allow_local'] ?? true) && ip_is_private($ip)) {
        return true;
    }
    $list = kiosk_allow_list();
    if (!$list) {
        return sync_mode() === 'alone';
    }
    foreach ($list as $entry) {
        foreach (kiosk_entry_addresses($entry) as $spec) {
            if (ip_in($ip, $spec)) {
                return true;
            }
        }
    }
    return false;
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

// ---------- whole site: only from the countries in geo_countries ----------

function geo_file(): string
{
    global $CONFIG;
    return (string)($CONFIG['geo_file'] ?? dirname($CONFIG['db_path']) . '/geo.json');
}

/** The country list: ['countries' => [...], 'made' => 'YYYY-MM', 'v4' => [[startHex, endHex], …], 'v6' => …] or null. */
function geo_data(): ?array
{
    static $data = false;
    if ($data === false) {
        $f = geo_file();
        $data = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        $data = is_array($data) ? $data : null;
    }
    return $data;
}

/** Whether $ip is in one of the allowed countries: true, false, or null if the list is missing or doesn't cover them. */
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
    $countries = array_map('strtoupper', config_list('geo_countries'));
    $ip = $ip ?? client_ip();
    if (!$countries || ip_is_private($ip) || (PHP_SAPI === 'cli' && $ip === 'cli')) {
        return true;
    }
    if (geo_match($ip, $countries)) {
        return true;
    }
    // The Shed's own address (from the sign-in screen list) is always let in, whatever the country list says.
    foreach (kiosk_allow_list() as $entry) {
        foreach (kiosk_entry_addresses($entry) as $spec) {
            if (ip_in($ip, $spec)) {
                return true;
            }
        }
    }
    return false;
}

/** Called for every web page except sync.php: stop here if the visitor is outside the allowed countries. */
function geo_guard(): void
{
    if (PHP_SAPI === 'cli' || geo_allowed()) {
        return;
    }
    http_response_code(403);
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    $missing = geo_match('192.0.2.1', array_map('strtoupper', config_list('geo_countries'))) === null;
    error_log('Refused ' . client_ip() . ($missing ? ' (country list missing: run php tools/geo_update.php)' : ' (outside the allowed countries)'));
    echo '<!DOCTYPE html><html lang="en-GB"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Not available</title></head><body style="font-family:system-ui,sans-serif;max-width:40em;margin:3em auto;padding:0 1em">'
        . '<h1>Not available here</h1><p>This site can only be used from Guernsey.</p>'
        . ($missing ? '<p style="color:#666">(The list of Guernsey addresses has not been downloaded on this server yet.)</p>' : '')
        . '</body></html>';
    exit;
}

/** For the Settings page: a short note on the country restriction ('' if it is off). */
function geo_summary(): string
{
    $countries = array_map('strtoupper', config_list('geo_countries'));
    if (!$countries) {
        return '';
    }
    $d = geo_data();
    if (!$d) {
        return 'Only addresses in ' . implode(', ', $countries) . ' may use this site, but the country list has not been downloaded '
            . '(php tools/geo_update.php), so only local networks can get in.';
    }
    $old = isset($d['made']) && strtotime($d['made'] . '-01') < strtotime('-3 months');
    return 'Only addresses in ' . implode(', ', $countries) . ' (and local networks) may use this site. Country list from '
        . ($d['made'] ?? '?') . ($old ? ': this is over 3 months old, check that tools/geo_update.php runs monthly' : '')
        . '. IP Geolocation by DB-IP (dbip.com).';
}
