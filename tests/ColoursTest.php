<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: the Site's named colours, a colour Field, and a Section that takes the Page's Tone, from `build` to the exported page. */
final class ColoursTest extends TestCase
{
    use FixtureSite;

    private const string COLOURS = "->colours(blau: '#1e3a4c', gelb: '#ffd400', creme: '#fffaf1', himmel: 'linear-gradient(135deg, var(--blau), #3b566a)', grau: 'linear-gradient(#000000, #ffffff)', matt: '#8a9aa6', schleier: 'linear-gradient(transparent, var(--blau))', ampel: 'linear-gradient(#ff0000, #008f00)', schwarz: '#000000', dunkel: 'linear-gradient(#000000, #111111)')";
    private const string SEITE = "Template::make('seite', 'Seite')->fields(\n            \$titel(),\n";

    public function testNamedColoursAreCustomPropertiesOfEveryStylesheetAndPartOfTheDump(): void
    {
        $this->declareColours();
        self::replaceIn("$this->site/site/sections/zitat.css", 'color: var(--muted);', "color: var(--creme);\n\tbackground: var(--himmel);");

        [$exitCode, $stdout] = $this->leporello(['build']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertStringContainsString("\n:root {\n\t--blau: #1e3a4c;\n\t--gelb: #ffd400;\n\t--creme: #fffaf1;\n\t--himmel: linear-gradient(135deg, var(--blau), #3b566a);\n", $this->read('build/tokens.css'));
        $colours = self::decode($this->read('build/schema.json'))['colours'];
        self::assertIsArray($colours);
        self::assertSame('#1e3a4c', $colours['blau']);
    }

    /** @return iterable<string, array{string, string, string}> a declaration in colours(), where it is wrong and why */
    public static function wrongColours(): iterable
    {
        yield 'no name' => ["'#1e3a4c'", 'colours', "name each colour, as in colours(blau: '#1e3a4c')"];
        yield 'the name of a role' => ["bg: '#1e3a4c'", 'colours/bg', "is the name of the Tones' role --bg; choose another name"];
        yield 'no colour' => ["blau: 'navy'", 'colours/blau', 'must be a colour as #rrggbb or a gradient, as in linear-gradient(90deg, #1e3a4c, #b46029), got navy'];
        yield 'more than a value' => ["blau: 'linear-gradient(red, blue); } body { color: red'", 'colours/blau', 'must be a colour as #rrggbb or a gradient, as in linear-gradient(90deg, #1e3a4c, #b46029), got linear-gradient(red, blue); } body { color: red'];
        yield 'a gradient of colours the contrast check does not read' => ["himmel: 'linear-gradient(90deg, black, rgb(0, 0, 0) 40%, #111111)'", 'colours/himmel', 'names rgb(0, 0, 0) and black in a gradient; write each colour as #rrggbb, or as #rrggbbaa where something shines through'];
        yield 'a gradient that loads a file' => ["himmel: 'linear-gradient(URL(https://example.org/a.png), #000000, #111111)'", 'colours/himmel', 'must be a colour as #rrggbb or a gradient, as in linear-gradient(90deg, #1e3a4c, #b46029), got linear-gradient(URL(https://example.org/a.png), #000000, #111111)'];
        yield 'a gradient of a colour that is not there' => ["himmel: 'linear-gradient(var(--blau), #ffffff)'", 'colours/himmel', 'uses var(--blau), which is not a colour as #rrggbb in colours()'];
    }

    #[DataProvider('wrongColours')]
    public function testCheckNamesAColourThatIsNone(string $declared, string $path, string $message): void
    {
        self::replaceIn("$this->site/site/schema.php", '    ->kit(', "    ->colours($declared)\n    ->kit(");

        self::assertSame([['path' => $path, 'message' => $message]], self::decode($this->leporello(['check'])[1])['schema']);
    }

    /** @return iterable<string, array{string, ?string}> what a rule declares, and what the build says of it, null when it passes */
    public static function pairs(): iterable
    {
        yield 'text that cannot be read' => ["color: var(--creme);\n\tbackground: var(--gelb);", 'text in var(--creme) on var(--gelb): --gelb is #ffd400, and #fffaf1 on it is 1.37:1, below the 4.5:1 WCAG AA needs'];
        yield 'text a gradient passes on its way' => ["color: var(--gelb);\n\tbackground: var(--grau);", 'text in var(--gelb) on var(--grau): --grau is as bright as #ffd400 somewhere between its stops, so text there cannot be read'];
        yield 'text lighter than every stop, but not enough' => ["color: var(--matt);\n\tbackground-color: var(--himmel);", 'text in var(--matt) on var(--himmel): --himmel is #3b566a, and #8a9aa6 on it is 2.66:1, below the 4.5:1 WCAG AA needs'];
        yield 'a gradient that gets darker on its way' => ["color: var(--schwarz);\n\tbackground: var(--ampel);", 'text in var(--schwarz) on var(--ampel): --ampel is #705000 between two stops, and #000000 on it is 2.83:1, below the 4.5:1 WCAG AA needs'];
        yield 'a gradient as an image' => ["color: var(--schwarz);\n\tbackground-image: var(--dunkel);", 'text in var(--schwarz) on var(--dunkel): --dunkel is as bright as #000000 somewhere between its stops, so text there cannot be read'];
        yield 'a gradient that says how it lies' => ["color: var(--schwarz);\n\tbackground: 0 50% var(--dunkel) no-repeat !important;", 'text in var(--schwarz) on var(--dunkel): --dunkel is as bright as #000000 somewhere between its stops, so text there cannot be read'];
        yield 'a gradient that is a line under the text' => ["color: var(--schwarz);\n\tbackground: var(--dunkel) 0 100% / 100% 2px no-repeat;", null];
        yield 'such a line, its size on its own' => ["color: var(--schwarz);\n\tbackground-image: var(--dunkel);\n\tbackground-size: 100% 2px;", null];
        yield 'a pair that reads well' => ["color: var(--blau);\n\tbackground: var(--gelb);", null];
        yield 'a later declaration that takes its place' => ["color: var(--creme);\n\tbackground: var(--gelb);\n\tbackground: var(--blau);", null];
        yield 'halves in two rules, which nobody can pair here' => ["color: var(--creme);\n\t& cite {\n\t\tbackground: var(--gelb);\n\t}", null];
        yield 'a gradient that lets something through' => ["color: var(--blau);\n\tbackground: var(--schleier);", null];
        yield 'a role beside a named colour' => ["color: var(--bg);\n\tbackground: var(--gelb);", null];
    }

    #[DataProvider('pairs')]
    public function testARuleThatNamesTextAndBackgroundIsHeldToWcagAa(string $declarations, ?string $message): void
    {
        $this->declareColours();
        self::replaceIn("$this->site/site/sections/zitat.css", 'color: var(--muted);', $declarations);

        [$exitCode, $stdout] = $this->leporello(['build']);

        $problems = self::decode($stdout)['problems'] ?? [];
        self::assertIsArray($problems);
        self::assertSame($message === null ? [] : [$message], array_column($problems, 'message'), $stdout);
        self::assertSame($message === null ? 0 : 1, $exitCode);
    }

    public function testAColourLiteralStaysRefusedAndTheFixNamesTheNamedColour(): void
    {
        $this->declareColours();
        self::replaceIn("$this->site/site/sections/zitat.css", 'color: var(--muted);', 'color: #ffd500;');

        self::assertSame([[
            'file' => 'site/sections/zitat.css', 'line' => 3,
            'message' => 'color uses the colour #ffd500; colours come from the Tones and from colours()',
            'fix' => "use var(--gelb) or another of the Site's colours(), or a Tone role so that each Tone sets its own colour",
        ]], self::decode($this->leporello(['build'])[1])['problems']);
    }

    public function testATemplateGetsTheColourAndWhichOfBlackAndWhiteReadsOnIt(): void
    {
        $this->declareColours();
        self::replaceIn("$this->site/site/schema.php", self::SEITE, self::SEITE . "            Colour::make('frei', 'Farbe'), Colour::make('benannt', 'Farbe')->options(blau: 'Blau'), Colour::make('beides', 'Farbe')->options(blau: 'Blau')->free(), Colour::make('leer', 'Farbe'),\n");
        $this->template(<<<'PHP'
            <?php /** @var \Site\SeitePage $page */ ?>
            <?php foreach ([$page->frei, $page->benannt, $page->beides, $page->leer] as $farbe): ?><p style="background:<?= $farbe ?>;color:<?= $farbe->readable() ?>"><?= $farbe->isEmpty() ? 'leer' : '' ?></p><?php endforeach ?>
            PHP);
        $this->fields(['frei' => '#FFD400', 'benannt' => 'blau', 'beides' => '#777777']);

        self::assertStringContainsString(
            '<p style="background:#FFD400;color:#000000"></p><p style="background:#1e3a4c;color:#ffffff"></p><p style="background:#777777;color:#000000"></p><p style="background:;color:">leer</p>',
            $this->home(),
        );
    }

    public function testCheckNamesAColourTheFieldDoesNotTake(): void
    {
        $this->declareColours();
        self::replaceIn("$this->site/site/schema.php", self::SEITE, self::SEITE . "            Colour::make('frei', 'Farbe'), Colour::make('benannt', 'Farbe')->options(blau: 'Blau'), Colour::make('beides', 'Farbe')->options(blau: 'Blau')->free(),\n");
        $this->fields(['frei' => 'blau', 'benannt' => '#1e3a4c', 'beides' => '#fff']);

        $problems = self::decode($this->leporello(['check'])[1])['content'];
        self::assertIsArray($problems);
        self::assertSame([
            'must be a colour as #rrggbb, got "blau"',
            'must be one of blau, got "#1e3a4c"',
            'must be one of blau or a colour as #rrggbb, got "#fff"',
        ], array_column($problems, 'message'));
    }

    public function testAColourFieldOffersOnlyPlainColoursOfTheSite(): void
    {
        $this->declareColours();
        self::replaceIn("$this->site/site/schema.php", self::SEITE, self::SEITE . "            Colour::make('farbe', 'Farbe')->options(himmel: 'Himmel', rot: 'Rot'),\n");

        self::assertSame([
            ['path' => 'templates/seite/farbe', 'message' => 'offers himmel, which is not a colour the Site declares in colours()'],
            ['path' => 'templates/seite/farbe', 'message' => 'offers rot, which is not a colour the Site declares in colours()'],
        ], self::decode($this->leporello(['check'])[1])['schema']);
    }

    /** @return iterable<string, array{string, ?string, string}> what the Template says, the Page's own choice, and the Tone its Section gets */
    public static function pageTones(): iterable
    {
        yield "the Site's first" => ['', null, 'hell'];
        yield "the Template's" => ["->tone('dunkel')", null, 'dunkel'];
        yield 'the one an editor chose' => ["->tone('hell')->toneField('grund')", 'dunkel', 'dunkel'];
        yield "the Template's while the Field is empty" => ["->tone('dunkel')->toneField('grund')", null, 'dunkel'];
    }

    #[DataProvider('pageTones')]
    public function testASectionWithoutTonesOfItsOwnTakesThePages(string $template, ?string $chosen, string $tone): void
    {
        $this->giveUpTones("Template::make('abschnitte', 'Seite mit Abschnitten')$template");
        self::replaceIn("$this->site/site/templates/abschnitte.php", '<h1 ', '<body data-tone="<?= $page->tone() ?>"><h1 ');
        $this->backstube('"title": "Über die Backstube",', '"title": "Über die Backstube", "grund": ' . json_encode($chosen) . ',');

        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);
        self::assertSame(0, $exitCode, $stdout);
        $html = $this->exported('backstube/');

        self::assertStringContainsString("class=\"text\" data-variant=\"normal\" data-tone=\"$tone\"", $html);
        self::assertStringContainsString("<body data-tone=\"$tone\">", $html);
        self::assertStringContainsString('class="hero" data-variant="geteilt" data-tone="dunkel"', $html, 'A Section with Tones of its own keeps the one it has.');
    }

