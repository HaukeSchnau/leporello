<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2, over every way a file can stand (STANDS) and every door it can be reached through (DOORS): what someone gets
 * who writes only the news. What a file is to her and what a door asks for are data, so a new way or a new door is one
 * line and is walked with the rest. Every file has an earlier version and an earlier title, and a photo has the same
 * bytes wherever it stands, so an answer that tells something of one she may not have shows by its words.
 */
final class FileRightsTest extends TestCase
{
    use FirstAdmin;
    use McpCalls;
    use NewsRoom, Webspace {
        NewsRoom::startServer insteadof Webspace;
        Webspace::startServer as private startWebspace;
        Webspace::setUp as private setUpWebspace;
    }
    use PanelClient;
    use SecondFactorLogin;

    /** What the file is to her, the more the higher. */
    private const int NOTHING = 0;
    private const int HERS_TO_USE = 1;
    private const int HERS = 2;

    /** Each way a file can stand, with the method that brings it there, what it is to her then, and where it is. */
    private const array STANDS = [
        'on an entry' => ['onAnEntry', self::HERS, 'library'],
        'only in a colleague\'s draft of an entry' => ['inADraftOfAnEntry', self::HERS, 'library'],
        'on another Page online' => ['onAnotherPage', self::HERS_TO_USE, 'library'],
        'on an entry and on another Page online' => ['onBoth', self::HERS_TO_USE, 'library'],
        'on an entry and on a hidden Page' => ['onAnEntryAndAHiddenPage', self::HERS_TO_USE, 'library'],
        'only on a hidden Page' => ['onAHiddenPage', self::HERS_TO_USE, 'library'],
        'once on an entry, now only on a hidden Page' => ['movedToAHiddenPage', self::HERS_TO_USE, 'library'],
        'only in a hidden Section' => ['inAHiddenSection', self::HERS_TO_USE, 'library'],
        'only in a colleague\'s draft' => ['inADraft', self::HERS_TO_USE, 'library'],
        'only in what a colleague planned' => ['planned', self::HERS_TO_USE, 'library'],
        'only in a draft the colleague discarded' => ['inADiscardedDraft', self::HERS, 'library'],
        'on no Page, last on a hidden one' => ['takenOffAHiddenPage', self::HERS, 'library'],
        'on no Page yet, sent by her' => ['sentByHer', self::HERS, 'library'],
        'on no Page yet, sent by a colleague' => ['sentByAColleague', self::HERS, 'library'],
        'arriving, sent by her' => ['arrivingFromHer', self::HERS, 'arriving'],
        'arriving, sent by a colleague' => ['arrivingFromAColleague', self::NOTHING, 'arriving'],
        'arriving, and in the colleague\'s draft of an entry' => ['arrivingForAnEntry', self::NOTHING, 'arriving'],
        'deleted by her' => ['deletedByHer', self::HERS, 'trash'],
        'deleted by her together with an entry that is erased' => ['deletedByHerWithAnErasedEntry', self::HERS, 'trash'],
        'deleted by a colleague together with an entry' => ['deletedWithAnEntry', self::HERS, 'trash'],
        'deleted by a colleague with the same press as an entry it was not on' => ['deletedBesideAnEntry', self::NOTHING, 'trash'],
        'deleted by a colleague, last on an entry' => ['deletedFromAnEntry', self::NOTHING, 'trash'],
        'deleted by a colleague, never on a Page' => ['deletedUnused', self::NOTHING, 'trash'],
        'deleted by a colleague together with a hidden Page' => ['deletedWithAHiddenPage', self::NOTHING, 'trash'],
        'deleted by a colleague together with a hidden Page that is erased' => ['deletedWithAnErasedPage', self::NOTHING, 'trash'],
        'deleted by a colleague, last on a hidden Page' => ['deletedAfterAHiddenPage', self::NOTHING, 'trash'],
    ];

