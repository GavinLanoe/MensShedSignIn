<?php
// The second site only: the Shed PC sends its changes here and gets this site's changes back. See lib/sync.php.
// Messages both ways are signed with the shared sync key, so this address is left out of the country restriction.
declare(strict_types=1);
const NO_GEO_GUARD = true;
require dirname(__DIR__) . '/lib/bootstrap.php';

header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_out(['ok' => false, 'message' => 'This address is for the sign-in system on the Shed PC to exchange changes with.'], 405);
}
$body = (string)file_get_contents('php://input');
if (strlen($body) > 50 * 1024 * 1024) {
    json_out(['ok' => false, 'message' => 'Too large.'], 413);
}
[$status, $answer] = sync_receive($body, (string)($_SERVER['HTTP_X_SYNC_TIME'] ?? ''), (string)($_SERVER['HTTP_X_SYNC_SIGNATURE'] ?? ''));
$json = json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
$time = (string)time();
http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
header('X-Sync-Time: ' . $time);
header('X-Sync-Signature: ' . sync_sign($time, $json));
echo $json;
