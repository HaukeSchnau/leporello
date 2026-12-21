<?php

declare(strict_types=1);

namespace Leporello\Mail;

/**
 * Just enough SMTP to hand one mail to the client's mailbox: TLS before anything else, with the
 * certificate checked against the mailbox's host name, then AUTH, then the mail. The password never
 * travels unencrypted, so a mailbox that offers no STARTTLS gets nothing.
 */
final class SmtpClient
{
    private const int TIMEOUT_SECONDS = 15;
    private const int TLS = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    /** @var resource */
    private $socket;

    /** @param resource $socket */
    private function __construct($socket)
    {
        $this->socket = $socket;
    }

    /**
     * @param ?string $caFile the certificates to trust in place of the system's
     * @throws MailError
     */
    public static function send(Smtp $smtp, string $password, Message $message, ?string $caFile): void
    {
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $smtp->host,
            'allow_self_signed' => false,
            'crypto_method' => self::TLS,
            ...($caFile === null ? [] : ['cafile' => $caFile]),
        ]]);
        $host = str_contains($smtp->host, ':') ? "[$smtp->host]" : $smtp->host;
        $scheme = $smtp->encryption === 'tls' ? 'tls' : 'tcp';
        $socket = @stream_socket_client("$scheme://$host:$smtp->port", $errorCode, $error, self::TIMEOUT_SECONDS, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new MailError("Could not reach the mailbox at $smtp->host:$smtp->port: $error");
        }
        stream_set_timeout($socket, self::TIMEOUT_SECONDS);
        $client = new self($socket);
        try {
            $client->deliver($smtp, $password, $message);
        } finally {
            fclose($socket);
        }
    }

    private function deliver(Smtp $smtp, string $password, Message $message): void
    {
        $this->expect(220);
        $name = substr($smtp->from, (int) strrpos($smtp->from, '@') + 1);
        $extensions = $this->command("EHLO $name", 250);
        if ($smtp->encryption === 'starttls') {
            if (preg_match('/^STARTTLS\b/mi', $extensions) !== 1) {
                throw new MailError("The mailbox at $smtp->host offers no STARTTLS, so it gets no password.");
            }
            $this->command('STARTTLS', 220);
            if (@stream_socket_enable_crypto($this->socket, true, self::TLS) !== true) {
                throw new MailError("The TLS handshake with $smtp->host failed, or its certificate is not trusted.");
            }
            $extensions = $this->command("EHLO $name", 250);
        }
        if (preg_match('/^AUTH\b(.*)$/mi', $extensions, $match) !== 1) {
            throw new MailError("The mailbox at $smtp->host offers no AUTH.");
        }
        $mechanisms = preg_split('/\s+/', strtoupper(trim($match[1]))) ?: [];
        if (in_array('PLAIN', $mechanisms, true)) {
            $this->command('AUTH PLAIN ' . base64_encode("\0$smtp->user\0$password"), 235);
        } elseif (in_array('LOGIN', $mechanisms, true)) {
            $this->command('AUTH LOGIN', 334);
            $this->command(base64_encode($smtp->user), 334);
            $this->command(base64_encode($password), 235);
        } else {
            throw new MailError("The mailbox at $smtp->host offers neither AUTH PLAIN nor AUTH LOGIN.");
        }
        $this->command("MAIL FROM:<$smtp->from>", 250);
        $this->command("RCPT TO:<$message->to>", 250, 251);
        $this->command('DATA', 354);
        // A line that starts with a dot gets a second one, so no line of the mail ends it early.
        $data = (string) preg_replace('/^\./m', '..', $message->toMime($smtp->from));
        $this->write($data . ".\r\n");
        $this->expect(250);
        $this->write("QUIT\r\n");
    }

    /** @return string the reply's text, one line per line of the reply */
    private function command(string $line, int ...$codes): string
    {
        $this->write("$line\r\n");

        return $this->expect(...$codes);
    }

    private function write(string $bytes): void
    {
        if (@fwrite($this->socket, $bytes) !== strlen($bytes)) {
            throw new MailError('The mailbox closed the connection.');
        }
    }

    /** @return string the reply's text */
    private function expect(int ...$codes): string
    {
        $text = '';
        do {
            $line = fgets($this->socket, 4096);
            if ($line === false) {
                throw new MailError(stream_get_meta_data($this->socket)['timed_out'] ? 'The mailbox did not answer in time.' : 'The mailbox closed the connection.');
            }
            $text .= substr(rtrim($line, "\r\n"), 4) . "\n";
        } while (($line[3] ?? ' ') === '-');
        $code = (int) substr($line, 0, 3);
        if (!in_array($code, $codes, true)) {
            // The reply names the mailbox's reason, never the password, which only a 334 prompt answers.
            throw new MailError("The mailbox answered $code: " . trim($text));
        }

        return $text;
    }
}