    public function testATypeThatGaveUpItsTonesTakesTheSectionsItHadAndNewOnes(): void
    {
        $this->giveUpTones("Template::make('abschnitte', 'Seite mit Abschnitten')");
        self::assertSame([], self::decode($this->leporello(['check'])[1])['content'], 'The Tone a Section kept from before counts for nothing.');
        $json = $this->read('content/backstube/page.json');
        $at = (int) strrpos($json, '"tone": "hell"');
        file_put_contents("$this->site/content/backstube/page.json", substr_replace($json, '"tone": null', $at, strlen('"tone": "hell"')));

        self::assertSame([], self::decode($this->leporello(['check'])[1])['content']);
    }

    public function testCheckNamesATemplateWhoseToneIsNone(): void
    {
        self::replaceIn("$this->site/site/schema.php", "Template::make('seite', 'Seite')", "Template::make('seite', 'Seite')->tone('blau')->toneField('title')");
        self::replaceIn("$this->site/site/schema.php", "Template::make('termin', 'Termin')", "Template::make('termin', 'Termin')->toneField('kategorie')");

        self::assertSame([
            ['path' => 'templates/seite', 'message' => 'has the Tone blau, which the Site does not declare'],
            ['path' => 'templates/seite', 'message' => 'takes its Tone from title, which is not one of its select Fields with one option to choose'],
            ['path' => 'templates/termin/kategorie', 'message' => 'sets the Tone, but offers kurs, fest, markt, which the Site does not declare as a Tone'],
        ], self::decode($this->leporello(['check'])[1])['schema']);
    }

