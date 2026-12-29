<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The release tag main's CI pushes after every check passed (scripts/release-tag.sh, `.calder/ci.ts`),
 * against local bare repositories that stand in for the forge and its GitHub mirror. A fresh Site then
 * requires the tag through Composer from the archive GitHub hands Packagist, which `git archive` makes,
 * and serves the panel from it (seam 2).
 *
 * The source commit is this checkout's files as git sees them, so the panel's sources, the tests and the
 * build config are in it, and the bundle, which `panel/.gitignore` names, is not.
 */
#[Group('release')]
final class ReleaseTagTest extends TestCase
{
    use Webspace {
        setUp as private setUpWebspace;
        tearDown as private tearDownWebspace;
    }

    private const string VERSION = '1.2.3';

    private const string TAG = 'v' . self::VERSION;

    /** Exits with this when it released nothing, which the CI step counts as skipped. */
    private const int SKIPPED = 75;

    /** What the tag ships: every path `.gitattributes` doesn't export-ignore. */
    private const array SHIPPED = ['LICENSE', 'README.md', 'bin', 'composer.json', 'js', 'migrations', 'panel', 'release.json', 'skeleton', 'src', 'starter', 'webspace'];

    /** Holds the source repository, the forge, the mirror and the Composer Site. */
    private string $work;

    /** The prebuilt panel, as Nix builds it for CI. */
    private string $panel;

    /** @var resource|null what copies the forge's tags to the mirror, as the forge's mirror sync does */
    private $mirrorSync = null;

    protected function setUp(): void
    {
        $panel = getenv('LEPORELLO_TEST_PANEL');
        if ($panel === false || !is_file("$panel/index.html")) {
            self::markTestSkipped('Set LEPORELLO_TEST_PANEL to the built panel (nix build .#panel).');
        }
        $this->panel = $panel;
        $this->setUpWebspace();
        $this->work = "$this->site.release";
        mkdir($this->work);
        $this->git(['init', '-q', '--bare', "$this->work/forge.git"]);
        $this->git(['init', '-q', '--bare', "$this->work/mirror.git"]);
        $this->git(['init', '-q', '--bare', "$this->work/source.git"]);
    }

    protected function tearDown(): void
    {
        if ($this->mirrorSync !== null) {
            proc_terminate($this->mirrorSync);
            proc_close($this->mirrorSync);
        }
        if (isset($this->work)) {
            self::removeTree($this->work);
        }
        $this->tearDownWebspace();
    }

    public function testARaisedVersionIsTaggedWithThePanelAndItsManifestUnderTheTagOnly(): void
    {
        $source = $this->pushToMain(self::VERSION);
        $this->syncMirror();

        [$exitCode, $stdout, $stderr] = $this->releaseTag();

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $commit = $this->forge(['rev-parse', self::TAG . '^{commit}']);
        self::assertSame($source, $this->forge(['rev-parse', "$commit^"]), 'The tag builds on the source commit.');
        self::assertSame($source, $this->forge(['rev-parse', 'refs/heads/main']), 'The release leaves main alone.');
        self::assertSame('', $this->forge(['ls-tree', 'main', 'panel/dist']), 'main never holds the bundle.');

        $bundle = $this->bundleHashes();
        self::assertSame(
            array_map(static fn (string $path): string => "A\t$path", [...array_keys($bundle), 'release.json']),
            explode("\n", $this->forge(['diff', '--name-status', '--no-renames', $source, $commit])),
            'The tag adds the bundle and the manifest, and changes nothing else.',
        );
        foreach ($bundle as $path => $hash) {
            self::assertSame($hash, hash('sha256', $this->forge(['cat-file', 'blob', "$commit:$path"], trim: false)), $path);
        }

        self::assertSame([
            'version' => self::VERSION,
            'source' => $source,
            'lockfiles' => [
                'composer.lock' => hash('sha256', $this->forge(['cat-file', 'blob', "$source:composer.lock"], trim: false)),
                'panel/bun.lock' => hash('sha256', $this->forge(['cat-file', 'blob', "$source:panel/bun.lock"], trim: false)),
            ],
            'bundle' => $bundle,
        ], self::decode($this->forge(['cat-file', 'blob', "$commit:release.json"])));

        self::assertSame($this->forge(['rev-parse', 'refs/tags/' . self::TAG]), $this->git(['--git-dir', "$this->work/mirror.git", 'rev-parse', 'refs/tags/' . self::TAG]), 'The tag reached the mirror.');
    }

