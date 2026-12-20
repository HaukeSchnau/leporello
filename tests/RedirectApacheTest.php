<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: an old URL has no file in the HTML cache, so `.htaccess` hands it to PHP, which redirects it. */
#[Group('apache')]
final class RedirectApacheTest extends TestCase
{
    use ApacheWebspace;
    use RedirectChanges;

    public function testAnOldUrlThatWasCachedRedirectsThroughPhpAfterAMove(): void
    {
        $this->get('/termine/brotbackkurs/');
        $this->get('/termine/brotbackkurs/');
        self::assertSame('cache/termine/brotbackkurs/index.html', $this->lastServed());

        $this->publish(self::move(self::TERMINE, 'termine', 'kurse'));

        foreach (['/termine/' => '/kurse/', '/termine/brotbackkurs/' => '/kurse/brotbackkurs/'] as $old => $new) {
            $response = $this->get($old);
            self::assertSame([301, $new], [$response['status'], $response['headers']['location'] ?? null], $old);
            self::assertSame('index.php', $this->lastServed());
        }
        self::assertSame(200, $this->get('/kurse/brotbackkurs/')['status']);
    }

    public function testTheOldEnglishUrlRedirectsThroughPhpAfterTheSlugChanges(): void
    {
        $this->publish(self::translateTermine());
        $this->get('/en/events/');
        $this->get('/en/events/');
        self::assertSame('cache/en/events/index.html', $this->lastServed());

        $this->publish([[self::TERMINE, '$slug', 'en', self::translation('events', 'termine'), self::translation('dates', 'termine')]]);

        $response = $this->get('/en/events/');
        self::assertSame([301, '/en/dates/'], [$response['status'], $response['headers']['location'] ?? null]);
        self::assertSame('index.php', $this->lastServed());
    }
}
