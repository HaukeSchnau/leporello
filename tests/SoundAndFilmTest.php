<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 1: MP3, M4A, WAV, MP4 and GIF files in the media library. Their bytes decide what they are, they are
 * stored as they are but for the place a phone wrote into them, and a file Field takes them.
 */
final class SoundAndFilmTest extends TestCase
{
    use FixtureSite;
    use OldAddresses;
    use SearchPages;
    use TestFilms;

    private const string FIXTURES = __DIR__ . '/fixtures/media';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string PHOTO = 'md_01JFQB00000000000000000000';

    /** The place a phone writes into a film. */
    private const string PLACE = '+54.9079+008.3040/';

    private static int $changeSets = 0;

    /** @return iterable<string, array{string, string, string}> the file, the type and extension it is stored with */
    public static function files(): iterable
    {
        yield 'an MP3' => ['gespraech.mp3', 'audio/mpeg', 'mp3'];
        yield 'an M4A' => ['ton.m4a', 'audio/mp4', 'm4a'];
        yield 'a WAV' => ['gespraech.wav', 'audio/wav', 'wav'];
        yield 'an MP4' => ['film.mp4', 'video/mp4', 'mp4'];
        yield 'a GIF' => ['bewegt.gif', 'image/gif', 'gif'];
    }

    #[DataProvider('files')]
    public function testAFileIsStoredOnceUnderTheHashOfItsBytes(string $file, string $type, string $extension): void
    {
        $id = $this->imported(self::FIXTURES . "/$file");

        $version = $this->version($id);
        $bytes = $this->read("media/$id/{$version['name']}");
        self::assertSame([substr(hash('sha256', $bytes), 0, 16) . ".$extension", $type, filesize(self::FIXTURES . "/$file")], [$version['name'], $version['type'], $version['size']]);
        self::assertSame([$version['name'], 'media.json'], $this->filesIn($id), 'No widths, no WebP and no temp file.');
        self::assertSame($type === 'image/gif' ? [24, 16] : [null, null], [$version['width'] ?? null, $version['height'] ?? null]);
        self::assertSame([], array_diff(scandir("$this->site/content/.changes/tmp") ?: [], ['.', '..']));
        [$exitCode, $stdout] = $this->leporello(['check']);
        self::assertSame(0, $exitCode, $stdout);
    }

    public function testAnMp3AndAnAnimatedGifKeepEveryByte(): void
    {
        foreach (['gespraech.mp3', 'bewegt.gif'] as $file) {
            $id = $this->imported(self::FIXTURES . "/$file");

            self::assertSame((string) file_get_contents(self::FIXTURES . "/$file"), $this->read("media/$id/{$this->version($id)['name']}"), $file);
        }
    }

    public function testAFilmAndARecordingLoseThePlaceAndTheRestStaysWhereItWas(): void
    {
        foreach (['film.mp4' => ['loci', 'GPS(54.9079'], 'ton.m4a' => ['loci']] as $file => $places) {
            $before = (string) file_get_contents(self::FIXTURES . "/$file");
            $id = $this->imported(self::FIXTURES . "/$file");
            $after = $this->read("media/$id/{$this->version($id)['name']}");

            foreach ($places as $place) {
                self::assertStringContainsString($place, $before, 'The fixture says where it was made.');
                self::assertStringNotContainsString($place, $after);
            }
            self::assertSame(strlen($before), strlen($after), 'Nothing moved, so every offset into the samples still fits.');
        }
    }

    public function testThePlaceGoesWhereverACameraWritesIt(): void
    {
        $bytes = self::film('picture', implode('', [
            self::box('udta', self::box("\xA9xyz", "\0\x12\x15\xC7" . self::PLACE)),
            self::box('meta', 'com.apple.quicktime.location.ISO6709 ' . self::PLACE),
            self::box('gps ', self::PLACE),
        ])) . self::box('uuid', '<x:xmpmeta exif:GPSLatitude="54,54.4N"/>') . self::box('free', self::PLACE);
        $id = $this->imported($this->file('hafen.mp4', $bytes));

        $stored = $this->read("media/$id/{$this->version($id)['name']}");
        self::assertStringNotContainsString(self::PLACE, $stored);
        self::assertStringNotContainsString('GPSLatitude', $stored);
        self::assertStringContainsString('picture', $stored);
    }

