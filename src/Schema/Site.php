<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** The root of a Site's Schema, returned by its `site/schema.php`. */
final class Site
{
    /** The dump's own format, which the panel and the MCP server read. */
    public const int DUMP_FORMAT = 1;

    /** @var list<string> */
    private array $languages = [];

    /** @var list<Template> */
    private array $templates = [];

    private function __construct() {}

    public static function make(): self
    {
        return new self();
    }

    /** The first language is the source language; the others hold Translations. */
    public function languages(string $source, string ...$translations): self
    {
        $this->languages = [$source, ...array_values($translations)];

        return $this;
    }

    public function templates(Template ...$templates): self
    {
        $this->templates = array_values($templates);

        return $this;
    }

    public function template(string $name): ?Template
    {
        foreach ($this->templates as $template) {
            if ($template->name === $name) {
                return $template;
            }
        }

        return null;
    }

    public function sourceLanguage(): string
    {
        return $this->languages[0] ?? throw new SchemaError('The Schema declares no languages: call languages() on the Site.');
    }

    /** @return array<string, mixed> */
    public function toDump(): array
    {
        $templates = [];
        foreach ($this->templates as $template) {
            $templates[$template->name] = $template->toDump();
        }

        return [
            'format' => self::DUMP_FORMAT,
            'sourceLanguage' => $this->sourceLanguage(),
            'languages' => $this->languages,
            'tones' => new \stdClass(),
            'sectionTypes' => new \stdClass(),
            'templates' => (object) $templates,
        ];
    }
}