    public function testAnEmbedSeesThePageItIsOnAlsoFromASiteField(): void
    {
        self::replaceIn("$this->site/site/embeds/hinweis.php", '<aside class="hinweis">', '<?php /** @var \Leporello\Render\PageView $page */ ?><aside class="hinweis">Auf <?= $page->title() ?>: ');
        self::replaceIn("$this->site/site/schema.php", '    ->templates(', "    ->site(RichText::make('fuss', 'Fuß')->nodes('paragraph')->embeds('hinweis'))\n    ->templates(");
        self::replaceIn("$this->site/site/layout.php", '<footer>Backstube Möwe</footer>', '<?php /** @var \Site\SiteFields $site */ ?><footer><?= $site->fuss ?></footer>');
        mkdir("$this->site/content/site");
        file_put_contents("$this->site/content/site/page.json", json_encode(['format' => 2, 'id' => 'pg_0000000000000000000000S1TE', 'template' => 'site', 'status' => 'unlisted', 'fields' => ['fuss' => ['type' => 'doc', 'content' => [
            ['type' => 'embed', 'attrs' => ['id' => 'em_01JFQA0F1SS000000000000000', 'type' => 'hinweis', 'fields' => ['text' => 'Bis bald.', 'ziel' => null]]],
        ]]]], JSON_THROW_ON_ERROR));

        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);
        self::assertSame(0, $exitCode, $stdout);
        $html = $this->exported('backstube/');

