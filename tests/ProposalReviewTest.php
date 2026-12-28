<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: reviewing a Proposal through the panel's API. A person sees what an Assistant proposed over
 * `/mcp`, accepts exactly that, or rejects it with a reason the Assistant can read.
 */
final class ProposalReviewTest extends TestCase
{
    use SecondFactorLogin;
    use Editors;
    use FirstAdmin;
    use McpCalls;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HERO = 'se_01JFQA0HER0000000000000000';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
    }

    public function testTheReviewUrlOpensTheReviewInThePanel(): void
    {
        $proposed = $this->tool('propose_change', ['note' => 'Neuer Titel', 'changes' => [['op' => 'set', 'page' => 'backstube', 'field' => 'title', 'value' => 'Unsere Backstube']]]);
        $path = (string) parse_url(self::str($proposed['reviewUrl']), PHP_URL_PATH);

        $answer = $this->get($path);

        self::assertSame([302, '/panel/#/vorschlaege/' . self::str($proposed['id'])], [$answer['status'], $answer['headers']['location'] ?? null]);
        self::assertSame(404, $this->get('/panel/vorschlaege/cs_1')['status']);
    }

    public function testTheReviewShowsEachChangeAgainstTheLivePage(): void
    {
        $id = $this->propose('Unsere Backstube', 'Der Titel klingt persönlicher');
        $this->editLive('Die Backstube am Hafen');

        $review = $this->review($id);

        self::assertSame(['proposed', 'Der Titel klingt persönlicher', 'Claude'], [$review['status'], $review['note'], $review['assistant']]);
        self::assertSame([['page' => self::BACKSTUBE, 'field' => 'title', 'label' => 'Titel', 'before' => 'Die Backstube am Hafen', 'after' => 'Unsere Backstube', 'moved' => true]], $review['changes'], 'Before is what is live now.');
        self::assertSame([$id], array_column(self::array(self::decode($this->api('GET', 'proposals')['body'])['proposals'] ?? null), 'id'));
    }

    public function testTheReviewNamesThePathOfAPageWhoseSlugIsDigitsOnly(): void
    {
        rename("$this->site/content/backstube", "$this->site/content/2027");
        $id = self::str($this->tool('propose_change', ['note' => 'Neuer Titel', 'changes' => [['op' => 'set', 'page' => '2027', 'field' => 'title', 'value' => 'Unsere Backstube']]])['id']);

        self::assertSame(['2027'], array_column(self::array($this->review($id)['pages']), 'path'));
    }

    public function testAcceptingAppliesExactlyWhatWasReviewedAndTheLogNamesThePerson(): void
    {
        $id = $this->propose('Unsere Backstube');
        $review = $this->review($id);

        $accepted = $this->api('POST', "proposals/$id/accept", ['hash' => $review['hash']]);

        self::assertSame(200, $accepted['status'], $accepted['body']);
        self::assertSame('Unsere Backstube', $this->liveTitle());
        $shown = $this->tool('get_proposal', ['id' => $id]);
        self::assertSame('live', $shown['status']);
        self::assertSame("user:{$this->owner['account']}", $this->logEntry($id)['approvedBy'] ?? null);
        self::assertSame('live', $this->review($id)['status'], 'The review URL stays.');
        self::assertSame([], self::decode($this->api('GET', 'proposals')['body'])['proposals'] ?? null);
        self::assertSame(200, $this->api('POST', "proposals/$id/accept", ['hash' => $review['hash']])['status'], 'A retry after a lost answer changes nothing.');
    }

    /** @return iterable<string, array{\Closure(array<mixed>): array<mixed>}> */
    public static function revisions(): iterable
    {
        yield 'another value' => [static fn (array $set): array => array_replace_recursive($set, ['changes' => [['after' => 'Kauf jetzt!']]])];
        yield 'one more change' => [static fn (array $set): array => array_replace_recursive($set, ['changes' => [1 => ['page' => self::BACKSTUBE, 'field' => 'inhalt/' . self::HERO . '/$tone', 'before' => 'dunkel', 'after' => 'hell']]])];
        yield 'another note' => [static fn (array $set): array => ['note' => 'Harmlos'] + $set];
        yield 'a start time' => [static fn (array $set): array => ['publishAt' => '2030-01-01T00:00:00Z'] + $set];
        yield 'an end time' => [static fn (array $set): array => ['revertAt' => '2030-01-01T00:00:00Z'] + $set];
        yield 'another value before' => [static fn (array $set): array => array_replace_recursive($set, ['changes' => [['before' => 'Etwas anderes']]])];
    }

    /** @param \Closure(array<mixed>): array<mixed> $revise */
    #[\PHPUnit\Framework\Attributes\DataProvider('revisions')]
    public function testAcceptingAProposalTheAssistantRevisedSinceIsRefused(\Closure $revise): void
    {
        $id = $this->propose('Unsere Backstube');
        $seen = $this->review($id)['hash'];
        // No tool revises a Proposal yet, so the test rewrites its pending file as one would.
        $file = $this->pendingFile($id);
        file_put_contents($file, (string) json_encode($revise(self::decode((string) file_get_contents($file))), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $revised = (string) file_get_contents($file);
        $live = $this->livePage();

        $refused = $this->api('POST', "proposals/$id/accept", ['hash' => $seen]);

        self::assertSame(409, $refused['status'], $refused['body']);
        $answer = self::decode($refused['body']);
        self::assertSame('revised', $answer['code'] ?? null);
        self::assertSame($this->review($id), $answer['proposal'] ?? null, 'The answer shows what the Proposal says now.');
        self::assertSame($live, $this->livePage(), 'Nothing went live.');
        self::assertSame($revised, (string) file_get_contents($file), 'And no one approved it.');
        self::assertSame(400, $this->api('POST', "proposals/$id/accept", [])['status'], 'An accept without a hash names nothing the person saw.');
    }

    public function testAcceptingAScheduledProposalApprovesItForItsTime(): void
    {
        $id = $this->propose('Unsere Backstube', publishAt: '2030-01-01T00:00:00+01:00');
        $hash = $this->review($id)['hash'];

        $accepted = $this->api('POST', "proposals/$id/accept", ['hash' => $hash]);

        self::assertSame(200, $accepted['status'], $accepted['body']);
        self::assertSame(['approved', '2029-12-31T23:00:00Z'], [$this->review($id)['status'], $this->review($id)['publishAt']]);
        self::assertSame('Über die Backstube', $this->liveTitle());
        self::assertSame(200, $this->api('POST', "proposals/$id/accept", ['hash' => $hash])['status'], 'Accepting twice changes nothing.');
        [$exitCode, $stdout] = $this->leporello(['due'], env: ['LEPORELLO_TEST_NOW' => '2029-12-31T23:00:01Z']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame('Unsere Backstube', $this->liveTitle());
    }

    public function testAScheduledProposalThatConflictsSaysSoWhenItIsAccepted(): void
    {
        $id = $this->propose('Unsere Backstube', publishAt: '2030-01-01T00:00:00+01:00');
        $hash = $this->review($id)['hash'];
        $this->editLive('Die Backstube am Hafen');

        $conflicted = $this->api('POST', "proposals/$id/accept", ['hash' => $hash]);

        self::assertSame([409, 'conflicted'], [$conflicted['status'], self::decode($conflicted['body'])['code'] ?? null], $conflicted['body']);
        self::assertSame('conflicted', $this->tool('get_proposal', ['id' => $id])['status'], 'Known now, not only at its start time.');
    }

    public function testAPersonResolvesAConflictAndAcceptsWhatTheyThenSee(): void
    {
        $id = $this->propose('Unsere Backstube');
        $first = $this->review($id)['hash'];
        $this->editLive('Die Backstube am Hafen');
        self::assertSame(409, $this->api('POST', "proposals/$id/accept", ['hash' => $first])['status']);
        self::assertSame('Die Backstube am Hafen', $this->liveTitle());

        $theirs = $this->api('POST', "proposals/$id/resolve", ['hash' => $first, 'resolutions' => [['page' => self::BACKSTUBE, 'field' => 'title', 'keep' => 'theirs', 'now' => 'Die Backstube am Hafen']]]);
        self::assertSame([409, 'nothing'], [$theirs['status'], self::decode($theirs['body'])['code'] ?? null], 'Nothing would be left to accept.');
        $mine = $this->api('POST', "proposals/$id/resolve", ['hash' => $first, 'resolutions' => [['page' => self::BACKSTUBE, 'field' => 'title', 'keep' => 'mine', 'now' => 'Die Backstube am Hafen']]]);
        self::assertSame(200, $mine['status'], $mine['body']);
        $review = $this->review($id);
        self::assertSame(['proposed', [['page' => self::BACKSTUBE, 'field' => 'title', 'label' => 'Titel', 'before' => 'Die Backstube am Hafen', 'after' => 'Unsere Backstube']]], [$review['status'], $review['changes']]);
        self::assertSame(409, $this->api('POST', "proposals/$id/accept", ['hash' => $first])['status'], 'What the person saw first is no longer what would go live.');

        self::assertSame(200, $this->api('POST', "proposals/$id/accept", ['hash' => $review['hash']])['status']);
        self::assertSame('Unsere Backstube', $this->liveTitle());
    }

    public function testADecisionIsAskedAgainWhenTheFieldMovedOnceMore(): void
    {
        $id = $this->propose('Unsere Backstube');
        $this->editLive('Die Backstube am Hafen');
        $seen = $this->review($id);
        $this->editLive('Die Backstube am Deich');

        $decided = $this->api('POST', "proposals/$id/resolve", ['hash' => $seen['hash'], 'resolutions' => [['page' => self::BACKSTUBE, 'field' => 'title', 'keep' => 'mine', 'now' => 'Die Backstube am Hafen']]]);

        self::assertSame([409, 'conflicted'], [$decided['status'], self::decode($decided['body'])['code'] ?? null], $decided['body']);
        $change = self::array(self::array($this->review($id)['changes'])[0] ?? null);
        self::assertSame(['Die Backstube am Deich', true], [$change['before'], $change['moved'] ?? false], 'The review shows what is live now, still to be decided.');
    }

    public function testARejectedProposalTellsTheAssistantWhyAndIsGoneAfter30Days(): void
    {
        $id = $this->propose('Unsere Backstube');
        $before = self::decode((string) file_get_contents($this->pendingFile($id)));
        $this->at('2027-03-01T10:00:00Z');

        $rejected = $this->api('POST', "proposals/$id/reject", ['reason' => ' Der Titel bleibt, wie er ist. ']);

        self::assertSame(200, $rejected['status'], $rejected['body']);
        $record = self::decode((string) file_get_contents($this->pendingFile($id)));
        self::assertEquals(['status' => 'rejected', 'rejectedBy' => "user:{$this->owner['account']}", 'rejectedAt' => '2027-03-01T10:00:00Z', 'reason' => 'Der Titel bleibt, wie er ist.'] + $before, $record);
        $shown = $this->tool('get_proposal', ['id' => $id]);
        self::assertSame(['rejected', 'Der Titel bleibt, wie er ist.'], [$shown['status'], $shown['reason']]);
        self::assertSame(409, $this->api('POST', "proposals/$id/accept", ['hash' => $this->review($id)['hash']])['status'], 'A rejected Proposal never goes live.');
        self::assertSame(409, $this->api('POST', "proposals/$id/reject")['status']);

        $this->at('2027-03-31T09:59:59Z');
        self::assertSame(200, $this->api('GET', 'pages')['status']);
        self::assertSame('rejected', $this->tool('get_proposal', ['id' => $id])['status'], 'A second short of 30 days.');

        $this->at('2027-03-31T10:00:00Z');
        self::assertSame(200, $this->api('GET', 'pages')['status']);
        self::assertSame("No Proposal $id of yours.", $this->toolError('get_proposal', ['id' => $id]));
        self::assertFileDoesNotExist($this->pendingFile($id));
        self::assertSame(404, $this->api('GET', "proposals/$id")['status']);
    }

    public function testAReasonIsOptional(): void
    {
        $id = $this->propose('Unsere Backstube');

        self::assertSame(200, $this->api('POST', "proposals/$id/reject")['status']);

        self::assertArrayNotHasKey('reason', self::decode((string) file_get_contents($this->pendingFile($id))));
        self::assertNull($this->tool('get_proposal', ['id' => $id])['reason']);
        self::assertSame('Über die Backstube', $this->liveTitle());
        $other = $this->propose('Backstube Hafen');
        self::assertSame(400, $this->api('POST', "proposals/$other/reject", ['reason' => str_repeat('x', 1001)])['status']);
    }

    public function testThePreviewRendersEveryPageTheProposalTouchesWithItApplied(): void
    {
        $id = self::str($this->tool('propose_change', ['note' => 'Osterbacken', 'changes' => [
            ['op' => 'set', 'page' => 'backstube', 'field' => 'title', 'value' => 'Unsere Backstube'],
            ['op' => 'create_page', 'template' => 'termin', 'path' => 'termine/osterbacken', 'fields' => [
                'title' => 'Osterbacken', 'teaser' => 'Mit *bunten* Hasen', 'bild' => 'md_01JFQB00000000000000000000', 'start' => '2027-03-27T10:00',
            ]],
        ]])['id']);
        $pages = self::array($this->review($id)['pages']);
        self::assertSame(['Unsere Backstube', 'Osterbacken'], array_column($pages, 'title'));

        foreach (array_column($pages, 'title', 'id') as $page => $title) {
            $title = self::str($title);
            $preview = $this->api('GET', "proposals/$id/preview/$page");
            self::assertSame(200, $preview['status'], $preview['body']);
            self::assertStringContainsString("<title>$title</title>", $preview['body']);
            self::assertSame('no-store', $preview['headers']['cache-control'] ?? null);
            self::assertStringContainsString("script-src 'none'", $preview['headers']['content-security-policy'] ?? '');
        }
        self::assertSame(404, $this->get('/termine/osterbacken/')['status'], 'Live Content stays as it is.');
        self::assertSame(404, $this->api('GET', "proposals/$id/preview/pg_01JFQ9BR0T0000000000000000")['status'], 'Only the Pages it touches.');
    }

    public function testAPreviewLinkShowsTheProposalUntilItIsDecided(): void
    {
        foreach (['reject' => [], 'accept' => ['hash' => true]] as $decision => $body) {
            $id = $this->propose('Unsere Backstube');
            $created = $this->api('POST', "proposals/$id/preview-links");
            self::assertSame(201, $created['status'], $created['body']);
            $link = self::array(self::decode($created['body'])['link'] ?? null);
            $path = (string) parse_url(self::str($link['url']), PHP_URL_PATH);

            $landing = $this->get($path);
            self::assertSame([303, '/backstube/'], [$landing['status'], $landing['headers']['location'] ?? null]);
            $cookie = strtok($landing['headers']['set-cookie'], ';');
            self::assertStringContainsString('<title>Unsere Backstube</title>', $this->get('/backstube/', ['Cookie' => (string) $cookie])['body']);
            self::assertCount(1, self::array(self::decode($this->api('GET', "proposals/$id/preview-links")['body'])['links'] ?? null));

            $decided = $this->api('POST', "proposals/$id/$decision", $body === [] ? [] : ['hash' => $this->review($id)['hash']]);
            self::assertSame(200, $decided['status'], $decided['body']);
            self::assertSame(404, $this->get($path)['status'], "The $decision ends it.");
            self::assertSame(409, $this->api('POST', "proposals/$id/preview-links")['status']);
        }
    }

    public function testAnEditorRevokesAProposalsPreviewLink(): void
    {
        $id = $this->propose('Unsere Backstube');
        $link = self::array(self::decode($this->api('POST', "proposals/$id/preview-links")['body'])['link'] ?? null);

        $revoked = $this->api('DELETE', "proposals/$id/preview-links/" . self::str($link['id']));

        self::assertSame([200, []], [$revoked['status'], self::decode($revoked['body'])['links'] ?? null]);
        self::assertSame(404, $this->get((string) parse_url(self::str($link['url']), PHP_URL_PATH))['status']);
    }

    public function testOnlySomeoneLoggedInReviewsAndOnlyProposals(): void
    {
        $id = $this->propose('Unsere Backstube');
        self::assertSame(401, $this->get("/panel/api/proposals/$id")['status']);
        self::assertSame(403, $this->request('POST', "/panel/api/proposals/$id/reject", ['Cookie' => $this->owner['cookie'], 'Content-Type' => 'application/json'], '{}')['status'], 'A write needs the CSRF token.');
        self::assertSame(400, $this->api('GET', 'proposals/cs_1')['status']);

        $saved = $this->api('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'before' => 'Über die Backstube', 'after' => 'Annas Entwurf']]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        $draft = self::str(self::array(self::decode($saved['body'])['changeSet'] ?? null)['id'] ?? null);
        self::assertSame(404, $this->api('GET', "proposals/$draft")['status'], "A person's draft is no Proposal.");
        self::assertSame(404, $this->api('POST', "proposals/$draft/reject")['status']);

        $this->createEditor($this->owner, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $this->owner = $this->panelSession('ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        self::assertSame(200, $this->api('POST', "proposals/$id/accept", ['hash' => $this->review($id)['hash']])['status'], 'An editor accepts too.');
    }

    private function propose(string $title, string $note = 'Neuer Titel', ?string $publishAt = null): string
    {
        return self::str($this->tool('propose_change', ['note' => $note, 'changes' => [['op' => 'set', 'page' => 'backstube', 'field' => 'title', 'value' => $title]]]
            + ($publishAt === null ? [] : ['publishAt' => $publishAt]))['id']);
    }

    /** @return array<mixed> */
    private function review(string $id): array
    {
        $answer = $this->api('GET', "proposals/$id");
        self::assertSame(200, $answer['status'], $answer['body'] . $this->serverLog());

        return self::array(self::decode($answer['body'])['proposal'] ?? null);
    }

    /**
     * @param array<mixed> $body
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function api(string $method, string $route, array $body = []): array
    {
        return $this->request($method, "/panel/api/$route", ['Cookie' => $this->owner['cookie'], 'X-Leporello-Csrf' => $this->owner['csrf'], 'Content-Type' => 'application/json'], $method === 'GET' ? '' : (string) json_encode((object) $body));
    }

    private function at(string $now): void
    {
        $this->restartServer(['LEPORELLO_TEST_NOW' => $now]);
    }

    /** A hand edit of the live Backstube page's title. */
    private function editLive(string $title): void
    {
        $page = self::decode($this->livePage());
        $page['fields'] = ['title' => $title] + self::array($page['fields']);
        file_put_contents("$this->site/content/backstube/page.json", (string) json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function livePage(): string
    {
        return (string) file_get_contents("$this->site/content/backstube/page.json");
    }

    private function liveTitle(): mixed
    {
        return self::array(self::decode($this->livePage())['fields'])['title'] ?? null;
    }

    private function pendingFile(string $id): string
    {
        return "$this->site/content/.changes/pending/$id.json";
    }

    /** @return array<mixed> */
    private function logEntry(string $id): array
    {
        foreach (glob("$this->site/content/.changes/log/*/*.json") ?: [] as $file) {
            $entry = self::decode((string) file_get_contents($file));
            if (($entry['id'] ?? null) === $id) {
                return $entry;
            }
        }
        self::fail("$id is not in the log.");
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
