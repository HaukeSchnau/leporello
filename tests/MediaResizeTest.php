<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * `leporello media:resize` on a library an older release wrote: every width as JPEG and as WebP, and none
 * below 480 px. On a webspace, so what visitors get before and after is seen over HTTP too.
 */
final class MediaResizeTest extends TestCase
{
    use TestImages;
    use Webspace;

    private const string HERO = 'md_01JFQB00000000000000000000';

    public function testAnOlderLibraryGetsTheNewWidthAndLosesTheJpegsThatWebpMadeNeedless(): void
    {
        [$id, $stem] = $this->olderPhoto();
        $master = $this->read("media/$id/$stem.jpg");
        self::assertStringContainsString("$stem-480.jpg 480w", $this->get('/backstube/')['body'], 'Until then the Site shows what is there.');

        // Git keeps no empty folder, so a fresh clone has none for temp files.
        self::removeTree("$this->site/content/.changes/tmp");

        [$exitCode, $stdout] = $this->leporello(['media:resize']);

        self::assertSame(0, $exitCode, $stdout);
        $answer = self::decode($stdout);
        self::assertSame([1, 2, []], [$answer['written'], $answer['deleted'], $answer['refused']]);
        self::assertGreaterThan(0, $answer['freedBytes']);
        self::assertSame(["$stem-1600.webp", "$stem-240.webp", "$stem-480.webp", "$stem-960.jpg", "$stem-960.webp", "$stem.jpg", 'media.json'], $this->files($id));
        self::assertFileDoesNotExist("$this->site/cache/backstube/index.html", 'Apache would serve it with the JPEGs that are gone.');
        self::assertSame($master, $this->read("media/$id/$stem.jpg"));
        self::assertSame([240, 180], array_slice((array) getimagesizefromstring($this->read("media/$id/$stem-240.webp")), 0, 2));
        $body = $this->get('/backstube/')['body'];
        self::assertStringContainsString("/media/$id/$stem-240.webp 240w", $body, 'The cached Page is rendered again.');
        self::assertStringNotContainsString("$stem-480.jpg", $body);

        [$exitCode, $stdout] = $this->leporello(['media:resize']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['written' => 0, 'deleted' => 0, 'freedBytes' => 0, 'refused' => []], self::decode($stdout));
    }

    public function testAHostWithoutWebpKeepsTheJpegsAndAddsOnlyTheMissingWidth(): void
    {
        $php = getenv('LEPORELLO_TEST_PHP_GD_NO_WEBP');
        if ($php === false || !is_executable($php)) {
            getenv('LEPORELLO_TEST_IMAGE_PHPS') === 'required' ? self::fail('LEPORELLO_TEST_PHP_GD_NO_WEBP names no PHP.') : self::markTestSkipped('LEPORELLO_TEST_PHP_GD_NO_WEBP names no PHP.');
        }
        [$id, $stem] = $this->olderPhoto();
        foreach ([480, 960, 1600] as $width) {
            unlink("$this->site/media/$id/$stem-$width.webp");
        }

        [$exitCode, $stdout] = $this->leporello(['media:resize'], binary: $php);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(["$stem-1600.jpg", "$stem-240.jpg", "$stem-480.jpg", "$stem-960.jpg", "$stem.jpg", 'media.json'], $this->files($id));
    }

    public function testAKillOnAHostWithoutLinkLeavesNoHalfFile(): void
    {
        [$id] = $this->olderPhoto();
        foreach (range(1, 6) as $point) {
            $this->leporello(['media:resize'], ['LEPORELLO_TEST_CRASH_AT' => (string) $point], ['-d', 'disable_functions=link']);
            foreach (glob("$this->site/media/$id/*.{jpg,webp}", GLOB_BRACE) ?: [] as $file) {
                self::assertNotFalse(@getimagesize($file), basename($file) . " after point $point");
            }
        }
    }

    /** @return array{string, string} the hero of /backstube/ as an older release stored it: its ID and its master's stem */
    private function olderPhoto(): array
    {
        $upload = "$this->site.upload.jpg";
        file_put_contents($upload, self::photo(1600, 1200));
        [$exitCode, $stdout] = $this->leporello(['media:replace', self::HERO, $upload]);
        unlink($upload);
        self::assertSame(0, $exitCode, $stdout);
        $file = self::decode($this->read('media/' . self::HERO . '/media.json'))['file'];
        self::assertIsArray($file);
        self::assertIsString($file['name']);
        $stem = pathinfo($file['name'], PATHINFO_FILENAME);
        $folder = "$this->site/media/" . self::HERO;
        foreach (glob("$folder/*") ?: [] as $path) {
            // The fixture's first version, which has no part in this.
            if (!str_contains($path, $stem) && !str_ends_with($path, 'media.json')) {
                unlink($path);
            }
        }
        unlink("$folder/$stem-240.webp");
        foreach ([480 => 360, 1600 => 1200] as $width => $height) {
            file_put_contents("$folder/$stem-$width.jpg", self::photo($width, $height));
        }

        return [self::HERO, $stem];
    }

    /** @return list<string> */
    private function files(string $id): array
    {
        return array_values(array_diff(scandir("$this->site/media/$id") ?: [], ['.', '..']));
    }
}