    public function testATrackThatRecordsTheWayGoesWithItsSamples(): void
    {
        // As an iPhone, a GoPro or a drone does it: the coordinates are samples, beside those of the picture.
        $head = self::box('ftyp', 'isom', "\0\0\2\0", 'isommp41');
        $at = strlen($head) + 8;
        $way = self::track('meta', $at + 7, [strlen(self::PLACE), strlen(self::PLACE)]);
        $film = $head . self::box('mdat', 'picture' . self::PLACE . self::PLACE) . self::box('moov', self::track('vide', $at, [7]), $way);

        $id = $this->imported($this->file('weg.mp4', $film));

        $stored = $this->read("media/$id/{$this->version($id)['name']}");
        self::assertStringNotContainsString('54.9079', $stored);
        self::assertStringContainsString('picture', $stored);
        self::assertSame('video/mp4', $this->version($id)['type']);
    }

    public function testAPlaceInABoxThatOnlyBelongsOutsideMoovGoesToo(): void
    {
        $id = $this->imported($this->file('hafen.mp4', self::film('picture', self::box('mdat', self::PLACE)) . self::box('trak', self::PLACE)));

        $stored = $this->read("media/$id/{$this->version($id)['name']}");
        self::assertStringNotContainsString(self::PLACE, $stored);
        self::assertStringContainsString('picture', $stored);
    }

    public function testAFilmWhoseSamplesRunToTheEndOfTheFileIsTakenAsItIs(): void
    {
        // ISO 14496-12: a size of 0 means "to the end of the file", as an encoder writes it that streams its output.
        $head = self::box('ftyp', 'isom', "\0\0\2\0", 'isommp41');
        $offset = strlen($head) + strlen(self::box('moov', self::track('vide', 0, [7]))) + 8;
        $film = $head . self::box('moov', self::track('vide', $offset, [7])) . pack('N', 0) . 'mdatpicture';

        $id = $this->imported($this->file('strom.mp4', $film));

        self::assertSame($film, $this->read("media/$id/{$this->version($id)['name']}"));
    }

    public function testAGifLosesItsCommentsAndXmpAndKeepsItsLoop(): void
    {
        $gif = (string) file_get_contents(self::FIXTURES . '/bewegt.gif');
        $loop = (int) strpos($gif, "!\xFF\x0BNETSCAPE2.0");
        $comment = "!\xFE\x12" . self::PLACE . "\0";
        $id = $this->imported($this->file('bewegt.gif', substr($gif, 0, $loop) . $comment . "!\xFF\x0BXMP DataXMP\x12" . self::PLACE . "\0" . substr($gif, $loop)));

        self::assertSame($gif, $this->read("media/$id/{$this->version($id)['name']}"));
    }

    /** @return iterable<string, array{\Closure(string, int...): string, \Closure(string, int...): string}> what is wrong with the MP3, and what is stored, both from the sound MP3 and where its frames start */
    public static function damagedMp3s(): iterable
    {
        $html = '<script>alert(1)</script>';
        $lyrics = 'LYRICSBEGININD0000200ETT00004Lied000033LYRICS200';
        $whole = static fn (string $mp3): string => $mp3;

        yield 'its last frame is cut off' => [static fn (string $mp3): string => substr($mp3, 0, -20), static fn (string $mp3, int ...$frames): string => substr($mp3, 0, max(0, ...$frames))];
        yield 'one stray byte follows' => [static fn (string $mp3): string => "$mp3\x01", $whole];
        yield 'HTML follows' => [static fn (string $mp3): string => $mp3 . $html, $whole];
        yield 'a Lyrics3 tag follows' => [static fn (string $mp3): string => $mp3 . $lyrics, $whole];
        yield 'an ID3v1 tag and a stray byte follow' => [static fn (string $mp3): string => $mp3 . str_pad('TAGLied', 128, "\0") . "\n", static fn (string $mp3): string => $mp3 . str_pad('TAGLied', 128, "\0")];
        yield 'junk stands between its tag and its first frame' => [
            static fn (string $mp3, int ...$frames): string => substr($mp3, 0, $frames[0]) . $html . substr($mp3, $frames[0]),
            static fn (string $mp3, int ...$frames): string => substr($mp3, 0, $frames[0]) . str_repeat("\0", strlen($html)) . substr($mp3, $frames[0]),
        ];
        yield 'junk that starts like a frame stands between two' => [
            static fn (string $mp3, int ...$frames): string => substr($mp3, 0, $frames[9]) . "junk\xFF\xF3\x90\0<?php echo 1;" . substr($mp3, $frames[9]),
            static fn (string $mp3, int ...$frames): string => substr($mp3, 0, $frames[9]) . str_repeat("\0", 21) . substr($mp3, $frames[9]),
        ];
    }

