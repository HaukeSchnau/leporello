<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: "Seite löschen" deletes a Page at once, and what the person had begun on it comes back with it. */
final class PageDeletionTest extends TestCase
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
    private const string BROT = 'md_01JFQB00000000000000000000';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
    }

    public function testAPageIsGoneAtOnceAndLiesInTheTrash(): void
    {
        $answer = $this->delete(self::KONTAKT);

        self::assertSame([200, 'live'], [$answer['status'], self::decode($answer['body'])['result']], $answer['body']);
        self::assertSame(410, $this->get('/kontakt/')['status']);
        self::assertSame([self::KONTAKT], array_column(self::array($this->trash()['trash']), 'record'));

        self::assertSame(200, $this->api('POST', 'trash/' . self::KONTAKT, (object) [])['status']);
        self::assertSame(200, $this->get('/kontakt/')['status']);
    }

    public function testThePersonsDraftGoesWithThePageAndComesBackAfterIt(): void
    {
        $this->save(0, [['field' => 'title', 'after' => 'Anfahrt']]);

        $draft = self::decode($this->delete(self::KONTAKT)['body'])['draft'];

        self::assertIsString($draft);
        self::assertSame([$draft], array_column(self::array($this->trash()['drafts']), 'id'));
        $this->api('POST', 'trash/' . self::KONTAKT, (object) []);
        $back = $this->api('POST', 'pages/' . self::KONTAKT . '/change-set/restore', ['id' => $draft]);
        self::assertSame(200, $back['status'], $back['body']);
        $set = self::array($this->page()['changeSet']);
        self::assertSame([['field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt']], $set['changes']);
        self::assertSame([], $set['moved']);
    }

    public function testAPageWithOthersBelowItTheStartPageAndOneThatIsGoneAreNotDeleted(): void
    {
        $head = count(glob("$this->site/content/.changes/log/*/*.json") ?: []);

        foreach ([self::HOME => 409, self::TERMINE => 409, 'pg_01JFQ9NE000000000000000000' => 404] as $page => $status) {
            $answer = $this->delete($page);
            self::assertSame($status, $answer['status'], $answer['body']);
            self::assertStringContainsString('Seite', self::string(self::decode($answer['body'])['error']));
        }
        self::assertSame([200, 200], [$this->get('/')['status'], $this->get('/termine/')['status']]);
        self::assertCount($head, glob("$this->site/content/.changes/log/*/*.json") ?: []);
        self::assertSame([], glob("$this->site/content/.changes/pending/*.json"), 'Nothing is left waiting for a decision.');
    }

    public function testAFileAnotherPageShowsKeepsThePage(): void
    {
        $this->save(0, [['field' => 'title', 'after' => 'Anfahrt']]);

        $answer = $this->api('POST', 'pages/' . self::KONTAKT . '/delete', ['files' => [self::BROT]]);

        self::assertSame(422, $answer['status'], $answer['body']);
        self::assertSame(200, $this->get('/kontakt/')['status']);
        self::assertNotNull($this->page()['changeSet'], 'The draft stays with its Page.');
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function delete(string $page): array
    {
        return $this->api('POST', "pages/$page/delete", (object) []);
    }

    /** @return array<mixed> */
    private function trash(): array
    {
        return self::decode($this->api('GET', 'trash')['body']);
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

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
