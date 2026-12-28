<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: an editor says in the panel who sees a Page: `$status`, a change in their draft like a new address. */
final class PageStatusTest extends TestCase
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
    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string FILE = 'content/kontakt/page.json';
    private const string SET = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y01';
    private const string DEPLOY_SECRET = 'deploy-secret-of-the-backstube-moewe-0123456789';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
    }

    public function testAPageLeavesTheMenuThenTheWebsiteAndRueckgaengigBringsItBack(): void
    {
        $bytes = $this->read(self::FILE);
        self::assertContains('/kontakt/', $this->menu());

        $this->publish(self::KONTAKT, 'unlisted');

        self::assertSame(str_replace('"status": "listed"', '"status": "unlisted"', $bytes), $this->read(self::FILE));
        self::assertNotContains('/kontakt/', $this->menu(), 'The cached start page went with it.');
        self::assertSame(200, $this->get('/kontakt/')['status']);

        $live = $this->publish(self::KONTAKT, 'draft');

        self::assertSame(404, $this->get('/kontakt/')['status']);
        self::assertStringNotContainsString('/kontakt/', $this->get('/sitemap.xml')['body']);
        self::assertSame(['draft', []], array_values(array_intersect_key($this->listed(self::KONTAKT), ['status' => true, 'urls' => true])));

        $undone = $this->api('POST', 'pages/' . self::KONTAKT . '/revert', ['id' => $live]);

        self::assertSame(200, $undone['status'], $undone['body']);
        self::assertSame(200, $this->get('/kontakt/')['status']);
    }

    public function testChildPagesOfAPageThatGoesOfflineStayWhereTheyAre(): void
    {
        $this->publish(self::TERMINE, 'draft');

        self::assertSame([404, 200], [$this->get('/termine/')['status'], $this->get('/termine/brotbackkurs/')['status']]);
    }

    public function testTheHomePageIsAlwaysPublicAndAStatusIsOneOfThree(): void
    {
        $home = $this->save(self::HOME, 'draft');
        self::assertSame([422, 'homeStatus', 'Die Startseite ist immer für alle da.'], [$home['status'], ...$this->problem($home)]);

        $odd = $this->save(self::KONTAKT, 'versteckt');
        self::assertSame([422, 'invalidValue', 'must be one of listed, unlisted, draft'], [$odd['status'], ...$this->problem($odd)]);
    }

    public function testAStatusAColleagueChangedSinceConflicts(): void
    {
        self::assertSame(200, $this->save(self::KONTAKT, 'draft')['status']);
        $this->publishFromTheCli([['page' => self::KONTAKT, 'field' => '$status', 'before' => 'listed', 'after' => 'unlisted']]);

        $answer = $this->api('POST', 'pages/' . self::KONTAKT . '/change-set/publish', ['rev' => 1]);

        self::assertSame(409, $answer['status'], $answer['body']);
        self::assertSame([['field' => '$status', 'now' => 'unlisted']], self::array(self::decode($answer['body'])['changeSet'] ?? null)['moved'] ?? null);
    }

    public function testANewPageGoesLiveWithTheStatusItsAuthorChose(): void
    {
        $created = self::decode($this->api('POST', 'pages', ['template' => 'seite', 'path' => 'intern', 'fields' => ['title' => 'Intern']])['body']);
        $page = self::str($created['id']);
        $saved = $this->api('PUT', "pages/$page/change-set", ['rev' => 1, 'changes' => [
            ['field' => 'title', 'before' => null, 'after' => 'Intern'],
            ['field' => '$path', 'before' => null, 'after' => 'intern'],
            ['field' => '$status', 'before' => 'listed', 'after' => 'unlisted'],
        ]]);

        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertContains(['field' => '$status', 'before' => 'listed', 'after' => 'unlisted'], self::array(self::array(self::decode($saved['body'])['changeSet'])['changes'] ?? null));
        self::assertSame(200, $this->api('POST', "pages/$page/change-set/publish", ['rev' => 2])['status']);
        self::assertSame('unlisted', self::decode($this->read('content/intern/page.json'))['status']);
        self::assertNotContains('/intern/', $this->menu());
    }

    public function testAScheduledStatusComesAndGoesOnItsDates(): void
    {
        $bytes = $this->read(self::FILE);
        $this->pending(['status' => 'approved', 'publishAt' => '2027-12-24T12:00:00Z', 'revertAt' => '2027-12-27T06:00:00Z'], [['page' => self::KONTAKT, 'field' => '$status', 'before' => 'listed', 'after' => 'draft']]);

        self::assertSame(0, $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-24T12:00:01Z'])[0]);
        self::assertSame('draft', self::decode($this->read(self::FILE))['status']);

        self::assertSame(0, $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-27T06:00:01Z'])[0]);
        self::assertSame($bytes, $this->read(self::FILE));
    }

    public function testAStatusChangedByHandIsDriftThatAdoptRecords(): void
    {
        $new = $this->newPage();
        $this->publishFromTheCli([['page' => self::KONTAKT, 'field' => '$status', 'before' => 'listed', 'after' => 'unlisted'], ['page' => $new, 'field' => '$status', 'before' => 'listed', 'after' => 'draft']]);
        self::assertSame([], $this->drift(), 'The Page as it was created carries the status it got since.');

        file_put_contents("$this->site/" . self::FILE, str_replace('"unlisted"', '"draft"', $this->read(self::FILE)));

        self::assertSame([['$status', 'draft', 'unlisted']], $this->drift());
        self::assertSame(0, $this->leporello(['adopt'])[0]);
        self::assertSame([], $this->drift());
    }

    public function testRedactTakesNoStatusForAField(): void
    {
        [$exitCode, $stdout] = $this->leporello(['redact', self::KONTAKT, '$status', 'Löschantrag']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('$status is not a Field', $stdout);
    }

    public function testARollbackToAReleaseWithoutTheChoiceSetsAPendingOneAsideAndNamesIt(): void
    {
        file_put_contents("$this->site/storage/deploy.json", json_encode(['secret' => self::DEPLOY_SECRET], JSON_THROW_ON_ERROR));
        $this->pending(['status' => 'editing', 'rev' => 1], [
            ['page' => self::KONTAKT, 'field' => '$status', 'before' => 'listed', 'after' => 'draft'],
            ['page' => self::KONTAKT, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt'],
        ]);
        $now = time();

        $down = $this->request('POST', '/_leporello/deploy/migrate', ['X-Leporello-Deploy' => "$now." . hash_hmac('sha256', self::RELEASE . "\n$now", self::DEPLOY_SECRET)], '{"to": 1}');

        self::assertSame(200, $down['status'], $down['body']);
        self::assertSame([self::SET], array_column(self::array(self::decode($down['body'])['setAside']), 'id'));
        self::assertSame([], glob("$this->site/content/.changes/pending/*") ?: []);
        self::assertSame(['$status', 'title'], array_column(self::array(self::decode($this->read('content/.changes/set-aside/' . self::SET . '.json'))['changes']), 'field'), 'Whole, so it is there again once the Site goes forward.');
    }

    public function testAProposalNamesTheChange(): void
    {
        $change = ['page' => self::KONTAKT, 'field' => '$status', 'before' => 'listed', 'after' => 'draft'];
        $this->pending(['status' => 'proposed', 'author' => "mcp:$this->tokenId", 'createdAt' => '2027-12-18T09:12:00Z', 'note' => 'Offline'], [$change]);

        $shown = self::array(self::decode($this->api('GET', 'proposals/' . self::SET)['body'])['proposal'] ?? null);

        self::assertSame(['label' => 'Wo finden Besucher die Seite?'] + $change, array_replace(['label' => null], self::array(self::array($shown['changes'])[0])));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function save(string $page, string $status): array
    {
        $now = self::array(self::decode($this->api('GET', "pages/$page")['body'])['page'])['status'];

        return $this->api('PUT', "pages/$page/change-set", ['rev' => 0, 'changes' => [['field' => '$status', 'before' => $now, 'after' => $status]]]);
    }

    /** @return string the ID of the Change set that went live */
    private function publish(string $page, string $status): string
    {
        $saved = $this->save($page, $status);
        self::assertSame(200, $saved['status'], $saved['body']);
        $answer = $this->api('POST', "pages/$page/change-set/publish", ['rev' => 1]);
        self::assertSame(200, $answer['status'], $answer['body']);

        return self::str(self::decode($answer['body'])['id']);
    }

    private function newPage(): string
    {
        $page = 'pg_01JFQ9NE000000000000000000';
        $this->publishFromTheCli([
            ['page' => $page, 'field' => '$page', 'before' => null, 'after' => ['format' => 2, 'id' => $page, 'template' => 'seite', 'status' => 'listed', 'fields' => ['title' => 'Neu']]],
            ['page' => $page, 'field' => '$path', 'before' => null, 'after' => 'neu'],
        ], 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y00');

        return $page;
    }

    /** @param list<array<string, mixed>> $changes */
    private function publishFromTheCli(array $changes, string $id = self::SET): void
    {
        $this->pending(['status' => 'approved'], $changes, $id);
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /**
     * @param array<string, mixed> $more
     * @param list<array<string, mixed>> $changes
     */
    private function pending(array $more, array $changes, string $id = self::SET): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'format' => 2, 'author' => 'user:ben', ...$more, 'changes' => $changes], JSON_THROW_ON_ERROR));
    }

    /** @return list<array{mixed, mixed, mixed}> each drifted field with the value there and the one the log says */
    private function drift(): array
    {
        $drift = self::array(self::decode($this->leporello(['check'], ['LEPORELLO_TEST_PHPSTAN' => 'skip'])[1])['drift']);

        return array_map(static fn (mixed $found): array => [self::array($found)['field'], self::array($found)['now'], self::array($found)['after']], array_values($drift));
    }

    /** @return array<mixed> the Page as the panel's list shows it */
    private function listed(string $id): array
    {
        return self::array(array_column(self::array(self::decode($this->api('GET', 'pages')['body'])['pages']), null, 'id')[$id]);
    }

    /** @return list<string> where the menu on the start page leads */
    private function menu(): array
    {
        preg_match('~<nav>.*?</nav>~s', $this->get('/')['body'], $nav);
        preg_match_all('~href="([^"]*)"~', $nav[0] ?? '', $found);

        return $found[1];
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     * @return array{mixed, mixed} the first problem's code and message
     */
    private function problem(array $answer): array
    {
        $problem = self::array(self::array(self::decode($answer['body'])['problems'] ?? null)[0]);

        return [$problem['code'], $problem['message']];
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
