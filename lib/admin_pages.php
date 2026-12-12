<?php
// Admin pages (everything except reports, which are in reports.php).
declare(strict_types=1);

// ---------- layout helpers ----------

function flash(string $msg, string $kind = 'ok'): void
{
    $_SESSION['flash'][] = [$kind, $msg];
}

function redirect(string $page, array $params = []): never
{
    [$page, $anchor] = array_pad(explode('#', $page, 2), 2, ''); // 'settings#site-access': back to that part of the page
    header('Location: ./?' . http_build_query(['p' => $page] + $params) . ($anchor !== '' ? '#' . $anchor : ''));
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
}

function head(string $title, bool $nav = true): void
{
    $site = setting('site_name');
    $page = $_GET['p'] ?? 'dashboard';
    $links = [
        'dashboard' => 'Today', 'here' => "Who's here", 'members' => 'People', 'sessions' => 'Sessions & food',
        'signins' => 'Sign-in log', 'reports' => 'Reports', 'settings' => 'Settings', 'admins' => 'Admins',
    ];
    echo '<!DOCTYPE html><html lang="en-GB"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . h($title) . ' – ' . h($site) . ' admin</title>'
        . '<link rel="icon" href="../assets/icon.svg" type="image/svg+xml">'
        . '<link rel="stylesheet" href="../assets/admin.css?v=6">'
        . '<script src="../assets/admin.js?v=4" defer></script>';
    $kiosk = !empty($_SESSION['from_kiosk']);
    $osk = $kiosk && setting('osk') !== '0';
    if ($osk) {
        echo '<link rel="stylesheet" href="../assets/osk.css?v=1"><script src="../assets/osk.js?v=2" defer></script>';
    }
    echo '</head><body' . ($kiosk ? ' data-kiosk-idle="' . ($nav ? 120 : 60) . '"' : '') . ($osk ? ' data-osk' : '') . '>';
    echo '<header class="bar"><a class="brand" href="./"><img src="../assets/icon.svg" alt="" width="30" height="30"> '
        . h($site) . ' admin</a>';
    if ($nav) {
        echo '<nav>';
        foreach ($links as $k => $label) {
            $on = ($page === $k || ($k === 'members' && in_array($page, ['member', 'import'], true))
                || ($k === 'sessions' && $page === 'session') || ($k === 'reports' && $page === 'schedules')) ? ' class="on"' : '';
            echo '<a href="./?p=' . $k . '"' . $on . '>' . h($label) . '</a>';
        }
        echo '</nav><form method="post" action="./?p=logout" class="logout" id="logout">' . csrf_field()
            . '<span>' . h($_SESSION['admin_name'] ?? '') . '</span><button class="btn small">'
            . (!empty($_SESSION['from_kiosk']) ? 'Sign out and return to sign-in screen' : 'Sign out') . '</button></form>';
    } elseif (!empty($_SESSION['from_kiosk'])) {
        echo '<a class="btn small back" href="../">Back to the sign-in screen</a>';
    }
    echo '</header>';
    if (!empty($_SESSION['from_kiosk'])) {
        echo '<div class="kiosk-note" id="kiosk-note" hidden>No one has touched the screen for a while. '
            . 'Going back to the sign-in screen in <b id="kiosk-count">15</b> seconds. <button type="button" class="btn small" id="kiosk-stay">Stay here</button></div>';
    }
    if ($nav && proxy_unlisted()) {
        echo '<div class="sync-banner">This site is reached through a reverse proxy that is not set up yet, so the sign-in screen and the country check turn everyone away. '
            . '<a href="./?p=settings#site-access">Set it up</a></div>';
    }
    if ($nav && ($sw = sync_warning()) !== '') {
        echo '<div class="sync-banner">' . $sw . ' <a href="./?p=settings#second-copy">Details</a></div>';
    }
    if (setting('demo_mode') === '1' && $nav) {
        echo '<div class="demo">Demo mode is ON: the sign-in screen is open all the time and sign-ins are not counted in reports. '
            . '<a href="./?p=settings">Change</a></div>';
    }
    echo '<main>';
    foreach ($_SESSION['flash'] ?? [] as [$kind, $msg]) {
        echo '<p class="flash ' . h($kind) . '">' . h($msg) . '</p>';
    }
    unset($_SESSION['flash']);
    echo '<h1>' . h($title) . '</h1>';
}

function foot(): void
{
    echo '</main></body></html>';
}

function weekday_select(string $name, int $value): string
{
    $o = '<select name="' . h($name) . '" id="' . h($name) . '">';
    for ($i = 1; $i <= 7; $i++) {
        $o .= '<option value="' . $i . '"' . ($i === $value ? ' selected' : '') . '>' . weekday_name($i) . '</option>';
    }
    return $o . '</select>';
}

// ---------- first run and login ----------

/** The second site before anything has arrived from the Shed PC. */
function page_second_waiting(): void
{
    head('Second copy', false);
    echo '<p>This is the <b>second copy</b> of the sign-in system. Nothing has arrived from the Shed PC yet.</p>'
        . '<p class="muted">Once the Shed PC is set up to exchange with this one (sync_url and sync_key in its config.php), everything is copied '
        . 'within a minute, including the admin accounts: then sign in here with the same username and password as at the Shed.</p>';
    foot();
}

/** When the two copies were last in touch: [time, seconds ago, too long?]. */
function sync_contact(): array
{
    $s = sync_status();
    return [$s['last_ok'], $s['ago'], !$s['last_ok'] || $s['ago'] > 10 * 60];
}

/** Settings page: the second copy of the system at another site. */
function second_copy_card(): void
{
    $s = sync_status();
    echo '<section class="card" id="second-copy"><h2>Second copy at another site</h2>';
    if ($s['mode'] === 'alone') {
        echo '<p>There is no second copy. A second copy of the system on another computer (for example a web server at a volunteer\'s home) '
            . 'can be kept in step with this one, so that the details are in two places, and if there is a fire the list of who was at the Shed '
            . 'can be seen from elsewhere. Both copies can be used. See "Second copy at another site" in the README.</p></section>';
        return;
    }
    if ($s['problem'] !== '') {
        echo '<p class="flash error">' . h($s['problem']) . '</p></section>';
        return;
    }
    $when = $s['last_ok'] ? h(date('D j M H:i', $s['last_ok'])) . ' (' . h(ago_text((int)$s['ago'])) . ')' : 'never';
    if ($s['mode'] === 'second') {
        echo '<p>This is the <b>second copy</b>. The Shed PC gets in touch every few seconds to swap changes made on either computer. '
            . 'Changes can be made on both; if the same thing is changed on both at once, the most recent change is kept.</p>'
            . '<p>Last in touch with the Shed PC: <b>' . $when . '</b>.</p>';
    } else {
        echo '<p>This PC swaps changes with the second copy at <b>' . h($s['host']) . '</b> every few seconds. Changes can be made on both; '
            . 'if the same thing is changed on both at once, the most recent change is kept.</p>'
            . '<p>Last in touch: <b>' . $when . '</b>. Changes waiting to be sent: <b>' . $s['waiting'] . '</b>.</p>';
        if ($s['error']) {
            echo '<p class="flash error">Last problem: ' . h($s['error']) . '</p>';
        }
    }
    if ($s['note']) {
        echo '<p class="flash">' . h(ucfirst($s['note'])) . '.</p>';
    }
    if ($s['mode'] === 'shed') {
        echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="sync_now"><button class="btn">Swap changes now</button> '
            . '<span class="muted">Normally not needed: the "second copy" task on this PC does it by itself.</span></form>';
    }
    echo '</section>';
}

/** A warning at the top of the admin pages if the two copies have not been in touch for a while ('' if all is well or there is no second copy). */
function sync_warning(): string
{
    $s = sync_status();
    if ($s['mode'] === 'alone') {
        return '';
    }
    if ($s['problem'] !== '') {
        return 'Second copy: ' . h($s['problem']);
    }
    [$at, $ago, $stale] = sync_contact();
    if (!$stale) {
        return '';
    }
    $since = $at ? h(date('D j M H:i', $at)) . ' (' . h(ago_text((int)$ago)) . ')' : 'they were linked';
    return $s['mode'] === 'second'
        ? '<b>Not in touch with the Shed PC</b> since ' . $since . ': people may have signed in or out at the Shed since then.'
        : '<b>Not in touch with the second copy</b> at ' . h($s['host']) . ' since ' . $since . '.';
}

/** Settings page: where the sign-in screen may be used. */
function kiosk_place_card(): void
{
    $ip = client_ip();
    $list = kiosk_allow_list();
    $local = access_value('kiosk_allow_local');
    echo '<section class="card" id="kiosk-place"><h2>Where the sign-in screen can be used</h2>'
        . '<p>The sign-in screen only works at the Shed. It always works on this computer itself'
        . ($local ? ' and on its local network' : '')
        . '. Add the Shed\'s internet address here, or better its No-IP (dynamic DNS) name such as <i>mensshed.ddns.net</i>, '
        . 'which keeps working when the address changes. One per line; address ranges like 203.0.113.0/24 are fine too. '
        . 'This list is the same on both copies.</p>';
    if (!$list) {
        echo '<p class="muted">' . (sync_mode() === 'alone' ? 'The list is empty, so the sign-in screen can be used from anywhere that can reach this computer.'
            : 'The list is empty, so the sign-in screen can only be used on this computer' . ($local ? ' and its local network' : '') . '.') . '</p>';
    } else {
        foreach ($list as $entry) {
            if (ip_range($entry) === null) {
                $ips = kiosk_entry_addresses($entry);
                echo '<p class="muted">' . h($entry) . ' is now ' . ($ips ? h(implode(', ', $ips)) : '<b>not found</b>') . '.</p>';
            }
        }
    }
    echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="kiosk_allow">'
        . '<label>Shed addresses <textarea name="kiosk_allow" rows="3" maxlength="2000">' . h(implode("\n", $list)) . '</textarea></label>'
        . '<label class="inline"><input type="checkbox" name="kiosk_allow_local" value="1"' . ($local ? ' checked' : '') . '> '
        . 'Also on this computer\'s local network (<b>this computer only</b>: untick it on a server at home)</label>'
        . '<p class="muted">Your address now: <b>' . h($ip) . '</b>' . (kiosk_allowed($ip) ? ' (the sign-in screen works here).' : ' (the sign-in screen does not work here).') . '</p>'
        . '<button class="btn primary">Save</button></form></section>';
}

