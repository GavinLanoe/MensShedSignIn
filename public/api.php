<?php
// The kiosk's API. Actions: status, photo (committee bar), lookup, details (visitors), contact (emergency contact), complete, signout, cancel. All answers are JSON.
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/reports.php';

start_app_session('shed_kiosk');

$in = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
$action = $_GET['action'] ?? ($in['action'] ?? 'status');

// The backup copy has no sign-in screen. It still answers "status" (the nightly update checks it).
if (is_copy() && !in_array($action, ['status', 'photo'], true)) {
    json_out(['ok' => false, 'error' => 'copy', 'message' => 'This is the backup copy: please sign in on the screen at the Shed.'], 403);
}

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

        case 'photo':
            // A committee member's photo for the bar on the lobby screen (only for those shown there).
            $q = db()->prepare('SELECT photo FROM admins WHERE id = ? AND on_screen = 1 AND photo IS NOT NULL');
            $q->execute([(int)($_GET['id'] ?? 0)]);
            $img = $q->fetchColumn();
            $info = is_string($img) ? @getimagesizefromstring($img) : false;
            if (!$info) {
                http_response_code(404);
                exit;
            }
            header('Content-Type: ' . $info['mime']);
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: max-age=86400'); // the address changes when the photo does
            header_remove('Pragma');
            header_remove('Expires');
            echo $img;
            exit;

        case 'lookup':
            // Members: first name + last 3 characters of the postcode. Visitors: first name + full postcode.
            require_post();
            $state = open_state();
            $kind = ($in['kind'] ?? '') === 'visitor' ? 'visitor' : 'member';
            unset($_SESSION['pending'], $_SESSION['new_visitor']);
            if ($kind === 'visitor') {
                [$first, $postcode] = visitor_input($in);
                $matches = array_values(array_filter(kiosk_matches($first, postcode_tail($postcode)),
                    fn($m) => str_replace(' ', '', clean_postcode($m['postcode'])) === str_replace(' ', '', $postcode)));
                if (!$matches) {
                    // A new visitor: ask for their details.
                    $_SESSION['new_visitor'] = ['at' => time()];
                    json_out(['ok' => false, 'error' => 'new_visitor', 'first_name' => tidy_name((string)$in['first_name']), 'postcode' => clean_postcode($postcode)]);
                }
            } else {
                [$first, $tail] = kiosk_input($in);
                $matches = kiosk_matches($first, $tail);
                if (!$matches) {
                    note_failure('kiosk');
                    json_out(['ok' => false, 'error' => 'not_found',
                        'message' => "Sorry, we couldn't find you. Please check your first name and postcode. If you are not a member, go back and choose Visitor."]);
                }
            }
            if (count($matches) > 1) {
                json_out(['ok' => false, 'error' => 'ambiguous',
                    'message' => 'More than one person matches those details. Please ask a volunteer to sign you in.']);
            }
            $m = $matches[0];
            $open = open_signins((int)$m['id'], $state['demo']);
            if ($open && !$state['demo']) {
                json_out(['ok' => true, 'already' => true, 'first_name' => $m['first_name'],
                    'time' => substr($open[0]['signin_time'], 0, 5), 'food_choice' => $open[0]['food_choice']]);
            }
            // What happens next depends on who they are, whichever button they pressed: visitors confirm their details
            // and get the visitors' health and safety notice.
            $kind = $m['member_type'] === 'visitor' ? 'visitor' : 'member';
            $_SESSION['pending'] = ['member_id' => (int)$m['id'], 'key' => $state['key'], 'at' => time(), 'kind' => $kind, 'changes' => []];
            json_out(pending_payload($state));

        case 'details':
            // A visitor's details: a new visitor filling them in, or a returning visitor correcting them.
            require_post();
            $state = open_state();
            $p = $_SESSION['pending'] ?? null;
            $isNew = !empty($_SESSION['new_visitor']) && time() - $_SESSION['new_visitor']['at'] <= 900;
            if (!$isNew && (!$p || time() - $p['at'] > 900)) {
                json_out(['ok' => false, 'error' => 'expired', 'message' => 'That took a little too long. Please start again.']);
            }
            $f = visitor_fields($in);
            if ($isNew) {
                $_SESSION['pending'] = ['member_id' => 0, 'key' => $state['key'], 'at' => time(), 'kind' => 'visitor', 'new' => $f, 'changes' => []];
                unset($_SESSION['new_visitor']);
            } else {
                $_SESSION['pending']['changes'] = $f;
                $_SESSION['pending']['at'] = time();
            }
            json_out(pending_payload($state));

        case 'contact':
            // Someone correcting their emergency contact on the health and safety screen.
            require_post();
            $state = open_state();
            $p = $_SESSION['pending'] ?? null;
            if (!$p || time() - $p['at'] > 900) {
                json_out(['ok' => false, 'error' => 'expired', 'message' => 'That took a little too long. Please start again.']);
            }
            [$eName, $ePhone] = contact_fields($in);
            $key = empty($p['new']) ? 'changes' : 'new';
            $_SESSION['pending'][$key] = array_merge($p[$key] ?? [], ['emergency_name' => $eName, 'emergency_phone' => $ePhone]);
            json_out(pending_payload($state));

        case 'complete':
            require_post();
            $p = $_SESSION['pending'] ?? null;
            if (!$p || time() - $p['at'] > 900) {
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
                // A new visitor: add them, so next time their details are ready to confirm.
                $member = $p['new'] + ['member_type' => 'visitor', 'active' => 1, 'created_at' => date('Y-m-d H:i:s'),
                    'notes' => 'Added themselves at the sign-in screen.', 'source' => $state['demo'] ? 'kiosk-demo' : 'kiosk'];
                db()->prepare('INSERT INTO members (' . implode(',', array_keys($member)) . ') VALUES ('
                    . implode(',', array_fill(0, count($member), '?')) . ')')->execute(array_values($member));
                $member['id'] = (int)db()->lastInsertId();
            } else {
                $member = pending_member(['changes' => []] + $p); // as stored, before this visit's changes
                if (!$member) {
                    json_out(['ok' => false, 'error' => 'expired', 'message' => 'Please start again.']);
                }
                $old = $member;
                $changed = array_filter($p['changes'], fn($v, $k) => (string)$member[$k] !== (string)$v, ARRAY_FILTER_USE_BOTH);
                if ($changed) {
                    db()->prepare('UPDATE members SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($changed))) . ' WHERE id = ?')
                        ->execute([...array_values($changed), $member['id']]);
                    $member = array_merge($member, $changed);
                    tell_membership_secretary($old, $changed, $state['demo']);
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
            // Confirmation emails only go to an address on their record.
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
                [$subject, $body] = confirmation_email($member['first_name'], $row, hs_for($p['kind'] ?? 'member', $member['member_type'])[1]);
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
        // "(wife)" not "(Wife)"
        $s = preg_replace_callback('/\(([^)]*)\)/u', fn($m) => '(' . mb_strtolower($m[1]) . ')', $s);
    }
    return $s;
}

/** Like tidy_name, but "1 rue de la lande, castel" becomes "1 Rue de la Lande, Castel". */
function tidy_address(string $s): string
{
    $t = tidy_name($s);
    if ($t === $s) {
        return $t;
    }
    return preg_replace_callback('/(?<=\S )(De|La|Du|Des|Les|Of|The|And)(?= )/u', fn($m) => mb_strtolower($m[1]), $t);
}

/** Sign-in must be open; stops with a message if not. */
function open_state(): array
{
    $state = kiosk_state();
    if (!$state['session']) {
        json_out(['ok' => false, 'error' => 'closed', 'message' => 'Sign-in is closed at the moment.']);
    }
    return $state;
}

/** First name and full postcode from the visitor screen. */
function visitor_input(array $in): array
{
    if (rate_limited('kiosk', 30, 600)) {
        json_out(['ok' => false, 'error' => 'busy', 'message' => 'Too many tries. Please ask a volunteer to help you.']);
    }
    $first = norm_name((string)($in['first_name'] ?? ''));
    $postcode = clean_postcode((string)($in['postcode'] ?? ''));
    if ($first === '' || strlen(str_replace(' ', '', $postcode)) < 5) {
        json_out(['ok' => false, 'error' => 'input', 'message' => 'Please enter your first name and your full postcode.']);
    }
    return [$first, $postcode];
}

/** Emergency contact name and phone, both needed. */
function contact_fields(array $in): array
{
    $eName = tidy_name(mb_substr((string)($in['emergency_name'] ?? ''), 0, 80));
    $ePhone = trim(mb_substr((string)($in['emergency_phone'] ?? ''), 0, 30));
    if ($eName === '' || $ePhone === '') {
        json_out(['ok' => false, 'error' => 'input', 'message' => 'Please give the name and phone number of someone we can contact in an emergency.']);
    }
    if (!preg_match('/^\+?[0-9 ()-]{6,25}$/', $ePhone)) {
        json_out(['ok' => false, 'error' => 'input', 'message' => "That phone number doesn't look right. Please check it."]);
    }
    return [$eName, $ePhone];
}

/** A visitor's details form: everything is needed except the email address. */
function visitor_fields(array $in): array
{
    $f = [
        'first_name' => tidy_name(mb_substr((string)($in['first_name'] ?? ''), 0, 40)),
        'last_name' => tidy_name(mb_substr((string)($in['last_name'] ?? ''), 0, 60)),
        'email' => trim(mb_substr((string)($in['email'] ?? ''), 0, 120)),
        'address' => tidy_address(mb_substr((string)($in['address'] ?? ''), 0, 200)),
        'postcode' => clean_postcode(mb_substr((string)($in['postcode'] ?? ''), 0, 10)),
    ];
    $missing = [];
    foreach (['first_name' => 'first name', 'last_name' => 'surname', 'address' => 'address'] as $k => $label) {
        if ($f[$k] === '') {
            $missing[] = $label;
        }
    }
    if (strlen(str_replace(' ', '', $f['postcode'])) < 5) {
        $missing[] = 'full postcode';
    }
    if ($missing) {
        json_out(['ok' => false, 'error' => 'input', 'message' => 'Please fill in your ' . implode(', ', $missing) . '.']);
    }
    if ($f['email'] !== '' && !valid_email($f['email'])) {
        json_out(['ok' => false, 'error' => 'input', 'message' => "That email address doesn't look right. Please check it, or leave it empty if you don't have one."]);
    }
    [$f['emergency_name'], $f['emergency_phone']] = contact_fields($in);
    return $f;
}

/** The person being signed in, with any changes they have made on the screen so far. */
function pending_member(array $p): ?array
{
    if (!empty($p['new'])) {
        return $p['new'] + ['id' => 0, 'member_type' => 'visitor'];
    }
    $q = db()->prepare('SELECT * FROM members WHERE id = ? AND active = 1');
    $q->execute([$p['member_id']]);
    $m = $q->fetch();
    return $m ? array_merge($m, $p['changes'] ?? []) : null;
}

/** Health and safety heading and text: visitors get their own (they may not use machinery). */
function hs_for(string $kind, string $type): array
{
    return $kind === 'visitor' || $type === 'visitor'
        ? [setting('hs_visitor_title'), setting('hs_visitor_text')]
        : [setting('hs_title'), setting('hs_text')];
}

/** What the screen needs for the remaining steps: details to confirm, food, health and safety, email. */
function pending_payload(array $state): array
{
    $p = $_SESSION['pending'];
    $m = pending_member($p);
    if (!$m) {
        json_out(['ok' => false, 'error' => 'expired', 'message' => 'Please start again.']);
    }
    $session = $state['session'];
    $food = [];
    if ((int)$session['food_enabled'] && $session['id']) {
        foreach (food_options((int)$session['id']) as $f) {
            $food[] = ['id' => (int)$f['id'], 'name' => $f['name']];
        }
    }
    $canEmail = valid_email($m['email']) && setting('mail_mode') !== 'off';
    [$hsTitle, $hsText] = hs_for($p['kind'], $m['member_type']);
    return [
        'ok' => true,
        'already' => false,
        'kind' => $p['kind'],
        'is_new' => !empty($p['new']),
        'first_name' => $m['first_name'],
        'details' => [
            'name' => trim($m['first_name'] . ' ' . $m['last_name']), 'first_name' => $m['first_name'], 'last_name' => $m['last_name'],
            'email' => $m['email'], 'address' => $m['address'], 'postcode' => $m['postcode'],
        ],
        'contact' => ['name' => $m['emergency_name'], 'phone' => $m['emergency_phone']],
        'food' => $food,
        'hs_title' => $hsTitle,
        'hs_text' => $hsText,
        'can_email' => $canEmail,
        'email_masked' => $canEmail ? mask_email($m['email']) : '',
    ];
}

/** Email the membership secretary when someone changes their details at the screen. */
function tell_membership_secretary(array $old, array $changed, bool $demo): void
{
    $to = setting('membership_email');
    if (!valid_email($to)) {
        return;
    }
    $labels = ['first_name' => 'First name', 'last_name' => 'Surname', 'email' => 'Email', 'address' => 'Address', 'postcode' => 'Postcode',
               'emergency_name' => 'Emergency contact', 'emergency_phone' => 'Emergency phone'];
    $name = trim($old['first_name'] . ' ' . $old['last_name']);
    $site = setting('site_name');
    $L = [($demo ? '[DEMO MODE] ' : '') . "$name (" . type_label($old['member_type']) . ') changed their details at the sign-in screen on ' . date('l j F Y \a\t H:i') . '.', ''];
    foreach ($changed as $k => $v) {
        $L[] = ($labels[$k] ?? $k) . ':';
        $L[] = '  was: ' . ($old[$k] !== '' ? $old[$k] : '(empty)');
        $L[] = '  now: ' . ($v !== '' ? $v : '(empty)');
    }
    $L[] = '';
    $L[] = 'The new details are already saved in the sign-in system. Please update the membership records if needed.';
    send_mail($to, ($demo ? '[Demo] ' : '') . "$site: $name changed their details", implode("\n", $L));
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
        'reset_seconds' => max(3, (int)setting('reset_seconds')),
        'now' => date('H:i'),
        'committee' => committee_in($state['demo']),
        'copy' => is_copy(),
    ];
}
