<?php

declare(strict_types=1);

namespace Leporello\Content;

use Leporello\AtomicFiles;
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
        $path = $this->paths()[$id] ?? throw new ContentError("No Page has the ID $id.");

        return self::read($path);
    }

    public function write(Page $page): void
    {
        $this->files->replace($this->paths()[$page->id] ?? throw new ContentError("No Page has the ID $page->id."), $page->toJson());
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
        foreach (scandir($folder) ?: [] as $entry) {
            $path = "$folder/$entry";
            if ($entry === 'page.json') {
                $paths[self::read($path)->id] = $path;
            } elseif ($entry[0] !== '.' && is_dir($path)) {
                $paths += self::scan($path);
            }
        }

        return $paths;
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
