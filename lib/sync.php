<?php
// Two copies of the system, both in use: the Shed PC and a second site (for example a web server at a volunteer's
// home). Changes made on either are copied to the other, so that each can work on its own and, if there is a fire,
// the list of who is at the Shed can be seen away from the Shed.
//
// - Every change to a copied table is noted by database triggers: sync_log lists the changed rows, and sync_meta
//   keeps, for every row, when it was last changed (milliseconds) and on which computer. Deleted rows keep a note.
// - The Shed PC (the one with sync_url in config.php) starts every exchange, so the second site never has to reach
//   into the Shed's network: tools/sync.php sends the Shed's changes and gets the second site's changes back in the
//   same request, every few seconds (a scheduled task, separate from the web server, so the sign-in screen never waits).
// - If the same row was changed on both, the most recent change wins on both sides (ties: the higher computer id).
// - New rows get odd id numbers on the Shed PC and even ones on the second site, so two new rows can never clash.
//   Always add rows to copied tables with insert_row().
// - Messages both ways are signed with the shared sync_key (HMAC-SHA256); requests carry a time that must keep going
//   up, so they can't be forged or replayed. The first exchange, and one every night, swap everything; any rows
//   that differ are settled by the same "most recent wins" rule.
//
// config.php on the Shed PC:     'sync_url' => 'https://home.example/sync.php', 'sync_key' => '…'
// config.php on the second site: 'sync_key' => '…' (the same key)
declare(strict_types=1);

const SYNC_VERSION = 2;
const SYNC_HEARTBEAT = 15;      // seconds between exchanges when nothing has changed at the Shed
const SYNC_MAX_SKEW = 600;      // how far apart the two computers' clocks may be, in seconds
const SYNC_FULL_EVERY = 86400;  // swap everything once a day, to settle anything that was missed
const SYNC_BATCH = 5000;        // more changed rows than this: swap everything instead
// Settings that belong to one computer only and are never copied.
const SYNC_LOCAL_SETTINGS = ['cron_key', 'last_cron', 'update_status', 'trusted_proxies', 'geo_countries', 'kiosk_allow_local', 'geo_tried'];

/** Tables that are copied, with the column that identifies a row. (login_attempts stays on each computer.) */
function sync_tables(): array
{
    return ['settings' => 'key', 'members' => 'id', 'sessions' => 'id', 'food_options' => 'id', 'signins' => 'id',
        'admins' => 'id', 'scheduled_reports' => 'id', 'report_log' => 'id', 'extra_sessions' => 'id'];
}

function sync_config(string $key): string
{
    global $CONFIG;
    return (string)($CONFIG[$key] ?? '');
}

/** 'shed' (has sync_url: starts the exchanges), 'second' (has only sync_key: answers them) or 'alone'. */
function sync_mode(): string
{
    if (sync_config('sync_key') === '') {
        return 'alone';
    }
    return sync_config('sync_url') !== '' ? 'shed' : 'second';
}

function is_second_site(): bool
{
    return sync_mode() === 'second';
}

/** New rows: odd ids on the Shed PC, even on the second site, any when there is only one copy. */
function id_parity(): int
{
    return ['shed' => 1, 'second' => 0][sync_mode()] ?? -1;
}

/**
 * Add a row to a copied table, choosing its id so it can't clash with a row added on the other copy.
 * Returns the new id (0 if $orIgnore and the row was not added).
 */
function insert_row(string $table, array $fields, bool $orIgnore = false): int
{
    $p = id_parity();
    $next = $p < 0 ? "(SELECT COALESCE(MAX(id), 0) + 1 FROM $table)"
        : "(SELECT COALESCE(MAX(id), 0) + 1 + ((COALESCE(MAX(id), 0) + 1 + $p) % 2) FROM $table)";
    $cols = array_keys($fields);
    $q = db()->prepare('INSERT ' . ($orIgnore ? 'OR IGNORE ' : '') . "INTO $table (id, " . implode(', ', $cols) . ") VALUES ($next"
        . str_repeat(', ?', count($cols)) . ')');
    $q->execute(array_values($fields));
    return $q->rowCount() ? (int)db()->lastInsertId() : 0;
}

