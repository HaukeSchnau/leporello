<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\ChangeWords;
use Leporello\Changes\EditingChangeSets;
use Leporello\Changes\FieldChange;
use Leporello\Changes\History;
use Leporello\Changes\MediaChanges;
use Leporello\Changes\Mentions;
use Leporello\Changes\Publish;
use Leporello\Changes\Redact;
use Leporello\Changes\Reverts;
use Leporello\Changes\Trash;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Media\Upload;
use Leporello\Media\Uses;
use Leporello\Render\Renderer;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\Users\Account;
use Leporello\Users\People;

/**
 * The panel's API under `history`: the Change log as people read it. PanelApi has checked the session.
 *
 *     GET  history?limit=20&before=<seq>&who=<account>&record=<ID>&once=1
 *                                               who changed what last, across the Site, the newest first; `once` gives
 *                                               each Page and person one entry
 *     GET  pages|media/<id>/history?before=<seq>  the versions of one record, 30 at a time
 *     GET  pages|media/<id>/history/<seq>       what it held after that entry, ready to be brought back
 *     GET  pages/<id>/history/<seq>/preview     the Page as it was then
 *     GET  pages|media/<id>/revert?id=<cs_>&alone=1  what undoing that entry from there would change online now
 *     GET  trash                                the deleted Pages and files, and the drafts the person discarded
 *     POST trash/<id> {way?, below?}            brings one back
 *     DELETE trash/<id>                         erases one for good, for admins
 *
 * An entry is `{seq, record, kind, title, who: {id, name}, at, what}`, with `wrote` when somebody else than `who` wrote it, `helped` when an Assistant made it, and
 * `deleted` when the record is not on the Site any more. `what` is a line for each change (ChangeWords). `record` is the Page or media file, and null for an entry about several (`kind` `several`).
 * Each record tells its own: a file what was changed on it, and a Page what was changed on its photos too.
 * What a content format step, an import or a `redact` did to the log is nobody's change, so it is left out.
 *
 * @phpstan-type Entry array{seq: int, record: ?string, kind: string, title: string, who: array{id: ?string, name: string}, at: string, what: non-empty-list<string>, wrote?: array{id: ?string, name: string}, helped?: true, deleted?: true}
 */
final class HistoryApi
{
    private const int LIMIT = 20;
    private const int MOST = 100;
    private const int VERSIONS = 30;

    /** How far back `once` looks for Pages and people it has no entry of yet. */
    private const int LOOKS_BACK = 500;

    /** Whose changes `who` means that no person did. */
    private const string NOBODY = 'technik';

    /** An entry on more records than these is one line about all of them. */
    private const int RECORDS = 3;

    /** Why something in the trash can't come back as it was. */
    private const array CANNOT = [
        'template' => 'Diese Art von Seite gibt es auf der Website nicht mehr. Sag bitte Bescheid, wer eure Website betreut.',
        'once' => 'Von dieser Art gibt es höchstens eine Seite, und inzwischen gibt es eine andere.',
        'noParent' => 'Die Seite darüber gibt es nicht mehr.',
        'taken' => 'Unter der alten Adresse liegt inzwischen eine andere Seite.',
        'incomplete' => 'Der Seite fehlt inzwischen etwas, das sie braucht.',
        'draftExists' => 'Die Seite liegt schon in deinem Entwurf.',
        'invalid' => 'Das lässt sich gerade nicht zurückholen. Sag bitte Bescheid, wer eure Website betreut.',
    ];

    private readonly Site $schema;
    private readonly History $history;
    private readonly Publish $publish;
    private readonly Trash $trash;
    private readonly EditingChangeSets $sets;
    private readonly ChangeLog $log;
    private readonly Pages $pages;
    private readonly Library $library;
    private readonly ChangeWords $words;
    private readonly People $people;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $uses = null;

    /** @var list<int>|null */
    private ?array $theirs = null;

