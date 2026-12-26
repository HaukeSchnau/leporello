<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: `check`, `build` and `export` with the scripts, the files of `assets/` and the parts a Site's templates use by name. */
final class SitePartsTest extends TestCase
{
    use FixtureSite;
    use SiteParts;

    public function testAPageLoadsTheScriptAndTheIconItsTemplatesNameAndNoOtherPageDoes(): void
    {
        self::addParts($this->site);

        [$exitCode, $stdout] = $this->leporello(['build']);
        self::assertSame(0, $exitCode, $stdout);
        [$exitCode, $stdout] = $this->leporello(['export']);
        self::assertSame(0, $exitCode, $stdout);

        self::assertShowsParts($this->read('public/backstube/index.html'));
        self::assertStringNotContainsString('<script', $this->read('public/kontakt/index.html'));
        self::assertSame(self::SCRIPT, $this->read('public/assets/' . self::hashed('held', self::SCRIPT, 'js')));
        self::assertSame(self::ICON, $this->read('public/assets/' . self::hashed('telefon', self::ICON, 'svg')));
        self::assertStringContainsString('AddType "text/javascript; charset=utf-8" .js', $this->read('public/.htaccess'), 'A browser runs a module only when it comes as JavaScript.');
    }

    public function testAScriptMayHoldBackTheFirstPaint(): void
    {
        self::addParts($this->site);
        file_put_contents("$this->site/site/layout.php", str_replace('<?= $stylesheet ?>', "<?= \$stylesheet ?>\n<?= Site\\script('held', blocking: true) ?>", $this->read('site/layout.php')));

        [$exitCode, $stdout] = $this->leporello(['build']);
        self::assertSame(0, $exitCode, $stdout);
        [$exitCode, $stdout] = $this->leporello(['export']);
        self::assertSame(0, $exitCode, $stdout);

        self::assertStringContainsString('<script type="module" blocking="render" src="/assets/' . self::hashed('held', self::SCRIPT, 'js') . '"></script>', $this->read('public/kontakt/index.html'));
        self::assertShowsParts($this->read('public/backstube/index.html'));
    }

    public function testCheckTypesEveryCallAndNamesAWrongNameWhereNoPageRendersIt(): void
    {
        self::addParts($this->site);
        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);
        self::assertSame(0, $exitCode, $stdout);

