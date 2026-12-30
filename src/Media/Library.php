<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Translations;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The media library: `media/<md_ ID>/` per file, holding the bytes of every version it has had, the
 * text read from each PDF version (PdfText), and the `media.json` that names the current one. Bytes
 * are only ever added. A file is in the library while its `media.json` exists; deleting it removes
 * the record and keeps the bytes for history.
 *
 * Only the current version is public. Beside the bytes of every other one lies an empty file `<hash>.old`, which
 * makes the web server hand the request to PHP (Http\Htaccess), and that leads to the current version. The bytes
 * stay where they are, so everything that finds them by name goes on, an older release after a rollback too. The
 * marks follow from the record (settle()), so whoever finds them missing or wrong writes them again.
 *
 * What someone called a PDF on their own device lies beside its bytes too, as `<hash>.name`: it says which year's form
 * it is. It goes with the bytes, and a version without one is called by the file's title.
 *
 * @phpstan-import-type Version from Upload
 * @phpstan-type Problem array{file: string, page: string, field?: string, lang?: string, message: string}
 * @phpstan-type Stale array{file: string, page: string, lang: string, field: string}
 */
final readonly class Library
{
    /**
     * @param string $folder the Site's `media/` folder
     * @param array<string, ?MediaFile> $records records as a Change set would leave them, read in place of
     *     those on disk, null for a file it deletes: what a preview or a check before Publish sees
     * @param bool $forPanel whether bytes that no visitor gets have the address that needs a session: see forPanel()
     */
    public function __construct(private string $folder, private AtomicFiles $files, private array $records = [], private bool $forPanel = false) {}

    /**
     * The library as the panel shows it: bytes no visitor gets, such as those of a deleted file, have the address
     * that only someone who is logged in gets an answer at. The web server serves none of them itself.
     */
    public function forPanel(): self
    {
        return new self($this->folder, $this->files, $this->records, true);
    }

    /** The bytes of a file by the name they were stored under, a version or one of its widths, or null when there are none. */
    public function stored(string $id, string $name): ?string
    {
        $path = "$this->folder/$id/$name";

        return Ids::isMedia($id) && preg_match(self::BYTES, $name) === 1 && !str_ends_with($name, '.txt') && is_file($path) ? $path : null;
    }

    /** Whether the bytes of $file, a path in the media library, belong to a version that was replaced or never went live. */
    public static function isOld(string $file): bool
    {
        return is_file(dirname($file) . '/' . self::stem($file) . '.old');
    }

    /**
     * Marks every version of the file but the current one as old. Safe to repeat. Before the record names another
     * version, write() takes the mark off that one, so the live version is never without an answer.
     */
    public function settle(string $id): void
    {
        $json = @file_get_contents($this->record($id));
        if ($json === false) {
            // Without its record the web server refuses the whole folder.
            return;
        }
        $current = self::stem(MediaFile::fromJson($json, "media/$id/media.json")->file()['name']);
        foreach (array_unique($this->bytes($id)) as $stem) {
            $stem === $current ? $this->unmark($id, $stem) : $this->mark($id, $stem);
        }
    }

    /** settle() for every file: once after an update from a release that marked none, and after a restore. */
    public function settleAll(): void
    {
        foreach ($this->ids() as $id) {
            try {
                $this->settle($id);
            } catch (ContentError) {
                // `check` reports a record that does not read, and it keeps no other file public.
                continue;
            }
        }
    }

    private function mark(string $id, string $stem): void
    {
        if (!is_file("$this->folder/$id/$stem.old") && !touch("$this->folder/$id/$stem.old")) {
            throw new \RuntimeException("Could not mark media/$id/$stem as an old version.");
        }
    }

    private function unmark(string $id, string $stem): void
    {
        if (is_file("$this->folder/$id/$stem.old") && !unlink("$this->folder/$id/$stem.old")) {
            throw new \RuntimeException("Could not make media/$id/$stem public.");
        }
    }

    /** What the names of a version's files start with. */
    private static function stem(string $name): string
    {
        return substr(basename($name), 0, 16);
    }

    /**
     * Where the bytes are. A document's address ends in a name people can read, since a browser shows it in the tab and
     * saves the file under it: the file's title for a visitor, and in the panel what the version itself was called.
     */
    private function address(string $id, string $name): string
    {
        $isDocument = str_ends_with($name, '.pdf');
        if ($this->forPanel && ($isDocument || !is_file($this->record($id)) || self::isOld("$this->folder/$id/$name"))) {
            return "/panel/api/media/$id/file" . ($isDocument ? '/' . $this->readable($id, $this->nameOf($id, $name)) : '') . "?name=$name";
        }

        return $isDocument ? "/media/$id/" . self::stem($name) . '/' . $this->readable($id) : "/media/$id/$name";
    }

    /** A document's name as the end of an address: words with a hyphen between them, which no mail program breaks. */
    private function readable(string $id, ?string $name = null): string
    {
        $title = $name ?? $this->get($id)?->field('title');
        $words = trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '-', (string) preg_replace('/\.pdf\z/i', '', is_string($title) ? $title : '')), '-');

        return rawurlencode($words === '' ? 'Dokument' : mb_substr($words, 0, 80)) . '.pdf';
    }

    /** What the version $version was called on the device it came from, or null when nobody knows. */
    public function nameOf(string $id, string $version): ?string
    {
        $name = @file_get_contents("$this->folder/$id/" . self::stem($version) . '.name');

        return $name === false ? null : $name;
    }

    public static function of(SiteFiles $site): self
    {
        return new self(dirname($site->content) . '/media', new AtomicFiles("$site->content/.changes/tmp"));
    }

    /**
     * The library with these records in place of those on disk, null for a file that is gone.
     * Nothing is written.
     *
     * @param array<string, ?MediaFile> $records
     */
    public function with(array $records): self
    {
        return new self($this->folder, $this->files, $records + $this->records, $this->forPanel);
    }

    public function get(string $id): ?MediaFile
    {
        if (array_key_exists($id, $this->records)) {
            return $this->records[$id];
        }
        $json = Ids::isMedia($id) ? @file_get_contents($this->record($id)) : false;

        return $json === false ? null : MediaFile::fromJson($json, "media/$id/media.json");
    }

    /** @return list<string> the ID of every file in the library, sorted */
    public function ids(): array
    {
        $ids = array_map(static fn (string $record): string => basename(dirname($record)), glob("$this->folder/md_*/media.json") ?: []);
        sort($ids, SORT_STRING);

        return array_values(array_filter($ids, Ids::isMedia(...)));
    }

    /**
     * Where the current version of the file is, for a visitor who asks for an old one by $name: at the width they
     * asked for, or the next wider one there is, or whole. Null when $name is of the current version, or the file is gone.
     */
    public function insteadOf(string $id, string $name): ?string
    {
        $version = $this->get($id)?->file();
        if ($version === null || self::stem($version['name']) === self::stem($name)) {
            return null;
        }
        $width = preg_match('/\A[0-9a-f]{16}-(\d+)\.(\w+)\z/', $name, $match) === 1 ? (int) $match[1] : null;
        foreach ($width === null || !isset($version['width']) ? [] : $this->sources($id, $version)[pathinfo($name, PATHINFO_EXTENSION)] ?? [] as [$url, $wide]) {
            if ($wide >= $width) {
                return $url;
            }
        }

        return $this->address($id, $version['name']);
    }

    /** Whether a file with the ID is in the library: its record exists, whatever it holds. */
    public function holds(string $id): bool
    {
        if (array_key_exists($id, $this->records)) {
            return $this->records[$id] !== null;
        }

        return Ids::isMedia($id) && is_file($this->record($id));
    }

    /** The URL of the file's current version, or null when no file has the ID. */
    public function url(string $id): ?string
    {
        $file = $this->get($id)?->file();

        return $file === null ? null : $this->address($id, $file['name']);
    }

    /**
     * The file as a page shows it, with its alt text in $lang, or null when no image has the ID. Only
     * the widths whose files are in the folder are offered, so a page never points at a missing one.
     */
    public function picture(string $id, string $lang): ?Picture
    {
        $file = $this->get($id);
        $version = $file?->file();
        if ($file === null || !isset($version['width'], $version['height'])) {
            return null;
        }
        $sources = $this->sources($id, $version);
        $alt = $file->fieldIn('alt', $lang);

        $focus = $file->field(Focus::NAME);
        $isWhole = Focus::isWhole($focus);

        return new Picture($this->address($id, $version['name']), $version['width'], $version['height'], is_string($alt) ? $alt : null, $sources['webp'], $sources[ImagePipeline::fallbackExtension($version['type'])], Focus::position($focus), $isWhole, $isWhole ? Surround::of($this->narrowest($id, $version)) : null);
    }

    /**
     * The path of the version's smallest file, which is the master where it has no widths.
     *
     * @param Version $version
     */
    private function narrowest(string $id, array $version): string
    {
        foreach (ImagePipeline::widths(max(1, $version['width'] ?? 1)) as $width) {
            foreach (['webp', ImagePipeline::fallbackExtension($version['type'])] as $extension) {
                $path = "$this->folder/$id/" . ImagePipeline::derivedName($version['name'], $width, $extension);
                if (is_file($path)) {
                    return $path;
                }
            }
        }

        return $this->path($id, $version);
    }

    /** The narrowest width that is sharp as the panel's thumbnail, also on a screen with two pixels to one. */
    private const int THUMBNAIL_WIDTH = 480;

    /**
     * The URL of a version of the file and of the derived width the panel shows as a thumbnail: the
     * version's own URL for a file without widths.
     *
     * @param Version $version
     * @return array{url: string, thumbnail: string}
     */
    public function urls(string $id, array $version): array
    {
        $url = $this->address($id, $version['name']);
        if (!isset($version['width'])) {
            return ['url' => $url, 'thumbnail' => $url];
        }

        $sources = $this->sources($id, $version);
        $files = $sources['webp'] ?: $sources[ImagePipeline::fallbackExtension($version['type'])];
        $wideEnough = array_filter($files, static fn (array $file): bool => $file[1] >= self::THUMBNAIL_WIDTH);

        return ['url' => $url, 'thumbnail' => (reset($wideEnough) ?: end($files) ?: [$url])[0]];
    }

    /**
     * The derived widths of an image version whose files are in the folder, by extension.
     *
     * @param Version $version
     * @return array<string, list<array{string, int}>>
     */
    private function sources(string $id, array $version): array
    {
        $sources = [];
        foreach (['webp', ImagePipeline::fallbackExtension($version['type'])] as $extension) {
            $sources[$extension] = [];
            foreach (ImagePipeline::widths(max(1, $version['width'] ?? 1)) as $width) {
                $name = ImagePipeline::derivedName($version['name'], $width, $extension);
                if (is_file("$this->folder/$id/$name")) {
                    $sources[$extension][] = [$this->address($id, $name), $width];
                }
            }
        }

        return $sources;
    }

    /** The text read from the file's current version, or null when it is not a PDF or its text could not be read. */
    public function text(string $id): ?string
    {
        $file = $this->get($id)?->file();
        $text = $file === null || $file['type'] !== 'application/pdf' ? false : @file_get_contents("$this->folder/$id/" . PdfText::name($file['name']));

        return $text === false ? null : $text;
    }

    /** @return list<MediaFile> every PDF whose current version's text could not be read, by ID */
    public function withoutText(): array
    {
        $files = array_map(fn (string $id) => $this->get($id), $this->ids());

        return array_values(array_filter($files, fn (?MediaFile $file) => $file !== null && $file->file()['type'] === 'application/pdf' && $this->text($file->id) === null));
    }

    /**
     * The PDF texts of the current versions of the files in $of, as `<md_ ID>/<name>`, sorted. A new one is the
     * only change to what search finds that the Change log does not record. One of a version that waits in a draft
     * changes nothing yet, and Publish records it.
     *
     * @param array<string, mixed> $of by file ID
     * @return list<string>
     */
    public function texts(array $of): array
    {
        $texts = [];
        foreach (glob("$this->folder/md_*/*.txt") ?: [] as $path) {
            [$id, $name] = [basename(dirname($path)), basename($path)];
            $current = isset($of[$id]) ? $this->get($id)?->file()['name'] : null;
            if ($current !== null && PdfText::name($current) === $name) {
                $texts[] = "$id/$name";
            }
        }
        sort($texts, SORT_STRING);

        return $texts;
    }

    /**
     * Whether the version's bytes are in the file's folder.
     *
     * @param Version $version
     */
    public function has(string $id, array $version): bool
    {
        return Ids::isMedia($id) && is_file($this->path($id, $version));
    }

    /**
     * Copies an upload to a temp file beside the library, for Upload::check() and add(). Whoever asks
     * for it deletes it.
     *
     * @param resource $from
     * @return ?string null when it is larger than $maxBytes
     */
    public function receive($from, ?int $maxBytes = null): ?string
    {
        return $this->files->receive($from, $maxBytes);
    }

    /**
     * Stores a checked upload in the file's folder: a photo as its master and widths, anything else as
     * it is, which moves the temp file there.
     *
     * @param Version $upload what Upload::check() found
     * @param string $name the client's file name, for messages
     * @return Version the stored version
     */
    public function add(string $id, string $path, array $upload, string $name): array
    {
        [$version, $files] = ImagePipeline::files($path, $upload, $name);
        $this->keep($id, $path, $version, $files, $name);

        return $version;
    }

    /**
     * Stores what ImagePipeline::files() made of the temp file $path, or moves it there when it made nothing.
     *
     * @param Version $version
     * @param array<string, string> $files the bytes by name
     * @param string $name the client's file name
     */
    public function keep(string $id, string $path, array $version, array $files, string $name): void
    {
        if (is_file($this->record($id)) && $this->currentStem($id) !== self::stem($version['name'])) {
            // First: a version someone tries in a draft is public at no moment.
            $this->mark($id, self::stem($version['name']));
        }
        $this->store($id, $files);
        if ($files === []) {
            $this->files->move($path, $this->path($id, $version));
        }
        if ($version['type'] === 'application/pdf') {
            // The same bytes may come again under another name, and the last one is what the person looks for.
            $this->files->replace("$this->folder/$id/" . self::stem($version['name']) . '.name', $name);
        }
    }

    /**
     * Every version of an image that has widths and whose master is in the file's folder.
     *
     * @return list<Version>
     */
    public function images(string $id): array
    {
        $images = [];
        foreach (array_keys($this->bytes($id)) as $name) {
            $path = "$this->folder/$id/$name";
            $size = preg_match('/\A[0-9a-f]{16}\.(?:jpg|png|webp)\z/', $name) === 1 ? @getimagesize($path) : false;
            if ($size !== false) {
                $images[] = ['name' => $name, 'type' => $size['mime'], 'size' => (int) filesize($path), 'width' => $size[0], 'height' => $size[1]];
            }
        }

        return $images;
    }

    /**
     * The file whose current version has the name $name, and so the same bytes, or null when there is none.
     *
     * @param \Closure(string): bool $isMeant by the file's ID
     */
    public function named(string $name, \Closure $isMeant): ?MediaFile
    {
        foreach (glob("$this->folder/md_*/$name") ?: [] as $path) {
            $file = $this->get(basename(dirname($path)));
            if ($file !== null && $file->file()['name'] === $name && $isMeant($file->id)) {
                return $file;
            }
        }

        return null;
    }

    /** @return list<string> the ID of every folder that holds no record and changed last before $time, sorted */
    public function withoutRecord(int $time): array
    {
        $ids = array_map(basename(...), glob("$this->folder/md_*", GLOB_ONLYDIR) ?: []);

        return array_values(array_filter($ids, fn (string $id): bool => Ids::isMedia($id) && !is_file($this->record($id)) && filemtime("$this->folder/$id") < $time));
    }

    /** Deletes the bytes stored for a file that never went live. */
    public function discard(string $id): void
    {
        if ($this->holds($id)) {
            throw new \LogicException("$id is in the library, so its bytes stay.");
        }
        if (is_dir("$this->folder/$id")) {
            $this->files->removeFolder("$this->folder/$id");
        }
    }

    /**
     * Where a version's bytes are.
     *
     * @param Version $version
     */
    public function path(string $id, array $version): string
    {
        return "$this->folder/$id/{$version['name']}";
    }

    /**
     * Stores a version's files, as ImagePipeline::files() names them, in the file's folder, which it
     * creates. A name is chosen from the bytes, so bytes already stored under it are the same bytes,
     * and storing twice is a no-op.
     *
     * @param array<string, string> $files the bytes by name
     */
    public function store(string $id, array $files): void
    {
        foreach ([$this->folder, "$this->folder/$id"] as $folder) {
            if (!is_dir($folder) && !mkdir($folder) && !is_dir($folder)) {
                throw new \RuntimeException("Could not create $folder.");
            }
        }
        foreach ($files as $name => $bytes) {
            // The name holds the hash of the bytes. Never half a file, on a host without `link` neither: its name would count as done.
            if (!is_file("$this->folder/$id/$name")) {
                $this->files->replace("$this->folder/$id/$name", $bytes);
            }
        }
    }

    public function write(MediaFile $file): void
    {
        if (!is_dir("$this->folder/$file->id")) {
            throw new \LogicException("$file->id has no folder: its bytes are stored before its record.");
        }
        $this->unmark($file->id, self::stem($file->file()['name']));
        $this->files->replace($this->record($file->id), $file->toJson());
        TestHooks::crashPoint('mediaWritten');
        $this->settle($file->id);
    }

    private function currentStem(string $id): ?string
    {
        $json = @file_get_contents($this->record($id));

        return $json === false ? null : self::stem(MediaFile::fromJson($json, "media/$id/media.json")->file()['name']);
    }

    /** Takes the file out of the library. Its bytes stay. */
    public function remove(string $id): void
    {
        if (is_file($this->record($id)) && !unlink($this->record($id))) {
            throw new \RuntimeException("Could not delete media/$id/media.json.");
        }
    }

    /**
     * A file of bytes in a file's folder: a version's master, a file derived from it at a width, or
     * the text read from a PDF.
     */
    private const string BYTES = '/\A([0-9a-f]{16})(?:-\d+)?\.(?:' . Upload::EXTENSION . '|txt)\z/';

    /**
     * Deletes the bytes of one version: its master and every file derived from it. Only pruning and
     * `redact` delete bytes.
     *
     * @return list<string> the deleted files, as paths in the Site, sorted
     */
    public function purge(string $id, string $name): array
    {
        if (preg_match(Upload::STORED_NAME, $name) !== 1) {
            throw new \LogicException("$name is not a version the library stored.");
        }
        $stem = pathinfo($name, PATHINFO_FILENAME);

        return $this->deleteBytes($id, array_keys(array_filter($this->bytes($id), static fn (string $of) => $of === $stem)));
    }

    /**
     * Every file of bytes in the file's folder that is not part of its current version, by name,
     * sorted: all of them once the file is deleted.
     *
     * @return list<string>
     */
    public function oldBytes(string $id): array
    {
        $current = $this->get($id)?->file()['name'];
        $stem = $current === null ? null : pathinfo($current, PATHINFO_FILENAME);

        return array_keys(array_filter($this->bytes($id), static fn (string $of) => $of !== $stem));
    }

    /**
     * Deletes files of bytes from the file's folder, then the folder once nothing is left in it.
     *
     * @param list<string> $files names in the folder
     * @return list<string> the deleted files, as paths in the Site, sorted
     */
    public function deleteBytes(string $id, array $files): array
    {
        if (!Ids::isMedia($id)) {
            // A `redact` of a Page has no bytes to delete.
            return $files === [] ? [] : throw new \LogicException("$id is not a media ID.");
        }
        $deleted = [];
        foreach ($files as $file) {
            if (preg_match(self::BYTES, $file) !== 1) {
                throw new \LogicException("media/$id/$file holds no bytes the library stored.");
            }
            if (!unlink("$this->folder/$id/$file")) {
                throw new \RuntimeException("Could not delete media/$id/$file.");
            }
            $deleted[] = "media/$id/$file";
        }
        $folder = "$this->folder/$id";
        foreach (array_diff(array_unique(array_map(self::stem(...), $files)), $this->bytes($id)) as $stem) {
            $this->unmark($id, $stem);
            @unlink("$this->folder/$id/$stem.name");
        }
        if (is_dir($folder) && array_diff(scandir($folder) ?: [], ['.', '..']) === []) {
            rmdir($folder);
        }
        sort($deleted);

        return $deleted;
    }

    /**
     * The files of bytes in the file's folder, sorted, each with the stem of the version it belongs to.
     *
     * @return array<string, string> name => version stem
     */
    private function bytes(string $id): array
    {
        if (!Ids::isMedia($id)) {
            throw new \LogicException("$id is not a media ID.");
        }
        $folder = "$this->folder/$id";
        $bytes = [];
        foreach (is_dir($folder) ? scandir($folder) ?: [] : [] as $file) {
            if (preg_match(self::BYTES, $file, $match) === 1) {
                $bytes[$file] = $match[1];
            }
        }
        ksort($bytes, SORT_STRING);

        return $bytes;
    }

    /**
     * The library's part of `leporello check`: every invalid record, value and Translation, and every
     * Stale translation.
     *
     * @return array{list<Problem>, list<Stale>}
     */
    public function check(Site $site): array
    {
        $problems = [];
        $stale = [];
        foreach (glob("$this->folder/*/media.json") ?: [] as $path) {
            $id = basename(dirname($path));
            $at = "media/$id/media.json";
            try {
                $file = MediaFile::fromJson((string) file_get_contents($path), $at);
            } catch (ContentError $e) {
                $problems[] = ['file' => $at, 'page' => $id, 'message' => $e->getMessage()];
                continue;
            }
            $found = match (true) {
                $file->id !== $id => [['message' => "holds the ID $file->id, but sits in the folder $id"]],
                !$this->has($id, $file->file()) => [['field' => '$file', 'message' => 'names ' . $file->file()['name'] . ', which is not in the folder']],
                default => [],
            };
            [$valueProblems, $staleHere] = self::problems($file, $site);
            foreach ([...$found, ...$valueProblems] as $problem) {
                $problems[] = ['file' => $at, 'page' => $id] + $problem;
            }
            foreach ($staleHere as $translation) {
                $stale[] = ['file' => $at, 'page' => $id] + $translation;
            }
        }

        return [$problems, $stale];
    }

    /**
     * What is wrong with a record's Field values and Translations, and which Translations are stale.
     *
     * @return array{list<array{field?: string, lang?: string, message: string}>, list<array{lang: string, field: string}>}
     */
    public static function problems(MediaFile $file, Site $site): array
    {
        $fields = MediaFile::fields();
        $problems = [];
        foreach ($file->storedFields() as $name => $value) {
            $field = $name === Focus::NAME ? Focus::field() : $fields[$name] ?? null;
            $found = $field === null ? [['field' => $name, 'message' => self::notAField($name)]] : $field->problems($value, $name, $site);
            array_push($problems, ...$found);
        }
        foreach (array_diff_key($fields, $file->storedFields()) as $name => $field) {
            $problems[] = ['field' => $name, 'message' => 'is missing; an empty Field is null'];
        }
        $stale = [];
        $languages = $site->translationLanguages();
        foreach ($file->translations() as $lang => $byField) {
            if (!in_array($lang, $languages, true) || !$byField instanceof \stdClass) {
                $problems[] = ['lang' => $lang, 'message' => "the Site does not translate into $lang, or its Translations are not an object by Field"];
                continue;
            }
            foreach (get_object_vars($byField) as $name => $translation) {
                $name = (string) $name;
                $field = $fields[$name] ?? null;
                $found = $field === null ? [['field' => $name, 'message' => self::notAField($name)]] : Translations::problems($field, $name, $translation, $site);
                foreach ($found as $problem) {
                    $problems[] = $problem + ['lang' => $lang];
                }
                if ($found === [] && $translation instanceof \stdClass && $translation->source !== Translations::source($file->field($name))) {
                    $stale[] = ['lang' => $lang, 'field' => $name];
                }
            }
        }

        return [$problems, $stale];
    }

    public static function notAField(string $name): string
    {
        return "$name is not a Field of a media file: " . implode(', ', array_keys(MediaFile::fields()));
    }

    private function record(string $id): string
    {
        return "$this->folder/$id/media.json";
    }

    /** The decoded record a `$media` change compares against, or null when no file has the ID. */
    public function decoded(string $id): ?\stdClass
    {
        if (array_key_exists($id, $this->records)) {
            return $this->records[$id]?->decoded();
        }
        $json = Ids::isMedia($id) ? @file_get_contents($this->record($id)) : false;
        if ($json === false) {
            return null;
        }
        $decoded = Json::decode($json);

        return $decoded instanceof \stdClass ? $decoded : null;
    }
}
