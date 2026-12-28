<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: the link targets `check` accepts in Link Fields and rich text links. */
final class LinkTargetsTest extends TestCase
{
    use FixtureSite;

    private const string PAGE = 'content/termine/brotbackkurs/page.json';
    private const string ALLOWED = 'only http, https, mailto and tel links, or a pg_ or md_ ID with an optional #fragment, are allowed, got ';

    public function testTelLinksAndPageOrMediaIdsWithOrWithoutAFragmentPass(): void
    {
        $this->writeLinks('pg_01JFQ9H0ME0000000000000000#oeffnungszeiten', [
            'tel:+49-4298-123456',
            'tel:04298.123456',
            'pg_01JFQ9NEWS0000000000000000',
            'pg_01JFQ9NEWS0000000000000000#sorten',
            'md_01JFQD00000000000000000000',
            'md_01JFQD00000000000000000000#page=2',
        ]);

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame([], self::decode($stdout)['content']);
        self::assertSame(0, $exitCode);
    }

    public function testTheArticleWithEveryNodeMarkLinkTargetAndEmbedIsClean(): void
    {
        mkdir("$this->site/content/aktuelles");
        copy(__DIR__ . '/fixtures/artikel.page.json', "$this->site/content/aktuelles/page.json");

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame([], self::decode($stdout)['content']);
        self::assertSame(0, $exitCode);
    }

    public function testOtherTargetsAreReportedByTheirFieldPath(): void
    {
        $bad = [
            'tel:',
            'tel:Anna',
            'tel:+49 4298',
            'pg_kaputt',
            'pg_01jfq9news0000000000000000',
            'pg_01JFQ9NEWS0000000000000000#zwei teile',
            'pg_01JFQ9NEWS0000000000000000#',
            'se_01JFQA0TXT0000000000000000',
            '#sorten',
            'data:text/html,<b>x</b>',
            'JAVASCRIPT:alert(1)',
        ];
        $this->writeLinks('md_01JFQD00000000000000000000#"><script>', $bad);

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        $problems = [];
        foreach ($bad as $i => $href) {
            $problems[] = $this->problem('teaser', "content[0].content[$i].marks[0]: " . self::ALLOWED . json_encode($href, JSON_UNESCAPED_SLASHES));
        }
        $problems[] = $this->problem('anmeldung', self::ALLOWED . '"md_01JFQD00000000000000000000#\"><script>"');
        self::assertSame($problems, self::decode($stdout)['content']);
    }

    public function testAFieldForAWebsiteTakesNoOtherTarget(): void
    {
        $schema = "$this->site/site/schema.php";
        file_put_contents($schema, str_replace("Link::make('anmeldung', 'Anmeldung')", "Link::make('anmeldung', 'Anmeldung')->website()", (string) file_get_contents($schema), $count));
        self::assertSame(1, $count);

        foreach (['https://example.org/kurse' => true, 'http://example.org' => true, 'mailto:kurse@example.org' => false, 'tel:04298123456' => false, 'pg_01JFQ9H0ME0000000000000000' => false] as $href => $isFine) {
            $this->writeLinks($href, ['https://example.org']);
            [, $stdout] = $this->leporello(['check']);
            $problem = $this->problem('anmeldung', 'only the http or https address of a website is allowed here, got ' . json_encode($href, JSON_UNESCAPED_SLASHES));
            self::assertSame($isFine ? [] : [$problem], self::decode($stdout)['content'], $href);
        }
    }

    /** @param list<string> $hrefs one rich text link each, in the termin's teaser */
    private function writeLinks(string $anmeldung, array $hrefs): void
    {
        $page = self::decode($this->read(self::PAGE));
        self::assertIsArray($page['fields']);
        $page['fields']['anmeldung'] = $anmeldung;
        $page['fields']['teaser'] = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => array_map(
            static fn (string $href): array => ['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]], 'text' => 'x'],
            $hrefs,
        )]]];
        file_put_contents("$this->site/" . self::PAGE, json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @return array{file: string, page: string, field: string, message: string} */
    private function problem(string $field, string $message): array
    {
        return ['file' => self::PAGE, 'page' => 'pg_01JFQ9BR0T0000000000000000', 'field' => $field, 'message' => $message];
    }
}