        file_put_contents("$this->site/site/sections/zitat.php", <<<'PHP'
            <?php /** @var \Site\ZitatSection $section */ ?>
            <?php if ($section->text->raw() === 'nie'): ?>
            <?= Site\script('heldin') ?>
            <?= Site\asset('icons/fax.svg') ?>
            <?php Site\Parts\marke('Text', 'telefon') ?>
            <?php endif ?>

            PHP);
        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame(1, $exitCode);
        self::assertSame([], self::decode($stdout)['render']);
        self::assertSame([
            ['path' => 'site/sections/zitat.php', 'line' => 3, 'message' => "Parameter #1 \$name of function Site\\script expects 'held', 'heldin' given."],
            ['path' => 'site/sections/zitat.php', 'line' => 4, 'message' => "Parameter #1 \$file of function Site\\asset expects 'fonts/moewe-sans…'|'icons/telefon.svg', 'icons/fax.svg' given."],
            ['path' => 'site/sections/zitat.php', 'line' => 5, 'message' => 'Parameter #1 $text of function Site\Parts\marke expects Leporello\Render\Text, string given.'],
        ], self::decode($stdout)['phpstan']);
    }

    /** @return iterable<string, array{string, string}> what a template prints, and why it does not render */
    public static function wrongNames(): iterable
    {
        yield 'a script' => ["Site\\script('galerie')", 'There is no site/scripts/galerie.js.'];
        yield 'a file that is not there' => ["Site\\asset('fax.svg')", 'There is no picture or font assets/fax.svg. Its name ends in one of woff2, woff, svg, png, jpg, webp.'];
        yield 'a file with an ending the build leaves out' => ["Site\\asset('plan.pdf')", 'There is no picture or font assets/plan.pdf. Its name ends in one of woff2, woff, svg, png, jpg, webp.'];
    }

    #[DataProvider('wrongNames')]
    public function testARenderedPageWithAWrongNameFailsCheck(string $call, string $message): void
    {
        file_put_contents("$this->site/assets/plan.pdf", '%PDF-1.4');
        file_put_contents("$this->site/site/sections/zitat.php", "<?= $call ?>\n");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        self::assertSame([['file' => 'site/sections/zitat.sample.json', 'message' => "in the Kit preview as Zitat · Groß · Hell: site/sections/zitat.php:1: $message"]], self::decode($stdout)['render']);
    }

    /** @return iterable<string, array{string, int, string}> a script, and the line and target of its import */
    public static function imports(): iterable
    {
        yield 'for its effect' => ["\nimport './menue.js';\n", 2, './menue.js'];
        yield 'of names, over lines' => ["import {\n\toeffne,\n\tschliesse as zu,\n} from \"./menue.js\";\n", 4, './menue.js'];
        yield 'minified' => ['const a=1;import{b as c}from"./menue.js";', 1, './menue.js'];
        yield 'passed on' => ["export * from './menue.js';\n", 1, './menue.js'];
        yield 'after a comment and a block' => ["/* one\ntwo */ if (a) {}import './menue.js';\n", 2, './menue.js'];
        yield 'from another host' => ["import x from 'https://cdn.example/x.js';\n", 1, 'https://cdn.example/x.js'];
    }

    #[DataProvider('imports')]
    public function testAScriptThatImportsAnotherFailsTheBuild(string $script, int $line, string $target): void
    {
        self::addParts($this->site);
        file_put_contents("$this->site/site/scripts/menue.js", "export const oeffne = 1;\n");
        file_put_contents("$this->site/site/scripts/held.js", $script);

        [$exitCode, $stdout] = $this->leporello(['build']);

        self::assertSame(1, $exitCode);
        self::assertSame([[
            'file' => 'site/scripts/held.js',
            'line' => $line,
            'message' => "imports $target, but a script is built alone and under a hashed name, so it can load no other file",
            'fix' => 'put the code it needs from there into this file',
        ]], self::decode($stdout)['problems']);
    }

    /** A script that builds may still fail in the browser. One the build refuses by mistake leaves its developer no way out. */
    public function testAScriptThatOnlyTalksOfImportsOrImportsWhileItRunsBuilds(): void
    {
        self::addParts($this->site);
        file_put_contents("$this->site/site/scripts/held.js", <<<'JS'
            // import './menue.js';
            /*
            import './menue.js';
            */
            const text = `
            import './menue.js';
            `;
            const important = 'from "./menue.js"', url = import.meta.url;
            const quoted = "import('./menue.js')", listed = "a; import './menue.js'; export * from './menue.js'";
            loader.import('./menue.js');
            const menue = await import('./menue.js');
            import('./menue.js').then(() => {});
            export default 'held';

            JS);

        [$exitCode, $stdout] = $this->leporello(['build']);

        self::assertSame(0, $exitCode, $stdout);
    }

    /** @return iterable<string, array{string, string, string}> a second part's code, the file `check` names and why */
    public static function brokenParts(): iterable
    {
        yield 'a function another part has' => [
            "<?php\n\nnamespace Site\\Parts;\n\nfunction marke(): void {}\n",
            'site/parts/zweite.php',
            'site/parts/zweite.php:5: Cannot redeclare Site\Parts\marke() (previously declared in site/parts/marke.php:10)',
        ];
        yield 'code PHP cannot read' => [
            "<?php\n\nnamespace Site\\Parts;\n\nfunction zweite(: void {}\n",
            'site/parts/zweite.php',
            'site/parts/zweite.php:5: syntax error, unexpected token ":", expecting variable',
        ];
        yield 'code that throws while it loads' => [
            "<?php\n\nnamespace Site\\Parts;\n\nzweite();\n",
            'site/parts/zweite.php',
            'site/parts/zweite.php:5: Uncaught Error: Call to undefined function Site\Parts\zweite()',
        ];
        yield 'markup outside a function' => [
            "<?php\n\nnamespace Site\\Parts;\n\n?><p>Hallo</p>\n",
            'site/parts',
            'prints while it loads, outside its functions: <p>Hallo</p>',
        ];
    }

    public function testTheBuildHoldsNoPictureInMemory(): void
    {
        self::addParts($this->site);
        // Two files larger than the memory, one named by a template and one by the CSS, without the disk space.
        foreach (['assets/gross.jpg', 'site/parts/gross.png'] as $size => $path) {
            $file = fopen("$this->site/$path", 'w');
            self::assertIsResource($file);
            ftruncate($file, 40_000_000 + $size);
            fclose($file);
        }
        file_put_contents("$this->site/site/parts/marke.css", ".marke { background: url('gross.png'); }\n");

        [$exitCode, $stdout, $stderr] = $this->leporello(['build'], php: ['-d', 'memory_limit=32M']);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        foreach (['jpg' => 40_000_000, 'png' => 40_000_001] as $ending => $size) {
            $built = glob("$this->site/build/assets/gross.*.$ending") ?: [];
            self::assertCount(1, $built);
            self::assertSame($size, filesize($built[0]));
            self::assertSame(substr((string) hash_file('sha256', $built[0]), 0, 16), explode('.', basename($built[0]))[1]);
        }
    }

    /** Shared hosts disable proc_open, and `check` runs there too. */
    public function testCheckLoadsThePartsAndSaysThatPhpstanDidNotRunWhereNoProcessCanStart(): void
    {
        self::addParts($this->site);
        $host = ['-d', 'disable_functions=proc_open'];

        [$exitCode, $stdout, $stderr] = $this->leporello(['check'], php: $host);
        self::assertSame(0, $exitCode, $stdout . $stderr);

        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN, $host);
        self::assertSame(1, $exitCode);
        self::assertSame(
            [['message' => 'PHPStan could not start, so no template was checked. This host lets PHP start no other program (proc_open): run leporello check where the Site is built.']],
            self::decode($stdout)['phpstan'],
        );
        self::assertSame([], self::decode($stdout)['render']);
    }

    /** @return iterable<string, array{string, string, string}> brokenParts() without the one that ends PHP */
    public static function brokenPartsInOneProcess(): iterable
    {
        foreach (self::brokenParts() as $name => $part) {
            if ($name !== 'a function another part has') {
                yield $name => $part;
            }
        }
    }

    #[DataProvider('brokenPartsInOneProcess')]
    public function testCheckNamesWhatKeepsThePartsFromLoadingWhereNoProcessCanStart(string $part, string $file, string $message): void
    {
        self::addParts($this->site);
        file_put_contents("$this->site/site/parts/zweite.php", $part);

        [$exitCode, $stdout] = $this->leporello(['check'], php: ['-d', 'disable_functions=proc_open']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([['file' => $file, 'message' => $message]], self::decode($stdout)['render']);
    }

    #[DataProvider('brokenParts')]
    public function testCheckNamesWhatKeepsThePartsFromLoading(string $part, string $file, string $message): void
    {
        self::addParts($this->site);
        file_put_contents("$this->site/site/parts/zweite.php", $part);

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        // From PHP 8.6 on, PHP says "Cannot redeclare function".
        self::assertSame([['file' => $file, 'message' => $message]], self::decode(str_replace('Cannot redeclare function ', 'Cannot redeclare ', $stdout))['render']);
    }

    public function testCheckNamesThePartThatThrowsOrReadsTheClock(): void
    {
        self::addParts($this->site);
        file_put_contents("$this->site/site/parts/marke.php", str_replace("{\n    ?>", "{\n    if (date('Y') > 2000) { throw new \\RuntimeException('Zu spät.'); }\n    ?>", self::PART));

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        $output = self::decode($stdout);
        self::assertIsArray($output['render']);
        self::assertSame(
            ['file' => 'site/sections/hero.sample.json', 'message' => 'in the Kit preview as Titelbild · Bild daneben · Hell: site/parts/marke.php:12: Zu spät.'],
            end($output['render']),
        );
        self::assertIsArray($output['clockReads']);
        self::assertSame([['site/parts/marke.php', 12]], array_map(static fn (mixed $read): array => is_array($read) ? [$read['path'], $read['line']] : [], $output['clockReads']));
    }

    public function testAPartsStylesAreBundledBetweenTheThemeAndTheSections(): void
    {
        self::addParts($this->site);

        [$exitCode, $stdout] = $this->leporello(['build']);

        self::assertSame(0, $exitCode, $stdout);
        $css = self::decode($stdout)['css'];
        self::assertIsString($css);
        self::assertMatchesRegularExpression('~/\* site/theme\.css \*/.*/\* site/parts/marke\.css \*/\n\.marke \{\n\tcolor: var\(--accent\);\n\}\n.*/\* site/sections/hero\.css \*/~s', $this->read($css));
    }

    public function testAPartsStylesStayInsideItsClass(): void
    {
        self::addParts($this->site);
        file_put_contents("$this->site/site/parts/marke.css", ".marke[data-variant=\"rund\"] .hero { margin: 0; }\n.marke + p { margin: 0; }\np { color: red; }\n");
        file_put_contents("$this->site/site/parts/hero.css", ".hero { margin: 0; }\n");

        [$exitCode, $stdout] = $this->leporello(['build']);

        self::assertSame(1, $exitCode);
        $problems = self::decode($stdout)['problems'];
        self::assertIsArray($problems);
        self::assertSame([
            ['file' => 'site/parts/hero.css', 'line' => 1, 'message' => 'has the name of the Section type hero, so its rules would style those Sections', 'fix' => 'give the part another name'],
            ['file' => 'site/parts/marke.css', 'line' => 3, 'message' => 'color uses the colour red; colours come from the Tones', 'fix' => 'use one of the Tone roles instead: var(--bg), var(--fg), var(--muted), var(--accent), var(--on-accent), var(--line)'],
            ['file' => 'site/parts/marke.css', 'line' => 2, 'message' => 'the selector .marke + p reaches outside the part marke', 'fix' => 'select only what is inside the part; what stands next to it is styled in its own stylesheet or in site/theme.css'],
            ['file' => 'site/parts/marke.css', 'line' => 3, 'message' => 'the selector p reaches outside the part marke', 'fix' => "start it with the part's class, as in .marke p"],
        ], $problems);
    }
}
