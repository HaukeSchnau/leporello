<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeSet;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\Translations;
use Leporello\ContentError;
use Leporello\Media\Library;
use Leporello\Media\Upload;
use Leporello\Media\Uses;
use Leporello\Render\UrlTree;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\Users\AssistantToken;
use Leporello\Users\AssistantTokens;

/**
 * `get_site`: where an Assistant starts. Every Page with its Translation counts, the Templates and
 * Section types, the images and the caller's open Proposals. Pages come PAGE_SIZE at a time.
 */
final readonly class GetSite implements Tool
{
    private const int PAGE_SIZE = 100;

    /** The statuses of a Proposal that still waits for something. */
    private const array OPEN = ['proposed', 'approved', 'conflicted'];

    public function __construct(private SiteFiles $site) {}

    public function definition(): array
    {
        $string = ['type' => 'string'];
        $nullableString = ['anyOf' => [$string, ['type' => 'null']]];
        $count = ['type' => 'integer', 'minimum' => 0];
        $named = JsonSchema::object(['name' => $string, 'label' => $string]);
        $translations = ['type' => 'object', 'additionalProperties' => JsonSchema::object(['current' => $count, 'stale' => $count, 'missing' => $count])];
        $fields = ['type' => 'array', 'items' => JsonSchema::object(['name' => $string, 'label' => $string, 'type' => $string, 'required' => ['type' => 'boolean'], 'translatable' => ['type' => 'boolean']])];

        return [
            'name' => 'get_site',
            'title' => 'Website overview',
            'description' => 'Start here. Lists every page with its id, path, URL, template, title and how many of its translations are current, stale (the source text changed since) or missing; '
                . 'the page templates and section types with their fields, variants and tones; the fields that belong to the site and to no page, such as its phone number or footer (siteFields; read and change them like a page, by the id it names); every image in the media library with its id (an image field takes it as its value), alt text and the pages that use it; every other file there, a PDF, a sound file or a film, with its id for a file field; and your open proposals. '
                . 'Large sites come in parts: while the result has nextCursor, call again with it as cursor.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['cursor' => ['type' => 'string', 'description' => 'nextCursor from the previous get_site']],
                'additionalProperties' => false,
            ],
            'outputSchema' => JsonSchema::object([
                'site' => JsonSchema::object(['url' => $string, 'sourceLanguage' => $string, 'languages' => ['type' => 'array', 'items' => $string]]),
                'pages' => ['type' => 'array', 'items' => JsonSchema::object([
                    'id' => $string,
                    'path' => $string,
                    'url' => $nullableString,
                    'template' => $string,
                    'status' => $string,
                    'title' => $nullableString,
                    'translations' => $translations,
                ])],
                'siteFields' => JsonSchema::object(['page' => $string, 'label' => $string, 'fields' => $fields, 'translations' => $translations]),
                'templates' => ['type' => 'array', 'items' => JsonSchema::object(['name' => $string, 'label' => $string, 'fields' => $fields])],
                'sectionTypes' => ['type' => 'array', 'items' => JsonSchema::object([
                    'name' => $string,
                    'label' => $string,
                    'description' => $nullableString,
                    'variants' => ['type' => 'array', 'items' => $named],
                    'tones' => ['type' => 'array', 'items' => $named],
                    'fields' => $fields,
                ])],
                'images' => ['type' => 'array', 'items' => JsonSchema::object([
                    'id' => $string,
                    'url' => $string,
                    'width' => $count,
                    'height' => $count,
                    'title' => $nullableString,
                    'alt' => $nullableString,
                    'caption' => $nullableString,
                    'credit' => $nullableString,
                    'usedOn' => ['type' => 'array', 'items' => $string],
                ])],
                'files' => ['type' => 'array', 'items' => JsonSchema::object([
                    'id' => $string,
                    'kind' => ['type' => 'string', 'enum' => ['pdf', 'audio', 'video']],
                    'url' => $string,
                    'bytes' => $count,
                    'title' => $nullableString,
                    'caption' => $nullableString,
                    'credit' => $nullableString,
                    'usedOn' => ['type' => 'array', 'items' => $string],
                ])],
                'openProposals' => ['type' => 'array', 'items' => JsonSchema::object([
                    'id' => $string,
                    'status' => ['type' => 'string', 'enum' => self::OPEN],
                    'note' => $nullableString,
                    'createdAt' => $nullableString,
                    'reviewUrl' => $string,
                ])],
                'nextCursor' => $string,
            ], optional: ['siteFields', 'nextCursor']),
            'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
        ];
    }

    public function call(\stdClass $arguments, AssistantToken $caller): array
    {
        $unknown = array_diff(array_keys(get_object_vars($arguments)), ['cursor']);
        if ($unknown !== []) {
            throw new ToolError('get_site takes only cursor, not ' . implode(', ', $unknown) . '.');
        }
        $cursor = $arguments->cursor ?? null;
        $offset = $cursor === null ? 0 : self::offset($cursor);

        $schema = $this->site->schema();
        $dump = $schema->toDump();
        $tree = UrlTree::of($this->site);
        $pages = new Pages($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp"));
        $access = $this->site->access;
        $live = array_filter($pages->all($schema), static fn (Page $page): bool => $access?->mayRead($page) !== false);
        if ($offset > 0 && $offset >= count($live)) {
            throw new ToolError('This cursor is out of date. Call get_site without a cursor to start over.');
        }

        $listed = [];
        foreach (array_slice($live, $offset, self::PAGE_SIZE, true) as $path => $page) {
            $title = $page->field('title');
            $url = $tree->urls((string) $path)[$schema->sourceLanguage()] ?? null;
            $listed[] = [
                'id' => $page->id,
                'path' => (string) $path,
                'url' => $url === null ? null : $tree->origin . $url,
                'template' => $page->template,
                'status' => $page->status,
                'title' => is_string($title) ? $title : null,
                'translations' => self::translations($page, $schema),
            ];
        }
        $siteFields = $schema->siteFields();

        $next = $offset + self::PAGE_SIZE;

        return [
            'site' => ['url' => $tree->origin, 'sourceLanguage' => $schema->sourceLanguage(), 'languages' => [$schema->sourceLanguage(), ...$schema->translationLanguages()]],
            'pages' => $listed,
            ...($siteFields === null || $access?->isWhole() === false || $pages->pathOf(Page::SITE) === null ? [] : ['siteFields' => [
                'page' => Page::SITE,
                'label' => $siteFields->label,
                'fields' => self::fields($siteFields->toDump()['fields']),
                'translations' => self::translations($pages->get(Page::SITE), $schema),
            ]]),
            'templates' => array_values(array_filter(self::templates($dump), static fn (array $template): bool => $access?->mayCreate($template['name']) !== false)),
            'sectionTypes' => self::sectionTypes($dump),
            ...$this->media($pages, array_column($live, 'id'), $tree->origin),
            'openProposals' => $this->openProposals($caller, $tree->origin, $schema->sourceLanguage()),
            ...($next < count($live) ? ['nextCursor' => base64_encode("pages:$next")] : []),
        ];
    }

    /** How many of the Page's Translations are in each state, by language. */
    private static function translations(Page $page, Site $schema): \stdClass
    {
        $template = $schema->template($page->template);

        return (object) ($template === null ? [] : Translations::counts(Translations::states($page, $template, $schema)));
    }

    /**
     * Every image in the library with its metadata in the source language and the Pages that use it, and
     * every other file.
     *
     * @param list<string> $readable the Pages the caller hears of
     * @return array{images: list<array<string, mixed>>, files: list<array<string, mixed>>}
     */
    private function media(Pages $pages, array $readable, string $origin): array
    {
        $byPage = [];
        foreach (array_keys($pages->paths()) as $id) {
            try {
                $byPage[$id] = Uses::inPage($pages->get($id));
            } catch (ContentError) {
                continue;
            }
        }
        $uses = Uses::merged($byPage);
        $library = Library::of($this->site);
        [$images, $files] = [[], []];
        foreach ($library->ids() as $id) {
            try {
                $file = $library->get($id);
            } catch (ContentError) {
                continue;
            }
            $version = $file?->file();
            if ($file === null || $version === null) {
                continue;
            }
            $text = static fn (string $field): ?string => is_string($file->field($field)) ? $file->field($field) : null;
            $url = "$origin/media/$id/{$version['name']}";
            $usedOn = array_values(array_intersect(array_unique(array_column($uses[$id] ?? [], 'page')), [...$readable, Page::SITE]));
            if (!isset($version['width'], $version['height'])) {
                $files[] = [
                    'id' => $id,
                    'kind' => Upload::kind($version['type']),
                    'url' => $url,
                    'bytes' => $version['size'],
                    'title' => $text('title'),
                    'caption' => $text('caption'),
                    'credit' => $text('credit'),
                    'usedOn' => $usedOn,
                ];
                continue;
            }
            $images[] = [
                'id' => $id,
                'url' => $url,
                'width' => $version['width'],
                'height' => $version['height'],
                'title' => $text('title'),
                'alt' => $text('alt'),
                'caption' => $text('caption'),
                'credit' => $text('credit'),
                'usedOn' => $usedOn,
            ];
        }

        return ['images' => $images, 'files' => $files];
    }

    /**
     * Proposals of every token of the caller's account, so one person's Assistants see each other's.
     *
     * @return list<array{id: string, status: string, note: ?string, createdAt: ?string, reviewUrl: string}>
     */
    private function openProposals(AssistantToken $caller, string $origin, string $sourceLanguage): array
    {
        $authors = array_map(static fn (AssistantToken $token): string => $token->author(), AssistantTokens::of($this->site)->ofAccount($caller->accountId));
        $files = glob("{$this->site->content}/.changes/pending/cs_*.json") ?: [];
        sort($files, SORT_STRING);
        $open = [];
        foreach ($files as $file) {
            try {
                $set = ChangeSet::fromJson((string) file_get_contents($file), 'pending/' . basename($file), $sourceLanguage);
            } catch (ContentError) {
                continue;
            }
            if (in_array($set->status, self::OPEN, true) && in_array($set->author, $authors, true) && $this->site->access?->covers($set->changes) !== false) {
                $open[] = ['id' => $set->id, 'status' => $set->status, 'note' => $set->note(), 'createdAt' => $set->createdAt(), 'reviewUrl' => "$origin/panel/vorschlaege/$set->id"];
            }
        }

        return $open;
    }

    /**
     * @param array<string, mixed> $dump
     * @return list<array{name: string, label: string, fields: list<array<string, mixed>>}>
     */
    private static function templates(array $dump): array
    {
        $templates = [];
        foreach ((array) ($dump['templates'] ?? []) as $name => $template) {
            $template = (array) $template;
            $templates[] = ['name' => (string) $name, 'label' => self::text($template['label'] ?? null), 'fields' => self::fields($template['fields'] ?? null)];
        }

        return $templates;
    }

    /**
     * @param array<string, mixed> $dump
     * @return list<array<string, mixed>>
     */
    private static function sectionTypes(array $dump): array
    {
        $tones = (array) ($dump['tones'] ?? []);
        $types = [];
        foreach ((array) ($dump['sectionTypes'] ?? []) as $name => $type) {
            $type = (array) $type;
            $variants = [];
            foreach ((array) ($type['variants'] ?? []) as $variant => $label) {
                $variants[] = ['name' => (string) $variant, 'label' => self::text($label)];
            }
            $typeTones = [];
            foreach ((array) ($type['tones'] ?? []) as $tone) {
                $tone = self::text($tone);
                $typeTones[] = ['name' => $tone, 'label' => self::text(((array) ($tones[$tone] ?? []))['label'] ?? null)];
            }
            $types[] = [
                'name' => (string) $name,
                'label' => self::text($type['label'] ?? null),
                'description' => is_string($type['description'] ?? null) ? $type['description'] : null,
                'variants' => $variants,
                'tones' => $typeTones,
                'fields' => self::fields($type['fields'] ?? null),
            ];
        }

        return $types;
    }

    /** @return list<array{name: string, label: string, type: string, required: bool, translatable: bool}> */
    private static function fields(mixed $fields): array
    {
        $brief = [];
        foreach ((array) $fields as $field) {
            $field = (array) $field;
            $brief[] = [
                'name' => self::text($field['name'] ?? null),
                'label' => self::text($field['label'] ?? null),
                'type' => self::text($field['type'] ?? null),
                'required' => ($field['required'] ?? false) === true && !isset($field['when']),
                'translatable' => ($field['translatable'] ?? false) === true,
            ];
        }

        return $brief;
    }

    /** A string from the dump, which the Schema writes, so it always is one. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function offset(mixed $cursor): int
    {
        $decoded = is_string($cursor) ? base64_decode($cursor, true) : false;
        if (!is_string($decoded) || preg_match('/\Apages:([1-9]\d{0,8})\z/', $decoded, $match) !== 1) {
            throw new ToolError('This cursor is not one get_site gave. Call get_site without a cursor to start over.');
        }

        return (int) $match[1];
    }
}
