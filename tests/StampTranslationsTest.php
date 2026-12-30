<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 1: `leporello translations:stamp`. An import writes each Translation as `{value}` alone, which says it is
 * made from the German beside it, and Leporello works out the `source`.
 */
final class StampTranslationsTest extends TestCase
{
    use FixtureSite;

    private const string PAGE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string FILE = 'content/backstube/page.json';
    private const string TEXT = 'inhalt/se_01JFQA0TXT0000000000000000/text';
    private const string PHOTO = 'media/md_01JFQB00000000000000000000/media.json';

    public function testItGivesEachImportedTranslationTheSourceOfTheGermanBesideIt(): void
    {
        $english = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Our bread']]]]];
        $this->translate(self::FILE, ['title' => ['value' => 'About the bakery'], '$slug' => ['value' => 'bakery'], self::TEXT => ['value' => $english]]);
        $this->translate(self::PHOTO, ['alt' => ['value' => 'Bread on a wooden board']]);
        $said = 'has no source, the hash of the text it was made from; leporello translations:stamp fills it in';
        $content = $this->check()['content'];
        self::assertIsArray($content);
        self::assertSame([$said, $said, $said, $said], array_column($content, 'message'));

        [$exitCode, $stdout, $stderr] = $this->leporello(['translations:stamp']);

        self::assertSame('', $stderr);
        self::assertSame(['stamped' => [self::FILE => 3, self::PHOTO => 1], 'left' => []], self::decode($stdout));
        self::assertSame(0, $exitCode);
        $translations = $this->translations(self::FILE);
        self::assertSame(['value' => 'About the bakery', 'source' => self::hash('Über die Backstube')], $translations['title']);
        self::assertSame(['value' => 'bakery', 'source' => self::hash('backstube')], $translations['$slug']);
        // The rich text's hash needs its keys sorted, which is what an importer gets wrong; check compares it.
        $check = $this->check();
        self::assertSame([[], []], [$check['content'], $check['stale']]);

        $bytes = [$this->read(self::FILE), $this->read(self::PHOTO)];
        self::assertSame(['stamped' => [], 'left' => []], self::decode($this->leporello(['translations:stamp'])[1]), 'A second run finds nothing to do.');
        self::assertSame($bytes, [$this->read(self::FILE), $this->read(self::PHOTO)]);
    }

    public function testItLeavesWhatHasASourceAndNamesWhatTranslatesNothing(): void
    {
        $stale = ['value' => 'About the bakehouse', 'source' => self::hash('Die Backstube')];
        $this->translate(self::FILE, [
            'title' => $stale,
            'untertitel' => ['value' => 'Since 1987'],
            'inhalt/se_01JFQA0HER0000000000000000/titel' => ['value' => null],
            'inhalt/se_01JFQA0ZTS0000000000000000/zeiten/it_01JFQA0Z2T0000000000000000/zeit' => ['value' => 'closed'],
        ]);
        $before = $this->read(self::FILE);

        [$exitCode, $stdout] = $this->leporello(['translations:stamp']);

        self::assertSame(['stamped' => [], 'left' => [
            ['file' => self::FILE, 'lang' => 'en', 'field' => 'untertitel', 'message' => 'is not a Field of the Template abschnitte'],
            ['file' => self::FILE, 'lang' => 'en', 'field' => 'inhalt/se_01JFQA0HER0000000000000000/titel', 'message' => 'value is empty; remove the Translation instead'],
            ['file' => self::FILE, 'lang' => 'en', 'field' => 'inhalt/se_01JFQA0ZTS0000000000000000/zeiten/it_01JFQA0Z2T0000000000000000/zeit', 'message' => 'translates nothing: the text in the source language is empty'],
        ]], self::decode($stdout));
        self::assertSame(1, $exitCode);
        self::assertSame($before, $this->read(self::FILE));
    }

    /** `adopt` records what the log knows about, so a stamped hand edit is one Change set. */
    public function testALanguageTheSiteDoesNotHaveGetsNoSource(): void
    {
        $page = self::decode($this->read(self::FILE));
        $page['translations'] = ['fr' => ['title' => ['value' => 'La boulangerie']], 'de' => ['title' => ['value' => 'Die Backstube']]];
        file_put_contents("$this->site/" . self::FILE, json_encode($page, JSON_THROW_ON_ERROR));

        [$exitCode, $stdout] = $this->leporello(['translations:stamp']);

        $answer = self::decode($stdout);
        self::assertIsArray($answer['left']);
        self::assertSame([1, [], ['the Site does not translate into fr', 'the Site does not translate into de']], [$exitCode, $answer['stamped'], array_column($answer['left'], 'message')]);
    }

    public function testAdoptRecordsAStampedHandEdit(): void
    {
        @mkdir("$this->site/content/.changes/pending");
        $first = ['value' => 'About us', 'source' => self::hash('Über die Backstube')];
        file_put_contents("$this->site/content/.changes/pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json", json_encode(['id' => 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', 'status' => 'approved', 'format' => 2, 'author' => 'user:anna', 'changes' => [
            ['page' => self::PAGE, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => $first],
        ]], JSON_THROW_ON_ERROR));
        $this->leporello(['publish', 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z']);
        $this->translate(self::FILE, ['title' => ['value' => 'About the bakery']]);

        $this->leporello(['translations:stamp']);
        [$exitCode, $stdout] = $this->leporello(['adopt']);

        self::assertSame(0, $exitCode);
        self::assertSame('live', self::decode($stdout)['result'], $stdout);
        $changes = self::decode($this->read('content/.changes/log/0000/00000002.json'))['changes'];
        self::assertSame([['page' => self::PAGE, 'field' => 'title', 'lang' => 'en', 'before' => $first, 'after' => ['value' => 'About the bakery', 'source' => self::hash('Über die Backstube')]]], $changes);
    }

    /** @return array<mixed> */
    private function check(): array
    {
        return self::decode($this->leporello(['check'])[1]);
    }

    /** @param array<string, mixed> $english replaces the English Translations of a page.json or media.json */
    private function translate(string $file, array $english): void
    {
        $record = self::decode($this->read($file));
        $record['translations'] = ['en' => $english];
        file_put_contents("$this->site/$file", json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @return array<mixed> */
    private function translations(string $file): array
    {
        $translations = self::decode($this->read($file))['translations'];
        self::assertIsArray($translations);
        self::assertIsArray($translations['en']);

        return $translations['en'];
    }

    private static function hash(string $text): string
    {
        return substr(hash('sha256', json_encode($text, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
    }
}