/** Settings page: reverse proxy and countries (this computer only). */
function site_access_card(): void
{
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $fwd = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    $ip = client_ip();
    $proxies = trusted_proxies();
    $countries = geo_countries();
    echo '<section class="card" id="site-access"><h2>Who can reach this site</h2>'
        . '<p class="muted">These settings are for <b>this computer only</b> (they are not copied to the other copy). '
        . 'They matter on a server that can be reached from the internet, such as a second copy at home. '
        . 'This computer itself, local networks, Tailscale and the Shed addresses above can always get in.</p>';
    echo '<p>Your address: <b>' . h($ip) . '</b>'
        . ($ip !== $remote && $ip !== 'unknown' ? ', through the reverse proxy at ' . h($remote) : '') . '.'
        . ($ip !== 'unknown' && $countries && !ip_is_private($ip) ? (geo_match($ip, $countries) ? ' It is in ' . h(implode(', ', $countries)) . '.' : '') : '') . '</p>';
    if (proxy_unlisted()) {
        echo '<div class="flash error">This page came through a reverse proxy at <b>' . h($remote) . '</b> (passing on ' . h($fwd) . ') '
            . 'that is not listed below, so visitors\' addresses can\'t be told apart: the sign-in screen and the country check turn everyone away. '
            . 'If that proxy is yours, add it.'
            . '<form method="post" style="margin-top:8px">' . csrf_field() . '<input type="hidden" name="action" value="trust_proxy">'
            . '<input type="hidden" name="proxy" value="' . h($remote) . '"><button class="btn">Add ' . h($remote) . ' as this server\'s reverse proxy</button></form></div>';
    }
    echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="site_access">'
        . '<h3>Reverse proxy</h3><p class="muted">If this server is behind a reverse proxy (nginx, Caddy, Apache…), list the proxy\'s address '
        . 'as this server sees it (often 127.0.0.1), one per line. The proxy must pass on the visitor\'s address (X-Forwarded-For). '
        . 'Leave empty if there is no proxy.</p>'
        . '<label>Reverse proxy addresses <textarea name="trusted_proxies" rows="2" maxlength="500">' . h(implode("\n", $proxies)) . '</textarea></label>'
        . '<h3>Countries</h3><p class="muted">Only let in internet addresses in these countries. Tick none to allow any country.</p><div class="row">';
    foreach (GEO_COMMON as $cc => $name) {
        echo '<label class="inline"><input type="checkbox" name="countries[]" value="' . $cc . '"' . (in_array($cc, $countries, true) ? ' checked' : '') . '> '
            . h($name) . '</label>';
    }
    echo '</div><label>Other countries (two-letter codes, e.g. IE ES) <input name="countries_other" value="'
        . h(implode(' ', array_diff($countries, array_keys(GEO_COMMON)))) . '" maxlength="100"></label>'
        . '<button class="btn primary">Save</button> <span class="muted">You can\'t save a change that would turn away your own address.</span></form>';
    if ($countries) {
        echo '<p class="muted" style="margin-top:14px">' . h(geo_summary()) . ' It is refreshed by itself each month. '
            . 'IP Geolocation by <a href="https://db-ip.com" rel="noopener">DB-IP</a>. Country lists are good, not perfect: if someone in Guernsey '
            . 'is turned away, add their address to the Shed addresses or tick another country.</p>'
            . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="geo_download"><button class="btn">Download the latest list now</button></form>';
    }
    echo '</section>';
}

function page_setup(): void
{
    $err = '';
    if (is_post() && csrf_ok($_POST['csrf'] ?? null)) {
        $u = trim($_POST['username'] ?? '');
        $p = (string)($_POST['password'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._@-]{3,40}$/', $u)) {
            $err = 'Choose a username of 3 to 40 letters or numbers.';
        } elseif (strlen($p) < 10) {
            $err = 'The password must be at least 10 characters long.';
        } elseif ($p !== ($_POST['password2'] ?? '')) {
            $err = 'The two passwords do not match.';
        } else {
            $e = trim($_POST['email'] ?? '');
            insert_row('admins', ['username' => $u, 'password_hash' => password_hash($p, PASSWORD_DEFAULT),
                'email' => valid_email($e) ? $e : '', 'created_at' => date('Y-m-d H:i:s')]);
            flash('Admin account created. Please sign in.');
            header('Location: ./');
            exit;
        }
    }
    head('Set up the first admin account', false);
    echo '<p>No admin accounts exist yet. Create the first one now; you can add more admins afterwards.</p>';
    if ($err) {
        echo '<p class="flash error">' . h($err) . '</p>';
    }
    echo '<form method="post" class="card narrow">' . csrf_field()
        . '<label>Username <input name="username" required autocomplete="username"></label>'
        . '<label>Email (for reports, optional) <input type="email" name="email"></label>'
        . '<label>Password (at least 10 characters) <input type="password" name="password" required autocomplete="new-password"></label>'
        . '<label>Password again <input type="password" name="password2" required autocomplete="new-password"></label>'
        . '<button class="btn primary">Create admin account</button></form>';
    foot();
}

