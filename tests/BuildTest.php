<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello build` against the fixture Site. */
final class BuildTest extends TestCase
{
    use FixtureSite;

    public function testBuildWritesTheSchemaDump(): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['build']);

        self::assertSame('', $stderr);
        self::assertSame(0, $exitCode);
        self::assertSame(['schema' => 'build/schema.json'], self::decode($stdout));

        $dump = self::decode($this->read('build/schema.json'));
        self::assertSame(
            ['format', 'sourceLanguage', 'languages', 'tones', 'sectionTypes', 'templates'],
            array_keys($dump),
        );
        self::assertSame([
            'format' => 1,
            'sourceLanguage' => 'de',
            'languages' => ['de', 'en'],
            'tones' => [],
            'sectionTypes' => [],
            'templates' => [
                'seite' => [
                    'label' => 'Seite',
                    'fields' => [
                        ['name' => 'title', 'type' => 'text', 'label' => 'Titel', 'required' => true, 'maxLength' => 70],
                    ],
                ],
            ],
        ], $dump);
        self::assertStringContainsString('"tones": {}', $this->read('build/schema.json'), 'an empty map stays a JSON object');
    }
}
