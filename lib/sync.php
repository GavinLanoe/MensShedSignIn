<?php
// Keeping a second copy of the database on another computer (for example a web server at someone's home), so that
// in a fire the list of who was at the Shed can be seen from elsewhere.
//
// The Shed PC is the main copy and works on its own; the other computer is a read-only backup copy.
// - On the main copy, database triggers note every changed row in sync_log (just the table and the row's key).
// - tools/sync.php (a scheduled task, separate from the web server so the sign-in screen never waits) sends
//   the changed rows to the backup copy's sync.php within a few seconds, and a "still here" message every two minutes.
// - Each message is signed with the shared sync_key (HMAC-SHA256) and carries a time that must keep going up,
//   so it can't be forged or replayed. The backup copy checks it follows on from the last one; if not (first time,
//   a restored backup, a missed message) it asks for everything and the main copy sends the whole database.
//
// config.php on the Shed PC:      'sync_url' => 'https://home.example/sync.php', 'sync_key' => '…'
// config.php on the backup copy:  'role' => 'copy', 'sync_key' => '…' (the same key)
declare(strict_types=1);

const SYNC_VERSION = 1;
const SYNC_HEARTBEAT = 120;     // seconds between "still here" messages when nothing has changed
const SYNC_MAX_SKEW = 600;      // how far apart the two computers' clocks may be, in seconds
// Settings that belong to one computer only and are never copied.
const SYNC_LOCAL_SETTINGS = ['cron_key', 'last_cron', 'update_status'];

/** Tables that are copied, with the column that identifies a row. (login_attempts stays on each computer.) */
function sync_tables(): array
{
    return ['settings' => 'key', 'members' => 'id', 'sessions' => 'id', 'food_options' => 'id', 'signins' => 'id',
        'admins' => 'id', 'scheduled_reports' => 'id', 'report_log' => 'id', 'extra_sessions' => 'id'];
}

function is_copy(): bool
{
    global $CONFIG;
    return ($CONFIG['role'] ?? 'main') === 'copy';
}

function sync_config(string $key): string
{
    global $CONFIG;
    return (string)($CONFIG[$key] ?? '');
}

