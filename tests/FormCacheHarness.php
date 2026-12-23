<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * The starter Site on a web server in front of PHP-FPM, where only a Page without a form ever
 * comes from the cache. Needs FpmWebspace through ApacheWebspace or NginxWebspace, and FormVisitor.
 */
trait FormCacheHarness
{
    private function assertAPageWithAFormAlwaysReachesPhp(): void
    {
        $kontakt = 'se_01MACDHR2T47RA0VJ0VT8G076K';
        $form = [];
        for ($visit = 0; $visit < 3; $visit++) {
            $page = $this->get('/');
            Assert::assertSame('index.php', $this->lastServed(), 'The home Page holds the kontakt form, so PHP answers every visit.');
            Assert::assertSame('no-store', $page['headers']['cache-control']);
            $form = self::hiddenInputs($page['body'], $kontakt);
        }
        Assert::assertFileDoesNotExist("$this->site/cache/index.html");

        $this->get('/termine/');
        Assert::assertSame('index.php', $this->lastServed());
        $this->get('/termine/');
        Assert::assertSame('cache/termine/index.html', $this->lastServed(), 'A Page without a form is still cached.');

        // The visitor takes longer than the minimum fill time, on the server's own clock.
        sleep(3);
        $sent = $this->sendForm('/', $form + ['name' => 'Ben Krause', 'email' => 'ben@example.org', 'nachricht' => 'Gibt es Dinkelbrot?']);
        Assert::assertSame('index.php', $this->lastServed());
        Assert::assertSame(200, $sent['status'], $sent['body'] . $this->serverLog());
        Assert::assertStringContainsString('Vielen Dank! Die Nachricht ist angekommen.', $sent['body']);
        Assert::assertCount(1, $this->submissions('kontakt'));
        Assert::assertFileDoesNotExist("$this->site/cache/index.html");
    }
}
