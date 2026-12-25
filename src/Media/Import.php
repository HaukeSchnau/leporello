<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\Changes\ChangeSet;
use Leporello\Changes\FieldChange;
use Leporello\Changes\Publish;
use Leporello\Content\Ids;
use Leporello\ContentError;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * New files in the library, from `media:import` or the panel's upload. Bytes the library has already
 * give the file that has them. For a photo those are the master's, which the same photo always becomes
 * on the same host, so nothing has to be kept about what was sent.
 *
 * @phpstan-import-type Answer from Publish
 */
final readonly class Import
{
    private Library $library;
    private Site $schema;

    public function __construct(private SiteFiles $site, private string $author)
    {
        $this->library = Library::of($site);
        $this->schema = $site->schema();
    }

    /**
     * One file, live at once.
     *
     * @param string $path the file from Library::receive()
     * @param string $name the client's file name, which is the file's first title
     * @return array{MediaFile, ?Answer} the file, and what Publish answered, or null when the library had it
     */
    public function file(string $path, string $name): array
    {
        return (new DeadImports($this->site, $this->schema))->clearedFor(function () use ($path, $name): array {
            [$file, $isNew] = $this->add($path, $name, []);

            return [$file, $isNew ? $this->publish([$file]) : null];
        });
    }

    /**
     * Every file at $paths, live at once in one Change set. One that is refused is left out.
     *
     * @param list<string> $paths
     * @return array{list<array{string, MediaFile, bool}>, list<array{string, ContentError}>, ?Answer} each
     *     path with its file and whether that is new, each refused path with why, and what Publish answered,
     *     or null when no file was new
     */
    public function files(array $paths): array
    {
        return (new DeadImports($this->site, $this->schema))->clearedFor(fn (): array => $this->all($paths));
    }

    /**
     * @param list<string> $paths
     * @return array{list<array{string, MediaFile, bool}>, list<array{string, ContentError}>, ?Answer}
     */
    private function all(array $paths): array
    {
        $files = [];
        $refused = [];
        $new = [];
        try {
            foreach ($paths as $path) {
                $temp = null;
                try {
                    $from = is_file($path) ? @fopen($path, 'r') : false;
                    $temp = $from === false ? throw new ContentError(basename($path) . ' cannot be read.') : (string) $this->library->receive($from);
                    // A name in another encoding than UTF-8 fits into no JSON.
                    [$file, $isNew] = $this->add($temp, mb_scrub(basename($path), 'UTF-8'), $new);
                    $files[] = [$path, $file, $isNew];
                    $new += $isNew ? [$file->file()['name'] => $file] : [];
                } catch (ContentError $e) {
                    $refused[] = [$path, $e];
                } finally {
                    if ($temp !== null) {
                        @unlink($temp);
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->discard($new);
            throw $e;
        }

        return [$files, $refused, $new === [] ? null : $this->publish($new)];
    }

    /**
     * Checks and resizes the file, then stores its bytes in a new folder unless the library, or this
     * import before it, has them.
     *
     * @param array<string, MediaFile> $new the files this import stored so far, by their version's name
     * @return array{MediaFile, bool} the file, and whether it is new
     */
    private function add(string $path, string $name, array $new): array
    {
        [$version, $bytes] = ImagePipeline::files($path, Upload::check($path, $name), $name);
        $known = $new[$version['name']] ?? $this->library->named($version['name']);
        if ($known !== null) {
            return [$known, false];
        }
        $title = trim(pathinfo($name, PATHINFO_FILENAME));
        $file = MediaFile::new(ChangeSet::siteFormat("{$this->site->content}/.changes"), Ids::new('md'), $version, $title === '' ? null : $title);
        foreach (Library::problems($file, $this->schema)[0] as $problem) {
            throw new ContentError("$name: " . ($problem['field'] ?? '') . " {$problem['message']}.");
        }
        try {
            $this->library->keep($file->id, $path, $version, $bytes);
            TestHooks::crashPoint('stored');
        } catch (\Throwable $e) {
            $this->library->discard($file->id);
            throw $e;
        }

        return [$file, true];
    }

    /**
     * @param array<MediaFile> $files
     * @return Answer
     */
    private function publish(array $files): array
    {
        $changes = array_map(static fn (MediaFile $file): FieldChange => new FieldChange($file->id, '$media', null, null, $file->decoded()), array_values($files));
        $answer = Publish::of($this->site, $this->schema)->now($changes, $this->author);
        if ($answer['result'] !== 'live') {
            $this->discard($files);
        }

        return $answer;
    }

    /** @param array<MediaFile> $files */
    private function discard(array $files): void
    {
        foreach ($files as $file) {
            $this->library->discard($file->id);
        }
    }
}
