<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache, which serves the HTML cache without asking PHP: after a second import, `adopt --all` brings the new Pages to visitors. */
#[Group('apache')]
final class AdoptAllApacheTest extends TestCase
{
    use ApacheWebspace;

    public function testVisitorsSeeTheSecondImportOnceItIsAdopted(): void
    {
        self::assertSame(0, $this->leporello(['adopt', '--all'])[0]);
        $this->get('/kontakt/');
        $file = "$this->site/content/kontakt/page.json";
        file_put_contents($file, str_replace('"title": "Kontakt"', '"title": "Anfahrt"', $this->read('content/kontakt/page.json')));
        self::assertStringContainsString('>Kontakt</h1>', $this->get('/kontakt/')['body']);
        self::assertSame('cache/kontakt/index.html', $this->lastServed());

        self::assertSame(0, $this->leporello(['adopt', '--all'])[0]);

        self::assertStringContainsString('>Anfahrt</h1>', $this->get('/kontakt/')['body']);
    }
}