    public function __construct(private readonly SiteFiles $site)
    {
        $files = new AtomicFiles("$site->content/.changes/tmp");
        $this->schema = $site->schema();
        $this->log = new ChangeLog("$site->content/.changes/log", $files);
        $this->pages = new Pages($site->content, $files);
        $this->library = Library::of($site)->forPanel();
        $this->people = People::of($site);
        $this->publish = Publish::of($site, $this->schema, AfterTheAnswer::index(...));
        $this->history = new History($site, $this->publish);
        $this->words = new ChangeWords($this->schema, (new Titles($this->schema, $this->pages, $this->library, $this->history, $site->access))->of(...), $this->history->bringsBack(...));
        $this->sets = new EditingChangeSets($site->content, $this->schema, $this->publish);
        $this->trash = new Trash($site, $this->publish, $this->history, $this->sets);
    }

    /** @return array{int, string, array<string, string>} */
    public function recent(Request $request): array
    {
        parse_str($request->query, $query);
        $number = static fn (string $key, int $else): ?int => !isset($query[$key]) ? $else : (is_string($query[$key]) && preg_match('/\A[1-9]\d{0,8}\z/', $query[$key]) === 1 ? (int) $query[$key] : null);
        [$limit, $before] = [$number('limit', self::LIMIT), $number('before', PHP_INT_MAX)];
        [$who, $record] = [$query['who'] ?? null, $query['record'] ?? null];
        if ($limit === null || $limit > self::MOST || $before === null || !($who === null || is_string($who)) || !($record === null || is_string($record))) {
            return PanelApi::json(400, ['error' => 'limit ist eine Zahl von 1 bis ' . self::MOST . ', before eine seq, who ein Konto und record eine Seite oder Datei.']);
        }
        $entries = [];
        $seen = [];
        $more = false;
        $looked = 0;
        foreach ($this->seqs($who, $record) as $seq) {
            $set = $seq < $before ? $this->theirPart($this->log->changeSet($seq)) : null;
            foreach ($set === null || !$set->isShownInHistory() ? [] : $this->entries($seq, $set) as $entry) {
                $key = $entry['record'] . ' ' . ($entry['who']['id'] ?? $entry['who']['name']);
                $isTheirs = $entry['record'] === null ? $this->site->access?->covers($set->changes ?? []) !== false : $this->isTheirs($entry['record']);
                if ($isTheirs && ($record === null || $entry['record'] === $record || $entry['record'] === null) && !(isset($query['once']) && isset($seen[$key]))) {
                    $seen[$key] = true;
                    $entries[] = $entry;
                }
            }
            if (count($entries) >= $limit || (isset($query['once']) && ++$looked >= self::LOOKS_BACK)) {
                $more = true;
                break;
            }
        }
        $last = $entries === [] ? 0 : $entries[count($entries) - 1]['seq'];

        return PanelApi::json(200, [
            // An entry that starts within the limit is given whole, so that `before` can go on after it.
            'history' => array_values(array_filter($entries, static fn (array $entry, int $i): bool => $i < $limit || $entry['seq'] === $entries[$limit - 1]['seq'], ARRAY_FILTER_USE_BOTH)),
            'more' => $more && $last > max(1, $this->log->oldest()),
            'people' => $this->authors(),
        ]);
    }

    /**
     * The entries to look through, the newest first.
     *
     * @return iterable<int>
     */
    private function seqs(?string $who, ?string $record): iterable
    {
        $theirs = $this->theirs();
        if ($who === null && $record === null && $theirs === null) {
            for ($seq = $this->log->head(), $oldest = max(1, $this->log->oldest()); $seq >= $oldest; $seq--) {
                yield $seq;
            }

            return;
        }
        $of = $record === null ? null : $this->seqsOf($record);
        $by = [];
        foreach ($who === null ? [] : $this->history->authors() as $author => $seqs) {
            array_push($by, ...(($this->people->who($author)['id'] ?? self::NOBODY) === $who ? $seqs : []));
        }
        $seqs = match (true) {
            $of === null => $by,
            $who === null => $of,
            default => array_intersect($of, $by),
        };
        $seqs = array_unique($theirs === null ? $seqs : ($who === null && $record === null ? $theirs : array_intersect($seqs, $theirs)));
        rsort($seqs);
        yield from $seqs;
    }

