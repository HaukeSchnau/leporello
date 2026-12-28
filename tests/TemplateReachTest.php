<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: what a template reaches from its Page in one call: the Pages around it, what a link leads to and
 * what a file knows. ShownPagesCacheTest covers how the HTML cache follows them.
 */
final class TemplateReachTest extends TestCase
{
    use Webspace;

    private const string NOW = '2027-12-19T12:00:00Z';

    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string FEST = 'pg_01JFQ9FEST0000000000000000';
    private const string PDF = 'md_01JFQD00000000000000000000';
    private const string IMAGE = 'md_01JFQB00000000000000000000';

    private const string AROUND = <<<'PHP'
        <?php $names = static fn (array $pages): string => implode(', ', array_map(static fn (\Leporello\Render\PageView $page): string => "{$page->url()} {$page->title()}" . ($page->isCurrent() ? ' (hier)' : ''), $pages)); ?>
        <p>Eltern: <?= $page->parent()?->title() ?>.</p>
        <p>Pfad: <?= $names($page->ancestors()) ?>.</p>
        <p>Kinder: <?= $names($page->children()) ?>.</p>
        <p>Neben: <?= $names($page->siblings()) ?>.</p>

        PHP;

    private const string LEADS_TO = <<<'PHP'
        <?php $ziel = $page->anmeldung->target() ?>
        <p>Ziel: <?= $ziel?->url() ?> <?= $ziel?->title() ?><?= $ziel instanceof \Site\TerminPage ? " um $ziel->einlass" : '' ?>.</p>
        <p>Datei: <?= $page->anmeldung->file()?->type() ?> <?= $page->anmeldung->file()?->size() ?>, <?= $page->anmeldung->file()?->bytes() ?>, <?= $page->anmeldung->file()?->replaced() ?>.</p>

        PHP;

    public function testAPageKnowsTheListedPagesAroundItInItsLanguageAndMarksItself(): void
    {
        $this->template('termin', self::AROUND);
        $this->template('seite', self::AROUND);
        $this->page('termine/fest', self::FEST, 'Fest & Feier', ['en' => ['title' => self::translation('Party')]]);
        $this->page('termine/entwurf', 'pg_01JFQ9ENTWVRF0000000000000', 'Entwurf', status: 'draft');
        $this->page('termine/still', 'pg_01JFQ9ST1RR000000000000000', 'Nur mit Link', status: 'unlisted');
        $this->page('termine/fest/anfahrt', 'pg_01JFQ9ANFAHRT0000000000000', 'Anfahrt', ['en' => ['title' => self::translation('Getting here')]]);
        $this->page('termine/still/versteckt', 'pg_01JFQ9VERSTECKT00000000000', 'Darunter');

        $this->assertShows('/termine/', [
            'Eltern: .', 'Pfad: .',
            'Kinder: /termine/brotbackkurs/ Brotbackkurs, /termine/fest/ Fest &amp; Feier.',
            'Neben: / Backstube Möwe – Brot &amp; Kuchen, /backstube/ Über die Backstube, /kontakt/ Kontakt, /termine/ Termine (hier).',
        ]);
        $this->assertShows('/termine/fest/anfahrt/', [
            'Eltern: Fest &amp; Feier.', 'Pfad: /termine/ Termine, /termine/fest/ Fest &amp; Feier.', 'Kinder: .', 'Neben: /termine/fest/anfahrt/ Anfahrt (hier).',
        ]);
        $this->assertShows('/termine/still/versteckt/', ['Eltern: .', 'Pfad: /termine/ Termine.']);
        $this->assertShows('/en/termine/fest/anfahrt/', ['Eltern: Party.', 'Pfad: /en/termine/fest/ Party.', 'Neben: /en/termine/fest/anfahrt/ Getting here (hier).']);
    }

    public function testASectionKnowsThePageItStandsOnAndTheMenuItsSecondLevel(): void
    {
        file_put_contents($this->release() . '/site/sections/hero.php', "<?php /** @var \\Leporello\\Render\\PageView \$page */ ?>\n<p>Auf: <?= \$page->title() ?>.</p>\n");
        file_put_contents($this->release() . '/site/layout.php', <<<'PHP'
            <?php foreach ($menu as $item): ?>
            <p>Menü: <?= $item->title ?><?= $item->page()->isCurrent() ? ' (hier)' : '' ?><?php foreach ($item->page()->children() as $child): ?>, <?= $child->title() ?><?php endforeach ?>.</p>
            <?php endforeach ?>
            <?= $body ?>
            PHP);

        $this->assertShows('/backstube/', ['Auf: Über die Backstube.', 'Menü: Über die Backstube (hier).', 'Menü: Termine, Brotbackkurs.']);
    }

