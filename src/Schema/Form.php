<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A form visitors fill in, such as a contact form: its Fields, the mailbox each submission is sent
 * to, and how many days the panel keeps a submission. A Section type or an Embed places it on a
 * Page with `form()`.
 *
 * @phpstan-import-type Problem from Field
 * @phpstan-import-type SchemaProblem from Site
 */
final class Form
{
    /** The Field types a visitor can fill in. */
    private const array TYPES = [Text::class, Email::class, Tel::class, Select::class, Toggle::class];

    /** The honeypot's input, which no Field may take. */
    public const string HONEYPOT = 'website';

    /** How long the panel keeps a submission when nothing says otherwise. */
    public const int RETENTION_DAYS = 30;

    private Fields $fields;
    private ?string $recipient = null;
    private int $retentionDays = self::RETENTION_DAYS;
    /** @var array<string, array{labels: array<string, string>, help: array<string, string>, options: array<string, array<string, string>>}> */
    private array $translations = [];
    /** @var array<'thanks'|'button', array{string, array<string>}> what thanks() and button() were given: the source language's words, then those of others by language */
    private array $words = [];

    private function __construct(
        public readonly string $name,
        private readonly string $label,
    ) {
        $this->fields = Fields::of();
    }

    public static function make(string $name, string $label): self
    {
        return new self($name, $label);
    }

    public function fields(Field ...$fields): self
    {
        $this->fields = Fields::of(...$fields);

        return $this;
    }

    /**
     * What the form says on Pages in the language $lang. Anything left out stays in the source language.
     *
     * @param array<string, string> $labels by Field name
     * @param array<string, string> $help by Field name
     * @param array<string, array<string, string>> $options a select's option labels, by Field name, then value
     */
    public function translate(string $lang, array $labels = [], array $help = [], array $options = []): self
    {
        $this->translations[$lang] = ['labels' => $labels, 'help' => $help, 'options' => $options];

        return $this;
    }

    /**
     * What a visitor reads in the form's place once it is sent, on Pages in the source language, and by name in
     * another, as in `en: 'Thank you!'`. A language left out keeps Leporello's own words.
     */
    public function thanks(string $text, string ...$translations): self
    {
        $this->words['thanks'] = [$text, $translations];

        return $this;
    }

    /** What the button that sends the form says, given as for thanks(). */
    public function button(string $text, string ...$translations): self
    {
        $this->words['button'] = [$text, $translations];

        return $this;
    }

    /** The mailbox every submission is sent to, such as the client's own address. */
    public function recipient(string $email): self
    {
        $this->recipient = $email;

        return $this;
    }

    /** How long the panel keeps a submission, 30 days unless set. The privacy statement names it. */
    public function retention(int $days): self
    {
        $this->retentionDays = $days;

        return $this;
    }

    /**
     * What is wrong with a submission, as the values a visitor sent: `null` for an empty Field.
     *
     * @param array<string, string|bool|null> $values by Field name
     * @return list<Problem>
     */
    public function problems(array $values, Site $site): array
    {
        return $this->fields->problems((object) $values, '', $site, "the form $this->name");
    }

    /** @return list<SchemaProblem> */
    public function schemaProblems(string $path, Site $site): array
    {
        $messages = [];
        if ($this->recipient === null || filter_var($this->recipient, FILTER_VALIDATE_EMAIL) === false) {
            $messages[] = 'needs the mailbox its submissions go to: call recipient() with an email address';
        }
        if ($this->retentionDays < 1) {
            $messages[] = 'keeps submissions for at least a day: call retention() with a number of days';
        }
        if ($this->fields->all() === []) {
            $messages[] = 'has no Fields: call fields() on it';
        }
        $problems = array_map(static fn (string $message): array => ['path' => $path, 'message' => $message], $messages);
        foreach ($this->fields->all() as $field) {
            if (!in_array($field::class, self::TYPES, true)) {
                $problems[] = ['path' => "$path/$field->name", 'message' => 'is not a Field a visitor fills in: a form takes text, email, tel, select and toggle Fields'];
            }
            if ($field->condition() !== null || ($field instanceof Select && $field->isMultiple())) {
                $problems[] = ['path' => "$path/$field->name", 'message' => 'uses when() or multiple(), which a form does not have: it works without a script'];
            }
        }

        return [...$problems, ...$this->wordProblems($path, $site), ...$this->translationProblems($path, $site), ...$this->fields->schemaProblems($path, $site, "the form $this->name", [self::HONEYPOT => "the form's trap for spam robots"])];
    }