/** Called from migrate(): the sync tables, and the triggers that note changes (only when two copies are linked). */
function sync_setup(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS sync_log (seq INTEGER PRIMARY KEY AUTOINCREMENT, tbl TEXT NOT NULL, k TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS sync_state (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS sync_meta (tbl TEXT NOT NULL, k TEXT NOT NULL, ts INTEGER NOT NULL, node TEXT NOT NULL,
        deleted INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (tbl, k))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS sync_flags (applying INTEGER NOT NULL)');
    $linked = sync_mode() !== 'alone';
    $stamp = 'v' . SYNC_VERSION . '.2' . ($linked ? ':on' : ':off'); // change when the triggers change
    $q = $pdo->query("SELECT value FROM sync_state WHERE key = 'triggers'");
    if ($q->fetchColumn() === $stamp) {
        return; // already set up like this
    }
    $pdo->beginTransaction();
    if (!$pdo->query('SELECT 1 FROM sync_flags')->fetch()) {
        $pdo->exec('INSERT INTO sync_flags (applying) VALUES (0)');
    }
    $pdo->exec("INSERT OR IGNORE INTO sync_state (key, value) VALUES ('node_id', '" . bin2hex(random_bytes(8)) . "')");
    foreach (sync_tables() as $t => $k) {
        foreach (['ins', 'upd', 'del'] as $w) {
            $pdo->exec("DROP TRIGGER IF EXISTS sync_{$t}_$w");   // first version
            $pdo->exec("DROP TRIGGER IF EXISTS sync2_{$t}_$w");
        }
        if (!$linked) {
            continue;
        }
        $node = "(SELECT value FROM sync_state WHERE key = 'node_id')";
        $now = "CAST((julianday('now') - 2440587.5) * 86400000 AS INTEGER)";
        // (An upsert, not INSERT OR REPLACE: inside a trigger SQLite uses the outer statement's conflict rule instead.)
        $upsert = ' ON CONFLICT (tbl, k) DO UPDATE SET ts = excluded.ts, node = excluded.node, deleted = excluded.deleted;';
        $note = fn(string $key, int $deleted) => "INSERT INTO sync_meta (tbl, k, ts, node, deleted) VALUES ('$t', $key,
            MAX($now, COALESCE((SELECT ts + 1 FROM sync_meta WHERE tbl = '$t' AND k = $key), 0)), $node, $deleted)$upsert
            INSERT INTO sync_log (tbl, k) VALUES ('$t', $key);";
        $when = '(SELECT applying FROM sync_flags) = 0';
        $whenNew = $when . ($t === 'settings' ? " AND NEW.key NOT IN ('" . implode("','", SYNC_LOCAL_SETTINGS) . "')" : '');
        $whenOld = $when . ($t === 'settings' ? " AND OLD.key NOT IN ('" . implode("','", SYNC_LOCAL_SETTINGS) . "')" : '');
        $pdo->exec("CREATE TRIGGER sync2_{$t}_ins AFTER INSERT ON $t WHEN $whenNew BEGIN " . $note("NEW.$k", 0) . ' END');
        $pdo->exec("CREATE TRIGGER sync2_{$t}_upd AFTER UPDATE ON $t WHEN $whenNew BEGIN " . $note("NEW.$k", 0)
            . " INSERT INTO sync_meta (tbl, k, ts, node, deleted) SELECT '$t', OLD.$k, $now, $node, 1 WHERE OLD.$k IS NOT NEW.$k$upsert"
            . " INSERT INTO sync_log (tbl, k) SELECT '$t', OLD.$k WHERE OLD.$k IS NOT NEW.$k; END");
        $pdo->exec("CREATE TRIGGER sync2_{$t}_del AFTER DELETE ON $t WHEN $whenOld BEGIN " . $note("OLD.$k", 1) . ' END');
    }
    if (!$linked) {
        $pdo->exec('DELETE FROM sync_log');
    }
    $pdo->exec("INSERT OR REPLACE INTO sync_state (key, value) VALUES ('triggers', '$stamp')");
    $pdo->commit();
}

function sync_state(string $key, string $default = ''): string
{
    $q = db()->prepare('SELECT value FROM sync_state WHERE key = ?');
    $q->execute([$key]);
    $v = $q->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function set_sync_state(string $key, string $value): void
{
    db()->prepare('INSERT INTO sync_state (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
        ->execute([$key, $value]);
}

/** Columns of a table, and which hold binary data (photos), from SQLite itself. */
function sync_columns(string $table): array
{
    static $cache = [];
    if (!isset($cache[$table])) {
        $cols = [];
        foreach (db()->query("PRAGMA table_info($table)") as $c) {
            $cols[$c['name']] = strtoupper((string)$c['type']) === 'BLOB';
        }
        $cache[$table] = $cols;
    }
    return $cache[$table];
}

// ---------- what is sent ----------

/** One row as sent: table, key, when and where it last changed, deleted or not, and its columns. */
function sync_item(string $t, string $k, ?array $row, ?array $meta): array
{
    if ($row) {
        foreach (sync_columns($t) as $col => $blob) {
            if ($blob && $row[$col] !== null) {
                $row[$col] = ['b64' => base64_encode((string)$row[$col])];
            }
        }
    }
    // Rows from before the two copies were linked have no change time: they count as made here, long ago.
    return ['t' => $t, 'k' => $k, 'ts' => (int)($meta['ts'] ?? 1), 'n' => (string)($meta['node'] ?? sync_state('node_id')),
        'd' => $row ? 0 : 1, 'row' => $row ?: null];
}

/** This copy's changes after $after in its own change log: [items, last seq], or null if there are too many. */
function sync_local_changes(int $after): ?array
{
    $max = (int)db()->query('SELECT COALESCE(MAX(seq), 0) FROM sync_log')->fetchColumn();
    $keys = db()->prepare('SELECT tbl, k FROM sync_log WHERE seq > ? AND seq <= ? GROUP BY tbl, k ORDER BY MAX(seq)');
    $keys->execute([$after, $max]);
    $keys = $keys->fetchAll();
    if (count($keys) > SYNC_BATCH) {
        return null;
    }
    $tables = sync_tables();
    $items = [];
    foreach ($keys as $r) {
        if (!isset($tables[$r['tbl']])) {
            continue;
        }
        $q = db()->prepare("SELECT * FROM {$r['tbl']} WHERE {$tables[$r['tbl']]} = ?");
        $q->execute([$r['k']]);
        $m = db()->prepare('SELECT ts, node FROM sync_meta WHERE tbl = ? AND k = ?');
        $m->execute([$r['tbl'], (string)$r['k']]);
        $items[] = sync_item($r['tbl'], (string)$r['k'], $q->fetch() ?: null, $m->fetch() ?: null);
    }
    return [$items, max($max, $after)];
}

/** Everything: every row with its change time, and the notes of deleted rows. */
function sync_everything(): array
{
    $items = [];
    $meta = [];
    foreach (db()->query('SELECT tbl, k, ts, node, deleted FROM sync_meta') as $m) {
        $meta[$m['tbl']][$m['k']] = $m;
    }
    foreach (sync_tables() as $t => $k) {
        $sql = "SELECT * FROM $t" . ($t === 'settings' ? " WHERE key NOT IN ('" . implode("','", SYNC_LOCAL_SETTINGS) . "')" : '');
        foreach (db()->query($sql) as $row) {
            $key = (string)$row[$k];
            $items[] = sync_item($t, $key, $row, $meta[$t][$key] ?? null);
            unset($meta[$t][$key]);
        }
        foreach ($meta[$t] ?? [] as $key => $m) {
            if ($m['deleted']) {
                $items[] = sync_item($t, (string)$key, null, $m);
            }
        }
    }
    return $items;
}

// ---------- applying the other copy's changes ----------

/** Apply changes from the other copy: for each row the most recent change wins. Returns columns this copy lacks. */
function sync_apply(array $items): array
{
    $pdo = db();
    $tables = sync_tables();
    $missing = [];
    $pdo->exec('PRAGMA foreign_keys = OFF');
    $pdo->beginTransaction();
    try {
        $pdo->exec('UPDATE sync_flags SET applying = 1'); // these are not new changes: don't note them for sending back
        $getMeta = $pdo->prepare('SELECT ts, node FROM sync_meta WHERE tbl = ? AND k = ?');
        $setMeta = $pdo->prepare('INSERT OR REPLACE INTO sync_meta (tbl, k, ts, node, deleted) VALUES (?, ?, ?, ?, ?)');
        foreach ($items as $c) {
            $t = (string)($c['t'] ?? '');
            $k = (string)($c['k'] ?? '');
            if (!isset($tables[$t]) || $k === '' || ($t === 'settings' && in_array($k, SYNC_LOCAL_SETTINGS, true))) {
                continue;
            }
            $ts = (int)($c['ts'] ?? 0);
            $node = (string)($c['n'] ?? '');
            $getMeta->execute([$t, $k]);
            $mine = $getMeta->fetch() ?: ['ts' => 0, 'node' => ''];
            if ($ts < (int)$mine['ts'] || ($ts === (int)$mine['ts'] && strcmp($node, (string)$mine['node']) <= 0)) {
                continue; // this copy's version is as new or newer
            }
            if (!empty($c['d']) || $c['row'] === null) {
                $pdo->prepare("DELETE FROM $t WHERE {$tables[$t]} = ?")->execute([$k]);
            } else {
                sync_write_row($t, $tables[$t], $c['row'], $missing);
            }
            $setMeta->execute([$t, $k, $ts, $node, !empty($c['d']) || $c['row'] === null ? 1 : 0]);
        }
        // What the database itself does when a session or person is removed.
        $pdo->exec('DELETE FROM food_options WHERE session_id NOT IN (SELECT id FROM sessions)');
        $pdo->exec('UPDATE signins SET member_id = NULL WHERE member_id IS NOT NULL AND member_id NOT IN (SELECT id FROM members)');
        $pdo->exec('UPDATE signins SET session_id = NULL WHERE session_id IS NOT NULL AND session_id NOT IN (SELECT id FROM sessions)');
        $pdo->exec('UPDATE sync_flags SET applying = 0');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    } finally {
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    setting('__reload');
    return array_keys($missing);
}

/** Write one row, using only the columns this copy's database has. A row with the same username etc. is replaced. */
function sync_write_row(string $table, string $key, array $row, array &$missing): void
{
    $cols = sync_columns($table);
    $use = [];
    foreach ($row as $col => $val) {
        if (!array_key_exists($col, $cols)) {
            $missing["$table.$col"] = true;
            continue;
        }
        $use[$col] = is_array($val) && isset($val['b64']) ? base64_decode((string)$val['b64']) : $val;
    }
    if (!isset($use[$key])) {
        return;
    }
    $q = db()->prepare("INSERT OR REPLACE INTO $table (" . implode(', ', array_keys($use)) . ') VALUES ('
        . implode(', ', array_fill(0, count($use), '?')) . ')');
    $i = 1;
    foreach ($use as $col => $val) {
        $q->bindValue($i++, $val, $cols[$col] && $val !== null ? PDO::PARAM_LOB : (is_int($val) ? PDO::PARAM_INT : ($val === null ? PDO::PARAM_NULL : PDO::PARAM_STR)));
    }
    $q->execute();
}

// ---------- the Shed PC: exchanging ----------

/** Whether the link is set up properly on the Shed PC. Returns an error message, 'not set up', or ''. */
function sync_problem(): string
{
    if (sync_mode() === 'alone') {
        return 'not set up';
    }
    if (strlen(sync_config('sync_key')) < 32) {
        return 'The sync_key in config.php is too short (use at least 32 characters: php tools/sync.php --new-key).';
    }
    if (sync_mode() === 'second') {
        return '';
    }
    $p = parse_url(sync_config('sync_url'));
    if (!$p || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || empty($p['host'])) {
        return 'The sync_url in config.php is not a web address.';
    }
    if ($p['scheme'] === 'http' && !ip_is_local_host($p['host'])) {
        return 'The sync_url must start with https:// (plain http:// is only allowed on the local network or Tailscale).';
    }
    return '';
}

/**
 * Exchange changes with the second site. $force exchanges even if nothing has changed and it is not yet time;
 * $full swaps everything. Returns a short description for the log and the Settings page.
 */
function sync_exchange(bool $force = false, bool $full = false): string
{
    if (sync_mode() !== 'shed') {
        return sync_mode() === 'second' ? 'This is the second site: the Shed PC starts each exchange.' : 'not set up';
    }
    if (($problem = sync_problem()) !== '') {
        return $problem;
    }
    global $CONFIG;
    static $locked = false; // already held, when swapping everything again straight after
    $lock = $locked ? null : fopen(dirname($CONFIG['db_path']) . '/sync.lock', 'c');
    if (!$locked && (!$lock || !flock($lock, LOCK_EX | LOCK_NB))) {
        return 'Already exchanging.';
    }
    $locked = true;
    try {
        if (!$force && sync_state('last_error') !== '' && time() - (int)sync_state('last_try_at', '0') < 60) {
            return 'Waiting a minute before trying again.';
        }
        $acked = (int)sync_state('acked_seq', '0');
        $pending = (int)db()->query('SELECT COUNT(*) FROM sync_log WHERE seq > ' . $acked)->fetchColumn();
        $due = time() - (int)sync_state('last_ok_at', '0') >= SYNC_HEARTBEAT;
        $full = $full || sync_state('peer_node') === '' || time() - (int)sync_state('last_full_at', '0') >= SYNC_FULL_EVERY;
        if (!$full && !$pending && !$due && !$force) {
            return 'Nothing to send.';
        }
        $local = $full ? null : sync_local_changes($acked);
        if ($local === null) {
            $full = true;
            $maxSeq = (int)db()->query('SELECT COALESCE(MAX(seq), 0) FROM sync_log')->fetchColumn();
            $items = sync_everything();
        } else {
            [$items, $maxSeq] = $local;
        }
        $msg = ['v' => SYNC_VERSION, 'node' => sync_state('node_id'), 'peer_node' => sync_state('peer_node'),
            'cursor' => (int)sync_state('peer_seq', '0'), 'full' => $full, 'items' => $items,
            'sent_at' => sprintf('%.6F', microtime(true)), 'shed_time' => date('Y-m-d H:i:s')];
        set_sync_state('last_try_at', (string)time());
        [$status, $answer, $err] = sync_post(json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        if ($err !== '' || $status !== 200 || empty($answer['ok'])) {
            $why = $err !== '' ? $err : ($answer['message'] ?? "the second site answered with code $status");
            set_sync_state('last_error', date('Y-m-d H:i:s') . ': ' . $why);
            return 'Could not exchange: ' . $why;
        }
        if (!$full && sync_state('peer_node') !== '' && (string)$answer['node'] !== sync_state('peer_node')) {
            // The second copy was set up afresh (or restored): swap everything again.
            set_sync_state('peer_node', '');
            return sync_exchange(true, true);
        }
        $missing = sync_apply($answer['items'] ?? []);
        set_sync_state('acked_seq', (string)$maxSeq);
        db()->prepare('DELETE FROM sync_log WHERE seq <= ?')->execute([$maxSeq]);
        set_sync_state('peer_seq', (string)(int)$answer['seq']);
        set_sync_state('peer_node', (string)$answer['node']);
        set_sync_state('last_ok_at', (string)time());
        set_sync_state('last_error', '');
        $notes = array_filter([(string)($answer['note'] ?? ''), $missing ? 'this computer is on an older version and skipped: '
            . implode(', ', $missing) . '; it will catch up after its next update' : '']);
        set_sync_state('note', implode('; ', $notes));
        if ($full || !empty($answer['full'])) {
            set_sync_state('last_full_at', (string)time());
        }
        $sent = count($items);
        $got = count($answer['items'] ?? []);
        $what = $full || !empty($answer['full']) ? "Swapped everything ($sent rows sent, $got received)"
            : ($sent || $got ? "Sent $sent change" . ($sent === 1 ? '' : 's') . ", received $got" : 'Still in touch');
        return $what . ($notes ? ' (' . implode('; ', $notes) . ')' : '') . '.';
    } finally {
        if ($lock) {
            $locked = false;
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/** POST a signed, compressed message and check the signed answer. Returns [HTTP status, decoded answer, error message]. */
function sync_post(string $json): array
{
    $body = gzencode($json, 6);
    $time = (string)time();
    $headers = ['Content-Type: application/octet-stream', 'X-Sync-Time: ' . $time,
        'X-Sync-Signature: ' . sync_sign($time, $body)];
    $url = sync_config('sync_url');
    $host = parse_url($url, PHP_URL_HOST) ?: $url;
    $answerHeaders = [];
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 90, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$answerHeaders) {
                if (str_contains($h, ':')) {
                    [$n, $v] = explode(':', $h, 2);
                    $answerHeaders[strtolower(trim($n))] = trim($v);
                }
                return strlen($h);
            }]);
        $out = curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $err = $out === false ? "could not reach $host (" . curl_error($c) . ')' : '';
        curl_close($c);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body,
            'timeout' => 90, 'ignore_errors' => true, 'follow_location' => 0]]);
        $out = @file_get_contents($url, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) {
                $status = (int)$m[1];
            } elseif (str_contains($h, ':')) {
                [$n, $v] = explode(':', $h, 2);
                $answerHeaders[strtolower(trim($n))] = trim($v);
            }
        }
        $err = $out === false ? "could not reach $host" : '';
    }
    $answer = is_string($out) ? json_decode($out, true) : null;
    if ($err === '' && !is_array($answer)) {
        $err = "the second site's address did not answer like the sign-in system (code $status)";
    }
    if ($err === '' && $status === 200
        && !hash_equals(sync_sign($answerHeaders['x-sync-time'] ?? '', (string)$out), $answerHeaders['x-sync-signature'] ?? '')) {
        $err = 'the answer was not signed with the right key';
    }
    return [$status, is_array($answer) ? $answer : [], $err];
}

