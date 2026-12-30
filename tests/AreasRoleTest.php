<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: Rita only writes news. She does all of that alone, nothing else gives way to her, and an admin changes later what she may do. */
final class AreasRoleTest extends TestCase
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

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->openNewsRoom();
        $this->anna = $this->as['areas'];
    }

    public function testShePublishesAPieceOfNewsWithAPhotoAndTakesItAwayAgain(): void
    {
        $photo = $this->newPhoto('areas');
        $made = self::body($this->api('POST', 'pages', ['template' => 'neuigkeit', 'path' => 'sommerfest', 'fields' => ['title' => 'Sommerfest', 'foto' => $photo]]));
        $page = self::text($made, 'id');
        $changes = self::rows(self::rows([$made['changeSet']])[0]['changes'] ?? null);
        $saved = $this->api('PUT', "pages/$page/change-set", ['changeSet' => self::text($made, 'changeSet', 'id'), 'rev' => 1, 'changes' => [...$changes, ['page' => $photo, 'field' => 'alt', 'before' => null, 'after' => 'Kinder tanzen im Hof']]]);
        self::assertSame(200, $saved['status'], $saved['body']);

        $this->publishDraftOn($page, 2);
        self::assertStringContainsString('Sommerfest', $this->get('/sommerfest/')['body']);
        self::assertStringContainsString('Kinder tanzen im Hof', $this->read("media/$photo/media.json"));

        self::assertSame(200, $this->api('POST', "pages/$page/offline")['status']);
        self::assertSame(404, $this->get('/sommerfest/')['status']);
        self::assertSame(200, $this->api('GET', "pages/$page")['status'], 'It is hers while it is offline too.');

        $this->removes('areas', $page, 'sommerfest');
        self::assertContains($page, array_column(self::rows(self::body($this->api('GET', 'trash'))['trash']), 'record'));
        self::assertSame(200, $this->api('POST', "trash/$page", new \stdClass())['status']);
        self::assertSame(200, $this->api('GET', "pages/$page")['status']);
    }

    public function testAPhotoOnAPageOfNoAreaIsNotHersInHerOwnDraftEither(): void
    {
        $this->draftOn(self::OFEN, ['foto' => self::KURS_PHOTO]);

        $described = $this->api('PUT', 'pages/' . self::OFEN . '/change-set', ['rev' => 1, 'changes' => [['field' => 'foto', 'after' => self::KURS_PHOTO], ['page' => self::KURS_PHOTO, 'field' => 'alt', 'before' => 'Anna Möwe vor der Backstube', 'after' => 'Anders']]]);

        self::assertNotTheirs($described);
        $this->publishDraftOn(self::OFEN);
        $listed = array_column(self::rows(self::body($this->api('GET', 'media'))['media']), null, 'id');
        self::assertTrue($listed[self::KURS_PHOTO]['readOnly'] ?? null, 'She may show it.');
        self::assertArrayNotHasKey('readOnly', $listed[self::OFEN_PHOTO]);
    }

    public function testHerEntryGoesOnlineWithoutWhatSheWroteOnAPhotoThatIsElsewhereByNow(): void
    {
        $photo = $this->newPhoto('areas');
        $this->publishes('areas', self::OFEN, ['foto' => $photo]);
        $saved = $this->api('PUT', 'pages/' . self::OFEN . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Der neue Ofen'], ['page' => $photo, 'field' => 'caption', 'before' => null, 'after' => 'Von Rita']]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        $this->publishes('editor', self::KURS, ['bild' => $photo]);

        // Her draft still says it, so that the panel can show it to her, and what is no longer hers to say.
        $read = self::body($this->api('GET', 'pages/' . self::OFEN));
        $draft = $read['changeSet'] ?? null;
        self::assertIsArray($draft);
        self::assertSame([['title', 'caption'], [$photo]], [array_column(self::rows($draft['changes']), 'field'), $read['closed'] ?? null]);
        self::assertNotTheirs($this->api('POST', 'pages/' . self::OFEN . '/change-set/publish', ['changeSet' => $draft['id'], 'rev' => $draft['rev'], 'with' => $draft['with']]));

        // Discarded and taken back, it is whole again, and listed meanwhile among what she can have back.
        $discarded = $this->api('POST', 'pages/' . self::OFEN . '/change-set/discard', ['changeSet' => $draft['id'], 'rev' => $draft['rev'], 'with' => $draft['with']]);
        self::assertSame(200, $discarded['status'], $discarded['body']);
        self::assertStringContainsString('Der neue Ofen', $this->api('GET', 'trash')['body']);
        $back = $this->api('POST', 'pages/' . self::OFEN . '/change-set/restore', ['id' => $draft['id']]);
        self::assertSame(200, $back['status'], $back['body']);
        $draft = self::body($this->api('GET', 'pages/' . self::OFEN))['changeSet'] ?? null;
        self::assertIsArray($draft);
        self::assertSame(['title', 'caption'], array_column(self::rows($draft['changes']), 'field'));

        // As the panel saves once it has shown her the words.
        $saved = $this->api('PUT', 'pages/' . self::OFEN . '/change-set', ['changeSet' => $draft['id'], 'rev' => $draft['rev'], 'with' => $draft['with'], 'changes' => [['field' => 'title', 'after' => 'Der neue Ofen'], ['page' => $photo, 'field' => 'caption', 'before' => null, 'after' => null]]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        $now = self::body($saved)['changeSet'] ?? null;
        self::assertIsArray($now);
        self::assertIsInt($now['rev']);
        $this->publishDraftOn(self::OFEN, $now['rev']);
        self::assertSame(['Der neue Ofen', null], [self::text(self::decode($this->read('content/ofen/page.json')), 'fields', 'title'), $this->says($photo, 'caption')]);
    }

    public function testHerPhotoIsNoLongerHersOnceSomebodyPutsItElsewhere(): void
    {
        $photo = $this->newPhoto('areas');
        $this->being('editor', fn (): string => $this->draftOn(self::KURS, ['bild' => $photo]));

        self::assertNotTheirs($this->api('GET', "media/$photo"), 'In a colleague\'s draft.');

        $this->being('editor', fn (): string => $this->publishDraftOn(self::KURS));
        self::assertNotTheirs($this->api('POST', 'media/details', ['changes' => [['file' => $photo, 'field' => 'alt', 'before' => null, 'after' => 'Anders']]]));
        self::assertNotTheirs($this->api('POST', 'media/deletion', ['files' => [$photo]]));
    }

    public function testNothingOfAnotherPageComesAlongThroughOneOfHers(): void
    {
        $set = $this->being('editor', function (): string {
            $this->draftOn(self::KURS, ['title' => 'Kurs am Hafen']);

            return $this->publishDraftOn(self::KURS);
        });
        $order = $this->being('editor', function (): string {
            self::assertSame(200, $this->api('POST', 'pages/order', ['under' => null, 'pages' => $this->topPages()])['status']);

            return self::text(self::rows([$this->logEntry(2)])[0], 'id');
        });
        $live = $this->read(self::KURS_FILE);

        self::assertNotTheirs($this->api('POST', 'pages/' . self::OFEN . '/revert', ['id' => $order]), 'An order of Pages is undone through any Page.');
        self::assertSame(422, $this->api('POST', 'pages/' . self::OFEN . '/revert', ['id' => $set])['status']);
        self::assertSame(422, $this->api('PUT', 'pages/' . self::OFEN . '/change-set', ['rev' => 0, 'changes' => [['page' => self::KURS, 'field' => 'title', 'before' => 'Kurs am Hafen', 'after' => 'Anders']]])['status']);
        self::assertSame($live, $this->read(self::KURS_FILE));
        self::assertSame([], $this->pendingFiles());
    }

    public function testTheHistoryNamesOnlyWhoDidSomethingWithTheNews(): void
    {
        $this->being('admin', function (): void {
            $this->draftOn(self::KURS, ['title' => 'Kurs am Hafen']);
            $this->publishDraftOn(self::KURS);
        });
        $this->being('editor', function (): void {
            $this->draftOn(self::OFEN, ['title' => 'Der neue Ofen']);
            $this->publishDraftOn(self::OFEN);
        });

        $history = self::body($this->api('GET', 'history'));

        self::assertSame([['ben@backstube-moewe.test'], [self::OFEN], false], [array_column(self::rows($history['people']), 'name'), array_column(self::rows($history['history']), 'record'), $history['more']]);
        self::assertSame([], self::body($this->api('GET', 'history?record=' . self::KURS))['history']);
    }

    public function testHerAssistantMayDoWhatSheMay(): void
    {
        $rita = ['account' => $this->ids['areas'], 'email' => self::RITA, 'password' => self::THEIR_PASSWORD] + $this->anna;
        $this->token = $this->createToken(publish: true, as: $rita)[0];
        $set = static fn (string $page): array => ['note' => 'Neuer Titel', 'changes' => [['op' => 'set', 'page' => $page, 'field' => 'title', 'value' => 'Vom Assistenten']]];

        self::assertStringContainsString('neuigkeit', $this->toolError('propose_change', $set(self::KURS)));
        self::assertSame(str_replace('gibt-es-nicht', 'entwurf', $this->toolError('get_page', ['page' => 'gibt-es-nicht'])), $this->toolError('get_page', ['page' => 'entwurf']), 'It hears nothing of a Page that is not online.');
        self::assertSame([], $this->pendingFiles());
        $site = $this->tool('get_site', new \stdClass());
        self::assertSame([['neuigkeit'], false], [array_column(self::rows($site['templates']), 'name'), in_array(self::HIDDEN, array_column(self::rows($site['pages']), 'id'), true)]);

        $this->tool('publish_proposal', ['id' => $this->tool('propose_change', $set(self::OFEN))['id']]);
        self::assertStringContainsString('Vom Assistenten', $this->get('/ofen/')['body']);

        // What an Assistant of Ben's proposed, once he may no longer do it himself.
        $ben = ['account' => $this->ids['editor'], 'email' => self::BEN, 'password' => self::THEIR_PASSWORD] + $this->as['editor'];
        $this->token = $this->createToken(publish: true, as: $ben)[0];
        $proposal = $this->tool('propose_change', $set(self::KURS))['id'];
        $this->become($this->ids['editor'], 'areas');
        self::assertStringContainsString('Nothing was changed', $this->toolError('publish_proposal', ['id' => $proposal]));
        self::assertSame('Brotbackkurs', $this->live('title'));
    }

    public function testTheWebsiteOffersHerToEditOnlyWhatIsHers(): void
    {
        $on = fn (string $mark, string $path): bool => str_contains($this->get($path, ['Cookie' => $mark])['body'], 'Seite bearbeiten');
        [$hers, $his] = [$this->editMark('areas'), $this->editMark('editor')];

        self::assertSame([true, false], [$on($hers, '/ofen/'), $on($hers, '/termine/brotbackkurs/')]);
        self::assertSame([true, true], [$on($his, '/ofen/'), $on($his, '/termine/brotbackkurs/')]);
    }

    public function testSomeoneWhoMayLessFromNowOnLeavesTheirDraftToTheOthers(): void
    {
        $draft = $this->being('editor', fn (): string => $this->draftOn(self::KURS, ['title' => 'Kurs am Hafen']));

        $entry = $this->become($this->ids['editor'], 'areas');

        self::assertSame('areas', $entry['role']);
        $this->being('editor', function (): void {
            self::assertNotTheirs($this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 1, 'changes' => []]), 'The tab they have open.');
            self::assertSame([], self::body($this->api('GET', 'pages'))['drafts']);
            self::assertSame(['anna@backstube-moewe.test'], self::body($this->api('GET', 'session'))['ask'] ?? null);
        });
        $this->being('admin', function () use ($draft): void {
            self::assertSame(200, $this->api('POST', "drafts/$draft/take")['status']);
            $this->publishDraftOn(self::KURS);
        });
        self::assertSame('Kurs am Hafen', $this->live('title'));

        $this->become($this->ids['editor'], 'editor');
        self::assertSame(200, $this->being('editor', fn (): int => $this->api('GET', 'pages/' . self::KURS)['status']));
    }

    public function testWhoLooksAfterTheAccountsFromNowOnNeedsASecondFactorFirst(): void
    {
        $this->become($this->ids['areas'], 'admin');

        self::assertSame([403, 'enrol'], [($answer = $this->api('GET', 'pages'))['status'], self::body($answer)['code'] ?? null]);
        self::assertSame('enrol', self::body($this->api('GET', 'session'))['stage'] ?? null, 'The session goes on where it needs to.');
    }

    public function testSomebodyAlwaysLooksAfterTheAccounts(): void
    {
        self::assertSame(409, $this->being('admin', fn (): int => $this->api('PUT', "accounts/{$this->ids['admin']}/role", ['role' => 'editor'])['status']));
        self::assertSame(400, $this->being('admin', fn (): int => $this->api('PUT', "accounts/{$this->ids['editor']}/role", ['role' => 'chefin'])['status']));
        self::assertSame(403, $this->being('editor', fn (): int => $this->api('PUT', "accounts/{$this->ids['areas']}/role", ['role' => 'admin'])['status']));
    }

    public function testASiteWithoutAreasHasNoSuchRole(): void
    {
        $schema = $this->release() . '/site/schema.php';
        file_put_contents($schema, str_replace("->area('Neues', new: 'Neue Nachricht', icon: 'news')", '', (string) file_get_contents($schema)));

        self::assertSame(400, $this->being('admin', fn (): int => $this->api('POST', 'accounts', ['email' => 'neu@backstube-moewe.test', 'role' => 'areas'])['status']));
        self::assertNotTheirs($this->api('GET', 'pages/' . self::OFEN), 'Whoever had it may change nothing now.');
    }

    public function testTheConsoleInvitesSomeoneForTheAreasToo(): void
    {
        [$exitCode, $stdout] = $this->leporello(['user:create', '--areas', 'ole@backstube-moewe.test']);
        self::assertSame(0, $exitCode, $stdout);
        $made = self::decode($stdout);
        self::assertSame(['areas', 'invited'], [self::text($made, 'account', 'role'), self::text($made, 'account', 'status')]);
        self::assertSame(1, preg_match('~\Ahttps://[^/]+/panel/#/willkommen/([A-Za-z0-9_-]{43})\z~', self::text($made, 'link'), $link));

        $in = $this->request('POST', '/panel/api/password', ['Content-Type' => 'application/json'], (string) json_encode(['token' => $link[1] ?? '', 'password' => self::THEIR_PASSWORD]));

        self::assertSame([200, 'areas'], [$in['status'], self::text(self::decode($in['body']), 'account', 'role')]);
    }

    /** @return list<string> the Pages at the top that take a place, in another order than now */
    private function topPages(): array
    {
        $top = array_filter(self::rows(self::body($this->api('GET', 'pages'))['pages']), static fn (array $page): bool => is_string($page['path']) && !str_contains($page['path'], '/') && $page['path'] !== 'home' && $page['template'] !== 'neuigkeit');

        return array_reverse(array_values(array_filter(array_column($top, 'id'), is_string(...))));
    }

    /**
     * The cookie a login leaves for the whole Site.
     *
     * @param 'admin'|'editor'|'areas' $role
     */
    private function editMark(string $role): string
    {
        return $this->being($role, fn (): string => explode(';', $this->request('GET', '/panel/api/session', ['Cookie' => $this->anna['cookie']])['headers']['set-cookie'] ?? '')[0]);
    }
}
