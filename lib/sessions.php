<?php
// Session windows: when sign-in is open, and what food is on offer.
declare(strict_types=1);

/** The session whose window is open right now, or null. */
function current_session(?DateTimeImmutable $now = null): ?array
{
    $now = $now ?? new DateTimeImmutable('now');
    $q = db()->prepare('SELECT * FROM sessions WHERE active = 1 AND weekday = ? AND start_time <= ? AND end_time > ?
                        ORDER BY start_time LIMIT 1');
    $hm = $now->format('H:i');
    $q->execute([(int)$now->format('N'), $hm, $hm]);
    return $q->fetch() ?: null;
}

/** The next session to open after now: ['session' => row, 'starts' => DateTimeImmutable] or null. */
function next_session(?DateTimeImmutable $now = null): ?array
{
    $now = $now ?? new DateTimeImmutable('now');
    $sessions = db()->query('SELECT * FROM sessions WHERE active = 1')->fetchAll();
    $best = null;
    foreach ($sessions as $s) {
        for ($d = 0; $d <= 7; $d++) {
            $day = $now->modify("+$d day");
            if ((int)$day->format('N') !== (int)$s['weekday']) {
                continue;
            }
            [$hh, $mm] = array_map('intval', explode(':', $s['start_time']));
            $start = $day->setTime($hh, $mm);
            if ($start <= $now) {
                continue;
            }
            if (!$best || $start < $best['starts']) {
                $best = ['session' => $s, 'starts' => $start];
            }
            break;
        }
    }
    return $best;
}

function food_options(int $sessionId, bool $activeOnly = true): array
{
    $q = db()->prepare('SELECT * FROM food_options WHERE session_id = ?' . ($activeOnly ? ' AND active = 1' : '')
                       . ' ORDER BY sort_order, id');
    $q->execute([$sessionId]);
    return $q->fetchAll();
}

function session_by_id(int $id): ?array
{
    $q = db()->prepare('SELECT * FROM sessions WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch() ?: null;
}

/** The extra (unscheduled) session an admin has started and not yet ended, or null. */
function running_extra_session(): ?array
{
    return db()->query("SELECT * FROM extra_sessions WHERE ended_at = '' ORDER BY id DESC LIMIT 1")->fetch() ?: null;
}

const OUTSIDE_SESSION = 'Outside session times';

/**
 * What the kiosk should do now. 'session' is what sign-ins are recorded against, or null when sign-in is closed:
 * a scheduled session (in its time window), else an extra session started by an admin, else (if the "any time"
 * setting is on) a plain "Outside session times" entry. 'key' tells them apart, so a sign-in started under one
 * isn't finished under another. Demo mode keeps sign-in open all the time, using the chosen session's settings.
 */
function kiosk_state(): array
{
    $demo = setting('demo_mode') === '1';
    $session = null;
    $kind = '';
    if ($demo) {
        $id = (int)setting('demo_session_id');
        $session = $id ? session_by_id($id) : null;
        if (!$session) {
            $session = db()->query('SELECT * FROM sessions ORDER BY food_enabled DESC, id LIMIT 1')->fetch() ?: null;
        }
        if (!$session) {
            $session = ['id' => 0, 'name' => 'Demo session', 'food_enabled' => 0, 'start_time' => '00:00', 'end_time' => '23:59'];
        }
        $kind = 'demo';
    } elseif ($session = current_session()) {
        $kind = 'scheduled';
    } elseif ($x = running_extra_session()) {
        $session = ['id' => 0, 'extra_id' => (int)$x['id'], 'name' => $x['name'], 'food_enabled' => 0,
                    'start_time' => substr($x['started_at'], 11, 5), 'end_time' => ''];
        $kind = 'extra';
    } elseif (setting('any_time', '1') === '1') {
        $session = ['id' => 0, 'name' => OUTSIDE_SESSION, 'food_enabled' => 0, 'start_time' => '', 'end_time' => ''];
        $kind = 'outside';
    }
    $key = $session ? $kind . ':' . ($session['extra_id'] ?? $session['id']) : '';
    return ['demo' => $demo, 'session' => $session, 'kind' => $kind, 'key' => $key];
}

/** Today's sign-ins of people still in the building (not signed out). */
function open_signins(?int $memberId = null, ?bool $demo = null): array
{
    $sql = "SELECT * FROM signins WHERE signin_date = ? AND signout_time = ''";
    $args = [date('Y-m-d')];
    if ($memberId !== null) {
        $sql .= ' AND member_id = ?';
        $args[] = $memberId;
    }
    if ($demo !== null) {
        $sql .= ' AND demo = ?';
        $args[] = $demo ? 1 : 0;
    }
    $q = db()->prepare($sql . ' ORDER BY signin_time');
    $q->execute($args);
    return $q->fetchAll();
}

function session_label(array $s): string
{
    return $s['name'] . ' (' . weekday_name((int)$s['weekday']) . ' ' . $s['start_time'] . '–' . $s['end_time'] . ')';
}

/**
 * Committee members in the building: admins linked to a person in People who is signed in now (and not signed out),
 * for the bar on the lobby screen. First names and photo addresses only.
 */
function committee_in(bool $demo): array
{
    $q = db()->prepare("SELECT a.id, a.photo_at, a.photo IS NOT NULL AS has_photo, m.id AS member_id, m.first_name
        FROM admins a JOIN members m ON m.id = a.member_id
        WHERE a.on_screen = 1 AND EXISTS (SELECT 1 FROM signins s WHERE s.member_id = m.id AND s.signin_date = ?
            AND s.signout_time = ''" . ($demo ? '' : ' AND s.demo = 0') . ")
        ORDER BY m.first_name COLLATE NOCASE, m.last_name COLLATE NOCASE, has_photo DESC, a.id");
    $q->execute([date('Y-m-d')]);
    $out = [];
    foreach ($q->fetchAll() as $r) {
        if (isset($out[$r['member_id']])) {
            continue; // two admin accounts for the same person: show them once
        }
        $out[$r['member_id']] = [
            'first_name' => $r['first_name'],
            'photo' => $r['has_photo'] ? 'api.php?action=photo&id=' . (int)$r['id'] . '&v=' . rawurlencode($r['photo_at']) : '',
        ];
    }
    return array_values($out);
}
