<?php
// The kiosk's API. Actions: status, lookup, complete. All answers are JSON.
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
            if (rate_limited('kiosk', 30, 600)) {
                json_out(['ok' => false, 'error' => 'busy', 'message' => 'Too many tries. Please ask a volunteer to help you sign in.']);
            }
            $first = norm_name((string)($in['first_name'] ?? ''));
            $tail = postcode_tail((string)($in['postcode'] ?? ''));
            if ($first === '' || strlen($tail) !== 3) {
                json_out(['ok' => false, 'error' => 'input', 'message' => 'Please enter your first name and the last 3 characters of your postcode.']);
            }
            $matches = [];
            foreach (db()->query('SELECT id, first_name, last_name, postcode, email FROM members WHERE active = 1') as $m) {
                if (norm_name($m['first_name']) === $first && postcode_tail($m['postcode']) === $tail) {
                    $matches[] = $m;
                }
            }
            if (!$matches) {
                note_failure('kiosk');
                json_out(['ok' => false, 'error' => 'not_found',
                    'message' => "Sorry, we couldn't find you. Please check your first name and postcode, or ask a volunteer."]);
            }
            if (count($matches) > 1) {
                json_out(['ok' => false, 'error' => 'ambiguous',
                    'message' => 'More than one person matches those details. Please ask a volunteer to sign you in.']);
            }
            $m = $matches[0];
            $session = $state['session'];
            $q = db()->prepare('SELECT signin_time, food_choice FROM signins WHERE member_id = ? AND session_id = ? AND signin_date = ? AND demo = ?');
            $q->execute([$m['id'], $session['id'], date('Y-m-d'), $state['demo'] ? 1 : 0]);
            $already = $q->fetch();
            if ($already && !$state['demo']) {
                unset($_SESSION['pending']);
                json_out(['ok' => true, 'already' => true, 'first_name' => $m['first_name'],
                    'time' => substr($already['signin_time'], 0, 5), 'food_choice' => $already['food_choice']]);
            }
            $_SESSION['pending'] = ['member_id' => (int)$m['id'], 'session_id' => (int)$session['id'], 'at' => time()];
            $food = [];
            if ((int)$session['food_enabled'] && $session['id']) {
                foreach (food_options((int)$session['id']) as $f) {
                    $food[] = ['id' => (int)$f['id'], 'name' => $f['name']];
                }
            }
            json_out([
                'ok' => true,
                'already' => false,
                'first_name' => $m['first_name'],
                'food' => $food,
                'has_email' => valid_email($m['email']),
                'email_masked' => valid_email($m['email']) ? mask_email($m['email']) : '',
                'mail_enabled' => setting('mail_mode') !== 'off',
            ]);

        case 'complete':
            require_post();
            $p = $_SESSION['pending'] ?? null;
            if (!$p || time() - $p['at'] > 600) {
                json_out(['ok' => false, 'error' => 'expired', 'message' => 'That took a little too long. Please start again.']);
            }
            $state = kiosk_state();
            if (!$state['session'] || (int)$state['session']['id'] !== $p['session_id']) {
                json_out(['ok' => false, 'error' => 'closed', 'message' => 'Sign-in has just closed. Please ask a volunteer.']);
            }
            if (empty($in['agree'])) {
                json_out(['ok' => false, 'error' => 'agree', 'message' => 'Please tick the box to agree to the health and safety statement.']);
            }
            $session = $state['session'];
            $member = db()->prepare('SELECT * FROM members WHERE id = ? AND active = 1');
            $member->execute([$p['member_id']]);
            $member = $member->fetch();
            if (!$member) {
                json_out(['ok' => false, 'error' => 'expired', 'message' => 'Please start again.']);
            }
            $foodChoice = '';
            if ((int)$session['food_enabled'] && !empty($in['food_id'])) {
                foreach (food_options((int)$session['id']) as $f) {
                    if ((int)$f['id'] === (int)$in['food_id']) {
                        $foodChoice = $f['name'];
                    }
                }
            }
            $emailTo = '';
            if (!empty($in['email'])) {
                $typed = trim((string)($in['email_address'] ?? ''));
                $emailTo = valid_email($member['email']) ? $member['email'] : (valid_email($typed) ? $typed : '');
                if ($emailTo === '') {
                    json_out(['ok' => false, 'error' => 'email', 'message' => "That email address doesn't look right. Please check it, or untick the email box."]);
                }
            }
            $row = [
                'member_id' => (int)$member['id'],
                'member_name' => trim($member['first_name'] . ' ' . $member['last_name']),
                'session_id' => $session['id'] ?: null,
                'session_name' => $session['name'],
                'signin_date' => date('Y-m-d'),
                'signin_time' => date('H:i:s'),
                'food_choice' => $foodChoice,
                'agreed_hs' => 1,
                'email_requested' => $emailTo !== '' ? 1 : 0,
                'email_status' => '',
                'demo' => $state['demo'] ? 1 : 0,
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

        case 'cancel':
            unset($_SESSION['pending']);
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

function status_payload(): array
{
    $state = kiosk_state();
    $s = $state['session'];
    $next = $s ? null : next_session();
    return [
        'ok' => true,
        'site_name' => setting('site_name'),
        'demo' => $state['demo'],
        'open' => (bool)$s,
        'session' => $s ? [
            'name' => $s['name'],
            'start' => $s['start_time'],
            'end' => $s['end_time'],
            'food' => (bool)(int)$s['food_enabled'],
        ] : null,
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
