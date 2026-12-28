<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: "Entwurf verwerfen" drops a draft, and its author has it back whole for as long as its record stays. */
final class DiscardedDraftTest extends TestCase
{
    use EditingTab;
    use FirstAdmin;
    use McpCalls;
    use SecondFactorLogin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
    }

    public function testADraftIsGoneAndComesBackAsItWas(): void
    {
        $this->save(self::KONTAKT, 0, [['field' => 'title', 'after' => 'Anfahrt']]);

        $id = $this->discard(self::KONTAKT, 1);

        self::assertNull($this->page(self::KONTAKT)['changeSet']);
        self::assertSame([], $this->pages()['discarded'], 'The notice about drafts nobody touched for 90 days is not about this one.');
        self::assertSame(200, $this->restore(self::KONTAKT, $id)['status']);
        $set = self::array($this->page(self::KONTAKT)['changeSet']);
        self::assertSame([$id, 2, [['field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt']]], [$set['id'], $set['rev'], $set['changes']]);
        self::assertSame(200, $this->api('POST', 'pages/' . self::KONTAKT . '/change-set/publish', ['rev' => 2])['status']);
        self::assertStringContainsString('Anfahrt', $this->get('/kontakt/')['body']);
    }

    public function testANewPageComesBackToo(): void
    {
        $created = self::decode($this->api('POST', 'pages', ['template' => 'seite', 'path' => 'hoffest', 'fields' => ['title' => 'Hoffest']])['body']);
        $page = self::str($created['id']);

        $id = $this->discard($page, 1);

        self::assertNotContains($page, array_column(self::array($this->pages()['pages']), 'id'));
        self::assertSame(404, $this->api('GET', "pages/$page")['status']);
        self::assertSame(200, $this->restore($page, $id)['status']);
        self::assertSame('Hoffest', self::array(self::array($this->page($page)['page'])['fields'])['title']);
    }

    public function testItIsInTheTrashOfWhoeverDiscardedItUntilTheyTakeItBack(): void
    {
        $this->save(self::KONTAKT, 0, [['field' => 'title', 'after' => 'Anfahrt']]);
        $id = $this->discard(self::KONTAKT, 1);

        $trash = self::decode($this->api('GET', 'trash')['body']);

        self::assertSame([], $trash['trash']);
        $draft = self::array(self::array($trash['drafts'])[0]);
        self::assertSame([$id, self::KONTAKT, 'Kontakt', ['Titel: „Anfahrt“ statt „Kontakt“']], [$draft['id'], $draft['record'], $draft['title'], $draft['what']]);
        self::assertSame(200, $this->restore(self::KONTAKT, $id)['status']);
        self::assertSame([], self::decode($this->api('GET', 'trash')['body'])['drafts']);
    }

    public function testADraftSavedElsewhereSinceStays(): void
    {
        $this->save(self::KONTAKT, 0, [['field' => 'title', 'after' => 'Anfahrt']]);
        $this->save(self::KONTAKT, 1, [['field' => 'title', 'after' => 'Anfahrt und Zeiten']]);

        $answer = $this->api('POST', 'pages/' . self::KONTAKT . '/change-set/discard', ['rev' => 1]);

        self::assertSame([409, 'stale'], [$answer['status'], self::decode($answer['body'])['code']]);
        self::assertNotNull($this->page(self::KONTAKT)['changeSet']);
    }

    public function testADraftBegunSinceIsNotReplaced(): void
    {
        $this->save(self::KONTAKT, 0, [['field' => 'title', 'after' => 'Anfahrt']]);
        $id = $this->discard(self::KONTAKT, 1);
        $this->save(self::KONTAKT, 0, [['field' => 'title', 'after' => 'Wegbeschreibung']]);

        $answer = $this->restore(self::KONTAKT, $id);

        self::assertSame([409, 'draftExists'], [$answer['status'], self::decode($answer['body'])['code']]);
        self::assertSame('Wegbeschreibung', self::array(self::array(self::array($this->page(self::KONTAKT)['changeSet'])['changes'])[0])['after']);
    }

    public function testNobodyElseGetsItAndItGoesAfterThirtyDays(): void
    {
        $this->save(self::KONTAKT, 0, [['field' => 'title', 'after' => 'Anfahrt']]);
        $id = $this->discard(self::KONTAKT, 1);
        $file = "$this->site/content/.changes/pending/$id.json";
        $json = (string) file_get_contents($file);

        file_put_contents($file, preg_replace('/"author": "[^"]+"/', '"author": "user:us_01JFQ9BEN00000000000000000"', $json));
        self::assertSame(404, $this->restore(self::KONTAKT, $id)['status']);

        file_put_contents($file, preg_replace('/"rejectedAt": "[^"]+"/', '"rejectedAt": "' . gmdate('Y-m-d\TH:i:s\Z', time() - 31 * 86400) . '"', $json));
        $this->pages();
        self::assertFileDoesNotExist($file);
        self::assertSame(404, $this->restore(self::KONTAKT, $id)['status']);
    }

    /** @param list<array<string, mixed>> $changes */
    private function save(string $page, int $rev, array $changes): void
    {
        $answer = $this->api('PUT', "pages/$page/change-set", ['rev' => $rev, 'changes' => $changes]);
        self::assertSame(200, $answer['status'], $answer['body']);
    }

    private function discard(string $page, int $rev): string
    {
        $answer = $this->api('POST', "pages/$page/change-set/discard", ['rev' => $rev]);
        self::assertSame(200, $answer['status'], $answer['body']);

        return self::str(self::decode($answer['body'])['id']);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function restore(string $page, string $id): array
    {
        return $this->api('POST', "pages/$page/change-set/restore", ['id' => $id]);
    }

    /** @return array<mixed> */
    private function page(string $page): array
    {
        return self::decode($this->api('GET', "pages/$page")['body']);
    }

    /** @return array<mixed> */
    private function pages(): array
    {
        return self::decode($this->api('GET', 'pages')['body']);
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