function page_login(): void
{
    $err = '';
    if (is_post()) {
        if (!csrf_ok($_POST['csrf'] ?? null)) {
            $err = 'The form had expired. Please try again.';
        } elseif (rate_limited('admin', 10, 600)) {
            $err = 'Too many failed attempts. Please wait 10 minutes and try again.';
        } else {
            $q = db()->prepare('SELECT * FROM admins WHERE username = ?');
            $q->execute([trim($_POST['username'] ?? '')]);
            $a = $q->fetch();
            $ok = $a && password_verify((string)($_POST['password'] ?? ''), $a['password_hash']);
            if ($ok && (int)$a['starter_password'] === 1 && !ip_is_private(client_ip())) {
                // The shared starter password is only good enough on the Shed's own network (or Tailscale).
                $err = 'This account still has the shared starter password, so it only works at the Shed. Sign in there and choose your own password first.';
            } elseif ($ok) {
                clear_failures('admin');
                session_regenerate_id(true);
                $_SESSION['admin_id'] = (int)$a['id'];
                $_SESSION['admin_name'] = $a['username'];
                $_SESSION['seen'] = time();
                $_SESSION['csrf'] = bin2hex(random_bytes(16));
                if (password_needs_rehash($a['password_hash'], PASSWORD_DEFAULT)) {
                    db()->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')
                        ->execute([password_hash($_POST['password'], PASSWORD_DEFAULT), $a['id']]);
                }
                db()->prepare('UPDATE admins SET last_login = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $a['id']]);
                header('Location: ./');
                exit;
            }
            if (!$ok) {
                note_failure('admin');
                $err = 'Wrong username or password.';
            }
        }
    }
    head('Admin sign-in', false);
    if ($err) {
        echo '<p class="flash error">' . h($err) . '</p>';
    }
    echo '<form method="post" action="./" class="card narrow">' . csrf_field()
        . '<label>Username <input name="username" required autofocus autocomplete="username"></label>'
        . '<label>Password <input type="password" name="password" required autocomplete="current-password"></label>'
        . '<button class="btn primary">Sign in</button></form>'
        . '<p class="muted"><a href="../">Back to the visitor sign-in screen</a></p>';
    foot();
}

// ---------- today ----------

function page_dashboard(): void
{
    if (is_post()) {
        if (($_POST['action'] ?? '') === 'manual') {
            manual_signin();
        }
        extra_session_action($_POST['action'] ?? '');
        redirect('dashboard');
    }
    $state = kiosk_state();
    $today = date('Y-m-d');
    head('Today, ' . date('l j F Y'));

    echo '<div class="tiles">';
    if ($state['demo']) {
        echo '<div class="tile warn"><b>Demo mode</b><span>Sign-in screen open for practice</span></div>';
    } elseif ($state['kind'] === 'scheduled') {
        echo '<div class="tile good"><b>Sign-in is OPEN</b><span>' . h($state['session']['name']) . ' until '
            . h($state['session']['end_time']) . '</span></div>';
    } elseif ($state['kind'] === 'extra') {
        echo '<div class="tile good"><b>Extra session</b><span>' . h($state['session']['name']) . ', since '
            . h($state['session']['start_time']) . '</span></div>';
    } elseif ($state['kind'] === 'outside') {
        $n = next_session();
        echo '<div class="tile"><b>No session on</b><span>People can still sign in and out.'
            . ($n ? ' Next: ' . h($n['session']['name']) . ', ' . h($n['starts']->format('l j F H:i')) : '') . '</span></div>';
    } else {
        $n = next_session();
        echo '<div class="tile"><b>Sign-in is closed</b><span>'
            . ($n ? 'Next: ' . h($n['session']['name']) . ', ' . h($n['starts']->format('l j F H:i')) : 'No sessions set up')
            . '</span></div>';
    }
    $q = db()->prepare('SELECT * FROM signins WHERE signin_date = ? AND demo = 0 ORDER BY signin_time');
    $q->execute([$today]);
    $rows = $q->fetchAll();
    $inNow = count(array_filter($rows, fn($r) => $r['signout_time'] === ''));
    echo '<a class="tile link-tile" href="./?p=here"><b>' . $inNow . '</b><span>in the building now ›</span></a>';
    echo '<div class="tile"><b>' . count($rows) . '</b><span>signed in today</span></div>';
    $food = [];
    foreach ($rows as $r) {
        if ($r['food_choice'] !== '') {
            $food[$r['food_choice']] = ($food[$r['food_choice']] ?? 0) + 1;
        }
    }
    foreach ($food as $name => $n) {
        echo '<div class="tile"><b>' . $n . '</b><span>' . h($name) . '</span></div>';
    }
    echo '</div>';

    echo '<h2>Signed in today</h2>';
    if (!$rows) {
        echo '<p class="muted">Nobody has signed in yet today.</p>';
    } else {
        echo '<table><thead><tr><th>In</th><th>Out</th><th>Name</th><th>Type</th><th>Session</th><th>Food</th><th>Email</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            echo '<tr><td>' . h(substr($r['signin_time'], 0, 5)) . '</td><td>' . ($r['signout_time'] === '' ? '<span class="tag in">still here</span>' : h(substr($r['signout_time'], 0, 5)))
                . '</td><td>' . h($r['member_name']) . '</td><td>' . h(type_label($r['person_type'])) . '</td><td>'
                . h($r['session_name']) . '</td><td>' . h($r['food_choice'] ?: '–') . '</td><td>'
                . h($r['email_requested'] ? $r['email_status'] : '–') . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    // Manual sign-in for anyone the screen can't find.
    $members = db()->query('SELECT id, first_name, last_name, postcode FROM members WHERE active = 1 ORDER BY first_name, last_name')->fetchAll();
    $sessions = db()->query('SELECT * FROM sessions WHERE active = 1 ORDER BY weekday, start_time')->fetchAll();
    $cur = current_session();
    if (!$cur) { // after closing time, default to the session that ran today
        foreach ($sessions as $s) {
            if ((int)$s['weekday'] === (int)date('N')) { $cur = $s; }
        }
    }
    echo '<h2>Sign someone in by hand</h2><p class="muted">For anyone the sign-in screen cannot find, or who has two matching records. '
        . 'They should still read the health and safety statement.</p>'
        . '<form method="post" class="card row">' . csrf_field() . '<input type="hidden" name="action" value="manual">'
        . '<label>Person <select name="member_id" required><option value="">Choose…</option>';
    foreach ($members as $m) {
        echo '<option value="' . (int)$m['id'] . '">' . h($m['first_name'] . ' ' . $m['last_name'] . ' (' . $m['postcode'] . ')') . '</option>';
    }
    echo '</select></label><label>Session <select name="session_id" required>';
    if ($state['kind'] === 'extra' || $state['kind'] === 'outside') {
        echo '<option value="now" selected>' . h($state['session']['name']) . ' (now)</option>';
        $cur = null;
    }
    foreach ($sessions as $s) {
        $sel = $cur && (int)$cur['id'] === (int)$s['id'] ? ' selected' : '';
        echo '<option value="' . (int)$s['id'] . '"' . $sel . '>' . h(session_label($s)) . '</option>';
    }
    echo '</select></label><label>Food <input name="food_choice" placeholder="Leave empty for none" maxlength="60"></label>'
        . '<button class="btn primary">Sign in</button></form>';
    extra_session_card();
    foot();
}

function manual_signin(): void
{
    $m = db()->prepare('SELECT * FROM members WHERE id = ?');
    $m->execute([(int)($_POST['member_id'] ?? 0)]);
    $m = $m->fetch();
    if (($_POST['session_id'] ?? '') === 'now') {
        $st = kiosk_state();
        $s = $st['kind'] === 'extra' || $st['kind'] === 'outside' ? $st['session'] : null;
    } else {
        $s = session_by_id((int)($_POST['session_id'] ?? 0));
    }
    if (!$m || !$s) {
        flash('Please choose a person and a session.', 'error');
        redirect('dashboard');
    }
    insert_row('signins', ['member_id' => $m['id'], 'member_name' => trim($m['first_name'] . ' ' . $m['last_name']),
        'session_id' => $s['id'] ?: null, 'session_name' => $s['name'], 'extra_session_id' => $s['extra_id'] ?? null,
        'signin_date' => date('Y-m-d'), 'signin_time' => date('H:i:s'), 'food_choice' => mb_substr(trim($_POST['food_choice'] ?? ''), 0, 60),
        'agreed_hs' => 1, 'email_status' => 'signed in by ' . ($_SESSION['admin_name'] ?? 'admin'), 'person_type' => $m['member_type']]);
    flash($m['first_name'] . ' has been signed in.');
    redirect('dashboard');
}

// ---------- visitors / members ----------

function page_members(): void
{
    if (is_post()) {
        $id = (int)($_POST['id'] ?? 0);
        $act = $_POST['action'] ?? '';
        if ($act === 'toggle') {
            db()->prepare('UPDATE members SET active = 1 - active WHERE id = ?')->execute([$id]);
            flash('Updated.');
        } elseif ($act === 'delete') {
            db()->prepare('DELETE FROM members WHERE id = ?')->execute([$id]);
            flash('Removed. Their past visits still count in the reports.');
        }
        redirect('members', array_filter(['q' => $_POST['q'] ?? '', 'show' => $_POST['show'] ?? '', 'type' => $_POST['type'] ?? '']));
    }
    $qtext = trim($_GET['q'] ?? '');
    $show = $_GET['show'] ?? 'active';
    $type = in_array($_GET['type'] ?? '', ['member', 'volunteer', 'visitor'], true) ? $_GET['type'] : '';
    $sql = 'SELECT m.*, (SELECT MAX(signin_date) FROM signins s WHERE s.member_id = m.id AND s.demo = 0) AS last_visit,
                   (SELECT COUNT(*) FROM signins s WHERE s.member_id = m.id AND s.demo = 0) AS visits
            FROM members m WHERE 1';
    $args = [];
    if ($show === 'active') {
        $sql .= ' AND active = 1';
    } elseif ($show === 'inactive') {
        $sql .= ' AND active = 0';
    }
    if ($type !== '') {
        $sql .= ' AND member_type = ?';
        $args[] = $type;
    }
    if ($qtext !== '') {
        $sql .= " AND (first_name || ' ' || last_name || ' ' || postcode || ' ' || email) LIKE ?";
        $args[] = '%' . $qtext . '%';
    }
    $sql .= ' ORDER BY first_name, last_name';
    $q = db()->prepare($sql);
    $q->execute($args);
    $rows = $q->fetchAll();

    head('People: members and visitors');
    echo '<p class="muted">People on this list can sign in with their first name and the last 3 characters of their postcode. '
        . 'Switching someone off stops them signing in but keeps their record.</p>';
    echo '<div class="toolbar"><a class="btn primary" href="./?p=member">Add a person</a> <a class="btn" href="./?p=import">Import from a spreadsheet (CSV)</a>'
        . '<form method="get" class="search"><input type="hidden" name="p" value="members">'
        . '<input name="q" value="' . h($qtext) . '" placeholder="Search name, postcode, email">'
        . '<select name="show">';
    foreach (['active' => 'Can sign in', 'inactive' => 'Switched off', 'all' => 'Everyone'] as $k => $v) {
        echo '<option value="' . $k . '"' . ($show === $k ? ' selected' : '') . '>' . $v . '</option>';
    }
    echo '</select><select name="type"><option value="">All types</option>';
    foreach (['member' => 'Members', 'volunteer' => 'Volunteers', 'visitor' => 'Visitors'] as $k => $v) {
        echo '<option value="' . $k . '"' . ($type === $k ? ' selected' : '') . '>' . $v . '</option>';
    }
    echo '</select><button class="btn">Search</button></form></div>';
    echo '<p>' . count($rows) . ' ' . (count($rows) === 1 ? 'person' : 'people') . '</p>';
    echo '<table><thead><tr><th>Name</th><th>Postcode</th><th>Signs in with</th><th>Type</th><th>Email</th><th>Emergency contact</th><th>Visits</th><th>Last visit</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $cls = $r['active'] ? '' : ' class="off"';
        echo "<tr$cls><td><a href=\"./?p=member&id=" . (int)$r['id'] . '">' . h($r['first_name'] . ' ' . $r['last_name']) . '</a>'
            . ($r['active'] ? '' : ' <span class="tag">switched off</span>')
            . ($r['source'] === 'kiosk' || $r['source'] === 'kiosk-demo' ? ' <span class="tag" title="They added themselves at the sign-in screen">added at the screen</span>' : '') . '</td>'
            . '<td>' . h($r['postcode']) . '</td><td><code>' . h($r['first_name']) . ' / ' . h(postcode_tail($r['postcode'])) . '</code></td>'
            . '<td>' . h(type_label($r['member_type'])) . '</td><td>' . h($r['email']) . '</td>'
            . '<td>' . ($r['emergency_name'] !== '' || $r['emergency_phone'] !== '' ? 'Yes' : '<span class="muted">None</span>') . '</td><td>' . (int)$r['visits'] . '</td>'
            . '<td>' . h($r['last_visit'] ? date('j M Y', strtotime($r['last_visit'])) : '–') . '</td><td class="actions">'
            . '<form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
            . '<input type="hidden" name="q" value="' . h($qtext) . '"><input type="hidden" name="show" value="' . h($show) . '"><input type="hidden" name="type" value="' . h($type) . '">'
            . '<button class="btn small" name="action" value="toggle">' . ($r['active'] ? 'Switch off' : 'Switch on') . '</button> '
            . '<button class="btn small danger" name="action" value="delete" data-confirm="Remove ' . h($r['first_name'] . ' ' . $r['last_name'])
            . ' completely?">Remove</button></form></td></tr>';
    }
    echo '</tbody></table>';
    foot();
}

function member_fields(): array
{
    return [
        'first_name' => trim($_POST['first_name'] ?? ''),
        'last_name' => trim($_POST['last_name'] ?? ''),
        'postcode' => clean_postcode($_POST['postcode'] ?? ''),
        'email' => trim($_POST['email'] ?? ''),
        'phone' => trim($_POST['phone'] ?? ''),
        'address' => mb_substr(trim($_POST['address'] ?? ''), 0, 200),
        'member_type' => in_array($_POST['member_type'] ?? '', ['visitor', 'member', 'volunteer'], true) ? $_POST['member_type'] : 'member',
        'active' => !empty($_POST['active']) ? 1 : 0,
        'notes' => trim($_POST['notes'] ?? ''),
        'emergency_name' => mb_substr(trim($_POST['emergency_name'] ?? ''), 0, 80),
        'emergency_phone' => mb_substr(trim($_POST['emergency_phone'] ?? ''), 0, 30),
        'emergency_note' => mb_substr(trim($_POST['emergency_note'] ?? ''), 0, 500),
    ];
}

function member_problem(array $f, int $id): string
{
    if ($f['first_name'] === '' || mb_strlen($f['first_name']) > 40) {
        return 'Please enter a first name.';
    }
    if (strlen(preg_replace('/\s/', '', $f['postcode'])) < 3) {
        return 'Please enter a postcode (at least the last 3 characters).';
    }
    if ($f['email'] !== '' && !valid_email($f['email'])) {
        return 'That email address does not look right.';
    }
    // Two active people with the same first name and postcode ending can't be told apart at the screen.
    if ($f['active']) {
        foreach (db()->query('SELECT id, first_name, last_name, postcode FROM members WHERE active = 1') as $o) {
            if ((int)$o['id'] !== $id && norm_name($o['first_name']) === norm_name($f['first_name'])
                && postcode_tail($o['postcode']) === postcode_tail($f['postcode'])) {
                return 'Warning: ' . $o['first_name'] . ' ' . $o['last_name'] . ' already signs in with the same first name and postcode ending. '
                    . 'Saved anyway, but neither of them will be able to sign in on the screen; a volunteer will need to sign them in by hand.';
            }
        }
    }
    return '';
}

function page_member(): void
{
    $id = (int)($_GET['id'] ?? 0);
    $m = null;
    if ($id) {
        $q = db()->prepare('SELECT * FROM members WHERE id = ?');
        $q->execute([$id]);
        $m = $q->fetch();
        if (!$m) {
            flash('That person was not found.', 'error');
            redirect('members');
        }
    }
    $err = '';
    if (is_post()) {
        $f = member_fields();
        $err = member_problem($f, $id);
        if ($err === '' || str_starts_with($err, 'Warning')) {
            if ($id) {
                $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($f)));
                db()->prepare("UPDATE members SET $set WHERE id = ?")->execute([...array_values($f), $id]);
            } else {
                $f['created_at'] = date('Y-m-d H:i:s');
                insert_row('members', $f);
            }
            flash($err ?: 'Saved ' . $f['first_name'] . ' ' . $f['last_name'] . '.', $err ? 'error' : 'ok');
            redirect('members');
        }
        $m = $f + ['id' => $id];
    }
    $m = $m ?? ['first_name' => '', 'last_name' => '', 'postcode' => '', 'email' => '', 'phone' => '', 'address' => '', 'member_type' => 'member', 'active' => 1, 'notes' => '',
                'emergency_name' => '', 'emergency_phone' => '', 'emergency_note' => ''];
    head($id ? 'Edit ' . $m['first_name'] . ' ' . $m['last_name'] : 'Add a person');
    if ($err) {
        echo '<p class="flash error">' . h($err) . '</p>';
    }
    echo '<form method="post" class="card narrow">' . csrf_field()
        . '<label>First name (used to sign in) <input name="first_name" value="' . h($m['first_name']) . '" required maxlength="40"></label>'
        . '<label>Last name <input name="last_name" value="' . h($m['last_name']) . '" maxlength="60"></label>'
        . '<label>Address (without the postcode) <input name="address" value="' . h($m['address']) . '" maxlength="200"></label>'
        . '<label>Postcode (members sign in with the last 3 characters; visitors with all of it) <input name="postcode" value="' . h($m['postcode']) . '" required maxlength="10"></label>'
        . '<label>Email (optional; without one, the screen won\'t offer an email confirmation) <input type="email" name="email" value="' . h($m['email']) . '" maxlength="120"></label>'
        . '<label>Phone (optional) <input name="phone" value="' . h($m['phone']) . '" maxlength="30"></label>'
        . '<label>Type <select name="member_type">';
    foreach (['member' => 'Member', 'volunteer' => 'Volunteer', 'visitor' => 'Visitor'] as $k => $v) {
        echo '<option value="' . $k . '"' . ($m['member_type'] === $k ? ' selected' : '') . '>' . $v . '</option>';
    }
    echo '</select></label>'
        . '<fieldset><legend>In an emergency</legend>'
        . '<label>Emergency contact name <input name="emergency_name" value="' . h($m['emergency_name']) . '" maxlength="80" placeholder="For example: Sue Le Page (wife)"></label>'
        . '<label>Emergency contact phone <input name="emergency_phone" value="' . h($m['emergency_phone']) . '" maxlength="30"></label>'
        . '<label>Emergency note (medical conditions or anything a first aider should know) <textarea name="emergency_note" rows="2" maxlength="500">'
        . h($m['emergency_note']) . '</textarea></label>'
        . '<p class="muted">Only admins see these, on the Who\'s here page when someone is signed in.</p></fieldset>'
        . '<label class="inline"><input type="checkbox" name="active" value="1"' . ($m['active'] ? ' checked' : '') . '> Can sign in</label>'
        . '<label>Notes (only admins see these) <textarea name="notes" rows="3" maxlength="1000">' . h($m['notes']) . '</textarea></label>'
        . '<button class="btn primary">Save</button> <a class="btn" href="./?p=members">Cancel</a></form>';
    foot();
}

