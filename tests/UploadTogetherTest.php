<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: several files sent as one upload. `PUT media` with `X-Leporello-More` stores each at once, and `POST media/publish`
 * puts them online in one Change set. The person's drafts may use them before that, and nobody else sees them.
 */
final class UploadTogetherTest extends TestCase
{
    use EditingTab;
    use Editors;
    use FirstAdmin;
    use PanelClient;
    use SecondFactorLogin;
    use TestImages;
    use TestPdfs;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HERO_IMAGE = 'inhalt/se_01JFQA0HER0000000000000000/bild';
    private const string BEN = 'ben@backstube-moewe.test';
    private const string BENS_PASSWORD = 'Roggen und Dinkel 42';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testTheFilesOfOneUploadGoOnlineInOneChangeSetWithoutTheRefusedOne(): void
    {
        $ben = $this->ben();

        $first = $this->send('Hafen.jpg', self::photo(1200, 800));
        $refused = $this->put('kaputt.jpg', substr(self::photo(1200, 800), 0, 9000), true);
        $second = $this->send('Laden.jpg', self::photo(800, 1200));

        self::assertSame(422, $refused['status'], $refused['body']);
        self::assertSame([], $this->entries(), 'Nothing is online yet.');
        self::assertSame([$second, $first], array_slice($this->listed(), 0, 2), 'The person has them at once.');
        self::assertSame([], array_intersect([$first, $second], $this->listed($ben)));

        $answer = $this->api('POST', 'media/publish');

        self::assertSame([200, 'live'], [$answer['status'], self::body($answer)['result']], $answer['body']);
        [$entry] = $this->entries();
        self::assertSame([[$first, '$media'], [$second, '$media']], array_map(static fn (mixed $change): array => is_array($change) ? [$change['page'], $change['field']] : [], (array) $entry['changes']));
        self::assertCount(1, $this->entries());
        self::assertSame([$second, $first], array_slice($this->listed($ben), 0, 2));
        self::assertSame('nothing', self::body($this->api('POST', 'media/publish'))['result']);
        self::assertSame([], $this->drift());
    }

