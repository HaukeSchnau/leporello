<?php

declare(strict_types=1);

namespace Leporello\Content;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\FieldChange;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Schema\Site;
use Leporello\Schema\Template;

/**
 * The Pages under `content/`, which sit where the URL tree puts them. A Page's path is its folder relative to
 * `content/`, such as `termine/brotbackkurs`; its child Pages are the folders inside it.
 *
 * The Page of the Site Fields (Page::SITE) is there without a file too, with every value empty, and its first
 * write creates it. Only while another Page sits at its place is it not there.
 */
final class Pages
{
    /** One URL segment: what a path is made of, so a path can never leave `content/` or reach `.changes/`. */
    private const string SEGMENT = '[a-z0-9]+(?:-[a-z0-9]+)*';

    /**
     * The ID in each page.json read so far, by the hash of its bytes. One request looks for its Pages several times, and
     * decoding them all took most of an autosave.
     *
     * @var array<string, string>
     */
    private static array $ids = [];

    /** @var array<string, string>|null page ID => path */
    private ?array $paths = null;

    public function __construct(
        private readonly string $root,
        private readonly AtomicFiles $files,
    ) {}

    public static function isPath(string $path): bool
    {
        return preg_match('~\A' . self::SEGMENT . '(?:/' . self::SEGMENT . ')*\z~', $path) === 1;
    }

    public function get(string $id): Page
    {
        $path = $this->pathOf($id) ?? throw new ContentError("No Page has the ID $id.");

        return Page::fromJson($this->read($path), "$path/page.json");
    }

    /**
     * The value a change addresses now, and whether it is there at all: a Field, a Translation (`null`
     * when there is none), the whole Page as its `page.json` decodes (`$page`), its path (`$path`) or its
     * place among its siblings (`$sort`). `$page` and `$path` are `null` when no Page has the ID. A Field
     * inside a Section that is gone is not there.
     *
     * @return array{bool, mixed}
     */
    public function value(FieldChange $change, string $sourceLanguage): array
    {
        if ($change->field === '$path') {
            return [true, $this->pathOf($change->page)];
        }
        if ($change->field === '$page') {
            return [true, $this->decoded($change->page)];
        }
        if ($change->lang !== null && $change->translates($sourceLanguage)) {
            return [true, $this->get($change->page)->translation($change->lang, $change->field)];
        }
        $path = FieldPath::parse($change->field);

        return $path->read($this->get($change->page)->field($path->field));
    }

    /** A whole Page as its `page.json` decodes, or null when no Page has the ID. */
    public function decoded(string $id): mixed
    {
        $path = $this->pathOf($id);

        return $path === null ? null : Json::decode($this->read($path));
    }

    /** $page as its `page.json` decodes. */
    public static function json(Page $page): \stdClass
    {
        $decoded = Json::decode($page->toJson());

        return $decoded instanceof \stdClass ? $decoded : throw new \LogicException('A Page encodes as an object.');
    }

    public function pathOf(string $id): ?string
    {
        return $this->paths()[$id] ?? ($id === Page::SITE && !$this->occupied(Template::SITE) ? Template::SITE : null);
    }

    /** The ID of the Page someone names by its ID or its path, or null when there is none. */
    public function idOf(string $ref): ?string
    {
        $ref = trim($ref, '/');
        $id = match (true) {
            Ids::isPage($ref) => $ref,
            $ref === Template::SITE && $this->pathOf(Page::SITE) !== null => Page::SITE,
            default => array_search($ref, $this->paths(), true),
        };

        return is_string($id) && $this->pathOf($id) !== null ? $id : null;
    }

    /** @return array<string, string> page ID => path of every page.json, that of the Site Fields included */
    public function paths(): array
    {
        return $this->paths ??= $this->scan();
    }

    /** @return array<int|string, Page> every Page by path, in order, without that of the Site Fields */
    public function all(Site $schema): array
    {
        $pages = [];
        foreach (array_diff_key($this->paths(), [Page::SITE => true]) as $id => $path) {
            $pages[$path] = $this->get($id);
        }

        return self::inOrder($pages, $schema);
    }

    /** Whether anything at all sits at $path, a Page or not. */
    public function occupied(string $path): bool
    {
        return file_exists("$this->root/$path");
    }

    public function write(Page $page): void
    {
        $path = $this->pathOf($page->id) ?? throw new ContentError("No Page has the ID $page->id.");
        if (!isset($this->paths()[$page->id])) {
            $this->create($path, $page);

            return;
        }
        $this->files->replace("$this->root/$path/page.json", $page->toJson());
    }

    public function create(string $path, Page $page): void
    {
        $this->files->createFolder("$this->root/$path", 'page.json', $page->toJson());
        $this->paths = null;
    }

