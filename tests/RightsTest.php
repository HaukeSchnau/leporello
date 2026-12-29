<?php

declare(strict_types=1);

namespace Leporello\Tests;

use Leporello\Http\Right;
use Leporello\Http\Routes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2, over every route of the panel's API there is: who gets in, and who is refused. The table of routes is read
 * from the code (Routes::RIGHTS), so a new route is walked with the rest, and one whose Right is Right::Share fails
 * here until SHARED says how it keeps to what a person may read or change.
 */
final class RightsTest extends TestCase
{
    use FirstAdmin;
    use NewsRoom, Webspace {
        NewsRoom::startServer insteadof Webspace;
        Webspace::startServer as private startWebspace;
        Webspace::setUp as private setUpWebspace;
    }
    use PanelClient;
    use SecondFactorLogin;

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';

    /** What each route that leaves the check to itself is held to: a method of this class. */
    private const array SHARED = [
        'GET pages' => 'listsOnlyTheirs',
        'GET history' => 'listsOnlyTheirs',
        'GET search' => 'listsOnlyTheirs',
        'GET trash' => 'listsOnlyTheirs',
        'GET scheduled' => 'listsOnlyTheirs',
        'GET writing' => 'namesNobodyElsewhere',
        'GET media' => 'listsOnlyTheirs',
        'GET proposals' => 'listsNoProposalOfOthers',
        'GET warnings' => 'warnsOfNothing',
        'POST pages' => 'createsOnlyInAnArea',
        'PUT media' => 'uploadsForAll',
        'POST media/deletion' => 'deletesOnlyTheirs',
        'POST media/details' => 'describesOnlyTheirs',
        'GET pages/{record}/file' => 'opensWhatVisitorsSee',
    ];

    /** A Change set that nobody has. */
    private const string NO_SET = 'cs_01JFQ0000000000000000000NN';

