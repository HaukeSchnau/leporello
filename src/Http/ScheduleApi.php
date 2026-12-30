<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\ChangeWords;
use Leporello\Changes\EditingChangeSets;
use Leporello\Changes\FieldChange;
use Leporello\Changes\History;
use Leporello\Changes\PreviewLinks;
use Leporello\Changes\Publish;
use Leporello\Changes\Scheduled;
use Leporello\Changes\WallClock;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Media\Library;
use Leporello\SiteFiles;
use Leporello\TestHooks;
use Leporello\Users\Account;
use Leporello\Users\People;

/**
 * The panel's routes for scheduled changes. Times go in and come out on the Site's wall clock, as
 * `2027-12-20T00:00`, so the panel never converts between zones.
 */
final readonly class ScheduleApi
{
    /** What the panel tells a person about a time that cannot work. */
    private const array TIMES = [
        'start' => 'Gib an, ab wann die Änderung online sein soll: Datum und Uhrzeit.',
        'startSkipped' => 'Den Beginn gibt es nicht: In dieser Nacht springen die Uhren auf die Sommerzeit vor. Nimm eine Stunde später.',
        'startPassed' => 'Der Beginn liegt schon in der Vergangenheit.',
        'end' => 'Gib für das Ende Datum und Uhrzeit an, oder lass beides leer.',
        'endSkipped' => 'Das Ende gibt es nicht: In dieser Nacht springen die Uhren auf die Sommerzeit vor. Nimm eine Stunde später.',
        'endPassed' => 'Das Ende liegt schon in der Vergangenheit.',
        'endBeforeStart' => 'Das Ende muss nach dem Beginn liegen.',
    ];

    private EditingChangeSets $sets;
    private Scheduled $scheduled;
    private Publish $publish;

    public function __construct(private SiteFiles $site)
    {
        $schema = $site->schema();
        $publish = $this->publish = Publish::of($site, $schema, AfterTheAnswer::index(...));
        $clock = new WallClock($site->config()->zone);
        $this->sets = new EditingChangeSets($site->content, $schema, $publish);
        $this->scheduled = new Scheduled($site->content, $clock, $publish, $this->sets);
    }

    /** @return array{int, string, array<string, string>} */
    public function list(Account $account): array
    {
        return PanelApi::json(200, [
            'zone' => $this->site->config()->zone->getName(),
            'scheduled' => array_map(fn (ChangeSet $set): array => $this->entry($account, $set), array_values(array_filter($this->scheduled->all(), fn (ChangeSet $set): bool => $this->site->access?->covers($set->changes) !== false))),
        ]);
    }

    /**
     * Schedules the editor's draft of $record from `{changeSet, rev, start, end}`.
     *
     * @return array{int, string, array<string, string>}
     */
    public function schedule(Request $request, Account $account, string $record): array
    {
        $input = PanelApi::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $seen = PanelApi::seen($input, true);
        if ($seen === null) {
            return PanelApi::json(400, ['error' => 'Das Einplanen braucht changeSet, rev, start und end. Lade die Seite neu.']);
        }
        $answer = $this->scheduled->approve(PanelApi::author($account), $record, $seen, $input->start ?? null, $input->end ?? null);
        PreviewLinks::of($this->site)->prune();

        return match ($answer['result']) {
            'approved' => PanelApi::json(200, $answer),
            'badTime' => self::badTime($answer['code']),
            'stale' => PanelApi::json(409, ['error' => 'Diese Änderungen wurden inzwischen woanders gespeichert.', 'code' => 'stale', 'changeSet' => null]),
            'conflicted' => PanelApi::json(409, ['error' => 'Jemand hat dieselben Felder inzwischen geändert.', 'code' => 'conflicted']),
            default => PanelApi::published($answer),
        };
    }

    /**
     * Moves a scheduled set's times from `{before: {start, end}, start, end}`, where `before` holds the
     * times the person saw; a scheduled revert takes `{before, end}`, and an `end` of null cancels it.
     *
     * @return array{int, string, array<string, string>}
     */
    public function move(Request $request, Account $account, string $id): array
    {
        $input = PanelApi::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $before = $input->before ?? null;
        [$start, $end] = $before instanceof \stdClass ? [$before->start ?? null, $before->end ?? null] : [null, null];
        if (!property_exists($input, 'end') || !$before instanceof \stdClass || !($start === null || is_string($start)) || !($end === null || is_string($end))) {
            return PanelApi::json(400, ['error' => 'Das Verschieben braucht before, start und end. Lade die Seite neu.']);
        }
        $answer = $this->scheduled->move(PanelApi::author($account), $id, ['start' => $start, 'end' => $end], $input->start ?? null, $input->end);

        return match ($answer['result']) {
            'moved', 'cancelled' => PanelApi::json(200, $answer),
            'badTime' => self::badTime($answer['code']),
            'conflicted' => PanelApi::json(409, ['error' => 'Jemand hat dieselben Felder inzwischen geändert. Entscheide zuerst im Entwurf, welche Fassung gilt.', 'code' => 'scheduleConflicted']),
            'movedAgain' => PanelApi::json(409, ['error' => 'Jemand hat die Zeiten inzwischen geändert. Oben steht, was jetzt gilt. Passt deine Änderung noch, mach sie bitte noch einmal.', 'code' => 'timesMoved']),
            'gone' => self::gone(),
        };
    }

    /**
     * Takes a scheduled set back into a draft, from `{rev?}`, the `rev` it was listed with.
     *
     * @return array{int, string, array<string, string>}
     */
    public function takeBack(Request $request, Account $account, string $id): array
    {
        $input = PanelApi::input($request);
        $answer = $this->scheduled->takeBack(PanelApi::author($account), $id, $input instanceof \stdClass && is_int($input->rev ?? null) ? $input->rev : null);

        return match ($answer['result']) {
            'draft', 'proposed' => PanelApi::json(200, $answer),
            'draftExists' => PanelApi::json(409, ['error' => 'Du hast hier schon einen Entwurf. Veröffentliche ihn oder nimm deine Änderungen zurück, dann geht es.', 'code' => 'draftExists']),
            'orderedPages' => PanelApi::json(409, ['error' => 'Eine Reihenfolge von Seiten lässt sich nicht als Entwurf bearbeiten.', 'code' => 'orderedPages']),
            'deletedFile' => PanelApi::json(409, ['error' => 'Diese Datei ist gerade gelöscht und lässt sich nicht als Entwurf bearbeiten.', 'code' => 'deletedFile']),
            'manyRecords' => PanelApi::json(409, ['error' => 'Diese Änderung betrifft mehrere Seiten und passt nicht in einen Entwurf.', 'code' => 'manyRecords']),
            'gone' => self::gone(),
        };
    }

    /**
     * What the panel shows of a scheduled set. It says whether the set is the account's own or an
     * Assistant's, and whose by name: an editor sees no colleague's address, unless they never gave a name.
     *
     * @return array<string, mixed>
     */
    private function entry(Account $account, ChangeSet $set): array
    {
        $author = $this->scheduled->authorOf($set);
        $revert = $set->isScheduledRevert();
        $offline = array_filter($set->changes, static fn (FieldChange $change): bool => $change->field === Page::STATUS && ($revert ? $change->before : $change->after) === 'draft') !== [];

        return [
            'id' => $set->id,
            'rev' => $set->rev,
            'kind' => $revert ? 'revert' : 'change',
            // `due` ran before this request, so a set it left behind is one it cannot publish.
            'status' => match (true) {
                $set->missedItsTime() => 'missed',
                $set->status === 'approved' && strtotime((string) $set->publishAt()) <= TestHooks::time() => 'overdue',
                default => $set->status,
            },
            'mine' => $author === PanelApi::author($account),
            'by' => str_starts_with($author, 'mcp:') ? 'assistant' : 'person',
            'name' => People::of($this->site)->who($author)['name'],
            'record' => $set->record(),
            'title' => $this->sets->titleOf($set),
            'note' => $set->note(),
            ...$this->scheduled->shownTimes($set),
            'changes' => count($this->sets->shown($set)),
            'what' => $this->would($set),
            'moved' => count($this->sets->moved($set)),
            // What an update of the Site removed, which keeps the whole set from going live.
            'lost' => array_column($this->publish->lost($set->changes), 'name'),
        ] + ($offline ? ['offline' => true] : [])
            // Who planned it and may not change all of it any more, so that it waits for someone who may.
            + ($this->publish->holdsBack($set) ? ['held' => People::of($this->site)->who($this->publish->answersFor($set))['name']] : []);
    }

    /** @return list<string> what $set changes online when its time comes, a line each */
    private function would(ChangeSet $set): array
    {
        $record = (string) $set->record();
        $pages = new Pages($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp"));
        $page = Ids::isPage($record) && $pages->pathOf($record) !== null ? $pages->get($record) : null;
        $words = new ChangeWords($this->site->schema(), (new Titles($this->site->schema(), $pages, Library::of($this->site), new History($this->site, $this->publish), $this->site->access))->of(...));

        return $words->would($set, $record, $page, fn (): ?Page => $page === null ? null : $this->publish->preview($page, $set->changes));
    }

    /**
     * @param key-of<self::TIMES> $code
     * @return array{int, string, array<string, string>}
     */
    public static function badTime(string $code): array
    {
        return PanelApi::json(422, ['error' => self::TIMES[$code], 'code' => $code]);
    }

    /** @return array{int, string, array<string, string>} */
    private static function gone(): array
    {
        return PanelApi::json(404, ['error' => 'Diese Änderung ist nicht mehr eingeplant. Vielleicht ist sie gerade online gegangen.', 'code' => 'gone']);
    }
}
