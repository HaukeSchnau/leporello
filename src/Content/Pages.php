<?php

declare(strict_types=1);

namespace Leporello\Content;

use Leporello\AtomicFiles;
use Leporello\ContentError;
use Leporello\Json;

/**
 * The Pages under `content/`, which sit where the URL tree puts them. A Page's path is its folder relative to
 * `content/`, such as `termine/brotbackkurs`; its child Pages are the folders inside it.
 */
final class Pages
{
    /** One URL segment: what a path is made of, so a path can never leave `content/` or reach `.changes/`. */
    private const string SEGMENT = '[a-z0-9]+(?:-[a-z0-9]+)*';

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
        return $this->find($id) ?? throw new ContentError("No Page has the ID $id.");
    }

    public function find(string $id): ?Page
    {
        $path = $this->pathOf($id);

        return $path === null ? null : Page::fromJson($this->read($path), "$path/page.json");
    }

    /** The Page as its `page.json` decodes, which is the value of its `$page`. */
    public function value(string $id): ?\stdClass
    {
        $path = $this->pathOf($id);
        if ($path === null) {
            return null;
        }
        $page = Json::decode($this->read($path));

        return $page instanceof \stdClass ? $page : throw new ContentError("$path/page.json must hold a JSON object.");
    }

    public function pathOf(string $id): ?string
    {
        return $this->paths()[$id] ?? null;
    }

    /** @return array<string, string> page ID => path */
    public function paths(): array
    {
        return $this->paths ??= $this->scan('');
    }

    /** Whether anything at all sits at $path, a Page or not. */
    public function occupied(string $path): bool
    {
        return file_exists("$this->root/$path");
    }

    public function write(Page $page): void
    {
        $path = $this->pathOf($page->id) ?? throw new ContentError("No Page has the ID $page->id.");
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

    /** @return array<string, string> */
    private function scan(string $path): array
    {
        $paths = [];
        foreach (scandir($path === '' ? $this->root : "$this->root/$path") ?: [] as $entry) {
            $child = $path === '' ? $entry : "$path/$entry";
            if ($entry[0] === '.' || !is_dir("$this->root/$child")) {
                continue;
            }
            if (is_file("$this->root/$child/page.json")) {
                $paths[Page::fromJson($this->read($child), "$child/page.json")->id] = $child;
            }
            $paths += $this->scan($child);
        }

        return $paths;
    }

    private function read(string $path): string
    {
        $json = file_get_contents("$this->root/$path/page.json");

        return $json === false ? throw new ContentError("Could not read $path/page.json.") : $json;
    }
}