        self::assertSame(2, substr_count($html, '<aside class="hinweis">Auf Über die Backstube: '), $html);
    }

    private static function replaceIn(string $file, string $before, string $after): void
    {
        $text = (string) file_get_contents($file);
        self::assertSame(1, substr_count($text, $before), "$before in $file");
        file_put_contents($file, str_replace($before, $after, $text));
    }

    private function declareColours(): void
    {
        self::replaceIn("$this->site/site/schema.php", '    ->kit(', '    ' . self::COLOURS . "\n    ->kit(");
        self::replaceIn("$this->site/site/schema.php", "use Leporello\\Schema\\Custom;\n", "use Leporello\\Schema\\Colour;\nuse Leporello\\Schema\\Custom;\n");
    }

    /** Takes the Tones off the Section type `text`, and gives the Template `abschnitte` a Field for the Page's. */
    private function giveUpTones(string $template): void
    {
        self::replaceIn("$this->site/site/schema.php", "->variants(normal: 'Normal', zentriert: 'Zentriert')\n            ->tones('hell')", "->variants(normal: 'Normal', zentriert: 'Zentriert')");
        self::replaceIn("$this->site/site/schema.php", "Template::make('abschnitte', 'Seite mit Abschnitten')->fields(", $template . "->fields(Select::make('grund', 'Hintergrund')->options(hell: 'Hell', dunkel: 'Dunkel'),");
    }

    private function backstube(string $before, string $after): void
    {
        self::replaceIn("$this->site/content/backstube/page.json", $before, $after);
    }

    private function template(string $php): void
    {
        file_put_contents("$this->site/site/templates/seite.php", $php);
    }

    /** @param array<string, mixed> $values added to the home Page's Fields */
    private function fields(array $values): void
    {
        $page = self::decode($this->read('content/home/page.json'));
        self::assertIsArray($page['fields']);
        $page['fields'] += $values;
        file_put_contents("$this->site/content/home/page.json", json_encode($page, JSON_THROW_ON_ERROR));
    }

    private function home(): string
    {
        return $this->exported('');
    }

    /** @param string $path the Page's URL below the root */
    private function exported(string $path): string
    {
        foreach (['build', 'export'] as $command) {
            [$exitCode, $stdout] = $this->leporello([$command]);
            self::assertSame(0, $exitCode, $stdout);
        }

        return $this->read("public/{$path}index.html");
    }
}
