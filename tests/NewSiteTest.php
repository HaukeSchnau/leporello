<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello new` starts a Site from nothing, and the first write to an empty `content/` settles its format. */
final class NewSiteTest extends TestCase
{
    use FixtureSite;

    private const string FOTO = __DIR__ . '/fixtures/media/foto.jpg';

    public function testANewSitePassesCheckBuildsAndTakesItsFirstPhoto(): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['new', 'website']);
        self::assertSame([0, ''], [$exitCode, $stderr], $stdout);
        self::assertSame(['cd website', 'composer install', 'vendor/bin/leporello serve'], self::decode($stdout)['next']);

        $fixture = $this->site;
        $this->site = "$fixture/website";
        try {
            [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);
            self::assertSame(0, $exitCode, $stdout);
            self::assertSame([], array_merge(...array_values(array_map(self::problems(...), self::decode($stdout)))));
            [$exitCode, $stdout] = $this->leporello(['build']);
            self::assertSame(0, $exitCode, $stdout);
            self::assertDirectoryDoesNotExist("$this->site/content/.changes/log/0000", 'Nothing has changed yet, so its history is empty.');

            [$exitCode, $stdout] = $this->leporello(['media:import', self::FOTO]);
            self::assertSame([0, 1], [$exitCode, self::decode($stdout)['seq'] ?? null], $stdout);

            [$exitCode, $stdout] = $this->leporello(['new', '.']);
            self::assertSame(1, $exitCode);
            self::assertStringContainsString('has a site/ already', $stdout);
        } finally {
            $this->site = $fixture;
        }
    }

    public function testNewKeepsTheComposerFileThatInstalledIt(): void
    {
        mkdir("$this->site/website");
        file_put_contents("$this->site/website/composer.json", '{"name": "backstube-moewe/website"}');

        [$exitCode, $stdout] = $this->leporello(['new', 'website']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame('{"name": "backstube-moewe/website"}', $this->read('website/composer.json'));
        self::assertFileExists("$this->site/website/content/home/page.json");
    }

    /** @return iterable<string, array{string}> */
    public static function whatIsThere(): iterable
    {
        yield 'Pages' => ['content'];
        yield 'media records, whose format nobody knows' => ['media'];
    }

    #[DataProvider('whatIsThere')]
    public function testNewLeavesAFolderWithContentAlone(string $there): void
    {
        mkdir("$this->site/website/$there", 0777, true);

        [$exitCode, $stdout] = $this->leporello(['new', 'website']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString("has a $there/ already", $stdout);
        self::assertSame(['.', '..', $there], scandir("$this->site/website"));
    }

    public function testNewThatCannotWriteTakesBackWhatItWrote(): void
    {
        // Large enough for the first files and too small for the guide.
        [$exitCode, $stdout] = $this->leporello(['new', 'website'], wrapper: ['bash', '-c', "trap '' XFSZ; ulimit -f 1; exec \"\$@\"", 'bash']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('Could not write', $stdout);
        self::assertDirectoryDoesNotExist("$this->site/website");
    }

    public function testTheFirstWriteToAnEmptyContentFolderSettlesItsFormat(): void
    {
        self::removeTree("$this->site/content");
        self::removeTree("$this->site/media");

        [$exitCode, $stdout] = $this->leporello(['media:import', self::FOTO]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame("{\n    \"format\": 2\n}\n", $this->read('content/.changes/format.json'));
    }

    /** @return iterable<string, array{string}> */
    public static function whatIsLeft(): iterable
    {
        yield 'Pages' => ['media'];
        yield 'media records' => ['content'];
    }

    #[DataProvider('whatIsLeft')]
    public function testContentWithoutAFormatFileStaysAnErrorThatSaysWhatToDo(string $gone): void
    {
        unlink("$this->site/content/.changes/format.json");
        self::removeTree("$this->site/$gone");

        [$exitCode, $stdout] = $this->leporello(['media:import', self::FOTO]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('It is missing', $stdout);
        self::assertStringContainsString('create it with {\"format\":2}', $stdout);
        self::assertFileDoesNotExist("$this->site/content/.changes/format.json");
    }

    public function testAPendingChangeSetAloneIsContentOfAnUnknownFormatToo(): void
    {
        unlink("$this->site/content/.changes/format.json");
        foreach (array_diff(scandir("$this->site/content") ?: [], ['.', '..', '.changes']) as $page) {
            self::removeTree("$this->site/content/$page");
        }
        self::removeTree("$this->site/media");
        is_dir("$this->site/content/.changes/pending") || mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json", '{"format": 1}');

        [$exitCode, $stdout] = $this->leporello(['media:import', self::FOTO]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('It is missing', $stdout);
    }

    /** @return array<mixed> */
    private static function problems(mixed $list): array
    {
        self::assertIsArray($list);

        return $list;
    }
}
