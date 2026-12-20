<?php

declare(strict_types=1);

namespace Leporello\Content;

use Leporello\AtomicFiles;
use Leporello\Changes\FieldChange;
use Leporello\ContentError;

/** The Pages under `content/`, which sit where the URL tree puts them. */
final class Pages
{
    /** @var array<string, string>|null page ID => path of its page.json */
    private ?array $paths = null;

    public function __construct(
        private readonly string $root,
        private readonly AtomicFiles $files,
    ) {}

    public function get(string $id): Page
    {
        return self::read($this->path($id));
    }

    /** The value a Field change addresses on its Page now. */
    public function value(FieldChange $change, string $sourceLanguage): mixed
    {
        if ($change->lang !== null && $change->lang !== $sourceLanguage) {
            throw new ContentError("{$change->page} {$change->field}: Translations ({$change->lang}) are not built yet.");
        }
        if (str_contains($change->field, '/') || str_starts_with($change->field, '$')) {
            throw new ContentError("{$change->page} {$change->field}: only top-level Field paths are built yet.");
        }

        return $this->get($change->page)->field($change->field);
    }

    /** The path of a Page's page.json. */
    public function path(string $id): string
    {
        return $this->paths()[$id] ?? throw new ContentError("No Page has the ID $id.");
    }

    public function write(Page $page): void
    {
        $this->files->replace($this->path($page->id), $page->toJson());
    }

    /** @return array<string, string> */
    private function paths(): array
    {
        return $this->paths ??= self::scan($this->root);
    }

    /** @return array<string, string> */
    private static function scan(string $folder): array
    {
        $paths = [];
        foreach (self::files($folder) as $path) {
            $paths[self::read($path)->id] ??= $path;
        }

        return $paths;
    }

    /** @return list<string> the path of every page.json under $folder, in URL-tree order */
    public static function files(string $folder): array
    {
        $files = [];
        foreach (scandir($folder) ?: [] as $entry) {
            $path = "$folder/$entry";
            if ($entry === 'page.json') {
                $files[] = $path;
            } elseif ($entry[0] !== '.' && is_dir($path)) {
                array_push($files, ...self::files($path));
            }
        }

        return $files;
    }

    private static function read(string $path): Page
    {
        $json = file_get_contents($path);
        if ($json === false) {
            throw new ContentError("Could not read $path.");
        }

        return Page::fromJson($json, $path);
    }
}