/** Called from migrate(): the change log, this computer's own sync state, and the triggers (main copy only). */
function sync_setup(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS sync_log (seq INTEGER PRIMARY KEY AUTOINCREMENT, tbl TEXT NOT NULL, k TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS sync_state (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $local = "NEW.key NOT IN ('" . implode("','", SYNC_LOCAL_SETTINGS) . "')";
    // Only the main copy with a backup copy set up notes changes. (When one is first set up, it gets a full copy.)
    $logging = !is_copy() && sync_config('sync_url') !== '';
    if (!$logging) {
        $pdo->exec('DELETE FROM sync_log');
    }
    foreach (sync_tables() as $t => $k) {
        $names = ["sync_{$t}_ins", "sync_{$t}_upd", "sync_{$t}_del"];
        if (!$logging) {
            foreach ($names as $n) {
                $pdo->exec("DROP TRIGGER IF EXISTS $n");
            }
            continue;
        }
        $whenNew = $t === 'settings' ? " WHEN $local" : '';
        $whenOld = $t === 'settings' ? ' WHEN ' . str_replace('NEW.', 'OLD.', $local) : '';
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS {$names[0]} AFTER INSERT ON $t$whenNew BEGIN
            INSERT INTO sync_log (tbl, k) VALUES ('$t', NEW.$k); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS {$names[1]} AFTER UPDATE ON $t$whenNew BEGIN
            INSERT INTO sync_log (tbl, k) VALUES ('$t', NEW.$k);
            INSERT INTO sync_log (tbl, k) SELECT '$t', OLD.$k WHERE OLD.$k IS NOT NEW.$k; END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS {$names[2]} AFTER DELETE ON $t$whenOld BEGIN
            INSERT INTO sync_log (tbl, k) VALUES ('$t', OLD.$k); END");
    }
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

function sync_encode_row(string $table, array $row): array
{
    foreach (sync_columns($table) as $col => $blob) {
        if ($blob && $row[$col] !== null) {
            $row[$col] = ['b64' => base64_encode((string)$row[$col])];
        }
    }
    return $row;
}

// ---------- main copy: sending ----------

/** Whether a backup copy has been set up in config.php, and the address is allowed. Returns an error message or ''. */
function sync_problem(): string
{
    $url = sync_config('sync_url');
    if (is_copy()) {
        return 'This is the backup copy: it receives, it does not send.';
    }
    if ($url === '' || sync_config('sync_key') === '') {
        return 'not set up';
    }
    if (strlen(sync_config('sync_key')) < 32) {
        return 'The sync_key in config.php is too short (use at least 32 characters: php tools/sync.php --new-key).';
    }
    $p = parse_url($url);
    if (!$p || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || empty($p['host'])) {
        return 'The sync_url in config.php is not a web address.';
    }
    if ($p['scheme'] === 'http' && !sync_private_host($p['host'])) {
        return 'The sync_url must start with https:// (plain http:// is only allowed on the local network or Tailscale).';
    }
    return '';
}

/** Addresses where plain http is acceptable: this computer, the local network and Tailscale (already encrypted). */
function sync_private_host(string $host): bool
{
    if ($host === 'localhost' || str_ends_with($host, '.ts.net') || str_ends_with($host, '.local')) {
        return true;
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (str_starts_with($host, '127.')) {
            return true;
        }
        $n = ip2long($host);
        return $n !== false && (($n & 0xFFC00000) === ip2long('100.64.0.0') // Tailscale
            || !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE));
    }
    return false;
}

/**
 * Send any changes (or, every couple of minutes, a "still here") to the backup copy.
 * $force sends even when nothing has changed; $full sends the whole database.
 * Returns a short description of what happened, for the log and the Settings page.
 */
function sync_push(bool $force = false, bool $full = false): string
{
    $problem = sync_problem();
    if ($problem !== '') {
        return $problem;
    }
    global $CONFIG;
    $lock = fopen(dirname($CONFIG['db_path']) . '/sync.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return 'Already sending.';
    }
    try {
        if (sync_state('source_id') === '') {
            set_sync_state('source_id', bin2hex(random_bytes(8)));
        }
        $full = $full || sync_state('need_full') === '1';
        $acked = (int)sync_state('acked_seq', '0');
        $max = (int)db()->query('SELECT COALESCE(MAX(seq), 0) FROM sync_log')->fetchColumn();
        $max = max($max, $acked);
        $changes = [];
        if (!$full && $max > $acked) {
            $keys = db()->prepare('SELECT tbl, k FROM sync_log WHERE seq > ? AND seq <= ? GROUP BY tbl, k ORDER BY MAX(seq)');
            $keys->execute([$acked, $max]);
            $keys = $keys->fetchAll();
            if (count($keys) > 5000) {
                $full = true; // a lot has changed: quicker to send everything
            } else {
                $tables = sync_tables();
                foreach ($keys as $r) {
                    if (!isset($tables[$r['tbl']])) {
                        continue;
                    }
                    $q = db()->prepare("SELECT * FROM {$r['tbl']} WHERE {$tables[$r['tbl']]} = ?");
                    $q->execute([$r['k']]);
                    $row = $q->fetch();
                    $changes[] = ['t' => $r['tbl'], 'k' => $r['k'], 'row' => $row ? sync_encode_row($r['tbl'], $row) : null];
                }
            }
        }
        if (!$force && sync_state('last_error') !== '' && time() - (int)sync_state('last_try_at', '0') < 60) {
            return 'Waiting a minute before trying again.';
        }
        $heartbeatDue = time() - (int)sync_state('last_ok_at', '0') >= SYNC_HEARTBEAT;
        if (!$full && !$changes && !$force && !$heartbeatDue && $max === $acked) {
            return 'Nothing to send.';
        }
        $msg = [
            'v' => SYNC_VERSION, 'source_id' => sync_state('source_id'), 'site' => setting('site_name'),
            'from_seq' => $acked, 'to_seq' => $max, 'full' => $full, 'sent_at' => sprintf('%.6F', microtime(true)),
            'main_time' => date('Y-m-d H:i:s'),
        ];
        if ($full) {
            $msg['tables'] = [];
            foreach (sync_tables() as $t => $k) {
                $rows = [];
                $sql = "SELECT * FROM $t" . ($t === 'settings' ? " WHERE key NOT IN ('" . implode("','", SYNC_LOCAL_SETTINGS) . "')" : '');
                foreach (db()->query($sql) as $row) {
                    $rows[] = sync_encode_row($t, $row);
                }
                $msg['tables'][$t] = $rows;
            }
        } else {
            $msg['changes'] = $changes;
        }
        set_sync_state('last_try_at', (string)time());
        [$status, $answer, $err] = sync_post(json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        if ($err === '' && $status === 409 && !empty($answer['need_full']) && !$full) {
            // The backup copy has a gap (or is new): send everything.
            set_sync_state('need_full', '1');
            flock($lock, LOCK_UN);
            return sync_push(true, true);
        }
        if ($err !== '' || $status !== 200 || empty($answer['ok'])) {
            $why = $err !== '' ? $err : ($answer['message'] ?? "the backup copy answered with code $status");
            set_sync_state('last_error', date('Y-m-d H:i:s') . ': ' . $why);
            return 'Could not send: ' . $why;
        }
        set_sync_state('acked_seq', (string)$max);
        set_sync_state('last_ok_at', (string)time());
        set_sync_state('need_full', '0');
        set_sync_state('last_error', '');
        set_sync_state('copy_note', (string)($answer['note'] ?? ''));
        db()->prepare('DELETE FROM sync_log WHERE seq <= ?')->execute([$max]);
        $what = $full ? 'Sent everything' : ($changes ? 'Sent ' . count($changes) . ' change' . (count($changes) === 1 ? '' : 's') : 'Still in touch');
        return $what . (!empty($answer['note']) ? ' (' . $answer['note'] . ')' : '') . '.';
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** POST a signed, compressed message. Returns [HTTP status, decoded answer, error message]. */
function sync_post(string $json): array
{
    $body = gzencode($json, 6);
    $time = (string)time();
    $headers = [
        'Content-Type: application/octet-stream',
        'X-Sync-Time: ' . $time,
        'X-Sync-Signature: ' . hash_hmac('sha256', $time . "\n" . $body, sync_config('sync_key')),
    ];
    $url = sync_config('sync_url');
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false]);
        $out = curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $err = $out === false ? 'could not reach ' . (parse_url($url, PHP_URL_HOST) ?: $url) . ' (' . curl_error($c) . ')' : '';
        curl_close($c);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body,
            'timeout' => 60, 'ignore_errors' => true, 'follow_location' => 0]]);
        $out = @file_get_contents($url, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) {
                $status = (int)$m[1];
            }
        }
        $err = $out === false ? 'could not reach ' . (parse_url($url, PHP_URL_HOST) ?: $url) : '';
    }
    $answer = is_string($out) ? json_decode($out, true) : null;
    if ($err === '' && !is_array($answer)) {
        $err = "the backup copy's address did not answer like a backup copy (code $status)";
    }
    return [$status, is_array($answer) ? $answer : [], $err];
}