    public function testARunForAnExistingTagAbortsAndPushesNothing(): void
    {
        $this->pushToMain(self::VERSION);
        $this->syncMirror();
        self::assertSame(0, $this->releaseTag()[0]);
        $tag = $this->forge(['rev-parse', 'refs/tags/' . self::TAG]);

        // A later push to main that doesn't raise the version.
        $this->pushToMain(self::VERSION);
        [$exitCode, $stdout, $stderr] = $this->releaseTag();

        self::assertSame(self::SKIPPED, $exitCode, $stdout . $stderr);
        self::assertStringContainsString(self::TAG . ' exists already', self::lastLine($stdout));
        self::assertSame($tag, $this->forge(['rev-parse', 'refs/tags/' . self::TAG]));
        self::assertSame("refs/heads/main\nrefs/tags/" . self::TAG, $this->forge(['for-each-ref', '--format=%(refname)']));
    }

    public function testAnExistingTagIsSeenWhereGitReadsFromACopyOfTheForgeWithoutTags(): void
    {
        $this->pushToMain(self::VERSION);
        $this->syncMirror();
        self::assertSame(0, $this->releaseTag()[0]);
        $this->git(['clone', '-q', '--bare', '--no-tags', '--single-branch', '--branch', 'main', "$this->work/forge.git", "$this->work/copy.git"]);
        self::assertSame('', $this->git(['ls-remote', '--tags', "$this->work/copy.git"]));

        // As Calder sets it for a step: reads go to its own copy, pushes to the forge.
        [$exitCode, $stdout, $stderr] = $this->releaseTag([
            'GIT_CONFIG_COUNT' => '2',
            'GIT_CONFIG_KEY_0' => "url.$this->work/copy.git.insteadOf",
            'GIT_CONFIG_VALUE_0' => "$this->work/forge.git",
            'GIT_CONFIG_KEY_1' => "url.$this->work/forge.git.pushInsteadOf",
            'GIT_CONFIG_VALUE_1' => "$this->work/forge.git",
        ]);

        self::assertSame(self::SKIPPED, $exitCode, $stdout . $stderr);
        self::assertStringContainsString(self::TAG . ' exists already', self::lastLine($stdout));
    }

    public function testTheUnreleasedVersionIsNeverTagged(): void
    {
        $this->pushToMain('0.0.0');

        [$exitCode, $stdout, $stderr] = $this->releaseTag();

        self::assertSame(self::SKIPPED, $exitCode, $stdout . $stderr);
        self::assertStringContainsString('0.0.0', self::lastLine($stdout));
        self::assertSame('', $this->forge(['tag', '--list']));
    }

    public function testATagThatNeverReachesTheMirrorFailsTheRun(): void
    {
        $this->pushToMain(self::VERSION);

        [$exitCode, $stdout, $stderr] = $this->releaseTag(['LEPORELLO_RELEASE_MIRROR_WAIT' => '1']);

        self::assertSame(1, $exitCode, $stdout . $stderr);
        self::assertStringContainsString(self::TAG, $stderr);
        self::assertStringContainsString("$this->work/mirror.git", $stderr);
        self::assertSame(self::TAG, $this->forge(['tag', '--list']), 'The tag is on the forge.');
    }

