<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\ChangeWords;
use Leporello\Changes\FieldChange;
use Leporello\Changes\MediaChanges;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Media\Upload;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\Users\People;

/**
 * The panel's API under `history`: the Change log as people read it. PanelApi has checked the session.
 *
 *     GET history?limit=20    who changed what last, across the Site, the newest first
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

    /** An entry on more records than these is one line about all of them. */
    private const int RECORDS = 3;

    private Site $schema;
    private ChangeLog $log;
    private Pages $pages;
    private Library $library;
    private ChangeWords $words;
    private People $people;

    public function __construct(SiteFiles $site)
    {
        $files = new AtomicFiles("$site->content/.changes/tmp");
        $this->schema = $site->schema();
        $this->log = new ChangeLog("$site->content/.changes/log", $files);
        $this->pages = new Pages($site->content, $files);
        $this->library = Library::of($site);
        $this->words = new ChangeWords($this->schema);
        $this->people = People::of($site);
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

    /** @return list<Entry> */
    private function entries(ChangeSet $set): array
    {
        $records = array_values(array_unique(array_column($set->changes, 'page')));
        $pages = array_values(array_filter($records, Ids::isPage(...)));
        $by = ['who' => $this->people->who($set->approvedBy() ?? $set->author), 'at' => (string) $set->appliedAt];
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
            $live = Ids::isMedia($record) ? $this->library->get($record) : ($this->pages->pathOf($record) === null ? null : $this->pages->get($record));
            $then = $live ?? $this->inSet($set, $record);
            $what = implode(', ', array_slice($this->words->of($set, $record, $then instanceof Page ? $then : null), 0, 2));
            if ($set->isProposal()) {
                $what .= ' (mit Assistent)';
            }

            return ['record' => $record, 'kind' => self::kind($record, $then), 'title' => $this->title($record, $then)] + $by + ['what' => $what] + ($live === null ? ['deleted' => true] : []);
        }, $about);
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
