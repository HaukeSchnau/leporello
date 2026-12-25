<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: a Page's Sections, list items and Field values of every core type, rendered through
 * their templates over HTTP. The Page at `/backstube/` holds a hero, an oeffnungszeiten and a text
 * Section, in that order.
 */
final class SectionRenderTest extends TestCase
{
    use Webspace;

    private const string PAGE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HER = 'se_01JFQA0HER0000000000000000';
    private const string ZTS = 'se_01JFQA0ZTS0000000000000000';
    private const string TXT = 'se_01JFQA0TXT0000000000000000';
    /** The hero's image, in the fixture's media library with the alt text "Ein Laib Brot". */
    private const string IMAGE = 'md_01JFQB00000000000000000000';
    private const string MASTER = '/media/' . self::IMAGE . '/06d0819da0373ed5.jpg';
    private const string FIRST = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';

    public function testAPageWithThreeSectionsRendersThemInTheirOrderEachMarkedWithTypeVariantAndTone(): void
    {
        self::assertSame([
            '<section id="' . self::HER . '" class="hero" data-variant="geteilt" data-tone="dunkel">',
            '<section id="' . self::ZTS . '" class="oeffnungszeiten" data-variant="tabelle" data-tone="hell">',
            '<section id="' . self::TXT . '" class="text" data-variant="normal" data-tone="hell">',
        ], $this->sections($this->get('/backstube/')['body']));

        $this->publish([
            [self::PAGE, 'inhalt/$order', 'de', [self::HER, self::ZTS, self::TXT], [self::TXT, self::HER, self::ZTS]],
            [self::PAGE, 'inhalt/' . self::HER . '/$variant', 'de', 'geteilt', 'schlicht'],
        ]);

        self::assertSame([
            '<section id="' . self::TXT . '" class="text" data-variant="normal" data-tone="hell">',
            '<section id="' . self::HER . '" class="hero" data-variant="schlicht" data-tone="dunkel">',
            '<section id="' . self::ZTS . '" class="oeffnungszeiten" data-variant="tabelle" data-tone="hell">',
        ], $this->sections($this->get('/backstube/')['body']));
    }

    public function testALinkToASectionLeadsToItInEachLanguageWhereverItMovesAndWhateverItIsCalled(): void
    {
        $kurs = 'pg_01JFQ9BR0T0000000000000000';
        file_put_contents($this->release() . '/site/templates/termin.php', '<?php /** @var \Site\TerminPage $page */ ?><a href="<?= $page->anmeldung ?>">Zeiten</a>');
        $this->publish([
            [$kurs, 'anmeldung', 'de', 'mailto:kurse@example.org', self::PAGE . '#' . self::ZTS],
            [$kurs, 'title', 'en', null, self::translation('Bread class', 'Brotbackkurs')],
            [self::PAGE, '$slug', 'en', null, self::translation('bakery', 'backstube')],
            [self::PAGE, 'inhalt/$order', 'de', [self::HER, self::ZTS, self::TXT], [self::TXT, self::HER, self::ZTS]],
            [self::PAGE, 'inhalt/' . self::ZTS . '/titel', 'de', 'Öffnungszeiten', 'Wann wir da sind'],
        ]);

        self::assertStringContainsString('href="/backstube/#' . self::ZTS . '"', $this->get('/termine/brotbackkurs/')['body']);
        self::assertStringContainsString('href="/en/bakery/#' . self::ZTS . '"', $this->get('/en/termine/brotbackkurs/')['body']);
        foreach (['/backstube/', '/en/bakery/'] as $path) {
            self::assertSame(1, substr_count($this->get($path)['body'], 'id="' . self::ZTS . '"'), $path);
        }
    }