    /**
     * @param \Closure(string, int...): string $damage
     * @param \Closure(string, int...): string $expected
     */
    #[DataProvider('damagedMp3s')]
    public function testAnMp3WithADamagedEndOrAGapIsCleanedAndTaken(\Closure $damage, \Closure $expected): void
    {
        $mp3 = (string) file_get_contents(self::FIXTURES . '/gespraech.mp3');
        $frames = self::frames($mp3);

        $id = $this->imported($this->file('lied.mp3', $damage($mp3, ...$frames)));

        self::assertSame(bin2hex($expected($mp3, ...$frames)), bin2hex($this->read("media/$id/{$this->version($id)['name']}")));
    }

    public function testAWavKeepsItsSoundAndLosesWhatIsWrittenBesideIt(): void
    {
        $before = (string) file_get_contents(self::FIXTURES . '/gespraech.wav');
        self::assertStringContainsString(self::PLACE, $before, 'The fixture says where it was made.');
        $id = $this->imported(self::FIXTURES . '/gespraech.wav');
        $after = $this->read("media/$id/{$this->version($id)['name']}");
        self::assertStringNotContainsString(self::PLACE, $after);
        self::assertSame([strlen($before), strstr($before, 'data')], [strlen($after), strstr($after, 'data')]);

        // Floats, an ID in place of the format's number, an odd length without its last byte, and a size left out while recording.
        foreach ([self::wav('floats..', format: 3, bits: 32), self::wav('xx', format: 0xFFFE, more: "\x16\0\x10\0\0\0\0\0\1\0" . str_repeat("\0", 14)), substr(self::wav('odd'), 0, -1)] as $wav) {
            $id = $this->imported($this->file('feld.wav', substr_replace($wav, "\0\0\0\0", 4, 4)));
            self::assertSame(substr_replace($wav, pack('V', strlen($wav) - 8), 4, 4), $this->read("media/$id/{$this->version($id)['name']}"));
        }
    }

    public function testAnOldAddressLeadsToAFilmInTheExportToo(): void
    {
        $film = $this->imported(self::FIXTURES . '/film.mp4');
        $this->redirectOldAddresses(['/wp-content/uploads/hafen.mp4' => $film]);
        $this->leporello(['build']);

        [$exitCode, $stdout] = $this->leporello(['export']);

        self::assertSame(0, $exitCode, $stdout);
        $url = "/media/$film/{$this->version($film)['name']}";
        self::assertFileEquals("$this->site$url", "$this->site/public$url", 'Only the old address leads to it, and it is there.');
        self::assertStringContainsString($url, $this->read('public/.htaccess'));
        self::assertStringContainsString($url, $this->read('public/wp-content/uploads/hafen.mp4/index.html'));
    }

