<?php
// Swaps changes between the Shed PC and the second copy (see lib/sync.php and the README). Run on the Shed PC.
//   php tools/sync.php             swap changes now
//   php tools/sync.php --loop 290  keep swapping every 5 seconds for 290 seconds (the Windows task runs this every 5 minutes)
//   php tools/sync.php --full      swap everything
//   php tools/sync.php --status    show how it is going (on either computer)
//   php tools/sync.php --new-key   make a new key to put in config.php on both computers
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/lib/bootstrap.php';
$args = array_slice($argv, 1);
$stamp = fn(string $s) => date('Y-m-d H:i:s') . ' ' . $s . "\n";

if (in_array('--new-key', $args, true)) {
    echo bin2hex(random_bytes(32)), "\n";
    exit(0);
}
$s = sync_status();
if (in_array('--loop', $args, true) && $s['mode'] !== 'shed') {
    exit(0); // the scheduled task on a PC with no second copy: nothing to do
}
if (in_array('--status', $args, true) || $s['mode'] !== 'shed') {
    if ($s['mode'] === 'alone') {
        echo "No second copy is set up (sync_url and sync_key in config.php).\n";
        exit(0);
    }
    if ($s['problem'] !== '') {
        echo $s['problem'], "\n";
        exit(1);
    }
    $when = $s['last_ok'] ? date('Y-m-d H:i:s', $s['last_ok']) . ' (' . ago_text((int)$s['ago']) . ')' : 'never';
    echo $s['mode'] === 'second'
        ? "This is the second copy: the Shed PC starts each exchange.\nLast in touch with the Shed PC: $when\n"
        : 'Second copy: ' . $s['host'] . "\nLast in touch: $when\nChanges waiting: " . $s['waiting'] . "\n"
            . ($s['error'] ? 'Last problem: ' . $s['error'] . "\n" : '');
    echo $s['note'] ? 'Note: ' . $s['note'] . "\n" : '';
    exit(0);
}
$i = array_search('--loop', $args, true);
if ($i !== false) {
    $until = time() + max(5, (int)($args[$i + 1] ?? 290));
    $last = '';
    do {
        $r = sync_exchange();
        // Only log what is worth knowing (and a repeated problem only once).
        if (!in_array($r, ['Nothing to send.', 'Waiting a minute before trying again.', 'Already exchanging.', 'Still in touch.'], true)
            && !(str_starts_with($r, 'Could not') && $r === $last)) {
            echo $stamp($r);
            $last = $r;
        }
        sleep(5);
    } while (time() < $until);
    exit(0);
}
$r = sync_exchange(true, in_array('--full', $args, true));
echo $stamp($r);
exit(str_starts_with($r, 'Could not') ? 1 : 0);