function page_import(): void
{
    $result = null;
    if (is_post() && isset($_FILES['csv']) && is_uploaded_file($_FILES['csv']['tmp_name'])) {
        $fh = fopen($_FILES['csv']['tmp_name'], 'r');
        $header = fgetcsv($fh, null, ',', '"', '\\') ?: [];
        $header = array_map(fn($x) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$x))), $header);
        $col = fn(array $names) => array_values(array_filter(array_map(fn($n) => array_search($n, $header, true), $names), fn($x) => $x !== false))[0] ?? null;
        $cFirst = $col(['first_name', 'first name', 'firstname', 'forename']);
        $cLast = $col(['last_name', 'last name', 'lastname', 'surname']);
        $cPc = $col(['postcode', 'post code', 'postal code']);
        $cEmail = $col(['email', 'email address', 'e-mail']);
        $cPhone = $col(['phone', 'telephone', 'mobile']);
        $cType = $col(['type', 'member_type', 'member type']);
        $cEName = $col(['emergency name', 'emergency contact', 'emergency contact name', 'emergency_name', 'next of kin']);
        $cEPhone = $col(['emergency phone', 'emergency number', 'emergency contact phone', 'emergency contact number', 'emergency_phone', 'next of kin phone']);
        $cENote = $col(['emergency note', 'emergency_note', 'medical', 'medical notes']);
        $cAddr = $col(['address', 'postal address', 'address 1', 'address line 1']);
        $result = ['added' => 0, 'skipped' => []];
        if ($cFirst === null || $cPc === null) {
            $result['skipped'][] = 'The first row must have column names, including "first name" and "postcode".';
        } else {
            $existing = [];
            foreach (db()->query('SELECT first_name, postcode FROM members') as $e) {
                $existing[norm_name($e['first_name']) . '|' . clean_postcode($e['postcode'])] = true;
            }
            $cell = fn(array $row, ?int $c, int $max) => $c === null ? '' : mb_substr(trim((string)($row[$c] ?? '')), 0, $max);
            $line = 1;
            db()->beginTransaction();
            while (($row = fgetcsv($fh, null, ',', '"', '\\')) !== false) {
                $line++;
                $first = trim($row[$cFirst] ?? '');
                $pc = clean_postcode($row[$cPc] ?? '');
                if ($first === '' && $pc === '') {
                    continue;
                }
                if ($first === '' || strlen(str_replace(' ', '', $pc)) < 3) {
                    $result['skipped'][] = "Line $line: missing first name or postcode.";
                    continue;
                }
                $key = norm_name($first) . '|' . $pc;
                if (isset($existing[$key])) {
                    $result['skipped'][] = "Line $line: $first ($pc) is already on the list.";
                    continue;
                }
                $email = trim($cEmail !== null ? ($row[$cEmail] ?? '') : '');
                $type = strtolower(trim($cType !== null ? ($row[$cType] ?? '') : ''));
                insert_row('members', ['first_name' => $first, 'last_name' => trim($cLast !== null ? ($row[$cLast] ?? '') : ''), 'postcode' => $pc,
                    'email' => valid_email($email) ? $email : '', 'phone' => trim($cPhone !== null ? ($row[$cPhone] ?? '') : ''),
                    'member_type' => in_array($type, ['member', 'volunteer'], true) ? $type : ($type === '' ? 'member' : 'visitor'),
                    'created_at' => date('Y-m-d H:i:s'), 'emergency_name' => $cell($row, $cEName, 80), 'emergency_phone' => $cell($row, $cEPhone, 30),
                    'emergency_note' => $cell($row, $cENote, 500), 'address' => $cell($row, $cAddr, 200)]);
                $existing[$key] = true;
                $result['added']++;
            }
            db()->commit();
        }
        fclose($fh);
    }
    head('Import people from a spreadsheet');
    if ($result) {
        echo '<p class="flash ok">Added ' . $result['added'] . ' ' . ($result['added'] === 1 ? 'person' : 'people') . '.</p>';
        if ($result['skipped']) {
            echo '<div class="card"><b>Not imported:</b><ul>';
            foreach (array_slice($result['skipped'], 0, 200) as $s) {
                echo '<li>' . h($s) . '</li>';
            }
            echo '</ul></div>';
        }
    }
    echo '<p>Save the spreadsheet as a <b>CSV</b> file. The first row must hold the column names. Recognised columns: '
        . '<code>first name</code>, <code>last name</code>, <code>address</code>, <code>postcode</code>, <code>email</code>, <code>phone</code>, <code>type</code> '
        . '(member, visitor or volunteer), <code>emergency name</code>, <code>emergency phone</code>, <code>emergency note</code>. Only first name and postcode are required. People already on the list (same first name and postcode) are skipped.</p>'
        . '<form method="post" enctype="multipart/form-data" class="card narrow">' . csrf_field()
        . '<label>CSV file <input type="file" name="csv" accept=".csv,text/csv" required></label>'
        . '<button class="btn primary">Import</button> <a class="btn" href="./?p=members">Back</a></form>';
    foot();
}

// ---------- sessions and food ----------

function page_sessions(): void
{
    if (is_post()) {
        $id = (int)($_POST['id'] ?? 0);
        $act = $_POST['action'] ?? '';
        if ($act === 'toggle') {
            db()->prepare('UPDATE sessions SET active = 1 - active WHERE id = ?')->execute([$id]);
            flash('Updated.');
        } elseif ($act === 'delete') {
            db()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
            flash('Session removed. Past sign-ins are kept.');
        }
        redirect('sessions');
    }
    $rows = db()->query('SELECT * FROM sessions ORDER BY weekday, start_time')->fetchAll();
    head('Sessions and food');
    echo '<p class="muted">The sign-in screen is only open during these times (Guernsey time). '
        . 'If a session offers food, people choose from its food list when they sign in.</p>';
    echo '<p><a class="btn primary" href="./?p=session">Add a session</a></p>';
    echo '<table><thead><tr><th>Session</th><th>Day</th><th>Time</th><th>Food</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($rows as $s) {
        $food = $s['food_enabled'] ? implode(', ', array_column(food_options((int)$s['id']), 'name')) : '';
        echo '<tr' . ($s['active'] ? '' : ' class="off"') . '><td><a href="./?p=session&id=' . (int)$s['id'] . '">' . h($s['name']) . '</a></td>'
            . '<td>' . weekday_name((int)$s['weekday']) . '</td><td>' . h($s['start_time'] . '–' . $s['end_time']) . '</td>'
            . '<td>' . ($s['food_enabled'] ? h($food ?: 'On, but no food listed') : '<span class="muted">No food</span>') . '</td>'
            . '<td>' . ($s['active'] ? 'On' : '<span class="tag">Off</span>') . '</td><td class="actions"><form method="post">' . csrf_field()
            . '<input type="hidden" name="id" value="' . (int)$s['id'] . '">'
            . '<a class="btn small" href="./?p=session&id=' . (int)$s['id'] . '">Edit</a> '
            . '<button class="btn small" name="action" value="toggle">' . ($s['active'] ? 'Switch off' : 'Switch on') . '</button> '
            . '<button class="btn small danger" name="action" value="delete" data-confirm="Remove this session?">Remove</button></form></td></tr>';
    }
    echo '</tbody></table>';
    foot();
}

