<?php
// Who can reach this computer, from the command line (for when the Settings page can't be reached).
//   php tools/access.php --show                 show the settings
//   php tools/access.php --check 1.2.3.4        say whether an address would be let in
//   php tools/access.php --countries off        let in any country again
//   php tools/access.php --countries GG,JE      only these countries (downloads the address list)
//   php tools/access.php --trust-proxy 127.0.0.1   add a reverse proxy address ("--trust-proxy none" removes them all)
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/lib/bootstrap.php';
$args = array_slice($argv, 1);
$arg = fn(string $name) => ($i = array_search($name, $args, true)) === false ? null : (string)($args[$i + 1] ?? '');

if (($v = $arg('--countries')) !== null) {
    $countries = in_array(strtolower($v), ['off', 'none', ''], true) ? [] : array_map('strtoupper', split_list($v));
    if ($countries) {
        [$ok, $msg, $data] = geo_download($countries);
        echo $msg, "\n";
        if (!$ok) {
            exit(1);
        }
        geo_save($data);
    }
    set_setting('geo_countries', implode(' ', $countries));
    echo $countries ? 'Only addresses in ' . implode(', ', $countries) . " (and local networks and the Shed) can reach this site.\n" : "Any country can reach this site.\n";
}
if (($v = $arg('--trust-proxy')) !== null) {
    if (strtolower($v) === 'none') {
        set_setting('trusted_proxies', '');
    } elseif (ip_range($v) === null) {
        fwrite(STDERR, "$v is not an address.\n");
        exit(1);
    } else {
        set_setting('trusted_proxies', implode("\n", array_unique([...trusted_proxies(), $v])));
    }
}
if (($v = $arg('--check')) !== null) {
    echo $v, ': ', geo_allowed($v) ? 'can reach this site' : 'turned away', '; sign-in screen ', geo_allowed($v) && kiosk_allowed($v) ? 'works' : 'does not work', "\n";
}
if (!$args || in_array('--show', $args, true) || $arg('--trust-proxy') !== null) {
    echo 'Reverse proxies: ', implode(', ', trusted_proxies()) ?: 'none', "\n",
        'Countries: ', implode(', ', geo_countries()) ?: 'any', "\n",
        geo_countries() ? geo_summary() . "\n" : '',
        'Sign-in screen on the local network: ', access_value('kiosk_allow_local') ? 'yes' : 'no', "\n",
        'Shed addresses: ', implode(', ', kiosk_allow_list()) ?: 'none', "\n";
}