    public function testTheBytesDecideTheTypeAndNotTheName(): void
    {
        foreach (['foto.jpg:logo.png' => 'image/jpeg', 'logo.png:foto.jpg' => 'image/png', 'gespraech.mp3:film.mp4' => 'audio/mpeg', 'film.mp4:brief.pdf' => 'video/mp4', 'foto.jpg:foto' => 'image/jpeg'] as $names => $type) {
            [$file, $name] = explode(':', $names);
            $id = $this->imported($this->file($name, (string) file_get_contents(self::FIXTURES . "/$file")));

            self::assertSame($type, $this->version($id)['type'], $names);
        }
    }

    /** @return iterable<string, array{string, string, string}> the name, the bytes and what the refusal says */
    public static function hostileFiles(): iterable
    {
        $mp3 = (string) file_get_contents(self::FIXTURES . '/gespraech.mp3');
        $film = (string) file_get_contents(self::FIXTURES . '/film.mp4');
        $gif = (string) file_get_contents(self::FIXTURES . '/bewegt.gif');
        $wav = (string) file_get_contents(self::FIXTURES . '/gespraech.wav');
        $php = '<?php system($_GET["c"]); ?>';
        $html = '<!doctype html><script>alert(1)</script>';
        $tagged = static fn (string $text): string => "ID3\3\0\0" . pack('N', strlen($text)) . $text;

        yield 'an MP3 with PHP in its tag' => ['lied.mp3', $tagged($php) . $mp3, 'holds PHP code'];
        yield 'an MP3 with more after its end than a slip leaves' => ['lied.mp3', $mp3 . str_repeat($html, 2000), 'does not end where the MP3 ends'];
        yield 'an MP3 with a gap wider than a slip leaves' => ['lied.mp3', $mp3 . str_repeat($html, 2000) . $mp3, 'does not end where the MP3 ends'];
        yield 'an MP3 of junk with a frame here and there' => ['lied.mp3', str_repeat(substr($mp3, self::frames($mp3)[1], self::frames($mp3)[3] - self::frames($mp3)[1]) . 'junk', 1100), 'does not end where the MP3 ends'];
        yield 'an MP3 of one frame' => ['lied.mp3', substr($mp3, self::frames($mp3)[0], self::frames($mp3)[1] - self::frames($mp3)[0]) . $html, 'does not end where the MP3 ends'];
        yield 'HTML behind an MP3\'s tag' => ['lied.mp3', $tagged('Titel') . $html, 'does not end where the MP3 ends'];
        yield 'an MP4 that is HTML' => ['film.mp4', $html, 'none of the files'];
        yield 'an MP4 that is HTML behind its first box' => ['film.mp4', self::box('ftyp', "isom\0\0\2\0") . $html, 'cut short or damaged'];
        yield 'an MP4 cut short' => ['film.mp4', substr($film, 0, -100), 'cut short or damaged'];
        yield 'an MP4 with a script after its end' => ['film.mp4', $film . $php, 'cut short or damaged'];
        yield 'an MP4 with PHP among its samples' => ['film.mp4', self::film($php), 'holds PHP code'];
        yield 'an MP4 without a film' => ['film.mp4', self::box('ftyp', "isom\0\0\2\0") . self::box('mdat', 'x'), 'no MP4 with a film or sound'];
        yield 'an MP4 with neither picture nor sound' => ['film.mp4', self::film('x', handler: 'text'), 'no MP4 with a film or sound'];
        yield 'a track whose samples are the boxes' => ['film.mp4', self::film('x', self::track('meta', 40, [90])), 'cut short or damaged'];
        yield 'a track whose samples lie before the file' => ['film.mp4', self::film('x', self::track('meta', -100, [90], wide: true)), 'cut short or damaged'];
        yield 'a track whose samples are the start of the file' => ['film.mp4', self::film('x', self::track('meta', 0, [8])), 'cut short or damaged'];
        yield 'a track whose samples are the picture' => ['film.mp4', self::film('picture', self::track('meta', 34, [3])), 'cut short or damaged'];
        yield 'a picture in a box that goes' => ['film.mp4', self::box('ftyp', 'isom', "\0\0\2\0") . self::box('free', 'picture') . self::box('mdat', 'x') . self::box('moov', self::track('vide', 24, [7])), 'cut short or damaged'];
        yield 'a box without an end that is not the last of the file' => ['film.mp4', self::film('x', pack('N', 0) . 'mdatx'), 'cut short or damaged'];
        yield 'a track with more samples than chunks' => ['film.mp4', self::film('x', self::box('trak', self::box('mdia', self::box('minf', self::box('stbl', self::box('stsz', pack('N*', 0, 0, 1, 1))))))), 'cut short or damaged'];
        yield 'a fragmented MP4' => ['film.mp4', self::film('x', self::box('mvex')), 'fragmented MP4'];
        yield 'a MOV' => ['film.mov', self::film('x', brand: 'qt  '), 'QuickTime film (MOV)'];
        yield 'a MOV with a size of 64 bits' => ['film.mp4', pack('N', 1) . 'ftyp' . pack('J', 28) . 'qt  ' . "\0\0\2\0" . 'qt  ' . substr(self::film('x'), 20), 'QuickTime film (MOV)'];
        yield 'a MOV named MP4' => ['film.mp4', self::film('x', brand: 'qt  '), 'QuickTime film (MOV)'];
        yield 'a film made of empty boxes' => ['film.mp4', self::film('x') . str_repeat(self::box('free'), 20_000), 'more parts than a film has'];
        yield 'a film as HEVC' => ['film.mp4', (string) file_get_contents(self::FIXTURES . '/hevc.mp4'), 'holds a picture as hvc1, which not every browser plays'];
        yield 'a film as AV1' => ['film.mp4', self::film('x', codec: 'av01'), 'holds a picture as av01'];
        yield 'a film as VP9' => ['film.mp4', self::film('x', codec: 'vp09'), 'holds a picture as vp09'];
        yield 'a recording as ALAC' => ['ton.m4a', (string) file_get_contents(self::FIXTURES . '/alac.m4a'), 'holds sound as alac, which not every browser plays'];
        yield 'a recording as Opus' => ['ton.mp4', (string) file_get_contents(self::FIXTURES . '/opus.mp4'), 'holds sound as Opus'];
        yield 'a film whose sound is Opus' => ['film.mp4', self::film('x', self::track('soun', 40, [1], 'Opus')), 'holds sound as Opus'];
        yield 'a WAV cut short' => ['ton.wav', substr($wav, 0, -100), 'cut short or damaged'];
        yield 'a WAV with a script after its end' => ['ton.wav', $wav . $php, 'cut short or damaged'];
        yield 'a WAV with PHP among its samples' => ['ton.wav', self::wav(data: $php), 'holds PHP code'];
        yield 'a WAV without sound' => ['ton.wav', 'RIFF' . pack('V', 28) . 'WAVE' . self::chunk('fmt ', pack('vvVVvv', 1, 1, 8000, 8000, 1, 8)), 'cut short or damaged'];
        yield 'a WAV with two sounds' => ['ton.wav', self::wav('x', self::chunk('data', 'yy')), 'cut short or damaged'];
        yield 'a WAV with ADPCM' => ['ton.wav', self::wav('x', format: 2, bits: 4), 'compressed sound'];
        yield 'a WAV that is HTML' => ['ton.wav', 'RIFF' . pack('V', strlen($html) + 4) . 'WAVE' . $html, 'cut short or damaged'];
        yield 'a WAV made of empty chunks' => ['ton.wav', self::wav('x', str_repeat(self::chunk('LIST', ''), 20_000)), 'cut short or damaged'];
        yield 'a GIF cut short' => ['bild.gif', substr($gif, 0, -30), 'does not end where the GIF ends'];
        yield 'a GIF with PHP after its end' => ['bild.gif', $gif . $php, 'does not end where the GIF ends'];
        yield 'a GIF that is only a header' => ['bild.gif', 'GIF89a' . $php . ';', 'does not end where the GIF ends'];
        yield 'an unknown file' => ['musik.ogg', 'OggS' . str_repeat("\0", 40), 'none of the files the library takes: JPEG, PNG, WebP, GIF, PDF, MP3, M4A, WAV and MP4'];
    }