function sync_sign(string $time, string $body): string
{
    return hash_hmac('sha256', $time . "\n" . $body, sync_config('sync_key'));
}

// ---------- the second site: answering ----------

/** Check and apply a message from the Shed PC, and answer with this site's changes. Returns [HTTP status, answer]. */
function sync_receive(string $body, string $time, string $signature): array
{
    if (sync_mode() !== 'second') {
        return [403, ['ok' => false, 'message' => sync_mode() === 'shed'
            ? 'Both computers have a sync_url: only the Shed PC should have one.'
            : 'This computer is not linked to the Shed PC (no sync_key in config.php).']];
    }
    if (strlen(sync_config('sync_key')) < 32) {
        return [403, ['ok' => false, 'message' => 'The sync_key in config.php on the second site is too short.']];
    }
    if (!hash_equals(sync_sign($time, $body), $signature)) {
        return [401, ['ok' => false, 'message' => 'The sync keys on the two computers do not match.']];
    }
    if (!ctype_digit($time) || abs(time() - (int)$time) > SYNC_MAX_SKEW) {
        return [401, ['ok' => false, 'message' => 'The clocks on the two computers differ by more than 10 minutes.']];
    }
    $json = @gzdecode($body);
    $msg = is_string($json) ? json_decode($json, true) : null;
    if (!is_array($msg) || ($msg['v'] ?? 0) !== SYNC_VERSION) {
        return [400, ['ok' => false, 'message' => 'The message could not be read. Are both computers on the same version?']];
    }
    if ((float)$msg['sent_at'] <= (float)sync_state('last_sent_at', '0')) {
        return [409, ['ok' => false, 'message' => 'An old message was sent again, so it was ignored.']];
    }
    try {
        $missing = sync_apply($msg['items'] ?? []);
        set_sync_state('last_sent_at', (string)$msg['sent_at']);
        set_sync_state('peer_node', (string)$msg['node']);
        set_sync_state('last_received_at', (string)time());
        set_sync_state('shed_time', (string)($msg['shed_time'] ?? ''));
        // The Shed PC has everything in this site's log up to its cursor: those notes can go.
        $cursor = (int)($msg['cursor'] ?? 0);
        $floor = (int)sync_state('log_floor', '0');
        $full = !empty($msg['full']) || ($msg['peer_node'] ?? '') !== sync_state('node_id') || $cursor < $floor;
        $local = $full ? null : sync_local_changes($cursor);
        if ($local === null) {
            $full = true;
            $seq = (int)db()->query('SELECT COALESCE(MAX(seq), 0) FROM sync_log')->fetchColumn();
            $items = sync_everything();
        } else {
            [$items, $seq] = $local;
        }
        if (!$full || !empty($msg['full'])) {
            db()->prepare('DELETE FROM sync_log WHERE seq <= ?')->execute([min($cursor, $seq)]);
            set_sync_state('log_floor', (string)max($floor, min($cursor, $seq)));
        }
        if (!empty($msg['full'])) {
            set_sync_state('last_full_at', (string)time());
        }
    } catch (Throwable $e) {
        error_log('Sync: ' . $e->getMessage());
        return [500, ['ok' => false, 'message' => 'The second site could not save the changes: ' . $e->getMessage()]];
    }
    $note = $missing ? 'the second site is on an older version and skipped: ' . implode(', ', $missing) . '; it will catch up after its next update' : '';
    return [200, ['ok' => true, 'node' => sync_state('node_id'), 'seq' => $seq, 'full' => $full, 'items' => $items, 'note' => $note]];
}

