<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache: a template lists the Pages of a Template with `$pages`, and
 * the cached list follows every Publish that touches one of them.
 */
#[Group('apache')]
final class ListingTest extends TestCase
{
    use ApacheWebspace {
        startServer as private startApache;
        tearDown as private tearDownWebspace;
    }

    private const string NOW = '2027-12-19T12:00:00Z';

    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string MARKT = 'pg_01JFQ9MARKT000000000000000';
    private const string FEST = 'pg_01JFQ9FEST0000000000000000';

    /** The Termine Page lists the offers that still run, by the day they end; no other `seite` Page lists any. */
    private const string LIST = <<<'PHP'
        <?php /** @var \Site\SeitePage $page */ /** @var \Leporello\Render\Listing $pages */ /** @var \Leporello\Render\Dates $dates */ ?>
        <?php file_put_contents(%s, $page->title->raw() . "\n", FILE_APPEND); ?>
        <h1 data-field="title"><?= $page->title ?></h1>
        <?php if ($page->title->raw() === 'Termine' || $page->title->raw() === 'Events'): ?>
        <ul>
        <?php foreach ($pages->of(\Site\AngebotPage::class) as $angebot): ?>
        <?php if (!$dates->hasPassed("{$angebot->gilt->bis}T24:00")): ?>
        <li><a href="<?= $angebot->url() ?>"><?= $angebot->title ?></a></li>
        <?php endif ?>
        <?php endforeach ?>
        </ul>
        <?php endif ?>

        PHP;

    /** Writes the list before the server's first request, since opcache keeps a template it compiled for two seconds. */
    private function startServer(): void
    {
        file_put_contents($this->release() . '/site/templates/seite.php', sprintf(self::LIST, var_export($this->rendersFile(), true)));
        $this->serverEnvironment = ['LEPORELLO_TEST_NOW' => self::NOW];
        $this->startApache();
    }

