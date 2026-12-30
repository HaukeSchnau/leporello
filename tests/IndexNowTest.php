<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: the search engines hear which addresses a Publish changed, from a Site whose config names an IndexNow key. */
final class IndexNowTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use PanelClient;
    use SiteConfig;
    use ClientMetadataHosts;

    private const string KEY = 'a1b2c3d4e5f60718';
    private const string ORIGIN = 'https://backstube-moewe.test';

    public function testAPublishTellsTheAddressAndTheKeyIsServed(): void
    {
        $this->takePart();

        $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen']);

        self::assertSame([[
            'url' => 'https://api.indexnow.org/indexnow',
            'body' => ['host' => 'backstube-moewe.test', 'key' => self::KEY, 'keyLocation' => self::ORIGIN . '/' . self::KEY . '.txt', 'urlList' => [self::ORIGIN . '/termine/brotbackkurs/']],
        ]], $this->told(1));
        $key = $this->get('/' . self::KEY . '.txt');
        self::assertSame([200, self::KEY, 'text/plain; charset=utf-8'], [$key['status'], $key['body'], $key['headers']['content-type']]);
        self::assertSame(404, $this->get('/a1b2c3d4e5f60719.txt')['status']);
    }

    public function testAMoveADraftAndADeletionNameTheAddressesThatWentAndNoneThatNeverWas(): void
    {
        $this->takePart();

        // Both the old address and the new one, as they answer differently now.
        $this->publishAsAnna(['$path' => 'termine/sauerteigkurs']);
        self::assertSame(['/termine/brotbackkurs/', '/termine/sauerteigkurs/'], $this->paths(1));

        $this->publishAsAnna(['$status' => 'draft']);
        self::assertSame(['/termine/sauerteigkurs/'], $this->paths(2));

        // A draft's own address stays unknown: the next message is about something else.
        $this->publishAsAnna(['title' => 'Kurs im Entwurf', '$path' => 'termine/geheim']);
        $this->publishAsAnna(['$status' => 'listed']);
        self::assertSame(['/termine/geheim/'], $this->paths(3));

        // Nor does anyone hear of a Page that is only for whoever has its link.
        $this->publishAsAnna(['$status' => 'unlisted']);
        $this->publishAsAnna(['title' => 'Kurs für Eingeladene', '$path' => 'termine/nur-mit-link']);
        $this->publishAsAnna(['$status' => 'draft']);
        $this->publishAsAnna(['$path' => 'termine/geheim']);
        $this->publishAsAnna(['$status' => 'listed']);
        self::assertSame(['/termine/geheim/'], $this->paths(4));

        $this->publishAsAnna(['$path' => null, '$page' => null]);
        self::assertSame(['/termine/geheim/'], $this->paths(5));
    }

    public function testAPublishFromTheCliIsToldWithTheNextRequest(): void
    {
        $this->takePart();

        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Brotbackkurs für alle']]);
        self::assertFileDoesNotExist($this->metadataFolder() . '/posts.jsonl');
        self::assertSame(200, $this->get('/kontakt/')['status']);

        self::assertSame(['/termine/brotbackkurs/'], $this->paths(1));
        // Told once: the next message is about the next change alone.
        $this->get('/');
        $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen']);
        self::assertSame(['/termine/brotbackkurs/'], $this->paths(2));
    }

    public function testAPublishGoesLiveWhileNoSearchEngineAnswers(): void
    {
        $this->takePart();
        self::assertNotNull($this->metadataHosts);
        proc_terminate($this->metadataHosts, 9);
        proc_close($this->metadataHosts);
        $this->metadataHosts = null;

        $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen']);

        self::assertSame('Brotbackkurs am Hafen', $this->live('title'));
        self::assertStringContainsString('the search engines did not hear what changed', $this->serverLog());
    }

    public function testASiteWithoutAKeyTellsNobody(): void
    {
        $this->serveClientMetadata();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();

        $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen']);
        self::assertSame(404, $this->get('/.txt')['status']);

        self::assertSame(0, $this->outboundConnections());
        self::assertDirectoryDoesNotExist("$this->site/storage/indexnow");
    }

    private function takePart(): void
    {
        $this->configure(['indexNow' => self::KEY]);
        $this->serveClientMetadata();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    /**
     * Waits until the engines got $count messages.
     *
     * @return list<array<mixed>> each message's URL and body
     */
    private function told(int $count): array
    {
        $deadline = microtime(true) + 30;
        do {
            usleep(20_000);
            $lines = @file($this->metadataFolder() . '/posts.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
        } while (count($lines) < $count && microtime(true) < $deadline);
        self::assertCount($count, $lines, $this->serverLog());

        return array_map(self::decode(...), $lines);
    }

    /** @return list<string> the paths the newest of $count messages names, sorted */
    private function paths(int $count): array
    {
        $body = $this->told($count)[$count - 1]['body'] ?? null;
        self::assertIsArray($body);
        self::assertIsArray($body['urlList']);
        $paths = array_map(static fn (mixed $url): string => is_string($url) && str_starts_with($url, self::ORIGIN) ? substr($url, strlen(self::ORIGIN)) : self::fail('No address of the Site.'), $body['urlList']);
        sort($paths);

        return $paths;
    }
}
