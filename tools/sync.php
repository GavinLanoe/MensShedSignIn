<?php
// Sends the Shed PC's changes to the backup copy (see lib/sync.php and the README).
//   php tools/sync.php             send any changes now (or a "still here" if none for 2 minutes)
//   php tools/sync.php --loop 290  keep checking every 5 seconds for 290 seconds (the Windows task runs this every 5 minutes)
//   php tools/sync.php --full      send the whole database
//   php tools/sync.php --status    show how it is going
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
if (is_copy()) {
    $f = copy_freshness();
    echo 'This is the backup copy. Last message from the Shed: ' . ($f['at'] ? date('Y-m-d H:i:s', $f['at']) . ' (' . ago_text($f['ago']) . ')' : 'never') . "\n";
    exit(0);
}
if (in_array('--status', $args, true)) {
    $s = sync_status();
    if (!$s['set_up']) {
        echo $s['problem'] ?: "No backup copy is set up (sync_url and sync_key in config.php).\n";
        echo "\n";
        exit(0);
    }
    echo 'Backup copy: ' . $s['host'] . "\n"
        . 'Last in touch: ' . ($s['last_ok'] ? date('Y-m-d H:i:s', $s['last_ok']) : 'never') . "\n"
        . 'Changes waiting: ' . $s['waiting'] . "\n"
        . ($s['error'] ? 'Last problem: ' . $s['error'] . "\n" : '')
        . ($s['note'] ? 'Note: ' . $s['note'] . "\n" : '');
    exit(0);
}
$i = array_search('--loop', $args, true);
if ($i !== false) {
    $until = time() + max(5, (int)($args[$i + 1] ?? 290));
    $last = '';
    do {
        $r = sync_push();
        if (sync_problem() === 'not set up') {
            exit(0); // nothing to do on a Shed PC without a backup copy
        }
        // Only log what is worth knowing (and a repeated problem only once).
        if (!in_array($r, ['Nothing to send.', 'Waiting a minute before trying again.', 'Already sending.', 'Still in touch.'], true)
            && !(str_starts_with($r, 'Could not') && $r === $last)) {
            echo $stamp($r);
            $last = $r;
        }
        sleep(5);
    } while (time() < $until);
    exit(0);
}
$r = sync_push(true, in_array('--full', $args, true));
echo $stamp($r);
exit(str_starts_with($r, 'Could not') || str_starts_with($r, 'The ') ? 1 : 0);