    /** @return list<SchemaProblem> an empty text of thanks() or button(), and one in a language the Site does not translate into */
    private function wordProblems(string $path, Site $site): array
    {
        $problems = [];
        foreach ($this->words as $call => [$text, $translations]) {
            foreach (['' => $text] + $translations as $lang => $words) {
                $message = match (true) {
                    $lang !== '' && !in_array($lang, $site->translationLanguages(), true) => "$call() has words in $lang, which the Site does not translate into",
                    trim($words) === '' => "$call() has no words" . ($lang === '' ? '' : " in $lang") . '; leave it out for Leporello\'s own',
                    default => null,
                };
                if ($message !== null) {
                    $problems[] = ['path' => $path, 'message' => $message];
                }
            }
        }

        return $problems;
    }

    /**
     * A language the Site does not translate into, and a word for a Field or an option the form lacks.
     *
     * @return list<SchemaProblem>
     */
    private function translationProblems(string $path, Site $site): array
    {
        $options = [];
        foreach ($this->fields->toDump() as $field) {
            $name = is_string($field['name']) ? $field['name'] : '';
            $options[$name] = array_filter(array_column(is_array($field['options'] ?? null) ? $field['options'] : [], 'value'), is_string(...));
        }
        $problems = [];
        foreach ($this->translations as $lang => ['labels' => $labels, 'help' => $help, 'options' => $optionLabels]) {
            if (!in_array($lang, $site->translationLanguages(), true)) {
                $problems[] = ['path' => $path, 'message' => "is translated into $lang, which the Site is not"];
            }
            foreach (array_diff(array_keys($labels + $help + $optionLabels), array_keys($options)) as $name) {
                $problems[] = ['path' => $path, 'message' => "translates $name into $lang, which is not one of its Fields"];
            }
            foreach (array_intersect_key($optionLabels, $options) as $name => $byValue) {
                foreach (array_diff(array_keys($byValue), $options[$name]) as $value) {
                    $problems[] = ['path' => "$path/$name", 'message' => "translates $value into $lang, which is not one of its options"];
                }
            }
        }

        return $problems;
    }

    /**
     * Its Fields are the visitor's to fill in, not Content, so none of them is translatable.
     *
     * @return array{label: string, recipient: ?string, retentionDays: int, thanks?: string, button?: string, fields: list<array<string, mixed>>, translations?: array<array<string, string|array<string, string|array<string, string>>>>}
     */
    public function toDump(): array
    {
        $fields = array_map(static fn (array $field): array => array_diff_key($field, ['translatable' => true]), $this->fields->toDump());

        $translations = array_map(array_filter(...), $this->translations);
        foreach ($this->words as $call => [, $byLang]) {
            foreach ($byLang as $lang => $words) {
                $translations[$lang][$call] = $words;
            }
        }

        return ['label' => $this->label, 'recipient' => $this->recipient, 'retentionDays' => $this->retentionDays]
            + (isset($this->words['thanks']) ? ['thanks' => $this->words['thanks'][0]] : [])
            + (isset($this->words['button']) ? ['button' => $this->words['button'][0]] : [])
            + ['fields' => $fields]
            + ($translations === [] ? [] : ['translations' => $translations]);
    }
}
