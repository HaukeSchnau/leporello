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
use Leporello\Changes\Trash;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Media\Upload;
use Leporello\Render\Renderer;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\Users\Account;
use Leporello\Users\People;

/**
 * The panel's API under `history`: the Change log as people read it. PanelApi has checked the session.
 *
 *     GET  history?limit=20                     who changed what last, across the Site, the newest first
 *     GET  pages|media/<id>/history?before=<seq>  the versions of one record, 30 at a time
 *     GET  pages|media/<id>/history/<seq>       what it held after that entry, ready to be brought back
 *     GET  pages/<id>/history/<seq>/preview     the Page as it was then
 *     GET  trash                                the deleted Pages and files
 *     POST trash/<id> {way?, below?}            brings one back
 *     DELETE trash/<id>                         erases one for good, for admins
 *
 * An entry is `{record, kind, title, who: {id, name}, at, what}`, with `deleted` when the record is not on the
 * Site any more. `record` is the Page or media file, and null for an entry about several (`kind` `several`).
 * What a content format step, an import or a `redact` did to the log is nobody's change, so it is left out.
 *
 * @phpstan-type Entry array{record: ?string, kind: string, title: string, who: array{id: ?string, name: string}, at: string, what: string, deleted?: true}
 */
final readonly class HistoryApi
{
    private const int LIMIT = 20;
    private const int MOST = 100;
    private const int VERSIONS = 30;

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

    private Site $schema;
    private History $history;
    private Publish $publish;
    private Trash $trash;
    private EditingChangeSets $sets;
    private ChangeLog $log;
    private Pages $pages;
    private Library $library;
    private ChangeWords $words;
    private People $people;

    public function __construct(private SiteFiles $site)
    {
        $files = new AtomicFiles("$site->content/.changes/tmp");
        $this->schema = $site->schema();
        $this->log = new ChangeLog("$site->content/.changes/log", $files);
        $this->pages = new Pages($site->content, $files);
        $this->library = Library::of($site)->forPanel();
        $this->words = new ChangeWords($this->schema);
        $this->people = People::of($site);
        $this->publish = Publish::of($site, $this->schema);
        $this->history = new History($site, $this->publish);
        $this->sets = new EditingChangeSets($site->content, $this->schema, $this->publish);
        $this->trash = new Trash($site, $this->publish, $this->history, $this->sets);
    }

    /** @return array{int, string, array<string, string>} */
    public function recent(Request $request): array
    {
        parse_str($request->query, $query);
        $limit = $query['limit'] ?? (string) self::LIMIT;
        if (!is_string($limit) || preg_match('/\A[1-9]\d{0,2}\z/', $limit) !== 1 || (int) $limit > self::MOST) {
            return PanelApi::json(400, ['error' => 'limit ist eine Zahl von 1 bis ' . self::MOST . '.']);
        }
        $entries = [];
        for ($seq = $this->log->head(), $oldest = $this->log->oldest(); $seq >= max(1, $oldest) && count($entries) < (int) $limit; $seq--) {
            $set = $this->log->changeSet($seq);
            array_push($entries, ...($set === null || !$set->isShownInHistory() ? [] : $this->entries($set)));
        }

        return PanelApi::json(200, ['history' => array_slice($entries, 0, (int) $limit)]);
    }

    /** @return list<string> the Pages and files that `adopt` took into the log whole with $set, as they were found: nobody's news */
    private static function takenWhole(ChangeSet $set): array
    {
        return $set->author !== 'sync' ? [] : array_column(array_filter($set->changes, static fn (FieldChange $change): bool => in_array($change->field, ['$page', '$media'], true) && $change->after !== null), 'page');
    }

    /** @return list<Entry> */
    private function entries(ChangeSet $set): array
    {
        $records = array_values(array_diff(array_unique(array_column($set->changes, 'page')), self::takenWhole($set)));
        if ($records === []) {
            return [];
        }
        $pages = array_values(array_filter($records, Ids::isPage(...)));
        $by = $this->by($set);
        if ($set->ordersPages()) {
            return [['record' => null, 'kind' => 'several', 'title' => $this->folder($pages[0] ?? '')] + $by + ['what' => 'umsortiert']];
        }
        $about = $pages === [] ? $records : $pages;
        if (count($about) > ($pages === [] ? 1 : self::RECORDS)) {
            $added = array_filter($set->changes, static fn (FieldChange $change): bool => $change->field === '$media' && $change->before === null);
            $what = $pages === [] && count($added) === count($set->changes) ? ($set->reverts() === null ? 'hochgeladen' : 'zurückgeholt') : 'geändert';

            return [['record' => null, 'kind' => 'several', 'title' => count($about) . ($pages === [] ? ' Dateien' : ' Seiten')] + $by + ['what' => $what]];
        }

        return array_map(function (string $record) use ($set, $by): array {
            $live = $this->live($record);
            $then = $live ?? $this->inSet($set, $record);
            $what = $this->said($set, $record, $then);

            return ['record' => $record, 'kind' => self::kind($record, $then), 'title' => $this->title($record, $then)] + $by + ['what' => $what] + ($live === null ? ['deleted' => true] : []);
        }, $about);
    }

    /** Who changed $record last after the entry $since, by name, or null when the log knows no one: a hand edit has no entry. */
    public function lastOn(string $record, int $since): ?string
    {
        $seq = $this->history->of($record)[0] ?? 0;
        $set = $seq > $since ? $this->history->set($seq) : null;
        $who = $set === null ? null : $this->people->who($set->approvedBy() ?? $set->author);

        return $who === null || $who['id'] === null ? null : $who['name'];
    }

    private function said(ChangeSet $set, string $record, Page|MediaFile|null $then): string
    {
        return implode(', ', array_slice($this->words->of($set, $record, $then instanceof Page ? $then : null), 0, 2)) . ($set->isProposal() ? ' (mit Assistent)' : '');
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
        $all = array_values(array_filter($this->history->of($record), static fn (int $seq): bool => $seq < $before));
        $versions = [];
        foreach (array_slice($all, 0, self::VERSIONS) as $seq) {
            $set = $this->history->set($seq);
            if ($set !== null) {
                $versions[] = ['seq' => $seq] + $this->by($set) + ['what' => $this->said($set, $record, $live)];
            }
        }
        $more = count($all) > self::VERSIONS;
        if (!$more && $before > 1 && $this->history->hasStart($record)) {
            $versions[] = ['seq' => History::START, 'who' => null, 'at' => null, 'what' => 'Stand davor'];
        }

        return PanelApi::json(200, ['versions' => $versions, 'more' => $more, 'newest' => $this->history->of($record)[0] ?? null]);
    }

    /**
     * What $record held after the entry $seq, without the files that are gone by now, and what the person hears about
     * it: `gone` names what it mentions that is deleted, and `address` and `status` say that these differ from now, since
     * they stay as they are.
     *
     * @return array{int, string, array<string, string>}
     */
    public function version(string $record, int $seq): array
    {
        if ($this->live($record) === null) {
            return self::noRecord($record);
        }
        if (Ids::isMedia($record)) {
            $file = $this->history->media($record, $seq);
            if ($file === null) {
                return self::noVersion();
            }
            $kept = $this->library->has($record, $file->file());

            return PanelApi::json(200, ['seq' => $seq, 'record' => $file->decoded(), 'kept' => $kept] + ($kept ? $this->library->urls($record, $file->file()) : []));
        }
        $then = $this->history->page($record, $seq);
        if ($then === null) {
            return self::noVersion();
        }
        [$page, $path] = $then;
        $gone = [];
        foreach (Mentions::in(Pages::json($page)) as $id) {
            if (Ids::isMedia($id) ? !$this->library->holds($id) : $this->pages->pathOf($id) === null) {
                $item = $this->trash->item($id);
                $gone[] = ['record' => $id, 'title' => $item === null ? null : Trash::title($item['page'] ?? $item['file']), 'trash' => $item !== null];
            }
        }

        return PanelApi::json(200, [
            'seq' => $seq,
            'page' => Mentions::withoutFiles(Pages::json($page), fn (string $id): bool => !$this->library->holds($id)),
            'gone' => $gone,
            'address' => $path !== $this->pages->pathOf($record),
            'status' => $page->status !== $this->pages->get($record)->status,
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
                if (Ids::isMedia($id) && !$this->library->holds($id)) {
                    $files[$id] = $this->history->deletedMedia($id);
                }
            }

            return [200, (new Renderer($this->site, library: $this->library->with($files)))->preview($then[0], $lang), PanelApi::PREVIEW_HEADERS];
        } catch (\Throwable $e) {
            return PanelApi::noPreview($e, $account, $this->site, 'Zurückholen lässt sich diese Fassung trotzdem.', PanelApi::PREVIEW_HEADERS);
        }
    }

    /** @return array{int, string, array<string, string>} */
    public function trash(): array
    {
        $items = $this->trash->items();

        return PanelApi::json(200, ['trash' => array_map(function (array $item) use ($items): array {
            $was = $item['page'] ?? $item['file'];
            $urls = $item['file'] === null || !isset($item['file']->file()['width']) ? null : $this->library->urls($item['record'], $item['file']->file());

            return ['record' => $item['record'], 'kind' => self::kind($item['record'], $was), 'title' => Trash::title($was)] + $this->by($item['set'])
                + ($item['path'] === null ? [] : ['path' => $item['path'], 'below' => count(Trash::below($items, $item['path']))])
                + ['thumbnail' => $urls['thumbnail'] ?? null];
        }, $items)]);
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

    /** @return array{who: array{id: ?string, name: string}, at: string} */
    private function by(ChangeSet $set): array
    {
        return ['who' => $this->people->who($set->approvedBy() ?? $set->author), 'at' => (string) $set->appliedAt];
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
        $title = $record === Page::SITE ? $this->schema->siteFields()?->label : $then?->field('title');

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