function page_session(): void
{
    $id = (int)($_GET['id'] ?? 0);
    $s = $id ? session_by_id($id) : null;
    if ($id && !$s) {
        redirect('sessions');
    }
    $err = '';
    $preview = null;
    if (is_post()) {
        $act = $_POST['action'] ?? 'save';
        if ($act === 'save') {
            $f = [
                'name' => trim($_POST['name'] ?? ''),
                'weekday' => max(1, min(7, (int)($_POST['weekday'] ?? 1))),
                'start_time' => (string)($_POST['start_time'] ?? ''),
                'end_time' => (string)($_POST['end_time'] ?? ''),
                'food_enabled' => !empty($_POST['food_enabled']) ? 1 : 0,
                'active' => !empty($_POST['active']) ? 1 : 0,
                'report_enabled' => !empty($_POST['report_enabled']) ? 1 : 0,
                'report_admin_ids' => posted_admin_ids('admins'),
                'report_extra_emails' => clean_extra_emails($_POST['extra'] ?? ''),
            ];
            if ($f['name'] === '') {
                $err = 'Please give the session a name.';
            } elseif (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $f['start_time']) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $f['end_time'])) {
                $err = 'Please enter the times as HH:MM, for example 09:00.';
            } elseif ($f['end_time'] <= $f['start_time']) {
                $err = 'The end time must be after the start time.';
            } else {
                if ($id) {
                    $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($f)));
                    db()->prepare("UPDATE sessions SET $set WHERE id = ?")->execute([...array_values($f), $id]);
                } else {
                    $id = insert_row('sessions', $f);
                }
                flash('Session saved.');
                redirect('session', ['id' => $id]);
            }
            $s = $f + ['id' => $id];
        } elseif ($id && ($act === 'report_preview' || $act === 'report_send')) {
            $date = last_session_date($s);
            [$subject, $body] = session_report_text($s, $date);
            if ($act === 'report_send') {
                $r = send_report(report_recipients($s['report_admin_ids'], $s['report_extra_emails']), $subject, $body);
                flash('Report for ' . date('j M Y', strtotime($date)) . ': ' . $r, $r === 'sent' ? 'ok' : 'error');
                redirect('session', ['id' => $id]);
            }
            $preview = [$subject, $body];
        } elseif ($id && $act === 'food_add') {
            $name = mb_substr(trim($_POST['food_name'] ?? ''), 0, 60);
            if ($name !== '') {
                $max = db()->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM food_options WHERE session_id = ?');
                $max->execute([$id]);
                insert_row('food_options', ['session_id' => $id, 'name' => $name, 'sort_order' => (int)$max->fetchColumn()]);
                flash('Added ' . $name . '.');
            }
            redirect('session', ['id' => $id]);
        } elseif ($id && $act === 'food_save') {
            foreach ((array)($_POST['food'] ?? []) as $fid => $f) {
                $name = mb_substr(trim($f['name'] ?? ''), 0, 60);
                if ($name === '') {
                    continue;
                }
                db()->prepare('UPDATE food_options SET name = ?, sort_order = ?, active = ? WHERE id = ? AND session_id = ?')
                    ->execute([$name, (int)($f['sort'] ?? 0), !empty($f['active']) ? 1 : 0, (int)$fid, $id]);
            }
            flash('Food list saved.');
            redirect('session', ['id' => $id]);
        } elseif ($id && $act === 'food_delete') {
            db()->prepare('DELETE FROM food_options WHERE id = ? AND session_id = ?')->execute([(int)($_POST['food_id'] ?? 0), $id]);
            flash('Removed.');
            redirect('session', ['id' => $id]);
        }
    }
    $s = $s ?? ['name' => '', 'weekday' => 6, 'start_time' => '10:00', 'end_time' => '14:00', 'food_enabled' => 0, 'active' => 1,
                'report_enabled' => 1, 'report_admin_ids' => '', 'report_extra_emails' => ''];
    head($id ? 'Edit session: ' . $s['name'] : 'Add a session');
    if ($err) {
        echo '<p class="flash error">' . h($err) . '</p>';
    }
    echo '<form method="post" class="card narrow">' . csrf_field() . '<input type="hidden" name="action" value="save">'
        . '<label>Name <input name="name" value="' . h($s['name']) . '" required maxlength="60" placeholder="e.g. Saturday breakfast session"></label>'
        . '<label>Day ' . weekday_select('weekday', (int)$s['weekday']) . '</label>'
        . '<div class="row"><label>Sign-in opens <input type="time" name="start_time" value="' . h($s['start_time']) . '" required></label>'
        . '<label>Sign-in closes <input type="time" name="end_time" value="' . h($s['end_time']) . '" required></label></div>'
        . '<label class="inline"><input type="checkbox" name="food_enabled" value="1"' . ($s['food_enabled'] ? ' checked' : '') . '> Offer food at this session</label>'
        . '<label class="inline"><input type="checkbox" name="active" value="1"' . ($s['active'] ? ' checked' : '') . '> Session is on</label>'
        . '<h2 id="report">Report after the session</h2>'
        . '<label class="inline"><input type="checkbox" name="report_enabled" value="1"' . ($s['report_enabled'] ? ' checked' : '') . '> '
        . 'Email a report (numbers, first visits, food, who came) when sign-in closes</label>'
        . admin_checkboxes('admins', $s['report_admin_ids'])
        . '<label>Other email addresses (comma separated) <input name="extra" value="' . h($s['report_extra_emails']) . '"></label>'
        . '<p class="buttons"><button class="btn primary">Save session</button> <a class="btn" href="./?p=sessions">Back</a>';
    if ($id) {
        echo ' <button class="btn" name="action" value="report_preview" formnovalidate>Preview the last report</button>'
            . ' <button class="btn" name="action" value="report_send" formnovalidate data-confirm="Email the report for the last session now?">Send the last report now</button>';
    }
    echo '</p></form>';
    if ($preview) {
        echo '<section class="card"><h2>Preview: ' . h($preview[0]) . '</h2><pre class="preview">' . h($preview[1]) . '</pre></section>';
    }

    if ($id) {
        $food = food_options($id, false);
        echo '<h2>Food choices</h2>';
        if (!$s['food_enabled']) {
            echo '<p class="muted">Food is switched off for this session, so these will not be shown. Tick “Offer food” above to use them.</p>';
        }
        echo '<p class="muted">People always also get the choice “No food for me today, thanks”.</p>';
        if ($food) {
            echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="food_save">'
                . '<table><thead><tr><th>Choice</th><th>Order</th><th>Shown</th><th></th></tr></thead><tbody>';
            foreach ($food as $f) {
                $fid = (int)$f['id'];
                echo '<tr><td><input name="food[' . $fid . '][name]" value="' . h($f['name']) . '" maxlength="60"></td>'
                    . '<td><input type="number" class="short" name="food[' . $fid . '][sort]" value="' . (int)$f['sort_order'] . '"></td>'
                    . '<td><input type="checkbox" name="food[' . $fid . '][active]" value="1"' . ($f['active'] ? ' checked' : '') . '></td>'
                    . '<td><button class="btn small danger" form="del-' . $fid . '" data-confirm="Remove ' . h($f['name']) . '?">Remove</button></td></tr>';
            }
            echo '</tbody></table><button class="btn primary">Save food list</button></form>';
            foreach ($food as $f) {
                echo '<form method="post" id="del-' . (int)$f['id'] . '">' . csrf_field()
                    . '<input type="hidden" name="action" value="food_delete"><input type="hidden" name="food_id" value="' . (int)$f['id'] . '"></form>';
            }
        }
        echo '<form method="post" class="card row">' . csrf_field() . '<input type="hidden" name="action" value="food_add">'
            . '<label>New food choice <input name="food_name" maxlength="60" placeholder="e.g. Bacon on toast" required></label>'
            . '<button class="btn">Add</button></form>';
    }
    foot();
}

// ---------- sign-in log ----------

function page_signins(): void
{
    if (is_post()) {
        $act = $_POST['action'] ?? '';
        if ($act === 'delete') {
            db()->prepare('DELETE FROM signins WHERE id = ?')->execute([(int)($_POST['id'] ?? 0)]);
            flash('Sign-in deleted.');
        } elseif ($act === 'clear_demo') {
            $n = db()->exec('DELETE FROM signins WHERE demo = 1');
            // Visitors who added themselves at the screen in demo mode, and never signed in for real.
            $v = db()->exec("DELETE FROM members WHERE source = 'kiosk-demo'
                             AND id NOT IN (SELECT member_id FROM signins WHERE member_id IS NOT NULL)");
            flash("Deleted $n demo sign-ins" . ($v ? " and $v visitors added in demo mode" : '') . '.');
        }
        redirect('signins', array_filter(['from' => $_POST['from'] ?? '', 'to' => $_POST['to'] ?? '', 'demo' => $_POST['demo'] ?? '']));
    }
    $from = valid_date($_GET['from'] ?? '') ?: date('Y-m-d', strtotime('-6 days'));
    $to = valid_date($_GET['to'] ?? '') ?: date('Y-m-d');
    $demo = ($_GET['demo'] ?? '') === '1' ? 1 : 0;
    $q = db()->prepare('SELECT * FROM signins WHERE signin_date BETWEEN ? AND ? AND demo = ? ORDER BY signin_date DESC, signin_time DESC');
    $q->execute([$from, $to, $demo]);
    $rows = $q->fetchAll();

    if (($_GET['csv'] ?? '') === '1') {
        csv_out('sign-ins ' . $from . ' to ' . $to . '.csv',
            ['Date', 'Signed in', 'Signed out', 'Name', 'Type', 'Session', 'Food', 'Agreed to health and safety', 'Email'],
            array_map(fn($r) => [$r['signin_date'], $r['signin_time'], $r['signout_time'], $r['member_name'], type_label($r['person_type']), $r['session_name'], $r['food_choice'],
                $r['agreed_hs'] ? 'Yes' : 'No', $r['email_requested'] ? $r['email_status'] : ''], $rows));
    }

    head('Sign-in log');
    $demoCount = (int)db()->query('SELECT COUNT(*) FROM signins WHERE demo = 1')->fetchColumn();
    echo '<form method="get" class="toolbar"><input type="hidden" name="p" value="signins">'
        . '<label>From <input type="date" name="from" value="' . h($from) . '"></label>'
        . '<label>To <input type="date" name="to" value="' . h($to) . '"></label>'
        . '<label>Show <select name="demo"><option value="0">Real sign-ins</option><option value="1"' . ($demo ? ' selected' : '') . '>Demo sign-ins</option></select></label>'
        . '<button class="btn">Show</button> <a class="btn" href="./?' . h(http_build_query(['p' => 'signins', 'from' => $from, 'to' => $to, 'demo' => $demo, 'csv' => 1])) . '">Download CSV</a></form>';
    if ($demoCount) {
        echo '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="action" value="clear_demo">'
            . '<span class="muted">' . $demoCount . ' demo sign-ins stored. </span><button class="btn small danger" data-confirm="Delete all demo sign-ins?">Delete demo sign-ins</button></form>';
    }
    echo '<p>' . count($rows) . ' sign-ins</p><table><thead><tr><th>Date</th><th>In</th><th>Out</th><th>Name</th><th>Type</th><th>Session</th><th>Food</th><th>H&amp;S</th><th>Email</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td>' . h(date('D j M Y', strtotime($r['signin_date']))) . '</td><td>' . h(substr($r['signin_time'], 0, 5)) . '</td><td>'
            . h($r['signout_time'] === '' ? '–' : substr($r['signout_time'], 0, 5)) . '</td><td>'
            . h($r['member_name']) . '</td><td>' . h(type_label($r['person_type'])) . '</td><td>' . h($r['session_name']) . '</td><td>' . h($r['food_choice'] ?: '–') . '</td><td>'
            . ($r['agreed_hs'] ? 'Agreed' : '–') . '</td><td>' . h($r['email_requested'] ? $r['email_status'] : '–') . '</td><td class="actions">'
            . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . (int)$r['id'] . '">'
            . '<input type="hidden" name="from" value="' . h($from) . '"><input type="hidden" name="to" value="' . h($to) . '"><input type="hidden" name="demo" value="' . $demo . '">'
            . '<button class="btn small danger" data-confirm="Delete this sign-in?">Delete</button></form></td></tr>';
    }
    echo '</tbody></table>';
    foot();
}

function valid_date(string $d): string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d ? $d : '';
}

function csv_out(string $filename, array $header, array $rows): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the file as UTF-8
    $safe = fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v; // stop spreadsheet formulas
    fputcsv($out, $header, ',', '"', '\\');
    foreach ($rows as $r) {
        fputcsv($out, array_map($safe, $r), ',', '"', '\\');
    }
    exit;
}

// ---------- settings ----------