    public function testThePersonsDraftUsesAFileThatWaitsAndPublishingItPutsTheFileOnlineFirst(): void
    {
        $photo = $this->send('Hafen.jpg', self::photo(1200, 800));

        $saved = $this->api('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => 0, 'changes' => [['field' => self::HERO_IMAGE, 'after' => $photo]]]);

        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertStringContainsString("/media/$photo/", $this->api('GET', 'pages/' . self::BACKSTUBE . '/preview')['body']);
        self::assertSame([], $this->entries(), 'It still waits for the rest.');

        $published = $this->api('POST', 'pages/' . self::BACKSTUBE . '/change-set/publish', ['rev' => 1]);

        self::assertSame(200, $published['status'], $published['body']);
        self::assertStringContainsString("/media/$photo/", $this->get('/backstube/')['body']);
        self::assertSame([['$media'], [self::HERO_IMAGE]], $this->changed());
    }

    public function testAFileThatLostItsBytesWhileItWaitedIsNamedUntilThePersonHasReadItAndTheOthersGoOnline(): void
    {
        $sound = $this->send('Hafen.jpg', self::photo(1200, 800));
        $broken = $this->send('Laden.jpg', self::photo(800, 1200));
        self::removeTree("$this->site/media/$broken");
        $lost = [['id' => $broken, 'title' => 'Laden']];

        $answer = $this->api('POST', 'media/publish');

        self::assertSame([200, 'live', $lost], [$answer['status'], self::body($answer)['result'] ?? null, self::body($answer)['lost'] ?? null], $answer['body']);
        self::assertSame([['$media']], $this->changed());
        self::assertContains($sound, $this->listed());
        self::assertNotContains($broken, $this->listed());

        // The answer may have got lost, so the next one names it again, and it holds up nothing.
        $next = $this->send('Markt.jpg', self::photo(900, 600));
        self::assertSame(['live', $lost], $this->published());
        self::assertContains($next, $this->listed());
        self::assertSame(['nothing', $lost], $this->published());

        // Sent again, it is a file like any other.
        $again = $this->send('Laden.jpg', self::photo(800, 1200));
        self::assertNotSame($broken, $again);
        $read = $this->api('POST', 'media/lost', ['files' => [$broken, $again]]);
        self::assertSame(200, $read['status'], $read['body']);
        self::assertSame(['live', []], $this->published());
        self::assertContains($again, $this->listed());
        self::assertSame([], $this->pendingFiles());
        self::assertSame([], $this->drift());
        self::assertSame(400, $this->api('POST', 'media/lost', ['files' => 'alle'])['status']);
    }

    /** A Publish that fails after the lost file was found, as while another one has the Site lock. */
    public function testALostFileIsStillNamedAfterAPublishThatFailed(): void
    {
        $sound = $this->send('Hafen.jpg', self::photo(1200, 800));
        $broken = $this->send('Laden.jpg', self::photo(800, 1200));
        self::removeTree("$this->site/media/$broken");
        $log = "$this->site/content/.changes/log";
        self::assertTrue(rename($log, "$log.away") && file_put_contents($log, '') === 0);

        self::assertGreaterThanOrEqual(500, $this->api('POST', 'media/publish')['status']);
        self::assertTrue(unlink($log) && rename("$log.away", $log));

        self::assertSame(['live', [['id' => $broken, 'title' => 'Laden']]], $this->published());
        self::assertContains($sound, $this->listed());
    }

    public function testADraftWithAWaitingPhotoGoesOnlineBesideAFileThatLostItsBytes(): void
    {
        $photo = $this->send('Hafen.jpg', self::photo(1200, 800));
        $broken = $this->send('Laden.jpg', self::photo(800, 1200));
        self::removeTree("$this->site/media/$broken");

        self::assertSame(200, $this->api('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => 0, 'changes' => [['field' => self::HERO_IMAGE, 'after' => $photo]]])['status']);
        $published = $this->api('POST', 'pages/' . self::BACKSTUBE . '/change-set/publish', ['rev' => 1]);

        self::assertSame(200, $published['status'], $published['body']);
        self::assertStringContainsString("/media/$photo/", $this->get('/backstube/')['body']);
        self::assertSame(['nothing', [['id' => $broken, 'title' => 'Laden']]], $this->published());
    }

    /** A tab that closed or broke a file off asks for the rest to go online, while the server may still be at that file. */
    public function testAFileStillUnderWayAsTheOthersGoOnlineFollowsByItself(): void
    {
        $first = $this->send('Hafen.jpg', self::photo(1200, 800));
        $this->restartServer(['LEPORELLO_TEST_PAUSE_AT' => 'received:2', 'PHP_CLI_SERVER_WORKERS' => '4']);
        $socket = stream_socket_client("tcp://$this->address");
        self::assertIsResource($socket);
        fwrite($socket, $this->raw(self::key(1), self::photo(800, 1200), true));
        for ($until = microtime(true) + 5; !is_file("$this->site/storage/state/uploads/" . self::key(1)) && microtime(true) < $until; clearstatcache()) {
            usleep(10_000);
        }

        self::assertSame(['live', []], $this->published());
        self::assertCount(1, $this->entries());
        self::assertStringContainsString(' 201 ', (string) stream_get_contents($socket));

        self::assertSame([], $this->pendingFiles(), 'Nobody comes for it any more.');
        self::assertCount(2, $this->entries());
        self::assertContains($first, $this->listed());

        // Sent once more under the same key while others follow, it waits for them.
        self::assertTrue(self::body($this->put('Markt.jpg', self::photo(900, 600), true, self::key(1)))['waits'] ?? false);
    }

    /** @return array{mixed, mixed} what putting the files online that wait answers, and the files it names as lost */
    private function published(): array
    {
        $answer = $this->api('POST', 'media/publish');
        self::assertSame(200, $answer['status'], $answer['body']);

        return [self::body($answer)['result'] ?? null, self::body($answer)['lost'] ?? null];
    }

    public function testAPhotoThatWaitsGoesOnlineWhenItIsSentAgainOnItsOwn(): void
    {
        $photo = $this->send('Hafen.jpg', self::photo(1200, 800));

        $again = $this->put('Hafen.jpg', self::photo(1200, 800));

        self::assertSame([200, true], [$again['status'], self::body($again)['known'] ?? null], $again['body']);
        self::assertContains($photo, $this->listed($this->ben()));
        self::assertSame([['$media']], $this->changed());
    }

    public function testADescriptionWrittenWhileThePhotoWaitsIsSaved(): void
    {
        $photo = $this->send('Hafen.jpg', self::photo(1200, 800));

        $saved = $this->api('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => 0, 'changes' => [['field' => self::HERO_IMAGE, 'after' => $photo], ['page' => $photo, 'field' => 'alt', 'before' => null, 'after' => 'Der Hafen']]]);

        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame([['$media']], $this->changed());
    }

    public function testADraftThatUsesAFileThatWaitsCanBeScheduledAndShared(): void
    {
        foreach (['preview-links' => [201, null], 'change-set/schedule' => [200, ['rev' => 2, 'start' => '2099-01-01T00:00', 'end' => null]]] as $route => [$status, $body]) {
            $photo = $this->send("$status.jpg", self::photo(1000 + $status, 800));
            $rev = $status === 201 ? 0 : 1;
            self::assertSame(200, $this->api('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => $rev, 'changes' => [['field' => self::HERO_IMAGE, 'after' => $photo]]])['status']);

            $answer = $this->api('POST', 'pages/' . self::BACKSTUBE . "/$route", $body);

            self::assertSame($status, $answer['status'], $answer['body']);
            self::assertSame('nothing', self::body($this->api('POST', 'media/publish'))['result'], 'It is online already.');
        }
    }

    public function testAFileThatWaitsGoesOnlineOnceSomeoneOpensIt(): void
    {
        $photo = $this->send('Hafen.jpg', self::photo(1200, 800));

        $opened = $this->api('GET', "media/$photo");

        self::assertSame(200, $opened['status'], $opened['body']);
        self::assertNull(self::body($opened)['changeSet'], 'The upload is no draft of the file.');
        self::assertCount(1, $this->entries());
    }

    public function testAPhotoSentTwiceInOneUploadIsInTheLibraryOnce(): void
    {
        $photo = $this->send('Hafen.jpg', self::photo(1200, 800));

        $again = $this->put('Kopie.jpg', self::photo(1200, 800), true);

        self::assertSame([200, true], [$again['status'], self::body($again)['known']]);
        $this->api('POST', 'media/publish');
        self::assertSame([$photo], array_column((array) $this->entries()[0]['changes'], 'page'));
    }

    public function testTakingAnUploadBackTakesAllItsFilesAndRefusesWhileAPageShowsOne(): void
    {
        [$first, $second] = [$this->send('Hafen.jpg', self::photo(1200, 800)), $this->send('Laden.jpg', self::photo(800, 1200))];
        $set = self::stringAt(self::body($this->api('POST', 'media/publish')), 'id');
        $save = fn (int $rev, mixed $photo): array => $this->api('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => $rev, 'changes' => $photo === null ? [] : [['field' => self::HERO_IMAGE, 'after' => $photo], ['page' => $photo, 'field' => 'alt', 'before' => null, 'after' => 'Laden']]]);
        self::assertSame(200, $save(0, $second)['status']);
        self::assertSame(200, $this->api('POST', 'pages/' . self::BACKSTUBE . '/change-set/publish', ['rev' => 1])['status']);

        $refused = $this->api('POST', "media/$first/revert", ['id' => $set]);

        self::assertGreaterThanOrEqual(400, $refused['status'], $refused['body']);
        self::assertSame([$second, $first], array_slice($this->listed(), 0, 2), 'Neither goes while one is in use.');
        $published = self::stringAt($this->entries()[1], 'id');
        self::assertSame(200, $this->api('POST', 'pages/' . self::BACKSTUBE . '/revert', ['id' => $published])['status']);
        self::assertSame(200, $this->api('POST', "media/$first/revert", ['id' => $set])['status']);
        self::assertSame([], array_intersect([$first, $second], $this->listed()));
    }

    public function testAnImportADayLaterLeavesFilesThatStillWait(): void
    {
        $photo = $this->send('Hafen.jpg', self::photo(1200, 800));
        touch("$this->site/media/$photo", time() - 2 * 86400);

        self::assertSame(0, $this->leporello(['media:import', __DIR__ . '/fixtures/media/bewegt.gif'])[0]);

        self::assertSame('live', self::body($this->api('POST', 'media/publish'))['result']);
        self::assertContains($photo, $this->listed($this->ben()));
    }

    /** A photo's pixels lie outside PHP's memory limit, so the host never holds those of two at once. */
    public function testASecondFileIsOnlyResizedOnceTheFirstIsDone(): void
    {
        $this->restartServer(['LEPORELLO_TEST_PAUSE_AT' => 'pdfRead:2', 'PHP_CLI_SERVER_WORKERS' => '3']);
        $this->anna = $this->logIn();
        $pdf = self::textPdf(['Preise']);
        $socket = stream_socket_client("tcp://$this->address");
        self::assertIsResource($socket);
        $port = substr($this->address, strrpos($this->address, ':') + 1);
        fwrite($socket, "PUT /panel/api/media HTTP/1.0\r\nHost: " . self::HOST . ":$port\r\nCookie: {$this->anna['cookie']}\r\nX-Leporello-Csrf: {$this->anna['csrf']}\r\n"
            . "Content-Type: application/octet-stream\r\nX-Leporello-File-Name: preise.pdf\r\nContent-Length: " . strlen($pdf) . "\r\n\r\n$pdf");
        for ($until = microtime(true) + 10; $this->entries() === [] && microtime(true) < $until;) {
            usleep(20_000);
        }

        $this->send('Hafen.jpg', self::photo(300, 200));

        stream_set_blocking($socket, false);
        self::assertStringContainsString('"text":true', (string) stream_get_contents($socket), 'The first has its answer by then.');
    }

    public function testThePanelLearnsWhichUploadsTheServerStored(): void
    {
        [$stored, $again, $refused, $never] = [self::key(1), self::key(2), self::key(3), self::key(4)];
        self::assertSame(201, $this->put('Hafen.jpg', self::photo(1200, 800), true, $stored)['status']);
        self::assertSame(200, $this->put('Kopie.jpg', self::photo(1200, 800), true, $again)['status']);
        self::assertSame(422, $this->put('kaputt.jpg', substr(self::photo(1200, 800), 0, 9000), true, $refused)['status']);

        self::assertSame([$stored, $again], $this->stored([$stored, $again, $refused, $never]));

        // Sent again after its answer got lost, it gets that one, whatever came of the bytes this time.
        self::assertSame(201, $this->put('Hafen.jpg', 'kaputt', true, $stored)['status']);
        self::assertSame([$stored], $this->stored([$stored]));
        $ben = $this->ben();
        self::assertSame([], $this->stored([$stored], $ben), 'Nobody else learns of it.');
        self::assertSame(400, $this->api('POST', 'media/received', ['uploads' => ['../accounts']])['status']);
        self::assertSame(400, $this->put('Laden.jpg', self::photo(800, 1200), true, '../../x')['status']);
    }

    /** The host may end a request once its file is stored, before anything says so. */
    public function testAnUploadWhoseRequestDiedCountsAsStoredOnlyWhenTheFileIsThere(): void
    {
        $this->restartServer(['LEPORELLO_TEST_TRACE' => '1']);
        self::assertSame(201, $this->put('Probe.jpg', self::photo(600, 400), false, self::key(1))['status']);
        $trace = (string) strrchr(str_replace('crash point 1 ', "\0", $this->serverLog()), "\0");
        preg_match_all('/crash point (\d+) (\S+)/', $trace, $points);
        $names = array_combine(array_map(intval(...), $points[1]), $points[2]);
        $applied = array_search('applied', $names, true);
        $live = array_filter($names, static fn (string $name, int $number): bool => $name === 'linked' && $number < $applied, ARRAY_FILTER_USE_BOTH);
        // Its bytes are in their folder, its Change set went live, and that is applied.
        $crashes = [[array_search('stored', $names, true), false], [array_key_last($live), true], [$applied, true]];

        foreach ($crashes as $i => [$point, $isStored]) {
            self::assertIsInt($point);
            $this->restartServer(['LEPORELLO_TEST_CRASH_AT' => (string) $point]);
            $socket = stream_socket_client("tcp://$this->address");
            self::assertIsResource($socket);
            fwrite($socket, $this->raw(self::key(10 + $i), self::photo(700 + 100 * $i, 500)));
            self::assertSame('', (string) stream_get_contents($socket), 'It died before it could answer.');
            $this->restartServer([]);

            self::assertSame($isStored ? [self::key(10 + $i)] : [], $this->stored([self::key(10 + $i)]), $names[$point]);
        }
    }

    public function testWhoAsksWhileTheServerIsStillAtAFileWaitsForTheEnd(): void
    {
        $this->restartServer(['LEPORELLO_TEST_PAUSE_AT' => 'stored:2', 'PHP_CLI_SERVER_WORKERS' => '4']);
        $sockets = [];
        // The second waits for its turn while the first is resized.
        foreach ([self::key(1), self::key(2)] as $i => $key) {
            $socket = stream_socket_client("tcp://$this->address");
            self::assertIsResource($socket);
            fwrite($socket, $this->raw($key, self::photo(300 + 100 * $i, 200)));
            $sockets[] = $socket;
            for ($until = microtime(true) + 5; !is_file("$this->site/storage/state/uploads/$key") && microtime(true) < $until; clearstatcache()) {
                usleep(10_000);
            }
        }

        self::assertSame([self::key(1), self::key(2)], $this->stored([self::key(1), self::key(2)]));
    }

    private static function key(int $number): string
    {
        return sprintf('01JFQZ%020d', $number);
    }

    /**
     * @param list<string> $keys
     * @param ?array{cookie: string, csrf: string} $as
     * @return mixed which of them the server says it stored, to Anna or to $as
     */
    private function stored(array $keys, ?array $as = null): mixed
    {
        $session = $as ?? $this->anna;
        $answer = $this->request('POST', '/panel/api/media/received', ['Cookie' => $session['cookie'], 'X-Leporello-Csrf' => $session['csrf'], 'Content-Type' => 'application/json'], (string) json_encode(['uploads' => $keys]));
        self::assertSame(200, $answer['status'], $answer['body']);

        return self::body($answer)['stored'];
    }

    /** An upload as it goes over the wire, for a test that doesn't wait for its answer. */
    private function raw(string $key, string $bytes, bool $more = false): string
    {
        $port = substr($this->address, strrpos($this->address, ':') + 1);

        return "PUT /panel/api/media HTTP/1.0\r\nHost: " . self::HOST . ":$port\r\nCookie: {$this->anna['cookie']}\r\nX-Leporello-Csrf: {$this->anna['csrf']}\r\n"
            . "Content-Type: application/octet-stream\r\nX-Leporello-File-Name: foto.jpg\r\nX-Leporello-Upload: $key\r\n" . ($more ? "X-Leporello-More: 1\r\n" : '') . "Content-Length: " . strlen($bytes) . "\r\n\r\n$bytes";
    }

    /** Sends a file that others follow. The answer is its ID. */
    private function send(string $name, string $bytes): string
    {
        $answer = $this->put($name, $bytes, true);
        self::assertSame(201, $answer['status'], $answer['body']);
        self::assertTrue(self::body($answer)['waits'] ?? null, $answer['body']);

        return self::stringAt((array) self::body($answer)['media'], 'id');
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function put(string $name, string $bytes, bool $more = false, string $key = ''): array
    {
        return $this->request('PUT', '/panel/api/media', ($more ? ['X-Leporello-More' => '1'] : []) + ($key === '' ? [] : ['X-Leporello-Upload' => $key]) + ['Cookie' => $this->anna['cookie'], 'X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/octet-stream', 'X-Leporello-File-Name' => rawurlencode($name)], $bytes);
    }

    /**
     * @param ?array{cookie: string, csrf: string} $as
     * @return list<string> the IDs of the files the library lists to Anna, or to $as
     */
    private function listed(?array $as = null): array
    {
        $answer = $this->request('GET', '/panel/api/media', ['Cookie' => ($as ?? $this->anna)['cookie']]);
        self::assertSame(200, $answer['status'], $answer['body']);

        return array_values(array_filter(array_column((array) self::body($answer)['media'], 'id'), is_string(...)));
    }

    /** @return list<array<mixed>> the Change log, oldest first */
    private function entries(): array
    {
        return array_map(static fn (string $file): array => self::decode((string) file_get_contents($file)), glob("$this->site/content/.changes/log/*/*.json") ?: []);
    }

    /** @return list<list<mixed>> the Fields each log entry changes */
    private function changed(): array
    {
        return array_map(static fn (array $entry): array => array_column((array) $entry['changes'], 'field'), $this->entries());
    }

    /** @return array<mixed> */
    private function drift(): array
    {
        return (array) self::decode($this->leporello(['check'])[1])['drift'];
    }

    /** @return array{cookie: string, csrf: string} a colleague's session */
    private function ben(): array
    {
        $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::BEN, 'password' => self::BENS_PASSWORD]));

        return ['cookie' => self::cookieOf($login), 'csrf' => self::stringAt(self::body($login), 'csrf')];
    }
}
