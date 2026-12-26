<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * What the search finds once a Deploy switched to a release whose Schema takes something out of it, also while a
 * Publish of the release before is still running. NewReleaseSearchNginxTest shows that no visitor waits.
 */
final class NewReleaseSearchTest extends TestCase
{
    use NextRelease;
    use SearchPages;
    use Webspace;

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string FIRST_TITLE = 'Backstube Möwe – Brot & Kuchen';

    public function testTheFirstRequestOfANewReleaseBringsTheIndexUpToItsSchema(): void
    {
        self::assertSame(0, $this->publishTitle(self::HOME, self::FIRST_TITLE, 'Sommerfest'));
        self::assertSame(['/termine/brotbackkurs/'], $this->found('Sauerteig Grund'));

        $this->switchTo('next');
        $this->get('/kontakt/');

        self::assertSame([], $this->found('Sauerteig Grund'), 'The new Schema keeps that Field out of the search.');
        self::assertSame(['/'], $this->found('Sommerfest'));
        $version = $this->manifest()['version'];
        $this->get('/termine/');
        self::assertSame($version, $this->manifest()['version'], 'Once is enough.');

        touch("$this->site/pointers/00000003-" . self::RELEASE);
        $this->get('/termine/?again');
        self::assertSame(['/termine/brotbackkurs/'], $this->found('Sauerteig Grund'), 'After a rollback as well.');
    }

    public function testAPublishOfTheOlderReleaseDoesNotReplaceTheNewOnesIndex(): void
    {
        self::assertSame(0, $this->publishTitle(self::HOME, self::FIRST_TITLE, 'Sommerfest'));
        $older = $this->startPublish('unlocking', self::HOME, 'title', 'Sommerfest', 'Herbstmarkt');
        $this->switchTo('next');

        self::assertSame(0, proc_close($older));
        self::assertSame(['/'], $this->found('Sommerfest'), 'It left the index alone.');
        $this->get('/kontakt/');

        self::assertSame(['/'], $this->found('Herbstmarkt'), 'The live release took over what it published.');
        self::assertSame([], $this->found('Sauerteig Grund'));
        self::assertSame(2, $this->manifest()['seq']);
    }

    public function testAPublishOfTheOlderReleaseThatIsBuildingWhenTheNewOneGoesLiveStops(): void
    {
        self::assertSame(0, $this->publishTitle(self::HOME, self::FIRST_TITLE, 'Sommerfest'));
        $older = $this->startPublish('search-locked', self::HOME, 'title', 'Sommerfest', 'Herbstmarkt');
        $this->switchTo('next');
        $this->get('/kontakt/');

        self::assertSame(0, proc_close($older));
        self::assertSame(['/'], $this->found('Sommerfest'));
        $this->get('/kontakt/?next');
        self::assertSame(['/'], $this->found('Herbstmarkt'));
        self::assertSame([], $this->found('Sauerteig Grund'));
    }

    public function testAPublishOfTheOlderReleaseThatAlreadyWritesItsIndexIsFollowedByTheNewOnes(): void
    {
        $older = $this->startPublish('indexStarted', self::HOME, 'title', self::FIRST_TITLE, 'Herbstmarkt');
        $this->switchTo('next');

        self::assertSame(0, proc_close($older));
        $this->get('/kontakt/');
        self::assertSame(['/'], $this->found('Herbstmarkt'));
        self::assertSame([], $this->found('Sauerteig Grund'));
    }

    /** The search must never lead to a Page that is gone, and the older release can't build the new one's index. */
    public function testAPageTheOlderReleaseTookOfflineIsOutOfTheIndexAtOnce(): void
    {
        self::assertSame(0, $this->publishTitle(self::HOME, self::FIRST_TITLE, 'Sommerfest'));
        $older = $this->startPublish('locked', self::KONTAKT, '$status', 'listed', 'draft', waits: false);
        $this->switchTo('next');

        self::assertSame(0, proc_close($older));
        self::assertDirectoryDoesNotExist("$this->site/search/de", 'No index tells of the Page.');
        $this->get('/termine/');

        self::assertSame([], $this->found('Kontakt'));
        self::assertSame(['/'], $this->found('Sommerfest'));
    }

    /** @return array<mixed> */
    private function manifest(): array
    {
        return self::decode($this->read('search/de/manifest.json'));
    }
}