function page_settings(): void
{
    if (is_post()) {
        $act = $_POST['action'] ?? '';
        if ($act === 'general') {
            set_setting('site_name', mb_substr(trim($_POST['site_name'] ?? ''), 0, 60) ?: "Men's Shed Guernsey");
            set_setting('reset_seconds', (string)max(3, min(60, (int)($_POST['reset_seconds'] ?? 10))));
            set_setting('osk', !empty($_POST['osk']) ? '1' : '0');
            set_setting('any_time', !empty($_POST['any_time']) ? '1' : '0');
            flash('Saved.');
        } elseif ($act === 'demo') {
            set_setting('demo_mode', !empty($_POST['demo_mode']) ? '1' : '0');
            set_setting('demo_session_id', (string)(int)($_POST['demo_session_id'] ?? 0));
            flash(!empty($_POST['demo_mode']) ? 'Demo mode is on.' : 'Demo mode is off. The sign-in screen now follows the session times.');
        } elseif ($act === 'hs') {
            set_setting('hs_title', mb_substr(trim($_POST['hs_title'] ?? ''), 0, 80) ?: 'Health and safety');
            set_setting('hs_text', mb_substr(trim(str_replace("\r\n", "\n", $_POST['hs_text'] ?? '')), 0, 5000));
            set_setting('hs_visitor_title', mb_substr(trim($_POST['hs_visitor_title'] ?? ''), 0, 80) ?: 'Health and safety for visitors');
            set_setting('hs_visitor_text', mb_substr(trim(str_replace("\r\n", "\n", $_POST['hs_visitor_text'] ?? '')), 0, 5000));
            flash('Health and safety statements saved.');
        } elseif ($act === 'mail') {
            $mode = in_array($_POST['mail_mode'] ?? '', ['off', 'mail', 'smtp'], true) ? $_POST['mail_mode'] : 'off';
            $from = trim($_POST['mail_from'] ?? '');
            if ($mode !== 'off' && !valid_email($from)) {
                flash('Please enter a valid “from” email address.', 'error');
                redirect('settings');
            }
            set_setting('mail_mode', $mode);
            set_setting('mail_from', $from);
            set_setting('mail_from_name', mb_substr(trim($_POST['mail_from_name'] ?? ''), 0, 60));
            set_setting('smtp_host', trim($_POST['smtp_host'] ?? ''));
            set_setting('smtp_port', (string)(int)($_POST['smtp_port'] ?? 587));
            set_setting('smtp_secure', in_array($_POST['smtp_secure'] ?? '', ['tls', 'ssl', 'none'], true) ? $_POST['smtp_secure'] : 'tls');
            set_setting('smtp_user', trim($_POST['smtp_user'] ?? ''));
            if (($_POST['smtp_pass'] ?? '') !== '') {
                set_setting('smtp_pass', (string)$_POST['smtp_pass']);
            }
            flash('Email settings saved.');
        } elseif ($act === 'membership') {
            $e = trim($_POST['membership_email'] ?? '');
            if ($e !== '' && !valid_email($e)) {
                flash('That email address does not look right.', 'error');
                redirect('settings');
            }
            set_setting('membership_email', $e);
            flash($e === '' ? 'No membership secretary email: changes made on the screen will not be emailed.' : 'Saved. Changes made on the screen will be emailed to ' . $e . '.');
        } elseif ($act === 'sync_now') {
            $r = sync_exchange(true);
            flash($r, str_starts_with($r, 'Could not') ? 'error' : 'ok');
            redirect('settings#second-copy');
        } elseif ($act === 'kiosk_allow') {
            $entries = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', (string)($_POST['kiosk_allow'] ?? ''))), 'strlen')));
            $bad = array_filter($entries, fn($e) => ip_range($e) === null && !preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*$/i', $e));
            if ($bad) {
                flash('These do not look like internet addresses or names: ' . implode(', ', $bad), 'error');
                redirect('settings#kiosk-place');
            }
            set_setting('kiosk_allow', implode("\n", array_slice($entries, 0, 20)));
            set_setting('kiosk_allow_local', !empty($_POST['kiosk_allow_local']) ? '1' : '0');
            flash($entries ? 'Saved. The sign-in screen works at: ' . implode(', ', $entries) . (!empty($_POST['kiosk_allow_local']) ? ' (and on this computer\'s local network).' : '.')
                : 'Saved: no Shed addresses.');
            redirect('settings#kiosk-place');
        } elseif ($act === 'trust_proxy' || $act === 'site_access') {
            $proxies = $act === 'trust_proxy' ? array_values(array_unique([...trusted_proxies(), trim((string)($_POST['proxy'] ?? ''))]))
                : split_list((string)($_POST['trusted_proxies'] ?? ''));
            $countries = $act === 'trust_proxy' ? geo_countries() : array_values(array_unique(array_map('strtoupper', [
                ...array_intersect((array)($_POST['countries'] ?? []), array_keys(GEO_COMMON)), ...split_list((string)($_POST['countries_other'] ?? ''))])));
            $bad = [...array_filter($proxies, fn($p) => ip_range($p) === null), ...array_filter($countries, fn($c) => !preg_match('/^[A-Z]{2}$/', $c))];
            if ($bad) {
                flash('These do not look right: ' . implode(', ', $bad) . ' (proxies are addresses like 127.0.0.1; countries are two letters like GG).', 'error');
                redirect('settings#site-access');
            }
            // Try the new settings on this very request first, so nobody can lock themselves out.
            $try = ['trusted_proxies' => $proxies, 'geo_countries' => $countries];
            $data = null;
            $d = geo_data();
            if ($countries && (!$d || array_diff($countries, $d['countries'] ?? []))) {
                [$ok, $msg, $data] = geo_download($countries);
                if (!$ok) {
                    flash($msg . ' Nothing was changed.', 'error');
                    redirect('settings#site-access');
                }
                $try['geo_data'] = $data;
            }
            $GLOBALS['ACCESS_TRY'] = $try;
            $ip = client_ip();
            $allowed = geo_allowed($ip);
            $GLOBALS['ACCESS_TRY'] = [];
            if (!$allowed) {
                flash('Not saved: your own address (' . $ip . ') would be turned away' . ($ip === 'unknown' ? ', as it comes through a reverse proxy that is not listed' : '')
                    . '. Make the change from an allowed address, the home network or the server itself.', 'error');
                redirect('settings#site-access');
            }
            if ($data) {
                geo_save($data);
            }
            set_setting('trusted_proxies', implode("\n", $proxies));
            set_setting('geo_countries', implode(' ', $countries));
            flash('Saved. ' . ($countries ? 'Only addresses in ' . implode(', ', $countries) . ' (and local networks and the Shed) can reach this site.' : 'Any country can reach this site.'));
            redirect('settings#site-access');
        } elseif ($act === 'geo_download') {
            [$ok, $msg, $data] = geo_download(geo_countries());
            if ($ok) {
                geo_save($data);
            }
            flash($msg, $ok ? 'ok' : 'error');
            redirect('settings#site-access');
        } elseif ($act === 'mail_test') {
            $to = trim($_POST['test_to'] ?? '');
            $r = send_mail($to, setting('site_name') . ': test email', "This is a test email from the sign-in system.\n\nIf you can read this, email is working.");
            flash($r === 'sent' ? "Test email sent to $to." : 'The test email was not sent: ' . ($r === 'off' ? 'email is switched off.' : $r), $r === 'sent' ? 'ok' : 'error');
        }
        redirect('settings');
    }
    $sessions = db()->query('SELECT * FROM sessions ORDER BY weekday, start_time')->fetchAll();
    head('Settings');

    echo '<section class="card"><h2>Demo mode</h2><p>Demo mode keeps the sign-in screen open all the time so people can try it. '
        . 'Sign-ins made in demo mode are kept apart and are <b>not</b> counted in the reports. You can delete them from the Sign-in log.</p>'
        . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="demo">'
        . '<label class="inline"><input type="checkbox" name="demo_mode" value="1"' . (setting('demo_mode') === '1' ? ' checked' : '') . '> Demo mode on</label>'
        . '<label>Show the screen as if it were <select name="demo_session_id"><option value="0">the first session with food</option>';
    foreach ($sessions as $s) {
        echo '<option value="' . (int)$s['id'] . '"' . ((int)setting('demo_session_id') === (int)$s['id'] ? ' selected' : '') . '>' . h(session_label($s)) . '</option>';
    }
    echo '</select></label><button class="btn primary">Save</button></form></section>';

    echo '<section class="card"><h2>General</h2><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="general">'
        . '<label>Name shown on the screen <input name="site_name" value="' . h(setting('site_name')) . '" maxlength="60"></label>'
        . '<label>Seconds before the “Thank you” screen clears <input type="number" class="short" min="3" max="60" name="reset_seconds" value="' . h(setting('reset_seconds')) . '"></label>'
        . '<label class="inline"><input type="checkbox" name="osk" value="1"' . (setting('osk') !== '0' ? ' checked' : '') . '> '
        . 'Show the on-screen keyboard on the sign-in screen (and on admin pages opened from it)</label>'
        . '<label class="inline"><input type="checkbox" name="any_time" value="1"' . (setting('any_time', '1') === '1' ? ' checked' : '') . '> '
        . 'Let people sign in at any time. Outside the session times (and extra sessions), sign-ins are recorded as “' . OUTSIDE_SESSION . '”. '
        . 'Signing out always works.</label>'
        . '<button class="btn primary">Save</button></form></section>';

    echo '<section class="card"><h2>Health and safety statements</h2><p class="muted">Everyone must tick to agree when they sign in. '
        . 'Members (and volunteers) see the first; visitors see the second, as they may not be allowed to use the machinery. Keep them short.</p>'
        . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="hs">'
        . '<div class="cols"><div><h3>For members</h3>'
        . '<label>Heading <input name="hs_title" value="' . h(setting('hs_title')) . '" maxlength="80"></label>'
        . '<label>Statement <textarea name="hs_text" rows="12" maxlength="5000">' . h(setting('hs_text')) . '</textarea></label></div>'
        . '<div><h3>For visitors</h3>'
        . '<label>Heading <input name="hs_visitor_title" value="' . h(setting('hs_visitor_title')) . '" maxlength="80"></label>'
        . '<label>Statement <textarea name="hs_visitor_text" rows="12" maxlength="5000">' . h(setting('hs_visitor_text')) . '</textarea></label></div></div>'
        . '<button class="btn primary">Save</button></form></section>';

    echo '<section class="card"><h2>Membership secretary</h2><p class="muted">When someone changes their emergency contact or other details on the sign-in screen, '
        . 'the change is saved straight away and an email with the old and new details goes to this address (email must be switched on below).</p>'
        . '<form method="post" class="row">' . csrf_field() . '<input type="hidden" name="action" value="membership">'
        . '<label>Membership secretary’s email <input type="email" name="membership_email" value="' . h(setting('membership_email')) . '" maxlength="120"></label>'
        . '<button class="btn primary">Save</button></form></section>';

    $mode = setting('mail_mode');
    echo '<section class="card"><h2>Email confirmations</h2><p class="muted">When email is on, people are offered a confirmation email when they sign in. '
        . 'For most hosting, use your email provider’s SMTP details (for Microsoft 365: smtp.office365.com, port 587, TLS; for Gmail: smtp.gmail.com, port 587, TLS with an app password).</p>'
        . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="mail">'
        . '<label>Sending email <select name="mail_mode">';
    foreach (['off' => 'Off: do not offer emails', 'smtp' => 'Send through an SMTP server (recommended)', 'mail' => 'Use the web server’s own mail (PHP mail)'] as $k => $v) {
        echo '<option value="' . $k . '"' . ($mode === $k ? ' selected' : '') . '>' . h($v) . '</option>';
    }
    echo '</select></label>'
        . '<div class="row"><label>From address <input type="email" name="mail_from" value="' . h(setting('mail_from')) . '"></label>'
        . '<label>From name <input name="mail_from_name" value="' . h(setting('mail_from_name')) . '"></label></div>'
        . '<div class="row"><label>SMTP server <input name="smtp_host" value="' . h(setting('smtp_host')) . '" placeholder="smtp.office365.com"></label>'
        . '<label>Port <input type="number" class="short" name="smtp_port" value="' . h(setting('smtp_port')) . '"></label>'
        . '<label>Security <select name="smtp_secure">';
    foreach (['tls' => 'TLS (STARTTLS, port 587)', 'ssl' => 'SSL (port 465)', 'none' => 'None'] as $k => $v) {
        echo '<option value="' . $k . '"' . (setting('smtp_secure') === $k ? ' selected' : '') . '>' . $v . '</option>';
    }
    echo '</select></label></div><div class="row"><label>SMTP username <input name="smtp_user" value="' . h(setting('smtp_user')) . '" autocomplete="off"></label>'
        . '<label>SMTP password <input type="password" name="smtp_pass" placeholder="' . (setting('smtp_pass') !== '' ? '(saved: leave empty to keep)' : '') . '" autocomplete="new-password"></label></div>'
        . '<button class="btn primary">Save email settings</button></form>'
        . '<form method="post" class="row">' . csrf_field() . '<input type="hidden" name="action" value="mail_test">'
        . '<label>Send a test email to <input type="email" name="test_to" required></label><button class="btn">Send test</button></form></section>';

    kiosk_place_card();
    site_access_card();
    second_copy_card();
    $u = json_decode(setting('update_status', '{}'), true) ?: [];
    echo '<section class="card"><h2>Software updates</h2>';
    if (!$u) {
        echo '<p class="muted">Automatic updates from GitHub have not run on this computer yet.</p>';
    } else {
        echo '<p>Version: <b>' . h($u['version'] ?? 'as installed') . '</b>' . (isset($u['updated']) ? ', updated ' . h($u['updated']) : '') . '.<br>'
            . 'Last check: ' . h($u['checked'] ?? '–') . ', result: <b>' . h($u['status'] ?? '–') . '</b>.</p>';
        if (($u['detail'] ?? '') !== '') {
            echo '<pre class="preview">' . h($u['detail']) . '</pre>';
        }
    }
    echo '<p class="muted">Updates are checked every night and are never installed while a session is open or about to start. '
        . 'Admins with an email address are told when an update is installed or fails.</p></section>';
    foot();
}

// ---------- admins ----------

function page_admins(): void
{
    $me = (int)$_SESSION['admin_id'];
    if (is_post()) {
        $act = $_POST['action'] ?? '';
        if ($act === 'add') {
            $u = trim($_POST['username'] ?? '');
            $p = (string)($_POST['password'] ?? '');
            $e = trim($_POST['email'] ?? '');
            if (!preg_match('/^[A-Za-z0-9._@-]{3,40}$/', $u)) {
                flash('Choose a username of 3 to 40 letters or numbers.', 'error');
            } elseif (strlen($p) < 10) {
                flash('The password must be at least 10 characters long.', 'error');
            } elseif ($e !== '' && !valid_email($e)) {
                flash('That email address does not look right.', 'error');
            } else {
                try {
                    insert_row('admins', ['username' => $u, 'password_hash' => password_hash($p, PASSWORD_DEFAULT), 'email' => $e,
                        'created_at' => date('Y-m-d H:i:s')]);
                    flash("Admin $u added.");
                } catch (PDOException $e) {
                    flash('That username is already taken.', 'error');
                }
            }
        } elseif ($act === 'password') {
            $q = db()->prepare('SELECT password_hash FROM admins WHERE id = ?');
            $q->execute([$me]);
            $p = (string)($_POST['new'] ?? '');
            if (!password_verify((string)($_POST['current'] ?? ''), (string)$q->fetchColumn())) {
                flash('Your current password was not right.', 'error');
            } elseif (strlen($p) < 10) {
                flash('The new password must be at least 10 characters long.', 'error');
            } elseif ($p !== ($_POST['new2'] ?? '')) {
                flash('The two new passwords do not match.', 'error');
            } elseif (hash_equals((string)($_POST['current'] ?? ''), $p)) {
                flash('Please choose a password different from the one you were given.', 'error');
            } else {
                db()->prepare('UPDATE admins SET password_hash = ?, must_change_password = 0, starter_password = 0 WHERE id = ?')->execute([password_hash($p, PASSWORD_DEFAULT), $me]);
                flash('Your password has been changed.');
            }
        } elseif ($act === 'email') {
            $e = trim($_POST['email'] ?? '');
            if ($e !== '' && !valid_email($e)) {
                flash('That email address does not look right.', 'error');
            } else {
                db()->prepare('UPDATE admins SET email = ? WHERE id = ?')->execute([$e, (int)($_POST['id'] ?? 0)]);
                flash('Email address saved.');
            }
        } elseif ($act === 'screen') {
            $id = (int)($_POST['id'] ?? 0);
            $mid = (int)($_POST['member_id'] ?? 0);
            if ($mid) {
                $q = db()->prepare("SELECT id FROM members WHERE id = ? AND member_type != 'visitor'");
                $q->execute([$mid]);
                $mid = (int)$q->fetchColumn();
            }
            [$photo, $err] = uploaded_photo();
            if ($err) {
                flash($err, 'error');
            } else {
                db()->prepare('UPDATE admins SET member_id = ?, on_screen = ? WHERE id = ?')
                    ->execute([$mid ?: null, isset($_POST['on_screen']) ? 1 : 0, $id]);
                if ($photo !== null) {
                    $u = db()->prepare('UPDATE admins SET photo = ?, photo_at = ? WHERE id = ?');
                    $u->bindValue(1, $photo, PDO::PARAM_LOB);
                    $u->bindValue(2, date('YmdHis'));
                    $u->bindValue(3, $id, PDO::PARAM_INT);
                    $u->execute();
                } elseif (isset($_POST['remove_photo'])) {
                    db()->prepare("UPDATE admins SET photo = NULL, photo_at = '' WHERE id = ?")->execute([$id]);
                }
                flash('Saved.');
            }
        } elseif ($act === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id === $me) {
                flash('You cannot remove your own account.', 'error');
            } else {
                db()->prepare('DELETE FROM admins WHERE id = ?')->execute([$id]);
                flash('Admin removed.');
            }
        }
        redirect('admins');
    }
    $rows = db()->query('SELECT id, username, email, created_at, last_login, must_change_password, starter_password FROM admins ORDER BY username')->fetchAll();
    $mine = array_values(array_filter($rows, fn($r) => (int)$r['id'] === $me))[0] ?? null;
    head('Admins');
    if ($mine && $mine['must_change_password']) {
        echo '<section class="card must-change"><h2>Choose your own password</h2>'
            . '<p>You signed in with a starter password. Please choose your own now (at least 10 characters). '
            . 'The other admin pages open once you have.</p>'
            . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="password">'
            . '<label>Starter password <input type="password" name="current" required autocomplete="current-password"></label>'
            . '<label>New password <input type="password" name="new" required autocomplete="new-password"></label>'
            . '<label>New password again <input type="password" name="new2" required autocomplete="new-password"></label>'
            . '<button class="btn primary">Save my new password</button></form></section>';
        foot();
        return;
    }
    echo '<p class="muted">Admins can sign in to this back office. Give each an email address if they should receive the email reports.</p>';
    $starters = array_column(array_filter($rows, fn($r) => $r['starter_password']), 'username');
    if ($starters) {
        echo '<p class="flash error">Still on the shared starter password: <b>' . h(implode(', ', $starters)) . '</b>. '
            . 'That is fine for trying the system out, but change them (or remove the accounts) before real membership data goes in.</p>';
    }
    echo '<table><thead><tr><th>Username</th><th>Email (for reports)</th><th>Added</th><th>Last signed in</th><th></th></tr></thead><tbody>';
    foreach ($rows as $a) {
        echo '<tr><td>' . h($a['username']) . ((int)$a['id'] === $me ? ' <span class="tag">you</span>' : '') . '</td>'
            . '<td><form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="action" value="email"><input type="hidden" name="id" value="' . (int)$a['id'] . '">'
            . '<input type="email" name="email" value="' . h($a['email']) . '" placeholder="none"> <button class="btn small">Save</button></form></td>'
            . '<td>' . h(substr($a['created_at'], 0, 10))
            . '</td><td>' . h($a['last_login'] ? substr($a['last_login'], 0, 16) : '–')
            . ($a['starter_password'] ? ' <span class="tag">shared starter password</span>' : '') . '</td><td class="actions">';
        if ((int)$a['id'] !== $me) {
            echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . (int)$a['id'] . '">'
                . '<button class="btn small danger" data-confirm="Remove admin ' . h($a['username']) . '?">Remove</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
    committee_cards($rows);
    echo '<div class="cols"><form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="add"><h2>Add an admin</h2>'
        . '<label>Username <input name="username" required autocomplete="off"></label>'
        . '<label>Email (for reports, optional) <input type="email" name="email" autocomplete="off"></label>'
        . '<label>Password (at least 10 characters) <input type="password" name="password" required autocomplete="new-password"></label>'
        . '<button class="btn primary">Add admin</button></form>'
        . '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="password"><h2>Change your password</h2>'
        . '<label>Current password <input type="password" name="current" required autocomplete="current-password"></label>'
        . '<label>New password <input type="password" name="new" required autocomplete="new-password"></label>'
        . '<label>New password again <input type="password" name="new2" required autocomplete="new-password"></label>'
        . '<button class="btn primary">Change password</button></form></div>'
        . '';
    foot();
}

/** Admins page: who each admin is in People, their photo, and whether the lobby screen shows them when they are in. */
function committee_cards(array $rows): void
{
    $people = db()->query("SELECT id, first_name, last_name FROM members WHERE member_type != 'visitor' AND active = 1
        ORDER BY last_name COLLATE NOCASE, first_name COLLATE NOCASE")->fetchAll();
    $info = [];
    foreach (db()->query('SELECT a.id, a.member_id, a.on_screen, a.photo, m.first_name, m.last_name, m.active
        FROM admins a LEFT JOIN members m ON m.id = a.member_id')->fetchAll() as $r) {
        $info[(int)$r['id']] = $r;
    }
    echo '<h2>Committee members on the lobby screen</h2>'
        . '<p class="muted">When a committee member signs in at the lobby screen, their first name and photo appear in a bar at the top of '
        . 'the start screen, so everyone signing in can see who is in charge. They disappear again when they sign out. '
        . 'Choose each admin\'s own record in People. The photo is optional: without one, the first letter of their name is shown.</p>'
        . '<div class="committee-cards">';
    foreach ($rows as $a) {
        $i = $info[(int)$a['id']] ?? [];
        $mid = (int)($i['member_id'] ?? 0);
        $first = $mid && isset($i['first_name']) ? $i['first_name'] : '';
        $face = !empty($i['photo'])
            ? '<img src="data:' . h((@getimagesizefromstring($i['photo']) ?: ['mime' => 'image/jpeg'])['mime']) . ';base64,' . base64_encode($i['photo']) . '" alt="">'
            : '<span>' . h(mb_strtoupper(mb_substr($first ?: $a['username'], 0, 1))) . '</span>';
        echo '<form method="post" enctype="multipart/form-data" class="card committee-card">' . csrf_field()
            . '<input type="hidden" name="action" value="screen"><input type="hidden" name="id" value="' . (int)$a['id'] . '">'
            . '<input type="hidden" name="photo_data" value="">'
            . '<div class="face" data-face>' . $face . '</div><h3>' . h($a['username']) . '</h3>'
            . '<label>Who they are in People <select name="member_id"><option value="0">Not chosen</option>';
        $found = false;
        foreach ($people as $p) {
            $sel = (int)$p['id'] === $mid;
            $found = $found || $sel;
            echo '<option value="' . (int)$p['id'] . '"' . ($sel ? ' selected' : '') . '>' . h(trim($p['last_name'] . ', ' . $p['first_name'], ', ')) . '</option>';
        }
        if ($mid && !$found && isset($i['first_name'])) {
            echo '<option value="' . $mid . '" selected>' . h($i['first_name'] . ' ' . $i['last_name']) . ' (no longer active)</option>';
        }
        echo '</select></label>'
            . '<label>Photo <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" data-photo></label>';
        if (!empty($i['photo'])) {
            echo '<label class="inline"><input type="checkbox" name="remove_photo" value="1"> Remove the photo</label>';
        }
        echo '<label class="inline"><input type="checkbox" name="on_screen" value="1"' . (($i['on_screen'] ?? 1) ? ' checked' : '') . '> '
            . 'Show on the lobby screen when signed in</label>';
        if (!$mid) {
            echo '<p class="muted small">Not shown until you choose who they are in People.</p>';
        }
        echo '<button class="btn primary small">Save</button></form>';
    }
    echo '</div>';
}

/**
 * A photo sent from the Admins page: [JPEG or other image bytes, or null if none sent; error message or null].
 * The page shrinks photos to 400 × 400 before sending (admin.js); here they are checked, and re-made as a clean
 * square JPEG when PHP has the GD extension.
 */
function uploaded_photo(): array
{
    $bytes = null;
    $data = (string)($_POST['photo_data'] ?? '');
    if ($data !== '') {
        if (!preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $data, $m)) {
            return [null, 'That photo could not be read. Please try a different one.'];
        }
        $bytes = base64_decode($m[2], true);
    } elseif (isset($_FILES['photo']) && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            return [null, 'That photo could not be uploaded (it may be too large). Please try a smaller one.'];
        }
        $bytes = file_get_contents($_FILES['photo']['tmp_name']);
    }
    if ($bytes === null) {
        return [null, null];
    }
    $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] < 32 || $info[1] < 32) {
        return [null, 'Please choose a photo (JPEG, PNG or WebP).'];
    }
    if (function_exists('imagecreatefromstring') && ($src = @imagecreatefromstring($bytes))) {
        $side = min($info[0], $info[1]);
        $size = min(400, $side);
        $dst = imagecreatetruecolor($size, $size);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, intdiv($info[0] - $side, 2), intdiv($info[1] - $side, 2), $size, $size, $side, $side);
        ob_start();
        imagejpeg($dst, null, 85);
        return [(string)ob_get_clean(), null];
    }
    if (strlen($bytes) > 400 * 1024) {
        return [null, 'That photo is too large. Please use a smaller one (under 400 KB).'];
    }
    return [$bytes, null];
}

