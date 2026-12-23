<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * A fixture Site with the history an Export must carry: English Translations, a slug change, a move,
 * a removed Translation, a deleted Page and a photo shown on a Page at every width, published
 * through `leporello publish` and `leporello media:*` as the panel and MCP publish them. Needs
 * FixtureSite, RedirectChanges and TestImages.
 */
trait ExportHistory
{
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string AKTION = 'pg_01JFQ9AKT10N00000000000000';

    /** The redirects the history leaves, as the manifest lists them. */
    private const array REDIRECTS = [
        // Kontakt lost its English Translation, then moved to impressum.
        '/kontakt/' => ['status' => 301, 'location' => '/impressum/'],
        '/en/kontakt/' => ['status' => 302, 'location' => '/impressum/'],
        // A Page that was created and deleted again.
        '/aktion/' => ['status' => 410, 'location' => null],
        // Termine's English slug changed from events to dates.
        '/en/events/' => ['status' => 301, 'location' => '/en/dates/'],
        '/en/events/bread-class/' => ['status' => 301, 'location' => '/en/dates/bread-class/'],
        // The German path under /en/: to the Page's English URL, or to the German page without one.
        '/en/' => ['status' => 302, 'location' => '/'],
        '/en/backstube/' => ['status' => 302, 'location' => '/backstube/'],
        '/en/impressum/' => ['status' => 302, 'location' => '/impressum/'],
        '/en/termine/' => ['status' => 302, 'location' => '/en/dates/'],
        '/en/termine/brotbackkurs/' => ['status' => 302, 'location' => '/en/dates/bread-class/'],
    ];

    /** Every URL that serves a Page after the history, sorted. */
    private const array PAGES = ['/', '/backstube/', '/en/dates/', '/en/dates/bread-class/', '/impressum/', '/termine/', '/termine/brotbackkurs/'];

    /** The photo the course Page shows, set by writeHistory(). */
    private string $photo;

    private function writeHistory(): void
    {
        Assert::assertSame(0, $this->leporello(['build'])[0]);

        $this->publish([
            [self::KONTAKT, 'title', 'en', null, self::translation('Contact', 'Kontakt')],
        ]);
        $this->publish([
            [self::KONTAKT, 'title', 'en', self::translation('Contact', 'Kontakt'), null],
        ]);
        $this->publish(self::move(self::KONTAKT, 'kontakt', 'impressum'));

        $aktion = json_decode('{"format": 1, "id": "' . self::AKTION . '", "template": "seite", "status": "listed", "fields": {"title": "Aktion"}}');
        $this->publish([[self::AKTION, '$page', null, null, $aktion], [self::AKTION, '$path', null, null, 'aktion']]);
        $this->publish([[self::AKTION, '$page', null, $aktion, null], [self::AKTION, '$path', null, 'aktion', null]]);

        $this->publish(self::translateTermine());
        $this->publish([[self::TERMINE, '$slug', 'en', self::translation('events', 'termine'), self::translation('dates', 'termine')]]);

        // The course shows a photo at every width. Its first version is replaced, so only the second may be exported.
        file_put_contents("$this->site/site/templates/termin.php", "<?= \$page->bild->img('(min-width: 60rem) 50vw, 100vw') ?>\n", FILE_APPEND);
        $this->photo = $this->importPhoto(self::photo(1200, 800));
        $this->publish([[self::KURS, 'bild', 'de', 'md_01JFQB00000000000000000000', $this->photo]]);
        $this->replacePhoto($this->photo, self::photo(1000, 750));
    }

    private function importPhoto(string $jpeg): string
    {
        $upload = "$this->site.upload.jpg";
        file_put_contents($upload, $jpeg);
        [$exitCode, $stdout] = $this->leporello(['media:import', $upload]);
        unlink($upload);
        Assert::assertSame(0, $exitCode, $stdout);
        $id = self::decode($stdout)['media'] ?? null;
        Assert::assertIsString($id);

        return $id;
    }

    private function replacePhoto(string $id, string $jpeg): void
    {
        $upload = "$this->site.upload.jpg";
        file_put_contents($upload, $jpeg);
        [$exitCode, $stdout] = $this->leporello(['media:replace', $id, $upload]);
        unlink($upload);
        Assert::assertSame(0, $exitCode, $stdout);
    }

    /** @return string the current version's file name of the media file, such as `0123456789abcdef.jpg` */
    private function currentVersion(string $id): string
    {
        $record = self::decode($this->read("media/$id/media.json"));
        Assert::assertIsArray($record['file']);
        Assert::assertIsString($record['file']['name']);

        return $record['file']['name'];
    }

    /** @return array<mixed> the Export's manifest */
    private function manifest(): array
    {
        return self::decode($this->read('public/.export.json'));
    }
}
