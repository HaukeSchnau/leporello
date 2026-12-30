<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: the media library through `leporello media:*`, `publish` and `check`. */
final class MediaTest extends TestCase
{
    use CrashHarness;
    use FixtureSite;

    private const string FIXTURES = __DIR__ . '/fixtures/media';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HERO_BILD = 'inhalt/se_01JFQA0HER0000000000000000/bild';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string OLD_IMAGE = 'md_01JFQB00000000000000000000';
    private const string FIRST = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string SECOND = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';

    public function testImportingAJpegCreatesOneFolderWithTheFileAndItsRecordAsAChangeSet(): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['media:import', self::FIXTURES . '/foto.jpg']);

        self::assertSame('', $stderr);
        $answer = self::decode($stdout);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['result', 'id', 'seq', 'media'], array_keys($answer));
        self::assertSame(['live', 1], [$answer['result'], $answer['seq']]);
        $id = $answer['media'];
        self::assertIsString($id);
        self::assertMatchesRegularExpression('/\Amd_[0-9A-HJKMNP-TV-Z]{26}\z/', $id);
        self::assertSame([$id], $this->folders('media'));

        // The master is the upload made upright and stripped of metadata (ImageTest), named by its bytes.
        $master = $this->files("media/$id")[1] ?? '';
        $bytes = $this->read("media/$id/$master");
        $name = substr(hash('sha256', $bytes), 0, 16) . '.jpg';
        $stem = substr($name, 0, 16);
        self::assertSame(["$stem-12.webp", $name, 'media.json'], $this->files("media/$id"));
        $record = [
            'format' => 2,
            'id' => $id,
            'file' => ['name' => $name, 'type' => 'image/jpeg', 'size' => strlen($bytes), 'width' => 12, 'height' => 8],
            'fields' => ['title' => 'foto', 'alt' => null, 'caption' => null, 'credit' => null],
        ];
        self::assertSame(json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", $this->read("media/$id/media.json"));

        $entry = self::decode($this->read('content/.changes/log/0000/00000001.json'));
        self::assertSame($answer['id'], $entry['id']);
        self::assertSame([['page' => $id, 'field' => '$media', 'before' => null, 'after' => $record]], $entry['changes']);
        self::assertSame([], $this->files('content/.changes/pending'), 'An import goes live at once.');
        $this->assertCheckIsClean();
    }

    public function testAPdfIsImportedWithoutAPixelSize(): void
    {
        $id = $this->import('flyer.pdf');

        $file = self::decode($this->read("media/$id/media.json"))['file'];
        self::assertIsArray($file);
        self::assertSame(['name', 'type', 'size'], array_keys($file));
        self::assertSame('application/pdf', $file['type']);
        self::assertIsString($file['name']);
        self::assertStringEndsWith('.pdf', $file['name']);
    }

    /** @return iterable<string, array{string, string}> a file to plant under a client's name, and what the refusal says */
    public static function refusedUploads(): iterable
    {
        yield 'an SVG' => ['logo.svg', 'SVG'];
        yield 'an SVG under a JPEG name' => ['logo.svg:bild.jpg', 'none of the files the library takes'];
        yield 'a PHP file renamed to .jpg' => ['shell.php:bild.jpg', 'none of the files the library takes'];
        yield 'a PHP file' => ['shell.php', 'none of the files the library takes'];
        yield 'a JPEG with PHP after its end' => ['foto.jpg+php:bild.jpg', 'after its end'];
        yield 'a JPEG with PHP in a comment' => ['foto.jpg+comment:bild.jpg', 'PHP code'];
        yield 'a PDF with PHP after its end' => ['flyer.pdf+php:flyer.pdf', 'after its end'];
        yield 'a PNG with a PHAR stub inside' => ['logo.png+phar:logo.png', 'PHP code'];
        yield 'an empty file' => ['empty:bild.jpg', 'none of the files the library takes'];
        yield 'a double extension' => ['shell.php:bild.php.jpg', 'none of the files the library takes'];
    }

    #[DataProvider('refusedUploads')]
    public function testAFileThatIsNotAnAllowedTypeIsRefusedAndNothingIsWritten(string $upload, string $message): void
    {
        [$source, $name] = explode(':', $upload) + [1 => $upload];
        $php = "<?php system(\$_GET['c']); ?>";
        $bytes = match ($source) {
            'shell.php' => $php . "\n",
            'empty' => '',
            'foto.jpg+php' => $this->fixture('foto.jpg') . $php,
            // A comment segment right after the start of image: the JPEG still decodes.
            'foto.jpg+comment' => "\xFF\xD8\xFF\xFE" . pack('n', strlen($php) + 2) . $php . substr($this->fixture('foto.jpg'), 2),
            'flyer.pdf+php' => $this->fixture('flyer.pdf') . $php,
            'logo.png+phar' => substr($this->fixture('logo.png'), 0, 33) . self::pngChunk('tEXt', "c\0<?php __HALT_COMPILER(); ?>") . substr($this->fixture('logo.png'), 33),
            default => $this->fixture($source),
        };
        $file = "$this->site.upload/$name";
        mkdir(dirname($file));
        file_put_contents($file, $bytes);

        try {
            [$exitCode, $stdout] = $this->leporello(['media:import', $file]);
        } finally {
            unlink($file);
            rmdir(dirname($file));
        }

        self::assertSame(1, $exitCode, $stdout);
        $answer = self::decode($stdout);
        self::assertSame(['error'], array_keys($answer));
        self::assertIsString($answer['error']);
        self::assertStringContainsString($message, $answer['error']);
        self::assertStringContainsString($name, $answer['error']);
        self::assertSame([], $this->folders('media'));
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000001.json");
    }

    public function testManyFilesAndFoldersAreImportedInOneChangeSetWithoutTheOnesRefused(): void
    {
        $folder = "$this->site.upload";
        mkdir("$folder/kurse", 0777, true);
        copy(self::FIXTURES . '/foto.jpg', "$folder/1 Brot.jpg");
        copy(self::FIXTURES . '/logo.svg', "$folder/2 Logo.svg");
        copy(self::FIXTURES . '/foto-neu.jpg', "$folder/3 Zwei\nZeilen.jpg");
        copy(self::FIXTURES . '/foto.jpg', "$folder/4 Brot noch einmal.jpg");
        copy(self::FIXTURES . '/film.mp4', "$folder/kurse/Film.mp4");
        file_put_contents("$folder/.versteckt", 'x');
        // The fixture's library has the flyer as it is.
        $pdf = "$this->site.pdf";
        file_put_contents($pdf, $this->fixture('flyer.pdf') . "\n");

        try {
            [$exitCode, $stdout, $stderr] = $this->leporello(['media:import', $folder, $pdf, "$folder/fehlt.jpg"]);
        } finally {
            self::removeTree($folder);
            unlink($pdf);
        }

        self::assertSame([1, ''], [$exitCode, $stderr], $stdout);
        $answer = self::decode($stdout);
        self::assertSame(['live', 1], [$answer['result'], $answer['seq']]);
        self::assertIsArray($answer['files']);
        self::assertIsArray($answer['refused']);
        $ids = array_column($answer['files'], 'media');
        self::assertSame(["$folder/1 Brot.jpg", "$folder/4 Brot noch einmal.jpg", "$folder/kurse/Film.mp4", $pdf], array_column($answer['files'], 'file'));
        self::assertSame([true, false, true, true], array_column($answer['files'], 'new'));
        self::assertSame($ids[0], $ids[1], 'The same photo twice is one file.');
        self::assertSame(["$folder/2 Logo.svg", "$folder/3 Zwei\nZeilen.jpg", "$folder/fehlt.jpg"], array_column($answer['refused'], 'file'));
        self::assertStringContainsString('SVG', self::string(self::at($answer, 'refused', 0, 'error')));
        self::assertFalse(self::at($answer, 'files', 3, 'text'), 'Every PDF says whether its text was read.');

        $new = [$ids[0], $ids[2], $ids[3]];
        self::assertEqualsCanonicalizing($new, $this->folders('media'), 'A refused file leaves no folder behind.');
        $changes = self::decode($this->read('content/.changes/log/0000/00000001.json'))['changes'];
        self::assertIsArray($changes);
        self::assertSame($new, array_column($changes, 'page'));
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000002.json");
        $this->assertCheckIsClean();
    }

    public function testAFileWhosePublishIsRefusedLeavesNoFolderBehind(): void
    {
        file_put_contents("$this->site/content/.changes/format.json", '{"format": 1}');

        [$exitCode, $stdout] = $this->leporello(['media:import', self::FIXTURES . '/foto.jpg']);

        self::assertSame([1, 'format-mismatch'], [$exitCode, self::decode($stdout)['result'] ?? null], $stdout);
        self::assertSame([], $this->folders('media'));
    }

    public function testALaterImportTakesAwayWhatAKilledOneLeftADayAgo(): void
    {
        $folder = "$this->site.upload";
        mkdir($folder);
        copy(self::FIXTURES . '/foto.jpg', "$folder/1.jpg");
        copy(self::FIXTURES . '/film.mp4', "$folder/2.mp4");
        copy(self::FIXTURES . '/gespraech.mp3', "$folder/3.mp3");
        // Bytes a Page names, though their record was taken away by hand, and a file deleted a while ago.
        rename("$this->site/media/" . self::OLD_IMAGE . '/media.json', "$this->site.record");
        $deleted = $this->import('ton.m4a');
        self::assertSame(0, $this->leporello(['media:delete', $deleted])[0]);
        $kept = [self::OLD_IMAGE, $deleted];
        $everyFolder = fn (): array => array_map(basename(...), glob("$this->site/media/md_*") ?: []);
        $before = $everyFolder();
        $left = fn (): array => array_values(array_diff($everyFolder(), $before));

        // Killed once every file is stored, and again once their Change set is written but not live.
        $site = $this->snapshot();
        $points = self::crashPoints($this->leporello(['media:import', $folder], ['LEPORELLO_TEST_TRACE' => '1'])[2]);
        $this->restore($site);
        $stored = array_keys($points, 'stored', true)[2];
        self::assertSame(9, $this->leporello(['media:import', $folder], ['LEPORELLO_TEST_CRASH_AT' => (string) $stored])[0]);
        self::assertCount(3, $left());
        $written = array_keys(array_filter($points, static fn (string $name, int $point): bool => $name === 'temp-written' && $point > $stored, ARRAY_FILTER_USE_BOTH))[2];
        self::assertSame(9, $this->leporello(['media:import', $folder], ['LEPORELLO_TEST_CRASH_AT' => (string) $written])[0]);
        self::assertCount(1, $this->files('content/.changes/pending'));
        $orphans = $left();
        self::assertCount(6, $orphans);
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000003.json");

        $first = $this->import('gespraech.wav');
        self::assertEqualsCanonicalizing([...$orphans, $first], $left(), 'It may still run, so it gets a day.');

        foreach ([...$orphans, ...$kept] as $id) {
            touch("$this->site/media/$id", time() - 2 * 86400);
        }
        $second = $this->import('bewegt.gif');

        self::assertEqualsCanonicalizing([$first, $second], $left());
        self::assertSame([], $this->files('content/.changes/pending'));
        foreach ($kept as $id) {
            self::assertDirectoryExists("$this->site/media/$id");
        }
        self::removeTree($folder);
        rename("$this->site.record", "$this->site/media/" . self::OLD_IMAGE . '/media.json');
        $this->assertCheckIsClean();
    }

    /** A Page names one file of a dead import by hand, and a set that a rollback laid aside names bytes of its own. */
    public function testALaterImportKeepsEveryFileOfASetThatStays(): void
    {
        [$used, $beside, $aside, $dead] = array_map(static fn (int $n): string => "md_01JFQBDEAD000000000000000$n", [1, 2, 3, 4]);
        foreach ([$used, $beside, $aside, $dead] as $id) {
            mkdir("$this->site/media/$id");
            copy(self::FIXTURES . '/foto.jpg', "$this->site/media/$id/0123456789abcdef.jpg");
            touch("$this->site/media/$id", time() - 2 * 86400);
        }
        $file = "$this->site/content/termine/brotbackkurs/page.json";
        file_put_contents($file, str_replace(self::OLD_IMAGE, $used, (string) file_get_contents($file), $count));
        self::assertSame(1, $count);
        foreach (['pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z' => ['system:cli', $used, $beside], 'pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y1Z' => ['system:cli', $dead], 'set-aside/cs_01JFQ8M3XK7T9V2B5N4R6W8Y2Z' => ['user:anna', $aside]] as $set => [$author, $first]) {
            is_dir("$this->site/content/.changes/" . dirname($set)) || mkdir("$this->site/content/.changes/" . dirname($set));
            file_put_contents("$this->site/content/.changes/$set.json", json_encode(['id' => basename($set), 'status' => 'editing', 'format' => 2, 'author' => $author, 'changes' => array_map(
                static fn (string $id): array => ['page' => $id, 'field' => '$media', 'before' => null, 'after' => ['id' => $id]],
                $first === $used ? [$used, $beside] : [$first],
            )], JSON_THROW_ON_ERROR));
        }

        $this->import('film.mp4');

        self::assertSame([true, true, true, false], array_map(fn (string $id): bool => is_dir("$this->site/media/$id"), [$used, $beside, $aside, $dead]));
        self::assertSame(['cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json'], array_map(basename(...), glob("$this->site/content/.changes/pending/*.json") ?: []));
    }

    public function testALaterImportTakesAwayAnEmptyFolderADayOld(): void
    {
        // Killed after the import made the folder and before it stored the file.
        [$old, $new] = ["$this->site/media/md_01JFQBEMPTY000000000000001", "$this->site/media/md_01JFQBEMPTY000000000000002"];
        mkdir($old);
        mkdir($new);
        touch($old, time() - 2 * 86400);

        $this->import('foto.jpg');

        self::assertSame([false, true], [is_dir($old), is_dir($new)]);
    }

    public function testAnImportThatStillRunsKeepsItsFoldersHoweverOldTheyAre(): void
    {
        $env = ['LEPORELLO_TEST_PAUSE_AT' => 'stored:3', 'LEPORELLO_TEST_PHPSTAN' => 'skip'] + getenv();
        $running = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'media:import', self::FIXTURES . '/film.mp4', self::FIXTURES . '/foto.jpg'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->site, $env);
        self::assertIsResource($running);
        $until = microtime(true) + 10;
        while ($this->folders('media') === [] && microtime(true) < $until) {
            usleep(20_000);
        }
        [$film] = $this->folders('media');
        touch("$this->site/media/$film", time() - 2 * 86400);

        $this->import('gespraech.mp3');
        $answer = self::decode((string) stream_get_contents($pipes[1]));
        proc_close($running);

        self::assertSame('live', $answer['result']);
        self::assertSame($film, self::at($answer, 'files', 0, 'media'));
        $this->assertCheckIsClean();
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function fullDisks(): iterable
    {
        yield 'while a photo is stored, after others were' => [3, 900, 40];
        yield 'while the Change set of many small files is written' => [40, 4, 8];
    }

    /**
     * A limit on the size of a file stands in for a full disk: the write that reaches it fails.
     *
     * @param int $count how many pictures, each larger than the one before
     * @param int $size the width of the last one in pixels
     * @param int $limit in KiB
     */
    #[DataProvider('fullDisks')]
    public function testAnImportWhoseWriteFailsLeavesNothingBehindAndRunsAgain(int $count, int $size, int $limit): void
    {
        $folder = "$this->site.upload";
        mkdir($folder);
        for ($i = 1; $i <= $count; $i++) {
            $image = imagecreatetruecolor(max(1, intdiv($size * $i, $count)), max(1, intdiv($size * $i, $count)));
            self::assertInstanceOf(\GdImage::class, $image);
            imagefill($image, 0, 0, $i * 5);
            for ($line = 0; $line < imagesx($image); $line += 3) {
                imageline($image, $line, 0, 0, $line, ($line * 7919 + $i * 5) % 0xFFFFFF);
            }
            imagepng($image, sprintf('%s/%02d.png', $folder, $i));
        }

        try {
            [$exitCode, $stdout, $stderr] = $this->leporello(['media:import', $folder], wrapper: ['bash', '-c', "trap '' XFSZ; ulimit -f $limit; exec \"\$@\"", 'bash']);

            self::assertNotSame(0, $exitCode, $stdout);
            self::assertStringContainsString('Could not write', $stdout . $stderr);
            self::assertSame([], $this->folders('media'));
            self::assertSame([], $this->files('content/.changes/tmp'));
            self::assertSame([], is_dir("$this->site/content/.changes/pending") ? $this->files('content/.changes/pending') : []);
            self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000001.json");

            [$exitCode, $stdout] = $this->leporello(['media:import', $folder]);
            self::assertSame([0, 1], [$exitCode, self::decode($stdout)['seq'] ?? null], $stdout);
            self::assertCount($count, $this->folders('media'));
        } finally {
            self::removeTree($folder);
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function stoppedImports(): iterable
    {
        yield 'with files left' => [['film.mp4', 'foto.jpg']];
        yield 'at the last file' => [['film.mp4']];
    }

    /** @param list<string> $files */
    #[DataProvider('stoppedImports')]
    public function testAnImportStoppedInTheMiddleLeavesNothingBehind(array $files): void
    {
        $env = ['LEPORELLO_TEST_PAUSE_AT' => 'stored:20'] + getenv();
        $running = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'media:import', ...array_map(static fn (string $file): string => self::FIXTURES . "/$file", $files)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->site, $env);
        self::assertIsResource($running);
        $until = microtime(true) + 20;
        while ($this->folders('media') === [] && microtime(true) < $until) {
            usleep(20_000);
        }
        self::assertCount(1, $this->folders('media'));

        // Ctrl+C. It ends the pause too.
        proc_terminate($running, SIGINT);
        $stdout = (string) stream_get_contents($pipes[1]);

        self::assertSame(1, proc_close($running), $stdout);
        self::assertStringContainsString('stopped', self::string(self::decode($stdout)['error']));
        self::assertSame([], $this->folders('media'));
        self::assertSame([], $this->files('content/.changes/tmp'));
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000001.json");
    }

    /** @return iterable<string, array{string}> */
    public static function filesSentAgain(): iterable
    {
        yield 'a photo, whose master is made again' => ['foto.jpg'];
        yield 'a film' => ['film.mp4'];
        yield 'a recording' => ['gespraech.mp3'];
    }

    #[DataProvider('filesSentAgain')]
    public function testAFileTheLibraryHasIsNotStoredAgain(string $fixture): void
    {
        $id = $this->import($fixture);

        [$exitCode, $stdout] = $this->leporello(['media:import', self::FIXTURES . "/$fixture"]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['result' => 'known', 'media' => $id], self::decode($stdout));
        self::assertSame([$id], $this->folders('media'));

        self::assertSame(0, $this->leporello(['media:delete', $id])[0]);
        self::assertNotSame($id, $this->import($fixture), 'A deleted file is no longer in the library.');
    }

    public function testDeletingAReferencedFileIsRefusedWithEveryReferenceUntilTheyAreGone(): void
    {
        $id = $this->import('foto.jpg');
        $this->publish(self::FIRST, [
            ['page' => self::BACKSTUBE, 'field' => self::HERO_BILD, 'lang' => 'de', 'before' => self::OLD_IMAGE, 'after' => $id],
            ['page' => self::KURS, 'field' => 'bild', 'lang' => 'de', 'before' => self::OLD_IMAGE, 'after' => $id],
        ]);
        $record = $this->read("media/$id/media.json");

        [$exitCode, $stdout] = $this->leporello(['media:delete', $id]);

        self::assertSame(1, $exitCode, $stdout);
        $answer = self::decode($stdout);
        self::assertSame('invalid', $answer['result']);
        self::assertSame([[
            'page' => $id,
            'field' => '$media',
            'message' => 'is still used in 2 places; remove every reference first', 'code' => 'stillUsed',
            'uses' => [['page' => self::BACKSTUBE, 'field' => self::HERO_BILD], ['page' => self::KURS, 'field' => 'bild']],
        ]], $answer['problems']);
        self::assertSame($record, $this->read("media/$id/media.json"));
        self::assertSame([], $this->files('content/.changes/pending'), 'A refused delete leaves no Change set behind.');
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000003.json");

        $this->publish(self::SECOND, [
            ['page' => self::BACKSTUBE, 'field' => self::HERO_BILD, 'lang' => 'de', 'before' => $id, 'after' => null],
            // The course's image is required, so it goes back to the one it had.
            ['page' => self::KURS, 'field' => 'bild', 'lang' => 'de', 'before' => $id, 'after' => self::OLD_IMAGE],
        ]);
        [$exitCode, $stdout] = $this->leporello(['media:delete', $id]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['live', 4, $id], [self::decode($stdout)['result'], self::decode($stdout)['seq'], self::decode($stdout)['media']]);
        self::assertFileDoesNotExist("$this->site/media/$id/media.json");
        $entry = self::decode($this->read('content/.changes/log/0000/00000004.json'));
        self::assertSame([['page' => $id, 'field' => '$media', 'before' => json_decode($record, true), 'after' => null]], $entry['changes']);
        $name = self::string(self::at(json_decode($record, true), 'file', 'name'));
        self::assertFileExists("$this->site/media/$id/$name", 'The bytes stay until history is pruned.');
    }

    public function testAReferenceMadeByHandBlocksTheDeleteToo(): void
    {
        $id = $this->import('foto.jpg');
        self::assertSame(0, $this->leporello(['media:uses'])[0]);
        $file = 'content/termine/brotbackkurs/page.json';
        file_put_contents("$this->site/$file", str_replace(self::OLD_IMAGE, $id, $this->read($file)));

        [$exitCode, $stdout] = $this->leporello(['media:delete', $id]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([['page' => self::KURS, 'field' => 'bild']], self::at(self::decode($stdout), 'problems', 0, 'uses'));
        self::assertFileExists("$this->site/media/$id/media.json");
    }

    public function testAReferenceInRichTextOrATranslationAlsoBlocksTheDelete(): void
    {
        $id = $this->import('flyer.pdf');
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Preisliste', 'marks' => [['type' => 'link', 'attrs' => ['href' => "$id#page=2"]]]],
        ]]]];
        $kurs = self::decode($this->read('content/termine/brotbackkurs/page.json'));
        $this->publish(self::FIRST, [
            ['page' => self::KURS, 'field' => 'teaser', 'lang' => 'de', 'before' => self::at($kurs, 'fields', 'teaser'), 'after' => $doc],
        ]);

        [$exitCode, $stdout] = $this->leporello(['media:delete', $id]);

        self::assertSame(1, $exitCode, $stdout);
        $problems = self::decode($stdout)['problems'];
        self::assertSame([['page' => self::KURS, 'field' => 'teaser']], self::at($problems, 0, 'uses'));
    }

    public function testAChangeSetThatDeletesThePageUsingAFileMayDeleteTheFileToo(): void
    {
        $id = $this->import('foto.jpg');
        $this->publish(self::FIRST, [['page' => self::KURS, 'field' => 'bild', 'lang' => 'de', 'before' => self::OLD_IMAGE, 'after' => $id]]);
        $kurs = json_decode($this->read('content/termine/brotbackkurs/page.json'));
        $record = json_decode($this->read("media/$id/media.json"));

        $this->publish(self::SECOND, [
            ['page' => self::KURS, 'field' => '$path', 'before' => 'termine/brotbackkurs', 'after' => null],
            ['page' => self::KURS, 'field' => '$page', 'before' => $kurs, 'after' => null],
            ['page' => $id, 'field' => '$media', 'before' => $record, 'after' => null],
        ]);

        self::assertDirectoryDoesNotExist("$this->site/content/termine/brotbackkurs");
        self::assertFileDoesNotExist("$this->site/media/$id/media.json");
    }

    public function testRecoveryKeepsAFileThatAPageUsesByHandSinceTheCrash(): void
    {
        $id = $this->import('foto.jpg');
        $record = $this->read("media/$id/media.json");
        $this->writePending(self::FIRST, [['page' => $id, 'field' => '$media', 'before' => json_decode($record), 'after' => null]]);
        $this->killOnceLive(self::FIRST);
        $file = 'content/termine/brotbackkurs/page.json';
        file_put_contents("$this->site/$file", str_replace(self::OLD_IMAGE, $id, $this->read($file)));

        [$exitCode, $stdout] = $this->leporello(['adopt']);

        self::assertSame([0, 'live'], [$exitCode, self::decode($stdout)['result'] ?? null], $stdout);
        self::assertSame($record, $this->read("media/$id/media.json"));
        $this->assertCheckIsClean();
    }

    public function testRecoveryKeepsAMetadataFieldEditedByHandSinceTheCrash(): void
    {
        $id = $this->import('foto.jpg');
        $this->writePending(self::FIRST, [
            ['page' => $id, 'field' => 'alt', 'before' => null, 'after' => 'Ein Brot'],
            ['page' => $id, 'field' => 'credit', 'before' => null, 'after' => 'Foto: Anna'],
        ]);
        $this->killOnceLive(self::FIRST);
        file_put_contents("$this->site/media/$id/media.json", str_replace('"alt": null', '"alt": "Von Hand"', $this->read("media/$id/media.json")));

        [$exitCode, $stdout] = $this->leporello(['adopt']);

        self::assertSame([0, 'live'], [$exitCode, self::decode($stdout)['result'] ?? null], $stdout);
        $fields = self::at(self::decode($this->read("media/$id/media.json")), 'fields');
        self::assertSame(['Von Hand', 'Foto: Anna'], [self::at($fields, 'alt'), self::at($fields, 'credit')]);
        self::assertSame([['page' => $id, 'field' => 'alt', 'lang' => 'de', 'before' => 'Ein Brot', 'after' => 'Von Hand']], self::decode($this->read('content/.changes/log/0000/00000003.json'))['changes']);
    }

    public function testReplacingAFileKeepsItsIdAndTheOldBytes(): void
    {
        $id = $this->import('foto.jpg');
        $before = self::decode($this->read("media/$id/media.json"));
        $old = self::string(self::at($before, 'file', 'name'));
        $oldFiles = $this->files("media/$id");
        $oldBytes = $this->read("media/$id/$old");

        [$exitCode, $stdout] = $this->leporello(['media:replace', $id, self::FIXTURES . '/foto-neu.jpg']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['live', 2, $id], [self::decode($stdout)['result'], self::decode($stdout)['seq'], self::decode($stdout)['media']]);
        self::assertSame([$id], $this->folders('media'));
        $after = self::decode($this->read("media/$id/media.json"));
        $new = self::string(self::at($after, 'file', 'name'));
        self::assertNotSame($old, $new);
        self::assertSame([], array_values(array_diff($oldFiles, $this->files("media/$id"))), 'The old version keeps its files.');
        self::assertSame($oldBytes, $this->read("media/$id/$old"));
        self::assertSame(substr(hash('sha256', $this->read("media/$id/$new")), 0, 16) . '.jpg', $new);
        self::assertSame(self::at($before, 'fields'), self::at($after, 'fields'));
        $entry = self::decode($this->read('content/.changes/log/0000/00000002.json'));
        self::assertSame([['page' => $id, 'field' => '$file', 'before' => $before['file'], 'after' => $after['file']]], $entry['changes']);
    }

    public function testReplacingAFileWithTheSameBytesIsRefused(): void
    {
        $id = $this->import('foto.jpg');

        [$exitCode, $stdout] = $this->leporello(['media:replace', $id, self::FIXTURES . '/foto.jpg']);

        self::assertSame(1, $exitCode, $stdout);
        $error = self::decode($stdout)['error'];
        self::assertIsString($error);
        self::assertStringContainsString('already', $error);
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000002.json");
    }

    /** @return iterable<string, array{string, string, string}> the file, its replacement and the message */
    public static function replacementsOfAnotherKind(): iterable
    {
        yield 'an image by a PDF' => ['foto.jpg', 'flyer.pdf', 'flyer.pdf replaces an image with a PDF; import it as a new file instead.'];
        yield 'a PDF by an image' => ['flyer.pdf', 'logo.png', 'logo.png replaces a PDF with an image; import it as a new file instead.'];
    }

    #[DataProvider('replacementsOfAnotherKind')]
    public function testReplacingAFileWithOneOfAnotherKindIsRefusedAndNothingIsWritten(string $file, string $replacement, string $message): void
    {
        $id = $this->import($file);
        $record = $this->read("media/$id/media.json");
        $files = $this->files("media/$id");

        [$exitCode, $stdout] = $this->leporello(['media:replace', $id, self::FIXTURES . "/$replacement"]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame(['error' => $message], self::decode($stdout));
        self::assertSame($record, $this->read("media/$id/media.json"));
        self::assertSame($files, $this->files("media/$id"), 'The replacement\'s bytes are not stored.');
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000002.json");
    }

    public function testAChangeSetThatReplacesAnImageWithAPdfIsInvalid(): void
    {
        $id = $this->import('foto.jpg');
        $pdf = $this->import('flyer.pdf');
        $image = self::at(self::decode($this->read("media/$id/media.json")), 'file');
        $flyer = self::at(self::decode($this->read("media/$pdf/media.json")), 'file');
        self::assertIsArray($flyer);
        $name = self::string($flyer['name']);
        copy("$this->site/media/$pdf/$name", "$this->site/media/$id/$name");
        $this->writePending(self::FIRST, [['page' => $id, 'field' => '$file', 'before' => $image, 'after' => $flyer]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame(['result' => 'invalid', 'id' => self::FIRST, 'problems' => [
            ['page' => $id, 'field' => '$file', 'message' => 'replaces an image with a PDF; import it as a new file instead', 'code' => 'invalidValue'],
        ]], self::decode($stdout));
    }

    public function testAnIndexRebuiltFromScratchMatchesTheIncrementalOne(): void
    {
        $first = $this->import('foto.jpg');
        [$exitCode, $stdout] = $this->leporello(['media:uses']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(1, self::decode($stdout)['seq']);
        $second = $this->import('film.mp4');
        $this->publish(self::FIRST, [
            ['page' => self::BACKSTUBE, 'field' => self::HERO_BILD, 'lang' => 'de', 'before' => self::OLD_IMAGE, 'after' => $first],
            ['page' => self::KURS, 'field' => 'anmeldung', 'lang' => 'de', 'before' => 'mailto:kurse@example.org', 'after' => $second],
        ]);
        $this->leporello(['media:replace', $first, self::FIXTURES . '/foto-neu.jpg']);
        $this->publish(self::SECOND, [['page' => self::KURS, 'field' => 'bild', 'lang' => 'de', 'before' => self::OLD_IMAGE, 'after' => $first]]);

        [$exitCode, $incremental] = $this->leporello(['media:uses']);
        self::assertSame(0, $exitCode, $incremental);
        $index = $this->read('storage/state/media-uses.json');
        [$exitCode, $rebuilt] = $this->leporello(['media:uses', '--rebuild']);

        self::assertSame(0, $exitCode, $rebuilt);
        self::assertSame($incremental, $rebuilt);
        self::assertSame($index, $this->read('storage/state/media-uses.json'));
        $uses = [
            $first => [['page' => self::BACKSTUBE, 'field' => self::HERO_BILD], ['page' => self::KURS, 'field' => 'bild']],
            $second => [['page' => self::KURS, 'field' => 'anmeldung']],
        ];
        ksort($uses);
        self::assertSame(['seq' => 5, 'uses' => $uses], self::decode($rebuilt));
    }

    public function testAltTextInGermanAndEnglishGoesThroughChangeSetsAndTheEnglishTurnsStale(): void
    {
        $id = $this->import('foto.jpg');
        $this->publish(self::FIRST, [
            ['page' => $id, 'field' => 'alt', 'lang' => 'de', 'before' => null, 'after' => 'Hände kneten Teig'],
            // Hashed from no German at all, as an author who wrote both at once would.
            ['page' => $id, 'field' => 'alt', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Hands kneading dough', 'source' => self::source(null)]],
        ]);

        $record = self::decode($this->read("media/$id/media.json"));
        self::assertSame('Hände kneten Teig', self::at($record, 'fields', 'alt'));
        $current = ['value' => 'Hands kneading dough', 'source' => self::source('Hände kneten Teig')];
        self::assertSame(['en' => ['alt' => $current]], $record['translations']);
        $this->assertCheckIsClean();

        $this->publish(self::SECOND, [['page' => $id, 'field' => 'alt', 'lang' => 'de', 'before' => 'Hände kneten Teig', 'after' => 'Teig auf dem Tisch']]);

        [$exitCode, $stdout] = $this->leporello(['check']);
        self::assertSame(0, $exitCode, 'A Stale translation does not fail check.');
        self::assertSame([['file' => "media/$id/media.json", 'page' => $id, 'lang' => 'en', 'field' => 'alt']], self::decode($stdout)['stale']);
        self::assertSame($current, self::at(self::decode($this->read("media/$id/media.json")), 'translations', 'en', 'alt'));
    }

    public function testCheckFlagsEveryReferenceToAMediaIdWithNoFile(): void
    {
        $gone = 'md_01JFQB0000000000000000G0NE';
        $kurs = $this->read('content/termine/brotbackkurs/page.json');
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Preisliste', 'marks' => [['type' => 'link', 'attrs' => ['href' => "$gone#page=2"]]]],
        ]]]];
        $edited = self::decode($kurs);
        self::assertIsArray($edited['fields']);
        $edited['fields']['bild'] = $gone;
        $edited['fields']['teaser'] = $doc;
        file_put_contents("$this->site/content/termine/brotbackkurs/page.json", json_encode($edited, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        $message = "references $gone, which is not in the media library";
        self::assertSame([
            ['file' => 'content/termine/brotbackkurs/page.json', 'page' => self::KURS, 'field' => 'teaser', 'message' => $message],
            ['file' => 'content/termine/brotbackkurs/page.json', 'page' => self::KURS, 'field' => 'bild', 'message' => $message],
        ], self::decode($stdout)['content']);
    }

    public function testCheckReportsAHandEditToMediaJsonAsDriftAndAdoptRecordsIt(): void
    {
        $id = $this->import('foto.jpg');
        $this->publish(self::FIRST, [['page' => $id, 'field' => 'alt', 'lang' => 'de', 'before' => null, 'after' => 'Hände kneten Teig']]);
        $logged = self::decode($this->read("media/$id/media.json"));
        $edited = $logged;
        self::assertIsArray($edited['fields']);
        $edited['fields']['alt'] = 'Von Hand geändert';
        $edited['fields']['credit'] = 'Anna';
        file_put_contents("$this->site/media/$id/media.json", json_encode($edited, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        $at = ['path' => "media/$id/media.json", 'page' => $id];
        self::assertSame([
            $at + ['field' => 'alt', 'lang' => 'de', 'now' => 'Von Hand geändert', 'after' => 'Hände kneten Teig', 'seq' => 2, 'id' => self::FIRST],
            $at + ['field' => 'credit', 'lang' => 'de', 'now' => 'Anna', 'after' => null, 'seq' => 1, 'id' => self::at(self::decode($this->read('content/.changes/log/0000/00000001.json')), 'id')],
        ], self::decode($stdout)['drift']);

        [$exitCode, $stdout] = $this->leporello(['adopt']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['live', 3], [self::decode($stdout)['result'], self::decode($stdout)['seq']]);
        $entry = self::decode($this->read('content/.changes/log/0000/00000003.json'));
        self::assertSame([
            ['page' => $id, 'field' => 'alt', 'lang' => 'de', 'before' => 'Hände kneten Teig', 'after' => 'Von Hand geändert'],
            ['page' => $id, 'field' => 'credit', 'lang' => 'de', 'before' => null, 'after' => 'Anna'],
        ], $entry['changes']);
        $this->assertCheckIsClean();
    }

    public function testAHandDeletedOrRestoredRecordIsDriftOfTheWholeFile(): void
    {
        $id = $this->import('foto.jpg');
        $record = self::decode($this->read("media/$id/media.json"));
        $import = self::string(self::at(self::decode($this->read('content/.changes/log/0000/00000001.json')), 'id'));
        unlink("$this->site/media/$id/media.json");

        [, $stdout] = $this->leporello(['check']);

        self::assertSame([['path' => "media/$id/media.json", 'page' => $id, 'field' => '$media', 'lang' => null, 'now' => null, 'after' => $record, 'seq' => 1, 'id' => $import]], self::decode($stdout)['drift']);
        [$exitCode, $stdout] = $this->leporello(['adopt']);
        self::assertSame(0, $exitCode, $stdout);
        $this->assertCheckIsClean();

        file_put_contents("$this->site/media/$id/media.json", json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        [, $stdout] = $this->leporello(['check']);
        self::assertSame('$media', self::at(self::decode($stdout), 'drift', 0, 'field'));
        self::assertSame([null, $record], [self::at(self::decode($stdout), 'drift', 0, 'after'), self::at(self::decode($stdout), 'drift', 0, 'now')]);
    }

    public function testPublishRefusesAReferenceToAFileTheLibraryDoesNotHold(): void
    {
        $missing = 'md_01JFQZ00000000000000000000';

        [$exitCode, $stdout] = $this->publishAnswer(self::FIRST, [['page' => self::KURS, 'field' => 'bild', 'lang' => 'de', 'before' => self::OLD_IMAGE, 'after' => $missing]]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([['page' => self::KURS, 'field' => 'bild', 'message' => "references $missing, which is not in the media library", 'code' => 'missingMedia']], self::decode($stdout)['problems']);
        self::assertSame(self::OLD_IMAGE, self::at(self::decode($this->read('content/termine/brotbackkurs/page.json')), 'fields', 'bild'));
    }

    public function testAnImageFieldThatRequiresAltTextRefusesAFileWithoutIt(): void
    {
        $schema = "$this->site/site/schema.php";
        file_put_contents($schema, str_replace("Image::make('bild', 'Bild')->required(),", "Image::make('bild', 'Bild')->required()->requireAlt(),", (string) file_get_contents($schema)));
        $this->assertCheckIsClean();
        $id = $this->import('foto.jpg');

        [$exitCode, $stdout] = $this->publishAnswer(self::FIRST, [['page' => self::KURS, 'field' => 'bild', 'lang' => 'de', 'before' => self::OLD_IMAGE, 'after' => $id]]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([['page' => self::KURS, 'field' => 'bild', 'message' => "$id has no alt text, which this Field requires", 'code' => 'invalidValue']], self::decode($stdout)['problems']);

        $this->publish(self::SECOND, [['page' => $id, 'field' => 'alt', 'lang' => 'de', 'before' => null, 'after' => 'Hände kneten Teig']]);
        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);
        self::assertSame(0, $exitCode, $stdout);
        $this->assertCheckIsClean();

        // Emptying the alt text the Field requires is refused at the file's alt, with the places that require it.
        [$exitCode, $stdout] = $this->publishAnswer('cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B', [['page' => $id, 'field' => 'alt', 'lang' => 'de', 'before' => 'Hände kneten Teig', 'after' => null]]);
        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([['page' => $id, 'field' => 'alt', 'message' => 'is required where a Page shows this file', 'code' => 'altRequired', 'uses' => [['page' => self::KURS, 'field' => 'bild']]]], self::decode($stdout)['problems']);
        $this->assertCheckIsClean();

        // A hand edit still gets past Publish, and check reports it at the Page.
        $record = self::decode($this->read("media/$id/media.json"));
        self::assertIsArray($record['fields']);
        $record['fields']['alt'] = null;
        file_put_contents("$this->site/media/$id/media.json", json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        [$exitCode, $stdout] = $this->leporello(['check']);
        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([['file' => 'content/termine/brotbackkurs/page.json', 'page' => self::KURS, 'field' => 'bild', 'message' => "$id has no alt text, which this Field requires"]], self::decode($stdout)['content']);
        self::assertTrue(self::at(self::decode($this->read('build/schema.json')), 'templates', 'termin', 'fields', 4, 'requireAlt'));
    }

    /** @return iterable<string, array{string, ?string, mixed, string}> */
    public static function invalidMetadataChanges(): iterable
    {
        yield 'a Field a media file does not have' => ['farbe', 'de', 'rot', 'is not a Field of a media file'];
        yield 'alt text on two lines' => ['alt', 'de', "Brot\nTeig", 'must be one line'];
        yield 'a language the Site does not translate into' => ['alt', 'fr', ['value' => 'Pain', 'source' => '0000000000000000'], 'does not translate into fr'];
    }

    #[DataProvider('invalidMetadataChanges')]
    public function testAnInvalidMetadataChangeIsRefusedWithItsPath(string $field, ?string $lang, mixed $after, string $message): void
    {
        $id = $this->import('foto.jpg');
        $record = $this->read("media/$id/media.json");
        $this->writePending(self::FIRST, [['page' => $id, 'field' => $field, 'lang' => $lang, 'before' => null, 'after' => $after]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode, $stdout);
        $answer = self::decode($stdout);
        self::assertSame('invalid', $answer['result']);
        $problem = self::at($answer, 'problems', 0);
        self::assertIsArray($problem);
        self::assertSame([$id, $field], [$problem['page'], $problem['field']]);
        self::assertIsString($problem['message']);
        self::assertStringContainsString($message, $problem['message']);
        self::assertSame($record, $this->read("media/$id/media.json"));
    }

    public function testAMetadataChangeOnAFileThatIsGoneConflicts(): void
    {
        $missing = 'md_01JFQB0M1SS1NG000000000000';
        $this->writePending(self::FIRST, [['page' => $missing, 'field' => 'alt', 'lang' => 'de', 'before' => null, 'after' => 'Brot']]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame(
            ['result' => 'conflicted', 'id' => self::FIRST, 'conflicts' => [['page' => $missing, 'field' => 'alt', 'now' => null, 'reason' => 'noMedia']]],
            self::decode($stdout),
        );
    }

    public function testAMetadataChangePublishesAndRevertsToIdenticalFiles(): void
    {
        $id = $this->import('foto.jpg');
        $original = $this->read("media/$id/media.json");
        $this->publish(self::FIRST, [['page' => $id, 'field' => 'credit', 'lang' => 'de', 'before' => null, 'after' => 'Foto: Anna']]);
        $this->publish(self::SECOND, [['page' => $id, 'field' => 'credit', 'lang' => 'de', 'before' => 'Foto: Anna', 'after' => null]], ['reverts' => self::FIRST]);

        self::assertSame($original, $this->read("media/$id/media.json"));
    }

    private function import(string $fixture): string
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', self::FIXTURES . "/$fixture"]);
        self::assertSame(0, $exitCode, $stdout);
        $id = self::decode($stdout)['media'];
        self::assertIsString($id);

        return $id;
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @param array<string, string> $extra
     */
    private function publish(string $id, array $changes, array $extra = []): void
    {
        $this->writePending($id, $changes, $extra);
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array{int, string, string}
     */
    private function publishAnswer(string $id, array $changes): array
    {
        $this->writePending($id, $changes);

        return $this->leporello(['publish', $id]);
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @param array<string, string> $extra
     */
    private function writePending(string $id, array $changes, array $extra = []): void
    {
        @mkdir($this->site . '/content/.changes/pending');
        file_put_contents($this->site . "/content/.changes/pending/$id.json", json_encode(
            ['id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', ...$extra, 'changes' => $changes],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");
    }

    private function assertCheckIsClean(): void
    {
        [$exitCode, $stdout] = $this->leporello(['check']);
        self::assertSame(['config' => [], 'schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'render' => [], 'clockReads' => [], 'pending' => [], 'stale' => []], self::decode($stdout));
        self::assertSame(0, $exitCode);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(self::FIXTURES . "/$name");
    }

    private static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    /** The source hash as the spec defines it, for strings and `null`. */
    private static function source(?string $value): string
    {
        return substr(hash('sha256', json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
    }

    /** @return list<string> the folders in $folder under the Site that the fixture does not have, sorted; none when it is missing */
    private function folders(string $folder): array
    {
        $fixture = @scandir(__DIR__ . "/fixtures/site/$folder") ?: [];

        return array_values(array_filter(array_diff($this->files($folder), $fixture), fn (string $entry) => is_dir("$this->site/$folder/$entry")));
    }

    /** @return list<string> */
    private function files(string $folder): array
    {
        $entries = @scandir("$this->site/$folder") ?: [];

        return array_values(array_diff($entries, ['.', '..']));
    }

    /** The value at $keys inside a decoded JSON array. */
    private static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
