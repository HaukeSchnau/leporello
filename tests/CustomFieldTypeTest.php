<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: a custom Field type, declared as a JSON Schema value shape plus PHP validation, through `build`, `check` and `publish`. */
final class CustomFieldTypeTest extends TestCase
{
    use FixtureSite;

    private const string WINTER = 'pg_01JFQ9W1NTER00000000000000';
    private const string SOMMER = 'pg_01JFQ9S0MMER00000000000000';
    private const string PROBE = 'pg_01JFQ9PR0BE000000000000000';
    private const string CHANGE = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';

    private const array ZEITRAUM = [
        'type' => 'object',
        'properties' => [
            'von' => ['type' => 'string', 'title' => 'Von', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
            'bis' => ['type' => 'string', 'title' => 'Bis', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
        ],
        'required' => ['von', 'bis'],
        'additionalProperties' => false,
    ];

    public function testTheDumpListsTheCustomFieldTypeWithItsJsonSchemaValueShape(): void
    {
        [$exitCode, , $stderr] = $this->leporello(['build']);

        self::assertSame('', $stderr);
        self::assertSame(0, $exitCode);
        $dump = self::decode($this->read('build/schema.json'));
        self::assertSame(['format', 'sourceLanguage', 'languages', 'tones', 'sectionTypes', 'embeds', 'fieldTypes', 'templates', 'forms'], array_keys($dump));
        self::assertSame(['zeitraum' => ['label' => 'Zeitraum', 'shape' => self::ZEITRAUM]], $dump['fieldTypes']);
        $templates = $dump['templates'];
        self::assertIsArray($templates);
        self::assertSame(
            ['label' => 'Angebot', 'fields' => [
                ['name' => 'title', 'type' => 'text', 'label' => 'Titel', 'required' => true, 'translatable' => true, 'maxLength' => 70],
                ['name' => 'gilt', 'type' => 'zeitraum', 'label' => 'Gilt', 'required' => true],
            ]],
            $templates['angebot'],
        );
    }

    public function testCheckReportsAValueThatBreaksTheShapeAndOneThatFailsTheSitesValidation(): void
    {
        $this->writePage('sommer', self::SOMMER, 'angebot', ['title' => 'Sommerbrot', 'gilt' => ['von' => '2027-06-01']]);
        $this->writePage('winter', self::WINTER, 'angebot', ['title' => 'Stollen', 'gilt' => ['von' => '2027-12-24', 'bis' => '2027-12-01']]);

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr, 'the PHP validation only sees values that fit the shape');
        self::assertSame(1, $exitCode);
        $problems = self::decode($stdout)['content'];
        self::assertIsArray($problems);
        self::assertEqualsCanonicalizing([
            ['file' => 'content/sommer/page.json', 'page' => self::SOMMER, 'field' => 'gilt', 'message' => 'bis: is required'],
            ['file' => 'content/winter/page.json', 'page' => self::WINTER, 'field' => 'gilt', 'message' => 'ends before it starts'],
        ], $problems);
    }

    public function testPublishRefusesAValueThatFailsTheSitesValidation(): void
    {
        $this->writePage('winter', self::WINTER, 'angebot', ['title' => 'Stollen', 'gilt' => ['von' => '2027-12-01', 'bis' => '2027-12-24']]);
        self::assertSame(['config' => [], 'schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'render' => [], 'clockReads' => [], 'pending' => [], 'stale' => []], self::decode($this->leporello(['check'])[1]));
        $original = $this->read('content/winter/page.json');
        $this->writeChange(self::WINTER, 'gilt', ['von' => '2027-12-01', 'bis' => '2027-12-24'], ['von' => '2027-12-24', 'bis' => '2027-12-01']);

        [$exitCode, $stdout] = $this->leporello(['publish', self::CHANGE]);

        self::assertSame(1, $exitCode);
        self::assertSame([
            'result' => 'invalid',
            'id' => self::CHANGE,
            'problems' => [['page' => self::WINTER, 'field' => 'gilt', 'message' => 'ends before it starts', 'code' => 'invalidValue']],
        ], self::decode($stdout));
        self::assertSame($original, $this->read('content/winter/page.json'));
    }

    public function testAValueInsideAListIsNamedByTheItemsPath(): void
    {
        $this->probeSite("FieldType::make('probe', 'Probe')->shape(['type' => 'integer'])", "Items::make('liste', 'Liste')->fields(Custom::make('wert', 'Wert')->of('probe'))");
        $item = 'it_01JFQ9Z1TE0000000000000000';
        $this->writePage('probe', self::PROBE, 'probe', ['liste' => [['id' => $item, 'fields' => ['wert' => 'drei']]]]);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        $problems = self::decode($stdout)['content'];
        self::assertSame([['file' => 'content/probe/page.json', 'page' => self::PROBE, 'field' => "liste/$item/wert", 'message' => 'must be a whole number, got "drei"']], $problems);
    }

    public function testAValuePrintsThroughItsTypesRenderHelperEscaped(): void
    {
        $this->withRenderHelper('static fn (\stdClass $zeitraum, string $lang): string => "<b>$lang $zeitraum->von bis $zeitraum->bis</b>"');
        $this->writePage('winter', self::WINTER, 'angebot', ['title' => 'Stollen', 'gilt' => ['von' => '2027-12-01', 'bis' => '2027-12-24']]);

        self::assertSame(0, $this->leporello(['build'])[0]);
        [$exitCode, $stdout] = $this->leporello(['export']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertStringContainsString('<p data-field="gilt">&lt;b&gt;de 2027-12-01 bis 2027-12-24&lt;/b&gt;</p>', $this->read('public/winter/index.html'));
    }

    public function testPrintingAValueOfATypeWithoutARenderHelperFailsTheRenderCheckAndNamesTheFix(): void
    {
        $this->withRenderHelper(null);
        $this->writePage('winter', self::WINTER, 'angebot', ['title' => 'Stollen', 'gilt' => ['von' => '2027-12-01', 'bis' => '2027-12-24']]);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([[
            'file' => 'content/winter/page.json',
            'page' => self::WINTER,
            'message' => 'site/templates/angebot.php:2: The Field type zeitraum has no render helper: call render() on it to print its values.',
        ]], self::decode($stdout)['render']);
    }

    /** @return iterable<string, array{array<string, mixed>, string, list<string>}> the shape, the value as JSON, and the problems `check` names */
    public static function values(): iterable
    {
        $number = ['type' => 'number', 'minimum' => 1, 'maximum' => 10];
        $text = ['type' => 'string', 'minLength' => 2, 'maxLength' => 4];
        $object = ['type' => 'object', 'properties' => ['a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'boolean']]]], 'required' => ['a']];
        $list = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']]], 'minItems' => 1, 'maxItems' => 2];

        yield 'a fitting number' => [$number, '2.5', []];
        yield 'a number that is text' => [$number, '"2,5"', ['must be a number, got "2,5"']];
        yield 'a number below the minimum' => [$number, '0', ['at least 1, got 0']];
        yield 'a number above the maximum' => [$number, '10.5', ['at most 10, got 10.5']];
        yield 'a whole number written with a zero fraction' => [['type' => 'integer'], '3.0', []];
        yield 'a fraction where a whole number belongs' => [['type' => 'integer'], '2.5', ['must be a whole number, got 2.5']];
        yield 'a boolean that is text' => [['type' => 'boolean'], '"ja"', ['must be true or false, got "ja"']];
        yield 'text that is a number' => [$text, '5', ['must be a string, got 5']];
        yield 'text too short, in characters' => [$text, '"ß"', ['at least 2 characters, got 1']];
        yield 'text too long, in characters' => [$text, '"Möwen"', ['at most 4 characters, got 5']];
        yield 'text that misses the pattern' => [['type' => 'string', 'pattern' => '^\d{5}$'], '"2886"', ['must match ^\d{5}$, got "2886"']];
        yield 'a pattern matches anywhere unless anchored' => [['type' => 'string', 'pattern' => '\d'], '"PLZ 28865"', []];
        yield 'a value not in the enum' => [['type' => 'string', 'enum' => ['klein', 'gross']], '"mittel"', ['must be one of "klein", "gross", got "mittel"']];
        yield 'an empty string' => [['type' => 'string'], '""', ['is empty; an empty value is stored as null']];
        yield 'an object that is a list' => [$object, '[1]', ['must be an object, got [1]']];
        yield 'a missing property' => [$object, '{}', ['a: is required']];
        yield 'a nested property of the wrong type' => [$object, '{"a": {"b": "ja"}}', ['a.b: must be true or false, got "ja"']];
        yield 'an extra property, allowed by default' => [$object, '{"a": {}, "c": 1}', []];
        yield 'an extra property the shape closes off' => [['additionalProperties' => false] + $object, '{"a": {}, "c": 1}', ['c: is not a property of the shape']];
        yield 'a list item of the wrong type' => [$list, '[{"n": 1}, {"n": "zwei"}]', ['[1].n: must be a whole number, got "zwei"']];
        yield 'a list with too many items' => [$list, '[{}, {}, {}]', ['at most 2 items, got 3']];
        yield 'an empty list' => [$list, '[]', ['is empty; an empty value is stored as null']];
        yield 'a list that is an object' => [$list, '{"n": 1}', ['must be a list, got {"n":1}']];
    }

    /**
     * @param array<string, mixed> $shape
     * @param list<string> $messages
     */
    #[DataProvider('values')]
    public function testCheckHoldsEachValueToItsShape(array $shape, string $json, array $messages): void
    {
        $this->probeSite("FieldType::make('probe', 'Probe')->shape(" . var_export($shape, true) . ')');
        $this->writePage('probe', self::PROBE, 'probe', ['wert' => json_decode($json, flags: JSON_THROW_ON_ERROR)]);

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(
            array_map(static fn (string $message) => ['file' => 'content/probe/page.json', 'page' => self::PROBE, 'field' => 'wert', 'message' => $message], $messages),
            self::decode($stdout)['content'],
        );
        self::assertSame($messages === [] ? 0 : 1, $exitCode);
    }

    /** @return iterable<string, array{string, string, string}> the Field type, the Field, and what the error names */
    public static function schemaMistakes(): iterable
    {
        $field = "Custom::make('wert', 'Wert')->of('probe')";

        yield 'a keyword the panel cannot build a form for' => ["FieldType::make('probe', 'Probe')->shape(['type' => 'string', 'oneOf' => []])", $field, 'oneOf'];
        yield 'a nested shape without a type' => ["FieldType::make('probe', 'Probe')->shape(['type' => 'array', 'items' => ['title' => 'Zeile']])", $field, 'items: needs a type'];
        yield 'a type JSON Schema does not have' => ["FieldType::make('probe', 'Probe')->shape(['type' => 'date'])", $field, 'date'];
        yield 'a pattern that does not compile' => ["FieldType::make('probe', 'Probe')->shape(['type' => 'string', 'pattern' => '(['])", $field, 'pattern'];
        yield 'a required property the shape lacks' => ["FieldType::make('probe', 'Probe')->shape(['type' => 'object', 'properties' => [], 'required' => ['a']])", $field, 'required: a'];
        yield 'a list without items' => ["FieldType::make('probe', 'Probe')->shape(['type' => 'array'])", $field, 'items'];
        yield 'a Field type without a shape' => ["FieldType::make('probe', 'Probe')", $field, 'shape()'];
        yield 'a Field type named like a core type' => ["FieldType::make('text', 'Probe')->shape(['type' => 'string'])", "Custom::make('wert', 'Wert')->of('text')", 'core'];
        yield 'a Custom Field of an undeclared type' => ["FieldType::make('probe', 'Probe')->shape(['type' => 'string'])", "Custom::make('wert', 'Wert')->of('zeitraum')", 'zeitraum'];
        yield 'a Custom Field that names no type' => ["FieldType::make('probe', 'Probe')->shape(['type' => 'string'])", "Custom::make('wert', 'Wert')", 'of()'];
    }

    #[DataProvider('schemaMistakes')]
    public function testBuildRefusesASchemaMistakeAndNamesIt(string $fieldType, string $field, string $named): void
    {
        $this->probeSite($fieldType, $field);

        [$exitCode, $stdout, $stderr] = $this->leporello(['build']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        $output = self::decode($stdout);
        self::assertIsString($output['error']);
        self::assertIsArray($output['problems']);
        self::assertCount(1, $output['problems'], $stdout);
        self::assertStringContainsString($named, json_encode($output['problems'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        self::assertFileDoesNotExist($this->site . '/build/schema.json');
    }

    public function testAValidationThatReturnsSomethingOtherThanMessagesIsASchemaError(): void
    {
        $this->probeSite("FieldType::make('probe', 'Probe')->shape(['type' => 'string'])->validate(static fn (string \$value) => \$value === 'x')");
        $this->writePage('probe', self::PROBE, 'probe', ['wert' => 'x']);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        $error = self::decode($stdout)['error'];
        self::assertIsString($error);
        self::assertStringContainsString('probe', $error);
        self::assertStringContainsString('list of messages', $error);
    }

    /** The fixture's `angebot` template prints its `gilt`, and the `zeitraum` type gets $render as its render helper, or none. */
    private function withRenderHelper(?string $render): void
    {
        if ($render !== null) {
            $schema = "$this->site/site/schema.php";
            $code = (string) file_get_contents($schema);
            $validate = "->validate(static fn (\\stdClass \$zeitraum): array => \$zeitraum->bis < \$zeitraum->von ? ['ends before it starts'] : []),";
            self::assertStringContainsString($validate, $code);
            file_put_contents($schema, str_replace($validate, substr($validate, 0, -1) . "\n            ->render($render),", $code));
        }
        file_put_contents("$this->site/site/templates/angebot.php", <<<'PHP'
            <?php /** @var \Site\AngebotPage $page */ ?>
            <p data-field="<?= $page->gilt->field ?>"><?= $page->gilt ?></p>

            PHP);
    }

    /** Replaces the fixture's Schema with one Template, `probe`, and its Content with nothing. */
    private function probeSite(string $fieldType, string $field = "Custom::make('wert', 'Wert')->of('probe')"): void
    {
        file_put_contents($this->site . '/site/schema.php', <<<PHP
            <?php

            declare(strict_types=1);

            use Leporello\\Schema\\Custom;
            use Leporello\\Schema\\FieldType;
            use Leporello\\Schema\\Items;
            use Leporello\\Schema\\Site;
            use Leporello\\Schema\\Template;

            return Site::make()
                ->languages('de')
                ->fieldTypes($fieldType)
                ->templates(Template::make('probe', 'Probe')->fields($field));

            PHP);
        foreach (['content/home', 'content/backstube', 'content/kontakt', 'content/termine', 'site/templates', 'site/sections', 'site/embeds'] as $gone) {
            self::removeTree("$this->site/$gone");
        }
        mkdir("$this->site/site/templates");
        file_put_contents("$this->site/site/templates/probe.php", "<?php /** @var \\Site\\ProbePage \$page */ ?>\n");
    }

    /** @param array<string, mixed> $fields */
    private function writePage(string $folder, string $id, string $template, array $fields): void
    {
        mkdir($this->site . "/content/$folder");
        file_put_contents($this->site . "/content/$folder/page.json", json_encode(
            ['format' => 2, 'id' => $id, 'template' => $template, 'status' => 'listed', 'fields' => $fields],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        ) . "\n");
    }

    private function writeChange(string $page, string $field, mixed $before, mixed $after): void
    {
        @mkdir($this->site . '/content/.changes/pending');
        file_put_contents($this->site . '/content/.changes/pending/' . self::CHANGE . '.json', json_encode([
            'id' => self::CHANGE,
            'status' => 'editing',
            'format' => 2,
            'author' => 'user:anna',
            'changes' => [['page' => $page, 'field' => $field, 'before' => $before, 'after' => $after]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }
}
