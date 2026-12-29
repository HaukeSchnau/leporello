<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Media\Library;
use Leporello\Render\OldAddresses;
use Leporello\Schema\SchemaError;
use Leporello\Schema\Site;
use Leporello\Users\Access;

/**
 * Where one Site's code and Content live: together in the Site's repository, or apart on a
 * webspace, where the code is the live release and `content/` sits in the docroot.
 */
final readonly class SiteFiles
{
    /**
     * @param string $code the folder that holds `site/`
     * @param string $content the `content/` folder
     * @param string|null $webspace the docroot, or null for a Site's repository
     * @param Access|null $access what the person this request acts for may change, or null for the CLI, the schedule and visitors
     * @param string|null $as the ID that the person's press gave the Change set this request makes, if it makes one and said so
     */
    private function __construct(
        public string $code,
        public string $content,
        public ?string $webspace = null,
        public ?Access $access = null,
        public ?string $as = null,
    ) {}

    /**
     * The Site in the hands of one account: every Publish of it refuses what $access doesn't cover, and makes the set of
     * a press under the ID $as that the press named (Publish::newId()).
     */
    public function actingAs(Access $access, ?string $as = null): self
    {
        return new self($this->code, $this->content, $this->webspace, $access, $as);
    }

    /** The Site in $folder: a Site's repository, or a webspace's docroot, which has `pointers/`. */
    public static function at(string $folder): self
    {
        if (!is_dir("$folder/pointers")) {
            return new self($folder, "$folder/content");
        }
        $pointers = array_filter(scandir("$folder/pointers") ?: [], static fn (string $name): bool => preg_match('/\A\d{8}-./', $name) === 1);
        if ($pointers === []) {
            throw new SchemaError('pointers/ names no release.');
        }
        rsort($pointers, SORT_STRING);

        return self::release($folder, "$folder/releases/" . substr($pointers[0], 9));
    }

    public static function release(string $webspace, string $release): self
    {
        return new self($release, "$webspace/content", $webspace);
    }

    /**
     * Whether a webspace serves this release now. A Deploy may switch while a request of the release before still
     * runs. A Site's repository, and `leporello serve`, have one release only.
     */
    public function isLive(): bool
    {
        return $this->webspace === null || !is_dir("$this->webspace/pointers") || basename(self::at($this->webspace)->code) === basename($this->code);
    }

    public function schema(): Site
    {
        $file = "$this->code/site/schema.php";
        if (!is_file($file)) {
            throw new SchemaError('site/schema.php is missing. Run leporello in the Site\'s folder.');
        }
        $schema = (static fn () => require $file)();
        if (!$schema instanceof Site) {
            throw new SchemaError('site/schema.php must return a Leporello\Schema\Site.');
        }

        return $schema->withLibrary(Library::of($this));
    }

    /**
     * The Site's host-facing settings from `site/config.php`.
     *
     * @throws ConfigError when the file is missing or has problems; `leporello check` lists them all
     */
    public function config(): Config
    {
        $config = $this->parseConfig();
        if ($config instanceof Config) {
            return $config;
        }
        $problem = $config[0] ?? ['path' => '', 'message' => 'has a problem'];

        throw new ConfigError(($problem['path'] === '' ? $problem['message'] : "site/config.php, at {$problem['path']}, {$problem['message']}") . '. leporello check lists every problem.');
    }

    /** The time now on the Site's clock, whatever zone the host runs in. */
    public function now(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable(TestHooks::now()))->setTimezone($this->config()->zone);
    }

    /**
     * The problems of `site/config.php`, each at its path in the config.
     *
     * @return list<array{path: string, message: string}>
     */
    public function configProblems(): array
    {
        $config = $this->parseConfig();

        return $config instanceof Config ? [] : $config;
    }

    /** @return Config|list<array{path: string, message: string}> */
    private function parseConfig(): Config|array
    {
        $file = "$this->code/site/config.php";
        if (!is_file($file)) {
            return [['path' => '', 'message' => 'site/config.php is missing: it returns the Site\'s hosts and its other host-facing settings']];
        }

        return Config::parse((static fn () => require $file)());
    }

    /**
     * The addresses the Site had before it ran on Leporello, from `site/redirects.php`, and that file's
     * problems. A Site without the file has none.
     *
     * @return array{OldAddresses, list<array{path: string, message: string}>}
     */
    public function oldAddresses(): array
    {
        $file = "$this->code/site/redirects.php";

        return OldAddresses::parse(is_file($file) ? (static fn () => require $file)() : []);
    }

    /**
     * The folder $name in `storage/`, created on first use. `storage/` sits beside `content/` and
     * holds everything that is not Content, such as accounts, sessions and throttle counters. The
     * web root denies it like every other folder it does not serve, and only the Site's own user may
     * enter it, since other customers of a shared host could otherwise read its secrets.
     */
    public function storage(string $name): string
    {
        return self::storageBeside($this->content, $name);
    }

    /** storage() for what knows only the Site's `content/` folder. */
    public static function storageBeside(string $content, string $name): string
    {
        $storage = dirname($content) . '/storage';
        if (is_dir($storage) ? (fileperms($storage) & 0077) !== 0 : !@mkdir($storage, 0700, true)) {
            // A Deploy makes the folder too, and SFTP leaves its mode to the server.
            @chmod($storage, 0700);
        }
        $folder = "$storage/$name";
        if (!is_dir($folder) && !@mkdir($folder, 0777, true) && !is_dir($folder)) {
            throw new \RuntimeException("Could not create storage/$name/.");
        }

        return $folder;
    }

    /** Where $name sits in `storage/`, whether it exists or not. */
    public function storagePath(string $name): string
    {
        return dirname($this->content) . "/storage/$name";
    }
}