    /**
     * Packagist hands Composer GitHub's archive of the tag, which leaves out what `.gitattributes`
     * export-ignores, as `git archive` does. The Site's CI installs it as #51's deploy does.
     */
    public function testAFreshSiteRequiringTheTagGetsTheBundleWithoutSourcesAndServesThePanelWithoutNode(): void
    {
        $source = $this->pushToMain(self::VERSION);
        $this->syncMirror();
        self::assertSame(0, $this->releaseTag()[0]);
        foreach (['.calder', '.gitattributes', 'AGENTS.md', 'composer.lock', 'docs', 'flake.nix', 'nix', 'panel/package.json', 'panel/src', 'phpstan.neon.dist', 'phpunit.xml.dist', 'tests'] as $path) {
            self::assertNotSame('', $this->forge(['ls-tree', $source, $path]), "The source commit holds $path, so leaving it out means something.");
        }

        $vendor = $this->installTheTag();

        $package = "$vendor/leporello/cms";
        self::assertSame(self::SHIPPED, self::names($package));
        self::assertSame(['dist'], self::names("$package/panel"));
        foreach ($this->bundleHashes() as $path => $hash) {
            self::assertSame($hash, hash_file('sha256', "$package/$path"), $path);
        }
        [$exitCode, $stdout] = $this->runIn([PHP_BINARY, "$vendor/bin/leporello", '--version'], dirname($vendor));
        self::assertSame([0, 'leporello ' . self::VERSION . "\n"], [$exitCode, $stdout]);
        self::assertSame(['AGENTS.md'], self::names("$package/starter"));
        [$exitCode, $stdout] = $this->runIn([PHP_BINARY, "$vendor/bin/leporello", 'new', 'website'], $this->work);
        self::assertSame(0, $exitCode, $stdout);
        self::assertFileEquals("$package/skeleton/site/schema.php", "$this->work/website/site/schema.php");

        // The installed package becomes the live release's vendor/, as a Deploy uploads it, and the
        // server runs with nothing on its PATH but PHP.
        self::removeTree($this->release() . '/vendor');
        rename($vendor, $this->release() . '/vendor');
        copy($this->release() . '/vendor/leporello/cms/webspace/bootstrap.php', $this->release() . '/bootstrap.php');
        $this->restartServer(['PATH' => dirname(PHP_BINARY)]);

        $page = $this->get('/panel/');
        self::assertSame(200, $page['status'], $page['body'] . $this->serverLog());
        self::assertSame(str_replace('<title>Leporello</title>', '<title>Backstube Möwe</title>', (string) file_get_contents("$this->panel/index.html")), $page['body']);
        self::assertSame(2, preg_match_all('~"/panel/(assets/[^"]+)"~', $page['body'], $assets));
        foreach ($assets[1] as $asset) {
            $response = $this->get("/panel/$asset");
            self::assertSame(200, $response['status'], $asset);
            self::assertSame($this->bundleHashes()["panel/dist/$asset"], hash('sha256', $response['body']), $asset);
        }
        self::assertSame(200, $this->get('/')['status'], $this->serverLog());
    }

    /**
     * Commits this checkout's files, with `Cli::VERSION` set to $version, and pushes them to the forge's main.
     *
     * @return string the commit
     */
    private function pushToMain(string $version): string
    {
        $root = dirname(__DIR__);
        $source = ['--git-dir', "$this->work/source.git", '--work-tree', $root];
        $this->git([...$source, 'add', '-A']);
        $cli = preg_replace("/const string VERSION = '[^']*';/", "const string VERSION = '$version';", (string) file_get_contents("$root/src/Cli.php"), count: $count);
        self::assertSame(1, $count);
        $blob = $this->git(['--git-dir', "$this->work/source.git", 'hash-object', '-w', '--stdin'], input: (string) $cli);
        $this->git([...$source, 'update-index', '--cacheinfo', "100644,$blob,src/Cli.php"]);
        $this->git([...$source, '-c', 'user.name=Hauke', '-c', 'user.email=hauke@leporello.invalid', 'commit', '-q', '--allow-empty', '-m', "Leporello $version"]);
        $this->git(['--git-dir', "$this->work/source.git", 'push', '-q', "$this->work/forge.git", 'HEAD:refs/heads/main']);

        return $this->git(['--git-dir', "$this->work/source.git", 'rev-parse', 'HEAD']);
    }

    /**
     * Runs the release in the source repository, as CI does in its checkout of main.
     *
     * @param array<string, string> $env
     * @return array{int, string, string}
     */
    private function releaseTag(array $env = []): array
    {
        // Through bash, since the build sandbox has no /usr/bin/env for the script's shebang.
        return $this->runIn(['bash', dirname(__DIR__) . '/scripts/release-tag.sh'], dirname(__DIR__), $env + [
            'GIT_DIR' => "$this->work/source.git",
            'LEPORELLO_PANEL' => $this->panel,
            'LEPORELLO_RELEASE_REMOTE' => "$this->work/forge.git",
            'LEPORELLO_RELEASE_MIRROR' => "$this->work/mirror.git",
            'LEPORELLO_RELEASE_MIRROR_WAIT' => '30',
        ]);
    }

