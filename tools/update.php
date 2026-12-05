<?php
// Update the site from GitHub. Run nightly from a scheduled task:   php tools/update.php
//
// 1. Does nothing while a session is open or about to start (unless --force).
// 2. Fetches the update branch (default "main"). Stops if there is nothing new.
// 3. Backs up the database, moves the code to the new version, checks every PHP file
//    and that the sign-in screen still answers. If anything fails it goes back to the old version.
// 4. Records the result (shown on the admin Settings page) and emails admins who have an email address.
//
// The database (data/) and config.php are not in Git, so updates never touch them.
// Any changes made by hand to the code on this computer are replaced by the GitHub version.
//
// Options: --force (ignore session times)  --check (only report whether an update is waiting)
// config.php: update_branch ('main'), update_remote ('origin'), git_path ('git'),
//             health_url ('http://127.0.0.1:8080/api.php?action=status'; '' to skip), update_notify (true),
//             restart_command (e.g. ['nssm', 'restart', 'ShedSignin']: restarts the web server after a change,
//             so it can't keep serving old code from its cache)
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/lib/bootstrap.php';
require_once __DIR__ . '/backup_lib.php';

$force = in_array('--force', $argv, true);
$checkOnly = in_array('--check', $argv, true);
$branch = $CONFIG['update_branch'] ?? 'main';
$remote = $CONFIG['update_remote'] ?? 'origin';
$healthUrl = $CONFIG['health_url'] ?? 'http://127.0.0.1:8080/api.php?action=status';

$lock = fopen(backup_dir() . '/.update.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    say('Another update is already running.');
    exit(0);
}

$top = trim(git(['rev-parse', '--show-toplevel'], APP_ROOT)[1]);
if ($top === '') {
    finish('failed', 'This folder is not a Git copy of the repository, so it cannot be updated automatically.', 1);
}

// 1. Not during a session.
if (!$force && !$checkOnly && ($why = busy_reason())) {
    say("Not updating: $why");
    record('skipped', $why, null);
    exit(0);
}

// 2. Anything new?
[$code, $out] = git(['fetch', '--quiet', $remote, $branch], $top);
if ($code !== 0) {
    finish('failed', "Could not reach GitHub to check for updates.\n$out", 1);
}
$old = trim(git(['rev-parse', 'HEAD'], $top)[1]);
$new = trim(git(['rev-parse', 'FETCH_HEAD'], $top)[1]);
if ($old === $new) {
    say('Already up to date (' . substr($old, 0, 7) . ').');
    record('up to date', '', null);
    exit(0);
}
$changes = trim(git(['log', '--no-merges', '--format=- %s', "$old..$new"], $top)[1]);
if ($checkOnly) {
    say("An update is waiting:\n$changes");
    exit(0);
}

// 3. Back up, update, check.
try {
    $backup = make_backup('before-update');
} catch (Throwable $e) {
    finish('failed', 'Not updated: the database backup failed (' . $e->getMessage() . ').', 1);
}
$local = trim(git(['status', '--porcelain', '--untracked-files=no'], $top)[1]);
[$code, $out] = git(['reset', '--hard', '--quiet', $new], $top);
if ($code !== 0) {
    git(['reset', '--hard', '--quiet', $old], $top);
    finish('failed', "Not updated: Git could not switch to the new version.\n$out", 1);
}
restart_server();
$problem = check_site($healthUrl);
if ($problem !== '') {
    git(['reset', '--hard', '--quiet', $old], $top);
    restart_server();
    $after = check_site($healthUrl);
    finish('failed', "The new version failed its checks, so the old version was put back.\nProblem: $problem\n"
        . ($after === '' ? 'The old version is working again.' : "WARNING: the old version also fails: $after")
        . "\nDatabase backup from before the update: $backup", 1);
}
finish('updated', 'Updated from ' . substr($old, 0, 7) . ' to ' . substr($new, 0, 7) . ".\n\nChanges:\n" . ($changes ?: '- (no description)')
    . ($local !== '' ? "\n\nChanges made by hand on this computer were replaced:\n$local" : '')
    . "\n\nDatabase backup from before the update: $backup", 0, $new);

// ---------- helpers ----------

function say(string $s): void
{
    echo '[' . date('Y-m-d H:i:s') . "] $s\n";
}

