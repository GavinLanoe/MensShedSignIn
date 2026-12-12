<?php
// Footfall reports, the after-session report, scheduled weekly/monthly reports, and the timed sender.
declare(strict_types=1);

// ---------- figures ----------

function period_key(string $date, string $group): string
{
    $t = strtotime($date);
    return match ($group) {
        'day' => date('Y-m-d', $t),
        'month' => date('Y-m', $t),
        default => date('Y-m-d', strtotime('monday this week', $t)),
    };
}

function period_label(string $key, string $group): string
{
    return match ($group) {
        'day' => date('D j M Y', strtotime($key)),
        'month' => date('F Y', strtotime($key . '-01')),
        default => 'Week of ' . date('j M Y', strtotime($key)),
    };
}

/** All the numbers for one date range. $sessionId 0 = all sessions. */
function report_data(string $from, string $to, string $group = 'week', int $sessionId = 0): array
{
    $sql = 'SELECT * FROM signins WHERE demo = 0 AND signin_date BETWEEN ? AND ?';
    $args = [$from, $to];
    if ($sessionId) {
        $sql .= ' AND session_id = ?';
        $args[] = $sessionId;
    }
    $q = db()->prepare($sql . ' ORDER BY signin_date, signin_time');
    $q->execute($args);
    // Someone who signs out and comes back the same day counts once for that session.
    $rows = $seen = [];
    foreach ($q->fetchAll() as $r) {
        $k = ($r['member_id'] ? 'm' . $r['member_id'] : 'n' . $r['member_name']) . '|' . $r['signin_date'] . '|' . ($r['session_id'] ?? $r['session_name']);
        if (!isset($seen[$k])) {
            $seen[$k] = true;
            $rows[] = $r;
        }
    }

    // Empty buckets first so quiet weeks show as 0.
    $periods = [];
    for ($t = strtotime($from); $t <= strtotime($to); $t = strtotime('+1 day', $t)) {
        $k = period_key(date('Y-m-d', $t), $group);
        $periods[$k] ??= ['key' => $k, 'label' => period_label($k, $group), 'visits' => 0, 'people' => [], 'sessions' => []];
    }
    $people = $sessions = $bySession = $food = $perPerson = $types = [];
    // "No food" only counts at sessions where food was on offer (someone chose food that day, or the session offers it now).
    $foodNow = array_flip(array_map('intval', db()->query('SELECT id FROM sessions WHERE food_enabled = 1')->fetchAll(PDO::FETCH_COLUMN)));
    $foodDays = [];
    foreach ($rows as $r) {
        if ($r['food_choice'] !== '') {
            $foodDays[$r['signin_date'] . '|' . ($r['session_id'] ?? $r['session_name'])] = true;
        }
    }
    foreach ($rows as $r) {
        $who = $r['member_id'] ? 'm' . $r['member_id'] : 'n' . $r['member_name'];
        $held = $r['signin_date'] . '|' . ($r['session_id'] ?? $r['session_name']);
        $k = period_key($r['signin_date'], $group);
        $periods[$k]['visits']++;
        $periods[$k]['people'][$who] = true;
        $periods[$k]['sessions'][$held] = true;
        $people[$who] = true;
        $types[type_label($r['person_type'] ?: 'unknown')][$who] = true;
        $sessions[$held] = true;
        $bs = &$bySession[$r['session_name']];
        $bs ??= ['visits' => 0, 'held' => []];
        $bs['visits']++;
        $bs['held'][$r['signin_date']] = true;
        unset($bs);
        if ($r['food_choice'] !== '') {
            $food[$r['food_choice']] = ($food[$r['food_choice']] ?? 0) + 1;
        } elseif (isset($foodDays[$held]) || isset($foodNow[(int)$r['session_id']])) {
            $food['No food'] = ($food['No food'] ?? 0) + 1;
        }
        $perPerson[$who] ??= ['name' => $r['member_name'], 'visits' => 0];
        $perPerson[$who]['visits']++;
    }
    foreach ($periods as &$p) {
        $p['people'] = count($p['people']);
        $p['sessions'] = count($p['sessions']);
    }
    unset($p);
    uasort($perPerson, fn($a, $b) => $b['visits'] <=> $a['visits'] ?: strcmp($a['name'], $b['name']));
    arsort($food);

    // First-ever visits that fall inside this range.
    $firstQ = db()->prepare('SELECT member_id, member_name, MIN(signin_date) AS first FROM signins WHERE demo = 0 AND member_id IS NOT NULL
                             GROUP BY member_id HAVING first BETWEEN ? AND ?');
    $firstQ->execute([$from, $to]);
    $newcomers = $firstQ->fetchAll();
    if ($sessionId) { // only count newcomers who came to this session
        $newcomers = array_values(array_filter($newcomers, fn($n) => isset($people['m' . $n['member_id']])));
    }

    return [
        'from' => $from, 'to' => $to, 'group' => $group,
        'visits' => count($rows),
        'people' => count($people),
        'sessions_held' => count($sessions),
        'average' => count($sessions) ? round(count($rows) / count($sessions), 1) : 0,
        'newcomers' => $newcomers,
        'periods' => array_values($periods),
        'by_session' => $bySession,
        'food' => $food,
        'types' => array_map('count', $types),
        'per_person' => array_values($perPerson),
        'rows' => $rows,
    ];
}

/** " (8 members, 2 visitors)" from a type => count list. */
function types_text(array $types): string
{
    if (!$types || (count($types) === 1 && isset($types['Unknown']))) {
        return '';
    }
    $order = ['Member' => 1, 'Volunteer' => 2, 'Visitor' => 3];
    uksort($types, fn($a, $b) => ($order[$a] ?? 9) <=> ($order[$b] ?? 9));
    $parts = [];
    foreach ($types as $t => $n) {
        $parts[] = $n . ' ' . ($t === 'Unknown' ? 'not recorded' : strtolower($t) . ($n === 1 ? '' : 's'));
    }
    return ' (' . implode(', ', $parts) . ')';
}

// ---------- email texts ----------

function nice_range(string $from, string $to): string
{
    return $from === $to ? date('l j F Y', strtotime($from))
        : date('j F Y', strtotime($from)) . ' to ' . date('j F Y', strtotime($to));
}

/** The summary sent after a session closes. */
function session_report_text(array $s, string $date): array
{
    $d = report_data($date, $date, 'day', (int)$s['id']);
    $site = setting('site_name');
    $subject = "$site: {$s['name']}, " . date('D j M', strtotime($date)) . " – {$d['visits']} signed in";
    $L = [
        "$site: session report",
        '',
        $s['name'] . ', ' . date('l j F Y', strtotime($date)) . ' (' . $s['start_time'] . '–' . $s['end_time'] . ')',
        '',
        'People signed in: ' . $d['visits'] . types_text($d['types']),
        'First visit ever: ' . count($d['newcomers']) . ($d['newcomers'] ? ' (' . implode(', ', array_column($d['newcomers'], 'member_name')) . ')' : ''),
    ];
    // Compare with the previous four times this session ran.
    $prev = db()->prepare('SELECT signin_date, COUNT(DISTINCT COALESCE(member_id, member_name)) AS n FROM signins WHERE demo = 0 AND session_id = ? AND signin_date < ?
                           GROUP BY signin_date ORDER BY signin_date DESC LIMIT 4');
    $prev->execute([$s['id'], $date]);
    $prev = $prev->fetchAll();
    if ($prev) {
        $avg = round(array_sum(array_column($prev, 'n')) / count($prev), 1);
        $L[] = 'Average of the last ' . count($prev) . ' sessions: ' . $avg;
    }
    if ($d['food']) {
        $L[] = '';
        $L[] = 'Food:';
        foreach ($d['food'] as $name => $n) {
            $L[] = "  $name: $n";
        }
    }
    $L[] = '';
    $L[] = 'Who came:';
    foreach ($d['rows'] as $r) {
        $L[] = '  ' . substr($r['signin_time'], 0, 5) . '  ' . $r['member_name'] . ($r['person_type'] === 'visitor' ? ' (visitor)' : '')
            . ($r['food_choice'] !== '' ? '  (' . $r['food_choice'] . ')' : '');
    }
    if (!$d['rows']) {
        $L[] = '  Nobody signed in.';
    }
    return [$subject, implode("\n", $L)];
}

/** The text of a weekly or monthly report for a date range. */
function period_report_text(array $rep, string $from, string $to): array
{
    $site = setting('site_name');
    $group = $rep['frequency'] === 'monthly' ? 'week' : 'day';
    $d = report_data($from, $to, $group);
    // Same-length period just before, for comparison.
    $days = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
    $pFrom = $rep['frequency'] === 'monthly' ? date('Y-m-01', strtotime($from . ' -1 month')) : date('Y-m-d', strtotime("$from -$days days"));
    $pTo = date('Y-m-d', strtotime($from . ' -1 day'));
    $p = report_data($pFrom, $pTo, $group);
    $change = fn($now, $before) => $before ? sprintf(' (%+d%% on the period before: %s)', round(($now - $before) / $before * 100), $before) : '';

    $subject = "$site: {$rep['name']}, " . nice_range($from, $to);
    $L = [
        "$site: {$rep['name']}",
        nice_range($from, $to),
        '',
        'Visits (sign-ins): ' . $d['visits'] . $change($d['visits'], $p['visits']),
        'Different people: ' . $d['people'] . $change($d['people'], $p['people']) . types_text($d['types']),
        'Sessions held: ' . $d['sessions_held'],
        'Average per session: ' . $d['average'],
        'First visits: ' . count($d['newcomers']),
        '',
        'By session:',
    ];
    foreach ($d['by_session'] as $name => $b) {
        $L[] = "  $name: {$b['visits']} visits over " . count($b['held']) . ' session' . (count($b['held']) === 1 ? '' : 's');
    }
    if (!$d['by_session']) {
        $L[] = '  No sign-ins.';
    }
    $L[] = '';
    $L[] = $group === 'day' ? 'By day:' : 'By week:';
    foreach ($d['periods'] as $per) {
        // Skip empty part-weeks at the edges of the month (e.g. a week that only has 1 November, a Sunday, in it).
        $partWeek = $group === 'week' && ($per['key'] < $from || date('Y-m-d', strtotime($per['key'] . ' +6 days')) > $to);
        if ($per['visits'] || ($group === 'week' && !$partWeek)) {
            $L[] = '  ' . $per['label'] . ': ' . $per['visits'] . ' visits, ' . $per['people'] . ' people';
        }
    }
    if ($d['food']) {
        $L[] = '';
        $L[] = 'Food:';
        foreach ($d['food'] as $name => $n) {
            $L[] = "  $name: $n";
        }
    }
    if ($rep['include_names']) {
        $L[] = '';
        $L[] = 'Who came (number of visits):';
        foreach ($d['per_person'] as $pp) {
            $L[] = '  ' . $pp['name'] . ': ' . $pp['visits'];
        }
        if ($d['newcomers']) {
            $L[] = '';
            $L[] = 'First visits: ' . implode(', ', array_column($d['newcomers'], 'member_name'));
        }
    }
    return [$subject, implode("\n", $L)];
}

/** The date range a scheduled report covers when sent on $today: the last full week or month. */
function scheduled_range(array $rep, DateTimeImmutable $today): array
{
    if ($rep['frequency'] === 'monthly') {
        $first = $today->modify('first day of last month');
        return [$first->format('Y-m-d'), $first->modify('last day of this month')->format('Y-m-d'), $first->format('Y-m')];
    }
    $mon = $today->modify('monday this week')->modify('-7 days');
    return [$mon->format('Y-m-d'), $mon->modify('+6 days')->format('Y-m-d'), $mon->format('Y-m-d')];
}

// ---------- recipients and sending ----------

function report_recipients(string $adminIds, string $extra): array
{
    $emails = [];
    $ids = array_filter(array_map('intval', explode(',', $adminIds)));
    if ($ids) {
        $q = db()->query('SELECT email FROM admins WHERE id IN (' . implode(',', $ids) . ')');
        foreach ($q as $a) {
            $emails[] = $a['email'];
        }
    }
    foreach (preg_split('/[\s,;]+/', $extra) as $e) {
        $emails[] = $e;
    }
    $out = [];
    foreach ($emails as $e) {
        $e = trim($e);
        if (valid_email($e)) {
            $out[strtolower($e)] = $e;
        }
    }
    return array_values($out);
}

function send_report(array $recipients, string $subject, string $body): string
{
    if (!$recipients) {
        return 'not sent: no recipients with email addresses';
    }
    if (setting('mail_mode') === 'off') {
        return 'not sent: email is switched off in Settings';
    }
    $fails = [];
    foreach ($recipients as $to) {
        $r = send_mail($to, $subject, $body);
        if ($r !== 'sent') {
            $fails[] = "$to ($r)";
        }
    }
    return $fails ? 'some failed: ' . implode('; ', $fails) : 'sent';
}

/** Claim a report for a period (so it is only ever sent once), send it, and record the result. */
function send_logged(string $kind, int $refId, string $periodKey, array $recipients, string $subject, string $body): ?string
{
    $claim = db()->prepare('INSERT OR IGNORE INTO report_log (kind, ref_id, period_key, sent_at, recipients, status) VALUES (?, ?, ?, ?, ?, ?)');
    $claim->execute([$kind, $refId, $periodKey, date('Y-m-d H:i:s'), implode(', ', $recipients), 'sending']);
    if ($claim->rowCount() === 0) {
        return null; // already done
    }
    $status = send_report($recipients, $subject, $body);
    db()->prepare('UPDATE report_log SET status = ?, sent_at = ? WHERE kind = ? AND ref_id = ? AND period_key = ?')
        ->execute([$status, date('Y-m-d H:i:s'), $kind, $refId, $periodKey]);
    return $status;
}

/**
 * Send whatever is due. Safe to run as often as you like.
 * - After-session reports: once the session's closing time has passed (looks back one day, in case the timer was off).
 * - Scheduled reports: on their day, from their time, covering the last full week or month.
 */
function run_due_reports(?DateTimeImmutable $now = null): array
{
    if (is_copy()) {
        return []; // the Shed PC sends the reports
    }
    $now = $now ?? new DateTimeImmutable('now');
    $done = [];
    foreach (db()->query('SELECT * FROM sessions WHERE active = 1 AND report_enabled = 1')->fetchAll() as $s) {
        foreach ([0, 1] as $back) {
            $day = $now->modify("-$back day");
            if ((int)$day->format('N') !== (int)$s['weekday']) {
                continue;
            }
            [$hh, $mm] = array_map('intval', explode(':', $s['end_time']));
            if ($day->setTime($hh, $mm) > $now) {
                continue;
            }
            $date = $day->format('Y-m-d');
            [$subject, $body] = session_report_text($s, $date);
            $r = send_logged('session', (int)$s['id'], $date, report_recipients($s['report_admin_ids'], $s['report_extra_emails']), $subject, $body);
            if ($r !== null) {
                $done[] = "{$s['name']} $date: $r";
            }
        }
    }
    foreach (db()->query('SELECT * FROM scheduled_reports WHERE active = 1')->fetchAll() as $rep) {
        $due = $rep['frequency'] === 'monthly'
            ? (int)$now->format('j') >= (int)$rep['send_day'] && (int)$now->format('j') <= (int)$rep['send_day'] + 2
            : (int)$now->format('N') === (int)$rep['send_day'];
        if (!$due || $now->format('H:i') < $rep['send_time']) {
            continue;
        }
        [$from, $to, $key] = scheduled_range($rep, $now);
        [$subject, $body] = period_report_text($rep, $from, $to);
        $r = send_logged('scheduled', (int)$rep['id'], $key, report_recipients($rep['report_admin_ids'], $rep['report_extra_emails']), $subject, $body);
        if ($r !== null) {
            $done[] = "{$rep['name']} $key: $r";
        }
    }
    set_setting('last_cron', (string)time());
    return $done;
}

/** Called by the kiosk's regular check, so reports still go out if the server has no timed job. At most every 5 minutes. */
function maybe_run_due_reports(): void
{
    if (time() - (int)setting('last_cron') < 300) {
        return;
    }
    set_setting('last_cron', (string)time());
    try {
        run_due_reports();
    } catch (Throwable $e) {
        error_log('Reports: ' . $e->getMessage());
    }
}

function cron_key(): string
{
    if (setting('cron_key') === '') {
        set_setting('cron_key', bin2hex(random_bytes(16)));
    }
    return setting('cron_key');
}

// ---------- admin pages ----------

function page_reports(): void
{
    $group = in_array($_GET['group'] ?? '', ['day', 'week', 'month'], true) ? $_GET['group'] : 'week';
    $from = valid_date($_GET['from'] ?? '') ?: date('Y-m-01', strtotime('-2 months'));
    $to = valid_date($_GET['to'] ?? '') ?: date('Y-m-d');
    if ($to < $from) {
        [$from, $to] = [$to, $from];
    }
    if ((strtotime($to) - strtotime($from)) / 86400 > 3 * 366) {
        $from = date('Y-m-d', strtotime("$to -3 years"));
        flash('Reports cover at most three years at a time.', 'error');
    }
    $sid = (int)($_GET['session'] ?? 0);
    $d = report_data($from, $to, $group, $sid);
    $unit = ['day' => 'Day', 'week' => 'Week', 'month' => 'Month'][$group];

    if (($_GET['csv'] ?? '') === '1') {
        $food = array_keys($d['food']);
        csv_out("footfall $from to $to by $group.csv", array_merge([$unit, 'Visits', 'Different people', 'Sessions held']),
            array_map(fn($p) => [$p['label'], $p['visits'], $p['people'], $p['sessions']], $d['periods']));
    }

    $sessions = db()->query('SELECT * FROM sessions ORDER BY weekday, start_time')->fetchAll();
    head('Footfall reports');
    echo '<p><a href="./?p=schedules">Scheduled and after-session email reports →</a></p>';
    echo '<form method="get" class="toolbar"><input type="hidden" name="p" value="reports">'
        . '<label>From <input type="date" name="from" value="' . h($from) . '"></label>'
        . '<label>To <input type="date" name="to" value="' . h($to) . '"></label>'
        . '<label>Group by <select name="group">';
    foreach (['week' => 'Week', 'month' => 'Month', 'day' => 'Day'] as $k => $v) {
        echo '<option value="' . $k . '"' . ($group === $k ? ' selected' : '') . '>' . $v . '</option>';
    }
    echo '</select></label><label>Session <select name="session"><option value="0">All sessions</option>';
    foreach ($sessions as $s) {
        echo '<option value="' . (int)$s['id'] . '"' . ($sid === (int)$s['id'] ? ' selected' : '') . '>' . h($s['name']) . '</option>';
    }
    echo '</select></label><button class="btn primary">Show</button></form>';

    // Quick ranges
    $quick = [
        'This month' => [date('Y-m-01'), date('Y-m-d'), 'week'],
        'Last month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month')), 'week'],
        'Last 12 weeks' => [date('Y-m-d', strtotime('monday this week -11 weeks')), date('Y-m-d'), 'week'],
        'This year' => [date('Y-01-01'), date('Y-m-d'), 'month'],
        'Last 12 months' => [date('Y-m-01', strtotime('-11 months')), date('Y-m-d'), 'month'],
    ];
    echo '<p class="quick">';
    foreach ($quick as $label => [$f, $t, $g]) {
        echo '<a class="btn small" href="./?' . h(http_build_query(['p' => 'reports', 'from' => $f, 'to' => $t, 'group' => $g, 'session' => $sid])) . '">' . h($label) . '</a> ';
    }
    echo '</p>';

    echo '<p class="muted">' . h(nice_range($from, $to)) . ($sid ? ', ' . h(session_by_id($sid)['name'] ?? '') : ', all sessions') . '. Demo sign-ins are not counted.</p>';
    echo '<div class="tiles">'
        . '<div class="tile"><b>' . $d['visits'] . '</b><span>visits (sign-ins)</span></div>'
        . '<div class="tile"><b>' . $d['people'] . '</b><span>different people' . h(types_text($d['types'])) . '</span></div>'
        . '<div class="tile"><b>' . $d['sessions_held'] . '</b><span>sessions held</span></div>'
        . '<div class="tile"><b>' . $d['average'] . '</b><span>average per session</span></div>'
        . '<div class="tile"><b>' . count($d['newcomers']) . '</b><span>first visits</span></div></div>';

    // Bar chart: visits per period (one series, so the heading names it; hover shows the figures).
    $max = max(1, ...array_column($d['periods'], 'visits'));
    echo '<section class="card viz-root"><h2>Visits per ' . strtolower($unit) . '</h2>'
        . '<div class="chart" role="img" aria-label="Bar chart of visits per ' . strtolower($unit) . '; the same figures are in the table below.">'
        . '<div class="chart-scale"><span>' . $max . '</span><span>' . (int)round($max / 2) . '</span><span>0</span></div><div class="bars">';
    foreach ($d['periods'] as $p) {
        $hgt = $p['visits'] ? max(1.5, $p['visits'] / $max * 100) : 0;
        $tip = $p['label'] . ': ' . $p['visits'] . ' visits, ' . $p['people'] . ' people';
        echo '<div class="bar-slot" tabindex="0" data-tip="' . h($tip) . '"><div class="vbar" style="height:' . round($hgt, 2) . '%"></div>'
            . '<span class="bar-label">' . h(short_label($p['key'], $group)) . '</span></div>';
    }
    echo '</div></div></section>';

    echo '<div class="cols"><section><h2>By ' . strtolower($unit) . '</h2><table><thead><tr><th>' . $unit . '</th><th class="num">Visits</th><th class="num">People</th><th class="num">Sessions</th></tr></thead><tbody>';
    foreach (array_reverse($d['periods']) as $p) {
        echo '<tr><td>' . h($p['label']) . '</td><td class="num">' . $p['visits'] . '</td><td class="num">' . $p['people'] . '</td><td class="num">' . $p['sessions'] . '</td></tr>';
    }
    echo '</tbody></table><p><a class="btn small" href="./?' . h(http_build_query(['p' => 'reports', 'from' => $from, 'to' => $to, 'group' => $group, 'session' => $sid, 'csv' => 1])) . '">Download CSV</a></p></section>';

    echo '<section><h2>By session</h2><table><thead><tr><th>Session</th><th class="num">Held</th><th class="num">Visits</th><th class="num">Average</th></tr></thead><tbody>';
    foreach ($d['by_session'] as $name => $b) {
        $held = count($b['held']);
        echo '<tr><td>' . h($name) . '</td><td class="num">' . $held . '</td><td class="num">' . $b['visits'] . '</td><td class="num">' . round($b['visits'] / max(1, $held), 1) . '</td></tr>';
    }
    if (!$d['by_session']) {
        echo '<tr><td colspan="4" class="muted">No sign-ins in this period.</td></tr>';
    }
    echo '</tbody></table>';
    if ($d['food']) {
        echo '<h2>Food</h2><table><thead><tr><th>Choice</th><th class="num">Number</th></tr></thead><tbody>';
        foreach ($d['food'] as $name => $n) {
            echo '<tr><td>' . h($name) . '</td><td class="num">' . $n . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '<h2>Most regular</h2><table><thead><tr><th>Name</th><th class="num">Visits</th></tr></thead><tbody>';
    foreach (array_slice($d['per_person'], 0, 15) as $pp) {
        echo '<tr><td>' . h($pp['name']) . '</td><td class="num">' . $pp['visits'] . '</td></tr>';
    }
    echo '</tbody></table></section></div>';
    foot();
}

function short_label(string $key, string $group): string
{
    return match ($group) {
        'day' => date('j/n', strtotime($key)),
        'month' => date('M y', strtotime($key . '-01')),
        default => date('j M', strtotime($key)),
    };
}

function admin_checkboxes(string $field, string $selected): string
{
    $sel = array_map('intval', explode(',', $selected));
    $o = '<fieldset><legend>Send to these admins</legend>';
    $admins = db()->query('SELECT id, username, email FROM admins ORDER BY username')->fetchAll();
    foreach ($admins as $a) {
        $o .= '<label class="inline"><input type="checkbox" name="' . h($field) . '[]" value="' . (int)$a['id'] . '"' . (in_array((int)$a['id'], $sel, true) ? ' checked' : '') . '> '
            . h($a['username']) . ' ' . ($a['email'] !== '' ? '<span class="muted">(' . h($a['email']) . ')</span>' : '<span class="tag">no email address: add one on the Admins page</span>') . '</label>';
    }
    return $o . '</fieldset>';
}

function posted_admin_ids(string $field): string
{
    return implode(',', array_unique(array_filter(array_map('intval', (array)($_POST[$field] ?? [])))));
}

function clean_extra_emails(string $s): string
{
    return implode(', ', array_filter(preg_split('/[\s,;]+/', $s), 'valid_email'));
}

function page_schedules(): void
{
    $preview = null;
    if (is_post()) {
        $act = $_POST['action'] ?? '';
        $id = (int)($_POST['id'] ?? 0);
        if ($act === 'save' || $act === 'add') {
            $f = [
                'name' => mb_substr(trim($_POST['name'] ?? ''), 0, 60) ?: 'Footfall report',
                'frequency' => ($_POST['frequency'] ?? '') === 'monthly' ? 'monthly' : 'weekly',
                'send_day' => (int)($_POST['send_day'] ?? 1),
                'send_time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $_POST['send_time'] ?? '') ? $_POST['send_time'] : '08:00',
                'include_names' => !empty($_POST['include_names']) ? 1 : 0,
                'report_admin_ids' => posted_admin_ids('admins'),
                'report_extra_emails' => clean_extra_emails($_POST['extra'] ?? ''),
                'active' => !empty($_POST['active']) ? 1 : 0,
            ];
            $f['send_day'] = $f['frequency'] === 'monthly' ? max(1, min(28, $f['send_day'])) : max(1, min(7, $f['send_day']));
            if ($act === 'add') {
                db()->prepare('INSERT INTO scheduled_reports (' . implode(',', array_keys($f)) . ') VALUES (' . implode(',', array_fill(0, count($f), '?')) . ')')
                    ->execute(array_values($f));
            } else {
                $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($f)));
                db()->prepare("UPDATE scheduled_reports SET $set WHERE id = ?")->execute([...array_values($f), $id]);
            }
            flash('Report saved.');
            redirect('schedules');
        }
        if ($act === 'delete') {
            db()->prepare('DELETE FROM scheduled_reports WHERE id = ?')->execute([$id]);
            flash('Scheduled report removed.');
            redirect('schedules');
        }
        if ($act === 'preview' || $act === 'send_now') {
            $q = db()->prepare('SELECT * FROM scheduled_reports WHERE id = ?');
            $q->execute([$id]);
            if ($rep = $q->fetch()) {
                [$from, $to] = scheduled_range($rep, new DateTimeImmutable('now'));
                [$subject, $body] = period_report_text($rep, $from, $to);
                if ($act === 'send_now') {
                    $r = send_report(report_recipients($rep['report_admin_ids'], $rep['report_extra_emails']), $subject, $body);
                    flash($rep['name'] . ': ' . $r, $r === 'sent' ? 'ok' : 'error');
                    redirect('schedules');
                }
                $preview = [$subject, $body];
            }
        }
        if ($act === 'run') {
            $done = run_due_reports();
            flash($done ? 'Checked. ' . implode(' | ', $done) : 'Checked: nothing was due.');
            redirect('schedules');
        }
    }

    head('Email reports');
    echo '<p class="muted">Reports are emailed as plain text. They need email to be set up in <a href="./?p=settings">Settings</a>, '
        . 'and each admin who should receive them needs an email address on the <a href="./?p=admins">Admins</a> page.</p>';
    if ($preview) {
        echo '<section class="card"><h2>Preview: ' . h($preview[0]) . '</h2><pre class="preview">' . h($preview[1]) . '</pre></section>';
    }

    // After-session reports
    echo '<h2>After each session</h2><p>A summary (how many came, first visits, food, who came) is emailed once the session has closed. '
        . 'Switch it on and choose who receives it on each session’s page.</p>';
    echo '<table><thead><tr><th>Session</th><th>Report</th><th>Sent to</th><th></th></tr></thead><tbody>';
    foreach (db()->query('SELECT * FROM sessions ORDER BY weekday, start_time')->fetchAll() as $s) {
        $to = report_recipients($s['report_admin_ids'], $s['report_extra_emails']);
        echo '<tr><td>' . h(session_label($s)) . '</td><td>' . ($s['report_enabled'] ? 'On, after ' . h($s['end_time']) : '<span class="muted">Off</span>') . '</td><td>'
            . ($to ? h(implode(', ', $to)) : '<span class="tag">nobody yet</span>') . '</td><td><a class="btn small" href="./?p=session&id=' . (int)$s['id'] . '#report">Change</a></td></tr>';
    }
    echo '</tbody></table>';

    // Scheduled weekly / monthly reports
    echo '<h2>Weekly and monthly reports</h2><p>Each covers the last full week (Monday to Sunday) or the last full calendar month, with a comparison to the period before.</p>';
    $reps = db()->query('SELECT * FROM scheduled_reports ORDER BY frequency DESC, id')->fetchAll();
    foreach ($reps as $rep) {
        echo schedule_form($rep);
    }
    echo '<details class="card"><summary><b>Add another scheduled report</b></summary>'
        . schedule_form(['id' => 0, 'name' => '', 'frequency' => 'weekly', 'send_day' => 1, 'send_time' => '08:00', 'include_names' => 0,
            'report_admin_ids' => '', 'report_extra_emails' => '', 'active' => 1]) . '</details>';

    // Log and timer
    $log = db()->query("SELECT l.*, COALESCE(s.name, r.name, '?') AS what FROM report_log l
                        LEFT JOIN sessions s ON l.kind = 'session' AND s.id = l.ref_id
                        LEFT JOIN scheduled_reports r ON l.kind = 'scheduled' AND r.id = l.ref_id
                        ORDER BY l.sent_at DESC LIMIT 30")->fetchAll();
    echo '<h2>Recently sent</h2>';
    if (!$log) {
        echo '<p class="muted">No reports sent yet.</p>';
    } else {
        echo '<table><thead><tr><th>When</th><th>Report</th><th>Covering</th><th>To</th><th>Result</th></tr></thead><tbody>';
        foreach ($log as $l) {
            echo '<tr><td>' . h(substr($l['sent_at'], 0, 16)) . '</td><td>' . h($l['what']) . '</td><td>' . h($l['period_key']) . '</td><td>'
                . h($l['recipients'] ?: '–') . '</td><td>' . h($l['status']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    $last = (int)setting('last_cron');
    $base = (isset($_SERVER['HTTP_HOST']) ? ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] : '')
        . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php')), '/');
    echo '<section class="card"><h2>How reports are sent</h2>'
        . '<p>The server checks every few minutes for reports that are due. Last check: <b>' . ($last ? h(date('D j M H:i', $last)) : 'never') . '</b>.</p>'
        . '<p class="muted">Best: ask whoever runs the server to set up a timed job (cron) every 10 minutes running <code>php ' . h(APP_ROOT) . '/tools/cron.php</code>, '
        . 'or calling this address: <code>' . h($base . '/cron.php?key=' . cron_key()) . '</code> (keep it private). '
        . 'As a back-up, the sign-in screen also triggers the check while it is switched on.</p>'
        . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="run"><button class="btn">Check and send anything due now</button></form></section>';
    foot();
}

function schedule_form(array $r): string
{
    $id = (int)$r['id'];
    $o = '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '">';
    if ($id) {
        $o .= '<h3>' . h($r['name']) . ($r['active'] ? '' : ' <span class="tag">off</span>') . '</h3>';
    }
    $o .= '<div class="row"><label>Name <input name="name" value="' . h($r['name']) . '" maxlength="60" placeholder="e.g. Weekly footfall"></label>'
        . '<label>How often <select name="frequency" data-freq>'
        . '<option value="weekly"' . ($r['frequency'] === 'weekly' ? ' selected' : '') . '>Weekly (last week)</option>'
        . '<option value="monthly"' . ($r['frequency'] === 'monthly' ? ' selected' : '') . '>Monthly (last month)</option></select></label>'
        . '<label data-weekly>Send on ' . weekday_select('send_day', $r['frequency'] === 'weekly' ? (int)$r['send_day'] : 1) . '</label>'
        . '<label data-monthly>Day of month <input type="number" class="short" min="1" max="28" name="send_day" value="' . (int)$r['send_day'] . '"' . ($r['frequency'] === 'monthly' ? '' : ' disabled') . '></label>'
        . '<label>From <input type="time" name="send_time" value="' . h($r['send_time']) . '"></label></div>'
        . admin_checkboxes('admins', $r['report_admin_ids'])
        . '<label>Other email addresses (comma separated) <input name="extra" value="' . h($r['report_extra_emails']) . '" placeholder="chair@example.org, treasurer@example.org"></label>'
        . '<label class="inline"><input type="checkbox" name="include_names" value="1"' . ($r['include_names'] ? ' checked' : '') . '> Include the names of who came</label>'
        . '<label class="inline"><input type="checkbox" name="active" value="1"' . ($r['active'] ? ' checked' : '') . '> Switched on</label>'
        . '<p class="buttons"><button class="btn primary" name="action" value="' . ($id ? 'save' : 'add') . '">' . ($id ? 'Save' : 'Add report') . '</button> ';
    if ($id) {
        $o .= '<button class="btn" name="action" value="preview" formnovalidate>Preview</button> '
            . '<button class="btn" name="action" value="send_now" data-confirm="Send this report for the last period now?">Send now</button> '
            . '<button class="btn danger" name="action" value="delete" data-confirm="Remove this scheduled report?">Remove</button>';
    }
    return $o . '</p></form>';
}
