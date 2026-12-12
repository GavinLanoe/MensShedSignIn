<?php
// Backup copy only: receives changes from the main copy (the Shed PC). See lib/sync.php.
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';

header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_out(['ok' => false, 'message' => 'This address is for the sign-in system on the Shed PC to send its changes to.'], 405);
}
$body = (string)file_get_contents('php://input');
if (strlen($body) > 50 * 1024 * 1024) {
    json_out(['ok' => false, 'message' => 'Too large.'], 413);
}
[$status, $answer] = sync_receive($body, (string)($_SERVER['HTTP_X_SYNC_TIME'] ?? ''), (string)($_SERVER['HTTP_X_SYNC_SIGNATURE'] ?? ''));
json_out($answer, $status);
