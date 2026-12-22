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
        }

        return [...$problems, ...$this->fields->schemaProblems($path, $site, "the form $this->name", [self::HONEYPOT => "the form's trap for spam robots"])];
    }

    /** @return array{label: string, recipient: ?string, retentionDays: int, fields: list<array<string, mixed>>} */
    public function toDump(): array
    {
        return ['label' => $this->label, 'recipient' => $this->recipient, 'retentionDays' => $this->retentionDays, 'fields' => $this->fields->toDump()];
    }
}