    public function testAListHoldsTheListedPagesOfItsTemplateInPathOrderInTheLanguageBeingRendered(): void
    {
        $this->create('cs_01JFQ8M3XK7T9V2B5N4R6W8Y01', self::MARKT, 'termine/markt', 'Wochenmarkt & mehr', '2028-10-30');
        $this->create('cs_01JFQ8M3XK7T9V2B5N4R6W8Y02', self::FEST, 'termine/fest', 'Hoffest', '2028-03-20', ['en' => ['title' => ['value' => 'Yard party', 'source' => self::source('Hoffest')]]]);
        $this->create('cs_01JFQ8M3XK7T9V2B5N4R6W8Y03', 'pg_01JFQ9ENTWVRF0000000000000', 'termine/entwurf', 'Entwurf', '2028-03-20', status: 'draft');
        $this->create('cs_01JFQ8M3XK7T9V2B5N4R6W8Y04', 'pg_01JFQ9STM00000000000000000', 'termine/still', 'Nur mit Link', '2028-03-20', status: 'unlisted');
        $this->publishNow('cs_01JFQ8M3XK7T9V2B5N4R6W8Y05', [['page' => self::TERMINE, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Events', 'source' => self::source('Termine')]]]);

        self::assertSame(['/termine/fest/ Hoffest', '/termine/markt/ Wochenmarkt &amp; mehr'], $this->listed('/termine/'));
        self::assertSame(['/en/termine/fest/ Yard party'], $this->listed('/en/termine/'), 'As in the menu, a Page without a Translation is not in an English list.');
    }

    public function testACachedListFollowsEachPublishThatCreatesChangesOrDeletesOneOfItsPages(): void
    {
        $this->get('/termine/');
        self::assertSame([], $this->listed('/termine/'));
        self::assertSame('cache/termine/index.html', $this->lastServed());

        $this->create('cs_01JFQ8M3XK7T9V2B5N4R6W8Y01', self::MARKT, 'termine/markt', 'Wochenmarkt', '2028-10-30');
        self::assertSame(['/termine/markt/ Wochenmarkt'], $this->listed('/termine/'));
        $this->get('/kontakt/');
        file_put_contents($this->rendersFile(), '');

        $this->publishNow('cs_01JFQ8M3XK7T9V2B5N4R6W8Y02', [
            ['page' => self::MARKT, 'field' => 'title', 'before' => 'Wochenmarkt', 'after' => 'Markt am Hafen'],
            ['page' => self::MARKT, 'field' => 'gilt', 'before' => ['von' => '2027-12-01', 'bis' => '2028-10-30'], 'after' => ['von' => '2027-12-01', 'bis' => '2028-02-01']],
        ]);

        self::assertSame('', file_get_contents($this->rendersFile()));
        self::assertSame(['/termine/markt/ Markt am Hafen'], $this->listed('/termine/'));
        self::assertSame('index.php', $this->lastServed(), 'Publish took the list out of the cache.');
        self::assertSame((int) strtotime('2028-02-01T23:00:00Z') . "\n", $this->read('cache/.wake'), 'The new end is the next wake-up.');
        self::assertSame(['/termine/markt/ Markt am Hafen'], $this->listed('/termine/'));
        self::assertSame('cache/termine/index.html', $this->lastServed());
        self::assertSame("Termine\n", file_get_contents($this->rendersFile()), 'Once, and Kontakt, which lists nothing, not at all.');
        $this->get('/kontakt/');
        self::assertSame('cache/kontakt/index.html', $this->lastServed());

        $this->publishNow('cs_01JFQ8M3XK7T9V2B5N4R6W8Y03', [
            ['page' => self::MARKT, 'field' => '$page', 'before' => json_decode($this->read('content/termine/markt/page.json')), 'after' => null],
            ['page' => self::MARKT, 'field' => '$path', 'before' => 'termine/markt', 'after' => null],
        ]);
        self::assertSame([], $this->listed('/termine/'));
    }

    public function testAskingForAClassThatIsNoTemplatesPageFailsWithTheFix(): void
    {
        file_put_contents($this->release() . '/site/templates/abschnitte.php', '<?php $pages->of(\Site\HeroSection::class);');

        self::assertSame(500, $this->get('/backstube/')['status']);
        self::assertStringContainsString('$pages->of() takes the class of a Template\'s Pages, such as \Site\TerminPage::class, not Site\HeroSection', $this->serverLog());
    }

    protected function tearDown(): void
    {
        @unlink($this->rendersFile());
        $this->tearDownWebspace();
    }

    private function rendersFile(): string
    {
        return "$this->site.renders";
    }

    /** @return list<string> each entry of the list at $path as `<url> <title>` */
    private function listed(string $path): array
    {
        $response = $this->get($path);
        self::assertSame(200, $response['status'], $this->serverLog());
        preg_match_all('~<li><a href="([^"]*)">([^<]*)</a></li>~', $response['body'], $found, PREG_SET_ORDER);

        return array_map(static fn (array $entry): string => "$entry[1] $entry[2]", $found);
    }

    /** @param array<string, mixed> $translations */
    private function create(string $id, string $page, string $path, string $title, string $until, array $translations = [], string $status = 'listed'): void
    {
        $this->publishNow($id, [
            ['page' => $page, 'field' => '$page', 'before' => null, 'after' => [
                'format' => 2, 'id' => $page, 'template' => 'angebot', 'status' => $status,
                'fields' => ['title' => $title, 'gilt' => ['von' => '2027-12-01', 'bis' => $until]],
            ] + ($translations === [] ? [] : ['translations' => $translations])],
            ['page' => $page, 'field' => '$path', 'before' => null, 'after' => $path],
        ]);
    }

    /** @param list<array<string, mixed>> $changes */
    private function publishNow(string $id, array $changes): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => $changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', $id], $this->serverEnvironment);
        self::assertSame(0, $exitCode, $stdout . $stderr);
    }

    /** The source hash of a string, as the spec defines it. */
    private static function source(string $value): string
    {
        return substr(hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
    }
}