/** Run git without a shell (safe on Windows and Linux). Returns [exit code, output]. */
function git(array $args, string $cwd): array
{
    global $CONFIG;
    // Scheduled tasks often run as a different Windows user from the one who cloned the folder; tell Git that's fine.
    $cmd = array_merge([$CONFIG['git_path'] ?? 'git', '-c', 'safe.directory=' . str_replace('\\', '/', $cwd)], $args);
    return run($cmd, $cwd);
}

function run(array $cmd, string $cwd): array
{
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, null, ['bypass_shell' => true]);
    if (!is_resource($p)) {
        return [127, 'Could not run ' . $cmd[0]];
    }
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($p), $out];
}

/** Why now is a bad time to update, or '' if it's fine. */
function busy_reason(): string
{
    if (setting('demo_mode') === '1') {
        return ''; // demo sign-ins don't matter
    }
    if ($s = current_session()) {
        return $s['name'] . ' is open until ' . $s['end_time'] . '.';
    }
    $n = next_session();
    if ($n && $n['starts'] < new DateTimeImmutable('+60 minutes')) {
        return $n['session']['name'] . ' starts at ' . $n['starts']->format('H:i') . '.';
    }
    return '';
}

/** Check every PHP file, the database tables, and that the sign-in screen answers. '' = all fine. */
function check_site(string $healthUrl): string
{
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->getExtension() !== 'php' || str_contains($f->getPathname(), DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR)) {
            continue;
        }
        [$code, $out] = run([PHP_BINARY, '-l', $f->getPathname()], APP_ROOT);
        if ($code !== 0) {
            return 'PHP error in ' . substr($f->getPathname(), strlen(APP_ROOT) + 1) . ': ' . trim($out);
        }
    }
    // A fresh PHP process loads the new code and brings the database tables up to date.
    [$code, $out] = run([PHP_BINARY, '-r', 'require ' . var_export(APP_ROOT . '/lib/bootstrap.php', true) . '; db(); kiosk_state(); echo "ok";'], APP_ROOT);
    if ($code !== 0 || !str_ends_with(trim($out), 'ok')) {
        return 'The new code could not open the database: ' . trim($out);
    }
    if ($healthUrl !== '') {
        // Give the server a moment (it may be restarting, and PHP re-reads changed files after ~2 seconds).
        $ctx = stream_context_create(['http' => ['timeout' => 15, 'ignore_errors' => true]]);
        for ($try = 1; $try <= 6; $try++) {
            sleep(3);
            $body = @file_get_contents($healthUrl, false, $ctx);
            $json = $body !== false ? json_decode($body, true) : null;
            if (is_array($json) && !empty($json['ok'])) {
                return '';
            }
            if ($body !== false && $try >= 2) {
                break; // it answered, but not properly: no point waiting longer
            }
        }
        return "The sign-in screen did not answer properly at $healthUrl";
    }
    return '';
}

function restart_server(): void
{
    global $CONFIG;
    if (!empty($CONFIG['restart_command'])) {
        [$code, $out] = run((array)$CONFIG['restart_command'], APP_ROOT);
        say($code === 0 ? 'Web server restarted.' : 'Could not restart the web server: ' . trim($out));
    }
}

/** Save the result for the Settings page. */
function record(string $status, string $detail, ?string $version): void
{
    $rec = json_decode(setting('update_status', '{}'), true) ?: [];
    $rec['checked'] = date('Y-m-d H:i');
    $rec['status'] = $status;
    $rec['detail'] = $detail;
    if ($status === 'updated' || $status === 'failed') {
        $rec['last_change'] = date('Y-m-d H:i');
    }
    if ($version) {
        $rec['version'] = substr($version, 0, 7);
        $rec['updated'] = date('Y-m-d H:i');
    }
    set_setting('update_status', json_encode($rec));
}

function finish(string $status, string $detail, int $exit, ?string $version = null): never
{
    global $CONFIG;
    say($detail);
    record($status, $detail, $version);
    if (($CONFIG['update_notify'] ?? true) && in_array($status, ['updated', 'failed'], true)) {
        $to = array_filter(array_column(db()->query("SELECT email FROM admins WHERE email != ''")->fetchAll(), 'email'), 'valid_email');
        $subject = setting('site_name') . ($status === 'updated' ? ': sign-in system updated' : ': sign-in system update FAILED');
        foreach ($to as $addr) {
            send_mail($addr, $subject, $detail);
        }
    }
    exit($exit);
}