    /** Each door, with the method that tries it, what the file has to be to her, and where it has to be for the door to open. */
    private const array DOORS = [
        'the library lists it' => ['lists', self::HERS_TO_USE, ['library', 'arriving']],
        'its Assistant reads of it' => ['listsForTheAssistant', self::HERS_TO_USE, ['library']],
        'something names it or tells its text' => ['tells', self::HERS_TO_USE, ['library', 'arriving', 'trash']],
        'its own screen' => ['opens', self::HERS, ['library', 'arriving']],
        'its bytes' => ['givesItsBytes', self::HERS_TO_USE, ['library', 'arriving', 'trash']],
        'its bytes, once a photo called like its ID is on its way' => ['givesItsBytesToANamesake', self::HERS_TO_USE, ['library', 'arriving', 'trash']],
        'the bytes of its old version' => ['givesItsOldBytes', self::HERS, ['library', 'trash']],
        'its history' => ['tellsItsHistory', self::HERS, ['library']],
        'its past in any history' => ['tellsItsPast', self::HERS, ['library', 'trash']],
        'the trash' => ['isInTheTrash', self::HERS, ['trash']],
        'what a colleague has open on it' => ['tellsAColleaguesDraft', self::HERS, ['library']],
        'the question before undoing' => ['asksBeforeUndoing', self::HERS, ['library', 'trash']],
        'undoing' => ['undoes', self::HERS, ['library']],
        'naming it as a photo' => ['putsItOnAnEntry', self::HERS_TO_USE, ['library', 'arriving']],
        'naming it in a link' => ['linksItFromAnEntry', self::HERS_TO_USE, ['library', 'arriving']],
        'naming it on a new entry' => ['startsAnEntryWithIt', self::HERS_TO_USE, ['library', 'arriving']],
        'naming it by the Assistant' => ['proposesIt', self::HERS_TO_USE, ['library']],
        'describing it' => ['describes', self::HERS, ['library', 'arriving']],
        'describing it in a draft' => ['describesInADraft', self::HERS, ['library', 'arriving']],
        'exchanging it' => ['exchanges', self::HERS, ['library', 'arriving']],
        'deleting it' => ['deletes', self::HERS, ['library', 'arriving']],
        'bringing it back' => ['bringsBack', self::HERS, ['trash']],
        'sending the same bytes' => ['knowsTheSameBytes', self::HERS_TO_USE, ['library', 'arriving']],
    ];

    /** The folders a door can change. */
    private const array HELD = ['content', 'media', 'storage', 'cache'];

    /** What the file said once, says now, and says in a colleague's draft. */
    private const string PAST = 'Abmahnung Meyer';
    private const string NOW = 'Kündigung Meyer';
    private const string DRAFT = 'Abfindung Meyer';

    /** A Page of no Area that is not online. */
    private const string SECRET = 'pg_01JFQ9GEHE1M20000000000000';
    /** A second piece of news, which may go. */
    private const string ENTRY = 'pg_01JFQ9ZWE1TE00000000000000';

    private string $file;
    private string $bytes = '';
    private string $oldBytes = '';

