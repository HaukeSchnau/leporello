<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 behind PHP-FPM, which sends an answer before a request is done: nobody waits for the index of a new release. */
#[Group('nginx')]
final class NewReleaseSearchNginxTest extends TestCase
{
    use NextRelease;
    use SearchPages;
    use NginxWebspace {
        startServer as private startNginx;
    }

    private const float PAUSE = 2.5;

    private function startServer(): void
    {
        $this->serverEnvironment = ['LEPORELLO_TEST_PAUSE_AT' => 'indexStarted:' . self::PAUSE];
        $this->startNginx();
    }

    public function testVisitorsGetTheirPagesWhileTheIndexOfANewReleaseIsBuilt(): void
    {
        $this->awaitIndexOf(self::RELEASE);
        self::assertSame(['/termine/brotbackkurs/'], $this->found('Sauerteig Grund'));
        $this->switchTo('next');

        $started = microtime(true);
        foreach (['/kontakt/', '/termine/', '/backstube/', '/', '/termine/brotbackkurs/', '/?again'] as $path) {
            self::assertSame(200, $this->get($path)['status'], $this->serverLog());
        }
        self::assertLessThan(self::PAUSE, microtime(true) - $started, 'Six visitors and four workers: the build kept one of them.');
        self::assertStringNotContainsString("next\n", $this->read('storage/search/release'), 'It is still being built.');

        $this->awaitIndexOf('next');
        self::assertSame([], $this->found('Sauerteig Grund'));
        self::assertSame(['/kontakt/'], $this->found('Kontakt'));
    }

    private function awaitIndexOf(string $release): void
    {
        for ($until = microtime(true) + 20; microtime(true) < $until; usleep(50_000)) {
            if (@file_get_contents("$this->site/storage/search/release") === "$release\n") {
                return;
            }
        }
        self::fail("No index of the release $release:\n" . $this->serverLog());
    }
}