// ---------- status ----------

/** For the Settings page and the warning at the top of the admin pages. */
function sync_status(): array
{
    $mode = sync_mode();
    $problem = sync_problem();
    $last = $mode === 'second' ? (int)sync_state('last_received_at', '0') : (int)sync_state('last_ok_at', '0');
    return [
        'mode' => $mode,
        'problem' => $problem === 'not set up' ? '' : $problem,
        'host' => (string)parse_url(sync_config('sync_url'), PHP_URL_HOST),
        'last_ok' => $last,
        'ago' => $last ? time() - $last : null,
        'waiting' => (int)db()->query('SELECT COUNT(DISTINCT tbl || k) FROM sync_log WHERE seq > '
            . ($mode === 'second' ? (int)sync_state('log_floor', '0') : (int)sync_state('acked_seq', '0')))->fetchColumn(),
        'error' => sync_state('last_error'),
        'note' => sync_state('note'),
    ];
}

function ago_text(int $seconds): string
{
    if ($seconds < 90) {
        return 'just now';
    }
    if ($seconds < 90 * 60) {
        return round($seconds / 60) . ' minutes ago';
    }
    if ($seconds < 36 * 3600) {
        return round($seconds / 3600) . ' hours ago';
    }
    return round($seconds / 86400) . ' days ago';
}