    #[DataProvider('hostileFiles')]
    public function testAHostileOrBrokenFileIsRefusedAndNothingStays(string $name, string $bytes, string $message): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['media:import', $this->file($name, $bytes)]);

        self::assertSame([1, ''], [$exitCode, $stderr], $stdout);
        self::assertStringContainsString($message, self::string(self::decode($stdout)['error']));
        self::assertCount(2, glob("$this->site/media/md_*") ?: [], 'Only the fixture\'s own files.');
        self::assertSame([], array_diff(scandir("$this->site/content/.changes/tmp") ?: [], ['.', '..']));
    }

    public function testAFilmIsNeverInMemoryWhole(): void
    {
        self::writeLongFilm("$this->site.upload/lang.mp4", 60);

        [$exitCode, $stdout, $stderr] = $this->leporello(['media:import', "$this->site.upload/lang.mp4"], php: ['-d', 'memory_limit=24M']);

        self::assertSame([0, ''], [$exitCode, $stderr], $stdout);
        self::assertGreaterThan(60 << 20, $this->version(self::string(self::decode($stdout)['media']))['size']);
    }

    public function testAFilmOfMillionsOfSamplesStaysInMemory(): void
    {
        $head = self::box('ftyp', 'isom', "\0\0\2\0", 'isommp41');
        $sizes = str_repeat("\0", 4 * 4_000_000);
        $table = self::box('stbl', self::box('stsd', pack('N*', 0, 1), self::box('avc1', str_repeat("\0", 78))), self::box('stsc', pack('N*', 0, 1, 1, 4_000_000, 1)), self::box('stsz', pack('N*', 0, 0, 4_000_000), $sizes), self::box('stco', pack('N*', 0, 1, strlen($head) + 8)));
        $track = self::box('trak', self::box('tkhd', str_repeat("\0", 84)), self::box('mdia', self::box('mdhd', str_repeat("\0", 24)), self::box('hdlr', str_repeat("\0", 8), 'vide', str_repeat("\0", 13)), self::box('minf', $table)));
        file_put_contents("$this->site.upload/viele.mp4", $head . self::box('mdat', 'x') . self::box('moov', self::box('mvhd', str_repeat("\0", 100)), $track));

        [$exitCode, $stdout, $stderr] = $this->leporello(['media:import', "$this->site.upload/viele.mp4"], php: ['-d', 'memory_limit=64M']);

        self::assertSame([0, ''], [$exitCode, $stderr], $stdout);
    }

    public function testAReplacementKeepsTheKind(): void
    {
        $sound = $this->imported(self::FIXTURES . '/gespraech.mp3');

        [$exitCode, $stdout] = $this->leporello(['media:replace', $sound, self::FIXTURES . '/film.mp4']);
        self::assertSame([1, ['error' => 'film.mp4 replaces a sound file with a film; import it as a new file instead.']], [$exitCode, self::decode($stdout)]);

        [$exitCode, $stdout] = $this->leporello(['media:replace', $sound, self::FIXTURES . '/ton.m4a']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame('audio/mp4', $this->version($sound)['type']);
    }

    public function testAnImageFieldTakesAGifAndNoFilm(): void
    {
        $film = $this->imported(self::FIXTURES . '/film.mp4');
        $gif = $this->imported(self::FIXTURES . '/bewegt.gif');

        $answer = $this->tryPublish([['page' => self::KURS, 'field' => 'bild', 'before' => self::PHOTO, 'after' => $film]]);
        self::assertSame('invalid', $answer['result']);
        self::assertStringContainsString("$film is a film, where this Field takes an image", (string) json_encode($answer));

        $this->publish([['page' => self::KURS, 'field' => 'bild', 'before' => self::PHOTO, 'after' => $gif]]);
        file_put_contents("$this->site/site/templates/termin.php", '<?= $page->bild->img() ?>', FILE_APPEND);
        $this->leporello(['build']);
        [$exitCode, $stdout] = $this->leporello(['export']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertStringContainsString("<img src=\"/media/$gif/{$this->version($gif)['name']}\" width=\"24\" height=\"16\"", $this->read('public/termine/brotbackkurs/index.html'));
    }

    public function testAFileFieldGivesATemplateWhatAPlayerNeeds(): void
    {
        $this->addFileFields();
        [$sound, $pdf] = [$this->imported(self::FIXTURES . '/gespraech.mp3'), $this->imported(self::FIXTURES . '/flyer.pdf')];

        $answer = $this->tryPublish([['page' => self::KURS, 'field' => 'aufnahme', 'before' => null, 'after' => $pdf]]);
        self::assertStringContainsString("$pdf is a PDF, where this Field takes a sound file or a film", (string) json_encode($answer));
        $this->publish([
            ['page' => self::KURS, 'field' => 'aufnahme', 'before' => null, 'after' => $sound],
            ['page' => self::KURS, 'field' => 'unterlage', 'before' => null, 'after' => $pdf],
        ]);

        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);
        self::assertSame(0, $exitCode, $stdout);
        [$exitCode, $stdout] = $this->leporello(['export']);
        self::assertSame(0, $exitCode, $stdout);
        $name = $this->version($sound)['name'];
        $html = $this->read('public/termine/brotbackkurs/index.html');
        self::assertStringContainsString("<audio controls src=\"/media/$sound/$name\" data-type=\"audio/mpeg\"></audio> gespraech, MP3, 24 KB", $html);
        self::assertStringContainsString('Preisliste, PDF', $html, 'The library had the flyer under this title.');
        self::assertFileEquals("$this->site/media/$sound/$name", "$this->site/public/media/$sound/$name", 'The Export carries the sound file.');
        self::assertStringContainsString("AddType audio/mpeg .mp3\nAddType audio/mp4 .m4a\nAddType audio/wav .wav\nAddType video/mp4 .mp4\n", $this->read('public/.htaccess'));

        [$exitCode, $stdout] = $this->leporello(['media:delete', $sound]);
        self::assertSame(1, $exitCode, 'A file a Field holds is in use.');
        self::assertStringContainsString('is still used in one place', $stdout);
    }

    public function testAFileFieldOfAnUnknownTypeIsAMistakeInTheSchema(): void
    {
        $this->addFileFields("->types('audio', 'musik')");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('musik is no type of file: image, pdf, audio, video', $stdout);
    }

    public function testAFilmIsFoundByItsTitleAndCaptionWhileAListedPageHoldsIt(): void
    {
        $this->addFileFields();
        $film = $this->imported(self::FIXTURES . '/film.mp4');
        $this->publish([
            ['page' => $film, 'field' => 'title', 'before' => 'film', 'after' => 'Teigruhe im Zeitraffer'],
            ['page' => $film, 'field' => 'caption', 'before' => null, 'after' => 'Gefilmt in der Nachtschicht'],
        ]);
        self::assertSame(0, $this->search('Zeitraffer')['total'], 'No Page holds it yet.');

        $this->publish([['page' => self::KURS, 'field' => 'aufnahme', 'before' => null, 'after' => $film]]);

        foreach (['Zeitraffer', 'Nachtschicht'] as $query) {
            $result = $this->search($query);
            self::assertSame(1, $result['total'], $query);
            self::assertSame(["/media/$film/{$this->version($film)['name']}", 'Teigruhe im Zeitraffer'], [$result['hits'][0]['url'], $result['hits'][0]['title']]);
        }
    }

    protected function setUp(): void
    {
        self::copyTree(self::siteFixture(), $this->site = sys_get_temp_dir() . '/leporello-test-' . bin2hex(random_bytes(6)));
        mkdir("$this->site.upload");
    }

    protected function tearDown(): void
    {
        self::removeTree("$this->site.upload");
        self::removeTree($this->site);
    }

    /** Gives the Template `termin` a Field for sound and film and one for any file, and shows both. */
    private function addFileFields(string $types = "->types('audio', 'video')"): void
    {
        $schema = str_replace(
            ["use Leporello\\Schema\\FieldType;\n", "            Link::make('anmeldung', 'Anmeldung'),\n"],
            ["use Leporello\\Schema\\FieldType;\nuse Leporello\\Schema\\File;\n", "            Link::make('anmeldung', 'Anmeldung'),\n            File::make('aufnahme', 'Aufnahme')$types,\n            File::make('unterlage', 'Unterlage'),\n"],
            $this->read('site/schema.php'),
        );
        file_put_contents("$this->site/site/schema.php", $schema);
        file_put_contents("$this->site/site/templates/termin.php", <<<'PHP'

            <?php if ($page->aufnahme !== null): ?>
            <audio controls src="<?= $page->aufnahme->url() ?>" data-type="<?= $page->aufnahme->mime() ?>"></audio> <?= $page->aufnahme->title() ?>, <?= $page->aufnahme->type() ?>, <?= $page->aufnahme->size() ?>

            <?php endif ?>
            <?php if ($page->unterlage !== null): ?><p><?= $page->unterlage->title() ?>, <?= $page->unterlage->type() ?></p><?php endif ?>
            PHP, FILE_APPEND);
        $this->leporello(['build']);
    }

    /** @return list<int> where each frame of the fixture's MP3 starts, the first right after its tag and none shorter than 78 bytes */
    private static function frames(string $mp3): array
    {
        $size = unpack('C4', $mp3, 6);
        self::assertIsArray($size);
        $at = 10 + (self::int($size[1]) << 21 | self::int($size[2]) << 14 | self::int($size[3]) << 7 | self::int($size[4]));
        $frames = [];
        while ($at < strlen($mp3)) {
            self::assertSame("\xFF\xF3", substr($mp3, $at, 2));
            $frames[] = $at;
            $next = strpos($mp3, "\xFF\xF3", $at + 70);
            $at = $next === false ? strlen($mp3) : $next;
        }

        return $frames;
    }

    private static function int(mixed $value): int
    {
        self::assertIsInt($value);

        return $value;
    }

    private static function chunk(string $type, string $content): string
    {
        return $type . pack('V', strlen($content)) . $content . (strlen($content) % 2 === 1 ? "\0" : '');
    }

    /** A WAV of one channel whose samples are $data, with the chunks $after them. */
    private static function wav(string $data, string $after = '', int $format = 1, int $bits = 16, string $more = ''): string
    {
        $chunks = 'WAVE' . self::chunk('fmt ', pack('vvVVvv', $format, 1, 8000, 16000, 2, $bits) . $more) . self::chunk('data', $data) . $after;

        return 'RIFF' . pack('V', strlen($chunks)) . $chunks;
    }

    /** A file to import under the client's $name. */
    private function file(string $name, string $bytes): string
    {
        file_put_contents("$this->site.upload/$name", $bytes);

        return "$this->site.upload/$name";
    }

    private function imported(string $file): string
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['media:import', $file]);
        self::assertSame([0, ''], [$exitCode, $stderr], $stdout);

        return self::string(self::decode($stdout)['media']);
    }

    /** @return array{name: string, type: string, size: int, width?: int, height?: int} */
    private function version(string $id): array
    {
        /** @var array{name: string, type: string, size: int, width?: int, height?: int} $file */
        $file = self::decode($this->read("media/$id/media.json"))['file'];

        return $file;
    }

    /** @return list<string> */
    private function filesIn(string $id): array
    {
        return array_values(array_diff(scandir("$this->site/media/$id") ?: [], ['.', '..']));
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @param list<array<string, mixed>> $changes */
    private function publish(array $changes): void
    {
        $answer = $this->tryPublish($changes);
        self::assertSame('live', $answer['result'], (string) json_encode($answer));
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array<mixed> what `publish` answers
     */
    private function tryPublish(array $changes): array
    {
        $id = sprintf('cs_01JFQ8M3XK7T9V2B5N4R6W%04d', ++self::$changeSets);
        @mkdir("$this->site/content/.changes/pending", 0777, true);
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => $changes,
        ], JSON_THROW_ON_ERROR));

        return self::decode($this->leporello(['publish', $id])[1]);
    }
}
