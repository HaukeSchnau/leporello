<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache: the search index a Publish writes in the docroot is served at `/search/` as
 * static files, for the browser client to fetch: the manifest revalidated every time, a version's
 * files cached for good, and the gzip bytes as they are, for the client to inflate.
 */
#[Group('apache')]
final class SearchApacheTest extends TestCase
{
    use ApacheWebspace {
        setUp as startWebspace;
    }

    protected function setUp(): void
    {
        // Some hosts mark .gz files as gzip-encoded, and a browser would then inflate them before the client does.
        $this->httpdDirectives = 'AddEncoding x-gzip .gz';
        $this->startWebspace();
    }

    public function testTheIndexIsServedAsStaticFilesWithTheirCacheRules(): void
    {
        [$exitCode, $stdout] = $this->leporello(['due']);
        self::assertSame(0, $exitCode, $stdout);
        $manifest = self::decode($this->read('search/de/manifest.json'));
        self::assertIsString($manifest['version']);
        self::assertIsArray($manifest['shards']);
        self::assertIsString($manifest['shards'][0]);
        $shard = "search/de/{$manifest['version']}/t/" . bin2hex($manifest['shards'][0]) . '.gz';

        $answer = $this->get('/search/de/manifest.json');
        self::assertSame(200, $answer['status'], $this->serverLog());
        self::assertSame('search/de/manifest.json', $this->lastServed(), 'Apache serves the file itself, not PHP.');
        self::assertSame($this->read('search/de/manifest.json'), $answer['body']);
        self::assertSame('application/json', $answer['headers']['content-type'] ?? null);
        self::assertSame('no-cache', $answer['headers']['cache-control'] ?? null);

        foreach ([$shard, "search/de/{$manifest['version']}/m/0.gz", "search/de/{$manifest['version']}/f/0.gz"] as $file) {
            $answer = $this->get("/$file");
            self::assertSame(200, $answer['status'], $file);
            self::assertSame($file, $this->lastServed());
            self::assertSame($this->read($file), $answer['body'], 'The gzip bytes as written.');
            self::assertArrayNotHasKey('content-encoding', $answer['headers'], $file);
            self::assertSame('application/gzip', $answer['headers']['content-type'] ?? null);
            self::assertSame('public, max-age=31536000, immutable', $answer['headers']['cache-control'] ?? null);
            self::assertSame('nosniff', $answer['headers']['x-content-type-options'] ?? null);
        }
    }

    public function testNothingElseUnderSearchIsServed(): void
    {
        $this->leporello(['due']);
        $version = self::decode($this->read('search/de/manifest.json'))['version'];
        self::assertIsString($version);
        file_put_contents("$this->site/search/de/notes.php", '<?php echo "ran";');
        file_put_contents("$this->site/search/de/$version/t/notes.txt", 'notes');

        foreach (['/search/', '/search/de/', "/search/de/$version/", "/search/de/$version/t/", '/search/de/notes.php', "/search/de/$version/t/notes.txt", '/search/de/manifest.json.bak', '/search/xx/manifest.json'] as $path) {
            $answer = $this->get($path);
            self::assertContains($answer['status'], [404, 410], $path);
            self::assertStringNotContainsString('ran', $answer['body'], $path);
        }
    }
}
