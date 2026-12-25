<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 1: the image pipeline through `leporello media:import` and `media:replace`, on each PHP a host
 * may have. The flake builds two besides the default one and names them in the environment:
 * `LEPORELLO_TEST_PHP_IMAGICK` (Imagick, no GD) and `LEPORELLO_TEST_PHP_GD_NO_WEBP` (PHP's bundled GD
 * without WebP), and sets `LEPORELLO_TEST_IMAGE_PHPS=required` so a missing one fails there.
 */
final class ImageTest extends TestCase
{
    use FixtureSite;
    use TestImages;

    private const array WIDTHS = [240, 480, 960, 1600, 2400];

    /** @return iterable<string, array{string}> the PHP builds, by what they offer */
    public static function hosts(): iterable
    {
        yield 'GD' => ['gd'];
        yield 'Imagick without GD' => ['imagick'];
        yield 'GD without WebP' => ['gd-no-webp'];
    }

    #[DataProvider('hosts')]
    public function testAnImageOverTheBudgetIsRefusedBeforeDecoding(string $host): void
    {
        // 3600 MP in the header and no pixels behind it: decoding would fail or exhaust memory. Even
        // Imagick's 1/8-scale decode would be 56 MP.
        $file = $this->upload('riesig.jpg', self::claimedJpeg(60000, 60000));

        [$exitCode, $stdout] = $this->leporello(['media:import', $file], php: ['-d', 'memory_limit=128M'], binary: self::php($host));

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame(['error' => 'riesig.jpg: image too large for this host, max 19 MP'], self::decode($stdout));
        self::assertSame([], $this->newMedia());
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000001.json");
    }

    /** @return iterable<string, array{string}> the hosts without Imagick, where the budget alone decides */
    public static function gdHosts(): iterable
    {
        yield 'GD' => ['gd'];
        yield 'GD without WebP' => ['gd-no-webp'];
    }

    #[DataProvider('gdHosts')]
    public function testAProgressiveJpegCountsAtOnePointFourTimesItsPixels(string $host): void
    {
        // At 64 MB the budget is (64 − 40) / 4.5 = 5.3 MP. 4.8 MP fits; 4.8 × 1.4 = 6.7 MP does not.
        $limit = ['-d', 'memory_limit=64M'];
        [$baseline, $baselineOut] = $this->leporello(['media:import', $this->upload('flach.jpg', self::photo(2400, 2000))], php: $limit, binary: self::php($host));
        [$progressive, $progressiveOut] = $this->leporello(['media:import', $this->upload('progressiv.jpg', self::photo(2400, 2000, progressive: true))], php: $limit, binary: self::php($host));

        self::assertSame(0, $baseline, $baselineOut);
        self::assertSame(1, $progressive, $progressiveOut);
        self::assertSame(['error' => 'progressiv.jpg: image too large for this host, max 5 MP'], self::decode($progressiveOut));
    }

    public function testImagickTakesAJpegOverGdsBudgetThroughTheSizeHint(): void
    {
        // 24 MP is over the 19 MP budget at 128 MB; libjpeg decodes it at 1/2 scale for a 3200 px master.
        $file = $this->upload('gross.jpg', self::photo(6000, 4000));

        [$exitCode, $stdout] = $this->leporello(['media:import', $file], php: ['-d', 'memory_limit=128M'], binary: self::php('imagick'));

        self::assertSame(0, $exitCode, $stdout);
        [$id, $master] = $this->imported($stdout);
        self::assertSame([3200, 2133], self::pixelSize($this->read("media/$id/$master")));
        self::assertSame(self::WIDTHS, array_keys($this->derived($id, $master, 'webp')));
    }

