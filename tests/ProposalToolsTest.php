<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: `get_proposal` and `publish_proposal` over `/mcp`. An Assistant asks where its Proposal
 * stands, and a publish-enabled token publishes its own Proposal through the same Publish as the panel.
 */
final class ProposalToolsTest extends TestCase
{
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

    public function testGetProposalShowsAProposalAsProposeChangeReturnedIt(): void
    {
        $proposed = $this->propose('Unsere Backstube');

        $shown = $this->tool('get_proposal', ['id' => $proposed['id']]);

        self::assertSame([
            'id' => $proposed['id'],
            'status' => 'proposed',
            'note' => 'Neuer Titel',
            'publishAt' => null,
            'revertAt' => null,
            'reviewUrl' => $proposed['reviewUrl'],
            'seq' => null,
            'conflicts' => [],
            'reason' => null,
            'changes' => $proposed['changes'],
        ], $shown);
    }

    public function testGetProposalLabelsEveryKindOfChangeAndShowsRichTextAsMarkdown(): void
    {
        $proposed = $this->tool('propose_change', ['note' => 'Backstube neu', 'changes' => [
            ['op' => 'add_section', 'page' => 'backstube', 'type' => 'text', 'variant' => 'normal', 'tone' => 'hell', 'fields' => ['text' => "Frisch aus dem **Ofen**"], 'after' => '$start'],
            ['op' => 'set', 'page' => 'backstube', 'field' => 'inhalt/' . self::HERO . '/$tone', 'value' => 'hell'],
            ['op' => 'create_page', 'template' => 'termin', 'path' => 'termine/osterbacken', 'fields' => [
                'title' => 'Osterbacken', 'teaser' => 'Mit *bunten* Hasen', 'bild' => 'md_01JFQB00000000000000000000', 'start' => '2027-03-27T10:00',
            ]],
        ]]);

        $shown = $this->tool('get_proposal', ['id' => $proposed['id']]);

        self::assertSame($proposed['changes'], $shown['changes'], 'The same labels, and Markdown, as when it was proposed.');
        self::assertSame(['Neuer Abschnitt: Text', 'Ton', 'Neue Seite: Termin', 'Adresse der neuen Seite', 'Reihenfolge: Inhalt'], array_column(self::array($shown['changes']), 'label'));
    }

    public function testGetProposalShowsALiveProposalWithItsSeq(): void
    {
        $proposed = $this->propose('Unsere Backstube');
        [$exitCode, $stdout] = $this->leporello(['publish', $proposed['id']]);
        self::assertSame(0, $exitCode, $stdout);

        $shown = $this->tool('get_proposal', ['id' => $proposed['id']]);

        self::assertSame(['live', self::decode($stdout)['seq'], $proposed['changes']], [$shown['status'], $shown['seq'], $shown['changes']]);
        self::assertIsInt($shown['seq']);
    }

    public function testGetProposalShowsTheConflictsOfAConflictedProposal(): void
    {
        $proposed = $this->propose('Unsere Backstube');
        $this->editLive('title', 'Die Backstube am Hafen');
        [$exitCode, $stdout] = $this->leporello(['publish', $proposed['id']]);
        self::assertSame(1, $exitCode, $stdout);

        $shown = $this->tool('get_proposal', ['id' => $proposed['id']]);

        self::assertSame('conflicted', $shown['status']);
        self::assertSame([['page' => self::BACKSTUBE, 'field' => 'title', 'now' => 'Die Backstube am Hafen']], $shown['conflicts']);
        self::assertNull($shown['seq']);
    }

