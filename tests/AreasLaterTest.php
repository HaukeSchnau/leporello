<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: whoever only writes news changes nothing else at any later time either. Something waits, as a plan, a link or
 * a login under way, and meanwhile a photo moves to another Page, or someone may do less than before.
 */
final class AreasLaterTest extends TestCase
{
    use FirstAdmin;
    use McpCalls;
    use NewsRoom, Webspace {
        NewsRoom::startServer insteadof Webspace;
        Webspace::startServer as private startWebspace;
        Webspace::setUp as private setUpWebspace;
        Webspace::tearDown as private tearDownWebspace;
    }
    use PanelClient;
    use SecondFactorLogin;
    use SiteConfig;
    use SmtpSink;

    /** The day a plan starts, and the day it ends, at eight on the Site's clock. */
    private const string START = '2035-01-01T08:00';
    private const string END = '2036-01-01T08:00';
    private const string STARTED = '2035-01-02T08:00:00Z';
    private const string ENDED = '2036-01-02T08:00:00Z';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->openNewsRoom();
    }

    protected function tearDown(): void
    {
        $this->stopMailbox();
        $this->tearDownWebspace();
    }

    /** @return iterable<string, array{bool}> */
    public static function moments(): iterable
    {
        yield 'before its time' => [false];
        yield 'after it was held back' => [true];
    }

    #[DataProvider('moments')]
    public function testWhatShePlannedForAPhotoWaitsForSomeoneWhoMayOnceAColleagueShowsItElsewhere(bool $late): void
    {
        $photo = $this->newPhoto('areas');
        $this->plans('areas', $photo, ['alt' => 'Von Rita geplant']);
        $this->publishes('editor', self::KURS, ['bild' => $photo]);

        [$entry] = $this->scheduled('editor');
        self::assertSame(['approved', 'rita@backstube-moewe.test'], [$entry['status'], $entry['held'] ?? null], 'It says so before the time comes.');
        self::assertSame([], $this->scheduled('areas'));
        if ($late) {
            self::assertStringContainsString('heldBack', $this->comes(self::STARTED));
            self::assertNull($this->says($photo, 'alt'));
            [$entry] = $this->scheduled('editor');
            self::assertSame(['missed', 'rita@backstube-moewe.test'], [$entry['status'], $entry['held'] ?? null]);
        }

        $start = $late ? self::END : self::START;
        $freed = $this->being('editor', fn (): array => $this->api('PUT', 'scheduled/' . self::text($entry, 'id'), ['before' => ['start' => self::START, 'end' => null], 'start' => $start, 'end' => null]));
        self::assertSame(200, $freed['status'], $freed['body']);
        self::assertArrayNotHasKey('held', $this->scheduled('editor')[0]);
        $this->comes($late ? self::ENDED : self::STARTED);
        self::assertSame('Von Rita geplant', $this->says($photo, 'alt'));
    }

    public function testAPlanThatWasHeldBackMailsWhoeverPlannedItAndSaysWhomToAsk(): void
    {
        $photo = $this->newPhoto('areas');
        $this->plans('areas', $photo, ['alt' => 'Von Rita geplant']);
        $this->publishes('editor', self::KURS, ['bild' => $photo]);
        $this->startMailbox();

        $this->restartServer(['LEPORELLO_TEST_NOW' => self::STARTED]);
        $this->get('/panel/api/session');

        [$mail] = $this->mails(1);
        self::assertSame([self::RITA], $mail['to']);
        self::assertStringContainsString('frag ben@backstube-moewe.test oder anna@backstube-moewe.test', $mail['body']);
    }

    public function testHerPlansStopWhereSomebodyElsesPageBeginsAlsoOnceHerAccountEnded(): void
    {
        $photo = $this->newPhoto('areas');
        $before = $this->read("media/$photo/media.json");
        self::assertSame(201, $this->sends('areas', 'foto.jpg', "media/$photo/file")['status']);
        $this->plans('areas', $photo);
        $this->plans('areas', self::OFEN, ['$path' => 'aktuell']);
        $this->publishes('editor', self::KURS, ['bild' => $photo]);
        $this->brings('editor', 'seite', 'ofen/preise', ['title' => 'Preise']);
        self::assertSame(200, $this->being('admin', fn (): int => $this->api('POST', "accounts/{$this->ids['areas']}/disable")['status']));

        $this->comes(self::STARTED);

        self::assertSame($before, $this->read("media/$photo/media.json"), 'The Kurs would show another photo.');
        self::assertFileExists("$this->site/content/ofen/preise/page.json", 'Its address would move along.');
    }

    public function testWhatSomeonePlannedBeforeTheyMightDoLessHappensInTheAreasAlone(): void
    {
        $this->plans('editor', self::OFEN, ['title' => 'Ofen, wie geplant']);
        $this->plans('editor', self::HIDDEN, ['title' => 'Entwurf, wie geplant'], self::END);
        $this->comes(self::STARTED);
        $this->plans('editor', self::KURS, ['title' => 'Kurs, wie geplant'], from: '2035-06-01T08:00');
        $this->become($this->ids['editor'], 'areas');
        self::assertSame([], $this->scheduled('editor'));

        $this->comes(self::ENDED);

        self::assertSame(['Ofen, wie geplant', 'Entwurf, wie geplant', 'Brotbackkurs'], [$this->titleAt('ofen'), $this->titleAt('entwurf'), $this->live('title')], 'The end of a plan is asked for as well.');
        $held = $this->scheduled('admin');
        self::assertSame([['change', 'ben@backstube-moewe.test'], ['revert', 'ben@backstube-moewe.test']], array_map(static fn (array $entry): array => [$entry['kind'], $entry['held'] ?? null], $held));
        self::assertSame(200, $this->being('admin', fn (): int => $this->api('PUT', 'scheduled/' . self::text($held[1], 'id'), ['before' => ['start' => null, 'end' => self::END], 'start' => null, 'end' => null])['status']), 'It may stay as it is.');
    }

    public function testWhatAnAssistantPlannedIsAskedForItsPerson(): void
    {
        $ben = ['account' => $this->ids['editor'], 'email' => self::BEN, 'password' => self::THEIR_PASSWORD] + $this->as['editor'];
        [$this->token, $this->tokenId] = $this->createToken(publish: true, as: $ben);
        $id = $this->tool('propose_change', ['note' => 'Neuer Titel', 'publishAt' => self::START . ':00+01:00', 'changes' => [['op' => 'set', 'page' => self::KURS, 'field' => 'title', 'value' => 'Vom Assistenten']]])['id'];
        self::assertSame('approved', $this->tool('publish_proposal', ['id' => $id])['status']);
        self::assertSame(200, $this->being('editor', fn (): int => $this->api('DELETE', "accounts/{$this->ids['editor']}/tokens/$this->tokenId")['status']));
        $this->become($this->ids['editor'], 'areas');

        $this->comes(self::STARTED);

        self::assertSame(['Brotbackkurs', 'ben@backstube-moewe.test'], [$this->live('title'), $this->scheduled('admin')[0]['held'] ?? null]);
    }

    public function testNobodyTakesAwayAPhotoThatAPlannedEndPutsBack(): void
    {
        $photo = $this->newPhoto('editor');
        $this->publishes('editor', self::OFEN, ['foto' => $photo]);
        $this->publishes('editor', self::KURS, ['bild' => $photo]);
        $this->plans('editor', self::KURS, ['bild' => self::KURS_PHOTO], self::END);
        $this->comes(self::STARTED);
        self::assertSame(self::KURS_PHOTO, $this->live('bild'));

        $this->being('areas', function () use ($photo): void {
            self::assertNotTheirs($this->api('POST', 'media/details', ['changes' => [['file' => $photo, 'field' => 'alt', 'before' => null, 'after' => 'Von Rita']]]));
            self::assertNotTheirs($this->api('POST', 'media/deletion', ['files' => [$photo]]));
        });
        $this->being('editor', function () use ($photo): void {
            $plan = self::rows([self::body($this->api('POST', 'media/deletion', ['files' => [$photo]]))['plan']])[0];
            self::assertSame([[], 'planned', 'ben@backstube-moewe.test'], [$plan['files'], self::rows($plan['kept'])[0]['why'], self::text(self::rows($plan['kept'])[0], 'who', 'name')]);
            // With the last Page that shows it.
            $whole = self::body($this->api('GET', 'pages/' . self::OFEN))['page'];
            $gone = $this->api('PUT', 'pages/' . self::OFEN . '/change-set', ['rev' => 0, 'changes' => [['field' => '$page', 'before' => $whole, 'after' => null], ['field' => '$path', 'before' => 'ofen', 'after' => null], ['page' => $photo, 'field' => '$media', 'before' => self::decode($this->read("media/$photo/media.json")), 'after' => null]]]);
            self::assertSame(200, $gone['status'], $gone['body']);
            $refused = $this->api('POST', 'pages/' . self::OFEN . '/change-set/publish', ['rev' => 1]);
            self::assertSame([422, 'stillUsed'], [$refused['status'], self::rows(self::body($refused)['problems'])[0]['code'] ?? null], $refused['body']);
        });

        $this->comes(self::ENDED);
        self::assertSame($photo, $this->live('bild'));
    }

    public function testALinkToWhatSomeoneMayNoLongerChangeEndsWithTheirRole(): void
    {
        $draft = $this->being('editor', fn (): string => $this->draftOn(self::HIDDEN, ['title' => 'Noch von Ben']));
        [$old, $news] = $this->being('editor', function (): array {
            $this->draftOn(self::OFEN, ['title' => 'Ofen im Entwurf']);

            return array_map(fn (string $page): string => (string) parse_url(self::text(self::body($this->api('POST', "pages/$page/preview-links")), 'link', 'url'), PHP_URL_PATH), [self::HIDDEN, self::OFEN]);
        });
        self::assertSame(303, $this->get($old)['status']);

        $this->become($this->ids['editor'], 'areas');
        self::assertSame(200, $this->being('admin', fn (): int => $this->api('POST', "drafts/$draft/take")['status']));

        self::assertSame([404, 303], [$this->get($old)['status'], $this->get($news)['status']]);
    }

    public function testALinkShowsNothingOfAPhotoThatItsAuthorMayNoLongerDescribe(): void
    {
        $this->publishes('editor', self::OFEN, ['foto' => self::KURS_PHOTO]);
        $link = $this->being('editor', function (): string {
            $saved = $this->api('PUT', 'pages/' . self::OFEN . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Ofen im Entwurf'], ['page' => self::KURS_PHOTO, 'field' => 'alt', 'before' => 'Anna Möwe vor der Backstube', 'after' => 'Noch von Ben']]]);
            self::assertSame(200, $saved['status'], $saved['body']);

            return (string) parse_url(self::text(self::body($this->api('POST', 'pages/' . self::OFEN . '/preview-links')), 'link', 'url'), PHP_URL_PATH);
        });
        $shows = function () use ($link): array {
            $opened = $this->get($link);
            self::assertSame(303, $opened['status']);
            $body = $this->request('GET', $opened['headers']['location'], ['Cookie' => explode(';', $opened['headers']['set-cookie'])[0]])['body'];

            return [str_contains($body, 'Ofen im Entwurf'), str_contains($body, 'Noch von Ben')];
        };
        self::assertSame([true, true], $shows());

        $this->become($this->ids['editor'], 'areas');

        self::assertSame([true, false], $shows());
    }

    public function testTheLinksSomeoneMadeEndWithTheirAccount(): void
    {
        $links = $this->being('editor', function (): array {
            $this->draftOn(self::HIDDEN, ['title' => 'Noch von Ben']);
            $this->draftOn(self::OFEN, ['title' => 'Ofen im Entwurf']);

            return array_map(fn (string $page): string => (string) parse_url(self::text(self::body($this->api('POST', "pages/$page/preview-links")), 'link', 'url'), PHP_URL_PATH), [self::HIDDEN, self::OFEN]);
        });
        self::assertSame(303, $this->get($links[1])['status']);

        self::assertSame(200, $this->being('admin', fn (): int => $this->api('POST', "accounts/{$this->ids['editor']}/disable")['status']));

        self::assertSame([404, 404], [$this->get($links[0])['status'], $this->get($links[1])['status']]);
    }

    public function testOfTwoAdminsWhoDoItToEachOtherAtOnceOneStays(): void
    {
        $this->become($this->ids['editor'], 'admin');
        $this->as['editor'] = self::sessionOf($this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::BEN, 'password' => self::THEIR_PASSWORD])), self::BEN));
        $this->restartServer(['PHP_CLI_SERVER_WORKERS' => '4', 'LEPORELLO_TEST_PAUSE_AT' => 'account:3', 'LEPORELLO_TEST_TRACE' => '1']);

        $annas = $this->starts('admin', 'PUT', "accounts/{$this->ids['editor']}/role", ['role' => 'editor']);
        $bens = $this->starts('editor', 'POST', "accounts/{$this->ids['admin']}/disable", new \stdClass());
        $answers = [$this->statusOf($annas), $this->statusOf($bens)];

        sort($answers);
        self::assertSame(200, $answers[0]);
        self::assertContains($answers[1], [401, 403, 409]);
        $left = array_filter([$this->ids['admin'], $this->ids['editor']], function (string $id): bool {
            $account = self::decode($this->read("storage/accounts/$id.json"));

            return $account['role'] === 'admin' && $account['disabledAt'] === null;
        });
        self::assertCount(1, $left);
    }

    public function testALoginUnderWayWhileSomeoneIsMadeAnAdminAsksForTheSecondFactor(): void
    {
        $this->restartServer(['PHP_CLI_SERVER_WORKERS' => '4', 'LEPORELLO_TEST_PAUSE_AT' => 'session:3', 'LEPORELLO_TEST_TRACE' => '1']);
        $login = $this->starts(null, 'POST', 'login', ['email' => self::RITA, 'password' => self::THEIR_PASSWORD]);
        for ($until = microtime(true) + 30; !str_contains($this->serverLog(), ' session '); usleep(5_000)) {
            self::assertLessThan($until, microtime(true), 'The login never came to its session.');
        }

        $this->become($this->ids['areas'], 'admin');
        $answer = (string) stream_get_contents($login);

        self::assertSame(1, preg_match('/^Set-Cookie: (leporello_session=[^;]+)/mi', $answer, $cookie), $answer);
        $accounts = $this->request('GET', '/panel/api/accounts', ['Cookie' => $cookie[1] ?? '']);
        self::assertSame([403, 'enrol'], [$accounts['status'], self::decode($accounts['body'])['code'] ?? null]);
    }

    public function testALoginUnderWayWithTheOldPasswordOpensNothingOnceThereIsANewOne(): void
    {
        $this->restartServer(['PHP_CLI_SERVER_WORKERS' => '4', 'LEPORELLO_TEST_PAUSE_AT' => 'session:3', 'LEPORELLO_TEST_TRACE' => '1']);
        $login = $this->starts(null, 'POST', 'login', ['email' => self::RITA, 'password' => self::THEIR_PASSWORD]);
        for ($until = microtime(true) + 30; !str_contains($this->serverLog(), ' session '); usleep(5_000)) {
            self::assertLessThan($until, microtime(true), 'The login never came to its session.');
        }

        $changed = $this->being('areas', fn (): array => $this->api('POST', 'password/change', ['current' => self::THEIR_PASSWORD, 'password' => 'Dinkelbrot am Morgen']));
        self::assertSame(200, $changed['status'], $changed['body']);
        $answer = (string) stream_get_contents($login);

        self::assertSame(1, preg_match('/^Set-Cookie: (leporello_session=[^;]+)/mi', $answer, $cookie), $answer);
        self::assertSame(401, $this->request('GET', '/panel/api/pages', ['Cookie' => $cookie[1] ?? ''])['status']);
        self::assertSame(200, $this->request('GET', '/panel/api/pages', ['Cookie' => explode(';', $changed['headers']['set-cookie'])[0]])['status'], 'The session with the new one goes on.');
    }

    public function testSomeoneWhoWasAnAdminForAMomentGoesOnWriting(): void
    {
        $this->become($this->ids['areas'], 'admin');
        self::assertSame(403, $this->being('areas', fn (): int => $this->api('GET', 'pages')['status']));
        $this->become($this->ids['areas'], 'areas');

        self::assertSame(200, $this->being('areas', fn (): int => $this->api('GET', 'pages')['status']), 'Nobody who writes news has to set up a second factor.');
        self::assertSame(403, $this->being('areas', fn (): int => $this->api('GET', 'accounts')['status']));
    }

    /**
     * @param 'admin'|'editor'|'areas' $role
     * @param array<string, mixed> $after none for a draft that is there already
     */
    private function plans(string $role, string $record, array $after = [], ?string $end = null, string $from = self::START): void
    {
        $this->being($role, function () use ($record, $after, $end, $from): void {
            if ($after !== []) {
                $this->draftOn($record, $after);
            }
            $this->api('GET', $this->at($record) . '/change-set');
            $planned = $this->api('POST', $this->at($record) . '/change-set/schedule', ['rev' => 1, 'start' => $from, 'end' => $end]);
            self::assertSame(200, $planned['status'], $planned['body']);
        });
    }

    /** What is due at $now goes online, as the wake-up does it. */
    private function comes(string $now): string
    {
        [$exitCode, $stdout] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => $now]);
        self::assertContains($exitCode, [0, 1], $stdout);

        return $stdout;
    }

    /**
     * @param 'admin'|'editor'|'areas' $role
     * @return list<array<mixed>>
     */
    private function scheduled(string $role): array
    {
        return self::rows(self::body($this->being($role, fn (): array => $this->api('GET', 'scheduled')))['scheduled']);
    }

    private function titleAt(string $path): mixed
    {
        $fields = self::decode($this->read("content/$path/page.json"))['fields'] ?? null;

        return is_array($fields) ? $fields['title'] ?? null : null;
    }

    /**
     * Sends a request and doesn't wait for the answer.
     *
     * @param 'admin'|'editor'|'areas'|null $role
     * @return resource
     */
    private function starts(?string $role, string $method, string $route, mixed $body)
    {
        $json = (string) json_encode($body);
        $socket = stream_socket_client("tcp://$this->address", $code, $error, 5);
        self::assertIsResource($socket, (string) $error);
        stream_set_timeout($socket, 60);
        $session = $role === null ? '' : "Cookie: {$this->as[$role]['cookie']}\r\nX-Leporello-Csrf: {$this->as[$role]['csrf']}\r\n";
        fwrite($socket, "$method /panel/api/$route HTTP/1.0\r\nHost: " . self::HOST . strrchr($this->address, ':') . "\r\nContent-Type: application/json\r\nContent-Length: " . strlen($json) . "\r\n$session\r\n$json");

        return $socket;
    }

    /** @param resource $socket */
    private function statusOf($socket): int
    {
        return (int) substr((string) stream_get_contents($socket), 9, 3);
    }
}
