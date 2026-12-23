<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 1: `leporello pull` against a remote that answers whatever a test plants, standing in for a
 * Site that was broken into. Every name in the zip and in each media record is untrusted: pull
 * refuses the whole snapshot before it writes anything, and never writes outside the Site.
 */
final class PullSafetyTest extends TestCase
{
    use FixtureSite {
        setUp as private setUpFixtureSite;
        tearDown as private tearDownFixtureSite;
    }

    private const string TOKEN = 'lps_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    private const string OUTSIDE = 'leporello-pull-outside';

    /** The fake remote's folder: its router, the snapshot it answers, its media and its request log. */
    private string $remote;

    /** @var resource */
    private $server;

    private string $address;

    protected function setUp(): void
    {
        $this->setUpFixtureSite();
        $this->remote = "$this->site.remote";
        mkdir($this->remote);
        self::copyTree("$this->site/media", "$this->remote/media");
        file_put_contents("$this->remote/router.php", <<<'PHP'
            <?php
            $folder = __DIR__;
            $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            file_put_contents("$folder/requests.log", "{$_SERVER['REQUEST_METHOD']} $path\n", FILE_APPEND);
            if ($path === '/_leporello/snapshot') {
                header('Content-Type: application/zip');
                readfile("$folder/snapshot.zip");
            } elseif (str_starts_with($path, '/media/') && !str_contains($path, '..') && is_file("$folder$path")) {
                readfile("$folder$path");
            } else {
                http_response_code(404);
            }
            PHP);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $this->address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $server = proc_open([PHP_BINARY, '-S', $this->address, "$this->remote/router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        $this->server = $server;
        $deadline = microtime(true) + 10;
        while (($socket = @stream_socket_client("tcp://$this->address", $code, $error, 1)) === false && microtime(true) < $deadline) {
            usleep(20_000);
        }
        self::assertIsResource($socket, 'The fake remote did not start.');
        fclose($socket);
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        self::removeTree($this->remote);
        @unlink(dirname($this->site) . '/' . self::OUTSIDE . '.txt');
        $this->tearDownFixtureSite();
    }

    /** @return iterable<string, array{string}> */
    public static function untrustedEntries(): iterable
    {
        yield 'a parent folder' => ['../' . self::OUTSIDE . '.txt'];
        yield 'a parent folder inside content' => ['content/../../' . self::OUTSIDE . '.txt'];
        yield 'a parent folder inside a Page path' => ['content/home/../../../' . self::OUTSIDE . '/page.json'];
        yield 'backslashes' => ['content/..\\..\\' . self::OUTSIDE . '/page.json'];
        yield 'an absolute path' => ['/tmp/' . self::OUTSIDE . '.txt'];
        yield 'an account' => ['storage/accounts/us_01JFQ9BEN00000000000000000.json'];
        yield 'the HTML cache' => ['cache/index.html'];
        yield 'a temp file' => ['content/.changes/tmp/0123456789abcdef.tmp'];
        yield 'the lock' => ['content/.changes/lock'];
        yield 'a Page path no URL can have' => ['content/Home/page.json'];
        yield 'media bytes' => ['media/md_01JFQB00000000000000000000/06d0819da0373ed5.jpg'];
        yield 'a script in a media folder' => ['media/md_01JFQB00000000000000000000/shell.php'];
    }

    #[DataProvider('untrustedEntries')]
    public function testASnapshotWithAnEntryOutsideTheAllowlistIsRefusedWhole(string $name): void
    {
        $this->plantSnapshot([$name => '<?php echo "pwned";']);
        $before = $this->tree($this->site);

        [$exitCode, $stdout] = $this->pull();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('is not a snapshot entry', $stdout);
        self::assertSame($before, $this->tree($this->site), 'Nothing in the Site changed.');
        self::assertFileDoesNotExist(dirname($this->site) . '/' . self::OUTSIDE . '.txt');
        self::assertFileDoesNotExist('/tmp/' . self::OUTSIDE . '.txt');
        self::assertSame(['POST /_leporello/snapshot'], $this->requests(), 'No media is fetched for a refused snapshot.');
    }

    public function testAMediaRecordNamingAFileOutsideItsFolderIsRefused(): void
    {
        $record = json_decode($this->read('media/md_01JFQB00000000000000000000/media.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertIsArray($record['file']);
        $record['file']['name'] = '../../../' . self::OUTSIDE . '.jpg';
        $this->plantSnapshot(['media/md_01JFQB00000000000000000000/media.json' => (string) json_encode($record)]);
        $before = $this->tree($this->site);

        [$exitCode, $stdout] = $this->pull();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('media/md_01JFQB00000000000000000000/media.json', $stdout);
        self::assertSame($before, $this->tree($this->site));
        self::assertSame(['POST /_leporello/snapshot'], $this->requests());
    }

    public function testMediaBytesThatAreNotTheVersionTheyAreNamedForAreRefused(): void
    {
        $this->plantSnapshot([]);
        self::removeTree("$this->site/media");
        file_put_contents("$this->remote/media/md_01JFQD00000000000000000000/0c57c5334ee55103.pdf", "%PDF-1.4\nsomething else\n%%EOF\n");
        $before = $this->tree("$this->site/content");

        [$exitCode, $stdout] = $this->pull();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('0c57c5334ee55103.pdf', $stdout);
        self::assertSame($before, $this->tree("$this->site/content"), 'The Content stays as it was.');
        self::assertFileDoesNotExist("$this->site/media/md_01JFQD00000000000000000000/0c57c5334ee55103.pdf");
        self::assertSame([], glob("$this->site/media/*/media.json"), 'No record arrives without its bytes.');
    }

    public function testAnAnswerThatIsNoZipIsRefused(): void
    {
        file_put_contents("$this->remote/snapshot.zip", '<!doctype html><title>Wartungsarbeiten</title>');
        $before = $this->tree($this->site);

        [$exitCode, $stdout] = $this->pull();

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame($before, $this->tree($this->site));
    }

    public function testTheTokenNeverTravelsOverPlainHttpToAnotherHost(): void
    {
        [$exitCode, $stdout] = $this->leporello(['pull', 'http://backstube-moewe.test'], env: ['LEPORELLO_SNAPSHOT_TOKEN' => self::TOKEN]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('https', $stdout);
    }

    /**
     * The fixture Site's own Content as a snapshot, with $entries added or replaced.
     *
     * @param array<string, string> $entries
     */
    private function plantSnapshot(array $entries): void
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open("$this->remote/snapshot.zip", \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($this->tree($this->site) as $path => $bytes) {
            if (preg_match('~^content/(?:.+/page\.json|\.changes/format\.json)$|^media/md_[^/]+/media\.json$~', $path) === 1) {
                $zip->addFromString($path, $bytes);
            }
        }
        foreach ($entries as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        self::assertTrue($zip->close());
    }

    /** @return array{int, string, string} */
    private function pull(): array
    {
        return $this->leporello(['pull', "http://$this->address"], env: ['LEPORELLO_SNAPSHOT_TOKEN' => self::TOKEN]);
    }

    /** @return list<string> each request the fake remote got, as `<method> <path>` */
    private function requests(): array
    {
        return file("$this->remote/requests.log", FILE_IGNORE_NEW_LINES) ?: [];
    }

    /** @return array<string, string> every file's bytes under $folder, by path, sorted */
    private function tree(string $folder, string $prefix = ''): array
    {
        $files = [];
        foreach (array_diff(scandir($folder) ?: [], ['.', '..']) as $entry) {
            $files += is_dir("$folder/$entry") ? $this->tree("$folder/$entry", "$prefix$entry/") : ["$prefix$entry" => (string) file_get_contents("$folder/$entry")];
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