    public function testGetProposalShowsWhyAProposalWasRejected(): void
    {
        $proposed = $this->propose('Unsere Backstube');
        // The panel's reject (#75) writes this; until then the test writes it as the panel will.
        $file = "$this->site/content/.changes/pending/{$proposed['id']}.json";
        $set = self::decode((string) file_get_contents($file));
        file_put_contents($file, (string) json_encode(['status' => 'rejected'] + $set + [
            'rejectedBy' => "user:{$this->owner['account']}",
            'rejectedAt' => '2026-12-21T09:00:00Z',
            'reason' => 'Der Titel bleibt, wie er ist.',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $shown = $this->tool('get_proposal', ['id' => $proposed['id']]);

        self::assertSame(['rejected', 'Der Titel bleibt, wie er ist.'], [$shown['status'], $shown['reason']]);
    }

    public function testGetProposalShowsEveryProposalOfTheSamePersonAndNoOneElses(): void
    {
        $own = $this->propose('Unsere Backstube');
        $firstToken = $this->token;
        [$this->token] = $this->createToken();
        $sameAccount = $this->tool('get_proposal', ['id' => $own['id']]);
        $this->token = $this->otherAccountsToken();
        $theirs = $this->propose('Backstube Hafen');

        $foreign = $this->toolError('get_proposal', ['id' => $own['id']]);
        $this->token = $firstToken;
        $notMine = $this->toolError('get_proposal', ['id' => $theirs['id']]);
        $unknown = $this->toolError('get_proposal', ['id' => 'cs_01JFQC0N1CHT0000000000000Z']);

        self::assertSame('proposed', $sameAccount['status'], "Another of Anna's tokens sees it.");
        self::assertSame("No Proposal {$own['id']} of yours.", $foreign);
        self::assertSame("No Proposal {$theirs['id']} of yours.", $notMine, 'Another person\'s Proposal reads as if it did not exist.');
        self::assertSame('No Proposal cs_01JFQC0N1CHT0000000000000Z of yours.', $unknown);
        self::assertStringContainsString('cs_', $this->toolError('get_proposal', ['id' => 'pg_01JFQ9ABSCHN1TTE0000000000']));
    }

    public function testAProposeOnlyTokenNeitherSeesNorCallsPublishProposal(): void
    {
        $proposed = $this->propose('Unsere Backstube');
        $live = $this->livePage();

        $proposeOnly = $this->toolNames();
        $call = $this->mcp('tools/call', ['name' => 'publish_proposal', 'arguments' => ['id' => $proposed['id']]]);
        [$this->token] = $this->createToken(publish: true);
        $publishEnabled = $this->toolNames();

        self::assertSame(['get_site', 'get_page', 'get_schema', 'propose_change', 'get_proposal'], $proposeOnly);
        self::assertSame(['get_site', 'get_page', 'get_schema', 'propose_change', 'get_proposal', 'publish_proposal'], $publishEnabled);
        self::assertSame(['code' => -32602, 'message' => 'Unknown tool: publish_proposal'], $call['error'] ?? null);
        self::assertSame($live, $this->livePage());
        self::assertSame('proposed', $this->pendingSet($proposed['id'])['status']);
    }

    public function testAPublishEnabledTokenPublishesItsOwnProposalOnceAndTheLogNamesItAsApproving(): void
    {
        [$this->token, $this->tokenId] = $this->createToken(publish: true);
        $proposed = $this->propose('Unsere Backstube');

        $first = $this->tool('publish_proposal', ['id' => $proposed['id']]);
        $second = $this->tool('publish_proposal', ['id' => $proposed['id']]);

        self::assertSame('live', $first['status']);
        self::assertIsInt($first['seq']);
        self::assertSame($first, $second, 'A second call returns the same live entry.');
        self::assertSame($first, $this->tool('get_proposal', ['id' => $proposed['id']]));
        self::assertSame('Unsere Backstube', self::array(self::decode($this->livePage())['fields'])['title']);
        $entries = $this->logEntries($proposed['id']);
        self::assertCount(1, $entries, 'Published once.');
        self::assertSame(["mcp:$this->tokenId", "mcp:$this->tokenId", $first['seq']], [$entries[0]['author'], $entries[0]['approvedBy'] ?? null, $entries[0]['seq']]);
        self::assertSame([], $this->pendingIds());
    }

    public function testPublishProposalApprovesAScheduledProposalForItsTime(): void
    {
        [$this->token, $this->tokenId] = $this->createToken(publish: true);
        $id = self::str($this->tool('propose_change', ['note' => 'Neuer Titel', 'publishAt' => '2030-01-01T00:00:00+01:00', 'changes' => [
            ['op' => 'set', 'page' => 'backstube', 'field' => 'title', 'value' => 'Unsere Backstube'],
        ]])['id']);
        $live = $this->livePage();

        $approved = $this->tool('publish_proposal', ['id' => $id]);
        $again = $this->tool('publish_proposal', ['id' => $id]);

        self::assertSame(['approved', '2029-12-31T23:00:00Z', null], [$approved['status'], $approved['publishAt'], $approved['seq']]);
        self::assertSame($approved, $again);
        self::assertSame($live, $this->livePage(), 'Nothing goes live before its time.');
        self::assertSame(['approved', "mcp:$this->tokenId"], [$this->pendingSet($id)['status'], $this->pendingSet($id)['approvedBy'] ?? null]);

        [$exitCode, $stdout] = $this->leporello(['due'], env: ['LEPORELLO_TEST_NOW' => '2029-12-31T23:00:01Z']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame('live', $this->tool('get_proposal', ['id' => $id])['status']);
        self::assertSame("mcp:$this->tokenId", $this->logEntries($id)[0]['approvedBy'] ?? null);
    }

    public function testPublishProposalPublishesOnlyTheTokensOwnProposalsThatWaitForApproval(): void
    {
        $byProposeOnlyToken = $this->propose('Unsere Backstube');
        [$this->token] = $this->createToken(publish: true);
        $conflicted = $this->propose('Backstube am Hafen', 'Seite: Über uns');
        $this->editLive('title', 'Die Backstube am Hafen');
        $this->leporello(['publish', $conflicted['id']]);
        $live = $this->livePage();

        $other = $this->toolError('publish_proposal', ['id' => $byProposeOnlyToken['id']]);
        $conflict = $this->toolError('publish_proposal', ['id' => $conflicted['id']]);
        $unknown = $this->toolError('publish_proposal', ['id' => 'cs_01JFQC0N1CHT0000000000000Z']);

        self::assertStringContainsString('another of your Assistants', $other);
        self::assertStringContainsString('conflict', $conflict);
        self::assertSame('No Proposal cs_01JFQC0N1CHT0000000000000Z of yours.', $unknown);
        self::assertSame($live, $this->livePage(), 'Nothing went live.');
        self::assertSame(['proposed', 'conflicted'], [$this->pendingSet($byProposeOnlyToken['id'])['status'], $this->pendingSet($conflicted['id'])['status']]);
    }

    public function testAProposalThatCannotGoLiveStaysProposed(): void
    {
        [$this->token] = $this->createToken(publish: true);
        $proposed = $this->propose('Unsere Backstube');
        $before = $this->pendingSet($proposed['id']);
        // As if the Site's content moved to a format this release does not ship.
        file_put_contents("$this->site/content/.changes/format.json", '{"format": 99}');

        $error = $this->toolError('publish_proposal', ['id' => $proposed['id']]);

        self::assertSame('Nothing was published: Leporello was updated since it was proposed. Propose it again.', $error);
        self::assertSame($before, $this->pendingSet($proposed['id']), 'Still proposed, and not approved by the token.');
        self::assertSame([], $this->logEntries($proposed['id']));
    }

    /** @return array{id: string, reviewUrl: string, changes: list<mixed>} the result of a Proposal that sets the Backstube's title */
    private function propose(string $title, string $note = 'Neuer Titel'): array
    {
        $result = $this->tool('propose_change', ['note' => $note, 'changes' => [['op' => 'set', 'page' => 'backstube', 'field' => 'title', 'value' => $title]]]);
        $changes = self::array($result['changes']);

        return ['id' => self::str($result['id']), 'reviewUrl' => self::str($result['reviewUrl']), 'changes' => array_values($changes)];
    }

    /**
     * A token of another person's account. The panel can create no second account until #40, so the
     * test writes its record as `storage/tokens/` keeps it.
     */
    private function otherAccountsToken(): string
    {
        $secret = 'lep_' . str_repeat('O', 43);
        file_put_contents("$this->site/storage/tokens/" . hash('sha256', $secret) . '.json', (string) json_encode([
            'id' => 'tk_01JFQC00THER00000000000000', 'account' => 'us_01JFQC00THER00000000000000', 'name' => 'Ben', 'publish' => true,
            'createdAt' => '2026-12-21T09:00:00Z', 'revokedAt' => null,
        ]));

        return $secret;
    }

    /** @return list<string> the tool names `tools/list` shows the token, in order */
    private function toolNames(): array
    {
        $tools = self::array(self::array($this->mcp('tools/list')['result'] ?? null)['tools'] ?? null);

        return array_values(array_map(static fn (mixed $tool): string => self::str(self::array($tool)['name'] ?? null), $tools));
    }

    /** A hand edit of a top-level Field of the live Backstube page. */
    private function editLive(string $field, string $value): void
    {
        $file = "$this->site/content/backstube/page.json";
        $page = self::decode((string) file_get_contents($file));
        $page['fields'] = [$field => $value] + self::array($page['fields']);
        file_put_contents($file, (string) json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function livePage(): string
    {
        return (string) file_get_contents("$this->site/content/backstube/page.json");
    }

    /** @return array<mixed> */
    private function pendingSet(string $id): array
    {
        return self::decode((string) file_get_contents("$this->site/content/.changes/pending/$id.json"));
    }

    /** @return list<string> */
    private function pendingIds(): array
    {
        return array_map(static fn (string $file): string => basename($file, '.json'), glob("$this->site/content/.changes/pending/cs_*.json") ?: []);
    }

    /** @return list<array<mixed>> the log entries of the Change set $id */
    private function logEntries(string $id): array
    {
        $entries = array_map(static fn (string $file): array => self::decode((string) file_get_contents($file)), glob("$this->site/content/.changes/log/*/*.json") ?: []);

        return array_values(array_filter($entries, static fn (array $entry): bool => ($entry['id'] ?? null) === $id));
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
