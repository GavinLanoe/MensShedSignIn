<?php
// The kiosk's API. Actions: status, lookup, register (new visitor), complete, signout, cancel. All answers are JSON.
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/reports.php';

start_app_session('shed_kiosk');

$in = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
$action = $_GET['action'] ?? ($in['action'] ?? 'status');

try {
    switch ($action) {
        case 'status':
            // Back-up timer: the screen checks in every 30 seconds, so use that to send any reports that are due.
            register_shutdown_function(function () {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                maybe_run_due_reports();
            });
            json_out(status_payload());

        case 'lookup':
            require_post();
            $state = kiosk_state();
            if (!$state['session']) {
                json_out(['ok' => false, 'error' => 'closed', 'message' => 'Sign-in is closed at the moment.']);
            }
            [$first, $tail] = kiosk_input($in);
            $kind = ($in['kind'] ?? '') === 'visitor' ? 'visitor' : 'member';
            $matches = kiosk_matches($first, $tail);
            if (!$matches) {
                if ($kind === 'visitor') {
                    // Not on the list yet: ask for a few more details and add them.
                    $_SESSION['new_visitor'] = ['first_name' => tidy_name((string)$in['first_name']), 'tail' => $tail, 'at' => time()];
                    unset($_SESSION['pending']);
                    json_out(['ok' => false, 'error' => 'new_visitor', 'first_name' => $_SESSION['new_visitor']['first_name']]);
                }
                note_failure('kiosk');
                json_out(['ok' => false, 'error' => 'not_found',
                    'message' => "Sorry, we couldn't find you. Please check your first name and postcode. If you are not a member, go back and choose Visitor."]);
            }
            if (count($matches) > 1) {
                json_out(['ok' => false, 'error' => 'ambiguous',
                    'message' => 'More than one person matches those details. Please ask a volunteer to sign you in.']);
            }
            $m = $matches[0];
            $open = open_signins((int)$m['id'], $state['demo']);
            if ($open && !$state['demo']) {
                unset($_SESSION['pending']);
                json_out(['ok' => true, 'already' => true, 'first_name' => $m['first_name'],
                    'time' => substr($open[0]['signin_time'], 0, 5), 'food_choice' => $open[0]['food_choice']]);
            }
            $_SESSION['pending'] = ['member_id' => (int)$m['id'], 'key' => $state['key'], 'at' => time()];
            json_out(pending_payload($state, $m['first_name'], $m['email']));

        case 'register':
            // Step 2 for a visitor who isn't on the list yet.
            require_post();
            $state = kiosk_state();
            $nv = $_SESSION['new_visitor'] ?? null;
            if (!$state['session']) {
                json_out(['ok' => false, 'error' => 'closed', 'message' => 'Sign-in is closed at the moment.']);
            }
            if (!$nv || time() - $nv['at'] > 600) {
                json_out(['ok' => false, 'error' => 'expired', 'message' => 'That took a little too long. Please start again.']);
            }
            $last = tidy_name(mb_substr((string)($in['last_name'] ?? ''), 0, 60));
            $eName = tidy_name(mb_substr((string)($in['emergency_name'] ?? ''), 0, 80));
            $ePhone = trim(mb_substr((string)($in['emergency_phone'] ?? ''), 0, 30));
            if ($last === '') {
                json_out(['ok' => false, 'error' => 'input', 'message' => 'Please enter your surname.']);
            }
            if ($ePhone !== '' && !preg_match('/^\+?[0-9 ()-]{6,25}$/', $ePhone)) {
                json_out(['ok' => false, 'error' => 'input', 'message' => "That phone number doesn't look right. Please check it, or leave it empty."]);
            }
            $_SESSION['pending'] = ['member_id' => 0, 'key' => $state['key'], 'at' => time(), 'new' => [
                'first_name' => $nv['first_name'], 'last_name' => $last, 'postcode' => $nv['tail'],
                'emergency_name' => $eName, 'emergency_phone' => $ePhone]];
            unset($_SESSION['new_visitor']);
            json_out(pending_payload($state, $nv['first_name'], ''));

        case 'complete':
            require_post();
            $p = $_SESSION['pending'] ?? null;
            if (!$p || time() - $p['at'] > 600) {
                json_out(['ok' => false, 'error' => 'expired', 'message' => 'That took a little too long. Please start again.']);
            }
            $state = kiosk_state();
            if (!$state['session'] || $state['key'] !== $p['key']) {
                unset($_SESSION['pending']);
                json_out(['ok' => false, 'error' => 'closed', 'message' => 'The session has just changed. Please start again.']);
            }
            if (empty($in['agree'])) {
                json_out(['ok' => false, 'error' => 'agree', 'message' => 'Please tick the box to agree to the health and safety statement.']);
            }
            $session = $state['session'];
            if (!empty($p['new'])) {
                // A new visitor: add them, so next time the screen finds them straight away.
                $n = $p['new'];
                $member = $n + ['email' => '', 'member_type' => 'visitor', 'active' => 1, 'created_at' => date('Y-m-d H:i:s'),
                    'notes' => 'Added themselves at the sign-in screen.', 'source' => $state['demo'] ? 'kiosk-demo' : 'kiosk'];
                db()->prepare('INSERT INTO members (' . implode(',', array_keys($member)) . ') VALUES ('
                    . implode(',', array_fill(0, count($member), '?')) . ')')->execute(array_values($member));
                $member['id'] = (int)db()->lastInsertId();
            } else {
                $member = db()->prepare('SELECT * FROM members WHERE id = ? AND active = 1');
                $member->execute([$p['member_id']]);
                $member = $member->fetch();
                if (!$member) {
                    json_out(['ok' => false, 'error' => 'expired', 'message' => 'Please start again.']);
                }
            }
            $foodChoice = '';
            if ((int)$session['food_enabled'] && !empty($in['food_id'])) {
                foreach (food_options((int)$session['id']) as $f) {
                    if ((int)$f['id'] === (int)$in['food_id']) {
                        $foodChoice = $f['name'];
                    }
                }
            }
            // Confirmation emails only go to an address already on their record.
            $emailTo = !empty($in['email']) && valid_email($member['email']) ? $member['email'] : '';
            $row = [
                'member_id' => (int)$member['id'],
                'member_name' => trim($member['first_name'] . ' ' . $member['last_name']),
                'session_id' => $session['id'] ?: null,
                'session_name' => $session['name'],
                'extra_session_id' => $session['extra_id'] ?? null,
                'signin_date' => date('Y-m-d'),
                'signin_time' => date('H:i:s'),
                'food_choice' => $foodChoice,
                'agreed_hs' => 1,
                'email_requested' => $emailTo !== '' ? 1 : 0,
                'email_status' => '',
                'demo' => $state['demo'] ? 1 : 0,
                'person_type' => $member['member_type'],
            ];
            db()->prepare('INSERT INTO signins (' . implode(',', array_keys($row)) . ') VALUES ('
                . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
            $id = (int)db()->lastInsertId();
            unset($_SESSION['pending']);
            clear_failures('kiosk');

            $emailResult = '';
            if ($emailTo !== '') {
                [$subject, $body] = confirmation_email($member['first_name'], $row);
                $emailResult = send_mail($emailTo, $subject, $body);
                db()->prepare('UPDATE signins SET email_status = ? WHERE id = ?')->execute([$emailResult, $id]);
            }
            json_out([
                'ok' => true,
                'first_name' => $member['first_name'],
                'time' => substr($row['signin_time'], 0, 5),
                'food_choice' => $foodChoice,
                'email' => $emailTo === '' ? '' : ($emailResult === 'sent' ? 'sent' : 'not_sent'),
            ]);

        case 'signout':
            // Works whether or not sign-in is open, so nobody is stuck "in the building".
            require_post();
            $state = kiosk_state();
            [$first, $tail] = kiosk_input($in);
            $matches = kiosk_matches($first, $tail);
            if (!$matches) {
                note_failure('kiosk');
                json_out(['ok' => false, 'error' => 'not_found',
                    'message' => "Sorry, we couldn't find you. Please check your first name and postcode, or ask a volunteer."]);
            }
            $open = [];
            foreach ($matches as $m) {
                foreach (open_signins((int)$m['id'], $state['demo']) as $o) {
                    $open[(int)$m['id']] ??= ['member' => $m, 'rows' => []];
                    $open[(int)$m['id']]['rows'][] = $o;
                }
            }
            if (!$open) {
                json_out(['ok' => false, 'error' => 'not_in',
                    'message' => 'You are not signed in at the moment, so there is nothing to sign out. Thank you!']);
            }
            if (count($open) > 1) {
                json_out(['ok' => false, 'error' => 'ambiguous',
                    'message' => 'More than one person matches those details. Please ask a volunteer to sign you out.']);
            }
            $o = reset($open);
            $now = date('H:i:s');
            $up = db()->prepare("UPDATE signins SET signout_time = ?, signout_by = 'self' WHERE id = ?");
            foreach ($o['rows'] as $r) {
                $up->execute([$now, $r['id']]);
            }
            clear_failures('kiosk');
            json_out(['ok' => true, 'first_name' => $o['member']['first_name'],
                'time_in' => substr($o['rows'][0]['signin_time'], 0, 5), 'time_out' => substr($now, 0, 5)]);

        case 'cancel':
            unset($_SESSION['pending'], $_SESSION['new_visitor']);
            json_out(['ok' => true]);

        default:
            json_out(['ok' => false, 'error' => 'unknown action'], 400);
    }
} catch (Throwable $e) {
    error_log('Kiosk error: ' . $e);
    json_out(['ok' => false, 'error' => 'server', 'message' => 'Something went wrong. Please ask a volunteer.'], 500);
}

function require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        json_out(['ok' => false, 'error' => 'POST only'], 405);
    }
}