    public function testALinkKnowsThePageOrFileItLeadsTo(): void
    {
        $this->template('termin', self::LEADS_TO);
        $this->page('termine/fest', self::FEST, 'Fest', status: 'unlisted', template: 'termin', fields: ['einlass' => '18:00']);
        $this->assertShows('/termine/brotbackkurs/', ['Ziel:  .', 'Datei:  , , .']);

        $link = fn (string $id, string $before, string $after) => $this->publish($id, [['page' => self::KURS, 'field' => 'anmeldung', 'before' => $before, 'after' => $after]]);
        $link('cs_01JFQ8M3XK7T9V2B5N4R6W8Y01', 'mailto:kurse@example.org', self::FEST . '#einlass');
        $this->assertShows('/termine/brotbackkurs/', ['Ziel: /termine/fest/ Fest um 18:00.', 'Datei:  , , .']);

        $link('cs_01JFQ8M3XK7T9V2B5N4R6W8Y03', self::FEST . '#einlass', self::PDF);
        $url = '/media/' . self::PDF . '/0c57c5334ee55103/Preisliste.pdf';
        $this->assertShows('/termine/brotbackkurs/', ["Ziel: $url Preisliste.", 'Datei: PDF 1 KB, 218, .']);

        $link('cs_01JFQ8M3XK7T9V2B5N4R6W8Y05', self::PDF, 'pg_01JFQ9GANZWEG0000000000000');
        $this->assertShows('/termine/brotbackkurs/', ['Ziel:  .']);
    }