    /** @return iterable<string, array{string, int, int, list<int>, array{int, int}}> host, upload size, the widths written, the master's size */
    public static function sizes(): iterable
    {
        foreach (self::hosts() as $name => [$host]) {
            yield "a browser's 3200 px master on $name" => [$host, 3200, 2400, self::WIDTHS, [3200, 2400]];
            yield "a larger upload from the CLI on $name" => [$host, 4000, 3000, self::WIDTHS, [3200, 2400]];
            yield "a master narrower than 1600 px on $name" => [$host, 1200, 800, [240, 480, 960, 1200], [1200, 800]];
            yield "a portrait master on $name" => [$host, 1500, 2000, [240, 480, 960, 1500], [1500, 2000]];
            yield "a master 960 px wide on $name" => [$host, 960, 600, [240, 480, 960], [960, 600]];
            yield "a master narrower than 480 px on $name" => [$host, 300, 200, [240, 300], [300, 200]];
            yield "a master narrower than 240 px on $name" => [$host, 160, 160, [160], [160, 160]];
        }
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     * @param list<int> $widths
     * @param array{int, int} $masterSize
     */
    #[DataProvider('sizes')]
    public function testAnAcceptedImageYieldsEachWidthOnceAsWebpAndOneJpegOrAsJpegWhereTheHostWritesNoWebp(string $host, int $width, int $height, array $widths, array $masterSize): void
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', $this->upload('foto.jpg', self::photo($width, $height))], binary: self::php($host));

        self::assertSame(0, $exitCode, $stdout);
        [$id, $master] = $this->imported($stdout);
        $record = self::decode($this->read("media/$id/media.json"));
        $masterBytes = $this->read("media/$id/$master");
        self::assertSame($masterSize, self::pixelSize($masterBytes));
        self::assertSame(['name' => $master, 'type' => 'image/jpeg', 'size' => strlen($masterBytes), 'width' => $masterSize[0], 'height' => $masterSize[1]], $record['file']);
        self::assertSame(substr(hash('sha256', $masterBytes), 0, 16) . '.jpg', $master, 'The master is named by its own bytes.');

        $jpegs = $this->derived($id, $master, 'jpg');
        $fallback = $masterSize[0] > 960 ? [960] : [];
        self::assertSame($host === 'gd-no-webp' ? $widths : $fallback, array_keys($jpegs), 'The master stands in for a JPEG of 960 px where it is no wider.');
        foreach ($jpegs as $w => $jpeg) {
            self::assertSame([$w, (int) round($masterSize[1] * $w / $masterSize[0])], self::pixelSize($jpeg), "$w px JPEG");
            self::assertSame([6, 4, 4], self::quantization($jpeg, 3), "$w px JPEG: libjpeg's tables for quality 82");
        }
        $webps = $this->derived($id, $master, 'webp');
        if ($host === 'gd-no-webp') {
            self::assertSame([], array_keys($webps), 'WebP is skipped where imagetypes() lacks it.');
        } else {
            self::assertSame($widths, array_keys($webps));
            foreach ($webps as $w => $webp) {
                self::assertSame([$w, (int) round($masterSize[1] * $w / $masterSize[0])], self::pixelSize($webp), "$w px WebP");
            }
        }
        [$checkExit, $check] = $this->leporello(['check']);
        self::assertSame(0, $checkExit, $check);
    }

    public function testImagickWithoutGdWritesTheSameFilesAsGd(): void
    {
        $file = $this->upload('foto.jpg', self::photo(3200, 2400));
        $sizes = [];
        foreach (['gd', 'imagick'] as $host) {
            [$exitCode, $stdout] = $this->leporello(['media:import', $file], binary: self::php($host));
            self::assertSame(0, $exitCode, $stdout);
            [$id, $master] = $this->imported($stdout);
            foreach (['jpg', 'webp'] as $extension) {
                $sizes[$host][$extension] = array_map(self::pixelSize(...), $this->derived($id, $master, $extension));
            }
        }

        self::assertSame($sizes['gd'], $sizes['imagick']);
    }

