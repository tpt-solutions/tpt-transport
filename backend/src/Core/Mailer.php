<?php
namespace TPT\Core;

/**
 * Outgoing email.
 *
 * MAIL_DRIVER=log   (default) writes recipient and subject to the error log; nothing is sent.
 * MAIL_DRIVER=smtp  sends through SMTP_HOST:SMTP_PORT, using STARTTLS and AUTH LOGIN when
 *                   the server offers them (SMTP_USER / SMTP_PASS).
 *
 * Failures are logged and reported as false; callers decide whether that is fatal.
 */
class Mailer
{
    private $driver;
    private $from;
    private $host;
    private $port;
    private $user;
    private $pass;
    private $timeout = 10;

    public function __construct()
    {
        $this->driver = strtolower((string) (getenv('MAIL_DRIVER') ?: 'log'));
        $this->from = getenv('MAIL_FROM') ?: 'no-reply@localhost';
        $this->host = getenv('SMTP_HOST') ?: 'localhost';
        $this->port = (int) (getenv('SMTP_PORT') ?: 587);
        $this->user = getenv('SMTP_USER') ?: '';
        $this->pass = getenv('SMTP_PASS') ?: '';
    }

    /**
     * @return bool true when the message was accepted for delivery (or logged in log mode)
     */
    public function send(string $to, string $subject, string $body): bool
    {
        // Reject header injection: no CR/LF in addresses or subjects
        if (preg_match('/[\r\n]/', $to . $subject) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            error_log('[TPT] Mailer refused message: invalid recipient or header characters');
            return false;
        }

        if ($this->driver === 'log') {
            error_log("[TPT] Mail (log driver) to={$to} subject={$subject}");
            // The body can hold one-time links (password reset). Write it to the log only in development.
            if (strtolower((string) getenv('APP_ENV')) === 'development') {
                error_log("[TPT] Mail body (development only): " . str_replace(["\r", "\n"], ' | ', $body));
            }
            return true;
        }

        try {
            $this->smtpSend($to, $subject, $body);
            return true;
        } catch (\Throwable $e) {
            error_log('[TPT] Mailer SMTP failure: ' . $e->getMessage());
            return false;
        }
    }

    private function smtpSend(string $to, string $subject, string $body): void
    {
        $sock = @fsockopen($this->host, $this->port, $errno, $errstr, $this->timeout);
        if (!$sock) {
            throw new \RuntimeException("connect failed: $errstr ($errno)");
        }
        stream_set_timeout($sock, $this->timeout);

        try {
            $this->expect($sock, 220);
            $ehlo = $this->command($sock, 'EHLO tpt-transport', 250);

            if (stripos($ehlo, 'STARTTLS') !== false) {
                $this->command($sock, 'STARTTLS', 220);
                if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('TLS negotiation failed');
                }
                $this->command($sock, 'EHLO tpt-transport', 250);
            }

            if ($this->user !== '') {
                $this->command($sock, 'AUTH LOGIN', 334);
                $this->command($sock, base64_encode($this->user), 334);
                $this->command($sock, base64_encode($this->pass), 235);
            }

            $this->command($sock, 'MAIL FROM:<' . $this->from . '>', 250);
            $this->command($sock, 'RCPT TO:<' . $to . '>', 250);
            $this->command($sock, 'DATA', 354);

            fwrite($sock, $this->buildMessage($to, $subject, $body));
            $this->expect($sock, 250);
            $this->command($sock, 'QUIT', 221);
        } finally {
            fclose($sock);
        }
    }

    private function buildMessage(string $to, string $subject, string $body): string
    {
        $headers = [
            'From: ' . $this->from,
            'To: ' . $to,
            'Subject: ' . $subject,
            'Date: ' . date('r'),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
        ];

        // Dot-stuffing, then normalise line endings and terminate the DATA block
        $body = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $body));
        $body = str_replace("\n", "\r\n", $body);

        return implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.\r\n";
    }

    private function command($sock, string $line, int $expectedCode): string
    {
        fwrite($sock, $line . "\r\n");
        return $this->expect($sock, $expectedCode);
    }

    /**
     * Read a (possibly multi-line) SMTP reply and check its code.
     */
    private function expect($sock, int $expectedCode): string
    {
        $reply = '';
        do {
            $line = fgets($sock, 515);
            if ($line === false) {
                throw new \RuntimeException('connection closed or timed out');
            }
            $reply .= $line;
        } while (isset($line[3]) && $line[3] === '-');

        $code = (int) substr($reply, 0, 3);
        if ($code !== $expectedCode) {
            throw new \RuntimeException("expected $expectedCode, got: " . trim($reply));
        }
        return $reply;
    }
}