/** For the Settings page and the Today page on the main copy. */
function sync_status(): array
{
    $problem = sync_problem();
    return [
        'set_up' => $problem === '',
        'problem' => $problem === 'not set up' ? '' : $problem,
        'host' => (string)parse_url(sync_config('sync_url'), PHP_URL_HOST),
        'last_ok' => (int)sync_state('last_ok_at', '0'),
        'waiting' => (int)db()->query('SELECT COUNT(DISTINCT tbl || k) FROM sync_log WHERE seq > ' . (int)sync_state('acked_seq', '0'))->fetchColumn(),
        'error' => sync_state('last_error'),
        'note' => sync_state('copy_note'),
    ];
}

// ---------- backup copy: receiving ----------

/** Check and apply a message from the main copy. Returns [HTTP status, answer]. */
function sync_receive(string $body, string $time, string $signature): array
{
    if (!is_copy()) {
        return [403, ['ok' => false, 'message' => 'This computer is not set up as a backup copy (role => copy in config.php).']];
    }
    $key = sync_config('sync_key');
    if (strlen($key) < 32) {
        return [403, ['ok' => false, 'message' => 'The backup copy has no sync_key (at least 32 characters) in config.php.']];
    }
    if (!hash_equals(hash_hmac('sha256', $time . "\n" . $body, $key), $signature)) {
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
    // Messages must arrive in order and only once.
    if ((float)$msg['sent_at'] <= (float)sync_state('last_sent_at', '0')) {
        return [409, ['ok' => false, 'message' => 'An old message was sent again, so it was ignored.']];
    }
    $full = !empty($msg['full']);
    if (!$full && ($msg['source_id'] !== sync_state('source_id') || (int)$msg['from_seq'] !== (int)sync_state('last_seq', '-1'))) {
        return [409, ['ok' => false, 'need_full' => true, 'message' => 'The backup copy needs a full copy.']];
    }
    $pdo = db();
    $missing = [];
    $pdo->exec('PRAGMA foreign_keys = OFF');
    $pdo->beginTransaction();
    try {
        $tables = sync_tables();
        if ($full) {
            foreach ($tables as $t => $k) {
                $pdo->exec("DELETE FROM $t" . ($t === 'settings' ? " WHERE key NOT IN ('" . implode("','", SYNC_LOCAL_SETTINGS) . "')" : ''));
                foreach ($msg['tables'][$t] ?? [] as $row) {
                    sync_apply_row($t, $k, $row, $missing);
                }
            }
        } else {
            foreach ($msg['changes'] ?? [] as $c) {
                $t = (string)($c['t'] ?? '');
                if (!isset($tables[$t])) {
                    continue;
                }
                if ($c['row'] === null) {
                    if (!($t === 'settings' && in_array($c['k'], SYNC_LOCAL_SETTINGS, true))) {
                        $pdo->prepare("DELETE FROM $t WHERE {$tables[$t]} = ?")->execute([$c['k']]);
                    }
                } else {
                    sync_apply_row($t, $tables[$t], $c['row'], $missing);
                }
            }
        }
        // What the database itself does on the main copy when a session or person is removed.
        $pdo->exec('DELETE FROM food_options WHERE session_id NOT IN (SELECT id FROM sessions)');
        $pdo->exec('UPDATE signins SET member_id = NULL WHERE member_id IS NOT NULL AND member_id NOT IN (SELECT id FROM members)');
        $pdo->exec('UPDATE signins SET session_id = NULL WHERE session_id IS NOT NULL AND session_id NOT IN (SELECT id FROM sessions)');
        set_sync_state('source_id', (string)$msg['source_id']);
        set_sync_state('last_seq', (string)(int)$msg['to_seq']);
        set_sync_state('last_sent_at', (string)$msg['sent_at']);
        set_sync_state('last_received_at', (string)time());
        set_sync_state('main_time', (string)($msg['main_time'] ?? ''));
        if ($full) {
            set_sync_state('last_full_at', (string)time());
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('Sync: ' . $e->getMessage());
        return [500, ['ok' => false, 'message' => 'The backup copy could not save the changes: ' . $e->getMessage()]];
    } finally {
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    setting('__reload');
    $note = $missing ? 'the backup copy is on an older version and skipped: ' . implode(', ', array_keys($missing)) . '; it will catch up after its next update' : '';
    return [200, ['ok' => true, 'last_seq' => (int)$msg['to_seq'], 'note' => $note]];
}

/** Insert or update one row, using only the columns this copy's database has. */
function sync_apply_row(string $table, string $key, array $row, array &$missing): void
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
    $names = array_keys($use);
    $set = implode(', ', array_map(fn($c) => "$c = excluded.$c", array_diff($names, [$key])));
    $q = db()->prepare("INSERT INTO $table (" . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')'
        . ($set !== '' ? " ON CONFLICT($key) DO UPDATE SET $set" : " ON CONFLICT($key) DO NOTHING"));
    $i = 1;
    foreach ($use as $col => $val) {
        $q->bindValue($i++, $val, $cols[$col] && $val !== null ? PDO::PARAM_LOB : (is_int($val) ? PDO::PARAM_INT : ($val === null ? PDO::PARAM_NULL : PDO::PARAM_STR)));
    }
    $q->execute();
}

/** On the backup copy: when the Shed was last in touch, for the banner on every admin page. */
function copy_freshness(): array
{
    $at = (int)sync_state('last_received_at', '0');
    $ago = $at ? time() - $at : null;
    return ['at' => $at, 'ago' => $ago, 'stale' => $ago === null || $ago > 10 * 60];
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
