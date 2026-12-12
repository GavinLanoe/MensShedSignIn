<?php
// Pretend data for the previews: 30 members and volunteers, a few visitors, three months of visits with sign-outs,
// and an extra session running today so that "Who's here" has people in it. Everything here is made up.
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/reports.php';
mt_srand(7);
$pdo = db();
$extra = [['Graham','Ozanne','GY2 5RT'],['Roger','Le Tissier','GY1 3HS'],['Barry','Martel','GY5 7DL'],['Keith','Gallienne','GY6 8UB'],
 ['Nigel','Le Cheminant','GY4 6PL'],['Ian','Torode','GY7 9NG'],['Brian','Bougourd','GY3 5AZ'],['Malcolm','Henry','GY2 4QT'],
 ['Trevor','Lenfestey','GY1 1RD'],['Derek','Dorey','GY5 7LE'],['Gary','Queripel','GY6 8JJ'],['Ken','Le Lievre','GY4 6EB'],
 ['Clive','Heaume','GY7 9SW'],['Martin','Guille','GY3 5HX'],['Phil','Rabey','GY2 4YN'],['Rob','Sarre','GY1 2QA'],
 ['Terry','Domaille','GY8 0TF'],['Andy','Le Noury','GY6 8RG'],['Bob','Mauger','GY5 7WS'],['Ron','Simon','GY4 6LH']];
