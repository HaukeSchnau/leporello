<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Render\Redirects;
use Leporello\Render\UrlTree;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The deleted Pages and media files, which come back from the Change log. One is here as long as the log holds the
 * entry that deleted it, and a file as long as its bytes are kept: nothing goes by itself, only `prune` and
 * `redact` take it away.
 *
 * What comes back goes online at once, as it was and where it was, in a Change set that `reverts` the one that
 * deleted it. A Page brings the deleted files it shows along, and a file the list entries that went with it. When it can't be that way, the answer says why, and
 * offers the ways that work.
 *
 * @phpstan-type Item array{record: string, seq: int, set: ChangeSet, page: ?Page, path: ?string, file: ?MediaFile}
 * @phpstan-type Way 'above'|'moved'|'top'|'address'|'draft'
 * @phpstan-type Offer array{way: Way, name?: string, path?: string}
 * @phpstan-type Refused array{result: 'cannot', code: string, offers: list<Offer>}
 * @phpstan-type Back array{result: 'live'|'draft', record: string, path: ?string, status: ?string, gone: list<string>, count: int, pages?: int}
 */
final readonly class Trash
{
    /** The ways a person may choose when a Page can't come back as it was. */
    public const array WAYS = ['above', 'moved', 'top', 'address', 'draft'];

    /** The most the list shows, the last ones deleted. */
    private const int MOST = 300;

    private Site $schema;
    private Pages $pages;
    private Library $library;
    private AtomicFiles $files;

    public function __construct(private SiteFiles $site, private Publish $publish, private History $history, private EditingChangeSets $sets)
    {
        $this->schema = $site->schema();
        $this->files = new AtomicFiles("$site->content/.changes/tmp");
        $this->pages = new Pages($site->content, $this->files);
        $this->library = Library::of($site);
    }

    /** @return list<Item> the last one deleted first */
    public function items(): array
    {
        $items = [];
        foreach ($this->history->deleted() as $record => $seq) {
            $item = $this->item($record, $seq);
            if ($item !== null) {
                $items[] = $item;
            }
            if (count($items) === self::MOST) {
                break;
            }
        }

        return $items;
    }

    /** @return ?Item null when $record is not deleted, or a file has lost its bytes */
    public function item(string $record, ?int $seq = null): ?array
    {
        $seq ??= $this->history->deleted()[$record] ?? null;
        $set = $seq === null ? null : $this->history->set($seq);
        if ($seq === null || $set === null) {
            return null;
        }
        if (Ids::isMedia($record)) {
            $file = $this->history->deletedMedia($record);

            return $file === null || $this->library->holds($record) ? null : ['record' => $record, 'seq' => $seq, 'set' => $set, 'page' => null, 'path' => null, 'file' => $file];
        }
        // One that someone put back by hand is there.
        $was = $this->pages->pathOf($record) === null ? $this->history->page($record, $seq - 1) : null;

        return $was === null ? null : ['record' => $record, 'seq' => $seq, 'set' => $set, 'page' => $was[0], 'path' => $was[1], 'file' => null];
    }

    /**
     * The deleted Pages that lay below $path.
     *
     * @param list<Item> $items
     * @return list<Item>
     */
    public static function below(array $items, string $path): array
    {
        return array_values(array_filter($items, static fn (array $item): bool => $item['path'] !== null && str_starts_with($item['path'], "$path/")));
    }

    /**
     * Brings $record back for $author.
     *
     * @param ?Way $way one of those the answer before offered
     * @param bool $withBelow whether the deleted Pages below it come back too, or the files deleted together with a file
     * @return Back|Refused|array{result: 'gone'}
     */
    public function bringBack(string $author, string $record, ?string $way, bool $withBelow): array
    {
        $back = null;
        $answer = $this->publish->write(function () use ($author, $record, $way, $withBelow, &$back): ChangeSet|Together|array {
            $item = $this->item($record);
            if ($item === null) {
                return ['result' => 'gone'];
            }
            if ($item['file'] !== null) {
                $files = [$record => $item['file']];
                foreach ($withBelow ? $item['set']->changes : [] as $change) {
                    $other = $change->field === '$media' && $change->after === null ? $this->item($change->page) : null;
                    $files += $other === null || $other['file'] === null || $other['seq'] !== $item['seq'] ? [] : [$change->page => $other['file']];
                }
                $back = ['result' => 'live', 'record' => $record, 'path' => null, 'status' => null, 'gone' => [], 'count' => count($files)];
                // The entries that went with them, unless an update changed since how Content is written.
                $entries = $item['set']->deletesFiles() && $item['set']->format === ChangeSet::siteFormat("{$this->site->content}/.changes")
                    ? FileDeletion::entriesBack($item['set'], array_keys($files), $this->pages, $this->schema->sourceLanguage())
                    : [];
                $back['pages'] = count(array_unique(array_column($entries, 'page')));

                return $this->reverting($item, [...array_values(array_map(self::file(...), $files)), ...$entries], $author);
            }
            $page = $item['page'];
            $path = $item['path'];
            if ($page === null || $path === null) {
                return ['result' => 'gone'];
            }
            $template = $this->schema->template($page->template);
            if ($template === null) {
                return ['result' => 'cannot', 'code' => 'template', 'offers' => []];
            }
            if ($template->isOnce() && array_filter(array_keys($this->pages->paths()), fn (string $id): bool => $this->pages->get($id)->template === $page->template) !== []) {
                return ['result' => 'cannot', 'code' => 'once', 'offers' => []];
            }
            $all = $this->items();
            $target = match ($way) {
                'moved' => ltrim(($this->movedParent($path) ?? '') . '/' . basename($path), '/'),
                'top' => basename($path),
                'address' => $this->freeAddress($path),
                default => $path,
            };
            $placed = [[$page, $target], ...array_map(static fn (array $below): array => [$below['page'], $target . substr((string) $below['path'], strlen($path))], $withBelow ? self::below($all, $path) : [])];
            foreach ($way === 'above' ? $this->above($all, $path) : [] as $above) {
                $placed[] = [$above['page'], (string) $above['path']];
            }
            [$changes, $gone] = $this->pagesBack($placed);
            $set = $this->reverting($item, $changes, $author);
            $back = ['result' => 'live', 'record' => $record, 'path' => $target, 'status' => $page->status, 'gone' => $gone, 'count' => count($placed)];
            if ($way === 'draft') {
                if ($this->sets->own($author, $page->id) !== null) {
                    return ['result' => 'cannot', 'code' => 'draftExists', 'offers' => []];
                }
                $draft = $this->draftOf($author, array_values(array_filter($changes, static fn (FieldChange $change): bool => $change->page === $page->id)));
                $back = ['result' => 'draft', 'count' => 1] + $back;
                $files = array_values(array_filter($changes, MediaChanges::addresses(...)));

                // The files it shows go online with it, since a draft names only files that are there.
                if ($files !== []) {
                    return new Together($this->reverting($item, $files, $author), put: [$draft]);
                }
                $this->publish->pending()->put($draft);

                return ['result' => 'live'];
            }
            $refusal = $this->publish->refusal($set);
            if ($refusal !== null && $way === 'address') {
                // Its address in another language is taken as well.
                $set = $this->reverting($item, array_map(self::withoutSlugs(...), $changes), $author);
                $refusal = $this->publish->refusal($set);
            }

            return $refusal === null ? $set : $this->refused($refusal, $all, $path, $template->folders(array_values($this->pages->paths())) === []);
        });

        return $answer['result'] === 'live' && $back !== null ? $back : match ($answer['result']) {
            'cannot', 'gone' => $answer,
            default => ['result' => 'cannot', 'code' => 'invalid', 'offers' => []],
        };
    }

    /**
     * The changes that create the Pages again at their new paths, and the deleted files they show, without what no
     * longer exists and without files that are somebody else's by now.
     *
     * @param list<array{?Page, string}> $placed
     * @return array{list<FieldChange>, list<string>} the changes, and the files that stay away
     */
    private function pagesBack(array $placed): array
    {
        $changes = $files = $gone = [];
        foreach ($placed as [$page, $path]) {
            if ($page === null) {
                continue;
            }
            foreach (Mentions::in(Pages::json($page)) as $id) {
                $mayUse = !Ids::isMedia($id) || $this->site->access?->mayUse($id) !== false;
                if (Ids::isMedia($id) && (!$mayUse || !$this->library->holds($id)) && !isset($files[$id])) {
                    $file = $mayUse ? $this->history->deletedMedia($id) : null;
                    if ($file === null) {
                        $gone[$id] = true;
                    } else {
                        $files[$id] = self::file($file);
                    }
                }
            }
            $changes[] = new FieldChange($page->id, '$page', null, null, Mentions::withoutFiles(Pages::json($page), static fn (string $id): bool => isset($gone[$id])));
            $changes[] = new FieldChange($page->id, '$path', null, null, $path);
        }

        return [[...$changes, ...array_values($files)], array_keys($gone)];
    }

    /**
     * A Page that can't go online as it is, as a new draft of $author's.
     *
     * @param list<FieldChange> $changes
     */
    private function draftOf(string $author, array $changes): ChangeSet
    {
        $this->publish->demand($changes);
        $head = (new ChangeLog("{$this->site->content}/.changes/log", $this->files))->head();

        return ChangeSet::editing(Ids::newChangeSet(), ChangeSet::siteFormat("{$this->site->content}/.changes"), $author, TestHooks::now(), $head, $changes);
    }

    /**
     * Why a Page can't come back as it was, and what works instead.
     *
     * @param array{result: string, conflicts?: list<array{reason?: string, ...}>, problems?: list<array{code: string, ...}>, ...} $refusal
     * @param list<Item> $all
     * @param bool $anywhere whether its Template lets it lie at the top
     * @return Refused
     */
    private function refused(array $refusal, array $all, string $path, bool $anywhere): array
    {
        $codes = [...array_column($refusal['conflicts'] ?? [], 'reason'), ...array_column($refusal['problems'] ?? [], 'code')];
        if (in_array('noParent', $codes, true)) {
            $above = $this->above($all, $path);
            $moved = $this->movedParent($path);
            $offers = match (true) {
                $moved !== null => [['way' => 'moved', 'name' => $this->titleAt($moved), 'path' => "$moved/" . basename($path)]],
                $above !== [] => [['way' => 'above', 'name' => self::title($above[0]['page'])]],
                default => [],
            };

            return ['result' => 'cannot', 'code' => 'noParent', 'offers' => [...$offers, ...($anywhere ? [['way' => 'top', 'path' => basename($path)]] : [])]];
        }
        if (array_intersect(['taken', 'urlClash', 'reservedPath'], $codes) !== []) {
            return ['result' => 'cannot', 'code' => 'taken', 'offers' => [['way' => 'address', 'path' => $this->freeAddress($path)]]];
        }

        return ['result' => 'cannot', 'code' => 'incomplete', 'offers' => $refusal['result'] === 'format-mismatch' ? [] : [['way' => 'draft']]];
    }

    /**
     * The deleted Pages above $path that would have to be there, the nearest first; none when one of them is not here.
     *
     * @param list<Item> $all
     * @return list<Item>
     */
    private function above(array $all, string $path): array
    {
        $above = [];
        for ($parent = dirname($path); $parent !== '.' && !$this->pages->occupied($parent); $parent = dirname($parent)) {
            $item = array_values(array_filter($all, static fn (array $item): bool => $item['path'] === $parent))[0] ?? null;
            if ($item === null) {
                return [];
            }
            $above[] = $item;
        }

        return $above;
    }

    /** Where the Page above $path lies now, when it moved since. */
    private function movedParent(string $path): ?string
    {
        $parent = dirname($path);
        if ($parent === '.' || $this->pages->occupied($parent)) {
            return null;
        }
        $tree = UrlTree::of($this->site);
        $to = Redirects::of($this->site, $tree)->at("/$parent/");
        $found = $to === null || $to[1] === null ? null : $tree->page($to[1]);
        $id = $found === null ? null : $found[0]->id;

        return $id === null ? null : $this->pages->pathOf($id);
    }

    /** The first address beside $path that is free: `/kurs-2/` for `/kurs/`. */
    private function freeAddress(string $path): string
    {
        $reserved = $this->schema->reservedSlugs();
        for ($n = 2; ; $n++) {
            if (!$this->pages->occupied("$path-$n") && UrlTree::unreachable("$path-$n", $reserved) === null) {
                return "$path-$n";
            }
        }
    }

    private function titleAt(string $path): string
    {
        $id = $this->pages->idOf($path);

        return self::title($id === null ? null : $this->pages->get($id));
    }

    public static function title(Page|MediaFile|null $record): string
    {
        $title = $record?->field('title');

        return is_string($title) && $title !== '' ? $title : ($record instanceof MediaFile ? 'Datei ohne Titel' : 'Seite ohne Titel');
    }

    /**
     * @param Item $item
     * @param list<FieldChange> $changes that bring things back
     */
    private function reverting(array $item, array $changes, string $author): ChangeSet
    {
        $deletion = $item['set']->withChanges(array_map(static fn (FieldChange $change): FieldChange => $change->inverse(), $changes));

        return ChangeSet::revertOf($deletion, $this->publish->newId(), ChangeSet::siteFormat("{$this->site->content}/.changes"), $author, TestHooks::now());
    }

    private static function file(MediaFile $file): FieldChange
    {
        return new FieldChange($file->id, '$media', null, null, $file->decoded());
    }

    private static function withoutSlugs(FieldChange $change): FieldChange
    {
        if ($change->field !== '$page') {
            return $change;
        }
        $page = Page::fromDecoded($change->after, '$page');
        foreach (array_keys($page->translations()) as $lang) {
            $page = $page->withTranslation((string) $lang, UrlTree::SLUG, null);
        }

        return $change->withAfter(Pages::json($page));
    }
}