    /** An ID of each kind that names nothing, for what an address holds besides the record. */
    private const array NOTHING = [
        '{token}' => 'tk_01JFQ0000000000000000000NN',
        '{link}' => 'pv_01JFQ0000000000000000000NN',
        '{submission}' => 'fs_01JFQ0000000000000000000NN',
        '{page}' => self::HOME,
        '{passkey}' => 'keiner',
        '{form}' => 'kontakt',
        '{seq}' => '1',
    ];

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->openNewsRoom();
    }

    public function testEveryRouteAsksForALoginAndEveryWriteForItsToken(): void
    {
        foreach (Routes::RIGHTS as $route => $right) {
            [$method, $path] = $this->addressed($route, self::KURS, $this->ids['admin'], self::NO_SET);
            $nobody = $this->request($method, "/panel/api/$path", ['Content-Type' => 'application/json'], '{}');
            self::assertSame($right !== Right::Open, str_contains($nobody['body'], 'Du bist nicht angemeldet.'), "$route: {$nobody['body']}");
            if ($right !== Right::Open && $method !== 'GET') {
                $forged = $this->request($method, "/panel/api/$path", ['Cookie' => $this->as['admin']['cookie'], 'Content-Type' => 'application/json'], '{}');
                self::assertStringContainsString('CSRF', $forged['body'], $route);
            }
        }
    }

    public function testWhoWritesNewsReachesNothingElse(): void
    {
        $set = $this->being('editor', fn (): string => $this->draftOn(self::KURS, ['title' => 'Geheimer Kurs']));
        $before = $this->everything();

        foreach (Routes::RIGHTS as $route => $right) {
            foreach ([self::KURS, self::HOME, self::HIDDEN, self::KURS_PHOTO] as $record) {
                $answer = $this->call('areas', $route, $record, $this->ids['editor'], $set);
                if ($record === self::KURS_PHOTO && str_contains($answer['body'], 'Diese Schnittstelle gibt es nicht.')) {
                    // A file has no preview of its own.
                    continue;
                }
                // One that checks for itself is held to more below.
                self::assertSame(!in_array($right, [Right::Open, Right::Own], true), $right === Right::Share || self::isRefused($answer), "$route on $record: {$answer['status']} {$answer['body']}");
            }
        }

        self::assertSame($before, $this->everything(), 'And nothing of it changed.');
    }

    public function testWhoWritesNewsReachesTheNews(): void
    {
        $set = $this->being('editor', fn (): string => $this->draftOn(self::OFEN, ['title' => 'Der neue Ofen']));

        foreach (Routes::RIGHTS as $route => $right) {
            $answer = $this->call('areas', $route, self::OFEN, $this->ids['areas'], $set);
            self::assertSame(in_array($right, [Right::Site, Right::Admin], true), self::isRefused($answer), "$route: {$answer['status']} {$answer['body']}");
        }
    }

    public function testAnEditorReachesEverythingButTheAccounts(): void
    {
        foreach (Routes::RIGHTS as $route => $right) {
            $answer = $this->call('editor', $route, self::HOME, $this->ids['admin'], self::NO_SET);
            self::assertSame(in_array($right, [Right::Admin, Right::Account], true), self::isRefused($answer), "$route: {$answer['status']} {$answer['body']}");
        }
    }

    public function testAnAdminReachesEverything(): void
    {
        foreach (array_keys(Routes::RIGHTS) as $route) {
            $answer = $this->call('admin', $route, self::HOME, $this->ids['editor'], self::NO_SET);
            self::assertFalse(self::isRefused($answer), "$route: {$answer['status']} {$answer['body']}");
        }
    }

    public function testEveryRouteThatChecksForItselfIsHeldToSomethingHere(): void
    {
        self::assertEqualsCanonicalizing(array_keys(Routes::RIGHTS, Right::Share, true), array_keys(self::SHARED));
    }

    #[DataProvider('shared')]
    public function testARouteThatChecksForItselfKeepsToWhatSomeoneMay(string $route, string $does): void
    {
        $this->{$does}(...explode(' ', $route));
    }

    /** @return iterable<string, array{string, string}> */
    public static function shared(): iterable
    {
        foreach (self::SHARED as $route => $does) {
            yield $route => [$route, $does];
        }
    }

    /** Everything about "Geheim" is on a Page of no Area and not online. All of it that is about the "Ofen" is news. */
    private function listsOnlyTheirs(string $method, string $route): void
    {
        $this->being('editor', function (): void {
            $this->draftOn(self::KURS, ['title' => 'Geheim eins']);
            $this->publishDraftOn(self::KURS);
            $this->draftOn(self::KURS, ['title' => 'Geheim zwei']);
            $this->draftOn(self::HIDDEN, ['title' => 'Geheim drei']);
            self::assertSame(200, $this->api('POST', 'pages/' . self::HIDDEN . '/change-set/schedule', ['rev' => 1, 'start' => '2035-01-01T08:00', 'end' => null])['status']);
            $this->bringAndDelete('seite', 'Geheim vier');
            $this->bringAndDelete('neuigkeit', 'Ofen kaputt');
            $this->draftOn(self::OFEN, ['title' => 'Ofen am Hafen']);
            self::assertSame(200, $this->api('POST', 'pages/' . self::OFEN . '/change-set/schedule', ['rev' => 1, 'start' => '2035-01-01T08:00', 'end' => null])['status']);
        });
        $ask = $route . ($route === 'search' ? '?q=' : '');
        // The Brotbackkurs is online under its new name by now, as visitors know it.
        $public = ['Geheim eins'];

        $theirs = $route === 'search' ? $this->being('areas', fn (): string => $this->api($method, "{$ask}Geheim")['body'] . $this->api($method, "{$ask}Ofen")['body']) : $this->being('areas', fn (): string => $this->api($method, $ask)['body']);

        self::assertStringContainsString('Ofen', $theirs);
        self::assertStringNotContainsStringIgnoringCase('Geheim', in_array($route, ['pages', 'media'], true) ? str_replace($public, '', $theirs) : $theirs);
        $all = $this->being('editor', fn (): string => $this->api($method, $route === 'search' ? "{$ask}Geheim" : $ask)['body']);
        self::assertStringContainsStringIgnoringCase('Geheim', $all, 'An editor has all of it.');
    }

    private function namesNobodyElsewhere(string $method, string $route): void
    {
        $writing = fn (): array => array_column(self::rows(self::body($this->api($method, $route))['writing']), 'record');
        $this->being('editor', fn (): string => $this->draftOn(self::KURS, ['title' => 'Geheimer Kurs']));

        self::assertSame([], $this->being('areas', $writing));
        self::assertSame([self::KURS], $this->being('admin', $writing));
        self::assertSame([], $this->being('editor', $writing), 'Everyone knows that of themselves.');
        $this->being('editor', fn (): string => $this->draftOn(self::OFEN, ['title' => 'Der neue Ofen']));
        self::assertSame([self::OFEN], $this->being('areas', $writing));
    }

    private function listsNoProposalOfOthers(string $method, string $route): void
    {
        foreach (['cs_01JFQC00000000000000000001' => self::KURS, 'cs_01JFQC00000000000000000002' => self::OFEN] as $id => $page) {
            file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'proposed', 'format' => 2, 'author' => 'mcp:tk_01JFQ0000000000000000000NN', 'note' => 'Vorschlag', 'changes' => [['page' => $page, 'field' => 'title', 'before' => $page === self::KURS ? 'Brotbackkurs' : 'Neuer Ofen', 'after' => 'Anders']]], JSON_THROW_ON_ERROR));
        }
        $ids = fn (): array => array_column(self::rows(self::body($this->api($method, $route))['proposals']), 'id');

        self::assertSame(['cs_01JFQC00000000000000000002'], $this->being('areas', $ids));
        self::assertCount(2, $this->being('editor', $ids));
        self::assertNotTheirs($this->being('areas', fn (): array => $this->api('POST', 'proposals/cs_01JFQC00000000000000000001/reject', ['reason' => ''])));
        self::assertSame(200, $this->being('areas', fn (): array => $this->api('POST', 'proposals/cs_01JFQC00000000000000000002/reject', ['reason' => '']))['status']);
    }

    private function warnsOfNothing(string $method, string $route): void
    {
        $id = 'cs_01JFQC00000000000000000003';
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'approved', 'format' => 2, 'author' => 'user:ben', 'publishAt' => '2026-01-01T08:00:00Z', 'changes' => [['page' => self::KURS, 'field' => 'gibtEsNicht', 'before' => null, 'after' => 'Anders']]], JSON_THROW_ON_ERROR));

        self::assertStringContainsString($id, $this->being('editor', fn (): string => $this->api($method, $route)['body']));
        self::assertSame([], $this->being('areas', fn (): mixed => self::body($this->api($method, $route))['warnings']));
    }

    private function createsOnlyInAnArea(string $method, string $route): void
    {
        $create = fn (string $template): array => $this->being('areas', fn (): array => $this->api($method, $route, ['template' => $template, 'path' => 'etwas-neues', 'fields' => ['title' => 'Etwas Neues']]));

        self::assertNotTheirs($create('seite'));
        self::assertNotTheirs($create('gibt-es-nicht'));
        self::assertSame(201, $create('neuigkeit')['status']);
    }

    private function uploadsForAll(string $method, string $route): void
    {
        $before = $this->everything();
        $sent = $this->upload('areas', $method, $route, (string) file_get_contents(__DIR__ . '/fixtures/media/foto.jpg'));

        self::assertSame(201, $sent['status'], $sent['body']);
        self::assertSame([], array_diff_assoc($before, $this->everything()), 'A new file changes nothing that was there.');
    }

    private function deletesOnlyTheirs(string $method, string $route): void
    {
        $delete = fn (array $body): array => $this->being('areas', fn (): array => $this->api($method, $route, $body));
        foreach ([[self::KURS_PHOTO], [self::OFEN_PHOTO, self::KURS_PHOTO]] as $files) {
            self::assertNotTheirs($delete(['files' => $files]));
            self::assertNotTheirs($delete(['files' => $files, 'agreed' => str_repeat('0', 64)]));
        }

        self::assertSame(200, $delete(['files' => [self::OFEN_PHOTO]])['status']);
    }

    private function describesOnlyTheirs(string $method, string $route): void
    {
        $describe = fn (string ...$files): array => $this->being('areas', fn (): array => $this->api($method, $route, ['changes' => array_map(static fn (string $file): array => ['file' => $file, 'field' => 'caption', 'before' => null, 'after' => 'Neu'], $files)]));

        self::assertNotTheirs($describe(self::KURS_PHOTO));
        self::assertNotTheirs($describe(self::OFEN_PHOTO, self::KURS_PHOTO));
        self::assertSame(200, $describe(self::OFEN_PHOTO)['status']);
    }

    private function opensWhatVisitorsSee(string $method): void
    {
        $open = fn (string $role, string $file, string $name): int => $this->request($method, "/panel/api/media/$file/file?name=$name", ['Cookie' => $this->as[$role]['cookie']])['status'];
        $now = $this->fileName(self::KURS_PHOTO);
        self::assertSame(200, $open('areas', self::KURS_PHOTO, $now));

        $exchanged = $this->upload('editor', 'PUT', 'media/' . self::KURS_PHOTO . '/file', (string) file_get_contents(__DIR__ . '/fixtures/media/foto-neu.jpg'));
        self::assertSame(201, $exchanged['status'], $exchanged['body']);
        $this->being('editor', fn (): string => $this->publishDraftOn(self::KURS_PHOTO));

        self::assertSame([200, 403], [$open('editor', self::KURS_PHOTO, $now), $open('areas', self::KURS_PHOTO, $now)], 'An old version is for who may bring it back.');
        self::assertSame(200, $open('areas', self::KURS_PHOTO, $this->fileName(self::KURS_PHOTO)));
    }

    private function fileName(string $file): string
    {
        return self::text(self::decode($this->read("media/$file/media.json")), 'file', 'name');
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function upload(string $role, string $method, string $route, string $bytes): array
    {
        return $this->request($method, "/panel/api/$route", ['Cookie' => $this->as[$role]['cookie'], 'X-Leporello-Csrf' => $this->as[$role]['csrf'], 'X-Leporello-File-Name' => 'Backstube.jpg', 'Content-Type' => 'application/octet-stream'], $bytes);
    }

    private function bringAndDelete(string $template, string $title): void
    {
        $id = self::text(self::body($this->api('POST', 'pages', ['template' => $template, 'path' => strtolower(str_replace(' ', '-', $title)), 'fields' => ['title' => $title]])), 'id');
        $this->publishDraftOn($id);
        $page = self::body($this->api('GET', "pages/$id"))['page'];
        $gone = $this->api('PUT', "pages/$id/change-set", ['changeSet' => null, 'rev' => 0, 'changes' => [['field' => '$page', 'before' => $page, 'after' => null], ['field' => '$path', 'before' => strtolower(str_replace(' ', '-', $title)), 'after' => null]]]);
        self::assertSame(200, $gone['status'], $gone['body']);
        $this->publishDraftOn($id);
    }

    /**
     * @param 'admin'|'editor'|'areas' $role
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function call(string $role, string $route, string $record, string $account, string $set): array
    {
        [$method, $path] = $this->addressed($route, $record, $account, $set);
        $answer = $this->being($role, fn (): array => $this->request($method, "/panel/api/$path", ['Cookie' => $this->anna['cookie'], 'X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/json'], '{}'));
        self::assertLessThan(500, $answer['status'], "$route: {$answer['body']}" . $this->serverLog());
        if ($route === 'POST logout') {
            $email = ['admin' => self::EMAIL, 'editor' => self::BEN, 'areas' => self::RITA][$role];
            $this->as[$role] = self::sessionOf($this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $role === 'admin' ? self::PASSWORD : self::THEIR_PASSWORD])), $email));
        }

        return $answer;
    }

    /** @return array{string, string} the method and the path of $route with its IDs */
    private function addressed(string $route, string $record, string $account, string $set): array
    {
        $route = str_replace('snapshot-tokens/{token}', 'snapshot-tokens/sn_01JFQ0000000000000000000NN', $route);
        [$method, $path] = explode(' ', strtr($route, ['{account}' => $account, '{set}' => $set, '{record}' => $record] + self::NOTHING));

        return [$method, str_starts_with($record, 'md_') ? (string) preg_replace('~\Apages/md_~', 'media/md_', $path) : $path];
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $answer */
    private static function isRefused(array $answer): bool
    {
        $body = $answer['status'] === 403 ? self::decode($answer['body']) : [];

        return ($body['code'] ?? null) === 'notYours' || in_array($body['error'] ?? null, ['Das dürfen nur Admins.', 'Du verwaltest nur deine eigenen Tokens.'], true);
    }

    /** @return array<string, string> what the Site holds, a hash of each file by path */
    private function everything(): array
    {
        $files = [];
        foreach (['content', 'media'] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->site/$folder", \FilesystemIterator::SKIP_DOTS)) as $file) {
                self::assertInstanceOf(\SplFileInfo::class, $file);
                $files[$file->getPathname()] = (string) hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
