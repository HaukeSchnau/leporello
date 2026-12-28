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
    private const string IMAGE = 'md_01JFQB00000000000000000000';
    private const string PDF = 'md_01JFQD00000000000000000000';

    /** The URL of each media file the article references, by its fixture. */
    private string $image;
    private string $pdf;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        mkdir("$this->site/content/aktuelles");
        copy(__DIR__ . '/fixtures/artikel.page.json', "$this->site/" . self::PAGE);
        $this->image = $this->plantMedia(self::IMAGE, 'foto.jpg', ['type' => 'image/jpeg', 'width' => 12, 'height' => 8]);
        $this->pdf = $this->plantMedia(self::PDF, 'flyer.pdf', ['type' => 'application/pdf']);
    }

    public function testNodesMarksAndLinksRenderAsHtml(): void
    {
        $body = $this->get('/aktuelles/')['body'];

        self::assertStringContainsString(
            '<h2 id="dinkelbrot">Dinkelbrot</h2>'
            . '<p>Ab Montag <strong>frisch</strong> und <em>warm</em>, <strong><em>jeden Tag</em></strong>. '
            . '<a href="https://example.org/dinkel?sorte=1&amp;gross=ja">Mehr</a></p>'
            . '<h3 id="sorten">Sorten</h3>'
            . '<ul><li><p>Dinkel</p></li><li><p>Roggen</p></li></ul>'
            . '<ol start="3"><li><p>Teig</p></li><li><p>Ofen</p></li></ol>',
            $body,
        );
    }

    public function testALineBreakInsideAParagraphKeepsItsMarks(): void
    {
        $this->writeText([['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => "Backstube Möwe\nHafenstraße 12 & 14\n"],
            ['type' => 'text', 'marks' => [['type' => 'bold']], 'text' => "25980\nSylt"],
        ]]]);

        self::assertStringContainsString('<p>Backstube Möwe<br>Hafenstraße 12 &amp; 14<br><strong>25980<br>Sylt</strong></p>', $this->get('/aktuelles/')['body']);
    }

    public function testEachEmbedRendersThroughItsTemplate(): void
    {
        $body = $this->get('/aktuelles/')['body'];

        self::assertStringContainsString(
            '<aside class="hinweis"><p data-field="text/em_01JFQC00000000000000000001/text">Montags geschlossen</p> <a href="/">Mehr dazu</a></aside>',
            $body,
        );
        self::assertStringContainsString(
            '<figure class="bild" data-field="text/em_01JFQC00000000000000000002/bild"><img src="' . $this->image . '" alt="Dinkelbrot &amp; Roggenbrot"></figure>',
            $body,
        );
        self::assertStringContainsString('<a class="knopf" href="/termine/brotbackkurs/">Jetzt anmelden</a>', $body);
        self::assertStringContainsString('<a class="download" href="' . $this->pdf . '" download>Preisliste (PDF)</a>', $body);
    }

    public function testTelLinksAndInternalReferencesRenderAsTheTargetsCurrentUrl(): void
    {
        $links = '<p><a href="tel:+49-4298-123456">Anrufen</a>, <a href="%s">zum Kurs</a> oder die '
            . '<a href="' . $this->pdf . '">Preisliste</a>.</p>';
        self::assertStringContainsString(sprintf($links, '/termine/brotbackkurs/#anmeldung'), $this->get('/aktuelles/')['body']);

        rename("$this->site/content/termine/brotbackkurs", "$this->site/content/termine/brotkurs");

        $body = $this->get('/aktuelles/')['body'];
        self::assertStringContainsString(sprintf($links, '/termine/brotkurs/#anmeldung'), $body);
        self::assertStringContainsString('<a class="knopf" href="/termine/brotkurs/">Jetzt anmelden</a>', $body);
    }

    public function testEnglishRichTextLinksAPageToItsEnglishUrlAndAMediaFileToItsCurrentVersion(): void
    {
        $termine = 'pg_01JFQ9TERM0000000000000000';
        $kurs = 'pg_01JFQ9BR0T0000000000000000';
        $link = static fn (string $text, string $href): array => ['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]], 'text' => $text];
        $text = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [$link('Bread class', "$kurs#anmeldung"), ['type' => 'text', 'text' => ', '], $link('price list', self::PDF)]],
            ['type' => 'embed', 'attrs' => ['id' => 'em_01JFQC00000000000000000002', 'type' => 'bild', 'fields' => ['bild' => self::IMAGE, 'alt' => 'Spelt bread']]],
        ]];
        $translation = static fn (mixed $value, mixed $german): array => [
            'value' => $value,
            'source' => substr(hash('sha256', json_encode($german, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16),
        ];
        $article = self::decode($this->read(self::PAGE));
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
        @mkdir("$this->site/content/.changes/pending", 0777, true);
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => [
                ['page' => $termine, 'field' => '$slug', 'lang' => 'en', 'before' => null, 'after' => $translation('events', 'termine')],
                ['page' => $kurs, 'field' => '$slug', 'lang' => 'en', 'before' => null, 'after' => $translation('bread-class', 'brotbackkurs')],
                ['page' => 'pg_01JFQ9NEWS0000000000000000', 'field' => 'text', 'lang' => 'en', 'before' => null, 'after' => $translation($text, self::at($article, 'fields', 'text'))],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);

        $english = $this->get('/en/aktuelles/');

        self::assertSame(200, $english['status']);
        self::assertStringContainsString('<p><a href="/en/events/bread-class/#anmeldung">Bread class</a>, <a href="' . $this->pdf . '">price list</a></p>', $english['body']);
        self::assertStringContainsString('<img src="' . $this->image . '" alt="Spelt bread">', $english['body']);
        self::assertStringContainsString('<a class="knopf" href="/termine/brotbackkurs/">Jetzt anmelden</a>', $this->get('/aktuelles/')['body'], 'The German text keeps the German URL.');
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

    public function testEachHeadingHasAnIdFromItsWordsUniqueOnThePageAndTheTextListsThem(): void
    {
        file_put_contents($this->release() . '/site/templates/artikel.php', <<<'PHP'
            <?php /** @var \Site\ArtikelPage $page */ ?>
            <ol><?php foreach ($page->text->headings() as $heading): ?><li><?= $heading->level ?> <a href="#<?= $heading->id ?>"><?= $heading->text ?></a></li><?php endforeach ?></ol>
            <div class="erst"><?= $page->text ?></div>
            <div class="noch"><?= $page->text ?></div>
            <?php foreach ($page->children() as $child): ?><?php if ($child instanceof \Site\ArtikelPage): ?><div class="kind"><?= $child->text ?></div><?php endif ?><?php endforeach ?>
            PHP);
        $heading = static fn (int $level, string ...$words): array => ['type' => 'heading', 'attrs' => ['level' => $level], 'content' => array_map(static fn (string $text): array => ['type' => 'text', 'text' => $text], $words)];
        $this->writeText([$heading(2, 'Über ', 'uns & Café'), $heading(3, 'Größe'), $heading(2, 'Größe'), $heading(2, '…'), ['type' => 'heading', 'attrs' => ['level' => 2]]]);
        mkdir("$this->site/content/aktuelles/mehr");
        $child = self::decode($this->read(self::PAGE));
        file_put_contents("$this->site/content/aktuelles/mehr/page.json", json_encode(['id' => 'pg_01JFQ9MEHR0000000000000000'] + $child, JSON_THROW_ON_ERROR));

        $body = $this->get('/aktuelles/')['body'];

        self::assertStringContainsString('<ol><li>2 <a href="#ueber-uns-cafe">Über uns &amp; Café</a></li><li>3 <a href="#groesse">Größe</a></li><li>2 <a href="#groesse-2">Größe</a></li><li>2 <a href="#h">…</a></li></ol>', $body, $this->serverLog());
        $html = '<h2 id="ueber-uns-cafe%1$s">Über uns &amp; Café</h2><h3 id="groesse%2$s">Größe</h3><h2 id="groesse-%3$s">Größe</h2><h2 id="h%1$s">…</h2><h2></h2>';
        self::assertStringContainsString('<div class="erst">' . sprintf($html, '', '', '2') . '</div>', $body);
        self::assertStringContainsString('<div class="noch">' . sprintf($html, '', '', '2') . '</div>', $body, 'A heading printed twice stays one heading.');
        self::assertStringContainsString('<div class="kind">' . sprintf($html, '-2', '-3', '4') . '</div>', $body, 'The same words in another text get an ID of their own.');
    }

    /** @param list<array<string, mixed>> $content the rich text document's blocks, written past validation */
    private function writeText(array $content): void
    {
        $page = self::decode($this->read(self::PAGE));
        self::assertIsArray($page['fields']);
        $page['fields']['text'] = ['type' => 'doc', 'content' => $content];
        file_put_contents("$this->site/" . self::PAGE, json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * A file in the media library under a fixed ID, as an import leaves it.
     *
     * @param array<string, int|string> $file the record's file, but for its name and size
     * @return string the URL of the file
     */
    private function plantMedia(string $id, string $fixture, array $file): string
    {
        $bytes = (string) file_get_contents(__DIR__ . "/fixtures/media/$fixture");
        $name = substr(hash('sha256', $bytes), 0, 16) . '.' . pathinfo($fixture, PATHINFO_EXTENSION);
        is_dir("$this->site/media/$id") || mkdir("$this->site/media/$id");
        file_put_contents("$this->site/media/$id/$name", $bytes);
        $file = ['name' => $name, 'type' => $file['type'], 'size' => strlen($bytes)] + $file;
        $record = ['format' => 1, 'id' => $id, 'file' => $file, 'fields' => ['title' => null, 'alt' => null, 'caption' => null, 'credit' => null]];
        file_put_contents("$this->site/media/$id/media.json", json_encode($record, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");

        return $file['type'] === 'application/pdf' ? "/media/$id/" . substr($name, 0, 16) . '/Dokument.pdf' : "/media/$id/$name";
    }

    private static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            $value = $value[$key] ?? null;
        }

        return $value;
    }
}