/** The date this session last ran (today if it has already started today). */
function last_session_date(array $s): string
{
    $now = new DateTimeImmutable('now');
    for ($d = 0; $d < 8; $d++) {
        $day = $now->modify("-$d day");
        if ((int)$day->format('N') === (int)$s['weekday'] && ($d > 0 || $now->format('H:i') >= $s['start_time'])) {
            return $day->format('Y-m-d');
        }
    }
    return $now->format('Y-m-d');
}

// ---------- who's here (in the building now) ----------

function page_here(): void
{
    if (is_post()) {
        $act = $_POST['action'] ?? '';
        $by = $_SESSION['admin_name'] ?? 'admin';
        if ($act === 'signout') {
            db()->prepare("UPDATE signins SET signout_time = ?, signout_by = ? WHERE id = ? AND signout_time = ''")
                ->execute([date('H:i:s'), $by, (int)($_POST['id'] ?? 0)]);
            flash('Signed out.');
        } elseif ($act === 'signout_all') {
            $q = db()->prepare("UPDATE signins SET signout_time = ?, signout_by = ? WHERE signin_date = ? AND signout_time = ''");
            $q->execute([date('H:i:s'), $by, date('Y-m-d')]);
            flash('Signed out ' . $q->rowCount() . ' ' . ($q->rowCount() === 1 ? 'person' : 'people') . '.');
        } else {
            extra_session_action($act);
        }
        redirect('here');
    }
    $rows = db()->query("SELECT s.*, m.phone, m.emergency_name, m.emergency_phone, m.emergency_note, m.member_type
                         FROM signins s LEFT JOIN members m ON m.id = s.member_id
                         WHERE s.signin_date = " . db()->quote(date('Y-m-d')) . " AND s.signout_time = ''"
                         . (setting('demo_mode') === '1' ? '' : ' AND s.demo = 0') . ' ORDER BY s.member_name')->fetchAll();
    head("Who's here");
    $types = [];
    foreach ($rows as $r) {
        $t = type_label($r['person_type'] ?: (string)$r['member_type']);
        $types[$t] = ($types[$t] ?? 0) + 1;
    }
    $parts = [];
    foreach ($types as $t => $n) {
        $parts[] = $n . ' ' . strtolower($t) . ($n === 1 ? '' : 's');
    }
    echo '<p class="here-count"><b>' . count($rows) . '</b> ' . (count($rows) === 1 ? 'person' : 'people')
        . ' signed in and not yet signed out' . ($parts ? ' (' . h(implode(', ', $parts)) . ')' : '') . '. <span class="muted">'
        . 'At ' . date('H:i') . '.</span></p>';
    if (is_second_site()) {
        [$at, $ago, $stale] = sync_contact();
        echo '<p class="' . ($stale ? 'flash error' : 'muted') . '">This is the second copy. Last in touch with the Shed PC: <b>'
            . ($at ? h(date('H:i', $at)) . ' (' . h(ago_text((int)$ago)) . ')' : 'never') . '</b>.'
            . ($stale ? ' People may have signed in or out at the Shed since then.' : '') . '</p>';
    }
    echo '<div class="buttons no-print"><button type="button" class="btn" id="show-all-contacts">Show all emergency contacts</button>'
        . '<button type="button" class="btn" data-print>Print this list</button>'
        . '<a class="btn" href="./?p=here">Refresh</a></div>';
    if (!$rows) {
        echo '<p class="muted">Nobody is signed in at the moment.</p>';
    } else {
        echo '<table class="here"><thead><tr><th>Name</th><th>Type</th><th>Signed in</th><th>Session</th><th class="no-print"></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $type = $r['person_type'] ?: (string)$r['member_type'];
            echo '<tr><td><b>' . h($r['member_name']) . '</b>' . ($r['demo'] ? ' <span class="tag">demo</span>' : '') . '</td>'
                . '<td><span class="type type-' . h($type) . '">' . h(type_label($type)) . '</span></td>'
                . '<td>' . h(substr($r['signin_time'], 0, 5)) . '</td><td>' . h($r['session_name']) . '</td>'
                . '<td class="actions no-print"><button type="button" class="btn small" data-reveal="ec-' . $id . '" aria-expanded="false">Emergency contact</button> '
                . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="signout"><input type="hidden" name="id" value="' . $id . '">'
                . '<button class="btn small">Sign out</button></form></td></tr>';
            $ec = [];
            if ($r['emergency_name'] !== null && ($r['emergency_name'] !== '' || $r['emergency_phone'] !== '')) {
                $ec[] = 'Emergency contact: <b>' . h($r['emergency_name'] ?: '(no name)') . '</b>'
                    . ($r['emergency_phone'] !== '' ? ', <a href="tel:' . h(preg_replace('/[^0-9+]/', '', $r['emergency_phone'])) . '"><b>' . h($r['emergency_phone']) . '</b></a>' : ', no phone number');
            } else {
                $ec[] = '<span class="error-text">No emergency contact recorded.</span>';
            }
            if (!empty($r['emergency_note'])) {
                $ec[] = 'Note: ' . h($r['emergency_note']);
            }
            if (!empty($r['phone'])) {
                $ec[] = 'Their own phone: ' . h($r['phone']);
            }
            echo '<tr class="ec" id="ec-' . $id . '" hidden><td colspan="5">' . implode('<br>', $ec) . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<form method="post" class="no-print" style="margin-top:14px">' . csrf_field() . '<input type="hidden" name="action" value="signout_all">'
            . '<button class="btn danger" data-confirm="Sign out everyone who is still signed in today?">Sign everyone out</button> '
            . '<span class="muted">For the end of the day, if people forgot to sign out.</span></form>';
    }

    // Signed out today
    $out = db()->prepare("SELECT * FROM signins WHERE signin_date = ? AND signout_time <> ''"
                         . (setting('demo_mode') === '1' ? '' : ' AND demo = 0') . ' ORDER BY signout_time DESC');
    $out->execute([date('Y-m-d')]);
    $out = $out->fetchAll();
    if ($out) {
        echo '<h2>Signed out today</h2><table><thead><tr><th>Name</th><th>In</th><th>Out</th><th>Signed out by</th></tr></thead><tbody>';
        foreach ($out as $r) {
            echo '<tr><td>' . h($r['member_name']) . ($r['demo'] ? ' <span class="tag">demo</span>' : '') . '</td><td>' . h(substr($r['signin_time'], 0, 5)) . '</td><td>'
                . h(substr($r['signout_time'], 0, 5)) . '</td><td>' . h($r['signout_by'] === 'self' ? 'themselves' : $r['signout_by']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '<div class="no-print">';
    extra_session_card();
    echo '</div>';
    foot();
}

/** Start or end an extra (unscheduled) session. */
function extra_session_action(string $act): void
{
    $by = $_SESSION['admin_name'] ?? 'admin';
    if ($act === 'extra_start') {
        if (running_extra_session()) {
            flash('An extra session is already running.', 'error');
            return;
        }
        $name = mb_substr(trim($_POST['name'] ?? ''), 0, 60) ?: 'Extra session';
        insert_row('extra_sessions', ['name' => $name, 'started_at' => date('Y-m-d H:i:s'), 'started_by' => $by]);
        flash('"' . $name . '" has started. People can sign in on the screen until you end it.');
    } elseif ($act === 'extra_end') {
        $x = running_extra_session();
        if ($x) {
            db()->prepare("UPDATE extra_sessions SET ended_at = ?, ended_by = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), $by, $x['id']]);
            flash('"' . $x['name'] . '" has ended. People still signed in stay on the Who\'s here list until they sign out.');
        }
    }
}

function extra_session_card(): void
{
    $x = running_extra_session();
    $cur = current_session();
    echo '<div class="card narrow"><h2>Extra session</h2>';
    if ($x) {
        echo '<p><b>' . h($x['name']) . '</b> has been running since ' . h(date('H:i \o\n l j F', strtotime($x['started_at'])))
            . ' (started by ' . h($x['started_by']) . ').</p><form method="post">' . csrf_field()
            . '<input type="hidden" name="action" value="extra_end"><button class="btn primary">End this session</button></form>';
    } else {
        echo '<p class="muted">For when the Shed is open outside the normal session times. Sign-ins are recorded against this session until you end it.'
            . ($cur ? ' (A scheduled session, ' . h($cur['name']) . ', is on now, so sign-ins go to that until it closes.)' : '')
            . (setting('any_time', '1') === '1' ? ' Without one, people can still sign in; they are recorded as "' . OUTSIDE_SESSION . '".' : '')
            . '</p><form method="post" class="row">' . csrf_field() . '<input type="hidden" name="action" value="extra_start">'
            . '<label>Name <input name="name" value="Extra session" maxlength="60"></label><button class="btn primary">Start an extra session</button></form>';
    }
    echo '</div>';
}
