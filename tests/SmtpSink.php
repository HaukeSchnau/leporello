<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * The client's mailbox, played by tests/fixtures/hosts/smtp-server.php on a loopback port: the Site's
 * config points at it, its password sits in `storage/`, and the Site trusts its certificate through
 * `LEPORELLO_TEST_SMTP_CA`. Nothing leaves the machine. Needs Webspace and SiteConfig.
 */
trait SmtpSink
{
    private const string MAILBOX_USER = 'website@backstube-moewe.test';
    private const string MAILBOX_PASSWORD = 'Postfach-Passwort 1';

    /** @var resource|null */
    private $mailboxServer = null;

    private string $mailbox;

    /**
     * Starts the mailbox and serves the Site from a fresh server that sends to it.
     *
     * @param 'starttls'|'tls'|'plain' $mode
     * @param bool $trusted whether the Site trusts the mailbox's certificate
     */
    private function startMailbox(string $mode = 'starttls', bool $trusted = true): void
    {
        $this->mailbox = "$this->site.mailbox";
        mkdir($this->mailbox);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        Assert::assertIsResource($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $log = "$this->mailbox/server.log";
        $server = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/hosts/smtp-server.php', $address, $mode, $this->mailbox, self::MAILBOX_USER, self::MAILBOX_PASSWORD],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
        );
        Assert::assertIsResource($server);
        $this->mailboxServer = $server;
        $deadline = microtime(true) + 10;
        while (!is_file("$this->mailbox/ca.pem")) {
            Assert::assertLessThan($deadline, microtime(true), 'The mailbox did not start: ' . @file_get_contents($log));
            usleep(20_000);
        }

        [$host, $port] = explode(':', $address);
        $this->configure(['smtp' => ['host' => $host, 'port' => (int) $port, 'user' => self::MAILBOX_USER, 'from' => self::MAILBOX_USER, 'encryption' => $mode === 'tls' ? 'tls' : 'starttls']]);
        [$exitCode, $stdout] = $this->leporello(['smtp:password'], ['LEPORELLO_SMTP_PASSWORD' => self::MAILBOX_PASSWORD]);
        Assert::assertSame(0, $exitCode, $stdout);
        // Every later process inherits it, the restarted servers included.
        putenv('LEPORELLO_TEST_SMTP_CA=' . ($trusted ? "$this->mailbox/ca.pem" : ''));
        $this->restartServer([]);
    }

    private function stopMailbox(): void
    {
        putenv('LEPORELLO_TEST_SMTP_CA');
        if ($this->mailboxServer !== null) {
            proc_terminate($this->mailboxServer);
            proc_close($this->mailboxServer);
            $this->mailboxServer = null;
            self::removeTree($this->mailbox);
        }
    }

    /**
     * The mails the mailbox took, oldest first, once there are $count of them. The Site may send after
     * it answered, so this waits a little.
     *
     * @return list<array{from: mixed, to: mixed, headers: array<string, string>, body: string}> from and to as the envelope named them
     */
    private function mails(int $count): array
    {
        $deadline = microtime(true) + 10;
        while (count(glob("$this->mailbox/*.json") ?: []) < $count && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $mails = [];
        for ($n = 1; is_file("$this->mailbox/$n.json"); $n++) {
            $mail = json_decode((string) file_get_contents("$this->mailbox/$n.json"), true, flags: JSON_THROW_ON_ERROR);
            Assert::assertIsArray($mail);
            Assert::assertIsString($mail['data']);
            [$head, $body] = explode("\r\n\r\n", $mail['data'], 2) + [1 => ''];
            $headers = [];
            foreach (explode("\r\n", (string) preg_replace('/\r\n[ \t]+/', ' ', $head)) as $line) {
                [$name, $value] = explode(':', $line, 2) + [1 => ''];
                $headers[strtolower($name)] = trim($value);
            }
            $mails[] = ['from' => $mail['from'], 'to' => $mail['to'], 'headers' => $headers, 'body' => quoted_printable_decode($body)];
        }
        Assert::assertCount($count, $mails, 'The mailbox log: ' . @file_get_contents("$this->mailbox/server.log") . "\nThe Site's log: " . $this->serverLog());

        return $mails;
    }

    /** That nothing reached the mailbox, after giving a late send the time to arrive. */
    private function assertNoMail(): void
    {
        usleep(500_000);
        Assert::assertSame([], glob("$this->mailbox/*.json") ?: [], 'The mailbox got mail.');
    }
}