    #[DataProvider('hosts')]
    public function testNoFileTheLibraryWritesCarriesExifOrGps(string $host): void
    {
        $upload = self::photo(1600, 1200, orientation: 1);
        $exif = exif_read_data('data://image/jpeg;base64,' . base64_encode($upload));
        self::assertIsArray($exif);
        self::assertSame('TestPhone', $exif['Make'] ?? null, 'The upload carries a camera make.');
        self::assertSame('N', $exif['GPSLatitudeRef'] ?? null, 'The upload carries a location.');

        [$exitCode, $stdout] = $this->leporello(['media:import', $this->upload('foto.jpg', $upload)], binary: self::php($host));

        self::assertSame(0, $exitCode, $stdout);
        [$id, $master] = $this->imported($stdout);
        $jpegs = ['the master' => $this->read("media/$id/$master")];
        foreach ($this->derived($id, $master, 'jpg') as $width => $jpeg) {
            $jpegs["the $width px JPEG"] = $jpeg;
        }
        foreach ($jpegs as $name => $jpeg) {
            self::assertNotContains('E1', self::jpegMarkers($jpeg), "$name has no APP1 segment (EXIF or XMP).");
            self::assertNotContains('ED', self::jpegMarkers($jpeg), "$name has no APP13 segment (IPTC).");
            self::assertStringNotContainsString('TestPhone', $jpeg, $name);
        }
        foreach ($this->derived($id, $master, 'webp') as $width => $webp) {
            self::assertSame([], array_values(array_intersect(self::webpChunks($webp), ['EXIF', 'XMP '])), "$width px WebP");
            self::assertStringNotContainsString('TestPhone', $webp);
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function orientations(): iterable
    {
        foreach (self::hosts() as $name => [$host]) {
            foreach (range(1, 8) as $orientation) {
                yield "orientation $orientation on $name" => [$host, $orientation];
            }
        }
    }

    #[DataProvider('orientations')]
    public function testEveryFileIsUprightWhateverTheOrientationTag(string $host, int $orientation): void
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', $this->upload('foto.jpg', self::quadrants(640, 400, $orientation))], binary: self::php($host));

        self::assertSame(0, $exitCode, $stdout);
        [$id, $master] = $this->imported($stdout);
        $files = [$master => $this->read("media/$id/$master")];
        foreach (['jpg', 'webp'] as $extension) {
            foreach ($this->derived($id, $master, $extension) as $width => $bytes) {
                $files["$width.$extension"] = $bytes;
            }
        }
        self::assertSame([240, 480, 640], array_keys($this->derived($id, $master, $host === 'gd-no-webp' ? 'jpg' : 'webp')));
        foreach ($files as $name => $bytes) {
            [$width, $height] = self::pixelSize($bytes);
            self::assertSame($width * 400, $height * 640, "$name keeps the upright aspect ratio");
            self::assertCorners(self::quadrantColors($bytes), $name);
        }
    }

    public function testASmallWebpHasAJpegForBrowsersWithoutWebp(): void
    {
        $image = imagecreatetruecolor(640, 400);
        self::assertNotFalse($image);
        ob_start();
        imagewebp($image);

        [$exitCode, $stdout] = $this->leporello(['media:import', $this->upload('klein.webp', (string) ob_get_clean())]);

        self::assertSame(0, $exitCode, $stdout);
        [$id, $master] = $this->imported($stdout);
        self::assertSame([[240, 480, 640], [640]], [array_keys($this->derived($id, $master, 'webp')), array_keys($this->derived($id, $master, 'jpg'))]);
        self::assertSame(0, self::decode($this->leporello(['media:resize'])[1])['deleted']);
        self::assertSame([640], array_keys($this->derived($id, $master, 'jpg')));
    }

    #[DataProvider('hosts')]
    public function testAPngKeepsItsTransparencyInPngAndWebp(string $host): void
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', $this->upload('logo.png', self::logo(1200, 800))], binary: self::php($host));

        self::assertSame(0, $exitCode, $stdout);
        [$id, $master] = $this->imported($stdout);
        self::assertStringEndsWith('.png', $master);
        self::assertSame([], array_keys($this->derived($id, $master, 'jpg')), 'A JPEG would turn the transparent corners black.');
        $files = ['the master' => $this->read("media/$id/$master")];
        foreach (['png', 'webp'] as $extension) {
            foreach ($this->derived($id, $master, $extension) as $width => $bytes) {
                $files["$width.$extension"] = $bytes;
            }
        }
        self::assertCount($host === 'gd-no-webp' ? 5 : 6, $files);
        foreach ($files as $name => $bytes) {
            $image = imagecreatefromstring($bytes);
            self::assertNotFalse($image);
            // ImageMagick may write a few colours as a palette, where imagecolorat() gives an index.
            imagepalettetotruecolor($image);
            self::assertSame(127, imagecolorat($image, 0, 0) >> 24 & 0x7F, "$name has a transparent corner");
        }
    }