    public function testAnImageKnowsItsFileCaptionAndCreditAndWhenItWasReplaced(): void
    {
        $this->template('termin', <<<'PHP'
            <?php $datei = $page->bild->file() ?>
            <p>Bild: <?= $page->bild->caption() ?> / <?= $page->bild->credit() ?>, <?= $datei?->type() ?> <?= $datei?->size() ?>, Stand <?= $datei?->replaced()->format('d.m.Y H:i') ?>.</p>

            PHP);
        $this->page('termine/brotbackkurs', self::KURS, 'Kurs', ['en' => ['title' => self::translation('Class')]], template: 'termin', fields: ['bild' => self::IMAGE]);
        $this->assertShows('/termine/brotbackkurs/', ['Bild:  / , JPEG 1 KB, Stand .']);

        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y01', [
            ['page' => self::IMAGE, 'field' => 'caption', 'before' => null, 'after' => 'Brot & Butter'],
            ['page' => self::IMAGE, 'field' => 'caption', 'lang' => 'en', 'before' => null, 'after' => self::translation('Bread & butter')],
            ['page' => self::IMAGE, 'field' => 'credit', 'before' => null, 'after' => 'Anna Beispiel'],
        ]);
        $this->assertShows('/termine/brotbackkurs/', ['Bild: Brot &amp; Butter / Anna Beispiel, JPEG 1 KB, Stand .']);
        $this->assertShows('/en/termine/brotbackkurs/', ['Bild: Bread &amp; butter / Anna Beispiel, JPEG 1 KB, Stand .']);

        $large = "$this->site.jpg";
        // Noise, which JPEG can't make small, as a bitmap for GD.
        $noise = imagecreatefromstring('BM' . pack('VvvVVVVvvVVVVVV', 54 + 1600 * 1200 * 3, 0, 0, 54, 40, 1600, 1200, 1, 24, 0, 0, 0, 0, 0, 0) . random_bytes(1600 * 1200 * 3));
        self::assertNotFalse($noise);
        imagejpeg($noise, $large, 95);
        [$exitCode, $stdout] = $this->leporello(['media:replace', self::IMAGE, $large], ['LEPORELLO_TEST_NOW' => self::NOW]);
        unlink($large);
        self::assertSame(0, $exitCode, $stdout);
        $record = self::decode($this->read('media/' . self::IMAGE . '/media.json'));
        self::assertIsArray($record['file']);
        self::assertIsInt($record['file']['size']);
        $megabytes = number_format($record['file']['size'] / 1_000_000, 1, ',', '');
        self::assertGreaterThan(1_000_000, $record['file']['size']);

        // 12:00 UTC is 13:00 on the Site's clock in Berlin.
        $this->assertShows('/termine/brotbackkurs/', ["Bild: Brot &amp; Butter / Anna Beispiel, JPEG $megabytes MB, Stand 19.12.2027 13:00."]);
        $this->assertShows('/en/termine/brotbackkurs/', ['JPEG ' . strtr($megabytes, ',', '.') . ' MB']);
    }

    public function testAPageAndAnImageHaveAnAbsoluteUrlForCanonicalLinksAndOpenGraph(): void
    {
        $this->template('termin', '<p>Hier: <?= $page->url()->absolute() ?> <?= $page->bild->url()->absolute() ?> <?= $page->anmeldung->absolute() ?>.</p>');

        $this->assertShows('/termine/brotbackkurs/', ['Hier: https://backstube-moewe.test/termine/brotbackkurs/ https://backstube-moewe.test/media/' . self::IMAGE . '/06d0819da0373ed5.jpg mailto:kurse@example.org.']);
    }

    public function testEveryValueSaysWhetherItIsEmpty(): void
    {
        $fields = ['untertitel', 'teaser', 'bild', 'anmeldung', 'start', 'einlass', 'telefon', 'email'];
        $this->template('termin', '<p>Leer:' . implode('', array_map(static fn (string $field): string => " <?= \$page->{$field}->isEmpty() ? '$field' : '-' ?>", $fields)) . '.</p>');
        $this->template('angebot', '<p>Leer: <?= $page->gilt->isEmpty() ? "gilt" : "-" ?>.</p>');
        $this->page('termine/leer', self::FEST, 'Leer', template: 'termin');
        $this->page('termine/absatz', 'pg_01JFQ9ABSATZ00000000000000', 'Leer', template: 'termin', fields: ['teaser' => ['type' => 'doc', 'content' => [['type' => 'paragraph']]]]);
        $this->page('termine/offen', 'pg_01JFQ9FFEN0000000000000000', 'Leer', template: 'angebot');
        $this->page('termine/immer', 'pg_01JFQ9MMER0000000000000000', 'Leer', template: 'angebot', fields: ['gilt' => ['von' => '2027-01-01', 'bis' => '2027-01-02']]);

        $this->assertShows('/termine/brotbackkurs/', ['Leer: - - - - - - - -.']);
        $this->assertShows('/termine/leer/', ['Leer: ' . implode(' ', $fields) . '.']);
        $this->assertShows('/termine/absatz/', ['Leer: ' . implode(' ', $fields) . '.']);
        $this->assertShows('/termine/offen/', ['Leer: gilt.']);
        $this->assertShows('/termine/immer/', ['Leer: -.']);
    }

    /** @param list<string> $lines */
    private function assertShows(string $path, array $lines): void
    {
        $response = $this->get($path);
        self::assertSame(200, $response['status'], $path . $this->serverLog());
        foreach ($lines as $line) {
            self::assertStringContainsString($line, $response['body'], $path);
        }
    }

    private function template(string $name, string $php): void
    {
        file_put_contents($this->release() . "/site/templates/$name.php", $php);
    }

    /**
     * @param array<string, mixed> $translations
     * @param array<string, mixed> $fields
     */
    private function page(string $path, string $id, string $title, array $translations = [], string $status = 'listed', string $template = 'seite', array $fields = []): void
    {
        $page = ['format' => 2, 'id' => $id, 'template' => $template, 'status' => $status, 'fields' => ['title' => $title] + $fields] + ($translations === [] ? [] : ['translations' => $translations]);
        is_dir("$this->site/content/$path") || mkdir("$this->site/content/$path");
        file_put_contents("$this->site/content/$path/page.json", json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @param list<array<string, mixed>> $changes */
    private function publish(string $id, array $changes): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => $changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout . $stderr);
    }

    /** @return array{value: string, source: string} */
    private static function translation(string $value): array
    {
        return ['value' => $value, 'source' => str_repeat('0', 16)];
    }
}