/** First name and postcode ending from the screen; stops with a message if either is missing or there were too many tries. */
function kiosk_input(array $in): array
{
    if (rate_limited('kiosk', 30, 600)) {
        json_out(['ok' => false, 'error' => 'busy', 'message' => 'Too many tries. Please ask a volunteer to help you.']);
    }
    $first = norm_name((string)($in['first_name'] ?? ''));
    $tail = postcode_tail((string)($in['postcode'] ?? ''));
    if ($first === '' || strlen($tail) !== 3) {
        json_out(['ok' => false, 'error' => 'input', 'message' => 'Please enter your first name and the last 3 characters of your postcode.']);
    }
    return [$first, $tail];
}

/** Active people with this first name and postcode ending. */
function kiosk_matches(string $first, string $tail): array
{
    $matches = [];
    foreach (db()->query('SELECT id, first_name, last_name, postcode, email, member_type FROM members WHERE active = 1') as $m) {
        if (norm_name($m['first_name']) === $first && postcode_tail($m['postcode']) === $tail) {
            $matches[] = $m;
        }
    }
    return $matches;
}

/** Capitalise a typed name if it was typed all in small or all in capital letters ("le page" becomes "Le Page"). */
function tidy_name(string $s): string
{
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    if ($s === mb_strtolower($s) || $s === mb_strtoupper($s)) {
        $s = mb_convert_case(mb_strtolower($s), MB_CASE_TITLE);
    }
    return $s;
}

