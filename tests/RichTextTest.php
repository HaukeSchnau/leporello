<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: rich text and its Embeds, rendered from the stored document over HTTP. The article at
 * `/aktuelles/` holds every node, mark, link target and Embed the fixture Schema allows.
 */
final class RichTextTest extends TestCase
{
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string PAGE = 'content/aktuelles/page.json';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        mkdir("$this->site/content/aktuelles");
        copy(__DIR__ . '/fixtures/artikel.page.json', "$this->site/" . self::PAGE);
    }

    public function testNodesMarksAndLinksRenderAsHtml(): void
    {
        $body = $this->get('/aktuelles/')['body'];

        self::assertStringContainsString(
            '<h2>Dinkelbrot</h2>'
            . '<p>Ab Montag <strong>frisch</strong> und <em>warm</em>, <strong><em>jeden Tag</em></strong>. '
            . '<a href="https://example.org/dinkel?sorte=1&amp;gross=ja">Mehr</a></p>'
            . '<h3>Sorten</h3>'
            . '<ul><li><p>Dinkel</p></li><li><p>Roggen</p></li></ul>'
            . '<ol start="3"><li><p>Teig</p></li><li><p>Ofen</p></li></ol>',
            $body,
        );
    }

    public function testEachEmbedRendersThroughItsTemplate(): void
    {
        $body = $this->get('/aktuelles/')['body'];

        self::assertStringContainsString(
            '<aside class="hinweis"><p data-field="text/em_01JFQC00000000000000000001/text">Montags geschlossen</p> <a href="/">Mehr dazu</a></aside>',
            $body,
        );
        self::assertStringContainsString(
            '<figure class="bild" data-field="text/em_01JFQC00000000000000000002/bild"><img src="/media/md_01JFQB00000000000000000000/" alt="Dinkelbrot &amp; Roggenbrot"></figure>',
            $body,
        );
        self::assertStringContainsString('<a class="knopf" href="/termine/brotbackkurs/">Jetzt anmelden</a>', $body);
        self::assertStringContainsString('<a class="download" href="/media/md_01JFQD00000000000000000000/" download>Preisliste (PDF)</a>', $body);
    }

    public function testTelLinksAndInternalReferencesRenderAsTheTargetsCurrentUrl(): void
    {
        $links = '<p><a href="tel:+49-4298-123456">Anrufen</a>, <a href="%s">zum Kurs</a> oder die '
            . '<a href="/media/md_01JFQD00000000000000000000/">Preisliste</a>.</p>';
        self::assertStringContainsString(sprintf($links, '/termine/brotbackkurs/#anmeldung'), $this->get('/aktuelles/')['body']);

        rename("$this->site/content/termine/brotbackkurs", "$this->site/content/termine/brotkurs");

        $body = $this->get('/aktuelles/')['body'];
        self::assertStringContainsString(sprintf($links, '/termine/brotkurs/#anmeldung'), $body);
        self::assertStringContainsString('<a class="knopf" href="/termine/brotkurs/">Jetzt anmelden</a>', $body);
    }

    public function testAReferenceToAPageThatIsNotPublicRendersItsTextOnly(): void
    {
        $course = 'content/termine/brotbackkurs/page.json';
        file_put_contents("$this->site/$course", str_replace('"status": "listed"', '"status": "draft"', $this->read($course)));

        self::assertStringContainsString('<p><a href="tel:+49-4298-123456">Anrufen</a>, zum Kurs oder die', $this->get('/aktuelles/')['body']);
    }

    public function testMarkupInTextIsEscapedAndNothingExecutableRenders(): void
    {
        $text = static fn (string $text, mixed ...$marks): array => ['type' => 'text', 'marks' => $marks, 'text' => $text];
        $link = static fn (string $href): array => ['type' => 'link', 'attrs' => ['href' => $href]];
        $this->writeText([
            ['type' => 'paragraph', 'content' => [$text('<script>alert(1)</script> & <img src=x onerror=alert(2)>')]],
            ['type' => 'html', 'attrs' => ['html' => '<script>alert(3)</script>']],
            ['type' => 'script', 'content' => [$text('alert(4)')]],
            ['type' => 'paragraph', 'content' => [
                $text('a', $link('javascript:alert(5)')),
                $text('b', $link('JaVaScRiPt:alert(6)')),
                $text('c', $link(' javascript:alert(7)')),
                $text('d', $link("java\tscript:alert(8)")),
                $text('e', $link('data:text/html;base64,PHNjcmlwdD5hbGVydCg5KTwvc2NyaXB0Pg==')),
                $text('f', $link('//example.org/x')),
                $text('g', ['type' => 'link', 'attrs' => ['href' => 'https://example.org/"onmouseover="alert(10)', 'onclick' => 'alert(11)']]),
                $text('h', ['type' => 'script'], ['type' => 'bold', 'attrs' => ['onclick' => 'alert(12)']]),
            ]],
            ['type' => 'heading', 'attrs' => ['level' => '2 onclick=alert(13)'], 'content' => [$text('i')]],
            ['type' => 'orderedList', 'attrs' => ['start' => '1" onclick="alert(14)'], 'content' => [
                ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [$text('j')]]]],
                ['type' => 'paragraph', 'content' => [$text('<b>k</b>')]],
            ]],
            ['type' => 'embed', 'attrs' => ['id' => 'em_01JFQC00000000000000000009', 'type' => '../templates/seite', 'fields' => []]],
            ['type' => 'embed', 'attrs' => ['id' => 'em_01JFQC0000000000000000000A', 'type' => 'zitat', 'fields' => ['text' => 'alert(15)']]],
        ]);

        $response = $this->get('/aktuelles/');

        self::assertSame(200, $response['status']);
        self::assertStringContainsString(
            '<div data-field="text">'
            . '<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp; &lt;img src=x onerror=alert(2)&gt;</p>'
            . '<p>abcdef<a href="https://example.org/&quot;onmouseover=&quot;alert(10)">g</a><strong>h</strong></p>'
            . '<p>i</p>'
            . '<ol><li><p>j</p></li></ol>'
            . '</div>',
            $response['body'],
        );
    }

    /** @param list<array<string, mixed>> $content the rich text document's blocks, written past validation */
    private function writeText(array $content): void
    {
        $page = self::decode($this->read(self::PAGE));
        self::assertIsArray($page['fields']);
        $page['fields']['text'] = ['type' => 'doc', 'content' => $content];
        file_put_contents("$this->site/" . self::PAGE, json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
