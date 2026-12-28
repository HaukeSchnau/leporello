<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the doctor check on a server that runs no `.htaccess` in front of PHP, as nginx does. PHP's own
 * server stands in for it, with workers enough to answer the probes while the check runs.
 */
final class DoctorWithoutHtaccessTest extends TestCase
{
    use FirstAdmin;
    use SecondFactorLogin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';

    public function testNothingStaysUnclearBecauseThereIsNoHtaccess(): void
    {
        $this->setUpWebspace();
        $this->restartServer(['PHP_CLI_SERVER_WORKERS' => '4']);
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD], JSON_THROW_ON_ERROR));
        $csrf = self::decode($login['body'])['csrf'] ?? null;
        self::assertIsString($csrf);

        $response = $this->request('POST', '/panel/api/doctor', ['Cookie' => explode(';', $login['headers']['set-cookie'])[0], 'X-Leporello-Csrf' => $csrf]);

        self::assertSame(200, $response['status'], $response['body']);
        $checks = self::decode($response['body'])['checks'] ?? null;
        self::assertIsArray($checks);
        self::assertSame([], array_filter($checks, static fn (mixed $check): bool => !is_array($check) || $check['ok'] === null), 'Every check has an answer.');
        foreach (['cache', 'time', 'apacheZone'] as $name) {
            self::assertSame(['ok' => true, 'servedBy' => 'php'], $checks[$name], $name);
        }
    }
}