/** What the screen needs for the food and health and safety steps. */
function pending_payload(array $state, string $firstName, string $email): array
{
    $session = $state['session'];
    $food = [];
    if ((int)$session['food_enabled'] && $session['id']) {
        foreach (food_options((int)$session['id']) as $f) {
            $food[] = ['id' => (int)$f['id'], 'name' => $f['name']];
        }
    }
    $canEmail = valid_email($email) && setting('mail_mode') !== 'off';
    return [
        'ok' => true,
        'already' => false,
        'first_name' => $firstName,
        'food' => $food,
        'can_email' => $canEmail,
        'email_masked' => $canEmail ? mask_email($email) : '',
    ];
}

function status_payload(): array
{
    $state = kiosk_state();
    $s = $state['session'];
    $next = next_session();
    $label = '';
    if ($state['kind'] === 'scheduled' || $state['kind'] === 'demo') {
        $label = $s['name'] . ', ' . $s['start_time'] . ' to ' . $s['end_time'];
    } elseif ($state['kind'] === 'extra') {
        $label = $s['name'] . ' (started at ' . $s['start_time'] . ')';
    }
    return [
        'ok' => true,
        'site_name' => setting('site_name'),
        'demo' => $state['demo'],
        'open' => (bool)$s,
        'kind' => $state['kind'],
        'label' => $label,
        'next' => $next ? [
            'name' => $next['session']['name'],
            'when' => $next['starts']->format('l') . ' ' . $next['session']['start_time'] . '–' . $next['session']['end_time'],
            'date' => $next['starts']->format('j F'),
        ] : null,
        'hs_title' => setting('hs_title'),
        'hs_text' => setting('hs_text'),
        'reset_seconds' => max(3, (int)setting('reset_seconds')),
        'now' => date('H:i'),
    ];
}
