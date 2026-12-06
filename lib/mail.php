<?php
// Sending email: switched off, PHP's mail(), or an SMTP server (e.g. Microsoft 365, Gmail, a mail relay).
declare(strict_types=1);

/** Returns 'sent', 'off' or 'failed: reason'. Never throws. */
function send_mail(string $to, string $subject, string $body): string
{
    $mode = setting('mail_mode');
    if ($mode === 'off' || $mode === '') {
        return 'off';
    }
    if (!valid_email($to)) {
        return 'failed: bad address';
    }
    $from = setting('mail_from');
    if (!valid_email($from)) {
        return 'failed: no sender address set';
    }
    $fromName = str_replace(["\r", "\n", '"'], '', setting('mail_from_name'));
    $encSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $headers = [
        'From' => ($fromName !== '' ? '=?UTF-8?B?' . base64_encode($fromName) . '?= ' : '') . "<$from>",
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => '8bit',
    ];
    try {
        if ($mode === 'mail') {
            $ok = mail($to, $encSubject, $body, $headers);
            return $ok ? 'sent' : 'failed: mail() refused';
        }
        smtp_send($from, $to, $encSubject, $body, $headers);
        return 'sent';
    } catch (Throwable $e) {
        error_log('Mail failed: ' . $e->getMessage());
        return 'failed: ' . mb_substr($e->getMessage(), 0, 150);
    }
}

function smtp_send(string $from, string $to, string $subject, string $body, array $headers): void
{
    $host = setting('smtp_host');
    $port = (int)setting('smtp_port') ?: 587;
    $secure = setting('smtp_secure');
    if ($host === '') {
        throw new RuntimeException('No SMTP server set');
    }
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $fp = @stream_socket_client($remote, $errno, $errstr, 15);
    if (!$fp) {
        throw new RuntimeException("Could not connect to $host:$port ($errstr)");
    }
    stream_set_timeout($fp, 20);
    $read = function () use ($fp): string {
        $data = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return $data;
    };
    $cmd = function (?string $c, array $expect) use ($fp, $read): string {
        if ($c !== null) {
            fwrite($fp, $c . "\r\n");
        }
        $r = $read();
        if (!in_array((int)substr($r, 0, 3), $expect, true)) {
            throw new RuntimeException('Mail server said: ' . trim($r));
        }
        return $r;
    };
    $ehlo = 'EHLO ' . (preg_replace('/[^A-Za-z0-9.-]/', '', gethostname() ?: '') ?: 'localhost');
    $cmd(null, [220]);
    $cmd($ehlo, [250]);
    if ($secure === 'tls') {
        $cmd('STARTTLS', [220]);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('Could not start a secure connection');
        }
        $cmd($ehlo, [250]);
    }
    if (setting('smtp_user') !== '') {
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode(setting('smtp_user')), [334]);
        $cmd(base64_encode(setting('smtp_pass')), [235]);
    }
    $cmd("MAIL FROM:<$from>", [250]);
    $cmd("RCPT TO:<$to>", [250, 251]);
    $cmd('DATA', [354]);
    $msg = 'Date: ' . date('r') . "\r\n"
        . 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . substr(strrchr($from, '@'), 1) . ">\r\n"
        . "To: <$to>\r\nSubject: $subject\r\n";
    foreach ($headers as $k => $v) {
        $msg .= "$k: $v\r\n";
    }
    $bodyLines = preg_split('/\r\n|\r|\n/', $body);
    $bodyLines = array_map(fn($l) => str_starts_with($l, '.') ? '.' . $l : $l, $bodyLines);
    $msg .= "\r\n" . implode("\r\n", $bodyLines) . "\r\n.";
    $cmd($msg, [250]);
    fwrite($fp, "QUIT\r\n");
    fclose($fp);
}

function confirmation_email(string $firstName, array $signin, ?string $hsText = null): array
{
    $site = setting('site_name');
    $subject = "$site: you signed in on " . date('l j F Y', strtotime($signin['signin_date']));
    $lines = [
        "Hello $firstName,",
        '',
        "This is to confirm you signed in at $site.",
        '',
        'Session: ' . $signin['session_name'],
        'Date: ' . date('l j F Y', strtotime($signin['signin_date'])),
        'Time: ' . substr($signin['signin_time'], 0, 5),
    ];
    if ($signin['food_choice'] !== '') {
        $lines[] = 'Food: ' . $signin['food_choice'];
    }
    $lines[] = '';
    $lines[] = 'You agreed to the health and safety statement:';
    $lines[] = '';
    $lines[] = $hsText ?? setting('hs_text');
    $lines[] = '';
    $lines[] = 'Please remember to sign out on the screen when you leave. Enjoy your day at the Shed.';
    return [$subject, implode("\n", $lines)];
}