    /** The Change set that gave the file its title of now. */
    private ?string $described = null;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->writePage('geheim', self::SECRET, 'termin', 'draft', ['title' => 'Personal', 'bild' => self::KURS_PHOTO, 'start' => '2027-05-01T10:00']);
        $this->writePage('zweite', self::ENTRY, 'neuigkeit', 'listed', ['title' => 'Die zweite', 'datum' => '2027-01-21']);
        $this->openNewsRoom();
        $this->token = $this->createToken(publish: true, as: ['account' => $this->ids['areas'], 'email' => self::RITA, 'password' => self::THEIR_PASSWORD] + $this->as['areas'])[0];
    }

    #[DataProvider('stands')]
    public function testEveryDoorOpensForWhatIsHersAlone(string $brings, int $is, string $lies): void
    {
        $this->{$brings}();
        $this->keep();
        $wrong = [];
        foreach (self::DOORS as $door => [$tries, $asks, $places]) {
            $isOpen = $this->being('areas', fn (): bool => $this->{$tries}());
            if ($isOpen !== ($is >= $asks && in_array($lies, $places, true))) {
                $wrong[] = $door . ($isOpen ? ' is open' : ' is closed');
            }
            $this->putBack();
        }

        self::assertSame([], $wrong);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function stands(): iterable
    {
        yield from self::STANDS;
    }

    // How a file can stand.

    private function onAnEntry(): void
    {
        $this->made('editor');
        $this->publishes('editor', self::OFEN, ['foto' => $this->file]);
    }

    private function inADraftOfAnEntry(): void
    {
        $this->made('editor');
        $this->being('editor', fn (): string => $this->draftOn(self::OFEN, ['foto' => $this->file]));
    }

    private function onAnotherPage(): void
    {
        $this->made('editor');
        $this->publishes('editor', self::KURS, ['bild' => $this->file]);
    }

    private function onBoth(): void
    {
        $this->onAnotherPage();
        $this->publishes('editor', self::OFEN, ['foto' => $this->file]);
    }

    private function onAnEntryAndAHiddenPage(): void
    {
        $this->onAnEntry();
        $this->publishes('editor', self::SECRET, ['bild' => $this->file]);
    }

    private function onAHiddenPage(): void
    {
        $this->made('editor');
        $this->publishes('editor', self::SECRET, ['bild' => $this->file]);
    }

    private function movedToAHiddenPage(): void
    {
        $this->onAnEntry();
        $this->publishes('editor', self::OFEN, ['foto' => self::OFEN_PHOTO]);
        $this->publishes('editor', self::SECRET, ['bild' => $this->file]);
    }

    private function inAHiddenSection(): void
    {
        $this->made('editor');
        $path = "$this->site/content/backstube/page.json";
        $page = self::decode((string) file_get_contents($path));
        self::assertIsArray($page['fields']);
        self::assertIsArray($page['fields']['inhalt']);
        $page['fields']['inhalt'][] = ['id' => 'se_01JFQA0H1DDEN0000000000000', 'type' => 'hero', 'variant' => 'geteilt', 'tone' => 'hell', 'hidden' => true, 'fields' => ['titel' => 'Bald', 'bild' => $this->file]];
        file_put_contents($path, json_encode($page, JSON_THROW_ON_ERROR));
    }

    private function inADraft(): void
    {
        $this->made('editor');
        $this->being('editor', fn (): string => $this->draftOn(self::KURS, ['bild' => $this->file]));
    }

    private function inADiscardedDraft(): void
    {
        $this->inADraft();
        $dropped = $this->being('editor', fn (): array => $this->api('POST', 'pages/' . self::KURS . '/change-set/discard', ['rev' => 1]));
        self::assertSame(200, $dropped['status'], $dropped['body']);
    }

    private function planned(): void
    {
        $this->inADraft();
        $planned = $this->being('editor', fn (): array => $this->api('POST', 'pages/' . self::KURS . '/change-set/schedule', ['rev' => 1, 'start' => '2035-01-01T08:00', 'end' => null]));
        self::assertSame(200, $planned['status'], $planned['body']);
    }

    private function takenOffAHiddenPage(): void
    {
        $this->onAHiddenPage();
        $this->publishes('editor', self::SECRET, ['bild' => self::KURS_PHOTO]);
    }

    private function sentByHer(): void
    {
        $this->made('areas');
    }

    private function sentByAColleague(): void
    {
        $this->made('editor');
    }

    private function deletedWithAnErasedPage(): void
    {
        $this->deletedWithAHiddenPage();
        $this->erases(self::SECRET, '$page');
    }

    private function erases(string $record, string $field): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['redact', $record, $field, 'Löschantrag']);
        self::assertSame(0, $exitCode, $stdout . $stderr);
    }

    private function arrivingFromHer(): void
    {
        $this->arriving('areas');
    }

    private function arrivingFromAColleague(): void
    {
        $this->arriving('editor');
    }

    private function deletedFromAnEntry(): void
    {
        $this->onAnEntry();
        $this->publishes('editor', self::OFEN, ['foto' => self::OFEN_PHOTO]);
        $this->deleted('editor');
    }

    private function deletedBesideAnEntry(): void
    {
        $this->made('editor');
        $this->deletedWith(self::ENTRY, 'zweite');
    }

    private function deletedUnused(): void
    {
        $this->made('editor');
        $this->deleted('editor');
    }

    private function deletedByHer(): void
    {
        $this->made('areas');
        $this->deleted('areas');
    }

    private function deletedByHerWithAnErasedEntry(): void
    {
        $this->made('areas');
        $this->publishes('areas', self::ENTRY, ['foto' => $this->file]);
        $this->deletedWith(self::ENTRY, 'zweite', 'areas');
        $this->erases(self::ENTRY, '$page');
    }

    private function deletedWithAnEntry(): void
    {
        $this->made('editor');
        $this->publishes('editor', self::ENTRY, ['foto' => $this->file]);
        $this->deletedWith(self::ENTRY, 'zweite');
    }

    private function arrivingForAnEntry(): void
    {
        $this->arriving('editor');
        $this->being('editor', fn (): string => $this->draftOn(self::OFEN, ['foto' => $this->file]));
    }

    private function deletedWithAHiddenPage(): void
    {
        $this->onAHiddenPage();
        $this->deletedWith(self::SECRET, 'geheim');
    }

    /** @param 'admin'|'editor'|'areas' $role */
    private function deletedWith(string $record, string $path, string $role = 'editor'): void
    {
        $this->being($role, function () use ($record, $path): void {
            $page = self::body($this->api('GET', "pages/$record"))['page'];
            $gone = $this->api('PUT', "pages/$record/change-set", ['rev' => 0, 'changes' => [
                ['field' => '$page', 'before' => $page, 'after' => null],
                ['field' => '$path', 'before' => $path, 'after' => null],
                ['page' => $this->file, 'field' => '$media', 'before' => self::decode($this->read("media/$this->file/media.json")), 'after' => null],
            ]]);
            self::assertSame(200, $gone['status'], $gone['body']);
            $this->publishDraftOn($record);
        });
    }

    private function deletedAfterAHiddenPage(): void
    {
        $this->takenOffAHiddenPage();
        $this->deleted('editor');
    }

    /**
     * A photo with an earlier version and an earlier title, both online once.
     *
     * @param 'editor'|'areas' $role
     */
    private function made(string $role): void
    {
        $this->file = self::text(self::body($this->sent($role, 'foto.jpg')), 'media', 'id');
        $this->oldBytes = $this->current();
        $this->being($role, function () use ($role): void {
            self::assertSame(200, $this->api('POST', 'media/details', ['changes' => [['file' => $this->file, 'field' => 'title', 'before' => 'foto', 'after' => self::PAST]]])['status']);
            self::assertSame(201, $this->sent($role, 'foto-neu.jpg', "media/$this->file/file")['status']);
            $this->publishDraftOn($this->file);
            $described = $this->api('POST', 'media/details', ['changes' => [['file' => $this->file, 'field' => 'title', 'before' => self::PAST, 'after' => self::NOW]]]);
            self::assertSame(200, $described['status'], $described['body']);
            $this->described = self::text(self::body($described), 'id');
        });
        $this->bytes = $this->current();
        self::assertNotSame($this->oldBytes, $this->bytes);
    }

    /** @param 'editor'|'areas' $role */
    private function arriving(string $role): void
    {
        $sent = $this->sent($role, 'foto-neu.jpg', more: ['X-Leporello-More' => '1'], name: self::NOW . '.jpg');
        self::assertTrue(self::body($sent)['waits'] ?? null, $sent['body']);
        $this->file = self::text(self::body($sent), 'media', 'id');
        $this->bytes = self::text(self::body($sent), 'media', 'record', 'file', 'name');
    }

    /** @param 'editor'|'areas' $role */
    private function deleted(string $role): void
    {
        self::assertTrue($this->being($role, $this->deletes(...)));
    }

    // The doors. Each says whether it opened.

    private function lists(): bool
    {
        return in_array($this->file, array_column(self::rows(self::body($this->api('GET', 'media'))['media']), 'id'), true);
    }

    private function listsForTheAssistant(): bool
    {
        return in_array($this->file, array_column(self::rows($this->tool('get_site', new \stdClass())['images']), 'id'), true);
    }

    /** Whatever she can read of everything, but the file's own screen. */
    private function tells(): bool
    {
        $entry = 'pages/' . self::OFEN;
        $told = array_map(fn (string $route): string => $this->api('GET', $route)['body'], [
            'pages', 'media', 'history?limit=100', "history?record=$this->file", 'trash', 'scheduled', 'writing', 'proposals', 'warnings',
            'search?q=Meyer', $entry, "$entry/change-set", "$entry/history", "$entry/preview", ...$this->pastOf($entry),
        ]);
        $told[] = json_encode([$this->callTool('get_page', ['page' => self::OFEN]), $this->callTool('get_page', ['page' => 'backstube']), $this->callTool('search_content', ['query' => 'Meyer'])], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return $this->holds(self::NOW, ...$told);
    }

    private function opens(): bool
    {
        return $this->api('GET', "media/$this->file")['status'] === 200;
    }

    private function givesItsBytes(): bool
    {
        return $this->bytesOf($this->bytes);
    }

    private function givesItsBytesToANamesake(): bool
    {
        // A file is called like the photo it came as, and an ID in a text is a link to what it names.
        $this->sent('areas', 'flyer.pdf', more: ['X-Leporello-More' => '1'], name: "$this->file.pdf");

        return $this->bytesOf($this->bytes);
    }

    private function givesItsOldBytes(): bool
    {
        // One put there by hand, or on its way, has a single version.
        return $this->oldBytes !== '' && $this->bytesOf($this->oldBytes);
    }

    private function tellsItsHistory(): bool
    {
        $isOpen = $this->api('GET', "media/$this->file/history")['status'] === 200;
        self::assertSame($isOpen, $this->api('GET', "media/$this->file/history/1")['status'] === 200);

        return $isOpen;
    }

    private function tellsItsPast(): bool
    {
        $entry = 'pages/' . self::OFEN;
        $told = array_map(fn (string $route): string => $this->api('GET', $route)['body'], ['history?limit=100', 'history?once=1', "history?record=$this->file", 'history?record=' . self::OFEN, "$entry/history", ...$this->pastOf($entry)]);

        return $this->holds(self::PAST, ...$told);
    }

    private function isInTheTrash(): bool
    {
        return in_array($this->file, array_column(self::rows(self::body($this->api('GET', 'trash'))['trash']), 'record'), true);
    }

    private function tellsAColleaguesDraft(): bool
    {
        $draft = $this->being('admin', fn (): array => $this->api('PUT', "media/$this->file/change-set", ['rev' => 0, 'changes' => [['field' => 'title', 'after' => self::DRAFT]]]));
        $id = $draft['status'] === 200 ? self::text(self::body($draft), 'changeSet', 'id') : 'cs_01JFQ0000000000000000000NN';
        $told = array_map(fn (string $route): string => $this->api('GET', $route)['body'], ['pages', 'pages/' . self::OFEN, 'pages/' . self::OFEN . '/change-set', "drafts/$id", "media/$this->file", 'writing', 'media']);

        return $this->holds(self::DRAFT, ...$told);
    }

    private function asksBeforeUndoing(): bool
    {
        return $this->holds(self::PAST, ...array_map(fn (string $route): string => $this->api('GET', "$route/revert?id=$this->described")['body'], $this->described === null ? [] : ['pages/' . self::OFEN, 'media/' . self::OFEN_PHOTO, "media/$this->file"]));
    }

    private function undoes(): bool
    {
        return array_filter($this->described === null ? [] : ['pages/' . self::OFEN, "media/$this->file"], fn (string $route): bool => $this->api('POST', "$route/revert", ['id' => $this->described])['status'] === 200) !== [];
    }

    private function putsItOnAnEntry(): bool
    {
        return $this->goesOnline(self::OFEN, ['foto' => $this->file]);
    }

    private function linksItFromAnEntry(): bool
    {
        return $this->goesOnline(self::OFEN, ['merkblatt' => $this->file]);
    }

    private function startsAnEntryWithIt(): bool
    {
        return $this->api('POST', 'pages', ['template' => 'neuigkeit', 'path' => 'neues', 'fields' => ['title' => 'Neues', 'foto' => $this->file]])['status'] === 201;
    }

    private function proposesIt(): bool
    {
        $answer = $this->callTool('propose_change', ['note' => 'Foto', 'changes' => [['op' => 'set', 'page' => self::OFEN, 'field' => 'foto', 'value' => $this->file]]]);

        // It has the photo already, and is told so.
        return ($answer['isError'] ?? null) === false || str_contains($this->errorText($answer), 'every value is already as given');
    }

    private function describes(): bool
    {
        return $this->api('POST', 'media/details', ['changes' => [['file' => $this->file, 'field' => 'caption', 'before' => null, 'after' => 'Neu']]])['status'] === 200;
    }

    private function describesInADraft(): bool
    {
        // As its screen does, which puts one online that still waits for the rest.
        $this->api('GET', "media/$this->file");

        return $this->api('PUT', "media/$this->file/change-set", ['rev' => 0, 'changes' => [['field' => 'caption', 'before' => null, 'after' => 'Neu']]])['status'] === 200;
    }

    private function exchanges(): bool
    {
        return $this->sent('areas', 'foto.jpg', "media/$this->file/file")['status'] === 201;
    }

    /** Whether it goes, or the answer is what holds it there. */
    private function deletes(): bool
    {
        $plan = $this->api('POST', 'media/deletion', ['files' => [$this->file]]);
        $going = $plan['status'] === 200 ? self::rows([self::body($plan)['plan']])[0] : [];
        if (($going['files'] ?? []) === []) {
            return ($going['kept'] ?? []) !== [];
        }

        return $this->api('POST', 'media/deletion', ['files' => [$this->file], 'agreed' => $going['hash']])['status'] === 200;
    }

    private function bringsBack(): bool
    {
        return $this->api('POST', "trash/$this->file", new \stdClass())['status'] === 200;
    }

    private function knowsTheSameBytes(): bool
    {
        $sent = $this->sent('areas', 'foto-neu.jpg');
        self::assertContains($sent['status'], [200, 201], $sent['body']);
        $isThat = self::text(self::body($sent), 'media', 'id') === $this->file;
        self::assertSame($isThat, $this->holds(self::NOW, $sent['body']));

        return $isThat;
    }

    /** @return list<string> the routes to every version of $record there is, and to what each looked like */
    private function pastOf(string $record): array
    {
        $versions = array_column(self::rows(self::body($this->api('GET', "$record/history"))['versions']), 'seq');

        return array_merge([], ...array_map(static fn (mixed $seq): array => ["$record/history/" . (is_int($seq) ? $seq : 0), "$record/history/" . (is_int($seq) ? $seq : 0) . '/preview'], $versions));
    }

    /** @param array<string, mixed> $after */
    private function goesOnline(string $record, array $after): bool
    {
        $rev = self::body($this->api('GET', "pages/$record/change-set"))['changeSet'] ?? null;
        $saved = $this->api('PUT', "pages/$record/change-set", ['rev' => is_array($rev) ? $rev['rev'] : 0, 'changes' => array_map(static fn (string $field, mixed $value): array => ['field' => $field, 'after' => $value], array_keys($after), $after)]);
        if ($saved['status'] !== 200) {
            return false;
        }

        return self::body($saved)['changeSet'] === null || $this->api('POST', "pages/$record/change-set/publish", ['rev' => 1])['status'] === 200;
    }

    private function holds(string $words, string ...$answers): bool
    {
        $told = implode("\n", array_map(static fn (string $body): string => str_starts_with($body, '{') ? (string) json_encode(json_decode($body), JSON_UNESCAPED_UNICODE) : $body, $answers));

        return str_contains($told, $words);
    }

    private function bytesOf(string $name): bool
    {
        return $this->request('GET', "/panel/api/media/$this->file/file?name=$name", ['Cookie' => $this->anna['cookie']])['status'] === 200;
    }

    /** @return string the name of the file's version now */
    private function current(): string
    {
        return self::text(self::decode($this->read("media/$this->file/media.json")), 'file', 'name');
    }

    /**
     * @param array<string, string> $more headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function sent(string $role, string $file, string $route = 'media', array $more = [], ?string $name = null): array
    {
        return $this->request('PUT', "/panel/api/$route", ['Cookie' => $this->as[$role]['cookie'], 'X-Leporello-Csrf' => $this->as[$role]['csrf'], 'X-Leporello-File-Name' => rawurlencode($name ?? $file), 'Content-Type' => 'application/octet-stream'] + $more, (string) file_get_contents(__DIR__ . "/fixtures/media/$file"));
    }

    /** Keeps the Site as it is, so that each door is tried on the same one. */
    private function keep(): void
    {
        foreach (self::HELD as $folder) {
            self::copyTree("$this->site/$folder", "$this->site/kept/$folder");
        }
    }

    private function putBack(): void
    {
        foreach (self::HELD as $folder) {
            self::removeTree("$this->site/$folder");
            self::copyTree("$this->site/kept/$folder", "$this->site/$folder");
        }
    }
}