    public function testAHiddenSectionIsNotRendered(): void
    {
        $file = "$this->site/content/backstube/page.json";
        file_put_contents($file, str_replace('"type": "oeffnungszeiten",', '"type": "oeffnungszeiten", "hidden": true,', $this->read('content/backstube/page.json')));

        $body = $this->get('/backstube/')['body'];

        self::assertSame([
            '<section id="' . self::HER . '" class="hero" data-variant="geteilt" data-tone="dunkel">',
            '<section id="' . self::TXT . '" class="text" data-variant="normal" data-tone="hell">',
        ], $this->sections($body));
        self::assertStringNotContainsString('Mo–Fr', $body);
    }

    public function testSectionFieldsListItemsAndEmbedsRenderWithTheirFieldPaths(): void
    {
        $body = $this->get('/backstube/')['body'];

        self::assertStringContainsString('<h2 data-field="inhalt/' . self::HER . '/titel">Brot vom Hafen</h2>', $body);
        self::assertStringContainsString('<h2 data-field="inhalt/' . self::ZTS . '/titel">Öffnungszeiten</h2>', $body);
        self::assertStringContainsString('<dt data-field="inhalt/' . self::ZTS . '/zeiten/it_01JFQA0Z1T0000000000000000/tage">Mo–Fr</dt><dd>7–18 Uhr</dd>', $body);
        self::assertStringContainsString('<dt data-field="inhalt/' . self::ZTS . '/zeiten/it_01JFQA0Z2T0000000000000000/tage">So</dt><dd>geschlossen</dd>', $body);
        self::assertStringContainsString('<div data-field="inhalt/' . self::TXT . '/text"><h2 id="unser-brot">Unser Brot</h2>', $body);
        self::assertStringContainsString('<aside class="hinweis"><p data-field="inhalt/' . self::TXT . '/text/em_01JFQA0H1NWE1S000000000000/text">Montags backen wir nur Brot.</p></aside>', $body);
        self::assertStringContainsString('<p>Mit <strong>Sauerteig</strong></p></div>', $body);
    }

    public function testEnglishSectionFieldsShowTheirTranslationAndTheRestShowsTheGerman(): void
    {
        $this->publish([
            [self::PAGE, '$slug', 'en', null, self::translation('bakery', 'backstube')],
            [self::PAGE, 'inhalt/' . self::HER . '/titel', 'en', null, self::translation('Bread from the harbour', 'Brot vom Hafen')],
            [self::PAGE, 'inhalt/' . self::ZTS . '/zeiten/it_01JFQA0Z1T0000000000000000/tage', 'en', null, self::translation('Mon–Fri', 'Mo–Fr')],
        ]);

        $body = $this->get('/en/bakery/')['body'];

        self::assertStringContainsString('<html lang="en">', $body);
        self::assertStringContainsString('<h2 data-field="inhalt/' . self::HER . '/titel">Bread from the harbour</h2>', $body);
        self::assertStringContainsString('/tage">Mon–Fri</dt>', $body);
        self::assertStringContainsString('<h2 data-field="inhalt/' . self::ZTS . '/titel">Öffnungszeiten</h2>', $body);
        self::assertStringContainsString('<h2 data-field="inhalt/' . self::HER . '/titel">Brot vom Hafen</h2>', $this->get('/backstube/')['body']);
    }

    public function testASectionsImageRendersAsAPictureWithItsAltTextInThePagesLanguage(): void
    {
        $this->publish([
            [self::PAGE, '$slug', 'en', null, self::translation('bakery', 'backstube')],
            [self::IMAGE, 'alt', 'en', null, self::translation('A loaf of bread', 'Ein Laib Brot')],
        ]);
        $picture = static fn (string $alt): string => '<picture style="display:contents"><img src="' . self::MASTER . "\" width=\"12\" height=\"8\" alt=\"$alt\" loading=\"lazy\"></picture>";

        self::assertStringContainsString($picture('Ein Laib Brot'), $this->get('/backstube/')['body']);
        self::assertStringContainsString($picture('A loaf of bread'), $this->get('/en/bakery/')['body']);
    }

