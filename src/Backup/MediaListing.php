<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\Content\Ids;
use Leporello\SiteFiles;

/**
 * Every file of a `media/` folder but the records, which a Snapshot holds: each version, old ones too, its
 * widths, and the text of a PDF. A path is `media/<md_ ID>/<name>`, and no other is one, wherever it comes from.
 */
final readonly class MediaListing
{
    private const string PATH = '~\Amedia/md_' . Ids::ULID . '/(?!media\.json\z)[0-9A-Za-z][0-9A-Za-z._-]*\z~';

    /** @param string $root the folder that holds `media/` */
    public function __construct(private string $root) {}

    public static function of(SiteFiles $site): self
    {
        return new self(dirname($site->content));
    }

    public static function isPath(string $path): bool
    {
        return preg_match(self::PATH, $path) === 1;
    }

    /** @return array<string, array{int, int}> the size and the modification time of each file, by path, sorted */
    public function files(): array
    {
        $files = [];
        clearstatcache();
        foreach (@scandir("$this->root/media") ?: [] as $id) {
            foreach (Ids::isMedia($id) ? @scandir("$this->root/media/$id") ?: [] : [] as $name) {
                $path = "media/$id/$name";
                if ($this->isFile($path)) {
                    $files[$path] = [(int) filesize("$this->root/$path"), (int) filemtime("$this->root/$path")];
                }
            }
        }

        return $files;
    }

    /** @return ?resource null when $path is none, or no longer there */
    public function open(string $path)
    {
        $handle = $this->isFile($path) ? @fopen("$this->root/$path", 'r') : false;

        return $handle === false ? null : $handle;
    }

    private function isFile(string $path): bool
    {
        $file = "$this->root/$path";

        // A link in media/ could lead out of it.
        return self::isPath($path) && !is_link($file) && !is_link(dirname($file)) && is_file($file);
    }
}
