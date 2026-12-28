<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\FileEntries;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Json;
use Leporello\Media\Library;
use Leporello\Media\Uses;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * Deletes files of the media library, several at once, with the entries that only list them (FileEntries), as one
 * Change set that goes live at once. A file stays when a Page needs it otherwise, or when somebody's pending Change
 * set holds it: what a colleague works on is not taken from under them.
 *
 * plan() says what would go and what stays, and why. delete() does it, if the plan is still the one the person saw.
 * The files then lie in the trash (Trash), which brings each back with its entries.
 *
 * @phpstan-import-type Answer from Publish
 * @phpstan-type Kept array{file: string, why: 'used'|'draft', pages: list<string>, author?: string}
 * @phpstan-type Plan array{files: list<string>, pages: list<string>, kept: list<Kept>, hash: string}
 */
final readonly class FileDeletion
{
    private string $changes;
    private AtomicFiles $files;

    public function __construct(private SiteFiles $site, private Site $schema, private Publish $publish, private EditingChangeSets $sets)
    {
        $this->changes = "$site->content/.changes";
        $this->files = new AtomicFiles("$this->changes/tmp");
    }

    /**
     * @param list<string> $files media IDs; one the library lacks is left out
     * @return Plan
     */
    public function plan(array $files): array
    {
        return $this->publish->hold(fn (): array => $this->planned($files)[0]);
    }

    /**
     * @param list<string> $files
     * @param string $hash the plan the person agreed to
     * @return Answer|array{result: 'changed', plan: Plan}|array{result: 'nothing'}
     */
    public function delete(string $author, array $files, string $hash): array
    {
        return $this->publish->write(function () use ($author, $files, $hash): ChangeSet|array {
            [$plan, $changes] = $this->planned($files);
            if ($changes === [] && $plan['kept'] === []) {
                return ['result' => 'nothing'];
            }

            return $changes !== [] && hash_equals($plan['hash'], $hash)
                ? ChangeSet::editing(Ids::newChangeSet(), ChangeSet::siteFormat($this->changes), $author, TestHooks::now(), $this->log()->head(), $changes)
                : ['result' => 'changed', 'plan' => $plan];
        });
    }

    /**
     * The changes that put the entries of $files back, which the deletion $live took along, on the Pages as they are
     * now. An entry goes behind the neighbour it had, so what a colleague changed since stays, and one whose Page is
     * gone stays away. Trash asks for them as it brings the files back.
     *
     * @param list<string> $files media IDs
     * @return list<FieldChange>
     */
    public static function entriesBack(ChangeSet $live, array $files, Pages $pages, string $sourceLanguage): array
    {
        $gone = array_diff(array_column(array_filter($live->changes, static fn (FieldChange $change): bool => $change->field === '$media'), 'page'), $files);
        $takes = static fn (mixed $entry): bool => array_intersect(array_column(Uses::inFields((object) ['entry' => $entry]), 0), $gone) === [];
        $changes = [];
        $back = [];
        foreach ($live->changes as $change) {
            if (MediaChanges::addresses($change) || $change->after === null && $change->translates($sourceLanguage) && preg_match('~/it_~', $change->field) === 1) {
                continue;
            }
            [$there, $now] = $pages->pathOf($change->page) === null ? [false, null] : $pages->value($change, $sourceLanguage);
            if (!$there) {
                continue;
            }
            $again = $change->translates($sourceLanguage) ? self::translationBack($change, $now, $takes) : FileEntries::putBack($now, $change->before, $change->after, $takes);
            if (!Json::equal($now, $again)) {
                $changes[] = new FieldChange($change->page, $change->field, $change->lang, $now, $again);
                $back[$change->page] = ($back[$change->page] ?? '') . Json::encode(['value' => $again]);
            }
        }
        foreach ($live->changes as $change) {
            // The Translation of something inside an entry comes along with it.
            if (MediaChanges::addresses($change) || $change->after !== null || !$change->translates($sourceLanguage) || preg_match_all('~/(it_\w+)~', $change->field, $items) === 0) {
                continue;
            }
            $isBack = array_filter($items[1], static fn (string $item): bool => !str_contains($back[$change->page] ?? '', "\"$item\"")) === [];
            if ($isBack && $pages->value($change, $sourceLanguage)[1] === null) {
                $changes[] = $change->inverse();
            }
        }

        return $changes;
    }

    /** @param \Closure(mixed): bool $takes */
    private static function translationBack(FieldChange $change, mixed $now, \Closure $takes): mixed
    {
        $value = static fn (mixed $translation): mixed => $translation instanceof \stdClass ? $translation->value ?? null : null;
        $holder = $now ?? $change->before;
        if (!$holder instanceof \stdClass) {
            return $now;
        }
        $again = clone $holder;
        $again->value = FileEntries::putBack($value($now), $value($change->before), $value($change->after), $takes);

        return $again->value === null ? $now : $again;
    }

    /**
     * @param list<string> $files
     * @return array{Plan, list<FieldChange>}
     */
    private function planned(array $files): array
    {
        $library = Library::of($this->site);
        $going = array_values(array_filter(array_unique($files), $library->holds(...)));
        $kept = [];
        foreach ($this->held($going) as $file => $author) {
            $kept[$file] = ['file' => $file, 'why' => 'draft', 'pages' => [], 'author' => $author];
        }
        $going = array_values(array_diff($going, array_keys($kept)));
        $dump = json_decode(Json::encode($this->schema->toDump()), true);
        $pages = new Pages($this->site->content, $this->files);
        $using = array_values(array_unique(array_merge(...array_map(
            static fn (string $file, array $uses): array => in_array($file, $going, true) ? array_column($uses, 'page') : [],
            array_keys($all = (new Uses($this->site->content, $this->files))->rebuild()['uses']),
            $all,
        ))));
        do {
            $needed = [];
            $changes = [];
            foreach ($using as $page) {
                [$fields, $stay] = FileEntries::without($pages->get($page), is_array($dump) ? $dump : [], $going);
                foreach ($stay as $file) {
                    $needed[$file][] = $page;
                }
                foreach ($fields as [$path, $lang, $before, $after]) {
                    $changes[] = new FieldChange($page, $path, $lang, $before, $after);
                }
            }
            foreach ($needed as $file => $on) {
                $kept[$file] = ['file' => $file, 'why' => 'used', 'pages' => $on];
            }
            $going = array_values(array_diff($going, array_keys($needed)));
        } while ($needed !== []);

        $deletes = array_map(static fn (string $file): FieldChange => new FieldChange($file, '$media', null, $library->decoded($file), null), $going);
        $set = [...$deletes, ...$going === [] ? [] : $changes];

        return [[
            'files' => $going,
            'pages' => $going === [] ? [] : array_values(array_unique(array_column($changes, 'page'))),
            'kept' => array_values($kept),
            'hash' => hash('sha256', Json::encode(array_map(static fn (FieldChange $change): array => $change->toJson(), $set))),
        ], $set];
    }

    /**
     * Whose pending Change set holds which of the files, as a change on it or in a value it sets.
     *
     * @param list<string> $files
     * @return array<string, string> the author by media ID
     */
    private function held(array $files): array
    {
        $held = [];
        foreach ($files === [] ? [] : $this->sets->pending() as $set) {
            if ($set->status === 'rejected') {
                continue;
            }
            $holds = [];
            foreach ($set->changes as $change) {
                $holds[$change->page] = true;
                foreach (Uses::inFields((object) ['value' => $change->after]) as [$file]) {
                    $holds[$file] = true;
                }
            }
            $held += array_fill_keys(array_filter($files, static fn (string $file): bool => isset($holds[$file])), $set->author);
        }

        return $held;
    }

    private function log(): ChangeLog
    {
        return new ChangeLog("$this->changes/log", $this->files);
    }
}
