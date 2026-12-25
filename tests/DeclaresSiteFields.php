<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** The fixture Site with Site Fields in its Schema and in its layout, and no `content/site/page.json` yet. */
trait DeclaresSiteFields
{
    private const string SITE = 'pg_0000000000000000000000S1TE';
    private const string SITE_FILE = 'content/site/page.json';

    /** @param string $code the folder that holds `site/` */
    private static function declareSiteFields(string $code): void
    {
        self::replaceIn("$code/site/schema.php", '    ->templates(', <<<'PHP'
                ->site(
                    Text::make('slogan', 'Slogan')->maxLength(40),
                    Tel::make('telefon', 'Telefon'),
                    Link::make('impressum', 'Impressum'),
                    Image::make('siegel', 'Siegel'),
                    Items::make('profile', 'Profile')->fields(Text::make('name', 'Name')->required()),
                )
                ->templates(
            PHP);
        self::replaceIn("$code/site/layout.php", '<footer>Backstube Möwe</footer>', '<?php /** @var \Site\SiteFields $site */ ?><footer>'
            . '<p>Slogan: <?= $site->slogan ?>.</p><p>Tel: <?= $site->telefon ?>.</p><p>Impressum: <?= $site->impressum ?>.</p>'
            . '<?= $site->siegel->isEmpty() ? "" : $site->siegel->img() ?>'
            . '<?php foreach ($site->profile as $profil): ?><p>Profil: <?= $profil->name ?>.</p><?php endforeach ?></footer>');
    }

    private static function replaceIn(string $file, string $before, string $after): void
    {
        $text = (string) file_get_contents($file);
        Assert::assertSame(1, substr_count($text, $before), "$before in $file");
        file_put_contents($file, str_replace($before, $after, $text));
    }
}