    public function testReplacingAnImageWritesTheNewVersionsWidthsAndKeepsTheOldFiles(): void
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', $this->upload('alt.jpg', self::photo(1200, 800))]);
        self::assertSame(0, $exitCode, $stdout);
        [$id, $old] = $this->imported($stdout);
        $oldFiles = $this->files("media/$id");

        [$exitCode, $stdout] = $this->leporello(['media:replace', $id, $this->upload('neu.jpg', self::photo(2000, 1000))]);

        self::assertSame(0, $exitCode, $stdout);
        $record = self::decode($this->read("media/$id/media.json"));
        self::assertIsArray($record['file']);
        $new = $record['file']['name'];
        self::assertIsString($new);
        self::assertNotSame($old, $new);
        self::assertSame([240, 480, 960, 1600, 2000], array_keys($this->derived($id, $new, 'webp')));
        self::assertSame([], array_values(array_diff($oldFiles, $this->files("media/$id"))), 'The old version keeps its files.');
    }

    /** The PHP binary for $host, or the test is skipped where the flake did not build it. */
    private static function php(string $host): string
    {
        $variable = ['gd' => null, 'imagick' => 'LEPORELLO_TEST_PHP_IMAGICK', 'gd-no-webp' => 'LEPORELLO_TEST_PHP_GD_NO_WEBP'][$host];
        if ($variable === null) {
            self::assertTrue(extension_loaded('gd') && (imagetypes() & IMG_WEBP) !== 0, 'The default PHP has GD with WebP.');

            return PHP_BINARY;
        }
        $php = getenv($variable);
        if ($php === false || !is_executable($php)) {
            $missing = "$variable names no PHP; the flake's checks build it.";
            getenv('LEPORELLO_TEST_IMAGE_PHPS') === 'required' ? self::fail($missing) : self::markTestSkipped($missing);
        }

        return $php;
    }

    /** Writes $bytes as the client's file $name, in a folder the library never reads. */
    private function upload(string $name, string $bytes): string
    {
        @mkdir("$this->site/upload");
        file_put_contents("$this->site/upload/$name", $bytes);

        return "$this->site/upload/$name";
    }

    /** @return array{string, string} the media ID and its master's file name */
    private function imported(string $stdout): array
    {
        $id = self::decode($stdout)['media'] ?? null;
        self::assertIsString($id);
        $record = self::decode($this->read("media/$id/media.json"));
        self::assertIsArray($record['file']);
        self::assertIsString($record['file']['name']);

        return [$id, $record['file']['name']];
    }

    /**
     * The files written for each width beside the master, by width: `<master's name>-<width>.<extension>`.
     *
     * @return array<int, string>
     */
    private function derived(string $id, string $master, string $extension): array
    {
        $stem = pathinfo($master, PATHINFO_FILENAME);
        $derived = [];
        foreach ($this->files("media/$id") as $name) {
            if (preg_match('/\A' . $stem . '-(\d+)\.' . $extension . '\z/', $name, $match) === 1) {
                $derived[(int) $match[1]] = $this->read("media/$id/$name");
            }
        }
        ksort($derived);

        return $derived;
    }

    /** @return list<string> the media folders besides the fixture's */
    private function newMedia(): array
    {
        return array_values(array_diff($this->files('media'), @scandir(__DIR__ . '/fixtures/site/media') ?: []));
    }

    /** @return list<string> */
    private function files(string $folder): array
    {
        return array_values(array_diff(@scandir("$this->site/$folder") ?: [], ['.', '..']));
    }
}
