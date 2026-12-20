<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello check` validates every Page of the fixture Site against its Schema. */
final class CheckTest extends TestCase
{
    use FixtureSite;

    private const string BAD = 'pg_01JFQ9BAD00000000000000000';
    private const string FILE = 'content/termine/kaputt/page.json';

    public function testTheFixtureSiteIsClean(): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(['problems' => []], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertFileExists($this->site . '/build/schema.json');
    }

    public function testCheckNamesEveryPlantedBadValueByItsFieldPath(): void
    {
        $fields = [
            'title' => str_repeat('Brot', 18) . 'xxx',
            'untertitel' => '@BAD_UTF8@',
            'teaser' => ['type' => 'doc', 'content' => [
                ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => 'Brot']]],
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]], 'text' => 'hier'],
                ]],
            ]],
            'bild' => '/media/brot.jpg',
            'anmeldung' => 'javascript:alert(1)',
            'start' => null,
            'ende' => '2027-02-30',
            'einlass' => null,
            'preis' => '49,50',
            'plaetze' => 12,
            'kategorie' => 'konzert',
            'ausgebucht' => 'ja',
            'telefon' => null,
            'email' => 'kurse at example.org',
            'farbe' => 'rot',
        ];
        $json = json_encode(
            ['format' => 1, 'id' => self::BAD, 'template' => 'termin', 'status' => 'listed', 'fields' => $fields],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
        mkdir($this->site . '/content/termine/kaputt');
        // A lone continuation byte: never valid UTF-8.
        file_put_contents($this->site . '/' . self::FILE, str_replace('@BAD_UTF8@', "Sauerteig \x80", $json) . "\n");

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertSame(['problems' => [
            $this->problem('title', 'at most 70 characters, got 75'),
            $this->problem('untertitel', 'is not valid UTF-8'),
            $this->problem('raum', 'is missing; an empty value is stored as null'),
            $this->problem('teaser', 'content[0]: heading level 1 is not allowed; allowed: 2, 3'),
            $this->problem('teaser', 'content[1].content[0].marks[0]: only http, https and mailto links are allowed, got "javascript:alert(1)"'),
            $this->problem('bild', 'must be a media ID (md_ and a ULID), got "/media/brot.jpg"'),
            $this->problem('anmeldung', 'only http, https and mailto links are allowed, got "javascript:alert(1)"'),
            $this->problem('start', 'is required'),
            $this->problem('ende', 'must be a date as YYYY-MM-DD, got "2027-02-30"'),
            $this->problem('preis', 'must be a number, got "49,50"'),
            $this->problem('kategorie', 'must be one of kurs, fest, markt, got "konzert"'),
            $this->problem('ausgebucht', 'must be true or false, got "ja"'),
            $this->problem('email', 'must be an email address, got "kurse at example.org"'),
            $this->problem('farbe', 'is not a Field of the Template termin'),
        ]], self::decode($stdout));
    }

    /** @return array{file: string, page: string, field: string, message: string} */
    private function problem(string $field, string $message): array
    {
        return ['file' => self::FILE, 'page' => self::BAD, 'field' => $field, 'message' => $message];
    }
}