    /** @return list<int>|null the entries on what the person may change, or null for all, when that is the whole Site */
    private function theirs(): ?array
    {
        if ($this->site->access === null || $this->site->access->isWhole()) {
            return null;
        }

        return $this->theirs ??= array_merge([], ...array_map($this->history->of(...), array_values(array_filter($this->history->records(), $this->isTheirs(...)))));
    }

    private function isTheirs(string $record): bool
    {
        return $this->site->access === null || $this->site->access->mayChange($record) === true;
    }

    /** $set without what it says about files that are not the person's, which may show on their Pages all the same; null when that is all of it. */
    private function theirPart(?ChangeSet $set): ?ChangeSet
    {
        $changes = array_values(array_filter($set->changes ?? [], fn (FieldChange $change): bool => !Ids::isMedia($change->page) || $this->isTheirs($change->page)));

        return $set === null || ($changes === [] && $set->changes !== []) ? null : $set->withChanges($changes);
    }

    /** Whether a version from before comes back without $file: it is deleted, or somebody else's by now. */
    private function isGone(string $file): bool
    {
        return !$this->library->holds($file) || $this->site->access?->mayUse($file) === false;
    }

    /** @return list<array{id: string, name: string}> everyone the history names, by name, and who stands for what no person did */
    private function authors(): array
    {
        $people = [];
        $theirs = $this->theirs();
        foreach ($this->history->authors() as $author => $seqs) {
            if ($theirs !== null && array_intersect($seqs, $theirs) === []) {
                continue;
            }
            $who = $this->people->who($author);
            $people[$who['id'] ?? self::NOBODY] = $who['id'] === null ? People::NOBODY : $who['name'];
        }
        asort($people);

        return array_map(static fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($people), $people);
    }

    /** @return list<string> the Pages and files that `adopt` took into the log whole with $set, as they were found: nobody's news */
    private static function takenWhole(ChangeSet $set): array
    {
        return $set->author !== 'sync' ? [] : array_column(array_filter($set->changes, static fn (FieldChange $change): bool => in_array($change->field, ['$page', '$media'], true) && $change->after !== null), 'page');
    }

    /**
     * @param list<string> $files
     * @return array{library?: 'image'|'document'} among which files of the library those that are still there show
     */
    private function inLibrary(array $files): array
    {
        $file = array_values(array_filter(array_map(Library::of($this->site)->get(...), $files)))[0] ?? null;

        return $file === null ? [] : ['library' => Upload::kind($file->file()['type']) === 'image' ? 'image' : 'document'];
    }

    /** @return list<Entry> */
    private function entries(int $seq, ChangeSet $set): array
    {
        $records = array_values(array_diff(array_unique(array_column($set->changes, 'page')), self::takenWhole($set)));
        if ($records === []) {
            return [];
        }
        $pages = array_values(array_filter($records, Ids::isPage(...)));
        $by = $this->by($set);
        if ($set->ordersPages()) {
            return [['seq' => $seq, 'record' => null, 'kind' => 'several', 'title' => $this->folder($pages[0] ?? '')] + $by + ['what' => ['Umsortiert']]];
        }
        $shown = count($records) > 1 && $pages === [] && $set->describesFiles() ? $this->showing($records) : null;
        $about = $shown !== null ? [$shown] : ($pages === [] ? $records : $pages);
        if (count($about) > ($pages === [] ? 1 : self::RECORDS)) {
            $added = array_filter($set->changes, static fn (FieldChange $change): bool => $change->field === '$media' && $change->before === null);
            $describes = array_diff(array_column($set->changes, 'field'), ['alt']) === [];
            $what = match (true) {
                $pages === [] && count($added) === count($set->changes) => $set->reverts() === null ? 'Hochgeladen' : 'Zurückgeholt',
                $describes => 'Beschreibungen geändert',
                default => 'Geändert',
            };

            return [['seq' => $seq, 'record' => null, 'kind' => 'several', 'title' => count($about) . ($pages !== [] ? ' Seiten' : ($describes ? ' Fotos' : ' Dateien'))] + $by + ['what' => [$what]] + $this->inLibrary($pages === [] ? $records : [])];
        }

        return array_map(function (string $record) use ($seq, $set, $by): array {
            $live = $this->live($record);
            $then = $live ?? $this->inSet($set, $record);
            $what = $this->said($seq, $set, $record, $then);

            return ['seq' => $seq, 'record' => $record, 'kind' => self::kind($record, $then), 'title' => $this->title($record, $then)] + $by + ['what' => $what] + ($live === null ? ['deleted' => true] : []);
        }, $about);
    }

