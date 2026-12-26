<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seams 1 and 2: `leporello pull` in a Site's repository brings home the Content of a real Site on
 * Apache, through the snapshot endpoint and the public media URLs that `.htaccess` serves.
 */
#[Group('apache')]
final class PullTest extends TestCase
{
    use SiteConfig;
    use ApacheWebspace {
        setUp as private setUpWebspace;
        tearDown as private tearDownWebspace;
    }

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string PUBLISHED = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';
    private const string PROPOSAL = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string WAITING = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B';
    private const string STRAY_MEDIA = 'md_01JFQZ00000000000000000000';

    /** The Site's repository on the developer's machine that pulls. */
    private string $local;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        // The test reaches the Site as localhost, since the Site's own host name resolves nowhere here.
        $this->configure(['hosts' => ['backstube-moewe.test', 'localhost']]);
        // One request on the Site's host rewrites .htaccess with the new host list.
        self::assertSame(200, $this->get('/')['status'], $this->serverLog());

        $this->local = sys_get_temp_dir() . '/leporello-local-' . bin2hex(random_bytes(6));
        self::copyTree(__DIR__ . '/fixtures/site', $this->local);
    }

    protected function tearDown(): void
    {
        if (isset($this->local) && is_dir($this->local)) {
            self::removeTree($this->local);
        }
        $this->tearDownWebspace();
    }

    public function testPullBringsTheSitesContentAndMediaHomeAndCheckPassesOnIt(): void
    {
        $photo = $this->importPhoto();
        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/film.mp4']);
        self::assertSame(0, $exitCode, $stdout);
        $this->publishTitle();
        $this->plantProposal();
        $this->plantWaitingUpload();
        // The developer's copy is out of date: a Page and a media file the Site no longer has, no media
        // bytes at all, and a where-used index that claims to be current.
        self::copyTree("$this->local/content/kontakt", "$this->local/content/alt");
        self::removeTree("$this->local/media");
        mkdir("$this->local/media/" . self::STRAY_MEDIA, 0777, true);
        copy(__DIR__ . '/fixtures/site/media/md_01JFQD00000000000000000000/media.json', "$this->local/media/" . self::STRAY_MEDIA . '/media.json');
        mkdir("$this->local/storage/state", 0777, true);
        file_put_contents("$this->local/storage/state/media-uses.json", '{"seq": 2, "uses": {}}');

        [$exitCode, $stdout, $stderr] = $this->pull($this->createSnapshotToken());

        self::assertSame(0, $exitCode, $stdout . $stderr);
        self::assertSame(['pages' => 5, 'pending' => 1, 'log' => 3, 'media' => 4, 'fetched' => 5], self::decode($stdout));
        $content = $this->contentFiles($this->site);
        self::assertArrayHasKey('content/.changes/pending/' . self::WAITING . '.json', $content);
        self::assertFileDoesNotExist("$this->local/content/.changes/pending/" . self::WAITING . '.json', 'The bytes of an upload that waits don\'t come along, so neither does its set.');
        unset($content['content/.changes/pending/' . self::WAITING . '.json']);
        self::assertSame($content, $this->contentFiles($this->local), 'Pages, pending, log and format are the Site\'s, byte for byte, and nothing else.');
        self::assertContains('content/.changes/pending/' . self::PROPOSAL . '.json', array_keys($content));
        self::assertSame($this->mediaFiles($this->site), $this->mediaFiles($this->local), 'Every record and the bytes of each current version, its widths included.');
        self::assertArrayHasKey("$photo/media.json", $this->mediaFiles($this->local));
        self::assertFileDoesNotExist("$this->local/storage/state/media-uses.json", 'The where-used index is rebuilt from the pulled Content.');
        [$exitCode, $uses] = $this->local(['media:uses']);
        self::assertSame(0, $exitCode, $uses);
        self::assertArrayHasKey('md_01JFQB00000000000000000000', (array) (self::decode($uses)['uses'] ?? []));

        [$exitCode, $check] = $this->local(['check']);
        self::assertSame(0, $exitCode, $check);

        [$exitCode, $again] = $this->pull($this->createSnapshotToken());
        self::assertSame(0, $exitCode, $again);
        self::assertSame(0, self::decode($again)['fetched'] ?? null, 'Bytes already at home are not fetched again.');

        // A version cut short at home comes again.
        $media = $this->mediaFiles($this->site);
        $version = current(preg_grep('~/[0-9a-f]{16}\.(?:jpg|pdf)\z~', array_keys($media)) ?: []);
        self::assertIsString($version);
        file_put_contents("$this->local/media/$version", '');
        [$exitCode, $again] = $this->pull($this->createSnapshotToken());
        self::assertSame(0, $exitCode, $again);
        self::assertSame(1, self::decode($again)['fetched'] ?? null);
        self::assertSame($media, $this->mediaFiles($this->local));
    }

    public function testPullWithoutAValidTokenChangesNothing(): void
    {
        $before = $this->tree($this->local);

        [$noToken, $stdout] = $this->pull(null);
        self::assertSame(1, $noToken, $stdout);
        self::assertStringContainsString('LEPORELLO_SNAPSHOT_TOKEN', $stdout);

        [$assistantLike, $stdout] = $this->pull('lep_' . str_repeat('A', 43));
        self::assertSame(1, $assistantLike, $stdout);
        self::assertStringContainsString('401', $stdout);

        self::assertSame($before, $this->tree($this->local));
    }

    private function importPhoto(): string
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/foto.jpg']);
        self::assertSame(0, $exitCode, $stdout);
        $id = self::decode($stdout)['media'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    private function publishTitle(): void
    {
        $this->writePending(self::PUBLISHED, 'approved', 'Backstube Möwe – Brot & Kuchen', 'Willkommen am Hafen');
        [$exitCode, $stdout] = $this->leporello(['publish', self::PUBLISHED]);
        self::assertSame(0, $exitCode, $stdout);
    }

    private function plantProposal(): void
    {
        $this->writePending(self::PROPOSAL, 'proposed', 'Willkommen am Hafen', 'Moin');
    }

    /** What the panel leaves on the server while the rest of an upload is on its way. */
    private function plantWaitingUpload(): void
    {
        $record = self::decode((string) file_get_contents(__DIR__ . '/fixtures/site/media/md_01JFQD00000000000000000000/media.json'));
        $record['id'] = 'md_01JFQZ00000000000000000001';
        $change = ['page' => $record['id'], 'field' => '$media', 'before' => null, 'after' => $record];
        file_put_contents("$this->site/content/.changes/pending/" . self::WAITING . '.json', (string) json_encode(['id' => self::WAITING, 'format' => 2, 'status' => 'editing', 'author' => 'user:anna', 'createdAt' => '2026-12-18T09:12:00Z', 'updatedAt' => '2026-12-18T09:12:00Z', 'baseSeq' => 3, 'rev' => 1, 'changes' => [$change]]));
    }

    private function writePending(string $id, string $status, string $before, string $after): void
    {
        is_dir("$this->site/content/.changes/pending") || mkdir("$this->site/content/.changes/pending", 0777, true);
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode([
            'id' => $id,
            'status' => $status,
            'format' => 2,
            'author' => 'mcp:tk_01JFQ9N0B0DY00000000000000',
            'createdAt' => '2026-12-20T10:00:00Z',
            'changes' => [['page' => self::HOME, 'field' => 'title', 'before' => $before, 'after' => $after]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    private function createSnapshotToken(): string
    {
        [$exitCode, $stdout] = $this->leporello(['snapshot-token:create', 'Laptop']);
        self::assertSame(0, $exitCode, $stdout);
        $secret = self::decode($stdout)['secret'] ?? null;
        self::assertIsString($secret);

        return $secret;
    }

    /** @return array{int, string, string} */
    private function pull(?string $token): array
    {
        return $this->local(['pull', 'http://localhost:' . substr($this->address, strrpos($this->address, ':') + 1)], $token === null ? [] : ['LEPORELLO_SNAPSHOT_TOKEN' => $token]);
    }

    /**
     * `leporello` in the developer's repository.
     *
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{int, string, string}
     */
    private function local(array $arguments, array $env = []): array
    {
        $environment = $env + getenv();
        unset($environment['LEPORELLO_SNAPSHOT_TOKEN']);
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/leporello', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->local, $env + $environment);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /** @return array<string, string> the bytes of every Page, pending Change set, log entry and the format, by path from the Site's root */
    private function contentFiles(string $root): array
    {
        $files = array_filter($this->tree("$root/content"), static fn (string $path): bool => preg_match('~(?:^|/)page\.json$|^\.changes/(?:format\.json|pending/|log/)~', $path) === 1, ARRAY_FILTER_USE_KEY);
        $prefixed = [];
        foreach ($files as $path => $bytes) {
            $prefixed["content/$path"] = $bytes;
        }

        return $prefixed;
    }

    /**
     * @return array<string, string> SHA-256 of each record and each file of bytes under media/, by
     *     path; not the text read from a PDF, which the Site does not serve
     */
    private function mediaFiles(string $root): array
    {
        $files = array_filter($this->tree("$root/media"), static fn (string $path): bool => !str_ends_with($path, '.txt'), ARRAY_FILTER_USE_KEY);

        return array_map(static fn (string $bytes): string => hash('sha256', $bytes), $files);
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
