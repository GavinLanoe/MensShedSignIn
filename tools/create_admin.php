<?php
// Create an admin account (or reset its password) from the command line:
//   php tools/create_admin.php USERNAME [EMAIL]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__) . '/lib/bootstrap.php';
$user = $argv[1] ?? '';
if (!preg_match('/^[A-Za-z0-9._@-]{3,40}$/', $user)) {
    fwrite(STDERR, "Usage: php tools/create_admin.php USERNAME [EMAIL]\n");
    exit(1);
}
$email = $argv[2] ?? '';
$pass = getenv('ADMIN_PASSWORD') ?: '';
if ($pass === '') {
    echo 'Password (at least 10 characters): ';
    system('stty -echo 2>/dev/null');
    $pass = trim((string)fgets(STDIN));
    system('stty echo 2>/dev/null');
    echo "\n";
}
if (strlen($pass) < 10) {
    fwrite(STDERR, "The password must be at least 10 characters long.\n");
    exit(1);
}
$hash = password_hash($pass, PASSWORD_DEFAULT);
$q = db()->prepare('SELECT id FROM admins WHERE username = ?');
$q->execute([$user]);
if ($id = $q->fetchColumn()) {
    db()->prepare('UPDATE admins SET password_hash = ?, must_change_password = 0, starter_password = 0' . ($email !== '' ? ', email = ?' : '') . ' WHERE id = ?')
        ->execute($email !== '' ? [$hash, $email, $id] : [$hash, $id]);
    echo "Password changed for $user.\n";
} else {
    db()->prepare('INSERT INTO admins (username, password_hash, email, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$user, $hash, $email, date('Y-m-d H:i:s')]);
    echo "Admin $user created.\n";
}
