<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 behind PHP-FPM: whoever publishes in the panel hears that it is online before the search index is built, which takes most of a Publish. */
#[Group('nginx')]
final class PublishAnswerNginxTest extends TestCase
{
    use FirstAdmin;
    use PanelClient;
    use SearchPages;
    use SecondFactorLogin;
    use NginxWebspace {
        startServer as private startNginx;
        setUp as private setUpWebspace;
    }

    private const string KURS_URL = '/termine/brotbackkurs/';
    private const string MANIFEST = 'search/de/manifest.json';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    private function startServer(): void
    {
        // Far longer than the answers take on a busy machine.
        $this->serverEnvironment = ['LEPORELLO_TEST_PAUSE_AT' => 'indexWritten:8'];
        $this->startNginx();
    }

    public function testThePublishAndTheNextAutosaveAreAnsweredWhileTheIndexIsStillBuilt(): void
    {
        $this->publishAsAnna(['title' => 'Sommerfest am Hafen']);
        self::assertSame(200, $this->autosave(0, ['raum' => 'Keller'])['status']);

        self::assertNotSame(1, $this->seq(), 'Nobody waited for the index.');
        self::assertStringContainsString('Sommerfest am Hafen', $this->get(self::KURS_URL)['body']);
        for ($until = microtime(true) + 60; $this->seq() !== 1 && microtime(true) < $until; usleep(50_000));
        self::assertSame([self::KURS_URL], array_column($this->search('Sommerfest')['hits'], 'url'), $this->serverLog());
    }

    /** The entry of the Change log the search knows. */
    private function seq(): mixed
    {
        return is_file("$this->site/" . self::MANIFEST) ? self::decode($this->read(self::MANIFEST))['seq'] : null;
    }
}
