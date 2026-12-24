<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: the Schema gains a Field after the Content was written, so no page.json has a key for it. */
final class GrownSchemaTest extends TestCase
{
    use FixtureSite;

    private const string TERMIN = 'pg_01JFQ9BR0T0000000000000000';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string ZEITEN = 'inhalt/se_01JFQA0ZTS0000000000000000';
    private const string EDIT = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';

    /** @return iterable<string, array{string, string, string}> where in the Schema the Field goes, the Page that lacks it and its path */
    public static function places(): iterable
    {
        yield 'on a Page' => ["Text::make('raum', 'Raum')", self::TERMIN, 'neu'];
        yield 'in a Section' => ["Items::make('zeiten', 'Zeiten')", self::BACKSTUBE, self::ZEITEN . '/neu'];
        yield 'in a list item' => ["Text::make('tage', 'Tage')", self::BACKSTUBE, self::ZEITEN . '/zeiten/it_01JFQA0Z1T0000000000000000/neu'];
    }

    #[DataProvider('places')]
    public function testAnOptionalFieldIsEmptyUntilSomeoneFillsIt(string $before, string $page, string $path): void
    {
        $this->grow($before, "Text::make('neu', 'Neu')");

        [$exitCode, $stdout] = $this->leporello(['check']);
        self::assertSame(0, $exitCode, $stdout);

        [$field, $value] = $this->filled($page, $path);
        $this->writePending($page, $field, $value);
        self::assertSame('live', self::decode($this->leporello(['publish', self::EDIT])[1])['result']);
        self::assertStringContainsString('"neu": "Mit Schürze"', $this->read(self::file($page)));
        self::assertSame(0, $this->leporello(['check'])[0]);
    }

    #[DataProvider('places')]
    public function testARequiredFieldIsNamedWhereverItIsEmpty(string $before, string $page, string $path): void
    {
        $this->grow($before, "Text::make('neu', 'Neu')->required()");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        self::assertContains(['file' => self::file($page), 'page' => $page, 'field' => $path, 'message' => 'is required'], self::decode($stdout)['content']);
    }

    private static function file(string $page): string
    {
        return $page === self::TERMIN ? 'content/termine/brotbackkurs/page.json' : 'content/backstube/page.json';
    }

    private function grow(string $before, string $field): void
    {
        $schema = "$this->site/site/schema.php";
        $php = (string) file_get_contents($schema);
        self::assertSame(1, substr_count($php, $before));
        file_put_contents($schema, str_replace($before, "$field,\n            $before", $php));
    }

    /** @return array{string, array{mixed, mixed}} the Field a Change set names to fill $path, and its value before and after */
    private function filled(string $page, string $path): array
    {
        if (!str_contains($path, '/zeiten/')) {
            return [$path, [null, 'Mit Schürze']];
        }
        // A list changes as one value.
        $inhalt = self::decode($this->read(self::file($page)))['fields'];
        self::assertIsArray($inhalt);
        self::assertIsArray($inhalt['inhalt']);
        foreach ($inhalt['inhalt'] as $section) {
            if (is_array($section) && 'inhalt/' . $section['id'] === self::ZEITEN) {
                $zeiten = $section['fields']['zeiten'];
                $after = $zeiten;
                $after[0]['fields']['neu'] = 'Mit Schürze';

                return [self::ZEITEN . '/zeiten', [$zeiten, $after]];
            }
        }
        self::fail('The fixture holds no opening hours.');
    }

    /** @param array{mixed, mixed} $value */
    private function writePending(string $page, string $field, array $value): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/" . self::EDIT . '.json', json_encode([
            'id' => self::EDIT,
            'status' => 'editing',
            'format' => 1,
            'author' => 'user:anna',
            'changes' => [['page' => $page, 'field' => $field, 'lang' => 'de', 'before' => $value[0], 'after' => $value[1]]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }
}
