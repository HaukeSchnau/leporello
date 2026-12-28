<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: "Von der Website nehmen" takes a Page offline at once and leaves the person's draft waiting. */
final class PageOfflineTest extends TestCase
{
    use EditingTab;
    use FirstAdmin;
    use McpCalls;
    use SecondFactorLogin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
    }

    public function testAPageGoesOfflineAtOnceAndTheDraftGoesOnWaiting(): void
    {
        $this->save(0, [['field' => 'title', 'after' => 'Anfahrt']]);

        $answer = $this->offline(self::KONTAKT);

        self::assertSame([200, 'live'], [$answer['status'], self::decode($answer['body'])['result']], $answer['body']);
        self::assertSame(404, $this->get('/kontakt/')['status']);
        $page = $this->page();
        self::assertSame(['draft', 'Kontakt'], [self::array($page['page'])['status'], self::array(self::array($page['page'])['fields'])['title']]);
        self::assertSame([['field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt']], self::array($page['changeSet'])['changes']);
        self::assertSame([], self::array($page['changeSet'])['moved']);

        $undone = $this->api('POST', 'pages/' . self::KONTAKT . '/revert', ['id' => self::decode($answer['body'])['id']]);
        self::assertSame(200, $undone['status'], $undone['body']);
        self::assertSame(200, $this->get('/kontakt/')['status']);
    }

    public function testAPageOnlyALinkLedToSaysSoOnceItIsOffline(): void
    {
        self::assertArrayNotHasKey('cameFrom', $this->page());
        $this->save(0, [['field' => '$status', 'before' => 'listed', 'after' => 'unlisted']]);
        self::assertSame(200, $this->api('POST', 'pages/' . self::KONTAKT . '/change-set/publish', ['rev' => 1])['status']);

        $this->offline(self::KONTAKT);

        self::assertSame('unlisted', $this->page()['cameFrom']);
    }

    public function testWhatTheDraftSaysOfTheStatusIsForWhenThePageIsBack(): void
    {
        $this->save(0, [['field' => '$status', 'before' => 'listed', 'after' => 'unlisted']]);

        $this->offline(self::KONTAKT);

        $set = self::array($this->page()['changeSet']);
        self::assertSame([['field' => '$status', 'before' => 'draft', 'after' => 'unlisted']], $set['changes']);
        self::assertSame([], $set['moved'], 'Nothing to decide: the person took it offline themselves.');
        self::assertSame(409, $this->save(1, [['field' => '$status', 'before' => 'listed', 'after' => 'unlisted']], 200, false)['status'], 'A tab that has not heard of it reads the draft again.');
    }

    public function testADraftThatOnlyTookThePageOfflineIsDone(): void
    {
        $this->save(0, [['field' => '$status', 'before' => 'listed', 'after' => 'draft']]);

        $this->offline(self::KONTAKT);

        self::assertNull($this->page()['changeSet']);
    }

    public function testAPageThatIsOfflineStaysSoAndTheStartPageStaysOnline(): void
    {
        $this->offline(self::KONTAKT);
        $head = count(glob("$this->site/content/.changes/log/*/*.json") ?: []);

        self::assertSame(['result' => 'unchanged'], self::decode($this->offline(self::KONTAKT)['body']));
        self::assertCount($head, glob("$this->site/content/.changes/log/*/*.json") ?: []);
        self::assertSame(422, $this->offline(self::HOME)['status']);
        self::assertSame(200, $this->get('/')['status']);
        self::assertSame(404, $this->offline('pg_01JFQ9NE000000000000000000')['status']);
    }

    public function testEveryAnswerAboutADraftSaysWhetherThePageIsOnlineNow(): void
    {
        $saved = $this->save(0, [['field' => 'title', 'after' => 'Anfahrt']]);
        self::assertSame('listed', self::decode($saved['body'])['status']);

        $this->offline(self::KONTAKT);

        self::assertSame('draft', self::decode($this->api('GET', 'pages/' . self::KONTAKT . '/change-set')['body'])['status']);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function offline(string $page): array
    {
        return $this->api('POST', "pages/$page/offline", []);
    }

    /** @return array<mixed> */
    private function page(): array
    {
        return self::decode($this->api('GET', 'pages/' . self::KONTAKT)['body']);
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function save(int $rev, array $changes, int $status = 200, bool $check = true): array
    {
        $answer = $this->api('PUT', 'pages/' . self::KONTAKT . '/change-set', ['rev' => $rev, 'changes' => $changes]);
        if ($check) {
            self::assertSame($status, $answer['status'], $answer['body']);
        }

        return $answer;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function api(string $method, string $path, mixed $body = null): array
    {
        $headers = ['Cookie' => $this->owner['cookie'], 'X-Leporello-Csrf' => $this->owner['csrf'], 'Content-Type' => 'application/json'];
        $body = $this->namingItsSet($this->owner['cookie'], $path, $body);

        return $this->seeing($this->owner['cookie'], $path, $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE)));
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
