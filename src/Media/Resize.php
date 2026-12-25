<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\Changes\SiteLock;
use Leporello\Render\HtmlCache;
use Leporello\SiteFiles;

/**
 * Gives every image of the library the widths this release writes: a missing one is made from the master,
 * and one that WebP made needless goes. Masters stay, so nothing is lost. Safe to repeat and to cut short.
 *
 * The slow part runs without the Site lock. Each image's files change under it, so an image that was
 * redacted meanwhile doesn't come back.
 */
final readonly class Resize
{
    private Library $library;

    public function __construct(private SiteFiles $site)
    {
        $this->library = Library::of($site);
        $tmp = "$site->content/.changes/tmp";
        if (!is_dir($tmp) && !mkdir($tmp, 0777, true) && !is_dir($tmp)) {
            throw new \RuntimeException("Could not create $tmp.");
        }
    }

    /** @return array{written: int, deleted: int, freedBytes: int, refused: list<array{media: string, error: string}>} */
    public function __invoke(): array
    {
        $answer = ['written' => 0, 'deleted' => 0, 'freedBytes' => 0, 'refused' => []];
        $lock = SiteLock::of($this->site);
        foreach ($this->library->ids() as $id) {
            foreach ($this->library->images($id) as $version) {
                $path = $this->library->path($id, $version);
                $isThere = static fn (string $name): bool => is_file(dirname($path) . "/$name");
                $hasWebp = static fn (string $name): bool => $isThere(pathinfo($name, PATHINFO_FILENAME) . '.webp');
                $names = ImagePipeline::names($version, webp: true);
                try {
                    $files = array_filter($names, $isThere) === $names ? [] : ImagePipeline::widthsOf($path, $version);
                } catch (Refused | ImageTooLarge $e) {
                    $answer['refused'][] = ['media' => $id, 'error' => $e->getMessage()];
                    continue;
                }
                $lock->hold(function () use ($id, $version, $path, $files, $names, $isThere, $hasWebp, &$answer): void {
                    if (!is_file($path)) {
                        return;
                    }
                    // A host that can't write WebP makes a JPEG only where no WebP file is.
                    $files = array_filter($files, static fn (string $name): bool => !$isThere($name) && (in_array($name, $names, true) || !$hasWebp($name)), ARRAY_FILTER_USE_KEY);
                    $needless = array_values(array_filter(
                        array_diff(ImagePipeline::names($version, webp: false), $names),
                        static fn (string $name): bool => $isThere($name) && $hasWebp($name),
                    ));
                    if ($files !== [] || $needless !== []) {
                        // A cached Page names the widths that were there when it was rendered, and Apache serves it without asking PHP.
                        HtmlCache::of($this->site)?->forgetMedia($id);
                    }
                    $answer['freedBytes'] += array_sum(array_map(static fn (string $name): int => (int) filesize(dirname($path) . "/$name"), $needless)) - array_sum(array_map(strlen(...), $files));
                    $this->library->store($id, $files);
                    $this->library->deleteBytes($id, $needless);
                    $answer['written'] += count($files);
                    $answer['deleted'] += count($needless);
                });
            }
        }

        return $answer;
    }
}
