<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello publish` refuses Change sets that break the rules, and goes live only when every `before` matches. */
final class ChangeSetRulesTest extends TestCase
{
    use FixtureSite;

    private const string ID = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string PAGE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string FILE = 'content/backstube/page.json';
    private const string HERO = 'se_01JFQA0HER0000000000000000';
    private const string HOURS = 'se_01JFQA0ZTS0000000000000000';
    private const string TEXT = 'se_01JFQA0TXT0000000000000000';

    public function testOneStaleBeforeAmongThreeConflictsAndNothingApplies(): void
    {
        $this->writePending([
            self::change('title', 'Über die Backstube', 'Über uns'),
            self::change('inhalt/' . self::HERO . '/titel', 'Brot vom Kai', 'Brot vom Hafen, seit 1952'),
            self::change('inhalt/' . self::HOURS . '/titel', 'Öffnungszeiten', 'So haben wir auf'),
        ]);
        $before = $this->snapshot();

        [$exitCode, $stdout] = $this->leporello(['publish', self::ID]);

        $conflicts = [['page' => self::PAGE, 'field' => 'inhalt/' . self::HERO . '/titel', 'now' => 'Brot vom Hafen']];
        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'conflicted', 'id' => self::ID, 'conflicts' => $conflicts], self::decode($stdout));
        $pending = self::decode($this->read('content/.changes/pending/' . self::ID . '.json'));
        self::assertSame('conflicted', $pending['status']);
        self::assertSame($conflicts, $pending['conflicts']);
        unset($before['content/.changes/pending/' . self::ID . '.json']);
        $after = $this->snapshot();
        unset($after['content/.changes/pending/' . self::ID . '.json']);
        self::assertSame($before, $after, 'No page.json and no log entry changes.');
    }

    /** @return iterable<string, array{list<array<string, mixed>>, list<string>}> the changes, and what the error must name */
    public static function malformedChangeSets(): iterable
    {
        yield 'two changes to one Field and language' => [
            [self::change('title', 'Über die Backstube', 'Über uns'), self::change('title', 'Über die Backstube', 'Wir')],
            ['changes[0] and changes[1]', self::PAGE . ' title (de)'],
        ];
        yield 'one change without lang and one in the source language' => [
            [
                self::change('inhalt/' . self::HERO . '/titel', 'Brot vom Hafen', 'Brot'),
                self::change('title', 'Über die Backstube', 'Über uns'),
                ['page' => self::PAGE, 'field' => 'inhalt/' . self::HERO . '/titel', 'before' => 'Brot vom Hafen', 'after' => 'Brötchen'],
            ],
            ['changes[0] and changes[2]', self::PAGE . ' inhalt/' . self::HERO . '/titel (de)'],
        ];
        yield 'before equal to after' => [
            [self::change('title', 'Über die Backstube', 'Über uns'), self::change('inhalt/' . self::HOURS . '/titel', 'Öffnungszeiten', 'Öffnungszeiten')],
            ['changes[1]', self::PAGE . ' inhalt/' . self::HOURS . '/titel (de)'],
        ];
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Brot']]]]];
        yield 'before equal to after but for key order' => [
            [self::change('inhalt/' . self::TEXT . '/text', $doc, self::reversed($doc))],
            ['changes[0]', self::PAGE . ' inhalt/' . self::TEXT . '/text (de)'],
        ];
        $english = ['value' => 'About us', 'source' => '0123456789abcdef'];
        yield 'two Translations of one Field into one language' => [
            [
                self::change('title', 'Über die Backstube', 'Über uns'),
                ['lang' => 'en'] + self::change('title', null, $english),
                ['lang' => 'en'] + self::change('title', null, ['value' => 'About', 'source' => '0123456789abcdef']),
            ],
            ['changes[1] and changes[2]', self::PAGE . ' title (en)'],
        ];
        yield 'a Translation whose before equals its after but for key order' => [
            [['lang' => 'en'] + self::change('title', $english, array_reverse($english))],
            ['changes[0]', self::PAGE . ' title (en)'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @param list<string> $names
     */
    #[DataProvider('malformedChangeSets')]
    public function testAMalformedChangeSetIsRefusedWithAnErrorNamingThePath(array $changes, array $names): void
    {
        $this->writePending($changes);
        $before = $this->snapshot();

        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', self::ID]);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        $answer = self::decode($stdout);
        self::assertSame(['error'], array_keys($answer));
        self::assertIsString($answer['error']);
        self::assertStringContainsString('pending/' . self::ID . '.json', $answer['error']);
        foreach ($names as $name) {
            self::assertStringContainsString($name, $answer['error']);
        }
        self::assertSame($before, $this->snapshot(), 'Nothing is written, not even the pending file.');
    }

    public function testObjectKeysInAnotherOrderThanInBeforeAreNoConflict(): void
    {
        $text = self::at(json_decode($this->read(self::FILE)), 'fields', 'inhalt', 2, 'fields', 'text');
        $edited = json_decode(str_replace('"Unser Brot"', '"Unser Sauerteigbrot"', (string) json_encode($text, JSON_UNESCAPED_UNICODE)));
        $this->writePending([self::change('inhalt/' . self::TEXT . '/text', self::reversed($text), $edited)]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::ID]);

        self::assertSame(['result' => 'live', 'id' => self::ID, 'seq' => 1], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('"text": "Unser Sauerteigbrot"', $this->read(self::FILE));
    }

    public function testAListInAnotherOrderThanInBeforeIsAConflict(): void
    {
        $order = [self::HERO, self::HOURS, self::TEXT];
        $this->writePending([self::change('inhalt/$order', array_reverse($order), [self::TEXT, self::HERO, self::HOURS])]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::ID]);

        self::assertSame(1, $exitCode);
        self::assertSame(
            ['result' => 'conflicted', 'id' => self::ID, 'conflicts' => [['page' => self::PAGE, 'field' => 'inhalt/$order', 'now' => $order]]],
            self::decode($stdout),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function statusesThatCannotGoLive(): iterable
    {
        yield 'rejected' => ['rejected', 'is rejected'];
        yield 'conflicted' => ['conflicted', 'is conflicted'];
        yield 'an unknown status' => ['published', 'status must be one of editing, proposed, approved, conflicted, rejected, not published'];
    }

    #[DataProvider('statusesThatCannotGoLive')]
    public function testAChangeSetWhoseStatusCannotGoLiveIsRefused(string $status, string $message): void
    {
        $this->writePending([self::change('title', 'Über die Backstube', 'Über uns')], $status);
        $before = $this->snapshot();

        [$exitCode, $stdout] = $this->leporello(['publish', self::ID]);

        self::assertSame(1, $exitCode);
        $answer = self::decode($stdout);
        self::assertSame(['error'], array_keys($answer));
        self::assertIsString($answer['error']);
        self::assertStringContainsString($message, $answer['error']);
        self::assertSame($before, $this->snapshot());
    }

    /** @return array<string, mixed> */
    private static function change(string $field, mixed $before, mixed $after): array
    {
        return ['page' => self::PAGE, 'field' => $field, 'lang' => 'de', 'before' => $before, 'after' => $after];
    }

    /** The value at $keys inside a decoded JSON value. */
    private static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = match (true) {
                $value instanceof \stdClass && is_string($key) => $value->{$key},
                is_array($value) && is_int($key) => $value[$key],
                default => self::fail("Nothing at $key."),
            };
        }

        return $value;
    }

    /** The same JSON value with the keys of every object in reverse order. */
    private static function reversed(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        } elseif (is_array($value) && array_is_list($value)) {
            return array_map(self::reversed(...), $value);
        }
        if (!is_array($value)) {
            return $value;
        }

        return (object) array_map(self::reversed(...), array_reverse($value, true));
    }

    /** @param list<array<string, mixed>> $changes */
    private function writePending(array $changes, string $status = 'editing'): void
    {
        @mkdir($this->site . '/content/.changes/pending');
        file_put_contents($this->site . '/content/.changes/pending/' . self::ID . '.json', json_encode(
            ['id' => self::ID, 'status' => $status, 'format' => 1, 'author' => 'user:anna', 'changes' => $changes],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");
    }

    /** @return array<string, string> every file under content/, by path relative to the Site, with its bytes; Publish may create empty folders */
    private function snapshot(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site . '/content', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $path => $file) {
            self::assertIsString($path);
            $files[substr($path, strlen($this->site) + 1)] = (string) file_get_contents($path);
        }
        ksort($files);

        return $files;
    }
}
