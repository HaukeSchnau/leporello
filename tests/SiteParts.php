<?php

declare(strict_types=1);

namespace Leporello\Tests;

/** Gives a copy of the fixture Site a script, an icon and a part, which its hero uses, as a developer adds them. */
trait SiteParts
{
    private const string ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><circle cx="4" cy="4" r="4"/></svg>';
    private const string SCRIPT = "// Alone in its file.\nfor (const hero of document.querySelectorAll('.hero')) hero.classList.add('js');\n";
    private const string PART = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Site\Parts;

        use Leporello\Render\Text;

        /** @param 'telefon' $icon */
        function marke(Text $text, string $icon): void
        {
            ?><p class="marke"><img src="<?= \Site\asset("icons/$icon.svg") ?>" alt=""><?= $text ?></p><?php
        }

        PHP;

    /** @param string $code the folder that holds `site/` */
    private static function addParts(string $code): void
    {
        foreach (['site/parts', 'site/scripts', 'assets/icons'] as $folder) {
            mkdir("$code/$folder", 0777, true);
        }
        file_put_contents("$code/site/parts/marke.php", self::PART);
        file_put_contents("$code/site/parts/marke.css", ".marke {\n\tcolor: var(--accent);\n}\n");
        file_put_contents("$code/site/scripts/held.js", self::SCRIPT);
        file_put_contents("$code/assets/icons/telefon.svg", self::ICON);
        file_put_contents("$code/site/sections/hero.php", "<?php Site\\Parts\\marke(\$section->titel, 'telefon') ?>\n<?= Site\\script('held') ?>\n", FILE_APPEND);
    }

    /** The name the build gives a file with these bytes. */
    private static function hashed(string $stem, string $bytes, string $ending): string
    {
        return "$stem." . substr(hash('sha256', $bytes), 0, 16) . ".$ending";
    }

    /** What the hero prints of the part, the icon and the script. */
    private static function assertShowsParts(string $html): void
    {
        self::assertMatchesRegularExpression('~<p class="marke"><img src="/assets/' . preg_quote(self::hashed('telefon', self::ICON, 'svg')) . '" alt="">[^<]+</p>~', $html);
        self::assertStringContainsString('<script type="module" src="/assets/' . self::hashed('held', self::SCRIPT, 'js') . '"></script>', $html);
    }
}