$partners = ['Sue', 'Ann', 'Jill', 'Karen', 'Linda', 'Jean', 'Pat', 'Carol', 'Mary', 'Helen', 'Wendy', 'Liz'];
$ins = $pdo->prepare('INSERT INTO members (first_name, last_name, postcode, member_type, created_at, emergency_name, emergency_phone) VALUES (?,?,?,?,?,?,?)');
foreach ($extra as $i => $e) {
    $ec = mt_rand(0, 9) ? [$partners[$i % count($partners)] . ' ' . $e[1] . ' (' . (mt_rand(0, 3) ? 'wife' : 'daughter') . ')', sprintf('07781 %06d', 200000 + $i * 137)] : ['', ''];
    $ins->execute([$e[0], $e[1], $e[2], mt_rand(0, 3) ? 'member' : 'volunteer', '2026-09-01 10:00:00', $ec[0], $ec[1]]);
}
$pdo->exec("UPDATE members SET notes = ''");
// A few more visitors who added themselves at the screen.
$v = $pdo->prepare("INSERT INTO members (first_name, last_name, postcode, email, address, member_type, created_at, emergency_name, emergency_phone, source, notes)
                    VALUES (?, ?, ?, ?, ?, 'visitor', ?, ?, ?, 'kiosk', 'Added themselves at the sign-in screen.')");
$v->execute(['Simon', 'Brouard', 'GY5 7PA', 'simon.brouard@example.com', '4 Les Landes, Castel', '2026-10-10 10:30:00', 'Kate Brouard (wife)', '07781 310310']);
$v->execute(['Neil', 'Ogier', 'GY3 5LQ', '', '21 Route de Cobo, Castel', '2026-11-14 10:40:00', 'Dawn Ogier (wife)', '07781 320320']);
$v->execute(['Chris', 'Robilliard', 'GY7 9HE', 'chris.r@example.com', 'La Maison Rouge, St Saviour', '2026-11-28 11:05:00', 'Ben Robilliard (son)', '07781 330330']);

$people = $pdo->query('SELECT id, first_name, last_name, member_type, created_at FROM members')->fetchAll();
// Members come most weeks or now and then; visitors only occasionally, and only after they first came.
$keen = [];
foreach ($people as $m) {
    $keen[$m['id']] = $m['member_type'] === 'visitor' ? 0.12 : [0.85, 0.6, 0.4, 0.2][mt_rand(0, 3)];
}
$sessions = $pdo->query('SELECT * FROM sessions')->fetchAll();
$s = $pdo->prepare('INSERT INTO signins (member_id, member_name, session_id, session_name, extra_session_id, signin_date, signin_time, signout_time, signout_by,
                    food_choice, agreed_hs, email_requested, email_status, person_type) VALUES (?,?,?,?,?,?,?,?,?,?,1,0,"",?)');
$first = [];
foreach ($people as $i => $m) {
    $first[$m['id']] = $m['member_type'] === 'visitor' ? strtotime(substr($m['created_at'], 0, 10)) : strtotime('2026-09-02') + ($i < 22 ? 0 : ($i - 21) * 9 * 86400);
}
$hm = fn(int $mins) => sprintf('%02d:%02d:%02d', intdiv($mins, 60), $mins % 60, mt_rand(0, 59));
$today = new DateTimeImmutable('today 12:00');
for ($d = new DateTimeImmutable('2026-09-02 12:00'); $d < $today; $d = $d->modify('+1 day')) {
    $t = $d->getTimestamp();
    foreach ($sessions as $ses) {
        if ((int)date('N', $t) !== (int)$ses['weekday']) {
            continue;
        }
        $growth = 0.75 + 0.35 * (($t - strtotime('2026-09-02')) / (95 * 86400));
        foreach ($people as $m) {
            if ($t < $first[$m['id']]) {
                continue;
            }
            $p = $keen[$m['id']] * $growth * ($ses['weekday'] == 6 ? 1.1 : 0.8);
            if ($t === $first[$m['id']] + 43200 || ($m['member_type'] === 'visitor' && date('Y-m-d', $t) === substr($m['created_at'], 0, 10))) {
                $p = 1;
            }
            if (mt_rand() / mt_getrandmax() > $p) {
                continue;
            }
            [$h, $mi] = array_map('intval', explode(':', $ses['start_time']));
            [$eh, $em] = array_map('intval', explode(':', $ses['end_time']));
            $in = $h * 60 + $mi + mt_rand(0, 100);
            $out = min($eh * 60 + $em + 10, $in + mt_rand(60, 220));
            $forgot = mt_rand(1, 12) === 1; // some forget, and a volunteer signs everyone out at the end
            $food = '';
            if ($ses['food_enabled']) {
                $r = mt_rand(1, 100);
                $food = $r <= 55 ? 'Bacon on toast' : ($r <= 88 ? 'Bacon in bread' : '');
            }
            $s->execute([$m['id'], $m['first_name'] . ' ' . $m['last_name'], $ses['id'], $ses['name'], null, date('Y-m-d', $t), $hm($in),
                $hm($forgot ? $eh * 60 + $em : $out), $forgot ? 'shedmanager' : 'self', $food, $m['member_type']]);
        }
    }
}
// Today: an extra session that opened at 09:30, with people still in the building.
$now = (int)date('G') * 60 + (int)date('i');
$start = min(9 * 60 + 30, max(0, $now - 150));
$pdo->prepare("INSERT INTO extra_sessions (name, started_at, started_by) VALUES ('Open workshop', ?, 'shedmanager')")
    ->execute([date('Y-m-d ') . sprintf('%02d:%02d:00', intdiv($start, 60), $start % 60)]);
$xid = (int)$pdo->lastInsertId();
$todays = ['Dave', 'John', 'Paul', 'Steve', 'Barry', 'Clive', 'Ken', 'Rob', 'Simon', 'Alan', 'Brian'];
$k = 0;
foreach ($people as $m) {
    if (!in_array($m['first_name'], $todays, true) || ($m['first_name'] === 'John' && $m['last_name'] !== 'Mahy')) {
        continue;
    }
    $in = $start + 5 + $k * max(1, intdiv(max(20, $now - $start - 20), 12));
    $out = ($k % 4 === 3 && $in + 30 < $now) ? $hm($in + 25) : '';
    $s->execute([$m['id'], $m['first_name'] . ' ' . $m['last_name'], null, 'Open workshop', $xid, date('Y-m-d'), $hm(min($in, $now - 2)), $out, $out ? 'self' : '', '', $m['member_type']]);
    $k++;
}
// Email set-up (pretend mail server) and who gets reports.
foreach (['mail_from' => 'signin@example.org', 'smtp_host' => 'smtp.example.org', 'smtp_port' => '587', 'smtp_secure' => 'tls',
          'membership_email' => 'membership@example.org'] as $key => $val) {
    set_setting($key, $val);
}
$pdo->exec("UPDATE sessions SET report_admin_ids='1,3', report_extra_emails=''");
$pdo->exec("UPDATE scheduled_reports SET report_admin_ids='1,3', report_extra_emails=''");
$pdo->exec("UPDATE scheduled_reports SET include_names=1 WHERE frequency='monthly'");
$pdo->exec("UPDATE admins SET email='secretary@example.org' WHERE username='chair'");
$pdo->exec("UPDATE admins SET email='treasurer@example.org' WHERE username='treasurer'");
// Committee members for the bar on the lobby screen: drawn placeholder pictures (not photos of anyone); Clive has none.
$avatar = function (array $bg, array $shirt): string {
    $im = imagecreatetruecolor(400, 400);
    imagefill($im, 0, 0, imagecolorallocate($im, ...$bg));
    $skin = imagecolorallocate($im, 236, 200, 170);
    imagefilledellipse($im, 200, 470, 360, 300, imagecolorallocate($im, ...$shirt));
    imagefilledellipse($im, 200, 175, 150, 175, $skin);
    ob_start();
    imagejpeg($im, null, 85);
    return (string)ob_get_clean();
};
$link = $pdo->prepare("UPDATE admins SET member_id = (SELECT id FROM members WHERE first_name = ? AND last_name = ?), photo = ?, photo_at = '1' WHERE username = ?");
foreach ([['chair', 'Barry', 'Martel', [120, 160, 200], [40, 70, 120]], ['secretary', 'Clive', 'Heaume', null, null],
          ['treasurer', 'Ken', 'Le Lievre', [200, 170, 120], [120, 60, 40]], ['shedmanager', 'Steve', 'Tostevin', [150, 190, 150], [50, 100, 60]]] as $c) {
    $link->bindValue(1, $c[1]);
    $link->bindValue(2, $c[2]);
    $link->bindValue(3, $c[3] ? $avatar($c[3], $c[4]) : null, $c[3] ? PDO::PARAM_LOB : PDO::PARAM_NULL);
    $link->bindValue(4, $c[0]);
    $link->execute();
}
echo $pdo->query('SELECT COUNT(*) FROM signins')->fetchColumn(), " sign-ins\n";
