<?php
// Admin area: one file, pages chosen with ?p=...
declare(strict_types=1);
require dirname(__DIR__, 2) . '/lib/bootstrap.php';
require dirname(__DIR__, 2) . '/lib/admin_pages.php';
require dirname(__DIR__, 2) . '/lib/reports.php';

start_app_session('shed_admin');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'");

// Opened from the lobby sign-in screen? Then admin sessions are short and lead back to that screen.
if (($_GET['from'] ?? '') === 'kiosk') {
    $_SESSION['from_kiosk'] = true;
}
$fromKiosk = !empty($_SESSION['from_kiosk']);
// Sign admins out after an hour without activity (5 minutes on the lobby screen; the page itself returns after 2).
$idleLimit = $fromKiosk ? 5 * 60 : 60 * 60;

// The backup copy opens on Who's here: that is what it is for.
$page = preg_replace('/[^a-z_]/', '', $_GET['p'] ?? (is_copy() ? 'here' : 'dashboard'));
$noAdmins = (int)db()->query('SELECT COUNT(*) FROM admins')->fetchColumn() === 0;

if ($noAdmins) {
    is_copy() ? page_copy_waiting() : page_setup();
    exit;
}

if (!empty($_SESSION['admin_id']) && time() - ($_SESSION['seen'] ?? 0) > $idleLimit) {
    $_SESSION = $fromKiosk ? ['from_kiosk' => true] : [];
    session_regenerate_id(true);
    flash('You were signed out because the page was left unused.');
}

if (empty($_SESSION['admin_id'])) {
    page_login();
    exit;
}
$_SESSION['seen'] = time();

// Starter accounts (and reset passwords) must choose their own password before doing anything else.
$mc = db()->prepare('SELECT must_change_password FROM admins WHERE id = ?');
$mc->execute([$_SESSION['admin_id']]);
$mustChange = !is_copy() && (int)$mc->fetchColumn() === 1; // passwords are changed on the Shed PC
if ($mustChange && !in_array($page, ['admins', 'logout'], true)) {
    flash('Please choose your own password before going any further.', 'error');
    redirect('admins');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_ok($_POST['csrf'] ?? null)) {
    flash('Your form had expired. Please try again.', 'error');
    redirect($page);
}
// The backup copy is read-only: everything is changed on the Shed PC and copied here.
if (is_copy() && $_SERVER['REQUEST_METHOD'] === 'POST' && $page !== 'logout') {
    flash('This is the backup copy, so nothing can be changed here. Make changes on the Shed PC: they are copied here within a minute.', 'error');
    redirect($page);
}

switch ($page) {
    case 'logout':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $_SESSION = [];
            session_destroy();
        }
        header('Location: ' . ($fromKiosk ? '../' : './'));
        exit;
    case 'here':        page_here(); break;
    case 'members':     page_members(); break;
    case 'member':      page_member(); break;
    case 'import':      page_import(); break;
    case 'sessions':    page_sessions(); break;
    case 'session':     page_session(); break;
    case 'signins':     page_signins(); break;
    case 'reports':     page_reports(); break;
    case 'schedules':   page_schedules(); break;
    case 'settings':    page_settings(); break;
    case 'admins':      page_admins(); break;
    case 'dashboard':   page_dashboard(); break;
    default:            is_copy() ? page_here() : page_dashboard();
}
