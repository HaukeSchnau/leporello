<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: a cached Page that shows another Page's title, or a file's, follows a Publish that changes it. */
#[Group('apache')]
final class ShownPagesCacheTest extends TestCase
{
    use ApacheWebspace {
        startServer as private startApache;
    }

    private const string FEST = 'pg_01JFQ9FEST0000000000000000';
    private const string PDF = 'md_01JFQD00000000000000000000';
    private const string IMAGE = 'md_01JFQB00000000000000000000';

    private const string TITLES = 'implode(", ", array_map(static fn (\Leporello\Render\PageView $page): string => (string) $page->title(), %s))';

    /** Writes the Pages and templates before the server's first request, since opcache keeps a template it compiled for two seconds. */
    private function startServer(): void
    {
        $this->page('termine/fest', self::FEST, 'Fest', 'seite');
        $this->page('termine/fest/anfahrt', 'pg_01JFQ9ANFAHRT0000000000000', 'Anfahrt', 'angebot');
        foreach ([
            // Termine lists its children, the course its siblings and its link's target, and Anfahrt what is above it.
            'seite' => '<p>Kinder: <?= ' . sprintf(self::TITLES, '$page->children()') . ' ?>.</p>',
            'termin' => '<p>Neben: <?= ' . sprintf(self::TITLES, '$page->siblings()') . ' ?>.</p><p>Bild: <?= $page->bild->caption() ?>.</p>',
            'angebot' => '<p>Eltern: <?= $page->parent()?->title() ?>.</p><p>Pfad: <?= ' . sprintf(self::TITLES, '$page->ancestors()') . ' ?>.</p>',
            'abschnitte' => '<?php foreach ($page->inhalt as $section): ?><?= $section ?><?php endforeach ?>',
        ] as $name => $php) {
            file_put_contents($this->release() . "/site/templates/$name.php", $php);
        }
        file_put_contents($this->release() . '/site/embeds/hinweis.php', '<p>Ziel: <?= $embed->ziel->target()?->title() ?>.</p>');
        $this->startApache();
    }

    /** @return iterable<string, array{string, string}> the cached path and what it shows, with %s for the title of the Page that changes */
    public static function pagesThatShowAnother(): iterable
    {
        yield 'its children' => ['/termine/', 'Kinder: Brotbackkurs, %s.'];
        yield 'its siblings' => ['/termine/brotbackkurs/', 'Neben: Brotbackkurs, %s.'];
        yield 'its parent' => ['/termine/fest/anfahrt/', 'Eltern: %s.'];
        yield 'the Pages above it' => ['/termine/fest/anfahrt/', 'Pfad: Termine, %s.'];
        yield 'the target of a link' => ['/backstube/', 'Ziel: %s.'];
    }

    #[DataProvider('pagesThatShowAnother')]
    public function testACachedPageFollowsTheTitleOfAPageItShowsAndTheRestStaysCached(string $path, string $shows): void
    {
        $this->linkTheBackstubeTo(self::FEST);
        $this->assertCached($path, sprintf($shows, 'Fest'));
        $this->assertCached('/kontakt/', 'Kinder: .');

        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y02', [['page' => self::FEST, 'field' => 'title', 'before' => 'Fest', 'after' => 'Hoffest']]);

        $this->get('/kontakt/');
        self::assertSame('cache/kontakt/index.html', $this->lastServed(), 'Kontakt shows none of them.');
        $this->assertCached($path, sprintf($shows, 'Hoffest'));
    }

    public function testACachedPageFollowsTheTitleAndCaptionOfAFileItShows(): void
    {
        $this->linkTheBackstubeTo(self::PDF);
        $this->assertCached('/backstube/', 'Ziel: Preisliste.');
        $this->assertCached('/termine/brotbackkurs/', 'Bild: .');

        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y02', [
            ['page' => self::PDF, 'field' => 'title', 'before' => 'Preisliste', 'after' => 'Preise 2028'],
            ['page' => self::IMAGE, 'field' => 'caption', 'before' => null, 'after' => 'Frisch aus dem Ofen'],
        ]);

        $this->assertCached('/backstube/', 'Ziel: Preise 2028.');
        $this->assertCached('/termine/brotbackkurs/', 'Bild: Frisch aus dem Ofen.');
    }

    /** What a first visitor gets, and the next one from the cache. */
    private function assertCached(string $path, string $shows): void
    {
        foreach (['first', 'next'] as $visitor) {
            $response = $this->get($path);
            self::assertSame(200, $response['status'], $this->serverLog());
            self::assertStringContainsString("<p>$shows</p>", $response['body'], "the $visitor visitor of $path");
        }
        self::assertSame("cache{$path}index.html", $this->lastServed());
    }

    /** Points the notice inside the Backstube's text at $target. */
    private function linkTheBackstubeTo(string $target): void
    {
        $file = "$this->site/content/backstube/page.json";
        file_put_contents($file, str_replace('"ziel": null', "\"ziel\": \"$target\"", (string) file_get_contents($file)));
    }

    private function page(string $path, string $id, string $title, string $template): void
    {
        mkdir("$this->site/content/$path");
        file_put_contents("$this->site/content/$path/page.json", json_encode(['format' => 1, 'id' => $id, 'template' => $template, 'status' => 'listed', 'fields' => ['title' => $title]], JSON_THROW_ON_ERROR));
    }

    /** @param list<array<string, mixed>> $changes */
    private function publish(string $id, array $changes): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'editing', 'format' => 1, 'author' => 'user:anna', 'changes' => $changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout . $stderr);
    }
}
