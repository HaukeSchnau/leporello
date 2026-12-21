<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the login throttle counts per client address, and a forwarded header names the client only
 * when the request comes from a proxy the config trusts. No proxy is trusted by default.
 */
final class TrustedProxyTest extends TestCase
{
    use SiteConfig;
    use Webspace;

    public function testAForwardedHeaderFromAnUntrustedPeerChangesNothing(): void
    {
        $this->failFiveTimes('203.0.113.7');

        $sixth = $this->logIn('sechs@backstube-moewe.test', '203.0.113.8');

        self::assertSame(429, $sixth['status'], 'The peer is the client, whatever the header says.');
    }

    public function testATrustedProxyNamesTheClient(): void
    {
        $this->configure(['trustedProxies' => ['127.0.0.1']]);
        $this->restartServer([]);
        $this->failFiveTimes('203.0.113.7');

        self::assertSame(429, $this->logIn('sechs@backstube-moewe.test', '203.0.113.7')['status']);
        self::assertSame(401, $this->logIn('sechs@backstube-moewe.test', '203.0.113.8')['status'], 'Another client behind the proxy is not throttled.');
        self::assertSame(401, $this->logIn('sieben@backstube-moewe.test', '198.51.100.1, 203.0.113.8')['status'], 'The client is the last address no trusted proxy added; the first was the client\'s to forge.');
        self::assertSame(429, $this->logIn('acht@backstube-moewe.test', '198.51.100.1, 203.0.113.7')['status']);
    }

    private function failFiveTimes(string $forwardedFor): void
    {
        for ($i = 1; $i <= 5; $i++) {
            self::assertSame(401, $this->logIn("niemand$i@backstube-moewe.test", $forwardedFor)['status']);
        }
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function logIn(string $email, string $forwardedFor): array
    {
        return $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json', 'X-Forwarded-For' => $forwardedFor], (string) json_encode(['email' => $email, 'password' => 'Ein falsches Passwort']));
    }
}
