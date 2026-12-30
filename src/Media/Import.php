<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\Changes\ChangeSet;
use Leporello\Changes\EditingChangeSets;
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
 * on the same host, so nothing has to be kept about what was sent. A file that the person may not use is not among
 * them: they get one of their own, and hear nothing of the other.
 *
 * @phpstan-import-type Answer from Publish
 */
final readonly class Import
{
    private Library $library;
    private Site $schema;
    private EditingChangeSets $sets;

    public function __construct(private SiteFiles $site, private string $author)
    {
        $this->schema = $site->schema();
        $publish = Publish::of($site, $this->schema);
        $this->sets = new EditingChangeSets($site->content, $this->schema, $publish);
        $this->library = $publish->media()->library($this->sets->arriving($author));
    }

    /**
     * One file, live at once, or with those that follow it.
     *
     * @param string $path the file from Library::receive()
     * @param string $name the client's file name, which is the file's first title
     * @param bool $waits whether it goes live with the files that follow (EditingChangeSets::arrive())
     * @param ?\Closure(string): void $note hears the file's ID before anything of it is stored
     * @return array{MediaFile, Answer|array{result: 'known'|'waits'}} the file, and what Publish answered,
     *     or that the library had it, or that it waits
     */
    public function file(string $path, string $name, bool $waits = false, ?\Closure $note = null): array
    {
        return (new DeadImports($this->site, $this->schema))->clearedFor(function () use ($path, $name, $waits, $note): array {
            [$file, $isNew] = $this->add($path, $name, [], $note);
            if (!$isNew) {
                return [$file, ['result' => 'known']];
            }
            if (!$waits) {
                return [$file, $this->publish([$file])];
            }
            try {
                $this->sets->arrive($this->author, $file);
            } catch (\Throwable $e) {
                $this->discard([$file]);
                throw $e;
            }

            return [$file, ['result' => 'waits']];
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
        return (new DeadImports($this->site, $this->schema))->clearedFor(function () use ($paths): array {
            // Ctrl+C ends the import after the file at hand, so nothing it stored stays.
            $stopped = false;
            self::onStop(static function () use (&$stopped): void {
                $stopped = true;
            });
            try {
                return $this->all($paths, $stopped);
            } finally {
                self::onStop(null);
            }
        });
    }

    /** @param ?\Closure(): void $handler what Ctrl+C does where PHP can say, or null to end the command again */
    private static function onStop(?\Closure $handler): void
    {
        if (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            foreach ([SIGINT, SIGTERM] as $signal) {
                pcntl_signal($signal, $handler ?? SIG_DFL);
            }
        }
    }

    /**
     * @param list<string> $paths
     * @param bool $stopped turns true when someone stops the command
     * @return array{list<array{string, MediaFile, bool}>, list<array{string, ContentError}>, ?Answer}
     */
    private function all(array $paths, bool &$stopped): array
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
                if ($stopped) {
                    throw new ContentError('The import was stopped, and none of its files is in the library.');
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
     * @param ?\Closure(string): void $note
     * @return array{MediaFile, bool} the file, and whether it is new
     */
    private function add(string $path, string $name, array $new, ?\Closure $note = null): array
    {
        [$version, $bytes] = ImagePipeline::files($path, Upload::check($path, $name), $name);
        $known = $new[$version['name']] ?? $this->library->named($version['name'], fn (string $id): bool => $this->site->access?->mayUse($id) !== false);
        if ($known !== null) {
            return [$known, false];
        }
        $title = trim(pathinfo($name, PATHINFO_FILENAME));
        $file = MediaFile::new(ChangeSet::siteFormat("{$this->site->content}/.changes"), Ids::new('md'), $version, $title === '' ? null : $title);
        foreach (Library::problems($file, $this->schema)[0] as $problem) {
            throw new ContentError("$name: " . ($problem['field'] ?? '') . " {$problem['message']}.");
        }
        if ($note !== null) {
            $note($file->id);
        }
        try {
            $this->library->keep($file->id, $path, $version, $bytes, $name);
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
        $publish = Publish::of($this->site, $this->schema);
        try {
            $answer = $publish->now($changes, $this->author);
        } catch (\Throwable $e) {
            try {
                // It may have gone live before it failed. Taking the lock then finishes it, and its files are in the library.
                $publish->hold(fn () => $this->discard(array_filter($files, fn (MediaFile $file): bool => !$this->library->holds($file->id))));
            } catch (\Throwable) {
                // Nothing can be written now, so what is left waits for DeadImports.
            }
            throw $e;
        }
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
