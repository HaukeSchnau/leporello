<?php

declare(strict_types=1);

namespace Leporello\Mail;

use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The Site's outgoing mail: through the mailbox the config names, with the password from
 * `storage/smtp.json`, and no more mails an hour than the config's limit, which stays below the
 * host's own cap so the mailbox is never blocked.
 */
final readonly class Mailer
{
    private const string PASSWORD_FILE = 'smtp.json';

    private function __construct(
        private ?Smtp $smtp,
        private int $perHour,
        private string $passwordFile,
        private string $sentFile,
    ) {}

    public static function of(SiteFiles $site): self
    {
        $config = $site->config();

        return new self($config->smtp, $config->mailsPerHour, $site->storagePath(self::PASSWORD_FILE), $site->storage('mail') . '/sent.json');
    }

    /**
     * Keeps the mailbox's password where only the Site reads it: `storage/`, which the web root
     * denies, readable by the Site's own user alone.
     */
    public static function storePassword(SiteFiles $site, string $password): string
    {
        $file = $site->storagePath(self::PASSWORD_FILE);
        $temp = $site->storage('tmp') . '/' . bin2hex(random_bytes(8));
        // Private before the password is in it, so it is never readable by others, not even briefly.
        if (!touch($temp) || !chmod($temp, 0600) || file_put_contents($temp, json_encode(['password' => $password], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false || !rename($temp, $file)) {
            @unlink($temp);
            throw new \RuntimeException('Could not store the SMTP password.');
        }

        return 'storage/' . self::PASSWORD_FILE;
    }

    /** @throws MailError */
    public function send(Message $message): void
    {
        if ($this->smtp === null) {
            throw new MailError('The config names no SMTP mailbox.');
        }
        $stored = json_decode((string) @file_get_contents($this->passwordFile));
        $password = $stored instanceof \stdClass ? $stored->password ?? null : null;
        if (!is_string($password)) {
            throw new MailError('No SMTP password is stored. Set it with leporello smtp:password.');
        }
        $this->count();
        SmtpClient::send($this->smtp, $password, $message, TestHooks::smtpCa());
    }

    /**
     * Sends $message once the answer is out where PHP-FPM allows it, and at the end of the process
     * elsewhere. A failure reaches the error log, never the answer.
     */
    public function sendAfterTheAnswer(Message $message): void
    {
        register_shutdown_function(function () use ($message): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                $this->send($message);
            } catch (\Throwable $e) {
                error_log("Leporello: a mail did not go out: {$e->getMessage()}");
            }
        });
    }

    /** Counts the mail against the hourly limit before it goes out, so parallel sends cannot pass it. */
    private function count(): void
    {
        $handle = fopen($this->sentFile, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('Could not lock the mail counter.');
        }
        try {
            $now = TestHooks::time();
            $times = json_decode((string) stream_get_contents($handle), true);
            $recent = array_values(array_filter(is_array($times) ? $times : [], static fn (mixed $time): bool => is_int($time) && $time > $now - 3600));
            if (count($recent) >= $this->perHour) {
                throw new MailError("The Site sent $this->perHour mails in the last hour, as many as the config allows.");
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode([...$recent, $now]));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