    /**
     * The Page that shows all of $files, which were described there together, or null when none or several do.
     *
     * @param list<string> $files
     */
    private function showing(array $files): ?string
    {
        $shows = array_keys(array_filter($this->uses(), static fn (array $uses): bool => array_diff($files, array_keys($uses)) === []));

        return count($shows) === 1 ? $shows[0] : null;
    }

    /** @return array<string, array<string, mixed>> what each live Page shows of the library */
    private function uses(): array
    {
        return $this->uses ??= (new Uses($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp")))->last();
    }

    /**
     * The entries that changed $record, the newest first: for a Page also those that changed only what its photos say,
     * since a visitor meets that there.
     *
     * @return list<int>
     */
    private function seqsOf(string $record): array
    {
        $own = $this->history->of($record);
        if (!Ids::isPage($record) || $this->pages->pathOf($record) === null) {
            return $own;
        }
        $seqs = array_fill_keys($own, true);
        foreach (array_filter(array_keys(Uses::inPage($this->pages->get($record))), $this->isTheirs(...)) as $file) {
            foreach (array_diff($this->history->of($file), array_keys($seqs)) as $seq) {
                if ($this->history->set($seq)?->describesFiles() === true) {
                    $seqs[$seq] = true;
                }
            }
        }
        krsort($seqs);

        return array_keys($seqs);
    }

    /** Who changed $record last after the entry $since, by name, or null when the log knows no one: a hand edit has no entry. */
    public function lastOn(string $record, int $since): ?string
    {
        $seq = $this->history->of($record)[0] ?? 0;
        $set = $seq > $since ? $this->history->set($seq) : null;
        $who = $set === null ? null : $this->people->who($set->answersFor());

        return $who === null || $who['id'] === null ? null : $who['name'];
    }

    /** @return non-empty-list<string> */
    private function said(int $seq, ChangeSet $set, string $record, Page|MediaFile|null $live): array
    {
        return $this->words->of(Reverts::own($set, $record, $live instanceof Page ? $live : null), $record, $live instanceof Page ? $live : null, fn (): ?Page => Ids::isPage($record) ? $this->history->page($record, $seq)[0] ?? null : null);
    }

    /** @return array{int, string, array<string, string>} the versions of $record, the newest first: each is what it held after an entry */
    public function versions(Request $request, string $record): array
    {
        $live = $this->live($record);
        if ($live === null) {
            return self::noRecord($record);
        }
        parse_str($request->query, $query);
        $before = is_string($query['before'] ?? null) && ctype_digit($query['before']) ? (int) $query['before'] : PHP_INT_MAX;
        $versions = [];
        $reverts = [];
        $more = false;
        $seqs = $this->seqsOf($record);
        foreach ($seqs as $seq) {
            if (count($versions) === self::VERSIONS) {
                $more = true;
                break;
            }
            $set = $this->theirPart($this->history->set($seq));
            if ($set === null) {
                continue;
            }
            if ($seq < $before) {
                $undo = Reverts::offer(Reverts::own($set, $record, $live instanceof Page ? $live : null), $record, $reverts[$set->id] ?? []);
                $versions[] = ['seq' => $seq, 'id' => $set->id] + $this->by($set) + ['what' => $this->said($seq, $set, $record, $live)]
                    + ($undo === null ? [] : ['undo' => $undo])
                    + ($set->reverts() === null || $this->history->bringsBack($set) ? [] : ['undoes' => true]);
            }
            // What undid a set is on the same record.
            if ($set->reverts() !== null) {
                $reverts[$set->reverts()][] = $set;
            }
        }
        if (!$more && $before > 1 && $this->history->hasStart($record)) {
            $versions[] = ['seq' => History::START, 'id' => null, 'who' => null, 'at' => null, 'what' => ['Stand davor']];
        }

        return PanelApi::json(200, ['versions' => $versions, 'more' => $more, 'newest' => $seqs[0] ?? null]);
    }

    /**
     * What $record held after the entry $seq, without the files that are gone by now, and what the person hears about
     * it: `what` is what bringing it back would change online, a line each, `gone` names what it mentions that is deleted, and `address` and `status` say that these differ from now, since
     * they stay as they are. `photos` counts those on it that were described otherwise then, which stays as well: a
     * description belongs to the photo.
     *
     * @return array{int, string, array<string, string>}
     */
    public function version(string $record, int $seq): array
    {
        if ($this->live($record) === null) {
            return self::noRecord($record);
        }
        if (Ids::isMedia($record)) {
            [$file, $now] = [$this->history->media($record, $seq), $this->library->get($record)];
            if ($file === null || $now === null) {
                return self::noVersion();
            }
            $kept = $this->library->has($record, $file->file());

            return PanelApi::json(200, ['seq' => $seq, 'record' => $file->decoded(), 'kept' => $kept, 'what' => $this->words->between($now, $kept ? $file : $file->withFile($now->file()))] + ($kept ? $this->library->urls($record, $file->file()) : []));
        }
        $then = $this->history->page($record, $seq);
        if ($then === null) {
            return self::noVersion();
        }
        [$page, $path] = $then;
        $gone = [];
        foreach (Mentions::in(Pages::json($page)) as $id) {
            if (Ids::isMedia($id) ? $this->isGone($id) : $this->pages->pathOf($id) === null) {
                $item = Ids::isMedia($id) && !$this->isTheirs($id) ? null : $this->trash->item($id);
                $gone[] = ['record' => $id, 'title' => $item === null ? null : Trash::title($item['page'] ?? $item['file']), 'trash' => $item !== null];
            }
        }

        return PanelApi::json(200, [
            'seq' => $seq,
            'page' => Mentions::withoutFiles(Pages::json($page), $this->isGone(...)),
            'gone' => $gone,
            'what' => $this->words->between($this->pages->get($record), $page),
            'address' => $path !== $this->pages->pathOf($record),
            'status' => $page->status !== $this->pages->get($record)->status,
            'photos' => count(array_filter(array_keys(Uses::inPage($page)), function (string $photo) use ($seq): bool {
                $now = $this->library->get($photo);

                return $now !== null && $this->history->media($photo, $seq)?->field('alt') !== $now->field('alt');
            })),
        ]);
    }

    /**
     * What undoing the entry `?id=` from $record would change online now, a line each, worked out as undoing it does:
     * the question before it says this. `asks` when others changed the same since, so that the person chooses first.
     *
     * @return array{int, string, array<string, string>}
     */
    public function undo(Request $request, string $record, string $author): array
    {
        parse_str($request->query, $query);
        $id = $query['id'] ?? null;
        if (!is_string($id) || !Ids::isChangeSet($id)) {
            return PanelApi::json(400, ['error' => 'id ist die ID einer Änderung.']);
        }
        $set = (new Reverts($this->site->content, $this->schema, $this->publish, $this->sets))->would($author, $record, $id, isset($query['alone']));
        if (!$set instanceof ChangeSet) {
            return PanelApi::json(200, ['what' => [], 'asks' => false, 'result' => $set['result']]);
        }
        $page = Ids::isPage($record) && $this->pages->pathOf($record) !== null ? $this->pages->get($record) : null;

        return PanelApi::json(200, [
            'what' => $this->words->would($set, $record, $page, fn (): ?Page => $page === null ? null : $this->publish->preview($page, $set->changes)),
            'asks' => $this->sets->moved($set) !== [],
        ]);
    }

    /** @return array{int, string, array<string, string>} the Page as it was after the entry $seq, with the files it showed while their bytes are kept */
    public function preview(Request $request, Account $account, string $record, int $seq): array
    {
        parse_str($request->query, $query);
        $lang = $query['lang'] ?? null;
        if ($lang !== null && !in_array($lang, $this->schema->translationLanguages(), true)) {
            return PanelApi::json(400, ['error' => 'In diese Sprache wird die Website nicht übersetzt.']);
        }
        $then = $this->pages->pathOf($record) === null ? null : $this->history->page($record, $seq);
        if ($then === null) {
            return self::noVersion();
        }
        try {
            $files = [];
            foreach (Mentions::in(Pages::json($then[0])) as $id) {
                if (Ids::isMedia($id) && $this->isGone($id)) {
                    $files[$id] = $this->site->access?->mayUse($id) === false ? null : $this->history->deletedMedia($id);
                }
            }

            return [200, (new Renderer($this->site, library: $this->library->with($files)))->preview($then[0], $lang), PanelApi::PREVIEW_HEADERS];
        } catch (\Throwable $e) {
            return PanelApi::noPreview($e, $account, $this->site, 'Zurückholen lässt sich diese Fassung trotzdem.', PanelApi::PREVIEW_HEADERS);
        }
    }

    /**
     * @param list<array<string, mixed>> $drafts what the person discarded, which they look for here too
     * @return array{int, string, array<string, string>}
     */
    public function trash(array $drafts): array
    {
        $items = array_values(array_filter($this->trash->items(), fn (array $item): bool => $item['page'] === null ? $this->isTheirs($item['record']) : $this->site->access?->mayCreate($item['page']->template) !== false));

        return PanelApi::json(200, ['trash' => array_map(function (array $item) use ($items): array {
            $was = $item['page'] ?? $item['file'];
            $urls = $item['file'] === null || !isset($item['file']->file()['width']) ? null : $this->library->urls($item['record'], $item['file']->file());

            return ['record' => $item['record'], 'kind' => self::kind($item['record'], $was), 'title' => Trash::title($was)] + $this->by($item['set'])
                + ($item['path'] === null ? [] : ['path' => $item['path'], 'below' => count(Trash::below($items, $item['path']))])
                + ['thumbnail' => $urls['thumbnail'] ?? null];
        }, $items), 'drafts' => $drafts]);
    }

    /** @return array{int, string, array<string, string>} */
    public function bringBack(Request $request, string $record, string $author): array
    {
        $input = PanelApi::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $way = $input->way ?? null;
        if (!($way === null || in_array($way, Trash::WAYS, true)) || !is_bool($input->below ?? false)) {
            return PanelApi::json(400, ['error' => 'way ist einer der angebotenen Wege, und below ist true oder false.']);
        }
        $answer = $this->trash->bringBack($author, $record, $way, $input->below ?? false);

        return match ($answer['result']) {
            'gone' => PanelApi::json(404, ['error' => 'Das liegt nicht mehr im Papierkorb. Vielleicht hat es schon jemand zurückgeholt.', 'code' => 'gone']),
            'cannot' => PanelApi::json(409, ['error' => self::CANNOT[$answer['code']] ?? self::CANNOT['invalid'], 'code' => $answer['code'], 'offers' => $answer['offers']]),
            default => PanelApi::json(200, ['gone' => count($answer['gone'])] + $answer),
        };
    }

    /**
     * Erases a deleted Page or file as `redact` does: its values in the whole log, a file's bytes, and every copy
     * on the webspace. What it can't reach, the panel says where it asks.
     *
     * @return array{int, string, array<string, string>}
     */
    public function erase(string $record, string $author): array
    {
        if (!isset($this->history->deleted()[$record])) {
            return PanelApi::json(404, ['error' => 'Das liegt nicht mehr im Papierkorb.', 'code' => 'gone']);
        }
        foreach ($this->sets->pending() as $set) {
            if ($set->status !== 'rejected' && in_array($record, array_column($set->changes, 'page'), true)) {
                return PanelApi::json(409, ['error' => 'Das liegt gerade in einem Entwurf. Verwerft ihn oder veröffentlicht ihn, dann geht es.', 'code' => 'inDraft']);
            }
        }
        // It reads and may rewrite the whole log, which takes a while on a Site with a long one.
        set_time_limit(300);
        (new Redact($this->site, $this->schema->sourceLanguage(), $this->publish, $record, Ids::isMedia($record) ? '$media' : '$page', $author))('Im Papierkorb endgültig gelöscht');

        return PanelApi::json(200, ['result' => 'erased']);
    }

    private function live(string $record): Page|MediaFile|null
    {
        return Ids::isMedia($record) ? $this->library->get($record) : ($this->pages->pathOf($record) === null ? null : $this->pages->get($record));
    }

    /** @return array{who: array{id: ?string, name: string}, at: string, wrote?: array{id: ?string, name: string}, helped?: true} */
    private function by(ChangeSet $set): array
    {
        $writer = $set->writtenBy();

        return ['who' => $this->people->who($set->answersFor()), 'at' => (string) $set->appliedAt] + ($writer === null ? [] : ['wrote' => $this->people->who($writer)]) + ($set->isProposal() ? ['helped' => true] : []);
    }

    /** @return array{int, string, array<string, string>} */
    private static function noRecord(string $record): array
    {
        return PanelApi::json(404, ['error' => Ids::isMedia($record) ? 'Diese Datei gibt es nicht.' : 'Diese Seite gibt es nicht.']);
    }

    /** @return array{int, string, array<string, string>} */
    private static function noVersion(): array
    {
        return PanelApi::json(404, ['error' => 'Diese Fassung gibt es nicht mehr.']);
    }

    /** The Page or file as $set creates or deletes it, for one that is not on the Site now. */
    private function inSet(ChangeSet $set, string $record): Page|MediaFile|null
    {
        foreach ($set->changes as $change) {
            $whole = $change->after ?? $change->before;
            if ($change->page === $record && in_array($change->field, ['$page', '$media'], true)) {
                return MediaChanges::addresses($change) ? MediaFile::fromDecoded($whole, "$record \$media") : Page::fromDecoded($whole, "$record \$page");
            }
        }

        return null;
    }

    private static function kind(string $record, Page|MediaFile|null $then): string
    {
        return match (true) {
            $record === Page::SITE => 'site',
            $then instanceof MediaFile => Upload::kind($then->file()['type']),
            Ids::isMedia($record) => 'file',
            default => 'page',
        };
    }

    private function title(string $record, Page|MediaFile|null $then): string
    {
        $title = $record === Page::SITE ? $this->schema->siteFields()?->label : (Ids::isPage($record) ? Titles::purpose($this->pages, $record) : null) ?? $then?->field('title');

        return is_string($title) && $title !== '' ? $title : (Ids::isMedia($record) ? 'Datei ohne Titel' : 'Seite ohne Titel');
    }

    /** What the Pages beside $page are to a person: those under the Page above them, or all at the top. */
    private function folder(string $page): string
    {
        $path = $this->pages->pathOf($page);
        $above = $path === null || !str_contains($path, '/') ? null : $this->pages->idOf(dirname($path));

        return $above === null ? 'Seiten' : 'Seiten unter „' . $this->title($above, $this->pages->get($above)) . '“';
    }
}