    /** Moves a Page with its child Pages, by one `rename` of its folder. */
    public function move(string $from, string $to): void
    {
        if (!rename("$this->root/$from", "$this->root/$to")) {
            throw new \RuntimeException("Could not move the Page at $from to $to.");
        }
        $this->paths = null;
    }

    public function delete(string $path): void
    {
        $this->files->removeFolder("$this->root/$path");
        $this->paths = null;
    }

    /**
     * The order Pages come in everywhere: the menu, `$pages->of()`, the sitemap, `get_site` and the panel. The
     * home Page is first, and a Page's child Pages follow it. Among the Pages of one folder, those with a
     * `sort` come first, by it, then the others by folder name (nameKey()). A folder without a Page of its own
     * has no `sort`. Last come those whose Template lists them by a date (Template::newestFirst()), the newest
     * first and those without one at the end; a `sort` they may have from before counts for nothing.
     *
     * @param array<int|string, Page> $pages by path in `content/`
     * @return array<int|string, Page>
     */
    public static function inOrder(array $pages, Site $schema): array
    {
        $keys = [];
        foreach (array_keys($pages) as $path) {
            $key = $at = '';
            foreach (explode('/', (string) $path) as $segment) {
                $at = ltrim("$at/$segment", '/');
                $page = $pages[$at] ?? null;
                $dated = $page === null ? null : $schema->template($page->template)?->dateField();
                if ($page === null || $dated === null) {
                    $key .= sprintf('%019d', $page->sort ?? PHP_INT_MAX);
                } else {
                    // `:` follows every digit.
                    $key .= ':' . self::dateKey($page->field($dated));
                }
                $key .= "\0" . self::nameKey($segment) . "\0";
            }
            $keys[$path] = $path === 'home' ? '' : $key;
        }
        uksort($pages, static fn (int|string $a, int|string $b): int => strcmp($keys[$a], $keys[$b]));

        return $pages;
    }

    /**
     * What puts dates the newest first when compared byte by byte, and an empty one last: the date with its
     * digits turned round. A day without a time counts as its midnight, so it follows the times of that day.
     */
    public static function dateKey(mixed $date): string
    {
        return is_string($date) ? strtr(strlen($date) === 10 ? "{$date}T00:00" : $date, '0123456789', '9876543210') : '~';
    }

    /**
     * What puts folder names in the order a person counts in when compared byte by byte: each number goes by
     * its length first, so `jahrgang-5` comes before `jahrgang-10`. NUL is lower than any character of a
     * name, so `termine/x` comes before `termine-archiv`.
     */
    public static function nameKey(string $name): string
    {
        $counted = preg_replace_callback('/\d+/', static function (array $number): string {
            $digits = ltrim($number[0], '0');

            return sprintf('%03d', strlen($digits)) . $digits;
        }, $name);

        return "$counted\0$name";
    }

    /**
     * @return list<string> the path of every page.json under $folder, in URL-tree order
     * @throws Unreadable when the host fails to look into a folder, whose Pages would seem to be gone
     */
    public static function files(string $folder): array
    {
        $files = [];
        $entries = @scandir($folder);
        if ($entries === false && Unreadable::isThere($folder)) {
            throw new Unreadable($folder);
        }
        foreach ($entries ?: [] as $entry) {
            $path = "$folder/$entry";
            if ($entry === 'page.json') {
                $files[] = $path;
            } elseif ($entry[0] !== '.' && is_dir($path)) {
                array_push($files, ...self::files($path));
            } elseif ($entry[0] !== '.' && @lstat($path) === false && Unreadable::isThere($path)) {
                // Listed, but the folder lets nobody look at what it holds.
                throw new Unreadable($path);
            }
        }

        return $files;
    }

    /** @return array<string, string> page ID => path; of two Pages with one ID, the first in URL-tree order wins */
    private function scan(): array
    {
        $paths = [];
        foreach (self::files($this->root) as $file) {
            $path = substr(dirname($file), strlen($this->root) + 1);
            if ($path !== '') {
                $json = $this->read($path);
                $id = self::$ids[hash('xxh128', $json)] ??= Page::fromJson($json, "$path/page.json")->id;
                $paths[$id] ??= $path;
            }
        }

        return $paths;
    }

    private function read(string $path): string
    {
        if ($path === Template::SITE && !$this->occupied($path)) {
            return Page::emptySite(ChangeSet::siteFormat("$this->root/.changes"))->toJson();
        }
        $json = file_get_contents("$this->root/$path/page.json");

        return $json === false ? throw new ContentError("Could not read $path/page.json.") : $json;
    }
}
