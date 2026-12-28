<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\EditingChangeSets;
use Leporello\Changes\FieldChange;
use Leporello\Changes\FileDeletion;
use Leporello\Changes\Publish;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Media\Focus;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Schema\Site;
use Leporello\Schema\Template;
use Leporello\SiteFiles;
use Leporello\TestHooks;
use Leporello\Users\People;

/**
 * What the panel does to files of the library in one press, live at once and with "Rückgängig" beside it: another
 * version in place of the current one, several files deleted with the entries that list them, and several photos
 * described together. Each is one Change set.
 *
 * @phpstan-import-type Version from \Leporello\Media\Upload
 * @phpstan-import-type Plan from FileDeletion
 * @phpstan-type Response array{int, string, array<string, string>}
 */
final readonly class FilesApi
{
    /** The routes under `media/` that name no file of their own. */
    public const array ROUTES = ['media/deletion', 'media/details'];

    private Site $schema;
    private Publish $publish;
    private People $people;

    /** @param string $author who asks, as a Change set names them */
    public function __construct(private SiteFiles $site, private string $author)
    {
        $this->schema = $site->schema();
        $this->publish = Publish::of($site, $this->schema);
        $this->people = People::of($site);
    }

    /**
     * Makes $version, whose bytes are in the file's folder, the current one. The photo's point stays while both have
     * the same proportions; on another shape it would point somewhere else, so it goes.
     *
     * @param Version $version
     * @return array{result: 'live'|'same', id?: string} what became of it, or why it could not go live
     */
    public function useVersion(string $file, array $version): array
    {
        $answer = $this->publish->write(function () use ($file, $version): ChangeSet|array {
            $now = Library::of($this->site)->get($file);
            if ($now === null || $now->file()['name'] === $version['name']) {
                return ['result' => 'same'];
            }
            $focus = $now->field(Focus::NAME);
            $changes = [new FieldChange($file, '$file', null, (object) $now->file(), (object) $version)];
            if ($focus !== null && !Focus::survives($now->file(), $version)) {
                $changes[] = new FieldChange($file, Focus::NAME, null, $focus, null);
            }

            return $this->set($changes);
        });

        return match ($answer['result']) {
            'same' => ['result' => 'same'],
            'live' => ['result' => 'live', 'id' => $answer['id']],
            default => throw new \LogicException("Publishing a version of $file answered {$answer['result']}."),
        };
    }

    /**
     * An earlier version is current again, from `{name}`.
     *
     * @return Response
     */
    public function bringBack(Request $request, string $file): array
    {
        $input = PanelApi::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        foreach ($this->versions($file) as $entry) {
            if ($entry['version']['name'] === ($input->name ?? null)) {
                return PanelApi::json(200, $this->useVersion($file, $entry['version']));
            }
        }

        return PanelApi::json(404, ['error' => 'Diese Fassung gibt es nicht mehr.']);
    }

    /**
     * Every version of the file whose bytes are still kept, the current one first and the others newest first, with
     * when each went online last and who did that. Neither is known of one that an import brought.
     *
     * @return list<array{version: Version, current: bool, at: ?string, who: ?array{id: ?string, name: string}}>
     */
    public function versions(string $id): array
    {
        $library = Library::of($this->site);
        $current = $library->get($id)?->file();
        $log = new ChangeLog("{$this->site->content}/.changes/log", new AtomicFiles("{$this->site->content}/.changes/tmp"));
        $versions = [];
        $see = static function (mixed $value, ?string $at, ?string $author) use (&$versions, $id): void {
            try {
                $version = $value === null ? null : MediaFile::version($value, "$id \$file");
            } catch (ContentError) {
                return;
            }
            if ($version !== null) {
                $known = $versions[$version['name']] ?? null;
                unset($versions[$version['name']]);
                $versions[$version['name']] = ['version' => $version, 'at' => $at ?? $known['at'] ?? null, 'author' => $author ?? $known['author'] ?? null];
            }
        };
        foreach ($log->dated() as [$at, $page, $change, , $author]) {
            if ($page !== $id || !in_array($change->field ?? null, ['$file', '$media'], true)) {
                continue;
            }
            $file = static fn (mixed $value): mixed => $change->field === '$media' && $value instanceof \stdClass ? $value->file ?? null : $value;
            $see($file($change->before ?? null), null, null);
            $see($file($change->after ?? null), $at, $author);
        }
        if ($current !== null) {
            $see((object) $current, null, null);
        }

        return array_values(array_map(
            fn (array $entry): array => ['version' => $entry['version'], 'current' => $entry['version']['name'] === ($current['name'] ?? null), 'at' => $entry['at'], 'who' => $entry['author'] === null ? null : $this->people->who($entry['author'])],
            array_filter(array_reverse($versions), static fn (array $entry): bool => $library->has($id, $entry['version'])),
        ));
    }

    /**
     * What deleting `{files: [<media ID>]}` would take along and what stays, and why; with `agreed`, the `hash` of
     * the answer the person saw, it deletes them. When that changed since, the answer is the new one.
     *
     * @return Response
     */
    public function delete(Request $request): array
    {
        $input = PanelApi::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $files = array_values(array_filter(is_array($input->files ?? null) ? $input->files : [], static fn (mixed $id): bool => is_string($id) && Ids::isMedia($id)));
        $agreed = $input->agreed ?? null;
        if ($files === [] || !($agreed === null || is_string($agreed))) {
            return PanelApi::json(400, ['error' => 'files ist eine Liste von Datei-IDs, und agreed der hash der Antwort davor.']);
        }
        $deletion = $this->deletion();
        if ($agreed === null) {
            return PanelApi::json(200, ['plan' => $this->shown($deletion->plan($files))]);
        }
        $answer = $deletion->delete($this->author, $files, $agreed);

        return match ($answer['result']) {
            'changed' => PanelApi::json(409, ['error' => 'Inzwischen hat sich etwas geändert. Sieh noch einmal nach, was gelöscht wird.', 'code' => 'planChanged', 'plan' => $this->shown($answer['plan'])]),
            'nothing' => PanelApi::json(404, ['error' => 'Diese Dateien sind schon gelöscht.', 'code' => 'nothing']),
            default => PanelApi::published($answer),
        };
    }

    /**
     * Puts what several files say about themselves online together, from `{changes: [{file, field, before, after}]}`.
     *
     * @return Response
     */
    public function describe(Request $request): array
    {
        $input = PanelApi::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $changes = [];
        foreach (is_array($input->changes ?? null) ? $input->changes : [] as $change) {
            if (!$change instanceof \stdClass || !is_string($change->file ?? null) || !Ids::isMedia($change->file) || !is_string($change->field ?? null) || str_starts_with($change->field, '$') || !property_exists($change, 'before') || !property_exists($change, 'after')) {
                $changes = [];
                break;
            }
            $changes[] = new FieldChange($change->file, $change->field, null, $change->before, $change->after);
        }
        if ($changes === []) {
            return PanelApi::json(400, ['error' => 'changes ist eine Liste von {file, field, before, after}.']);
        }
        $answer = $this->publish->now($changes, $this->author);

        return $answer['result'] === 'conflicted'
            ? PanelApi::json(409, ['error' => 'Jemand hat eines dieser Fotos inzwischen geändert. Lade die Seite neu und sieh dir die neue Fassung an.', 'code' => 'photosMoved'])
            : PanelApi::published($answer);
    }

    /**
     * @param Plan $plan
     * @return array<string, mixed>
     */
    private function shown(array $plan): array
    {
        $titles = [];
        foreach ((new Pages($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp")))->all($this->schema) as $path => $page) {
            $title = $page->field('title');
            $titles[$page->id] = ['page' => $page->id, 'path' => (string) $path, 'title' => is_string($title) ? $title : null];
        }
        $titles[Page::SITE] = ['page' => Page::SITE, 'path' => Template::SITE, 'title' => $this->schema->siteFields()?->label];
        $on = static fn (string ...$pages): array => array_values(array_filter($titles, static fn (array $entry): bool => in_array($entry['page'], $pages, true)));

        return [
            'files' => $plan['files'],
            'pages' => $on(...$plan['pages']),
            'kept' => array_map(fn (array $kept): array => ['file' => $kept['file'], 'why' => $kept['why'], 'pages' => $on(...$kept['pages'])] + (isset($kept['author']) ? ['who' => $this->people->who($kept['author'])] : []), $plan['kept']),
            'hash' => $plan['hash'],
        ];
    }

    private function deletion(): FileDeletion
    {
        return new FileDeletion($this->site, $this->schema, $this->publish, new EditingChangeSets($this->site->content, $this->schema, $this->publish));
    }

    /** @param list<FieldChange> $changes */
    private function set(array $changes): ChangeSet
    {
        $folder = "{$this->site->content}/.changes";

        return ChangeSet::editing(Ids::newChangeSet(), ChangeSet::siteFormat($folder), $this->author, TestHooks::now(), (new ChangeLog("$folder/log", new AtomicFiles("$folder/tmp")))->head(), $changes);
    }
}
