<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** The root of a Site's Schema, returned by its `site/schema.php`. */
final class Site
{
    /** The dump's own format, which the panel and the MCP server read. */
    public const int DUMP_FORMAT = 1;

    /** A host name: lower-case labels of letters, digits and inner hyphens, joined by dots. */
    private const string HOST = '/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\z/';

    /** @var list<string> */
    private array $languages = [];

    /** @var list<string> */
    private array $hosts = [];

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

    /**
     * The host names the Site answers on, without a port. The HTML cache serves and stores pages
     * only for these, and every other host is refused.
     */
    public function hosts(string $host, string ...$aliases): self
    {
        $hosts = [$host, ...array_values($aliases)];
        foreach ($hosts as $name) {
            if (preg_match(self::HOST, $name) !== 1) {
                throw new SchemaError("The host $name must be a lower-case host name without a scheme or port.");
            }
        }
        $this->hosts = $hosts;

        return $this;
    }

    public function templates(Template ...$templates): self
    {
        $this->templates = array_values($templates);

        return $this;
    }

    public function sourceLanguage(): string
    {
        return $this->languages[0] ?? throw new SchemaError('The Schema declares no languages: call languages() on the Site.');
    }

    /** @return list<string> */
    public function allowedHosts(): array
    {
        return $this->hosts !== [] ? $this->hosts : throw new SchemaError('The Schema declares no hosts: call hosts() on the Site.');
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
