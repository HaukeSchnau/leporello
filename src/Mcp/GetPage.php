<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeSet;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\Translations;
use Leporello\ContentError;
use Leporello\Render\UrlTree;
use Leporello\SiteFiles;
use Leporello\Users\AssistantToken;

/**
 * `get_page`: one Page as an Assistant edits it. Every Field comes with the path `propose_change`
 * takes, its label, its rules as a sentence and its value, rich text as Markdown. A translatable
 * Field shows each Translation with its state. Sections are listed apart, in order, and their
 * Fields carry paths below them. A list is one value; a translatable Field inside its items has an
 * entry of its own, since its Translations are addressed by item ID.
 */
final readonly class GetPage implements Tool
{
    /** The statuses of a Proposal that still waits for something. */
    private const array OPEN = ['proposed', 'approved', 'conflicted'];

    public function __construct(private SiteFiles $site) {}

    public function definition(): array
    {
        $string = ['type' => 'string'];
        $named = JsonSchema::object(['name' => $string, 'label' => $string]);

        return [
            'name' => 'get_page',
            'title' => 'Read a page',
            'description' => 'One page with every field: its path for propose_change, its label, its rules and its value. version names the page as you read it; propose_change takes it back. Rich text is Markdown; an embed in it is a ```embed block of JSON. '
                . 'A translatable field shows each translation and its state: current, stale (the source text changed since) or missing. '
                . 'Sections are listed in order with their type, variant and tone (null for a type that takes the tone of its page), and their fields have paths below them. Also lists the pending proposals that touch the page.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['page' => ['type' => 'string', 'description' => 'The page\'s id (pg_…) or path, such as termine/brotbackkurs, from get_site; site for the fields that belong to no page']],
                'required' => ['page'],
                'additionalProperties' => false,
            ],
            'outputSchema' => JsonSchema::object([
                'id' => $string,
                'path' => $string,
                'url' => JsonSchema::nullable($string),
                'template' => $string,
                'status' => $string,
                'version' => $string,
                'fields' => ['type' => 'array', 'items' => JsonSchema::object([
                    'path' => $string,
                    'label' => $string,
                    'type' => $string,
                    'rules' => $string,
                    'value' => JsonSchema::any(),
                    'translations' => ['type' => 'object', 'additionalProperties' => JsonSchema::object([
                        'state' => ['type' => 'string', 'enum' => ['current', 'stale', 'missing']],
                        'value' => JsonSchema::any(),
                    ], optional: ['value'])],
                ], optional: ['translations'])],
                'sections' => ['type' => 'array', 'items' => JsonSchema::object([
                    'path' => $string,
                    'id' => $string,
                    'type' => $string,
                    'label' => $string,
                    'variant' => $string,
                    'tone' => JsonSchema::nullable($string),
                    'hidden' => ['type' => 'boolean'],
                    'variants' => ['type' => 'array', 'items' => $named],
                    'tones' => ['type' => 'array', 'items' => $named],
                ])],
                'pendingProposals' => ['type' => 'array', 'items' => $string],
            ]),
            'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
        ];
    }

    public function call(\stdClass $arguments, AssistantToken $caller): array
    {
        $unknown = array_diff(array_keys(get_object_vars($arguments)), ['page']);
        if ($unknown !== []) {
            throw new ToolError('get_page takes only page, not ' . implode(', ', $unknown) . '.');
        }
        $ref = $arguments->page ?? null;
        if (!is_string($ref) || $ref === '') {
            throw new ToolError('page is the id (pg_…) or the path of a page. get_site lists every page.');
        }

        $schema = $this->site->schema();
        $dump = json_decode(json_encode($schema->toDump(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $pages = new Pages($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp"));
        $id = $pages->idOf($ref);
        $path = $id === null ? null : $pages->pathOf($id);
        if ($id === null || $path === null) {
            throw new ToolError("No page has the id or path $ref. get_site lists every page.");
        }
        try {
            $page = $pages->get($id);
        } catch (ContentError $e) {
            throw new ToolError("The page $path cannot be read: {$e->getMessage()} leporello check reports it.");
        }
        if ($this->site->access?->mayRead($page) === false) {
            throw new ToolError("The page $path is not online, and the person you work for may not change it.");
        }
        $template = $schema->template($page->template)
            ?? throw new ToolError("The page $path has the template $page->template, which the Schema does not declare.");

        // Of a Page that is somebody else's, what visitors see.
        $read = new PageFields($page, Translations::states($page, $template, $schema), is_array($dump) ? $dump : [], $this->site->access?->mayCreate($page->template) === false);
        $read->addAll();
        $tree = UrlTree::of($this->site);
        $url = $tree->urls($path)[$schema->sourceLanguage()] ?? null;

        return [
            'id' => $id,
            'path' => $path,
            'url' => $url === null ? null : $tree->origin . $url,
            'template' => $page->template,
            'status' => $page->status,
            'version' => $page->version(),
            'fields' => $read->fields,
            'sections' => $read->sections,
            'pendingProposals' => $this->pendingProposals($page, $schema->sourceLanguage()),
        ];
    }

    /**
     * The open Proposals of every Assistant with a change to the Page. Only their IDs: what they
     * change is for their own Assistant to read.
     *
     * @return list<string>
     */
    private function pendingProposals(Page $page, string $sourceLanguage): array
    {
        $files = glob("{$this->site->content}/.changes/pending/cs_*.json") ?: [];
        sort($files, SORT_STRING);
        $ids = [];
        foreach ($files as $file) {
            try {
                $set = ChangeSet::fromJson((string) file_get_contents($file), 'pending/' . basename($file), $sourceLanguage);
            } catch (ContentError) {
                continue;
            }
            if (in_array($set->status, self::OPEN, true) && str_starts_with($set->author, 'mcp:') && in_array($page->id, array_column($set->changes, 'page'), true)) {
                $ids[] = $set->id;
            }
        }

        return $ids;
    }
}