    /** Copies the forge's tags to the mirror every 100 ms until the test ends. */
    private function syncMirror(): void
    {
        $loop = sprintf('while :; do git --git-dir=%s push -q %s "refs/tags/*:refs/tags/*" 2>/dev/null; sleep 0.1; done', escapeshellarg("$this->work/forge.git"), escapeshellarg("$this->work/mirror.git"));
        $sync = proc_open(['sh', '-c', $loop], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($sync);
        $this->mirrorSync = $sync;
    }

    /**
     * Installs leporello/cms at the tag into a new Site's vendor/ with `composer install --no-dev
     * --classmap-authoritative`, from the tag's archive and the metadata Packagist reads from the tag.
     * The tests run offline, so the package's dependencies come from this checkout's vendor/.
     *
     * @return string the vendor/ folder
     */
    private function installTheTag(): string
    {
        $archive = "$this->work/leporello-cms-" . self::VERSION . '.zip';
        $this->forge(['archive', '--format=zip', '-o', $archive, self::TAG]);
        $package = ['version' => self::VERSION, 'dist' => ['type' => 'zip', 'url' => "file://$archive"]] + self::decode($this->forge(['show', self::TAG . ':composer.json']));
        $repositories = [['packagist.org' => false], ['type' => 'package', 'package' => $package]];

        $lock = self::decode((string) file_get_contents(dirname(__DIR__) . '/composer.lock'));
        foreach (is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $dependency) {
            self::assertIsArray($dependency);
            self::assertIsString($dependency['name'] ?? null);
            self::assertIsString($dependency['version'] ?? null);
            $copy = "$this->work/deps/{$dependency['name']}";
            self::copyTree(dirname(__DIR__) . "/vendor/{$dependency['name']}", $copy);
            file_put_contents("$copy/composer.json", json_encode(['version' => $dependency['version']] + self::decode((string) file_get_contents("$copy/composer.json")), JSON_THROW_ON_ERROR));
            $repositories[] = ['type' => 'path', 'url' => $copy, 'options' => ['symlink' => false]];
        }

        $site = "$this->work/site";
        mkdir($site);
        file_put_contents("$site/composer.json", json_encode([
            'name' => 'backstube-moewe/website',
            'require' => ['leporello/cms' => '^' . self::VERSION],
            'repositories' => $repositories,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        [$exitCode, $stdout, $stderr] = $this->runIn(['composer', 'install', '--no-dev', '--classmap-authoritative', '--no-interaction'], $site, [
            'COMPOSER_HOME' => "$this->work/composer-home",
            'COMPOSER_CACHE_DIR' => "$this->work/composer-cache",
        ]);
        self::assertSame(0, $exitCode, $stdout . $stderr);

        return "$site/vendor";
    }

    /** @return array<string, string> the SHA-256 of each file of the bundle, by its path in the package */
    private function bundleHashes(): array
    {
        $hashes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->panel, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $hashes['panel/dist/' . substr($file->getPathname(), strlen($this->panel) + 1)] = (string) hash_file('sha256', $file->getPathname());
        }
        ksort($hashes, SORT_STRING);

        return $hashes;
    }

    /** @return list<string> */
    private static function names(string $folder): array
    {
        $names = scandir($folder);
        self::assertIsArray($names);

        return array_values(array_diff($names, ['.', '..']));
    }

    private static function lastLine(string $output): string
    {
        $lines = explode("\n", trim($output));

        return end($lines);
    }

    /** @param list<string> $arguments */
    private function forge(array $arguments, bool $trim = true): string
    {
        return $this->git(['--git-dir', "$this->work/forge.git", ...$arguments], trim: $trim);
    }

    /** @param list<string> $arguments */
    private function git(array $arguments, string $input = '', bool $trim = true): string
    {
        [$exitCode, $stdout, $stderr] = $this->runIn(['git', ...$arguments], $this->site, [], $input);
        self::assertSame(0, $exitCode, 'git ' . implode(' ', $arguments) . ":\n$stderr");

        return $trim ? trim($stdout) : $stdout;
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env added to this process's environment
     * @return array{int, string, string}
     */
    private function runIn(array $command, string $cwd, array $env = [], string $input = ''): array
    {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env + getenv());
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
