<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: the media library through `leporello media:*`, `publish` and `check`. */
final class MediaTest extends TestCase
{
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

        $bytes = (string) file_get_contents(self::FIXTURES . '/foto.jpg');
        $name = substr(hash('sha256', $bytes), 0, 16) . '.jpg';
        self::assertSame([$name, 'media.json'], $this->files("media/$id"));
        self::assertSame($bytes, $this->read("media/$id/$name"), 'The bytes are stored as they came.');
        $record = [
            'format' => 1,
            'id' => $id,
            'file' => ['name' => $name, 'type' => 'image/jpeg', 'size' => strlen($bytes), 'width' => 12, 'height' => 8],
            'fields' => ['title' => null, 'alt' => null, 'caption' => null, 'credit' => null],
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
        yield 'an SVG under a JPEG name' => ['logo.svg:bild.jpg', 'is not a JPEG'];
        yield 'a PHP file renamed to .jpg' => ['shell.php:bild.jpg', 'is not a JPEG'];
        yield 'a PHP file' => ['shell.php', 'only JPEG, PNG, WebP and PDF'];
        yield 'a PNG under a JPEG name' => ['logo.png:bild.jpg', 'is not a JPEG'];
        yield 'a JPEG with PHP after its end' => ['foto.jpg+php:bild.jpg', 'after its end'];
        yield 'a JPEG with PHP in a comment' => ['foto.jpg+comment:bild.jpg', 'PHP code'];
        yield 'a PDF with PHP after its end' => ['flyer.pdf+php:flyer.pdf', 'after its end'];
        yield 'a PNG with a PHAR stub inside' => ['logo.png+phar:logo.png', 'PHP code'];
        yield 'an empty file' => ['empty:bild.jpg', 'is not a JPEG'];
        yield 'a double extension' => ['shell.php:bild.php.jpg', 'is not a JPEG'];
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
            'message' => 'is still used in 2 places; remove every reference first',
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
        $name = substr(hash('sha256', $this->fixture('foto.jpg')), 0, 16) . '.jpg';
        self::assertSame($this->fixture('foto.jpg'), $this->read("media/$id/$name"), 'The bytes stay until history is pruned.');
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

    public function testReplacingAFileKeepsItsIdAndTheOldBytes(): void
    {
        $id = $this->import('foto.jpg');
        $old = substr(hash('sha256', $this->fixture('foto.jpg')), 0, 16) . '.jpg';
        $new = substr(hash('sha256', $this->fixture('foto-neu.jpg')), 0, 16) . '.jpg';
        $before = self::decode($this->read("media/$id/media.json"));

        [$exitCode, $stdout] = $this->leporello(['media:replace', $id, self::FIXTURES . '/foto-neu.jpg']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['live', 2, $id], [self::decode($stdout)['result'], self::decode($stdout)['seq'], self::decode($stdout)['media']]);
        self::assertSame([$id], $this->folders('media'));
        $names = [$new, $old];
        sort($names);
        self::assertSame([...$names, 'media.json'], $this->files("media/$id"));
        self::assertSame($this->fixture('foto.jpg'), $this->read("media/$id/$old"));
        self::assertSame($this->fixture('foto-neu.jpg'), $this->read("media/$id/$new"));
        $after = self::decode($this->read("media/$id/media.json"));
        self::assertSame($new, self::at($after, 'file', 'name'));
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
            ['page' => $id, 'field' => '$file', 'message' => 'replaces an image with a PDF; import it as a new file instead'],
        ]], self::decode($stdout));
    }

    public function testAnIndexRebuiltFromScratchMatchesTheIncrementalOne(): void
    {
        $first = $this->import('foto.jpg');
        [$exitCode, $stdout] = $this->leporello(['media:uses']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(1, self::decode($stdout)['seq']);
        $second = $this->import('flyer.pdf');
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
     * @param array<string, string> $extra
     */
    private function writePending(string $id, array $changes, array $extra = []): void
    {
        @mkdir($this->site . '/content/.changes/pending');
        file_put_contents($this->site . "/content/.changes/pending/$id.json", json_encode(
            ['id' => $id, 'status' => 'editing', 'format' => 1, 'author' => 'user:anna', ...$extra, 'changes' => $changes],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");
    }

    private function assertCheckIsClean(): void
    {
        [$exitCode, $stdout] = $this->leporello(['check']);
        self::assertSame(['schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'render' => [], 'clockReads' => [], 'pending' => [], 'stale' => []], self::decode($stdout));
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

    /** @return list<string> the folders in $folder under the Site, sorted; none when it is missing */
    private function folders(string $folder): array
    {
        return array_values(array_filter($this->files($folder), fn (string $entry) => is_dir("$this->site/$folder/$entry")));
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