    public function testATemplateMayWriteItsOwnImageMarkupFromTheUrlAltTextAndSize(): void
    {
        file_put_contents($this->release() . '/site/sections/hero.php', <<<'PHP'
            <?php /** @var \Site\HeroSection $section */ ?>
            <img src="<?= $section->bild ?>" alt="<?= $section->bild->alt() ?>" width="<?= $section->bild->width() ?>" height="<?= $section->bild->height() ?>">
            PHP);
        $this->publish([
            [self::PAGE, '$slug', 'en', null, self::translation('bakery', 'backstube')],
            [self::IMAGE, 'alt', 'en', null, self::translation('A loaf of bread', 'Ein Laib Brot')],
        ]);

        self::assertStringContainsString('<img src="' . self::MASTER . '" alt="Ein Laib Brot" width="12" height="8">', $this->get('/backstube/')['body']);
        self::assertStringContainsString('<img src="' . self::MASTER . '" alt="A loaf of bread" width="12" height="8">', $this->get('/en/bakery/')['body']);
    }

    public function testFieldsOfEveryCoreTypeRenderAsTheirValues(): void
    {
        $body = $this->get('/termine/brotbackkurs/')['body'];

        self::assertStringContainsString('<dd data-field="einlass">09:45 Uhr</dd>', $body);
        self::assertStringContainsString('<dt>Preis</dt><dd>49,50 €</dd>', $body);
        self::assertStringContainsString('<dt>Plätze</dt><dd>12</dd>', $body);
        self::assertStringContainsString('<dd class="kategorie-kurs">Kurs</dd>', $body);
        self::assertStringContainsString('<dt>Status</dt><dd>Plätze frei</dd>', $body);
        self::assertStringContainsString('<a href="tel:+49 4298 123456">+49 4298 123456</a>', $body);
        self::assertStringContainsString('<a href="mailto:kurse@example.org">kurse@example.org</a>', $body);

        $this->publish([
            ['pg_01JFQ9BR0T0000000000000000', 'preis', 'de', 49.5, null],
            ['pg_01JFQ9BR0T0000000000000000', 'plaetze', 'de', 12, null],
            ['pg_01JFQ9BR0T0000000000000000', 'kategorie', 'de', 'kurs', null],
            ['pg_01JFQ9BR0T0000000000000000', 'ausgebucht', 'de', false, true],
        ]);
        $body = $this->get('/termine/brotbackkurs/')['body'];

        self::assertStringContainsString('<dt>Preis</dt><dd>frei</dd>', $body);
        self::assertStringContainsString('<dt>Plätze</dt><dd>unbegrenzt</dd>', $body);
        self::assertStringContainsString('<dd class="kategorie-"></dd>', $body);
        self::assertStringContainsString('<dt>Status</dt><dd>ausgebucht</dd>', $body);
    }

    /** @return list<string> the opening tag of each Section, in order */
    private function sections(string $html): array
    {
        preg_match_all('~<section[^>]*>~', $html, $tags);

        return $tags[0];
    }

    /** @return array{value: mixed, source: string} */
    private static function translation(mixed $value, string $german): array
    {
        return ['value' => $value, 'source' => substr(hash('sha256', json_encode($german, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16)];
    }

    /** @param list<array{string, string, ?string, mixed, mixed}> $changes page, field, lang, before and after */
    private function publish(array $changes): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/" . self::FIRST . '.json', json_encode([
            'id' => self::FIRST,
            'status' => 'editing',
            'format' => 2,
            'author' => 'user:anna',
            'changes' => array_map(static fn (array $change) => ['page' => $change[0], 'field' => $change[1]]
                + ($change[2] === null ? [] : ['lang' => $change[2]])
                + ['before' => $change[3], 'after' => $change[4]], $changes),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);
        self::assertSame(0, $exitCode, $stdout);
    }
}
