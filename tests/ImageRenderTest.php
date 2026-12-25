<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: an image Field on a Page over HTTP, through its tag helper. */
final class ImageRenderTest extends TestCase
{
    use TestImages;
    use Webspace;

    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string FIXTURE_IMAGE = 'md_01JFQB00000000000000000000';

    public function testTheImageHelperRendersAPictureWithWebpAndJpegSrcsetsAndTheAltTextOfEachLanguage(): void
    {
        $this->showTheCourseImage("<?= \$page->bild->img('(min-width: 60rem) 50vw, 100vw') ?>");
        [$id, $master] = $this->importPhoto(3200, 2400);
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [
            ['page' => $id, 'field' => 'alt', 'lang' => 'de', 'before' => null, 'after' => 'Brote im Ofen & auf dem Blech'],
            ['page' => $id, 'field' => 'alt', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Loaves in the oven', 'source' => str_repeat('0', 16)]],
            ['page' => self::KURS, 'field' => 'bild', 'lang' => 'de', 'before' => self::FIXTURE_IMAGE, 'after' => $id],
            // The course and its parent need English slugs to have an English URL.
            ['page' => 'pg_01JFQ9TERM0000000000000000', 'field' => '$slug', 'lang' => 'en', 'before' => null, 'after' => self::translation('events', 'termine')],
            ['page' => self::KURS, 'field' => '$slug', 'lang' => 'en', 'before' => null, 'after' => self::translation('bread-class', 'brotbackkurs')],
        ]);
        $stem = "/media/$id/" . pathinfo($master, PATHINFO_FILENAME);
        $srcset = static fn (string $extension): string => implode(', ', array_map(static fn (int $w): string => "$stem-$w.$extension {$w}w", [480, 960, 1600, 2400]));
        $sizes = '(min-width: 60rem) 50vw, 100vw';

        $german = $this->get('/termine/brotbackkurs/');
        $english = $this->get('/en/events/bread-class/');

        self::assertSame(200, $german['status'], $this->serverLog());
        self::assertStringContainsString(
            '<picture style="display:contents">'
            . "<source hidden type=\"image/webp\" srcset=\"{$srcset('webp')}\" sizes=\"$sizes\">"
            . "<img src=\"$stem-1600.jpg\" srcset=\"{$srcset('jpg')}\" sizes=\"$sizes\" width=\"3200\" height=\"2400\" alt=\"Brote im Ofen &amp; auf dem Blech\" loading=\"lazy\">"
            . '</picture>',
            $german['body'],
        );
        self::assertSame(200, $english['status'], $this->serverLog());
        self::assertStringContainsString('alt="Loaves in the oven" loading="lazy"></picture>', $english['body']);
    }

    public function testAnImageWithoutAltTextGetsAnEmptyAltAndTheTemplateMayGiveItsOwn(): void
    {
        $this->showTheCourseImage("<?= \$page->bild->img() ?>\n<?= \$page->bild->img(alt: \$page->title) ?>");
        [$id] = $this->importPhoto(300, 200);
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [['page' => self::KURS, 'field' => 'bild', 'lang' => 'de', 'before' => self::FIXTURE_IMAGE, 'after' => $id]]);

        $body = $this->get('/termine/brotbackkurs/')['body'];

        self::assertStringContainsString('width="300" height="200" alt="" loading="lazy"></picture>', $body);
        self::assertStringContainsString('width="300" height="200" alt="Brotbackkurs" loading="lazy"></picture>', $body);
        self::assertSame(2, substr_count($body, 'sizes="100vw"><img'), 'Both have a WebP source at 300 px.');
    }

    public function testATemplateSetsTheClassTheLoadingAndThePriorityOfAnImageByName(): void
    {
        $this->showTheCourseImage("<?= \$page->bild->img('50vw', class: 'rund \"gross\"', fetchpriority: 'high') ?>\n<?= \$page->bild->img(loading: 'eager') ?>");

        $body = $this->get('/termine/brotbackkurs/')['body'];

        self::assertStringContainsString(' alt="Ein Laib Brot" class="rund &quot;gross&quot;" loading="eager" fetchpriority="high"></picture>', $body, 'An image to load first does not wait for the scroll.');
        self::assertStringContainsString(' alt="Ein Laib Brot" loading="eager"></picture>', $body);
    }

    private function showTheCourseImage(string $php): void
    {
        $template = $this->release() . '/site/templates/termin.php';
        file_put_contents($template, "$php\n", FILE_APPEND);
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     * @return array{string, string} the media ID and its master's file name
     */
    private function importPhoto(int $width, int $height): array
    {
        $upload = "$this->site.upload.jpg";
        file_put_contents($upload, self::photo($width, $height));
        [$exitCode, $stdout] = $this->leporello(['media:import', $upload]);
        unlink($upload);
        self::assertSame(0, $exitCode, $stdout);
        $id = self::decode($stdout)['media'] ?? null;
        self::assertIsString($id);
        $record = self::decode($this->read("media/$id/media.json"));
        self::assertIsArray($record['file']);
        self::assertIsString($record['file']['name']);

        return [$id, $record['file']['name']];
    }

    /** @return array{value: string, source: string} */
    private static function translation(string $value, string $source): array
    {
        return ['value' => $value, 'source' => substr(hash('sha256', json_encode($source, JSON_THROW_ON_ERROR)), 0, 16)];
    }

    /** @param list<array<string, mixed>> $changes */
    private function publish(string $id, array $changes): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(
            ['id' => $id, 'status' => 'editing', 'format' => 1, 'author' => 'user:anna', 'changes' => $changes],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        ));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }
}
