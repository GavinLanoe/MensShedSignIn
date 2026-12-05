<?php
declare(strict_types=1);

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'cli';
}

function start_app_session(string $name): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name($name);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Strict',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_ok(?string $token): bool
{
    return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

/** "GY1 2AB" -> "2AB": the last three letters/numbers, ignoring spaces. */
function postcode_tail(string $postcode): string
{
    $p = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $postcode));
    return substr($p, -3);
}

function norm_name(string $s): string
{
    return mb_strtolower(trim(preg_replace('/\s+/', ' ', $s)), 'UTF-8');
}

function clean_postcode(string $p): string
{
    $p = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $p));
    if (strlen($p) > 3) {
        $p = substr($p, 0, -3) . ' ' . substr($p, -3);
    }
    return $p;
}

function valid_email(string $e): bool
{
    return $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\r\n]/', $e);
}

function mask_email(string $e): string
{
    [$user, $domain] = explode('@', $e, 2) + ['', ''];
    return mb_substr($user, 0, 1) . str_repeat('•', max(2, min(6, mb_strlen($user) - 1))) . '@' . $domain;
}

function weekday_name(int $n): string
{
    return ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'][$n] ?? '?';
}

/** Too many failures from this address in the last $window seconds? */
function rate_limited(string $bucket, int $max, int $window): bool
{
    $pdo = db();
    $pdo->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - 86400]);
    $q = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND at > ?');
    $q->execute([$bucket . ':' . client_ip(), time() - $window]);
    return (int)$q->fetchColumn() >= $max;
}

function note_failure(string $bucket): void
{
    db()->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([$bucket . ':' . client_ip(), time()]);
}

function clear_failures(string $bucket): void
{
    db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$bucket . ':' . client_ip()]);
}
